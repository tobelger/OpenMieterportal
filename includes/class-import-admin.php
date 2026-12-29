<?php

defined('ABSPATH') || exit;

/** Operator configuration only. No credential generation or credential copies. */
final class MNVTP_Import_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', static function () {
            add_submenu_page('mietnivo-tenant-portal', __('Zählerdaten-API', 'mietnivo-tenant-portal'), __('Zählerdaten-API', 'mietnivo-tenant-portal'), 'mnvtp_manage', 'mnvtp-import', [self::class, 'page']);
        });
        add_action('admin_post_mnvtp_import_source', [self::class, 'save']);
    }
    private static function authorize(): void
    {
        if (!current_user_can('mnvtp_manage')) {
            wp_die(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'), '', ['response' => 403]);
        }
    }
    public static function save(): void
    {
        self::authorize();
        check_admin_referer('mnvtp_import_source');
        $raw = wp_unslash($_POST);
        try {
            $id = $raw['source_id'] ?? '';
            $uid = $raw['source_user'] ?? '';
            $uuid = $raw['app_uuid'] ?? '';
            $building_text = $raw['building_ids'] ?? '';
            $map_text = $raw['meter_mapping'] ?? '';
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,79}$/D', $id) || !is_string($uid) || !ctype_digit($uid) || !is_string($uuid) || !is_string($building_text) || strlen($building_text) > 2000 || !is_string($map_text) || strlen($map_text) > 100000) {
                throw new InvalidArgumentException();
            }
            $user = get_userdata((int) $uid);
            if (!$user || $user->roles !== [MNVTP_Import_API::ROLE] || !$user->has_cap(MNVTP_Import_API::CAP)) {
                throw new InvalidArgumentException();
            }
            foreach ($user->allcaps as $cap => $enabled) {
                if ($enabled && !in_array($cap, [MNVTP_Import_API::CAP, MNVTP_Import_API::ROLE], true)) {
                    throw new InvalidArgumentException();
                }
            }
            if (!WP_Application_Passwords::get_user_application_password($user->ID, $uuid)) {
                throw new InvalidArgumentException();
            }
            $buildings = [];
            global $wpdb;
            foreach (explode(',', $building_text) as $token) {
                $token = trim($token);
                if (!ctype_digit($token) || (int) $token < 1 || !$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d', MNVTP_Portal::table('buildings'), (int) $token))) {
                    throw new InvalidArgumentException();
                }
                $buildings[] = (int) $token;
            }
            $buildings = array_values(array_unique($buildings));
            $meters = [];
            $assigned = [];
            foreach (preg_split('/\r?\n/', trim($map_text)) as $line) {
                if (!preg_match('/^([A-Za-z0-9][A-Za-z0-9_.:-]{0,79})=([1-9][0-9]{0,17})$/D', trim($line), $match) || isset($meters[$match[1]]) || isset($assigned[$match[2]])) {
                    throw new InvalidArgumentException();
                }
                $building = $wpdb->get_var($wpdb->prepare('SELECT u.building_id FROM %i m INNER JOIN %i p ON p.id=m.point_id AND p.unit_id=m.unit_id INNER JOIN %i u ON u.id=m.unit_id WHERE m.id=%d', MNVTP_Portal::table('meters'), MNVTP_Portal::table('meter_points'), MNVTP_Portal::table('units'), (int) $match[2]));
                if (!in_array((int) $building, $buildings, true)) {
                    throw new InvalidArgumentException();
                }
                $meters[$match[1]] = (int) $match[2];
                $assigned[$match[2]] = true;
                if (count($meters) > 1000) {
                    throw new InvalidArgumentException();
                }
            }
            if ($wpdb->last_error) {
                throw new RuntimeException();
            }
            $sources = get_option('mnvtp_import_sources', []);
            $sources = is_array($sources) ? $sources : [];
            if (count($sources) >= 100 && !isset($sources[$id])) {
                throw new InvalidArgumentException();
            }
            $sources[$id] = ['allow_import' => isset($raw['allow_import']) && $raw['allow_import'] === '1', 'enabled' => isset($raw['enabled']) && $raw['enabled'] === '1', 'user_id' => $user->ID, 'app_uuid' => $uuid, 'building_ids' => $buildings, 'meters' => $meters];
            update_option('mnvtp_import_sources', $sources, false);
            wp_safe_redirect(admin_url('admin.php?page=mnvtp-import&saved=1'));
        } catch (Throwable $e) {
            wp_die(esc_html__('Die Datenquelle konnte nicht gespeichert werden. Bitte Zugang, Gebäude und Gerätezuordnungen prüfen.', 'mietnivo-tenant-portal'), '', ['response' => 400]);
        }
        exit;
    }
    public static function page(): void
    {
        self::authorize();
        global $wpdb;
        $sources = get_option('mnvtp_import_sources', []);
        $sources = is_array($sources) ? $sources : [];
        $selected = isset($_GET['source']) && is_string($_GET['source']) ? sanitize_text_field(wp_unslash($_GET['source'])) : '';
        $item = $sources[$selected] ?? [];
        $map_lines = [];
        foreach (($item['meters'] ?? []) as $external => $meter) {
            $map_lines[] = $external . '=' . $meter;
        }
        ?><div class="wrap"><h1><?php esc_html_e('Zählerdaten-API und Importhistorie', 'mietnivo-tenant-portal'); ?></h1>
        <p><?php esc_html_e('Prüfläufe speichern keine Ablesungen oder Importprotokolle. Erst eine gesondert freigegebene Quelle darf importieren. Geänderte Stichtagswerte werden vor dem Ersetzen verschlüsselt historisiert.', 'mietnivo-tenant-portal'); ?></p>
        <p><code><?php echo esc_html(rest_url('mietnivo/v1/readings/validate')); ?></code></p><p><code><?php echo esc_html(rest_url('mietnivo/v1/readings/import')); ?></code></p>
        <p><?php esc_html_e('Zuerst einen eigenen WordPress-Benutzer mit der Rolle „Zählerdatenquelle“ anlegen und dort ein Anwendungspasswort erstellen. Niemals einen Verwalter- oder Mieterzugang verwenden.', 'mietnivo-tenant-portal'); ?></p>
        <ul><?php foreach ($sources as $id => $source) : ?><li><a href="<?php echo esc_url(add_query_arg(['page' => 'mnvtp-import', 'source' => $id], admin_url('admin.php'))); ?>"><?php echo esc_html($id); ?></a> · <?php echo !empty($source['enabled']) ? esc_html__('aktiv', 'mietnivo-tenant-portal') : esc_html__('gesperrt', 'mietnivo-tenant-portal'); ?></li><?php endforeach; ?></ul>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="mnvtp_import_source"><?php wp_nonce_field('mnvtp_import_source'); ?>
        <p><label for="mnvtp-source-id"><?php esc_html_e('Datenquellenkennung', 'mietnivo-tenant-portal'); ?></label><br><input id="mnvtp-source-id" name="source_id" required maxlength="80" value="<?php echo esc_attr($selected); ?>"></p>
        <p><label for="mnvtp-source-user"><?php esc_html_e('Technischer Benutzer', 'mietnivo-tenant-portal'); ?></label><br><select id="mnvtp-source-user" name="source_user" required><option value=""><?php esc_html_e('Bitte auswählen', 'mietnivo-tenant-portal'); ?></option><?php foreach (get_users(['role' => MNVTP_Import_API::ROLE, 'number' => 100]) as $user) : ?><option value="<?php echo esc_attr((string) $user->ID); ?>" <?php selected((int) ($item['user_id'] ?? 0), $user->ID); ?>><?php echo esc_html($user->user_login); ?></option><?php endforeach; ?></select></p>
        <p><label for="mnvtp-app-uuid"><?php esc_html_e('Vorhandenes Anwendungspasswort', 'mietnivo-tenant-portal'); ?></label><br><select id="mnvtp-app-uuid" name="app_uuid" required><option value=""><?php esc_html_e('Bitte auswählen', 'mietnivo-tenant-portal'); ?></option><?php foreach (get_users(['role' => MNVTP_Import_API::ROLE, 'number' => 100]) as $user) : foreach (WP_Application_Passwords::get_user_application_passwords($user->ID) as $app) : ?><option value="<?php echo esc_attr($app['uuid']); ?>" <?php selected((string) ($item['app_uuid'] ?? ''), $app['uuid']); ?>><?php echo esc_html($user->user_login . ' · ' . $app['name']); ?></option><?php endforeach; endforeach; ?></select></p>
        <p><label for="mnvtp-source-buildings"><?php esc_html_e('Freigegebene Gebäude-IDs, durch Komma getrennt', 'mietnivo-tenant-portal'); ?></label><br><input id="mnvtp-source-buildings" name="building_ids" required class="regular-text" value="<?php echo esc_attr(implode(',', $item['building_ids'] ?? [])); ?>"></p>
        <ul><?php foreach (MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i ORDER BY id LIMIT 1000', MNVTP_Portal::table('buildings'))) as $building) : ?><li><?php echo esc_html($building->id . ': ' . $building->label); ?></li><?php endforeach; ?></ul>
        <p><label for="mnvtp-source-mapping"><?php esc_html_e('Gerätezuordnung: pro Zeile externe Kennung=Portal-Geräte-ID', 'mietnivo-tenant-portal'); ?></label><br><textarea id="mnvtp-source-mapping" name="meter_mapping" rows="12" cols="70" required><?php echo esc_textarea(implode("\n", $map_lines)); ?></textarea></p>
        <p><label><input type="checkbox" name="enabled" value="1" <?php checked(!empty($item['enabled'])); ?>><?php esc_html_e('Datenquelle für Prüfläufe freigeben', 'mietnivo-tenant-portal'); ?></label></p>
        <p><label><input type="checkbox" name="allow_import" value="1" <?php checked(!empty($item['allow_import'])); ?>><?php esc_html_e('Importe und historisierte Aktualisierungen für diese Quelle erlauben', 'mietnivo-tenant-portal'); ?></label></p>
        <?php submit_button(__('Datenquelle speichern', 'mietnivo-tenant-portal')); ?></form><?php self::ledger(); ?></div><?php
    }
    private static function ledger(): void
    {
        self::authorize();
        global $wpdb;
        $page = isset($_GET['import_page']) ? min(100000, max(1, absint($_GET['import_page']))) : 1;
        $reading_id = isset($_GET['reading_id']) ? absint($_GET['reading_id']) : 0;
        $batches = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE committed_at IS NOT NULL ORDER BY id DESC LIMIT 10 OFFSET %d', MNVTP_Portal::table('import_batches'), ($page - 1) * 10));
        ?><h2><?php esc_html_e('Importprotokoll', 'mietnivo-tenant-portal'); ?></h2>
        <table class="widefat striped"><thead><tr><?php foreach ([__('Zeitpunkt', 'mietnivo-tenant-portal'), __('Quelle', 'mietnivo-tenant-portal'), __('Paket', 'mietnivo-tenant-portal'), __('Stichtag', 'mietnivo-tenant-portal'), __('Neu', 'mietnivo-tenant-portal'), __('Aktualisiert', 'mietnivo-tenant-portal'), __('Unverändert', 'mietnivo-tenant-portal')] as $label) : ?><th><?php echo esc_html($label); ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($batches as $batch) : ?><tr><?php foreach ([$batch->committed_at,$batch->source_id,$batch->batch_key,$batch->cutoff_date,$batch->inserted_count,$batch->updated_count,$batch->unchanged_count] as $value) : ?><td><?php echo esc_html((string)$value); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table>
        <p><?php if ($page > 1) : ?><a href="<?php echo esc_url(add_query_arg(['page'=>'mnvtp-import','import_page'=>$page-1],admin_url('admin.php'))); ?>"><?php esc_html_e('Zurück', 'mietnivo-tenant-portal'); ?></a> <?php endif; ?><?php if (count($batches) === 10) : ?><a href="<?php echo esc_url(add_query_arg(['page'=>'mnvtp-import','import_page'=>$page+1],admin_url('admin.php'))); ?>"><?php esc_html_e('Weiter', 'mietnivo-tenant-portal'); ?></a><?php endif; ?></p>
        <h2><?php esc_html_e('Historisierte Zählerstände', 'mietnivo-tenant-portal'); ?></h2>
        <table class="widefat striped"><thead><tr><th><?php esc_html_e('Zeitpunkt', 'mietnivo-tenant-portal'); ?></th><th><?php esc_html_e('Zähler / Ablesung', 'mietnivo-tenant-portal'); ?></th><th><?php esc_html_e('Stichtag', 'mietnivo-tenant-portal'); ?></th><th><?php esc_html_e('Vorheriger Wert', 'mietnivo-tenant-portal'); ?></th><th><?php esc_html_e('Neuer Wert', 'mietnivo-tenant-portal'); ?></th></tr></thead><tbody>
        <?php
        $history_page = isset($_GET['history_page']) ? min(100000, max(1, absint($_GET['history_page']))) : 1;
        $history_rows = MNVTP_Import_Store::history($reading_id, $history_page);
        foreach ($history_rows as $history) {
            $rid = (int)$history->reading_id;
            $meter_id = (int)($history->snapshot['reading']['meter_id'] ?? 0);
            $number = $wpdb->get_var($wpdb->prepare('SELECT number FROM %i WHERE id=%d', MNVTP_Portal::table('meters'), $meter_id));
            ?><tr><td><?php echo esc_html($history->replaced_at); ?></td><td><a href="<?php echo esc_url(add_query_arg(['page'=>'mnvtp-import','reading_id'=>$rid],admin_url('admin.php'))); ?>"><?php echo esc_html((string)($number ?: $rid)); ?></a></td><td><?php echo esc_html((string)($history->snapshot['reading']['read_at'] ?? '')); ?></td><td><?php echo esc_html((string)($history->snapshot['reading']['value'] ?? '')); ?></td><td><?php echo esc_html((string)($history->snapshot['replacement']['value'] ?? '')); ?></td></tr><?php
        }
        ?></tbody></table><p>
        <?php if ($history_page > 1) : ?><a href="<?php echo esc_url(add_query_arg(['page'=>'mnvtp-import','reading_id'=>$reading_id,'history_page'=>$history_page-1],admin_url('admin.php'))); ?>"><?php esc_html_e('Zurück', 'mietnivo-tenant-portal'); ?></a> <?php endif; ?>
        <?php if (count($history_rows) === 10) : ?><a href="<?php echo esc_url(add_query_arg(['page'=>'mnvtp-import','reading_id'=>$reading_id,'history_page'=>$history_page+1],admin_url('admin.php'))); ?>"><?php esc_html_e('Weiter', 'mietnivo-tenant-portal'); ?></a><?php endif; ?></p><?php
    }

}
