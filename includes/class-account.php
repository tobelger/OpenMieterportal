<?php

defined('ABSPATH') || exit;

/** Tenant-owned account details; contract records remain managed separately. */
final class MNVTP_Account
{
    private static function owner(object $mnvtp_h): int
    {
        $uid = get_current_user_id();
        if (!$uid || (int)$mnvtp_h->user_id !== $uid || !MNVTP_Portal::can_access($mnvtp_h)) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        return $uid;
    }
    public static function boot(): void
    {
        add_action('mnvtp_account_digest', [self::class,'digest']);
        add_action('init', static function () {
            if (!wp_next_scheduled('mnvtp_account_digest')) {
                wp_schedule_event(time() + 300, 'hourly', 'mnvtp_account_digest');
            }
        });
    }

    public static function install(): void
    {
        global $wpdb;
        dbDelta('CREATE TABLE ' . MNVTP_Portal::table('notification_queue') . " (\nid bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY household_id (household_id)\n) " . $wpdb->get_charset_collate() . ';');
    }
    public static function encrypt(array $data, int $uid = 0): string
    {
        return MNVTP_Crypto::seal(wp_json_encode($data), 'profile/' . $uid);
    }
    public static function decrypt(string $encoded, int $uid = 0): array
    {
        if (!MNVTP_Crypto::sealed($encoded)) {
            throw new RuntimeException(esc_html__('Alte Profildaten müssen vor diesem Upgrade offline migriert werden. Siehe SECURITY.md.', 'mietnivo-tenant-portal'));
        }
        return json_decode(MNVTP_Crypto::open($encoded, 'profile/' . $uid), true, 32, JSON_THROW_ON_ERROR);
    }
    public static function profile(object $mnvtp_h): array
    {
        global $wpdb;
        $saved = get_user_meta((int)$mnvtp_h->user_id, 'mnvtp_account_profile', true);
        if ($saved) {
            return self::decrypt($saved, (int)$mnvtp_h->user_id);
        }
        $address = $mnvtp_h->unit_id ? (MNVTP_Portal::unit((int)$mnvtp_h->unit_id)->address ?? '') : '';
        if (!$address) {
            $address = explode(' · ', $mnvtp_h->unit_label)[0];
        }
        return ['address' => $address,'phone' => '','holder' => '','iban' => '','bic' => ''];
    }
    public static function iban(string $mnvtp_value): string
    {
        $iban = strtoupper(preg_replace('/\s+/u', '', $mnvtp_value));
        // ISO country lengths, including all SEPA countries. Validate MOD-97 as well.
        $lengths = ['AL' => 28,'AD' => 24,'AT' => 20,'AZ' => 28,'BH' => 22,'BE' => 16,'BA' => 20,'BR' => 29,'BG' => 22,'CR' => 22,'HR' => 21,'CY' => 28,'CZ' => 24,'DK' => 18,'DO' => 28,'EE' => 20,'FO' => 18,'FI' => 18,'FR' => 27,'GE' => 22,'DE' => 22,'GI' => 23,'GR' => 27,'GL' => 18,'GT' => 28,'HU' => 28,'IS' => 26,'IE' => 22,'IL' => 23,'IT' => 27,'JO' => 30,'KZ' => 20,'XK' => 20,'KW' => 30,'LV' => 21,'LB' => 28,'LI' => 21,'LT' => 20,'LU' => 20,'MT' => 31,'MR' => 27,'MU' => 30,'MD' => 24,'MC' => 27,'ME' => 22,'NL' => 18,'MK' => 19,'NO' => 15,'PK' => 24,'PS' => 29,'PL' => 28,'PT' => 25,'QA' => 29,'RO' => 24,'SM' => 27,'SA' => 24,'RS' => 22,'SK' => 24,'SI' => 19,'ES' => 24,'SE' => 24,'CH' => 21,'TN' => 24,'TR' => 26,'AE' => 23,'GB' => 22,'UA' => 29,'VA' => 22,'BY' => 28,'SV' => 28,'LC' => 32,'SC' => 31,'ST' => 25,'TL' => 23,'IQ' => 23,'BI' => 27,'DJ' => 27,'RU' => 33,'SO' => 23,'LY' => 25,'SD' => 18,'NI' => 28,'MN' => 20,'FK' => 18,'OM' => 23,'YE' => 30];
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/D', $iban) || strlen($iban) !== ($lengths[substr($iban, 0, 2)] ?? 0)) {
            throw new InvalidArgumentException(esc_html__('Bitte eine gültige IBAN eingeben.', 'mietnivo-tenant-portal'));
        }
        $rotated = substr($iban, 4) . substr($iban, 0, 4);
        $mod = 0;
        foreach (str_split($rotated) as $char) {
            $number = ctype_alpha($char) ? (string)(ord($char) - 55) : $char;
            foreach (str_split($number) as $digit) {
                $mod = ($mod * 10 + (int)$digit) % 97;
            }
        }
        if ($mod !== 1) {
            throw new InvalidArgumentException(esc_html__('Die Prüfziffer der IBAN stimmt nicht.', 'mietnivo-tenant-portal'));
        }
        return $iban;
    }
    public static function validate_profile(array $data): array
    {
        $profile = [];
        foreach (['address' => 500,'phone' => 50,'holder' => 190,'iban' => 50,'bic' => 11] as $field => $max) {
            $mnvtp_value = trim((string)($data[$field] ?? ''));
            if (mb_strlen($mnvtp_value) > $max) {
                throw new InvalidArgumentException(esc_html__('Eine Profilangabe ist zu lang.', 'mietnivo-tenant-portal'));
            }$profile[$field] = $field === 'address' ? sanitize_textarea_field($mnvtp_value) : sanitize_text_field($mnvtp_value);
        }
        if ($profile['address'] === '' || $profile['holder'] === '') {
            throw new InvalidArgumentException(esc_html__('Bitte Anschrift und Kontoinhaber ausfüllen.', 'mietnivo-tenant-portal'));
        }
        $profile['iban'] = self::iban($profile['iban']);
        $profile['bic'] = strtoupper($profile['bic']);
        if ($profile['bic'] !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $profile['bic'])) {
            throw new InvalidArgumentException(esc_html__('Bitte eine gültige BIC eingeben oder das optionale Feld leer lassen.', 'mietnivo-tenant-portal'));
        }
        return $profile;
    }
    public static function save_profile(object $mnvtp_h, array $data): void
    {
        $uid = self::owner($mnvtp_h);
        $profile = self::validate_profile($data);
        $old = self::profile($mnvtp_h);
        $bank_changed = false;
        foreach (['holder','iban','bic'] as $field) {
            if (($old[$field] ?? '') !== $profile[$field]) {
                $bank_changed = true;
            }
        }
        if ($bank_changed && !wp_check_password((string)($data['current_password'] ?? ''), get_userdata($uid)->user_pass, $uid)) {
            throw new InvalidArgumentException(esc_html__('Bitte bestätigen Sie die Änderung der Bankverbindung mit Ihrem aktuellen Passwort.', 'mietnivo-tenant-portal'));
        }
        update_user_meta($uid, 'mnvtp_account_profile', self::encrypt($profile, $uid));
        if ($bank_changed) {
            MNVTP_Portal::event('account_bank_updated', (int)$mnvtp_h->id);
            if (!MNVTP_Portal::mail(get_userdata($uid)->user_email, __('Mieterportal: Bankverbindung geändert', 'mietnivo-tenant-portal'), __('Die Bankverbindung Ihres Mieterzugangs wurde geändert. Falls Sie die Änderung nicht veranlasst haben, melden Sie sich bitte umgehend bei der Verwaltung und ändern Sie Ihr Passwort. Es werden keine Bankdaten per E-Mail versendet.', 'mietnivo-tenant-portal'))) {
                MNVTP_Portal::event('mail_failed', (int)$mnvtp_h->id);
            }
        }
        MNVTP_Portal::event('account_profile_updated', (int)$mnvtp_h->id);
        MNVTP_Portal::notify((int)$mnvtp_h->id, false);
    }
    private static function locked(int $uid, callable $fn)
    {
        $mnvtp_key = 'mnvtp_account_lock_' . $uid;
        $mnvtp_value = time() . ':' . bin2hex(random_bytes(12));
        $old = get_option($mnvtp_key);
        if ($old && (int)$old < time() - 120) {
            global $wpdb;
            $wpdb->delete($wpdb->options, ['option_name' => $mnvtp_key,'option_value' => $old]);
            wp_cache_delete($mnvtp_key, 'options');
        }
        // option_name has a database UNIQUE constraint; usermeta does not.
        if (!add_option($mnvtp_key, $mnvtp_value, '', false)) {
            throw new RuntimeException(esc_html__('Eine Kontoänderung läuft bereits. Bitte versuchen Sie es gleich erneut.', 'mietnivo-tenant-portal'));
        }
        try {
            return $fn();
        } finally {
            if (get_option($mnvtp_key) === $mnvtp_value) {
                delete_option($mnvtp_key);
            }
        }
    }
    public static function pending(int $uid): ?array
    {
        $mnvtp_p = get_user_meta($uid, 'mnvtp_pending_email', true);
        return is_array($mnvtp_p) && ($mnvtp_p['expires'] ?? 0) > time() ? $mnvtp_p : null;
    }
    public static function request_email(object $mnvtp_h, string $email, string $password): void
    {
        $uid = self::owner($mnvtp_h);
        $user = get_userdata($uid);
        $email = trim($email);
        if (!is_email($email) || strlen($email) > 190) {
            throw new InvalidArgumentException(esc_html__('Bitte eine gültige E-Mail-Adresse eingeben.', 'mietnivo-tenant-portal'));
        }
        if (strcasecmp($user->user_email, $email) === 0) {
            throw new InvalidArgumentException(esc_html__('Diese E-Mail-Adresse ist bereits bestätigt.', 'mietnivo-tenant-portal'));
        }
        if (!wp_check_password($password, $user->user_pass, $uid)) {
            throw new InvalidArgumentException(esc_html__('Das aktuelle Passwort stimmt nicht.', 'mietnivo-tenant-portal'));
        }
        if (email_exists($email)) {
            throw new InvalidArgumentException(esc_html__('Diese E-Mail-Adresse kann nicht verwendet werden.', 'mietnivo-tenant-portal'));
        }
        self::locked($uid, static function () use ($uid, $mnvtp_h, $email) {
            $mnvtp_last = get_user_meta($uid, 'mnvtp_email_requested_at', true);
            if ($mnvtp_last && (int)$mnvtp_last > time() - 60) {
                throw new InvalidArgumentException(esc_html__('Bitte warten Sie eine Minute, bevor Sie einen neuen Bestätigungslink anfordern.', 'mietnivo-tenant-portal'));
            }
            $old = get_user_meta($uid, 'mnvtp_pending_email', true);
            $token = bin2hex(random_bytes(32));
            update_user_meta($uid, 'mnvtp_pending_email', ['email' => $email,'hash' => hash('sha256', $token),'expires' => time() + DAY_IN_SECONDS]);
            $url = MNVTP_Portal::url() . '#email-bestaetigen=' . $token;
            $sent = MNVTP_Portal::mail($email, __('Mieterportal: Neue E-Mail-Adresse bestätigen', 'mietnivo-tenant-portal'), "Sie möchten diese E-Mail-Adresse für Ihren Mieterzugang verwenden. Öffnen Sie den folgenden Link, melden Sie sich mit Ihrem bisherigen Konto an und bestätigen Sie die Änderung im Profil:\n\n$url\n\nDer Link ist 24 Stunden gültig und kann nur einmal verwendet werden. Bis zur Bestätigung bleibt Ihre bisherige E-Mail-Adresse aktiv. Wenn Sie die Änderung nicht angefordert haben, verwenden Sie den Link nicht.");
            if (!$sent) {
                if ($old) {
                    update_user_meta($uid, 'mnvtp_pending_email', $old);
                } else {
                    delete_user_meta($uid, 'mnvtp_pending_email');
                }
                throw new RuntimeException(esc_html__('Die Bestätigungsmail konnte nicht versendet werden. Ihre bisherige E-Mail-Adresse bleibt aktiv.', 'mietnivo-tenant-portal'));
            }
            update_user_meta($uid, 'mnvtp_email_requested_at', time());
            MNVTP_Portal::event('account_email_requested', (int)$mnvtp_h->id);
        });
    }
    public static function confirm_email(object $mnvtp_h, string $token): void
    {
        $uid = self::owner($mnvtp_h);
        self::locked($uid, static function () use ($uid, $mnvtp_h, $token) {
            $mnvtp_p = self::pending($uid);
            if (!$mnvtp_p || !preg_match('/^[a-f0-9]{64}$/D', $token) || !hash_equals($mnvtp_p['hash'], hash('sha256', $token))) {
                throw new InvalidArgumentException(esc_html__('Der Bestätigungslink ist ungültig oder abgelaufen. Fordern Sie im Profil einen neuen Link an.', 'mietnivo-tenant-portal'));
            }
            if (email_exists($mnvtp_p['email'])) {
                throw new InvalidArgumentException(esc_html__('Diese E-Mail-Adresse kann nicht mehr verwendet werden.', 'mietnivo-tenant-portal'));
            }
            $result = wp_update_user(['ID' => $uid,'user_email' => $mnvtp_p['email']]);
            if (is_wp_error($result)) {
                throw new RuntimeException(esc_html__('Die E-Mail-Adresse konnte nicht geändert werden.', 'mietnivo-tenant-portal'));
            }
            delete_user_meta($uid, 'mnvtp_pending_email');
            global $wpdb;
            MNVTP_Data::update(MNVTP_Portal::table('households'), ['expected_email' => $mnvtp_p['email']], ['id' => (int)$mnvtp_h->id]);
            MNVTP_Portal::event('account_email_confirmed', (int)$mnvtp_h->id);
        });
    }
    public static function frequency(int $uid): string
    {
        $mnvtp_value = get_user_meta($uid, 'mnvtp_notice_frequency', true);
        return in_array($mnvtp_value, ['daily','weekly'], true) ? $mnvtp_value : 'immediate';
    }
    public static function save_settings(object $mnvtp_h, string $mnvtp_value): void
    {
        $uid = self::owner($mnvtp_h);
        if (!in_array($mnvtp_value, ['immediate','daily','weekly'], true)) {
            throw new InvalidArgumentException(esc_html__('Bitte eine gültige Häufigkeit auswählen.', 'mietnivo-tenant-portal'));
        }
        update_user_meta($uid, 'mnvtp_notice_frequency', $mnvtp_value);
        MNVTP_Portal::event('account_settings_updated', (int)$mnvtp_h->id);
    }
    public static function notify(int $mnvtp_hid): void
    {
        global $wpdb;
        if ($wpdb->insert(MNVTP_Portal::table('notification_queue'), ['household_id' => $mnvtp_hid,'created_at' => MNVTP_Portal::now()]) === false) {
            throw new RuntimeException(esc_html__('Der Benachrichtigungshinweis konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
        }
        // The cron worker also retries failed immediate deliveries.
        $mnvtp_h = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('households'), $mnvtp_hid));
        if ($mnvtp_h && self::frequency((int)$mnvtp_h->user_id) === 'immediate') {
            self::digest($mnvtp_hid);
        }
    }
    public static function digest(int $only = 0): void
    {
        global $wpdb;
        $mnvtp_key = 'mnvtp_digest_lock';
        $lock = time() . ':' . bin2hex(random_bytes(8));
        $old = get_option($mnvtp_key);
        if ($old && (int)$old < time() - 600) {
            delete_option($mnvtp_key);
        }
        if (!add_option($mnvtp_key, $lock, '', false)) {
            return;
        }
        try {
            $groups = MNVTP_Data::rows('SELECT household_id,MAX(id) max_id,MIN(created_at) first_at,COUNT(*) count FROM ' . MNVTP_Portal::table('notification_queue') . ($only ? $wpdb->prepare(' WHERE household_id=%d', $only) : '') . ' GROUP BY household_id');
            foreach ($groups as $g) {
                $mnvtp_h = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('households'), $g->household_id));
                if (!$mnvtp_h || !MNVTP_Portal::can_access($mnvtp_h) || !$mnvtp_h->user_id) {
                    continue;
                }
                $f = self::frequency((int)$mnvtp_h->user_id);
                $delay = ['immediate' => 0,'daily' => DAY_IN_SECONDS,'weekly' => 7 * DAY_IN_SECONDS][$f];
                if (strtotime($g->first_at . ' UTC') + $delay > time()) {
                    continue;
                }
                $user = get_userdata((int)$mnvtp_h->user_id);
                if (!$user) {
                    continue;
                }
                // Persistent demo accounts intentionally never send real notifications.
                $ok = str_starts_with($mnvtp_h->reference, 'DEMO-') || MNVTP_Portal::mail($user->user_email, __('Neue Information im Mieterportal', 'mietnivo-tenant-portal'), __('Im Mieterportal liegen neue Informationen für Ihre Mietpartei bereit. Bitte melden Sie sich an:
', 'mietnivo-tenant-portal') . MNVTP_Portal::url() . __('

Diese E-Mail enthält keine Nachrichtentexte, Bankdaten oder Dokumente.', 'mietnivo-tenant-portal'));
                if ($ok) {
                    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE household_id=%d AND id<=%d', MNVTP_Portal::table('notification_queue'), $mnvtp_h->id, $g->max_id));
                    MNVTP_Portal::event('account_digest_sent', (int)$mnvtp_h->id);
                } else {
                    MNVTP_Portal::event('mail_failed', (int)$mnvtp_h->id);
                }
            }
        } finally {
            if (get_option($mnvtp_key) === $lock) {
                delete_option($mnvtp_key);
            }
        }
    }
    public static function action(string $operation, object $mnvtp_h): bool
    {
        if (!str_starts_with($operation, 'account_')) {
            return false;
        }
        check_admin_referer('mnvtp_' . $operation);
        if ($operation === 'account_profile') {
            self::save_profile($mnvtp_h, wp_unslash($_POST));
        } elseif ($operation === 'account_settings') {
            self::save_settings($mnvtp_h, sanitize_key(wp_unslash($_POST['frequency'] ?? '')));
        } elseif ($operation === 'account_email') {
            // Preserve the exact unslashed password for wp_check_password; sanitizing it would change valid credentials.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            self::request_email($mnvtp_h, sanitize_email(wp_unslash($_POST['email'] ?? '')), (string)wp_unslash($_POST['current_password'] ?? ''));
        } elseif ($operation === 'account_email_confirm') {
            self::confirm_email($mnvtp_h, sanitize_text_field(wp_unslash($_POST['email_token'] ?? '')));
        } elseif ($operation === 'account_email_cancel') {
            $uid = self::owner($mnvtp_h);
            self::locked($uid, static fn()=>delete_user_meta($uid, 'mnvtp_pending_email'));
        } else {
            throw new InvalidArgumentException(esc_html__('Unbekannte Kontoaktion.', 'mietnivo-tenant-portal'));
        }
        $tab = $operation === 'account_settings' ? 'mnvtp-settings' : 'mnvtp-account-profile';
        wp_safe_redirect(add_query_arg('mnvtp_done', '1', MNVTP_Portal::url()) . '#' . $tab);
        exit;
    }
    public static function admin_card(object $mnvtp_h): void
    {
        if (!MNVTP_Portal::manager() || !$mnvtp_h->user_id) {
            return;
        }
        $mnvtp_p = self::profile($mnvtp_h);
        $user = get_userdata((int)$mnvtp_h->user_id);
        echo '<section class="mnvtp-card"><h2>' . esc_html__('Kontaktdaten und Bankverbindung', 'mietnivo-tenant-portal') . '</h2><p>' . esc_html__('Von der Mietpartei gepflegte Angaben. Änderungen werden unmittelbar übernommen; eine Bankangabe erteilt kein SEPA-Lastschriftmandat.', 'mietnivo-tenant-portal') . '</p><dl class="mnvtp-data">';
        foreach (['address' => __('Anschrift', 'mietnivo-tenant-portal'),'phone' => __('Telefon', 'mietnivo-tenant-portal'),'holder' => __('Kontoinhaber', 'mietnivo-tenant-portal'),'iban' => 'IBAN','bic' => 'BIC'] as $k => $mnvtp_label) {
            echo '<dt>' . esc_html($mnvtp_label) . '</dt><dd>' . nl2br(esc_html($mnvtp_p[$k] ?: esc_html__('Noch nicht hinterlegt', 'mietnivo-tenant-portal'))) . '</dd>';
        }
        echo '<dt>' . esc_html__('Bestätigte E-Mail-Adresse', 'mietnivo-tenant-portal') . '</dt><dd>' . esc_html($user->user_email) . '</dd></dl></section>';
    }
}
