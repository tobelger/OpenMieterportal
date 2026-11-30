<?php

defined('ABSPATH') || exit;

/** Integrates the unmodified SupportCandy plugin with portal account boundaries. */
final class MNVTP_Tickets
{
    public static function owner_id(object $ticket): int
    {
        $customer = $ticket->customer;
        $user = $customer ? $customer->user : null;
        return $user instanceof WP_User ? (int)$user->ID : 0;
    }
    public static function enabled(?object $mnvtp_h = null): bool
    {
        $mode = get_option('mnvtp_supportcandy_enabled', '');
        return class_exists('WPSC_Ticket') && ($mode === 'production' || ($mode === 'pilot' && $mnvtp_h && str_starts_with($mnvtp_h->reference, 'DEMO-')));
    }
    public static function boot(): void
    {
        add_action('init', [self::class, 'guard'], 20);
        add_filter('wpsc_shortcode_sections', static function ($sections) {
            if (isset($sections['ticket-list'])) {
                $sections['ticket-list']['label'] = __('Vorgänge auflisten', 'mietnivo-tenant-portal');
            }
            if (isset($sections['new-ticket'])) {
                $sections['new-ticket']['label'] = __('Neues Anliegen', 'mietnivo-tenant-portal');
            }
            return $sections;
        });
        add_filter('rest_pre_dispatch', static function ($result, $server, $request) {
            if (str_starts_with($request->get_route(), '/supportcandy/')) {
                if (!MNVTP_Portal::manager() && (!MNVTP_Portal::can_access(MNVTP_Portal::household()) || !self::enabled(MNVTP_Portal::household()))) {
                    return new WP_Error('mnvtp_ticket_forbidden', __('Keine Berechtigung.', 'mietnivo-tenant-portal'), ['status' => 403]);
                }
            }
            return $result;
        }, 1, 3);
        add_filter('wpsc_load_frontend_scripts', static fn($load) => is_page((int)get_option('mnvtp_page_id')) && (MNVTP_Portal::manager() || (MNVTP_Portal::can_access(MNVTP_Portal::household()) && self::enabled(MNVTP_Portal::household()))));
        add_action('wpsc_create_new_ticket', [self::class, 'link_ticket'], 20);
        // Filter before SupportCandy validates recipients. Clearing them in
        // wpsc_en_before_sending is too late and queues recipientless mail.
        add_filter('wpsc_en_to_addresses', [self::class, 'notification_recipients'], 20, 2);
        add_filter('wpsc_en_cc_addresses', '__return_empty_array', 20);
        add_filter('wpsc_en_bcc_addresses', '__return_empty_array', 20);
        add_filter('wpsc_en_before_sending', static function ($en) {
            $en->subject = __('Neue Information im Mieterportal', 'mietnivo-tenant-portal');
            $en->body = '<p>' . esc_html__('Im Mieterportal liegt eine neue Information zu einem Ticket bereit.', 'mietnivo-tenant-portal') . '</p><p><a href="' . esc_url(MNVTP_Portal::url()) . ('">' . esc_html__('Mieterportal öffnen', 'mietnivo-tenant-portal') . '</a></p>');
            if (get_option('mnvtp_noreply_notice', false)) {
                $en->body .= '<p>' . esc_html__('Bitte antworten Sie nicht auf diese automatisch versandte E-Mail. Nutzen Sie für Ihr Anliegen das Mieterportal.', 'mietnivo-tenant-portal') . '</p>';
            }
            $en->attachments = [];
            $en->cc = [];
            $en->bcc = [];
            return $en;
        });
        add_filter('wpsc_restricted_ticket_action', static function ($restricted, $ticket) {
            if (MNVTP_Portal::manager()) {
                return $restricted;
            }
            $mnvtp_h = MNVTP_Portal::household();
            return $restricted || !MNVTP_Portal::can_access($mnvtp_h) || self::owner_id($ticket) !== get_current_user_id();
        }, 10, 2);
        add_filter('wpsc_get_ticket_url', static fn($url, $ticket) => add_query_arg(['wpsc-section' => 'ticket-list','ticket-id' => $ticket->id], MNVTP_Portal::url()) . '#mnvtp-messages', 10, 2);
        add_action('admin_menu', static function () {
            $hook = add_submenu_page('mietnivo-tenant-portal', __('Tickets', 'mietnivo-tenant-portal'), __('Tickets', 'mietnivo-tenant-portal'), 'mnvtp_manage', 'mnvtp-tickets', '__return_null');
            add_action('load-' . $hook, static function () {
                wp_safe_redirect(admin_url('admin.php?page=wpsc-tickets'));
                exit;
            });
        }, 20);
        add_filter('body_class', static function ($classes) {
            if (is_page((int)get_option('mnvtp_page_id'))) {
                $classes[] = 'mnvtp-portal-page';
            } return $classes;
        });
    }
    public static function notification_recipients(array $to, object $en): array
    {
        $to = array_values(array_filter($to, static fn($email)=>is_string($email) && is_email($email)));
        $uid = self::owner_id($en->ticket);
        $mnvtp_h = $uid ? MNVTP_Portal::household($uid) : null;
        if (!$mnvtp_h) {
            return $to;
        }
        if (str_starts_with($mnvtp_h->reference, 'DEMO-')) {
            return [];
        }
        $user = get_userdata($uid);
        if (!$user) {
            return [];
        }
        $email = $user->user_email;
        $tenant_receives = (bool)array_filter($to, static fn($recipient)=>strcasecmp($recipient, $email) === 0);
        $active = MNVTP_Portal::can_access($mnvtp_h);
        if (!$active || MNVTP_Account::frequency($uid) !== 'immediate') {
            if ($active && $tenant_receives) {
                MNVTP_Account::notify((int)$mnvtp_h->id);
            }
            $to = array_values(array_filter($to, static fn($recipient)=>strcasecmp($recipient, $email) !== 0));
        }
        return $to;
    }
    public static function guard(): void
    {
        $action = sanitize_key($_REQUEST['action'] ?? '');
        $ticket_request = (wp_doing_ajax() && str_starts_with($action, 'wpsc_')) || isset($_REQUEST['wpsc_attachment']) || isset($_REQUEST['wpsc_rest_attachment']);
        if (!$ticket_request || MNVTP_Portal::manager()) {
            return;
        }
        $mnvtp_h = MNVTP_Portal::household();
        if (!MNVTP_Portal::can_access($mnvtp_h) || !self::enabled($mnvtp_h)) {
            MNVTP_Portal::headers();
            wp_send_json_error(['message' => __('Bitte mit einem aktivierten Mieterzugang anmelden.', 'mietnivo-tenant-portal')], 403);
        }
        $ticket_id = absint($_REQUEST['ticket_id'] ?? $_REQUEST['ticket-id'] ?? 0);
        $attachment_id = absint($_REQUEST['wpsc_attachment'] ?? $_REQUEST['wpsc_rest_attachment'] ?? 0);
        if ($attachment_id) {
            $attachment = new WPSC_Attachment($attachment_id);
            if ($attachment->id && $attachment->ticket_id) {
                $ticket_id = (int)$attachment->ticket_id;
            }
        }
        if ($ticket_id) {
            $ticket = new WPSC_Ticket($ticket_id);
            if (!$ticket->id || self::owner_id($ticket) !== get_current_user_id()) {
                wp_send_json_error(['message' => __('Keine Berechtigung für dieses Ticket.', 'mietnivo-tenant-portal')], 403);
            }
        }
        // Read-only preflight; SupportCandy checks each action-specific nonce in its own write handler.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        foreach ($_FILES as $file) {
            if (!is_array($file) || is_array($file['name'] ?? null) || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                continue;
            }
            $tmp = $file['tmp_name'] ?? '';
            if (!is_uploaded_file($tmp)) {
                wp_send_json_error(['message' => __('Ungültiger Upload.', 'mietnivo-tenant-portal')], 400);
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
            if (filesize($tmp) > 8 * 1024 * 1024 || !in_array($mime, ['application/pdf','image/jpeg','image/png'], true)) {
                wp_send_json_error(['message' => __('Nur PDF, JPG oder PNG bis 8 MB.', 'mietnivo-tenant-portal')], 400);
            }
            if (str_starts_with($mime, 'image/')) {
                $size = @getimagesize($tmp);
                if (!$size || $size[0] * $size[1] > 12000000) {
                    wp_send_json_error(['message' => __('Das Foto darf höchstens 12 Megapixel haben.', 'mietnivo-tenant-portal')], 400);
                }
            }
        }
    }
    public static function link_ticket(object $ticket, ?object $household = null, ?int $legacy = null): void
    {
        global $wpdb;
        $uid = self::owner_id($ticket);
        $mnvtp_h = $household ?: ($uid ? MNVTP_Portal::household($uid) : null);
        if (!$mnvtp_h) {
            return;
        }
        $table = MNVTP_Portal::table('ticket_links');
        if (!$wpdb->get_var($wpdb->prepare('SELECT ticket_id FROM %i WHERE ticket_id=%d', $table, $ticket->id))) {
            MNVTP_Portal::insert('ticket_links', ['ticket_id' => $ticket->id,'household_id' => $mnvtp_h->id,'legacy_thread_id' => $legacy,'created_at' => MNVTP_Portal::now()]);
        }
        $fields = get_option('mnvtp_supportcandy_fields', []);
        $values = ['reference' => $mnvtp_h->reference, 'unit' => '', 'building' => ''];
        if ($mnvtp_h->unit_id) {
            $mnvtp_unit = MNVTP_Portal::unit((int)$mnvtp_h->unit_id);
            $values['unit'] = $mnvtp_unit->reference;
            $building = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('buildings'), $mnvtp_unit->building_id));
            $values['building'] = $building->reference ?? '';
        }
        foreach ($fields as $name => $slug) {
            $ticket->{$slug} = $values[$name] ?? '';
        }
        $ticket->save();
    }
    public static function render(object $mnvtp_h): string
    {
        if (!MNVTP_Portal::can_access($mnvtp_h) || !self::enabled($mnvtp_h)) {
            return '';
        }
        return '<section class="mnvtp-card mnvtp-tickets" id="mnvtp-messages"><h3>' . esc_html__('Ihre Anliegen', 'mietnivo-tenant-portal') . '</h3><p>' . esc_html__('Melden Sie ein Anliegen oder antworten Sie auf einen vorhandenen Vorgang. Hier sehen Sie den Bearbeitungsstand. Bei akuten Gefahren wenden Sie sich an die zuständigen Notdienste.', 'mietnivo-tenant-portal') . '</p>' . do_shortcode('[supportcandy]') . '</section>';
    }
    public static function admin_list(object $mnvtp_h): void
    {
        global $wpdb;
        echo '<section class="mnvtp-card"><h2>' . esc_html__('Tickets dieser Mietpartei', 'mietnivo-tenant-portal') . '</h2><p><a class="mnvtp-button" href="' . esc_url(admin_url('admin.php?page=wpsc-tickets')) . ('">' . esc_html__('Ticketverwaltung öffnen', 'mietnivo-tenant-portal') . '</a></p><ul>');
        $ids = $wpdb->get_col($wpdb->prepare('SELECT ticket_id FROM %i WHERE household_id=%d ORDER BY ticket_id DESC LIMIT 100', MNVTP_Portal::table('ticket_links'), $mnvtp_h->id));
        foreach ($ids as $id) {
            $t = new WPSC_Ticket((int)$id);
            if (!$t->id) {
                continue;
            }echo '<li><a href="' . esc_url(add_query_arg(['page' => 'wpsc-tickets','section' => 'ticket-list','ticket-id' => $id], admin_url('admin.php'))) . '">#' . (int)$id . ' · ' . esc_html($t->subject) . '</a> · ' . esc_html((string)($t->status->name ?? '')) . '</li>';
        }
        echo '</ul></section>';
    }
}
