<?php

defined('ABSPATH') || exit;

/** Apartment and meter administration, independent of a tenancy/account. */
final class MNVTP_Units_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', static function () {
            add_submenu_page('mietnivo-tenant-portal', __('Wohnungen und Zähler', 'mietnivo-tenant-portal'), __('Wohnungen', 'mietnivo-tenant-portal'), 'mnvtp_manage', 'mnvtp-units', [self::class, 'render']);
        }, 15);
        add_action('admin_enqueue_scripts', static function ($hook) {
            if (str_ends_with($hook, '_page_mnvtp-units')) {
                wp_enqueue_style('mnvtp-admin', plugins_url('assets/portal.css', MNVTP_FILE), [], MNVTP_VERSION);
            }
        });
    }
    public static function url(int $mnvtp_unit = 0): string
    {
        return add_query_arg(array_filter(['page' => 'mnvtp-units', 'unit_id' => $mnvtp_unit]), admin_url('admin.php'));
    }
    private static function require_manager(): void
    {
        if (!MNVTP_Portal::manager()) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
    }
    private static function text(array $data, string $mnvtp_key, int $max): string
    {
        $text = sanitize_text_field((string)($data[$mnvtp_key] ?? ''));
        if ($text === '' || mb_strlen($text) > $max) {
            throw new InvalidArgumentException(esc_html__('Bitte alle Pflichtfelder in der erlaubten Länge ausfüllen.', 'mietnivo-tenant-portal'));
        }
        return $text;
    }
    public static function save_unit(int $id, array $data): void
    {
        self::require_manager();
        global $wpdb;
        $u = MNVTP_Portal::unit($id);
        $mnvtp_label = self::text($data, 'unit_name', 190);
        $reference = self::text($data, 'unit_reference', 100);
        if (mb_strlen($u->address . ' · ' . $mnvtp_label) > 190) {
            throw new InvalidArgumentException(esc_html__('Die Wohnungsbezeichnung ist zusammen mit der Anschrift zu lang.', 'mietnivo-tenant-portal'));
        }
        if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE reference=%s AND id<>%d', MNVTP_Portal::table('units'), $reference, $id))) {
            throw new InvalidArgumentException(esc_html__('Diese Wohnungsnummer ist bereits vergeben.', 'mietnivo-tenant-portal'));
        }
        $wpdb->query('START TRANSACTION');
        try {
            if (
                MNVTP_Data::update(MNVTP_Portal::table('units'), ['label' => $mnvtp_label,'reference' => $reference], ['id' => $id]) === false ||
                MNVTP_Data::update(MNVTP_Portal::table('households'), ['unit_label' => $u->address . ' · ' . $mnvtp_label], ['unit_id' => $id]) === false
            ) {
                throw new RuntimeException(esc_html__('Die Wohnung konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
            MNVTP_Portal::event('unit_updated', 0, $id);
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('Die Wohnung konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }
    public static function save_meter(int $unit_id, array $data): int
    {
        return MNVTP_Meters::save_apartment_device($unit_id, $data);
    }
    public static function assign_meter(int $unit_id, int $meter_id): void
    {
        MNVTP_Meters::legacy_assign($unit_id, $meter_id);
    }
    public static function action(string $operation): void
    {
        self::require_manager();
        check_admin_referer('mnvtp_' . $operation);
        $id = absint($_POST['unit_id'] ?? 0);
        $data = wp_unslash($_POST);
        if ($operation === 'unit_update') {
            self::save_unit($id, $data);
        } elseif ($operation === 'unit_meter_save') {
            self::save_meter($id, $data);
        } elseif ($operation === 'unit_meter_assign') {
            self::assign_meter($id, absint($data['meter_id'] ?? 0));
        } elseif ($operation === 'point_save') {
            MNVTP_Meters::save_point($id, absint($data['point_id'] ?? 0), $data);
        } elseif ($operation === 'device_save') {
            MNVTP_Meters::save_device($id, absint($data['point_id'] ?? 0), $data);
        } elseif ($operation === 'device_exchange') {
            MNVTP_Meters::exchange($id, absint($data['point_id'] ?? 0), $data);
        } else {
            throw new InvalidArgumentException(esc_html__('Unbekannte Aktion.', 'mietnivo-tenant-portal'));
        }
        wp_safe_redirect(add_query_arg('mnvtp_done', 1, self::url($id)));
        exit;
    }
    public static function render(): void
    {
        if (!MNVTP_Portal::manager()) {
            wp_die(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        global $wpdb;
        $id = absint($_GET['unit_id'] ?? 0);
        ?><div class="wrap mnvtp-admin mnvtp-portal"><h1><?php echo esc_html__('Wohnungen und Zähler', 'mietnivo-tenant-portal'); ?></h1><?php if (isset($_GET['mnvtp_done'])) :
    ?><div class="notice notice-success"><p><?php echo esc_html__('Die Angaben wurden gespeichert.', 'mietnivo-tenant-portal'); ?></p></div><?php
        endif; ?><?php
if (isset($_GET['mnvtp_migration_report'])) {
    $report = get_option('mnvtp_meter_points_migration_report');
    if ($report) {
        echo '<div class="notice notice-success"><p>' . esc_html__('Übernahme geprüft:', 'mietnivo-tenant-portal') . ' ' . (int)$report['devices'] . esc_html__(' Geräte und ', 'mietnivo-tenant-portal') . (int)$report['readings'] . (' ' . esc_html__('Ablesungen einschließlich Testdaten unverändert erhalten.', 'mietnivo-tenant-portal') . '</p></div>');
    }
}
if ($id) {
    try {
        $u = MNVTP_Portal::unit($id);
    } catch (InvalidArgumentException $e) {
        wp_die(esc_html($e->getMessage()), '', ['response' => 404]);
    }
    $mnvtp_meters = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE unit_id=%d ORDER BY label,number', MNVTP_Portal::table('meters'), $id));
    ?><p><a href="<?php echo  esc_url(self::url()) ?>"><?php echo esc_html__('← Alle Wohnungen', 'mietnivo-tenant-portal'); ?></a> · <a href="<?php echo  esc_url(add_query_arg(['page' => 'mietnivo-tenant-portal','mnvtp_unit' => $id], admin_url('admin.php'))) ?>"><?php echo esc_html__('Mietverhältnisse dieser Wohnung anzeigen', 'mietnivo-tenant-portal'); ?></a></p>
            <section class="mnvtp-card"><h2><?php echo esc_html__('Wohnung bearbeiten', 'mietnivo-tenant-portal'); ?></h2><p><strong><?php echo  esc_html($u->building_label) ?></strong><br><?php echo  esc_html($u->address) ?></p>
            <form method="post" action="<?php echo  esc_url(admin_url('admin-post.php')) ?>"><?php MNVTP_Portal::form('unit_update'); ?><input type="hidden" name="unit_id" value="<?php echo (int) $id ?>"><label><?php echo esc_html__('Wohnungsnummer', 'mietnivo-tenant-portal'); ?><input name="unit_reference" maxlength="100" required value="<?php echo  esc_attr($u->reference) ?>"></label><label><?php echo esc_html__('Wohnungsbezeichnung', 'mietnivo-tenant-portal'); ?><input name="unit_name" maxlength="190" required value="<?php echo  esc_attr($u->label) ?>"></label><button type="submit"><?php echo esc_html__('Wohnung speichern', 'mietnivo-tenant-portal'); ?></button></form></section>
            <?php require __DIR__ . '/view-meter-points-admin.php'; ?>
            <?php $unassigned = MNVTP_Data::rows($wpdb->prepare('SELECT m.* FROM %i m WHERE (m.unit_id IS NULL OR m.unit_id=0) AND m.household_id=0 AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.meter_id=m.id) ORDER BY m.label,m.number', MNVTP_Portal::table('meters'), MNVTP_Portal::table('readings'))); if ($unassigned) : ?>
            <section class="mnvtp-card"><h2><?php echo esc_html__('Vorhandenen freien Zähler zuordnen', 'mietnivo-tenant-portal'); ?></h2><form method="post" action="<?php echo  esc_url(admin_url('admin-post.php')) ?>"><?php MNVTP_Portal::form('unit_meter_assign'); ?><input type="hidden" name="unit_id" value="<?php echo (int) $id ?>"><label><?php echo esc_html__('Zähler', 'mietnivo-tenant-portal'); ?><select name="meter_id" required><?php foreach ($unassigned as $m) :
                ?><option value="<?php echo  (int)$m->id ?>"><?php echo  esc_html($m->label . ' · ' . $m->number) ?></option><?php
                                          endforeach; ?></select></label><button type="submit"><?php echo esc_html__('Zähler zuordnen', 'mietnivo-tenant-portal'); ?></button></form></section><?php
            endif;
} else {
    $bid = absint($_GET['building_id'] ?? 0);
    $buildings = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i ORDER BY address', MNVTP_Portal::table('buildings')));
    ?><form method="get" action="<?php echo  esc_url(admin_url('admin.php')) ?>"><input type="hidden" name="page" value="mnvtp-units"><label><?php echo esc_html__('Gebäude', 'mietnivo-tenant-portal'); ?><select name="building_id"><option value="0"><?php echo esc_html__('Alle Gebäude', 'mietnivo-tenant-portal'); ?></option><?php foreach ($buildings as $b) :
    ?><option value="<?php echo  (int)$b->id ?>" <?php echo  selected($bid, $b->id, false) ?>><?php echo  esc_html($b->label) ?></option><?php
    endforeach; ?></select></label><button><?php echo esc_html__('Wohnungen anzeigen', 'mietnivo-tenant-portal'); ?></button></form>
            <?php $sql = 'SELECT u.*,b.label AS building_label,b.address,(SELECT COUNT(*) FROM ' . MNVTP_Portal::table('meter_points') . ' p WHERE p.unit_id=u.id) AS point_count,(SELECT COUNT(*) FROM ' . MNVTP_Portal::table('meters') . ' m WHERE m.unit_id=u.id) AS meter_count FROM ' . MNVTP_Portal::table('units') . ' u JOIN ' . MNVTP_Portal::table('buildings') . ' b ON b.id=u.building_id';
            if ($bid) {
                $sql .= $wpdb->prepare(' WHERE b.id=%d', $bid);
            }$units = MNVTP_Data::rows($sql . ' ORDER BY b.address,u.label,u.id', OBJECT, MNVTP_Portal::table('units')); // Explicit outer table: SELECT contains count subqueries.
            ?>
            <div class="mnvtp-table-scroll"><table><thead><tr><th><?php echo esc_html__('Gebäude', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Wohnung', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Wohnungsnummer', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Messstellen', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Geräte', 'mietnivo-tenant-portal'); ?></th></tr></thead><tbody><?php foreach ($units as $u) :
                ?><tr><td><?php echo  esc_html($u->building_label) ?></td><td><a href="<?php echo  esc_url(self::url((int)$u->id)) ?>"><?php echo  esc_html($u->label) ?> <?php echo esc_html__( '– bearbeiten', 'mietnivo-tenant-portal' ); ?></a></td><td><?php echo  esc_html($u->reference) ?></td><td><?php echo  (int)$u->point_count ?></td><td><?php echo  (int)$u->meter_count ?></td></tr><?php
                                                                endforeach; ?></tbody></table></div><?php
}
        echo '</div>';
    }
}
