<?php

defined('ABSPATH') || exit;

final class MNVTP_Import_Failure extends RuntimeException
{
    public int $http_status;
    public function __construct(string $code, int $status = 409)
    {
        parent::__construct($code);
        $this->http_status = $status;
    }
}

/** Transactional import ledger; value changes retain an encrypted prior snapshot. */
final class MNVTP_Import_Store
{
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $cc = $wpdb->get_charset_collate();
        $definitions = [
            'import_batches' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nbatch_token char(64) NOT NULL,\nsource_id varchar(80) NOT NULL,\nbatch_key varchar(80) NOT NULL,\nrequest_hash char(64) NOT NULL,\nhash_key_id char(16) NOT NULL,\ncutoff_date date NOT NULL,\nactor_id bigint unsigned NOT NULL,\napp_uuid varchar(36) NOT NULL,\ninserted_count int unsigned NOT NULL DEFAULT 0,\nupdated_count int unsigned NOT NULL DEFAULT 0,\nunchanged_count int unsigned NOT NULL DEFAULT 0,\ncommitted_at datetime DEFAULT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY batch_token (batch_token)",
            'import_items' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nbatch_id bigint unsigned NOT NULL,\nreading_id bigint unsigned NOT NULL,\nmeter_id bigint unsigned NOT NULL,\ndevice_key_hash char(64) NOT NULL,\nresult varchar(20) NOT NULL,\nobserved_at datetime(6) NOT NULL,\nmeasured_at datetime(6) DEFAULT NULL,\nmeasurement_precision varchar(10) NOT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY batch_meter (batch_id,meter_id),\nKEY reading_id (reading_id)",
            'reading_history' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nreading_id bigint unsigned NOT NULL,\nbatch_id bigint unsigned NOT NULL,\nprevious_payload longtext NOT NULL,\nreplaced_at datetime NOT NULL,\nactor_id bigint unsigned NOT NULL,\nPRIMARY KEY  (id),\nKEY reading_id (reading_id)"
        ];
        foreach ($definitions as $name => $definition) {
            dbDelta('CREATE TABLE ' . MNVTP_Portal::table($name) . " (\n$definition\n) ENGINE=InnoDB $cc;");
        }
    }
    private static function canonical($value)
    {
        if (!is_array($value)) { return $value; }
        if (!array_is_list($value)) { ksort($value); }
        foreach ($value as &$item) { $item = self::canonical($item); }
        return $value;
    }
    private static function fingerprint(string $canonical, array $ring, string $key_id): string
    {
        if (!isset($ring['keys'][$key_id])) { throw new RuntimeException('Request fingerprint key unavailable'); }
        $key = hash_hkdf('sha256', base64_decode($ring['keys'][$key_id], true), 32, 'Mietnivo/import-idempotency/v1');
        return hash_hmac('sha256', $canonical, $key);
    }
    private static function engines(): void
    {
        global $wpdb;
        foreach (['import_batches', 'import_items', 'reading_history', 'readings', 'meter_points', 'meters', 'households'] as $name) {
            $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.tables WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s', DB_NAME, MNVTP_Portal::table($name)));
            if (strtolower((string)$engine) !== 'innodb') { throw new RuntimeException('Transactional tables required'); }
        }
    }
    private static function checked($result): void
    {
        global $wpdb;
        if ($result === false || $wpdb->last_error) { throw new RuntimeException('Import storage failed'); }
    }
    public static function commit($request, array $initial)
    {
        global $wpdb;
        $permission = MNVTP_Import_API::permission($request);
        if (is_wp_error($permission)) { return $permission; }
        if ($request->get_route() !== MNVTP_Import_API::IMPORT_ROUTE) { return MNVTP_Import_API::error('source_route_forbidden', 403); }
        $initial = MNVTP_Import_API::plan($request, true);
        if (is_wp_error($initial)) { return $initial; }
        if ($initial['data']['dry_run']) { return MNVTP_Import_API::preview($initial); }
        if (!$initial['valid']) { return new WP_REST_Response(['dry_run' => false, 'stored' => 0, 'valid' => false, 'results' => $initial['results']], 422); }
        $ring = MNVTP_Crypto::ring(); // No plaintext fallback for machine imports or history.
        self::engines();
        $data = $initial['data'];
        $canonical = wp_json_encode(self::canonical($data));
        $key_id = $ring['active'];
        $hash = self::fingerprint($canonical, $ring, $key_id);
        $token = hash('sha256', $data['source'] . "\0" . $data['batch_id']);
        self::checked($wpdb->query('START TRANSACTION'));
        try {
            self::checked($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (batch_token,source_id,batch_key,request_hash,hash_key_id,cutoff_date,actor_id,app_uuid) VALUES (%s,%s,%s,%s,%s,%s,%d,%s)', MNVTP_Portal::table('import_batches'), $token, $data['source'], $data['batch_id'], $hash, $key_id, $initial['cutoff'], get_current_user_id(), MNVTP_Import_API::application_uuid())));
            $batch = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE batch_token=%s FOR UPDATE', MNVTP_Portal::table('import_batches'), $token));
            if (!$batch || $wpdb->last_error) { throw new RuntimeException('Import ledger unavailable'); }
            if (!hash_equals($batch->request_hash, self::fingerprint($canonical, $ring, $batch->hash_key_id))) { throw new MNVTP_Import_Failure('batch_id_conflict'); }
            if ($batch->committed_at) {
                self::checked($wpdb->query('ROLLBACK'));
                $results = array_map(static fn($index) => ['index' => $index, 'status' => 'already_processed'], array_keys($data['readings']));
                return new WP_REST_Response(['dry_run' => false, 'stored' => 0, 'valid' => true, 'replayed' => true, 'results' => $results], 200);
            }
            // Same row locks as the meter-exchange and manual-reading workflows.
            $points = array_values(array_unique(array_column($initial['rows'], 'point_id')));
            sort($points, SORT_NUMERIC);
            foreach ($points as $point) {
                if (!$point) { throw new MNVTP_Import_Failure('device_not_authorized', 403); }
                self::checked($wpdb->query($wpdb->prepare('UPDATE %i SET id=id WHERE id=%d', MNVTP_Portal::table('meter_points'), $point)));
            }
            // Read again after obtaining locks; preflight is never a write authorization snapshot.
            $plan = MNVTP_Import_API::plan($request, true);
            if (is_wp_error($plan)) { throw new MNVTP_Import_Failure('source_not_authorized', 403); }
            if (!$plan['valid']) { throw new MNVTP_Import_Failure('batch_no_longer_valid'); }
            $new_points = array_values(array_unique(array_column($plan['rows'], 'point_id')));
            sort($new_points, SORT_NUMERIC);
            if ($points !== $new_points) { throw new MNVTP_Import_Failure('device_assignment_changed'); }
            $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
            $results = [];
            foreach ($plan['rows'] as $index => $row) {
                $old = $row['existing'];
                if ($old) {
                    $latest = $wpdb->get_var($wpdb->prepare('SELECT MAX(observed_at) FROM %i WHERE reading_id=%d', MNVTP_Portal::table('import_items'), $old->id));
                    if ($wpdb->last_error) { throw new RuntimeException('Provenance unavailable'); }
                    if ($latest && $row['observed_at'] < $latest) { throw new MNVTP_Import_Failure('stale_observation'); }
                    if ($latest && $row['observed_at'] === $latest && MNVTP_Domain::reading((string)$old->value) !== $row['value']) { throw new MNVTP_Import_Failure('observation_conflict'); }
                }
                $households = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE unit_id=%d AND tenancy_start<=%s AND (tenancy_end IS NULL OR tenancy_end>=%s) LIMIT 2', MNVTP_Portal::table('households'), $row['unit_id'], $plan['cutoff'], $plan['cutoff']));
                if ($wpdb->last_error || count($households) > 1) { throw new MNVTP_Import_Failure('ambiguous_tenancy'); }
                $hid = $households ? (int)$households[0] : 0;
                if ($old && (int)$old->household_id !== $hid) { throw new MNVTP_Import_Failure('reading_assignment_conflict'); }
                if (!$old) {
                    self::checked(MNVTP_Portal::insert('readings', ['household_id' => $hid, 'meter_id' => $row['meter_id'], 'value' => $row['value'], 'read_at' => $plan['cutoff'], 'source' => 'messdienst', 'status' => 'bestaetigt', 'photo_key' => '', 'created_at' => MNVTP_Portal::now()]));
                    $rid = (int)$wpdb->insert_id;
                    $status = 'inserted';
                } elseif (MNVTP_Domain::reading((string)$old->value) !== $row['value']) {
                    self::checked($wpdb->insert(MNVTP_Portal::table('reading_history'), ['reading_id' => $old->id, 'batch_id' => $batch->id, 'previous_payload' => '', 'replaced_at' => MNVTP_Portal::now(), 'actor_id' => get_current_user_id()]));
                    $history_id = (int)$wpdb->insert_id;
                    $snapshot = MNVTP_Crypto::seal(wp_json_encode(['reading' => (array)$old, 'replacement' => ['value' => $row['value'], 'source' => 'messdienst', 'observed_at' => $row['observed_at']]]), 'reading-history/' . $history_id);
                    self::checked($wpdb->update(MNVTP_Portal::table('reading_history'), ['previous_payload' => $snapshot], ['id' => $history_id]));
                    self::checked(MNVTP_Data::update(MNVTP_Portal::table('readings'), ['value' => $row['value'], 'source' => 'messdienst', 'status' => 'bestaetigt', 'photo_key' => ''], ['id' => $old->id]));
                    $rid = (int)$old->id;
                    $status = 'updated';
                } else {
                    $rid = (int)$old->id;
                    $status = 'unchanged';
                }
                self::checked($wpdb->insert(MNVTP_Portal::table('import_items'), ['batch_id' => $batch->id, 'reading_id' => $rid, 'meter_id' => $row['meter_id'], 'device_key_hash' => hash('sha256', $data['readings'][$index]['device_id']), 'result' => $status, 'observed_at' => $row['observed_at'], 'measured_at' => $row['measured_at'], 'measurement_precision' => $row['precision']]));
                $counts[$status]++;
                $results[] = ['index' => $index, 'status' => $status];
            }
            self::checked($wpdb->update(MNVTP_Portal::table('import_batches'), ['inserted_count' => $counts['inserted'], 'updated_count' => $counts['updated'], 'unchanged_count' => $counts['unchanged'], 'committed_at' => MNVTP_Portal::now()], ['id' => $batch->id]));
            self::checked($wpdb->query('COMMIT'));
            return new WP_REST_Response(['dry_run' => false, 'stored' => $counts['inserted'] + $counts['updated'], 'valid' => true, 'replayed' => false, 'counts' => $counts, 'results' => $results], 200);
        } catch (MNVTP_Import_Failure $e) {
            $wpdb->query('ROLLBACK');
            return MNVTP_Import_API::error($e->getMessage(), $e->http_status);
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }
    public static function history(int $reading_id, int $page = 1): array
    {
        if (!current_user_can('mnvtp_manage')) { throw new RuntimeException('Not authorized'); }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE (%d=0 OR reading_id=%d) ORDER BY id DESC LIMIT 10 OFFSET %d', MNVTP_Portal::table('reading_history'), $reading_id, $reading_id, (max(1, min(100000, $page)) - 1) * 10));
        foreach ($rows as $row) {
            $row->snapshot = json_decode(MNVTP_Crypto::open($row->previous_payload, 'reading-history/' . $row->id), true, 16, JSON_THROW_ON_ERROR);
            unset($row->previous_payload);
        }
        return $rows;
    }
}
