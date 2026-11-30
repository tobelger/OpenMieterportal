<?php

defined('ABSPATH') || exit;
final class MNVTP_Settings
{
    public static function all(): array
    {
        $defaults = ['name' => get_bloginfo('name'),'logo' => '','address' => '','city' => '','phone' => '','email' => get_option('admin_email'),'website' => home_url('/'),'consent_text' => MNVTP_Domain::CONSENT_TEXT];
        return array_merge($defaults, (array)get_option('mnvtp_branding', []));
    }
    public static function value(string $mnvtp_key): string
    {
        return (string)(self::all()[$mnvtp_key] ?? '');
    }
    public static function consent_text(): string
    {
        return self::value('consent_text');
    }
    public static function consent_version(): string
    {
        return self::consent_text() === MNVTP_Domain::CONSENT_TEXT ? MNVTP_Domain::CONSENT_VERSION : 'custom-' . substr(hash('sha256', self::consent_text()), 0, 20);
    }
    public static function save(array $input): void
    {
        if (!MNVTP_Portal::manager()) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }$data = [];
        foreach (['name','address','city','phone','email','website','logo','consent_text'] as $mnvtp_key) {
            $raw = (string)($input[$mnvtp_key] ?? '');
            if (mb_strlen($raw) > ($mnvtp_key === 'consent_text' ? 10000 : 500)) {
                throw new InvalidArgumentException(esc_html__('Eine Einstellung ist zu lang.', 'mietnivo-tenant-portal'));
            }$data[$mnvtp_key] = in_array($mnvtp_key, ['address','consent_text'], true) ? sanitize_textarea_field($raw) : (in_array($mnvtp_key, ['website','logo'], true) ? esc_url_raw($raw) : sanitize_text_field($raw));
        }
        if ($data['name'] === '' || $data['consent_text'] === '' || ($data['email'] !== '' && !is_email($data['email']))) {
            throw new InvalidArgumentException(esc_html__('Bitte Name, Vereinbarung und eine gültige Kontaktadresse angeben.', 'mietnivo-tenant-portal'));
        }
        update_option('mnvtp_branding', $data, false);
        MNVTP_Portal::event('portal_settings_updated');
    }
    public static function render(): void
    {
        if (!MNVTP_Portal::manager()) {
            return;
        }echo '<section class="mnvtp-card"><h2>' . esc_html__('Sicherheitsstatus', 'mietnivo-tenant-portal') . ('</h2><p>' . esc_html__('Getrennter Datenschlüssel:', 'mietnivo-tenant-portal') . ' ') . (MNVTP_Crypto::configured() ? esc_html__('eingerichtet', 'mietnivo-tenant-portal') : esc_html__('noch einzurichten', 'mietnivo-tenant-portal')) . ('<br>' . esc_html__('Verschlüsselte Tabellen:', 'mietnivo-tenant-portal') . ' ') . (get_option('mnvtp_data_encryption_required', false) ? esc_html__('aktiv', 'mietnivo-tenant-portal') : esc_html__('Migration ausstehend', 'mietnivo-tenant-portal')) . ('<br>' . esc_html__('Verschlüsselte Dokumente:', 'mietnivo-tenant-portal') . ' ') . (get_option('mnvtp_files_encryption_required', false) ? esc_html__('aktiv', 'mietnivo-tenant-portal') : esc_html__('Migration ausstehend', 'mietnivo-tenant-portal')) . ('<br>' . esc_html__('Zwei-Faktor-Pflicht für die Verwaltung:', 'mietnivo-tenant-portal') . ' ') . (get_option('mnvtp_manager_2fa_required', false) ? esc_html__('aktiv', 'mietnivo-tenant-portal') : esc_html__('noch einzurichten', 'mietnivo-tenant-portal')) . ('</p><p>' . esc_html__('E-Mail-Adressen in WordPress und SupportCandy sowie native Tickettexte bleiben von dieser Feldverschlüsselung ausgenommen. Daten- und Schlüsselbackups getrennt verwahren.', 'mietnivo-tenant-portal') . '</p></section>');
        $values = self::all();
        echo '<section class="mnvtp-card"><h2>' . esc_html__('Verwaltung, Briefkopf und Vereinbarung', 'mietnivo-tenant-portal') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        MNVTP_Portal::form('branding');
        foreach (['name' => __('Verwaltungsname', 'mietnivo-tenant-portal'),'logo' => __('Logo-URL', 'mietnivo-tenant-portal'),'address' => __('Absenderanschrift', 'mietnivo-tenant-portal'),'city' => __('Ort für Briefe', 'mietnivo-tenant-portal'),'phone' => __('Telefon', 'mietnivo-tenant-portal'),'email' => __('Kontakt-E-Mail', 'mietnivo-tenant-portal'),'website' => __('Website', 'mietnivo-tenant-portal'),'consent_text' => __('Kommunikationsvereinbarung', 'mietnivo-tenant-portal')] as $mnvtp_key => $mnvtp_label) {
            echo '<label>' . esc_html($mnvtp_label);
            if (in_array($mnvtp_key, ['address','consent_text'], true)) {
                echo '<textarea name="' . esc_attr($mnvtp_key) . '" rows="' . ($mnvtp_key === 'consent_text' ? '8' : '3') . '">' . esc_textarea($values[$mnvtp_key]) . '</textarea>';
            } else {
                echo '<input name="' . esc_attr($mnvtp_key) . '" maxlength="500" value="' . esc_attr($values[$mnvtp_key]) . '">';
            }
            echo '</label>';
        }
        echo '<p>' . esc_html__('Ein geänderter Vereinbarungstext benötigt eine neue Zustimmung. Bestehende Erklärungen behalten ihren ursprünglichen Wortlaut.', 'mietnivo-tenant-portal') . '</p><button type="submit">' . esc_html__('Einstellungen speichern', 'mietnivo-tenant-portal') . '</button></form></section>';
    }
}
