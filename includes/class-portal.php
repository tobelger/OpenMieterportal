<?php

defined('ABSPATH') || exit;

final class MNVTP_Portal
{
    public static function table(string $name): string
    {
        global $wpdb;
        return MNVTP_Compat::table_prefix() . $name;
    }
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
    public static function manager(): bool
    {
        return current_user_can('mnvtp_manage');
    }
    public static function category_label(string $mnvtp_category): string
    {
        return ['vertrag' => __('Vertrag', 'mietnivo-tenant-portal'), 'abrechnung' => __('Abrechnung', 'mietnivo-tenant-portal'), 'mitteilung' => __('Mitteilung', 'mietnivo-tenant-portal'), 'sonstiges' => __('Sonstiges', 'mietnivo-tenant-portal')][$mnvtp_category] ?? __('Dokument', 'mietnivo-tenant-portal');
    }
    public static function url(): string
    {
        return get_permalink((int) get_option('mnvtp_page_id')) ?: home_url('/mieterportal/');
    }
    public static function activation_url(): string
    {
        return get_permalink((int) get_option('mnvtp_activation_page_id')) ?: home_url('/activate/');
    }
    public static function is_activation(): bool
    {
        return (int) get_queried_object_id() === (int) get_option('mnvtp_activation_page_id') && (int) get_option('mnvtp_activation_page_id') > 0;
    }
    public static function current_rent(int $mnvtp_hid): ?object
    {
        global $wpdb;
        return MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d AND effective_from<=%s ORDER BY effective_from DESC LIMIT 1', self::table('rent_terms'), $mnvtp_hid, self::today())) ?: null;
    }
    public static function next_rent(int $mnvtp_hid): ?object
    {
        global $wpdb;
        return MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d AND effective_from>%s ORDER BY effective_from ASC LIMIT 1', self::table('rent_terms'), $mnvtp_hid, self::today())) ?: null;
    }
    public static function euros(int $mnvtp_cents): string
    {
        return number_format($mnvtp_cents / 100, 2, ',', '.') . ' €';
    }
    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    }
    public static function past_deadline(object $mnvtp_h): bool
    {
        try {
            $until = MNVTP_Domain::access_deadline($mnvtp_h->tenancy_end ?? null);
        } catch (Throwable $e) {
            return true;
        }
        return $until !== null && self::today() > $until;
    }
    public static function can_access(?object $mnvtp_h): bool
    {
        return $mnvtp_h && $mnvtp_h->status === 'active' && !self::past_deadline($mnvtp_h);
    }
    public static function expire_household(object $mnvtp_h): void
    {
        global $wpdb;
        if (!self::past_deadline($mnvtp_h) || !in_array($mnvtp_h->status, ['active', 'pending_email', 'invited'], true)) {
            return;
        }
        $changed = MNVTP_Data::update(self::table('households'), ['status' => 'expired'], ['id' => $mnvtp_h->id, 'status' => $mnvtp_h->status]);
        if ($mnvtp_h->user_id) {
            WP_Session_Tokens::get_instance((int) $mnvtp_h->user_id)->destroy_all();
        }
        if ($changed === 1) {
            self::event('access_expired', (int) $mnvtp_h->id);
        }
    }
    public static function expire_access(): void
    {
        global $wpdb;
        $rows = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE tenancy_end IS NOT NULL AND status IN (\'active\',\'pending_email\',\'invited\')', self::table('households')));
        foreach ($rows as $mnvtp_h) {
            self::expire_household($mnvtp_h);
        }
    }
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('mnvtp_expire_access');
        wp_clear_scheduled_hook('mnvtp_account_digest');
    }
    public static function boot(): void
    {
        add_action('init', static function () {
            if (get_option('mnvtp_schema_version') !== MNVTP_VERSION) {
                self::activate();
            }
        }, 1);
        add_action('mnvtp_expire_access', [self::class, 'expire_access']);
        add_action('init', static function () {
            $mnvtp_h = self::household();
            if ($mnvtp_h && !self::manager() && self::past_deadline($mnvtp_h)) {
                self::expire_household($mnvtp_h);
                wp_logout();
            }
        }, 20);
        add_action('template_redirect', static function () {
            if (self::is_activation() && is_user_logged_in()) {
                wp_safe_redirect(self::url());
                exit;
            }
        }, 0);
        add_action('template_redirect', static function () {
            if ((int) get_option('mnvtp_legacy_login_page') > 0 && is_page((int) get_option('mnvtp_legacy_login_page')) && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
                wp_safe_redirect(self::url(), 301);
                exit;
            }
        }, 1);
        add_shortcode('belger_admin_login', static function () {
            if (is_user_logged_in()) {
                return '<div class="mnvtp-portal"><section class="mnvtp-card"><h2>' . esc_html__('Verwaltungszugang', 'mietnivo-tenant-portal') . '</h2><a class="mnvtp-button" href="' . esc_url(self::manager() ? admin_url('admin.php?page=belger-mieterportal') : self::url()) . ('">' . esc_html__('Verwaltung öffnen', 'mietnivo-tenant-portal') . '</a></section></div>');
            }
            return '<div class="mnvtp-portal"><section class="mnvtp-card"><h2>' . esc_html__('Verwaltungszugang', 'mietnivo-tenant-portal') . '</h2>' . wp_login_form(['echo' => false,'redirect' => admin_url('admin.php?page=belger-mieterportal'),'label_username' => esc_html__('E-Mail-Adresse oder Benutzername', 'mietnivo-tenant-portal'),'label_password' => esc_html__('Passwort', 'mietnivo-tenant-portal'),'label_log_in' => esc_html__('Anmelden', 'mietnivo-tenant-portal')]) . '</section></div>';
        });
        add_shortcode('belger_mieterportal', [self::class, 'render']); // Existing installations.
        add_shortcode('openmieterportal', [self::class, 'render']); // Existing page content.
        add_shortcode('mietnivo_tenant_portal', [self::class, 'render']);
        // Handle our signed endpoint before legacy child-theme admin redirects.
        add_action('admin_init', static function () {
            if (($GLOBALS['pagenow'] ?? '') === 'admin-post.php' && sanitize_key(wp_unslash($_REQUEST['action'] ?? '')) === 'mnvtp_action') {
                self::dispatch();
                exit;
            }
        }, -100);
        add_action('admin_post_mnvtp_action', [self::class, 'dispatch']);
        add_action('admin_post_nopriv_mnvtp_action', [self::class, 'dispatch']);
        add_action('after_password_reset', [self::class, 'verified'], 10, 1);
        add_action('wp_enqueue_scripts', [self::class, 'assets']);
        add_action('wp_enqueue_scripts', [self::class, 'token_assets'], -1000);
        add_action('wp_head', static function () {
            // Print this enqueued, static security bootstrap before theme/analytics head callbacks.
            self::token_assets();
            if (wp_script_is('mnvtp-token-bootstrap', 'enqueued')) {
                wp_print_scripts('mnvtp-token-bootstrap');
            }
        }, -2000);
        add_action('template_redirect', [self::class, 'private_headers']);
        add_filter('login_redirect', static function ($redirect, $requested, $user) {
            return $user instanceof WP_User && in_array('mnvtp_tenant', $user->roles, true) ? self::url() : $redirect;
        }, 100, 3);
        add_action('admin_init', static function () {
            if (self::household() && !self::manager() && ($GLOBALS['pagenow'] ?? '') !== 'admin-post.php' && !wp_doing_ajax()) {
                wp_safe_redirect(self::url());
                exit;
            }
        });
        add_filter('show_admin_bar', static function ($show) {
            return self::household() && !self::manager() ? false : $show;
        });
        add_filter('wp_authenticate_user', static function ($user) {
            if ($user instanceof WP_User) {
                $mnvtp_h = self::household($user->ID);
                if ($mnvtp_h && !self::can_access($mnvtp_h)) {
                    return new WP_Error('mnvtp_account_unavailable', __('Der Mieterzugang ist noch nicht aktiviert, gesperrt oder nach Ende der Zugangsfrist abgelaufen. Bitte wenden Sie sich an die Verwaltung.', 'mietnivo-tenant-portal'));
                }
            }
            return $user;
        });
    }

    public static function activate(): void
    {
        MNVTP_Compat::migrate();
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $cc = $wpdb->get_charset_collate();
        $definitions = [
            'file_blobs' => "storage_key char(48) NOT NULL,\npayload longtext NOT NULL,\nPRIMARY KEY  (storage_key)",
            'ticket_links' => "ticket_id bigint unsigned NOT NULL,\nhousehold_id bigint unsigned NOT NULL,\nlegacy_thread_id bigint unsigned DEFAULT NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (ticket_id),\nUNIQUE KEY legacy_thread_id (legacy_thread_id),\nKEY household_id (household_id)",
            'buildings' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nreference varchar(100) NOT NULL,\nlabel varchar(190) NOT NULL,\naddress varchar(190) NOT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY reference (reference)",
            'units' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nbuilding_id bigint unsigned NOT NULL,\nreference varchar(100) NOT NULL,\nlabel varchar(190) NOT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY reference (reference),\nKEY building_id (building_id)",
            'households' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nreference varchar(100) NOT NULL,\nlabel varchar(190) NOT NULL,\nunit_label varchar(190) NOT NULL,\nunit_id bigint unsigned DEFAULT NULL,\nuser_id bigint unsigned DEFAULT NULL,\nexpected_email varchar(190) NOT NULL DEFAULT '',\nstatus varchar(30) NOT NULL DEFAULT 'invited',\nregistration_lock varchar(64) NOT NULL DEFAULT '',\ncreated_at datetime NOT NULL,\nactivated_at datetime DEFAULT NULL,\ntenancy_start date DEFAULT NULL,\ntenancy_end date DEFAULT NULL,\nnotice_received date DEFAULT NULL,\ntermination_by varchar(20) NOT NULL DEFAULT '',\nPRIMARY KEY  (id),\nUNIQUE KEY reference (reference),\nUNIQUE KEY user_id (user_id)",
            'rent_terms' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\neffective_from date NOT NULL,\nrent_cents bigint unsigned NOT NULL,\nadvance_cents bigint unsigned NOT NULL,\noperating_cents bigint unsigned DEFAULT NULL,\nheating_cents bigint unsigned DEFAULT NULL,\ngarage_cents bigint unsigned DEFAULT NULL,\ncreated_at datetime NOT NULL,\nupdated_at datetime NOT NULL,\nactor_id bigint unsigned NOT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY household_effective (household_id,effective_from)",
            'invites' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\ntoken_hash char(64) NOT NULL,\nexpires_at datetime NOT NULL,\nstate varchar(20) NOT NULL DEFAULT 'open',\ncreated_at datetime NOT NULL,\nused_at datetime DEFAULT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY token_hash (token_hash),\nKEY household_id (household_id)",
            'documents' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\ntitle varchar(190) NOT NULL,\ncategory varchar(60) NOT NULL,\nstorage_key char(48) NOT NULL,\nfilename varchar(190) NOT NULL,\nmime varchar(60) NOT NULL,\nbytes bigint unsigned NOT NULL,\nsha256 char(64) NOT NULL,\nfirst_download_at datetime NULL,\nfirst_download_user_id bigint unsigned NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY household_id (household_id)",
            'threads' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\nsubject varchar(190) NOT NULL,\nkind varchar(30) NOT NULL,\nstatus varchar(30) NOT NULL DEFAULT 'offen',\ncreated_at datetime NOT NULL,\nupdated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY household_id (household_id)",
            'messages' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nthread_id bigint unsigned NOT NULL,\nuser_id bigint unsigned NOT NULL,\nbody text NOT NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY thread_id (thread_id)",
            'meter_points' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nunit_id bigint unsigned NOT NULL,\nlabel varchar(190) NOT NULL,\nunit varchar(20) NOT NULL,\nlegacy_meter_id bigint unsigned DEFAULT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY legacy_meter_id (legacy_meter_id),\nKEY unit_id (unit_id)",
            'meters' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL DEFAULT 0,\npoint_id bigint unsigned DEFAULT NULL,\nunit_id bigint unsigned DEFAULT NULL,\ninstalled_on date DEFAULT NULL,\nremoved_on date DEFAULT NULL,\nnumber varchar(100) NOT NULL,\nlabel varchar(190) NOT NULL,\nunit varchar(20) NOT NULL,\nactive tinyint NOT NULL DEFAULT 1,\nPRIMARY KEY  (id),\nUNIQUE KEY number (number),\nKEY point_id (point_id),\nKEY household_id (household_id)",
            'readings' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\nmeter_id bigint unsigned NOT NULL,\nvalue decimal(14,3) NOT NULL,\nread_at date NOT NULL,\nsource varchar(30) NOT NULL DEFAULT 'mieter',\nstatus varchar(30) NOT NULL DEFAULT 'ungeprueft',\nphoto_key char(48) NOT NULL DEFAULT '',\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY household_id (household_id),\nKEY meter_id (meter_id)",
            'preferences' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL,\nuser_id bigint unsigned NOT NULL,\nchoice varchar(30) NOT NULL,\nversion varchar(60) NOT NULL,\nwording text NOT NULL,\nauthority_confirmed tinyint NOT NULL DEFAULT 0,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY household_id (household_id)",
            'events' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\nhousehold_id bigint unsigned NOT NULL DEFAULT 0,\nactor_id bigint unsigned NOT NULL DEFAULT 0,\nkind varchar(60) NOT NULL,\nobject_id bigint unsigned NOT NULL DEFAULT 0,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY kind (kind)"
        ];
        foreach ($definitions as $name => $definition) {
            if (isset(MNVTP_Data::FIELDS[$name])) {
                $definition = "protected_data longtext NULL,\n" . $definition;
            }
            dbDelta('CREATE TABLE ' . self::table($name) . " (\n$definition\n) $cc;");
        }
        MNVTP_Data::install();
        add_role('mnvtp_tenant', __('Mietpartei', 'mietnivo-tenant-portal'), ['read' => true]);
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap('mnvtp_manage');
        }
        if (!get_option('mnvtp_page_id')) {
            $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'private', 'post_title' => __('Mieterportal', 'mietnivo-tenant-portal'), 'post_name' => 'mieterportal', 'post_content' => '[mietnivo_tenant_portal]', 'comment_status' => 'closed']);
            if ($id && !is_wp_error($id)) {
                update_option('mnvtp_page_id', $id);
            }
        }
        if (!get_option('mnvtp_admin_login_page_id')) {
            $admin_page = wp_insert_post(['post_type' => 'page','post_status' => 'publish','post_title' => __('Verwaltungszugang', 'mietnivo-tenant-portal'),'post_name' => 'admin-login','post_content' => '[belger_admin_login]','comment_status' => 'closed']);
            if ($admin_page && !is_wp_error($admin_page)) {
                update_option('mnvtp_admin_login_page_id', $admin_page);
            }
        }
        if (!wp_next_scheduled('mnvtp_expire_access')) {
            wp_schedule_event(time() + 60, 'hourly', 'mnvtp_expire_access');
        }
        self::migrate_units();
        if (!MNVTP_Meters::migrate()) {
            return;
        }
        MNVTP_Account::install();
        update_option('mnvtp_schema_version', MNVTP_VERSION);
    }

    /** Preserve contract IDs, accounts, documents and consent during the additive migration. */
    public static function migrate_units(): void
    {
        global $wpdb;
        $rows = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE unit_id IS NULL', self::table('households')));
        foreach ($rows as $mnvtp_h) {
            // Only split an explicitly structured legacy address; unknown records require manual assignment.
            $parts = explode(' · ', $mnvtp_h->unit_label, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $bref = 'B-' . substr(hash('sha256', $parts[0]), 0, 24);
            $bid = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE reference=%s', self::table('buildings'), $bref));
            if (!$bid) {
                self::insert('buildings', ['reference' => $bref, 'label' => $parts[0], 'address' => $parts[0]]);
                $bid = $wpdb->insert_id;
            }
            $uref = 'W-' . substr(hash('sha256', $mnvtp_h->unit_label), 0, 24);
            $uid = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE reference=%s', self::table('units'), $uref));
            if (!$uid) {
                self::insert('units', ['building_id' => $bid, 'reference' => $uref, 'label' => $parts[1]]);
                $uid = $wpdb->insert_id;
            }
            if (MNVTP_Data::update(self::table('households'), ['unit_id' => $uid], ['id' => $mnvtp_h->id]) === false) {
                throw new RuntimeException(esc_html__('Wohnungsübernahme fehlgeschlagen.', 'mietnivo-tenant-portal'));
            }
            if (MNVTP_Data::update(self::table('meters'), ['unit_id' => $uid], ['household_id' => $mnvtp_h->id, 'unit_id' => null]) === false) {
                throw new RuntimeException(esc_html__('Zählerübernahme fehlgeschlagen.', 'mietnivo-tenant-portal'));
            }
        }
    }
    public static function unit(int $id): object
    {
        global $wpdb;
        $u = MNVTP_Data::row($wpdb->prepare('SELECT u.*, b.address, b.label AS building_label FROM %i u JOIN %i b ON b.id=u.building_id WHERE u.id=%d', self::table('units'), self::table('buildings'), $id));
        if (!$u) {
            throw new InvalidArgumentException(esc_html__('Bitte eine vorhandene Wohnung auswählen.', 'mietnivo-tenant-portal'));
        }
        return $u;
    }
    public static function meters_for(object $mnvtp_h): array
    {
        global $wpdb;
        if (empty($mnvtp_h->unit_id) || empty($mnvtp_h->tenancy_start) || $mnvtp_h->tenancy_start > self::today() || (!empty($mnvtp_h->tenancy_end) && $mnvtp_h->tenancy_end < self::today())) {
            return [];
        }
        return MNVTP_Data::rows($wpdb->prepare('SELECT m.* FROM %i m WHERE m.unit_id=%d AND m.active=1 AND (m.installed_on IS NULL OR m.installed_on<=%s) AND (m.removed_on IS NULL OR m.removed_on>=%s) AND NOT EXISTS (SELECT 1 FROM %i n WHERE m.point_id IS NOT NULL AND n.point_id=m.point_id AND n.active=1 AND (n.installed_on IS NULL OR n.installed_on<=%s) AND (n.removed_on IS NULL OR n.removed_on>=%s) AND (COALESCE(n.installed_on,\'0000-01-01\')>COALESCE(m.installed_on,\'0000-01-01\') OR (COALESCE(n.installed_on,\'0000-01-01\')=COALESCE(m.installed_on,\'0000-01-01\') AND n.id>m.id))) ORDER BY m.label,m.number', self::table('meters'), $mnvtp_h->unit_id, self::today(), self::today(), self::table('meters'), self::today(), self::today()));
    }
    public static function meter_for_reading(int $id, object $mnvtp_h, string $date, bool $manager = false): object
    {
        global $wpdb;
        $m = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', self::table('meters'), $id));
        if (!$m || empty($mnvtp_h->unit_id) || (int)$m->unit_id !== (int)$mnvtp_h->unit_id || (!$manager && !$m->active) || empty($mnvtp_h->tenancy_start) || $date < $mnvtp_h->tenancy_start || (!empty($mnvtp_h->tenancy_end) && $date > $mnvtp_h->tenancy_end) || (!empty($m->installed_on) && $date < $m->installed_on) || (!empty($m->removed_on) && $date > $m->removed_on)) {
            throw new InvalidArgumentException(esc_html__('Dieser Zähler ist für Ihre Wohnung und diesen Mietzeitraum nicht verfügbar.', 'mietnivo-tenant-portal'));
        }
        return $m;
    }

    public static function household(?int $user_id = null): ?object
    {
        global $wpdb;
        $user_id = $user_id ?? get_current_user_id();
        if (!$user_id) {
            return null;
        }
        return MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d', self::table('households'), $user_id)) ?: null;
    }
    public static function event(string $kind, int $household = 0, int $object = 0): void
    {
        global $wpdb;
        $wpdb->insert(self::table('events'), ['household_id' => $household, 'actor_id' => get_current_user_id(), 'kind' => $kind, 'object_id' => $object, 'created_at' => self::now()]);
    }
    public static function private_headers(): void
    {
        if (is_singular() && ((has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'belger_mieterportal') || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'openmieterportal') || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'mietnivo_tenant_portal')) || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'belger_admin_login'))) {
            self::headers();
        }
    }
    public static function headers(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            // Interoperability constant recognized by WordPress page-cache plugins; must retain this exact name.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        // No third-party scripts, fonts, pixels, frames or QR services on sensitive screens.
        // Applies only to this portal and its own form endpoints, not the public website.
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'; object-src 'none'");
    }
    public static function token_assets(): void
    {
        $content = (string)get_post_field('post_content', get_queried_object_id());
        if (is_singular() && (has_shortcode($content, 'mietnivo_tenant_portal') || has_shortcode($content, 'openmieterportal') || has_shortcode($content, 'belger_mieterportal') || has_shortcode($content, 'belger_admin_login'))) {
            wp_enqueue_script('mnvtp-token-bootstrap', plugins_url('assets/token-bootstrap.js', MNVTP_FILE), [], MNVTP_VERSION, false);
        }
    }
    public static function assets(): void
    {
        if (is_singular() && ((has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'belger_mieterportal') || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'openmieterportal') || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'mietnivo_tenant_portal')) || has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'belger_admin_login'))) {
            wp_enqueue_style('mnvtp-portal', plugins_url('assets/portal.css', MNVTP_FILE), [], MNVTP_VERSION);
            wp_enqueue_script('mnvtp-portal', plugins_url('assets/portal.js', MNVTP_FILE), [], MNVTP_VERSION, true);
            wp_localize_script('mnvtp-portal', 'MietnivoPortalI18n', [
                /* translators: 1: number of visible documents, 2: total documents. */
                'documentCount' => __('%1$mnvtp_d von %2$mnvtp_d Dokumenten', 'mietnivo-tenant-portal'),
                'locale' => str_replace('_', '-', determine_locale()),
            ]);
        }
    }
    public static function verified(WP_User $user): void
    {
        global $wpdb;
        $household = self::household($user->ID);
        if ($household && self::past_deadline($household)) {
            self::expire_household($household);
            return;
        }
        if ($household && $household->status === 'pending_email' && in_array('mnvtp_tenant', $user->roles, true)) {
            MNVTP_Data::update(self::table('households'), ['status' => 'active', 'activated_at' => self::now()], ['id' => $household->id, 'status' => 'pending_email']);
            self::event('account_verified', (int) $household->id);
        }
    }
    public static function activation_mail(int $user_id): bool
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }
        $mnvtp_key = get_password_reset_key($user);
        if (is_wp_error($mnvtp_key)) {
            return false;
        }
        $url = network_site_url('wp-login.php?action=rp&key=' . rawurlencode($mnvtp_key) . '&login=' . rawurlencode($user->user_login), 'login');
        $ok = self::mail($user->user_email, __('Mieterportal: E-Mail bestätigen und Passwort festlegen', 'mietnivo-tenant-portal'), "Bitte legen Sie über diesen Link das Passwort für den gemeinsamen Zugang Ihrer Mietpartei fest:\n\n$url\n\nDanach erreichen Sie das Portal unter:\n" . self::url() . __('

Wenn Sie diese Registrierung nicht veranlasst haben, verwenden Sie den Link nicht und kontaktieren Sie die Verwaltung.', 'mietnivo-tenant-portal'));
        self::event($ok ? 'activation_mail_sent' : 'mail_failed', (int) (self::household($user_id)->id ?? 0));
        return $ok;
    }
    /** SMTP credentials and sender are configured in the site's standard mail plugin. */
    public static function mail($to, string $subject, string $mnvtp_message): bool
    {
        if (get_option('mnvtp_noreply_notice', false)) {
            $mnvtp_message .= __('

Bitte antworten Sie nicht auf diese automatisch versandte E-Mail. Nutzen Sie für Ihr Anliegen das Mieterportal:
', 'mietnivo-tenant-portal') . self::url();
        }
        return wp_mail($to, $subject, $mnvtp_message);
    }
    public static function notify(int $household_id, bool $to_tenant): void
    {
        if ($to_tenant) {
            MNVTP_Account::notify($household_id);
            return;
        }
        global $wpdb;
        $household = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', self::table('households'), $household_id));
        $user = $household && $household->user_id ? get_userdata((int) $household->user_id) : null;
        $email = $to_tenant ? ($user->user_email ?? '') : get_option('admin_email');
        if (
            $email && !self::mail($email, __('Neue Information im Mieterportal', 'mietnivo-tenant-portal'), __('Im Mieterportal liegt eine neue Information bereit. Bitte melden Sie sich an:
', 'mietnivo-tenant-portal') . self::url() . __('

Diese E-Mail enthält aus Datenschutzgründen keine Nachrichtentexte oder Dokumente.', 'mietnivo-tenant-portal'))
        ) {
            self::event('mail_failed', $household_id);
        }
    }
    public static function text(string $mnvtp_key, int $max = 5000): string
    {
        // Reusable field reader: dispatch and every public write handler verify the operation nonce first.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $mnvtp_value = sanitize_textarea_field(wp_unslash((string) ($_POST[$mnvtp_key] ?? '')));
        if ($mnvtp_value === '' || mb_strlen($mnvtp_value) > $max) {
            throw new InvalidArgumentException(esc_html__('Bitte alle Pflichtfelder vollständig und in zulässiger Länge ausfüllen.', 'mietnivo-tenant-portal'));
        }
        return $mnvtp_value;
    }
    public static function form(string $operation): void
    {
        echo '<input type="hidden" name="action" value="mnvtp_action"><input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        wp_nonce_field('mnvtp_' . $operation);
    }
    public static function dispatch(): void
    {
        global $wpdb;
        self::headers();
        $operation = sanitize_key(wp_unslash($_REQUEST['operation'] ?? ''));
        try {
            if ($operation === 'download' && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET') {
                self::download();
                exit;
            }
            if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
                throw new RuntimeException(esc_html__('Diese Aktion benötigt eine Formularübermittlung.', 'mietnivo-tenant-portal'));
            }
            if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'mnvtp_' . $operation)) {
                throw new RuntimeException(esc_html__('Die Sitzung ist abgelaufen. Bitte laden Sie das Formular neu.', 'mietnivo-tenant-portal'));
            }
            if ($operation === 'activate') {
                if (get_post_status((int) get_option('mnvtp_page_id')) !== 'publish') {
                    throw new RuntimeException(esc_html__('Das Mieterportal ist noch nicht freigeschaltet.', 'mietnivo-tenant-portal'));
                }
                self::claim_invite();
                exit;
            }
            if (in_array($operation, ['branding', 'building', 'unit', 'unit_update', 'unit_meter_save', 'unit_meter_assign', 'point_save', 'device_save', 'device_exchange', 'household', 'tenancy', 'rent', 'invite', 'resend', 'document', 'meter', 'admin_reply', 'settings', 'review_reading', 'admin_reading', 'access'], true)) {
                if (!self::manager()) {
                    throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
                }
                MNVTP_Admin::action($operation);
                exit;
            }
            $mnvtp_h = self::household();
            MNVTP_Security::limit('portal-write', get_current_user_id() . '|' . MNVTP_Security::ip(), 60, 300);
            if (!self::can_access($mnvtp_h)) {
                throw new RuntimeException(esc_html__('Bitte melden Sie sich mit einem aktivierten Mieterzugang an.', 'mietnivo-tenant-portal'));
            }
            if (MNVTP_Account::action($operation, $mnvtp_h)) {
                return;
            }
            $mnvtp_hid = (int) $mnvtp_h->id;
            if (in_array($operation, ['message','reply'], true) && MNVTP_Tickets::enabled($mnvtp_h)) {
                throw new InvalidArgumentException(esc_html__('Bitte verwenden Sie die Ticketfunktion im Portal.', 'mietnivo-tenant-portal'));
            }
            if ($operation === 'message') {
                $kind = sanitize_key($_POST['kind'] ?? 'anliegen');
                if (!in_array($kind, ['anliegen', 'schaden', 'stammdaten'], true)) {
                    throw new InvalidArgumentException(esc_html__('Ungültiger Nachrichtentyp.', 'mietnivo-tenant-portal'));
                }
                $subject = self::text('subject', 160);
                $body = self::text('body');
                self::insert('threads', ['household_id' => $mnvtp_hid, 'subject' => $subject, 'kind' => $kind, 'status' => 'offen', 'created_at' => self::now(), 'updated_at' => self::now()]);
                $mnvtp_thread = (int) $wpdb->insert_id;
                self::insert('messages', ['thread_id' => $mnvtp_thread, 'user_id' => get_current_user_id(), 'body' => $body, 'created_at' => self::now()]);
                self::event('message_created', $mnvtp_hid, $mnvtp_thread);
                self::notify($mnvtp_hid, false);
            } elseif ($operation === 'reply') {
                $mnvtp_thread = self::owned('threads', absint($_POST['thread_id'] ?? 0), $mnvtp_hid);
                self::insert('messages', ['thread_id' => $mnvtp_thread->id, 'user_id' => get_current_user_id(), 'body' => self::text('body'), 'created_at' => self::now()]);
                MNVTP_Data::update(self::table('threads'), ['status' => 'offen', 'updated_at' => self::now()], ['id' => $mnvtp_thread->id]);
                self::event('message_created', $mnvtp_hid, (int) $mnvtp_thread->id);
                self::notify($mnvtp_hid, false);
            } elseif ($operation === 'reading') {
                $date = MNVTP_Domain::date((string) (sanitize_text_field(wp_unslash($_POST['read_at'] ?? ''))));
                $mnvtp_meter = self::meter_for_reading(absint($_POST['meter_id'] ?? 0), $mnvtp_h, $date);
                if (!(int) $mnvtp_meter->active) {
                    throw new InvalidArgumentException(esc_html__('Dieser Zähler ist nicht mehr aktiv.', 'mietnivo-tenant-portal'));
                }
                $mnvtp_value = MNVTP_Domain::reading((string) (sanitize_text_field(wp_unslash($_POST['value'] ?? ''))));
                $date = MNVTP_Domain::date((string) (sanitize_text_field(wp_unslash($_POST['read_at'] ?? ''))));
                $exists = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE meter_id=%d AND read_at=%s', self::table('readings'), $mnvtp_meter->id, $date));
                if ($exists) {
                    throw new InvalidArgumentException(esc_html__('Dieser Wert wurde für das angegebene Datum bereits gemeldet.', 'mietnivo-tenant-portal'));
                }
                $photo = '';
                if (!empty($_FILES['photo']['name'])) {
                    // Raw upload metadata is validated by is_uploaded_file, finfo, size and image checks in MNVTP_Storage.
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                    $photo = MNVTP_Storage::upload($_FILES['photo'], false)['storage_key'];
                }
                try {
                    self::insert('readings', ['household_id' => $mnvtp_hid, 'meter_id' => $mnvtp_meter->id, 'value' => $mnvtp_value, 'read_at' => $date, 'source' => 'mieter', 'status' => 'ungeprueft', 'photo_key' => $photo, 'created_at' => self::now()]);
                } catch (Throwable $e) {
                    if ($photo) {
                        MNVTP_Storage::discard_unlinked($photo);
                    } throw $e;
                }
                self::event('reading_created', $mnvtp_hid, (int) $wpdb->insert_id);
                self::notify($mnvtp_hid, false);
            } elseif ($operation === 'preference') {
                $choice = sanitize_key($_POST['choice'] ?? '');
                if (!in_array($choice, ['portal', 'widerrufen'], true)) {
                    throw new InvalidArgumentException(esc_html__('Bitte eine gültige Auswahl treffen.', 'mietnivo-tenant-portal'));
                }
                if ($choice === 'portal' && (!get_option('mnvtp_consent_enabled') || empty($_POST['authority']) || empty($_POST['agree']))) {
                    throw new InvalidArgumentException(esc_html__('Die Vereinbarung ist noch nicht freigegeben oder die erforderlichen Bestätigungen fehlen.', 'mietnivo-tenant-portal'));
                }
                self::insert('preferences', ['household_id' => $mnvtp_hid, 'user_id' => get_current_user_id(), 'choice' => $choice, 'version' => MNVTP_Settings::consent_version(), 'wording' => MNVTP_Settings::consent_text(), 'authority_confirmed' => $choice === 'portal' ? 1 : 0, 'created_at' => self::now()]);
                self::event('communication_' . $choice, $mnvtp_hid);
                self::notify($mnvtp_hid, false);
            } else {
                throw new InvalidArgumentException(esc_html__('Unbekannte Aktion.', 'mietnivo-tenant-portal'));
            }
            $return_section = match ($operation) {
                'reading' => 'mnvtp-readings', 'preference' => 'mnvtp-preference', default => 'mnvtp-messages'
            };
            wp_safe_redirect(add_query_arg('mnvtp_done', '1', self::url()) . '#' . $return_section);
            exit;
        } catch (Throwable $e) {
            $mnvtp_message = $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : __('Die Aktion konnte nicht abgeschlossen werden. Bitte wenden Sie sich an die Verwaltung.', 'mietnivo-tenant-portal');
            wp_die(esc_html($mnvtp_message) . '<p><a href="' . esc_url(self::url()) . ('">' . esc_html__('Zurück zum Mieterportal', 'mietnivo-tenant-portal') . '</a></p>'), esc_html__('Mieterportal', 'mietnivo-tenant-portal'), ['response' => 400]);
        }
    }
    public static function insert(string $table, array $data): void
    {
        global $wpdb;
        if (MNVTP_Data::insert(self::table($table), $data) === false) {
            throw new RuntimeException(esc_html__('Die Angaben konnten nicht gespeichert werden. Bitte kontaktieren Sie die Verwaltung.', 'mietnivo-tenant-portal'));
        }
    }
    public static function owned(string $table, int $id, int $mnvtp_hid, bool $manager = false): object
    {
        global $wpdb;
        if (!in_array($table, ['threads', 'meters', 'documents', 'readings'], true)) {
            throw new RuntimeException(esc_html__('Ungültiger Datentyp.', 'mietnivo-tenant-portal'));
        }
        $row = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', self::table($table), $id));
        if (!$row || !MNVTP_Domain::allowed((int) $row->household_id, $mnvtp_hid, $manager)) {
            throw new RuntimeException(esc_html__('Dieser Eintrag ist nicht verfügbar.', 'mietnivo-tenant-portal'));
        }
        return $row;
    }
    public static function claim_invite(): void
    {
        check_admin_referer('mnvtp_activate');
        global $wpdb;
        $token = MNVTP_Domain::normalize_invitation(sanitize_text_field(wp_unslash($_POST['invite_code'] ?? '')));
        $email = sanitize_email(wp_unslash((string) ($_POST['email'] ?? '')));
        MNVTP_Security::limit('activation', MNVTP_Security::ip(), 8, 15 * MINUTE_IN_SECONDS);
        $rate = 'mnvtp_reg_' . hash_hmac('sha256', sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')), wp_salt('nonce'));
        $count = (int) get_transient($rate);
        if ($count >= 8) {
            throw new RuntimeException(esc_html__('Zu viele Versuche. Bitte versuchen Sie es in 15 Minuten erneut.', 'mietnivo-tenant-portal'));
        }
        set_transient($rate, $count + 1, 15 * MINUTE_IN_SECONDS);
        if (!MNVTP_Domain::valid_invitation($token) || !is_email($email)) {
            throw new InvalidArgumentException(esc_html__('Bitte einen gültigen Einladungscode und eine gültige E-Mail-Adresse angeben.', 'mietnivo-tenant-portal'));
        }
        $invite = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE token_hash=%s AND state=%s AND expires_at>%s', self::table('invites'), MNVTP_Domain::token_hash($token), 'open', self::now()));
        $mnvtp_h = $invite ? MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', self::table('households'), $invite->household_id)) : null;
        if (!$mnvtp_h || self::past_deadline($mnvtp_h) || $mnvtp_h->user_id || ($mnvtp_h->expected_email && strcasecmp($mnvtp_h->expected_email, $email) !== 0) || email_exists($email)) {
            throw new InvalidArgumentException(esc_html__('Die Einladung kann mit diesen Angaben nicht verwendet werden. Bitte wenden Sie sich an die Verwaltung.', 'mietnivo-tenant-portal'));
        }
        $lock = MNVTP_Domain::token();
        $claimed = $wpdb->query($wpdb->prepare('UPDATE %i SET registration_lock=%s WHERE id=%d AND user_id IS NULL AND registration_lock=%s AND status=%s', self::table('households'), $lock, $mnvtp_h->id, '', 'invited'));
        if ($claimed !== 1) {
            throw new RuntimeException(esc_html__('Die Einladung wird bereits verarbeitet oder wurde verwendet.', 'mietnivo-tenant-portal'));
        }
        $user_id = 0;
        try {
            $taken = $wpdb->query($wpdb->prepare('UPDATE %i SET state=%s WHERE id=%d AND state=%s AND expires_at>%s', self::table('invites'), 'claimed', $invite->id, 'open', self::now()));
            if ($taken !== 1) {
                throw new RuntimeException(esc_html__('Die Einladung ist nicht mehr gültig.', 'mietnivo-tenant-portal'));
            }
            $user_id = wp_insert_user(['user_login' => 'mietpartei_' . $mnvtp_h->id . '_' . substr(MNVTP_Domain::token(), 0, 8), 'user_pass' => MNVTP_Domain::token(), 'user_email' => $email, 'display_name' => $mnvtp_h->label, 'role' => 'mnvtp_tenant', 'show_admin_bar_front' => 'false']);
            if (is_wp_error($user_id)) {
                throw new RuntimeException(esc_html__('Der Zugang konnte nicht angelegt werden. Bitte kontaktieren Sie die Verwaltung.', 'mietnivo-tenant-portal'));
            }
            $updated = MNVTP_Data::update(self::table('households'), ['user_id' => $user_id, 'status' => 'pending_email', 'registration_lock' => ''], ['id' => $mnvtp_h->id, 'registration_lock' => $lock]);
            if ($updated !== 1) {
                throw new RuntimeException(esc_html__('Die Zuordnung konnte nicht gespeichert werden. Bitte kontaktieren Sie die Verwaltung.', 'mietnivo-tenant-portal'));
            }
            MNVTP_Data::update(self::table('invites'), ['state' => 'used', 'used_at' => self::now()], ['id' => $invite->id]);
        } catch (Throwable $e) {
            // Fail closed: if a user was created, keep the claimed invitation for administrator review.
            if (!is_int($user_id) || $user_id === 0) {
                MNVTP_Data::update(self::table('invites'), ['state' => 'open'], ['id' => $invite->id, 'state' => 'claimed']);
                MNVTP_Data::update(self::table('households'), ['registration_lock' => ''], ['id' => $mnvtp_h->id, 'registration_lock' => $lock]);
            }
            throw $e;
        }
        $sent = self::activation_mail($user_id);
        self::event('invite_claimed', (int) $mnvtp_h->id, (int) $invite->id);
        $mnvtp_message = $sent ? __('Bitte prüfen Sie Ihr E-Mail-Postfach. Über den Bestätigungslink legen Sie Ihr Passwort fest und aktivieren den Zugang Ihrer Mietpartei.', 'mietnivo-tenant-portal') : __('Der Zugang wurde vorbereitet, die Aktivierungsmail konnte aber nicht versendet werden. Bitte kontaktieren Sie die Verwaltung.', 'mietnivo-tenant-portal');
        wp_die(esc_html($mnvtp_message) . '<p><a href="' . esc_url(self::url()) . ('">' . esc_html__('Zum Mieterportal', 'mietnivo-tenant-portal') . '</a></p>'), esc_html__('Registrierung', 'mietnivo-tenant-portal'), ['response' => 200]);
    }
    public static function download_url(int $id, bool $photo = false): string
    {
        return wp_nonce_url(add_query_arg(['action' => 'mnvtp_action', 'operation' => 'download', 'id' => $id, 'photo' => $photo ? 1 : 0], admin_url('admin-post.php')), 'mnvtp_download_' . ($photo ? 'photo_' : 'doc_') . $id);
    }
    public static function download(): void
    {
        $mnvtp_hid = (int) (self::household()->id ?? 0);
        if (!self::manager() && !self::can_access(self::household())) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        MNVTP_Security::limit('download-user', (string)get_current_user_id(), 120, 600);
        MNVTP_Security::limit('download-ip', MNVTP_Security::ip(), 240, 600);
        $id = absint($_GET['id'] ?? 0);
        $photo = !empty($_GET['photo']);
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'mnvtp_download_' . ($photo ? 'photo_' : 'doc_') . $id)) {
            throw new RuntimeException(esc_html__('Der Downloadlink ist abgelaufen. Bitte laden Sie die Portalseite neu.', 'mietnivo-tenant-portal'));
        }
        $row = self::owned($photo ? 'readings' : 'documents', $id, $mnvtp_hid, self::manager());
        $photo_data = $photo ? MNVTP_Storage::plaintext($row->photo_key) : null;
        $verified = null;
        if (!$photo) {
            try {
                $verified = MNVTP_Storage::verified_document($row->storage_key, $row->sha256, (int) $row->bytes);
            } catch (RuntimeException $e) {
                self::event('document_integrity_failed', (int) $row->household_id, $id);
                throw $e;
            }
        }
        $name = $photo ? 'zaehlerfoto.jpg' : $row->filename;
        header('Content-Type: ' . ($photo ? 'image/jpeg' : 'application/pdf'));
        header('Content-Security-Policy: sandbox');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . ($photo ? strlen($photo_data) : (int) $row->bytes));
        if (!$photo) {
            header('Content-Digest: sha-256=:' . base64_encode(hex2bin($row->sha256)) . ':');
        }
        self::event('file_download', (int) $row->household_id, $id);
        if ($photo) {
            // Authenticated, validated JPEG bytes are a binary response, not HTML.
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $photo_data;
            $sent = strlen($photo_data);
        } else {
            try {
                $sent = fpassthru($verified);
            } finally {
                // Close the verified php://memory response stream; WP_Filesystem has no stream-handle equivalent.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($verified);
            }
        }
        if (!$photo && !self::manager() && $sent !== false && $sent === (int) $row->bytes && !connection_aborted()) {
            global $wpdb;
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET first_download_at=%s, first_download_user_id=%d WHERE id=%d AND household_id=%d AND first_download_at IS NULL', self::table('documents'), self::now(), get_current_user_id(), $id, $mnvtp_hid));
            if ($changed === 1) {
                self::event('document_first_download', $mnvtp_hid, $id);
            }
        }
    }
    public static function render($atts = []): string
    {
        global $wpdb;
        ob_start();
        $atts = shortcode_atts(['header' => 'on'], (array)$atts, 'belger_mieterportal');
        $show_header = $atts['header'] !== 'off';
        require __DIR__ . '/view-portal.php';
        return (string) ob_get_clean();
    }
}
