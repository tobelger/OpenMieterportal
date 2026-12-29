<?php

defined('ABSPATH') || exit;

/** Scoped machine preflight and explicitly enabled, historized imports. */
final class MNVTP_Import_API
{
    public const ROUTE = '/mietnivo/v1/readings/validate';
    public const IMPORT_ROUTE = '/mietnivo/v1/readings/import';
    public const CAP = 'mnvtp_validate_readings';
    public const ROLE = 'mnvtp_meter_source';
    public const MAX_BYTES = 65536;
    public const MAX_ROWS = 50;
    private static int $authenticated_user = 0;
    private static string $authenticated_app = '';

    public static function boot(): void
    {
        add_action('application_password_did_authenticate', [self::class, 'authenticated'], 10, 2);
        add_action('rest_api_init', [self::class, 'routes']);
        add_filter('rest_pre_dispatch', [self::class, 'restrict_source'], 9, 3);
        add_filter('rest_post_dispatch', [self::class, 'headers'], 10, 3);
        add_filter('wp_authenticate_user', [self::class, 'deny_browser_login'], 10, 2);
        add_action('admin_init', [self::class, 'install_role']);
        add_filter('authenticate', [self::class, 'restrict_login'], 100, 3);
    }
    public static function install_role(): void
    {
        if (!get_role(self::ROLE)) {
            add_role(self::ROLE, __('Zählerdatenquelle', 'mietnivo-tenant-portal'), [self::CAP => true]);
        } elseif ((wp_roles()->role_names[self::ROLE] ?? '') !== __('Zählerdatenquelle', 'mietnivo-tenant-portal')) {
            $roles = wp_roles();
            $roles->roles[self::ROLE]['name'] = __('Zählerdatenquelle', 'mietnivo-tenant-portal');
            $roles->role_names[self::ROLE] = $roles->roles[self::ROLE]['name'];
            update_option($roles->role_key, $roles->roles);
        }
    }
    public static function authenticated($user, $item): void
    {
        self::$authenticated_user = (int) $user->ID;
        self::$authenticated_app = (string) ($item['uuid'] ?? '');
    }
    public static function deny_browser_login($user, $password)
    {
        if ($user instanceof WP_User && in_array(self::ROLE, $user->roles, true)) {
            return self::error('machine_only', 403);
        }
        return $user;
    }
    public static function restrict_login($user, $login, $password)
    {
        if ($user instanceof WP_User && in_array(self::ROLE, $user->roles, true) && (!defined('REST_REQUEST') || !REST_REQUEST)) {
            return self::error('machine_only', 403);
        }
        return $user;
    }
    public static function routes(): void
    {
        register_rest_route('mietnivo/v1', '/readings/validate', [
            'methods' => 'POST', 'permission_callback' => [self::class, 'permission'],
            'callback' => [self::class, 'validate'],
        ]);
        register_rest_route('mietnivo/v1', '/readings/import', [
            'methods' => 'POST', 'permission_callback' => [self::class, 'permission'],
            'callback' => [self::class, 'import_readings'],
        ]);
    }
    public static function error(string $code, int $status = 400): WP_Error
    {
        // Fixed messages only: never return supplied values, SQL errors or credentials.
        return new WP_Error('mnvtp_' . $code, __('Die Zählerdaten-Anfrage wurde abgewiesen.', 'mietnivo-tenant-portal'), ['status' => $status]);
    }
    public static function restrict_source($result, $server, $request)
    {
        $user = wp_get_current_user();
        if (in_array(self::ROLE, $user->roles, true) && (!in_array($request->get_route(), [self::ROUTE, self::IMPORT_ROUTE], true) || $request->get_method() !== 'POST')) {
            return self::error('source_route_forbidden', 403);
        }
        return $result;
    }
    public static function headers($response, $server, $request)
    {
        if (str_starts_with($request->get_route(), '/mietnivo/v1/')) {
            $response = rest_ensure_response($response);
            $response->header('Cache-Control', 'no-store, private');
            $response->header('X-Content-Type-Options', 'nosniff');
            $response->header('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }
        return $response;
    }
    public static function permission($request)
    {
        $user = wp_get_current_user();
        if (!in_array($request->get_route(), [self::ROUTE, self::IMPORT_ROUTE], true) || $request->get_method() !== 'POST') {
            return self::error('source_route_forbidden', 403);
        }
        if (!is_ssl() || !self::$authenticated_app || self::$authenticated_user !== (int) $user->ID || $user->roles !== [self::ROLE] || !$user->has_cap(self::CAP)) {
            return self::error('source_authentication_required', 403);
        }
        if (!WP_Application_Passwords::get_user_application_password($user->ID, self::$authenticated_app)) {
            return self::error('source_authentication_required', 403);
        }
        // A wrongly granted extra capability must not turn a source into an administrator.
        foreach ($user->allcaps as $cap => $enabled) {
            if ($enabled && !in_array($cap, [self::CAP, self::ROLE], true)) {
                return self::error('source_overprivileged', 403);
            }
        }
        if (strlen($request->get_body()) > self::MAX_BYTES) {
            return self::error('request_too_large', 413);
        }
        if (!preg_match('/^application\/json(?:\s*;\s*charset=utf-8)?$/iD', $request->get_header('content-type')) || (string) $request->get_header('content-encoding') !== '') {
            return self::error('json_required', 415);
        }
        // URL routing via ?rest_route= is supported, but no data/keys in the query string.
        $query = $request->get_query_params();
        unset($query['rest_route']);
        if ($query) {
            return self::error('query_parameters_forbidden');
        }
        return true;
    }
    private static function keys(array $data, array $expected): bool
    {
        $actual = array_keys($data);
        sort($actual);
        sort($expected);
        return $actual === $expected;
    }
    private static function identifier($value): bool
    {
        return is_string($value) && (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,79}$/D', $value);
    }
    private static function timestamp($value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP', str_replace('Z', '+00:00', $value));
        $errors = DateTimeImmutable::getLastErrors();
        return $date && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) ? $date : null;
    }
    public static function validate($request)
    {
        return self::dispatch($request, false);
    }
    public static function import_readings($request)
    {
        return self::dispatch($request, true);
    }
    public static function application_uuid(): string
    {
        return self::$authenticated_app;
    }
    private static function dispatch($request, bool $import)
    {
        if ($request->get_route() !== ($import ? self::IMPORT_ROUTE : self::ROUTE)) {
            return self::error('source_route_forbidden', 403);
        }
        // Repeat authorization even if another plugin calls this callback directly.
        $allowed = self::permission($request);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        try {
            MNVTP_Security::limit('meter-api-user', (string) get_current_user_id(), 30, MINUTE_IN_SECONDS);
            MNVTP_Security::limit('meter-api-ip', MNVTP_Security::ip(), 60, MINUTE_IN_SECONDS);
        } catch (RuntimeException $e) {
            return self::error('rate_limited', 429);
        }
        try {
            $plan = self::plan($request, $import);
            if (is_wp_error($plan)) { return $plan; }
            return $import && !$plan['data']['dry_run'] ? MNVTP_Import_Store::commit($request, $plan) : self::preview($plan);
        } catch (Throwable $e) {
            return self::error('storage_unavailable', 503);
        }
    }
    public static function plan($request, bool $import = false)
    {
        $permission = self::permission($request);
        if (is_wp_error($permission)) { return $permission; }
        try {
            $data = json_decode($request->get_body(), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return self::error('invalid_json');
        }
        if (!is_array($data) || !self::keys($data, ['source', 'batch_id', 'dry_run', 'cutoff_date', 'readings']) || !self::identifier($data['source']) || !self::identifier($data['batch_id']) || (!is_bool($data['dry_run']) || (!$import && $data['dry_run'] !== true)) || !is_string($data['cutoff_date'])) {
            return self::error('invalid_envelope');
        }
        try {
            $cutoff = MNVTP_Domain::tenancy_date($data['cutoff_date']);
        } catch (InvalidArgumentException $e) {
            return self::error('invalid_cutoff');
        }
        if (!$cutoff || $cutoff > wp_date('Y-m-d', null, new DateTimeZone('Europe/Berlin')) || !is_array($data['readings']) || !array_is_list($data['readings']) || count($data['readings']) < 1 || count($data['readings']) > self::MAX_ROWS) {
            return self::error('invalid_batch');
        }
        $sources = get_option('mnvtp_import_sources', []);
        $source = is_array($sources) ? ($sources[$data['source']] ?? null) : null;
        if (!is_array($source) || ($source['enabled'] ?? false) !== true || (int) ($source['user_id'] ?? 0) !== get_current_user_id() || !hash_equals((string) ($source['app_uuid'] ?? ''), self::$authenticated_app)) {
            return self::error('source_not_authorized', 403);
        }
        if ($import && !$data['dry_run'] && ($source['allow_import'] ?? false) !== true) { return self::error('import_not_enabled', 403); }
        $buildings = $source['building_ids'] ?? [];
        $mapping = $source['meters'] ?? [];
        if (!is_array($buildings) || !is_array($mapping) || !$buildings) {
            return self::error('source_not_configured', 403);
        }
        $result = [];
        $seen = [];
        $plans = [];
        global $wpdb;
        foreach ($data['readings'] as $index => $reading) {
            $code = 'invalid_reading';
            $observed = is_array($reading) && array_key_exists('observed_at', $reading) ? self::timestamp($reading['observed_at']) : null;
            $fields = $reading;
            if (is_array($fields)) { unset($fields['observed_at']); }
            if (is_array($reading) && (self::keys($fields, ['device_id', 'measured_at', 'value', 'unit']) || self::keys($fields, ['device_id', 'measured_on', 'value', 'unit'])) && self::identifier($reading['device_id']) && is_string($reading['value']) && preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,3})?$/D', $reading['value']) && in_array($reading['unit'], ['m3', 'kWh', 'units'], true)) {
                // Stored cutoff registers often provide a date only: do not invent midnight.
                $time = isset($reading['measured_at']) ? self::timestamp($reading['measured_at']) : null;
                $date_matches = isset($reading['measured_on'])
                    ? is_string($reading['measured_on']) && $reading['measured_on'] === $cutoff
                    : $time && $time->getTimestamp() <= time() && $time->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d') === $cutoff;
                if ((array_key_exists('observed_at', $reading) && (!$observed || $observed->getTimestamp() > time())) || ($import && !$data['dry_run'] && !$observed)) {
                    $code = 'invalid_observed_at';
                } elseif (!$date_matches) {
                    $code = 'measurement_date_mismatch';
                } else {
                    $id = $mapping[$reading['device_id']] ?? 0;
                    if (!is_int($id) || $id < 1) {
                        $code = 'device_not_authorized';
                    } else {
                        // Scope the lookup before reading any existing measurement values.
                        $meter = $wpdb->get_row($wpdb->prepare('SELECT m.id,m.point_id,m.unit,m.unit_id,m.installed_on,m.removed_on,u.building_id FROM %i m INNER JOIN %i p ON p.id=m.point_id AND p.unit_id=m.unit_id INNER JOIN %i u ON u.id=m.unit_id WHERE m.id=%d', MNVTP_Portal::table('meters'), MNVTP_Portal::table('meter_points'), MNVTP_Portal::table('units'), $id));
                        if (!$meter || !in_array((int) $meter->building_id, $buildings, true)) {
                            $code = 'device_not_authorized';
                        } elseif ((!empty($meter->installed_on) && $cutoff < $meter->installed_on) || (!empty($meter->removed_on) && $cutoff > $meter->removed_on)) {
                            $code = 'device_not_valid_on_date';
                        } elseif ((['m³' => 'm3', 'kWh' => 'kWh', 'Einheiten' => 'units', 'Units' => 'units', __('Einheiten', 'mietnivo-tenant-portal') => 'units'][$meter->unit] ?? '') !== $reading['unit']) {
                            $code = 'unit_mismatch';
                        } elseif (isset($seen[$id])) {
                            $code = 'duplicate_device_in_batch';
                        } else {
                            $seen[$id] = true;
                            $existing = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE meter_id=%d AND read_at=%s LIMIT 2', MNVTP_Portal::table('readings'), $id, $cutoff));
                            $value = MNVTP_Domain::reading($reading['value']);
                            $code = !$existing ? 'ready' : (count($existing) === 1 ? (MNVTP_Domain::reading((string) $existing[0]->value) === $value ? 'already_present' : 'would_update') : 'conflict');
                            $plans[$index] = ['meter_id' => $id, 'point_id' => (int)$meter->point_id, 'unit_id' => (int)$meter->unit_id, 'value' => $value, 'existing' => $existing[0] ?? null, 'measured_at' => $time ? $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u') : null, 'precision' => isset($reading['measured_on']) ? 'date' : 'second', 'observed_at' => $observed ? $observed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u') : null];
                        }
                    }
                }
            }
            if ($wpdb->last_error) {
                return self::error('storage_unavailable', 503);
            }
            // Return fixed statuses and row indices, never user-supplied strings or tenant data.
            $result[] = ['index' => $index, 'status' => $code];
        }
        $ok = count(array_filter($result, static fn($item) => in_array($item['status'], ['ready', 'already_present', 'would_update'], true))) === count($result);
        return ['data' => $data, 'source' => $source, 'cutoff' => $cutoff, 'rows' => $plans, 'valid' => $ok, 'results' => $result];
    }
    public static function preview(array $plan): WP_REST_Response
    {
        return new WP_REST_Response(['dry_run' => true, 'stored' => 0, 'valid' => $plan['valid'], 'results' => $plan['results']], 200);
    }
}
