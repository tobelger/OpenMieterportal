<?php

defined('ABSPATH') || exit;

/** One-way, idempotent upgrade of the pre-directory identifiers. */
final class MNVTP_Compat
{
    public static function configuration(): void
    {
        foreach (['KEY_FILE', 'PRIVATE_DIR', 'PUBLIC_ROOT', 'FILE'] as $suffix) {
            if (!defined('MNVTP_' . $suffix) && defined('BPM_' . $suffix)) {
                define('MNVTP_' . $suffix, constant('BPM_' . $suffix));
            }
        }
    }
    public static function table_prefix(): string
    {
        global $wpdb;
        // Legacy physical names stay stable: no table rename or ciphertext-context change.
        $legacy = get_option('bpm_schema_version', false) !== false || get_option('mnvtp_legacy_tables', false);
        return $wpdb->prefix . ($legacy ? 'bpm_' : 'mnvtp_');
    }
    public static function migrate(): void
    {
        global $wpdb;
        if (get_option('mnvtp_identifiers_migrated', false) || get_option('bpm_schema_version', false) === false) {
            return;
        }
        $wpdb->query('START TRANSACTION');
        try {
            $options = $wpdb->get_results($wpdb->prepare('SELECT option_name,option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('bpm_') . '%'));
            foreach ($options as $row) {
                $new = 'mnvtp_' . substr($row->option_name, 4);
                if (get_option($new, null) === null && !add_option($new, maybe_unserialize($row->option_value), '', false)) {
                    throw new RuntimeException('Option migration failed.');
                }
            }
            // Preserve user IDs and values; encrypted profiles are bound to UID, not meta key.
            if ($wpdb->query($wpdb->prepare('UPDATE %i SET meta_key=CONCAT(%s,SUBSTRING(meta_key,5)) WHERE meta_key LIKE %s', $wpdb->usermeta, 'mnvtp_', $wpdb->esc_like('bpm_') . '%')) === false) {
                throw new RuntimeException('Profile identifier migration failed.');
            }
            foreach (wp_roles()->roles as $name => $role) {
                $object = get_role($name);
                if (!empty($role['capabilities']['bpm_manage'])) {
                    $object->add_cap('mnvtp_manage');
                }
            }
            if (get_role('bpm_tenant')) {
                add_role('mnvtp_tenant', 'Mieter', get_role('bpm_tenant')->capabilities);
                do {
                    $users = get_users(['role' => 'bpm_tenant', 'number' => 100]);
                    foreach ($users as $user) {
                        $user->add_role('mnvtp_tenant');
                        $user->remove_role('bpm_tenant');
                    }
                } while (count($users) === 100);
            }
            update_option('mnvtp_legacy_tables', true, false);
            update_option('mnvtp_identifiers_migrated', true, false);
            if ($wpdb->last_error || $wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Identifier migration failed.');
            }
            wp_clear_scheduled_hook('bpm_expire_access');
            wp_clear_scheduled_hook('bpm_account_digest');
            wp_cache_flush();
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            wp_cache_flush();
            throw $e;
        }
    }
}
