<?php

defined('ABSPATH') || exit;
/** Explicit CLI-only maintenance. Never run bulk encryption during a page request. */
final class MNVTP_Migration
{
    public static function run(): array
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            throw new RuntimeException(esc_html__('Die Migration benötigt den geschützten Wartungszugang.', 'mietnivo-tenant-portal'));
        }
        global $wpdb;
        MNVTP_Crypto::ring();
        $result = ['tables' => MNVTP_Data::migrate(),'profiles' => 0];
        foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id IS NOT NULL', MNVTP_Portal::table('households'))) as $row) {
            $uid = (int)$row->user_id;
            $old = get_user_meta($uid, 'mnvtp_account_profile', true);
            if ($old) {
                $plain = MNVTP_Account::decrypt($old, $uid);
                $new = MNVTP_Account::encrypt($plain, $uid);
                if (MNVTP_Account::decrypt($new, $uid) !== $plain) {
                    throw new RuntimeException(esc_html__('Die Profilmigration konnte nicht geprüft werden.', 'mietnivo-tenant-portal'));
                }update_user_meta($uid, 'mnvtp_account_profile', $new);
                $result['profiles']++;
            }
            $u = get_userdata($uid);
            if ($u) {
                $alias = __('Mietpartei ', 'mietnivo-tenant-portal') . $row->id;
                wp_update_user(['ID' => $uid,'display_name' => $alias,'first_name' => '','last_name' => '','nickname' => $alias]);
                if (class_exists('WPSC_Customer')) {
                    $c = WPSC_Customer::get_by_user_id($uid);
                    if ($c && $c->id) {
                            $c->name = $alias;
                            $c->save();
                    }
                }
            }
        }
        if (class_exists('WPSC_Ticket')) {
            foreach ($wpdb->get_col($wpdb->prepare('SELECT ticket_id FROM %i', MNVTP_Portal::table('ticket_links'))) as $tid) {
                $ticket = new WPSC_Ticket((int)$tid);
                if ($ticket->id) {
                    MNVTP_Tickets::link_ticket($ticket);
                }
            }
        }
        $result['files'] = MNVTP_Storage::migrate_files();
        $result['key_id'] = MNVTP_Crypto::key_id();
        update_option('mnvtp_security_migration_report', $result, false);
        MNVTP_Portal::event('security_encryption_migrated');
        return $result;
    }
    public static function rotate(): array
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            throw new RuntimeException(esc_html__('Geschützter Wartungszugang erforderlich.', 'mietnivo-tenant-portal'));
        }
        // Keys are operator-managed read-only configuration, never written by the plugin.
        throw new RuntimeException(esc_html__('Schlüsselwechsel erfolgt offline außerhalb von WordPress. Siehe SECURITY.md; anschließend security-migrate ausführen.', 'mietnivo-tenant-portal'));
    }
    public static function boot(): void
    {
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('openmieterportal security-migrate', static function () {
                try {
                    WP_CLI::line(wp_json_encode(self::run()));
                } catch (Throwable $e) {
                    WP_CLI::error($e->getMessage());
                }
            });
            WP_CLI::add_command('openmieterportal security-rotate', static function () {
                try {
                    WP_CLI::line(wp_json_encode(self::rotate()));
                } catch (Throwable $e) {
                    WP_CLI::error($e->getMessage());
                }
            });
        }
    }
}
