<?php

defined('ABSPATH') || exit;

final class MNVTP_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', static function () {
            add_menu_page(__('Mieterportal', 'mietnivo-tenant-portal'), __('Mieterportal', 'mietnivo-tenant-portal'), 'mnvtp_manage', 'mietnivo-tenant-portal', [self::class, 'render'], 'dashicons-building', 26);
            add_submenu_page('mietnivo-tenant-portal', __('Mieterportal', 'mietnivo-tenant-portal'), __('Übersicht', 'mietnivo-tenant-portal'), 'mnvtp_manage', 'mietnivo-tenant-portal', [self::class,'render']);
        });
        add_action('admin_enqueue_scripts', static function ($hook) {
            if ($hook === 'toplevel_page_mietnivo-tenant-portal') {
                wp_enqueue_style('mnvtp-admin', plugins_url('assets/portal.css', MNVTP_FILE), [], MNVTP_VERSION);
            }
        });
    }
    private static function household(int $id): object
    {
        global $wpdb;
        $mnvtp_h = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('households'), $id));
        if (!$mnvtp_h) {
            throw new InvalidArgumentException(esc_html__('Die Mietpartei wurde nicht gefunden.', 'mietnivo-tenant-portal'));
        }
        return $mnvtp_h;
    }
    public static function action(string $operation): void
    {
        global $wpdb;
        if (!MNVTP_Portal::manager()) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        check_admin_referer('mnvtp_' . $operation);
        if (in_array($operation, ['unit_update','unit_meter_save','unit_meter_assign','point_save','device_save','device_exchange'], true)) {
            MNVTP_Units_Admin::action($operation);
            return;
        }
        $mnvtp_hid = absint($_POST['household_id'] ?? 0);
        if ($operation === 'branding') {
            MNVTP_Settings::save(wp_unslash($_POST));
        } elseif ($operation === 'building') {
            MNVTP_Portal::insert('buildings', ['reference' => MNVTP_Portal::text('building_reference', 100), 'label' => MNVTP_Portal::text('building_label', 190), 'address' => MNVTP_Portal::text('address', 190)]);
            MNVTP_Portal::event('building_created', 0, (int)$wpdb->insert_id);
        } elseif ($operation === 'unit') {
            $bid = absint($_POST['building_id'] ?? 0);
            if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d', MNVTP_Portal::table('buildings'), $bid))) {
                throw new InvalidArgumentException(esc_html__('Bitte ein Gebäude auswählen.', 'mietnivo-tenant-portal'));
            }
            MNVTP_Portal::insert('units', ['building_id' => $bid, 'reference' => MNVTP_Portal::text('unit_reference', 100), 'label' => MNVTP_Portal::text('unit_name', 190)]);
            MNVTP_Portal::event('unit_created', 0, (int)$wpdb->insert_id);
        } elseif ($operation === 'household') {
            $email = sanitize_email(wp_unslash((string) ($_POST['expected_email'] ?? '')));
            if (!empty($_POST['expected_email']) && !is_email($email)) {
                throw new InvalidArgumentException(esc_html__('Bitte eine gültige E-Mail-Adresse angeben.', 'mietnivo-tenant-portal'));
            }
            $u = MNVTP_Portal::unit(absint($_POST['unit_id'] ?? 0));
            MNVTP_Portal::insert('households', ['unit_id' => $u->id, 'reference' => MNVTP_Portal::text('reference', 100), 'label' => MNVTP_Portal::text('label', 190), 'unit_label' => $u->address . ' · ' . $u->label, 'expected_email' => $email, 'status' => 'invited', 'created_at' => MNVTP_Portal::now()]);
            $mnvtp_hid = (int) $wpdb->insert_id;
            MNVTP_Portal::event('household_created', $mnvtp_hid);
        } elseif ($operation === 'settings') {
            update_option('mnvtp_consent_enabled', empty($_POST['consent_enabled']) ? 0 : 1);
            MNVTP_Portal::event('communication_settings_changed');
        } else {
            $mnvtp_h = self::household($mnvtp_hid);
            if ($operation === 'invite') {
                self::invite($mnvtp_h);
                return;
            }
            if ($operation === 'tenancy') {
                $data = MNVTP_Domain::tenancy_data(wp_unslash($_POST));
                $data['label'] = MNVTP_Portal::text('label', 190);
                $u = MNVTP_Portal::unit(absint($_POST['unit_id'] ?? 0));
                if (!empty($mnvtp_h->unit_id) && (int)$mnvtp_h->unit_id !== (int)$u->id) {
                    throw new InvalidArgumentException(esc_html__('Ein Wohnungswechsel benötigt ein neues Mietverhältnis.', 'mietnivo-tenant-portal'));
                }
                $data['unit_id'] = $u->id;
                $data['unit_label'] = $u->address . ' · ' . $u->label;
                if (MNVTP_Data::update(MNVTP_Portal::table('households'), $data, ['id' => $mnvtp_hid]) === false) {
                    throw new RuntimeException(esc_html__('Die Profildaten konnten nicht gespeichert werden.', 'mietnivo-tenant-portal'));
                }
                $updated = self::household($mnvtp_hid);
                MNVTP_Portal::expire_household($updated);
                MNVTP_Portal::event('tenancy_updated', $mnvtp_hid);
            } elseif ($operation === 'rent') {
                MNVTP_Rent_Terms::save($mnvtp_h, wp_unslash($_POST));
            } elseif ($operation === 'resend') {
                if ($mnvtp_h->status !== 'pending_email' || !$mnvtp_h->user_id || !MNVTP_Portal::activation_mail((int) $mnvtp_h->user_id)) {
                    throw new RuntimeException(esc_html__('Die Aktivierungsmail konnte nicht versendet werden. Bitte E-Mail-Konfiguration prüfen.', 'mietnivo-tenant-portal'));
                }
            } elseif ($operation === 'access') {
                $new_status = sanitize_key($_POST['access_status'] ?? '');
                if (!$mnvtp_h->user_id || !in_array($new_status, ['active', 'blocked'], true) || !in_array($mnvtp_h->status, ['active', 'blocked', 'expired'], true)) {
                    throw new InvalidArgumentException(esc_html__('Nur bereits aktivierte Zugänge können hier gesperrt oder wieder freigegeben werden.', 'mietnivo-tenant-portal'));
                }
                if ($new_status === 'active' && MNVTP_Portal::past_deadline($mnvtp_h)) {
                    throw new InvalidArgumentException(esc_html__('Die Zugangsfrist ist abgelaufen. Bitte zuerst das Mietende prüfen; eine Verlängerung über 25 Monate hinaus ist nicht möglich.', 'mietnivo-tenant-portal'));
                }
                MNVTP_Data::update(MNVTP_Portal::table('households'), ['status' => $new_status], ['id' => $mnvtp_hid]);
                if ($new_status === 'blocked') {
                    WP_Session_Tokens::get_instance((int) $mnvtp_h->user_id)->destroy_all();
                }
                MNVTP_Portal::event('access_' . $new_status, $mnvtp_hid);
            } elseif ($operation === 'document') {
                $title = MNVTP_Portal::text('title', 160);
                $mnvtp_category = sanitize_key($_POST['category'] ?? '');
                if (!in_array($mnvtp_category, ['vertrag', 'abrechnung', 'mitteilung', 'sonstiges'], true)) {
                    throw new InvalidArgumentException(esc_html__('Bitte eine Dokumentkategorie auswählen.', 'mietnivo-tenant-portal'));
                }
                // Raw upload metadata is validated by is_uploaded_file, finfo, size and image checks in MNVTP_Storage.
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $file = MNVTP_Storage::upload($_FILES['document'] ?? [], true);
                try {
                    MNVTP_Portal::insert('documents', array_merge(['household_id' => $mnvtp_hid, 'title' => $title, 'category' => $mnvtp_category, 'created_at' => MNVTP_Portal::now()], $file));
                } catch (Throwable $e) {
                    MNVTP_Storage::discard_unlinked($file['storage_key']);
                    throw $e;
                }
                MNVTP_Portal::event('document_uploaded', $mnvtp_hid, (int) $wpdb->insert_id);
                MNVTP_Portal::notify($mnvtp_hid, true);
            } elseif ($operation === 'meter') {
                $uid = absint($_POST['unit_id'] ?? 0);
                if ((int)$mnvtp_h->unit_id !== $uid) {
                    throw new InvalidArgumentException(esc_html__('Die Wohnung stimmt nicht mit dem Mietverhältnis überein.', 'mietnivo-tenant-portal'));
                }
                $data = wp_unslash($_POST);
                $data['active'] = 1;
                        MNVTP_Units_Admin::save_meter($uid, $data);
            } elseif ($operation === 'admin_reply') {
                if (MNVTP_Tickets::enabled($mnvtp_h)) {
                    throw new InvalidArgumentException(esc_html__('Bitte in der Ticketverwaltung antworten.', 'mietnivo-tenant-portal'));
                }
                $mnvtp_thread = MNVTP_Portal::owned('threads', absint($_POST['thread_id'] ?? 0), $mnvtp_hid);
                $status = sanitize_key($_POST['status'] ?? '');
                if (!in_array($status, ['offen', 'in_bearbeitung', 'erledigt'], true)) {
                    throw new InvalidArgumentException(esc_html__('Ungültiger Status.', 'mietnivo-tenant-portal'));
                }
                MNVTP_Portal::insert('messages', ['thread_id' => $mnvtp_thread->id, 'user_id' => get_current_user_id(), 'body' => MNVTP_Portal::text('body'), 'created_at' => MNVTP_Portal::now()]);
                MNVTP_Data::update(MNVTP_Portal::table('threads'), ['status' => $status, 'updated_at' => MNVTP_Portal::now()], ['id' => $mnvtp_thread->id]);
                MNVTP_Portal::event('admin_replied', $mnvtp_hid, (int) $mnvtp_thread->id);
                MNVTP_Portal::notify($mnvtp_hid, true);
            } elseif ($operation === 'admin_reading') {
                self::save_reading($mnvtp_h, wp_unslash($_POST));
            } elseif ($operation === 'review_reading') {
                $reading = MNVTP_Portal::owned('readings', absint($_POST['reading_id'] ?? 0), $mnvtp_hid);
                $status = sanitize_key($_POST['status'] ?? '');
                if (!in_array($status, ['bestaetigt', 'rueckfrage'], true)) {
                    throw new InvalidArgumentException(esc_html__('Ungültiger Prüfstatus.', 'mietnivo-tenant-portal'));
                }
                MNVTP_Data::update(MNVTP_Portal::table('readings'), ['status' => $status], ['id' => $reading->id]);
                MNVTP_Portal::event('reading_' . $status, $mnvtp_hid, (int) $reading->id);
            }
        }
        wp_safe_redirect(add_query_arg(['page' => 'mietnivo-tenant-portal', 'household_id' => $mnvtp_hid, 'mnvtp_done' => 1], admin_url('admin.php')));
        exit;
    }
    public static function save_reading(object $mnvtp_h, array $data): int
    {
        global $wpdb;
        if (!MNVTP_Portal::manager()) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        $date = MNVTP_Domain::date((string)($data['read_at'] ?? ''));
        $mnvtp_meter = MNVTP_Portal::meter_for_reading(absint($data['meter_id'] ?? 0), $mnvtp_h, $date, true);
        return MNVTP_Meters::transaction((int)$mnvtp_meter->point_id, static function () use ($mnvtp_h, $data, $date) {
            $mnvtp_meter = MNVTP_Portal::meter_for_reading(absint($data['meter_id'] ?? 0), $mnvtp_h, $date, true);
            global $wpdb;
            $mnvtp_value = MNVTP_Domain::reading((string)($data['value'] ?? ''));
            $source = sanitize_key($data['source'] ?? '');
            if (!in_array($source, ['verwaltung', 'ista', 'messdienst'], true)) {
                throw new InvalidArgumentException(esc_html__('Bitte eine gültige Quelle auswählen.', 'mietnivo-tenant-portal'));
            }
            $exists = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE meter_id=%d AND read_at=%s', MNVTP_Portal::table('readings'), $mnvtp_meter->id, $date));
            if ($exists) {
                throw new InvalidArgumentException(esc_html__('Für diesen Zähler und Ablesetag ist bereits ein Stand vorhanden. Bitte den vorhandenen Eintrag prüfen.', 'mietnivo-tenant-portal'));
            }
            if (MNVTP_Portal::insert('readings', ['household_id' => (int)$mnvtp_h->id, 'meter_id' => (int)$mnvtp_meter->id, 'value' => $mnvtp_value, 'read_at' => $date, 'source' => $source, 'status' => 'bestaetigt', 'photo_key' => '', 'created_at' => MNVTP_Portal::now()]) === false) {
                throw new RuntimeException(esc_html__('Die Ablesung konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
            $id = (int)$wpdb->insert_id;
            MNVTP_Portal::event('admin_reading_created', (int)$mnvtp_h->id, $id);
            return $id;
        });
    }
    private static function invite(object $mnvtp_h): void
    {
        global $wpdb;
        if (get_post_status((int) get_option('mnvtp_page_id')) !== 'publish') {
            throw new RuntimeException(esc_html__('Das Portal befindet sich in Vorbereitung. Einladungen sind erst nach Veröffentlichung der geprüften Portalseite möglich.', 'mietnivo-tenant-portal'));
        }
        if ($mnvtp_h->user_id || $mnvtp_h->status !== 'invited') {
            throw new RuntimeException(esc_html__('Diese Mietpartei hat bereits einen Zugang. Ein weiterer Zugang wird nicht erstellt.', 'mietnivo-tenant-portal'));
        }
        $lock = MNVTP_Domain::token();
        $locked = $wpdb->query($wpdb->prepare('UPDATE %i SET registration_lock=%s WHERE id=%d AND user_id IS NULL AND registration_lock=%s AND status=%s', MNVTP_Portal::table('households'), $lock, $mnvtp_h->id, '', 'invited'));
        if ($locked !== 1) {
            throw new RuntimeException(esc_html__('Für diese Mietpartei läuft bereits eine Registrierung. Bitte den Vorgang prüfen.', 'mietnivo-tenant-portal'));
        }
        $token = MNVTP_Domain::invitation_token();
        $expires = gmdate('Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS);
        try {
            MNVTP_Data::update(MNVTP_Portal::table('invites'), ['state' => 'revoked'], ['household_id' => $mnvtp_h->id, 'state' => 'open']);
            MNVTP_Portal::insert('invites', ['household_id' => $mnvtp_h->id, 'token_hash' => MNVTP_Domain::token_hash($token), 'expires_at' => $expires, 'state' => 'open', 'created_at' => MNVTP_Portal::now()]);
            $invite_id = (int) $wpdb->insert_id;
        } finally {
            MNVTP_Data::update(MNVTP_Portal::table('households'), ['registration_lock' => ''], ['id' => $mnvtp_h->id, 'registration_lock' => $lock]);
        }
        MNVTP_Portal::event('invitation_issued', (int) $mnvtp_h->id, $invite_id);
        MNVTP_Portal::headers();
        $url = MNVTP_Portal::activation_url() . '#einladung=' . $token;
        wp_enqueue_style('mnvtp-letter', plugins_url('assets/portal.css', MNVTP_FILE), [], MNVTP_VERSION);
        wp_enqueue_script('mnvtp-qr', plugins_url('assets/qrcode.js', MNVTP_FILE), [], MNVTP_VERSION, true);
        wp_enqueue_script('mnvtp-letter-tools', plugins_url('assets/portal.js', MNVTP_FILE), ['mnvtp-qr'], MNVTP_VERSION, true);
        ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title><?php echo esc_html__('Einladung ins Mieterportal', 'mietnivo-tenant-portal'); ?></title><?php wp_print_styles('mnvtp-letter'); ?></head><body class="mnvtp-letter"><main class="mnvtp-letter-paper"><header class="mnvtp-letter-brand"><img src="<?php echo  esc_url(MNVTP_Settings::value('logo')) ?><?php echo esc_html__( '" alt="', 'mietnivo-tenant-portal' ); ?><?php echo  esc_attr(MNVTP_Settings::value('name')) ?>"></header><div class="mnvtp-letter-sender"><?php echo  esc_html(MNVTP_Settings::value('name') . ' · ' . str_replace("\n", ' · ', MNVTP_Settings::value('address'))) ?></div><address class="mnvtp-letter-recipient"><strong><?php echo  esc_html($mnvtp_h->label) ?></strong><br><?php echo  nl2br(esc_html($mnvtp_h->unit_label)) ?></address><div class="mnvtp-letter-date"><?php echo  esc_html(MNVTP_Settings::value('city')) ?>, <?php echo  esc_html(wp_date('d.m.Y')) ?></div><article class="mnvtp-letter-content"><h1><?php echo esc_html__('Ihr Zugang zum Mieterportal', 'mietnivo-tenant-portal'); ?></h1><p><?php echo esc_html__('Guten Tag,', 'mietnivo-tenant-portal'); ?></p><p><?php echo esc_html__('mit Ihrem gemeinsamen Mieterzugang können Sie Unterlagen abrufen, Nachrichten an die Verwaltung senden und Zählerstände melden.', 'mietnivo-tenant-portal'); ?></p><div class="mnvtp-letter-activation"><div><h2><?php echo esc_html__('So aktivieren Sie Ihren Zugang', 'mietnivo-tenant-portal'); ?></h2><ol><li><?php echo esc_html__('Scannen Sie den QR-Code oder öffnen Sie die unten genannte Adresse.', 'mietnivo-tenant-portal'); ?></li><li><?php echo esc_html__('Geben Sie den Einladungscode und die gemeinsame Kontakt-E-Mail-Adresse Ihrer Mietpartei ein.', 'mietnivo-tenant-portal'); ?></li><li><?php echo esc_html__('Öffnen Sie unsere Bestätigungs-E-Mail und legen Sie Ihr Passwort fest.', 'mietnivo-tenant-portal'); ?></li></ol></div><div data-mnvtp-qr="<?php echo  esc_attr($url) ?><?php echo esc_html__( '" aria-label="', 'mietnivo-tenant-portal' ); ?><?php echo esc_attr__( 'QR-Code zur einmaligen Aktivierung', 'mietnivo-tenant-portal' ); ?>"></div></div><p class="mnvtp-letter-url"><?php echo  esc_html(MNVTP_Portal::activation_url()) ?></p><p class="mnvtp-code"><?php echo  esc_html($token) ?></p><p class="mnvtp-letter-valid"><?php echo esc_html__( 'Einmalig verwendbar bis', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(get_date_from_gmt($expires, 'd.m.Y H:i')) ?> <?php echo esc_html__( 'Uhr. Ein neuer Einladungsbrief ersetzt frühere ungenutzte Codes.', 'mietnivo-tenant-portal' ); ?></p><?php if ($mnvtp_h->expected_email) :
    ?><p><?php echo esc_html__('Bitte verwenden Sie die bereits mit der Verwaltung vereinbarte E-Mail-Adresse.', 'mietnivo-tenant-portal'); ?></p><?php
        endif; ?><p><?php echo esc_html__('Für Ihren Vertrag gibt es einen gemeinsamen Zugang. Stimmen Sie die Nutzung innerhalb Ihrer Mietpartei ab und bewahren Sie den Brief vertraulich auf.', 'mietnivo-tenant-portal'); ?></p><p><?php echo esc_html__('Die elektronische Zustellung vereinbaren Sie anschließend gesondert im Portal. Allein durch die Aktivierung ändern sich Ihre bisherigen Kommunikationswege nicht.', 'mietnivo-tenant-portal'); ?></p><p><?php echo esc_html__('Freundliche Grüße', 'mietnivo-tenant-portal'); ?><br><?php echo  esc_html(MNVTP_Settings::value('name')) ?></p></article><footer class="mnvtp-letter-footer"><strong><?php echo  esc_html(MNVTP_Settings::value('name')) ?></strong><br><?php echo  nl2br(esc_html(MNVTP_Settings::value('address'))) ?><br><?php echo  esc_html(MNVTP_Settings::value('phone') . ' · ' . MNVTP_Settings::value('email')) ?><br><?php echo  esc_html(MNVTP_Settings::value('website')) ?></footer></main><div class="mnvtp-no-print mnvtp-letter-tools"><button type="button" id="mnvtp-print"><?php echo esc_html__('Brief drucken / als PDF speichern', 'mietnivo-tenant-portal'); ?></button><p><a href="<?php echo  esc_url(admin_url('admin.php?page=mietnivo-tenant-portal&household_id=' . (int) $mnvtp_h->id)) ?>"><?php echo esc_html__('Zurück zur Verwaltung', 'mietnivo-tenant-portal'); ?></a></p><p><?php echo esc_html__('Der Code wird nicht im Klartext gespeichert. Drucken oder speichern Sie diesen Brief jetzt sicher. Die Empfängeranschrift vor dem Versand bitte prüfen und gegebenenfalls ergänzen.', 'mietnivo-tenant-portal'); ?></p></div><?php wp_print_scripts(['mnvtp-qr', 'mnvtp-letter-tools']); ?></body></html><?php
        exit;
    }
    private static function unit_select(string $id, int $selected = 0): void
    {
        global $wpdb;
        $units = MNVTP_Data::rows($wpdb->prepare('SELECT u.*, b.address FROM %i u JOIN %i b ON b.id=u.building_id ORDER BY b.address,u.label', MNVTP_Portal::table('units'), MNVTP_Portal::table('buildings')));
        echo '<label for="' . esc_attr($id) . ('">' . esc_html__('Wohnung', 'mietnivo-tenant-portal') . '</label><select required id="') . esc_attr($id) . ('" name="unit_id"><option value="">' . esc_html__('Bitte auswählen', 'mietnivo-tenant-portal') . '</option>');
        foreach ($units as $u) {
            echo '<option value="' . (int)$u->id . '" ' . selected($selected, $u->id, false) . '>' . esc_html($u->address . ' · ' . $u->label) . '</option>';
        }
        echo '</select>';
    }
    public static function render(): void
    {
        if (!MNVTP_Portal::manager()) {
            wp_die(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
        global $wpdb;
        $mnvtp_endpoint = admin_url('admin-post.php');
        $search = mb_substr(sanitize_text_field(wp_unslash((string)($_GET['mnvtp_search'] ?? ''))), 0, 190);
        $building_filter = absint($_GET['mnvtp_building'] ?? 0);
        $unit_filter = absint($_GET['mnvtp_unit'] ?? 0);
        $status_filter = sanitize_key($_GET['mnvtp_status'] ?? '');
        $status_labels = ['invited' => __('Noch nicht registriert', 'mietnivo-tenant-portal'), 'pending_email' => __('E-Mail-Bestätigung offen', 'mietnivo-tenant-portal'), 'active' => __('Aktiv', 'mietnivo-tenant-portal'), 'blocked' => __('Gesperrt', 'mietnivo-tenant-portal'), 'expired' => __('Abgelaufen', 'mietnivo-tenant-portal')];
        if (!isset($status_labels[$status_filter])) {
            $status_filter = '';
        }
        $where = ['1=1'];
        $params = [MNVTP_Portal::table('households'), MNVTP_Portal::table('units'), MNVTP_Portal::table('buildings')];
        if ($search !== '' && MNVTP_Crypto::configured()) {
            $ids = MNVTP_Data::search_households($search);
            $ids = $ids ?: [0];
            $where[] = 'h.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
            array_push($params, ...array_map('intval', $ids));
        } elseif ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(h.label LIKE %s OR h.reference LIKE %s OR h.unit_label LIKE %s OR b.label LIKE %s OR b.address LIKE %s OR u.reference LIKE %s)';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        if ($building_filter) {
            $where[] = 'u.building_id=%d';
            $params[] = $building_filter;
        }
        if ($unit_filter) {
            $where[] = 'h.unit_id=%d';
            $params[] = $unit_filter;
        }
        if ($status_filter !== '') {
            $where[] = 'h.status=%s';
            $params[] = $status_filter;
        }
        $from = ' FROM %i h LEFT JOIN %i u ON u.id=h.unit_id LEFT JOIN %i b ON b.id=u.building_id WHERE ' . implode(' AND ', $where);
        $count_sql = 'SELECT COUNT(*)' . $from;
        // All table identifiers, filter values and matched IDs are bound; fragments contain only fixed operators.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total = (int)$wpdb->get_var($wpdb->prepare($count_sql, ...$params));
        $per_page = 10;
        $pages = max(1, (int)ceil($total / $per_page));
        $list_page = min($pages, max(1, absint($_GET['mnvtp_paged'] ?? 1)));
        $list_sql = 'SELECT h.*' . $from . ' ORDER BY h.unit_label, h.label, h.id LIMIT %d OFFSET %d';
        // Same bound filter query, with bound integer pagination; not SQL received from a request.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $households = MNVTP_Data::rows($wpdb->prepare($list_sql, ...array_merge($params, [$per_page, ($list_page - 1) * $per_page])));
        $list_args = array_filter(['page' => 'mietnivo-tenant-portal', 'mnvtp_search' => $search, 'mnvtp_building' => $building_filter, 'mnvtp_unit' => $unit_filter, 'mnvtp_status' => $status_filter, 'mnvtp_paged' => $list_page], static fn($v)=>$v !== '' && $v !== 0);
        $mnvtp_hid = absint($_GET['household_id'] ?? 0);
        $selected = $mnvtp_hid ? self::household($mnvtp_hid) : null;
        try {
            MNVTP_Crypto::ring();
            $storage = true;
        } catch (Throwable $e) {
            $storage = false;
        }
        $mail_errors = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE kind=\'mail_failed\'', MNVTP_Portal::table('events')));
        ?><div class="wrap mnvtp-admin mnvtp-portal"><h1><?php echo esc_html__('Mieterportal verwalten', 'mietnivo-tenant-portal'); ?></h1><p><?php echo esc_html__( 'Ein Zugang je Mietpartei · Vorbereitete Pilotversion', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(MNVTP_VERSION) ?></p>
        <?php if (get_post_status((int) get_option('mnvtp_page_id')) !== 'publish') :
            ?><div class="notice notice-info"><p><?php echo esc_html__('Das Portal ist noch privat und nur für die Verwaltung sichtbar. Einladungen bleiben gesperrt. Vor Veröffentlichung müssen die Testkopie, der Dateispeicher und der E-Mail-Versand geprüft sein.', 'mietnivo-tenant-portal'); ?></p></div><?php
        endif; ?>
        <?php if (isset($_GET['mnvtp_done'])) :
            ?><div class="notice notice-success"><p><?php echo esc_html__('Die Angaben wurden gespeichert.', 'mietnivo-tenant-portal'); ?></p></div><?php
        endif; ?>
        <?php if (!$storage) :
            ?><div class="notice notice-warning"><p><?php echo esc_html__('Der unabhängige Datenschlüssel ist noch nicht eingerichtet. Dokument- und Fotouploads bleiben bis zur Einrichtung von MNVTP_KEY_FILE gesperrt.', 'mietnivo-tenant-portal'); ?></p></div><?php
        endif; ?>
        <?php if ($mail_errors) :
            ?><div class="notice notice-warning"><p><?php echo (int) $mail_errors ?> <?php echo esc_html__( 'fehlgeschlagene E-Mail-Versandvorgänge wurden protokolliert. Bitte Zustellung prüfen; ein erfolgreicher Versandaufruf bestätigt noch keinen Eingang beim Empfänger.', 'mietnivo-tenant-portal' ); ?></p></div><?php
        endif; ?>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Gebäude und Wohnungen', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Wohnungen und Zähler bleiben bestehen. Für jeden Mieterwechsel wird ein neues Mietverhältnis mit eigenem Zugang angelegt.', 'mietnivo-tenant-portal'); ?></p>
        <?php $buildings = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i ORDER BY address', MNVTP_Portal::table('buildings'))); foreach ($buildings as $b) :
            ?><details><summary><?php echo  esc_html($b->label) ?></summary><ul><?php $units = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE building_id=%d ORDER BY label', MNVTP_Portal::table('units'), $b->id)); foreach ($units as $u) :
    ?><li><strong><?php echo  esc_html($u->label) ?></strong> · <?php echo  esc_html($u->reference) ?> · <a href="<?php echo  esc_url(MNVTP_Units_Admin::url((int)$u->id)) ?>"><?php echo esc_html__('Wohnung und Zähler bearbeiten', 'mietnivo-tenant-portal'); ?></a> · <a href="<?php echo  esc_url(add_query_arg(['page' => 'mietnivo-tenant-portal','mnvtp_building' => $b->id,'mnvtp_unit' => $u->id], admin_url('admin.php'))) ?>"><?php echo esc_html__('Mietverhältnisse dieser Wohnung anzeigen', 'mietnivo-tenant-portal'); ?></a></li><?php
            endforeach; ?></ul></details><?php
        endforeach; ?>
        <div class="mnvtp-columns"><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><h3><?php echo esc_html__('Gebäude anlegen', 'mietnivo-tenant-portal'); ?></h3><?php MNVTP_Portal::form('building'); ?><label for="mnvtp-building-ref"><?php echo esc_html__('Gebäudenummer', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-building-ref" name="building_reference" maxlength="100" required><label for="mnvtp-building-name"><?php echo esc_html__('Gebäudebezeichnung', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-building-name" name="building_label" maxlength="190" required><label for="mnvtp-building-address"><?php echo esc_html__('Anschrift', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-building-address" name="address" maxlength="190" required><button><?php echo esc_html__('Gebäude speichern', 'mietnivo-tenant-portal'); ?></button></form>
        <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><h3><?php echo esc_html__('Wohnung anlegen', 'mietnivo-tenant-portal'); ?></h3><?php MNVTP_Portal::form('unit'); ?><label for="mnvtp-building-choice"><?php echo esc_html__('Gebäude', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-building-choice" name="building_id" required><option value=""><?php echo esc_html__('Bitte auswählen', 'mietnivo-tenant-portal'); ?></option><?php foreach ($buildings as $b) :
            ?><option value="<?php echo  (int)$b->id ?>"><?php echo  esc_html($b->label) ?></option><?php
                                    endforeach; ?></select><label for="mnvtp-unit-ref"><?php echo esc_html__('Wohnungsnummer', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-unit-ref" name="unit_reference" maxlength="100" required><label for="mnvtp-unit-name"><?php echo esc_html__('Wohnungsbezeichnung', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-unit-name" name="unit_name" maxlength="190" required><button><?php echo esc_html__('Wohnung speichern', 'mietnivo-tenant-portal'); ?></button></form></div></section>
        <div class="mnvtp-columns"><section class="mnvtp-card"><h2><?php echo esc_html__('Mietparteien', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Wählen Sie die Mietpartei, für die Sie Dokumente oder Nachrichten bereitstellen möchten.', 'mietnivo-tenant-portal'); ?></p>
        <form method="get" action="<?php echo  esc_url(admin_url('admin.php')) ?>" class="mnvtp-household-filter"><input type="hidden" name="page" value="mietnivo-tenant-portal"><?php if ($mnvtp_hid) :
            ?><input type="hidden" name="household_id" value="<?php echo (int) $mnvtp_hid ?>"><?php
                                   endif; ?>
        <label for="mnvtp-search"><?php echo esc_html__('Freitextsuche', 'mietnivo-tenant-portal'); ?></label><input type="search" id="mnvtp-search" name="mnvtp_search" maxlength="190" value="<?php echo  esc_attr($search) ?><?php echo esc_html__( '" placeholder="', 'mietnivo-tenant-portal' ); ?><?php echo esc_attr__( 'Name, Vertragsnummer, Wohnung oder Anschrift', 'mietnivo-tenant-portal' ); ?>">
        <label for="mnvtp-filter-building"><?php echo esc_html__('Gebäude filtern', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-filter-building" name="mnvtp_building"><option value="0"><?php echo esc_html__('Alle Gebäude', 'mietnivo-tenant-portal'); ?></option><?php foreach ($buildings as $b) :
            ?><option value="<?php echo  (int)$b->id ?>" <?php echo  selected($building_filter, $b->id, false) ?>><?php echo  esc_html($b->label) ?></option><?php
                                         endforeach; ?></select>
        <label for="mnvtp-filter-unit"><?php echo esc_html__('Wohnung filtern', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-filter-unit" name="mnvtp_unit"><option value="0"><?php echo esc_html__('Alle Wohnungen', 'mietnivo-tenant-portal'); ?></option><?php $filter_units = MNVTP_Data::rows($wpdb->prepare('SELECT u.*,b.address FROM %i u JOIN %i b ON b.id=u.building_id ORDER BY b.address,u.label', MNVTP_Portal::table('units'), MNVTP_Portal::table('buildings'))); foreach ($filter_units as $u) :
            ?><option value="<?php echo  (int)$u->id ?>" <?php echo  selected($unit_filter, $u->id, false) ?>><?php echo  esc_html($u->address . ' · ' . $u->label) ?></option><?php
                                     endforeach; ?></select>
        <label for="mnvtp-filter-status"><?php echo esc_html__('Zugangsstatus filtern', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-filter-status" name="mnvtp_status"><option value=""><?php echo esc_html__('Alle Zugangsstatus', 'mietnivo-tenant-portal'); ?></option><?php foreach ($status_labels as $mnvtp_key => $mnvtp_label) :
            ?><option value="<?php echo  esc_attr($mnvtp_key) ?>" <?php echo  selected($status_filter, $mnvtp_key, false) ?>><?php echo  esc_html($mnvtp_label) ?></option><?php
                                       endforeach; ?></select><p><button type="submit"><?php echo esc_html__('Mietparteien filtern', 'mietnivo-tenant-portal'); ?></button> <a href="<?php echo  esc_url(add_query_arg(['page' => 'mietnivo-tenant-portal'], admin_url('admin.php'))) ?>"><?php echo esc_html__('Filter zurücksetzen', 'mietnivo-tenant-portal'); ?></a></p></form>
        <p class="mnvtp-list-count" role="status"><?php echo esc_html($total ? (($list_page - 1) * $per_page + 1) . '–' . min($list_page * $per_page, $total) . ' von ' . $total . esc_html__(' Mietparteien', 'mietnivo-tenant-portal') : esc_html__('Keine Mietparteien für diese Filter gefunden.', 'mietnivo-tenant-portal')) ?></p><ul class="mnvtp-households"><?php foreach ($households as $mnvtp_h) :
            ?><li><a href="<?php echo  esc_url(add_query_arg(array_merge($list_args, ['household_id' => $mnvtp_h->id]), admin_url('admin.php'))) ?>"><?php echo  esc_html($mnvtp_h->label) ?></a><small><?php echo  esc_html($mnvtp_h->unit_label . ' · ' . $mnvtp_h->reference . ' · ' . $mnvtp_h->status) ?></small></li><?php
                                                endforeach; ?></ul>
        <?php if ($pages > 1) :
            ?><nav class="mnvtp-pagination" aria-label="<?php echo esc_attr__('Mietparteien blättern', 'mietnivo-tenant-portal'); ?>"><?php if ($list_page > 1) :
    ?><a class="mnvtp-button" rel="prev" href="<?php echo  esc_url(add_query_arg(array_merge($list_args, ['mnvtp_paged' => $list_page - 1,'household_id' => $mnvtp_hid ?: false]), admin_url('admin.php'))) ?>"><?php echo esc_html__('Zurück', 'mietnivo-tenant-portal'); ?></a><?php
            endif; ?><span><?php echo esc_html__( 'Seite', 'mietnivo-tenant-portal' ); ?> <?php echo (int) $list_page ?> <?php echo esc_html__( 'von', 'mietnivo-tenant-portal' ); ?> <?php echo (int) $pages ?></span><?php if ($list_page < $pages) :
    ?><a class="mnvtp-button" rel="next" href="<?php echo  esc_url(add_query_arg(array_merge($list_args, ['mnvtp_paged' => $list_page + 1,'household_id' => $mnvtp_hid ?: false]), admin_url('admin.php'))) ?>"><?php echo esc_html__('Weiter', 'mietnivo-tenant-portal'); ?></a><?php
            endif; ?></nav><?php
        endif; ?></section>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Mietpartei anlegen', 'mietnivo-tenant-portal'); ?></h2><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('household'); ?><label for="mnvtp-reference"><?php echo esc_html__('Eindeutige Vertrags-/Mietparteiennummer', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-reference" name="reference" maxlength="100" required><label for="mnvtp-label"><?php echo esc_html__('Bezeichnung der Mietpartei', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-label" name="label" maxlength="190" required><?php self::unit_select('mnvtp-unit'); ?><label for="mnvtp-expected"><?php echo esc_html__('Vereinbarte Kontakt-E-Mail (optional)', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-expected" name="expected_email" type="email" maxlength="190"><p class="mnvtp-small"><?php echo esc_html__('Wenn hinterlegt, kann nur diese E-Mail-Adresse die Einladung einlösen. Ohne Vorgabe legitimiert der vertrauliche Brief die erstmalige Registrierung.', 'mietnivo-tenant-portal'); ?></p><button type="submit"><?php echo esc_html__('Mietpartei anlegen', 'mietnivo-tenant-portal'); ?></button></form></section></div>
        <?php if ($selected) :
            $mnvtp_h = $selected; ?>
        <section class="mnvtp-card"><h2><?php echo  esc_html($mnvtp_h->label) ?></h2><p><?php echo  esc_html($mnvtp_h->unit_label) ?> · <?php echo  esc_html($mnvtp_h->reference) ?></p><p><strong><?php echo esc_html__('Zugang:', 'mietnivo-tenant-portal'); ?></strong> <?php echo  esc_html($mnvtp_h->status) ?></p>
            <?php if (!$mnvtp_h->user_id) :
                ?><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>" target="_blank"><?php MNVTP_Portal::form('invite'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><button type="submit"><?php echo esc_html__('Einladungsbrief mit QR-Code erstellen', 'mietnivo-tenant-portal'); ?></button></form><p class="mnvtp-small"><?php echo esc_html__('30 Tage gültig. Frühere ungenutzte Einladungen werden ungültig.', 'mietnivo-tenant-portal'); ?></p>
            <?php elseif ($mnvtp_h->status === 'pending_email') :
                ?><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('resend'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><button type="submit"><?php echo esc_html__('Aktivierungsmail erneut senden', 'mietnivo-tenant-portal'); ?></button></form>
            <?php else :
                ?><p><?php echo esc_html__('Ein Zugang ist zugeordnet. Es wird kein weiterer Zugang für diesen Vertrag erstellt.', 'mietnivo-tenant-portal'); ?></p><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('access'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><input type="hidden" name="access_status" value="<?php echo  in_array($mnvtp_h->status, ['blocked', 'expired'], true) ? 'active' : 'blocked' ?>"><button type="submit"><?php echo  in_array($mnvtp_h->status, ['blocked', 'expired'], true) ? esc_html__('Zugang wieder freigeben', 'mietnivo-tenant-portal') : esc_html__('Mieterzugang sperren', 'mietnivo-tenant-portal') ?></button></form><?php
            endif; ?>
        </section>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Mieterprofil und Kündigung', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Die Angaben werden der Mietpartei im Profil angezeigt. Das Erfassen einer Kündigung versendet keine Erklärung.', 'mietnivo-tenant-portal'); ?></p>
        <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('tenancy'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>">
        <label for="mnvtp-profile-label"><?php echo esc_html__('Mietpartei', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-profile-label" name="label" maxlength="190" required value="<?php echo  esc_attr($mnvtp_h->label) ?>">
            <?php self::unit_select('mnvtp-profile-unit', (int)($mnvtp_h->unit_id ?? 0)); ?><p class="mnvtp-small"><?php echo esc_html__('Bei einem Mieterwechsel ein neues Mietverhältnis mit dieser Wohnung anlegen. Der bisherige Vertrag und seine Unterlagen bleiben erhalten.', 'mietnivo-tenant-portal'); ?></p>
        <div class="mnvtp-columns"><div><label for="mnvtp-tenancy-start"><?php echo esc_html__('Mietbeginn', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-tenancy-start" name="tenancy_start" value="<?php echo  esc_attr($mnvtp_h->tenancy_start ?? '') ?>"></div><div><label for="mnvtp-tenancy-end"><?php echo esc_html__('Mietende', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-tenancy-end" name="tenancy_end" value="<?php echo  esc_attr($mnvtp_h->tenancy_end ?? '') ?>"></div></div>
        <label for="mnvtp-notice-received"><?php echo esc_html__('Kündigung / Vereinbarung eingegangen am', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-notice-received" name="notice_received" value="<?php echo  esc_attr($mnvtp_h->notice_received ?? '') ?>">
        <label for="mnvtp-termination-by"><?php echo esc_html__('Beendigungsart', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-termination-by" name="termination_by"><?php foreach (['' => __('Keine Kündigung erfasst', 'mietnivo-tenant-portal'), 'mieter' => __('Kündigung durch Mietpartei', 'mietnivo-tenant-portal'), 'vermieter' => 'Kündigung durch Verwaltung / Vermieter', 'aufhebung' => __('Aufhebungsvereinbarung', 'mietnivo-tenant-portal')] as $mnvtp_key => $caption) :
            ?><option value="<?php echo  esc_attr($mnvtp_key) ?>" <?php echo  selected($mnvtp_h->termination_by ?? '', $mnvtp_key, false) ?>><?php echo  esc_html($caption) ?></option><?php
                                        endforeach; ?></select>
            <?php $deadline = MNVTP_Domain::access_deadline($mnvtp_h->tenancy_end ?? null); ?><p><strong><?php echo esc_html__('Portalzugang längstens bis:', 'mietnivo-tenant-portal'); ?></strong> <?php echo  $deadline ? esc_html(mysql2date('d.m.Y', $deadline)) . ' einschließlich (Europe/Berlin)' : esc_html__('Noch kein Mietende hinterlegt', 'mietnivo-tenant-portal') ?></p><p class="mnvtp-small"><?php echo esc_html__('25 Kalendermonate nach Mietende. Danach werden auch bestehende Sitzungen gesperrt. Eine frühere manuelle Sperre bleibt möglich. Dokumente werden durch die Zugangssperre nicht gelöscht.', 'mietnivo-tenant-portal'); ?></p><button type="submit"><?php echo esc_html__('Profil und Kündigung speichern', 'mietnivo-tenant-portal'); ?></button></form></section>
            <?php require __DIR__ . '/view-rent-admin.php'; ?>
            <?php MNVTP_Account::admin_card($mnvtp_h); ?><section class="mnvtp-card"><h2><?php echo esc_html__('Dokument bereitstellen', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Wählen Sie eine PDF-Datei aus und stellen Sie diese der ausgewählten Mietpartei bereit. Bereitgestellte PDFs werden nicht überschrieben; Korrekturen stellen Sie als neues Dokument mit einem eindeutigen Titel bereit. Vor jedem Abruf werden Dateigröße und SHA-256-Prüfsumme geprüft. Unter jedem bereitgestellten Dokument sehen Sie „Durch Mietpartei abgerufen“ mit Datum, Uhrzeit und Konto-ID oder „Noch nicht durch die Mietpartei abgerufen“. Verwaltungsabrufe zählen nicht.', 'mietnivo-tenant-portal'); ?></p><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>" enctype="multipart/form-data"><?php MNVTP_Portal::form('document'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><label for="mnvtp-doctitle"><?php echo esc_html__('Titel', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-doctitle" name="title" maxlength="160" required><label for="mnvtp-category"><?php echo esc_html__('Kategorie', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-category" name="category"><option value="vertrag"><?php echo esc_html__('Vertrag', 'mietnivo-tenant-portal'); ?></option><option value="abrechnung"><?php echo esc_html__('Abrechnung', 'mietnivo-tenant-portal'); ?></option><option value="mitteilung"><?php echo esc_html__('Mitteilung', 'mietnivo-tenant-portal'); ?></option><option value="sonstiges"><?php echo esc_html__('Sonstiges', 'mietnivo-tenant-portal'); ?></option></select><label for="mnvtp-docfile"><?php echo esc_html__('PDF-Datei (maximal 15 MB)', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-docfile" name="document" type="file" accept="application/pdf" required><p class="mnvtp-small"><?php echo esc_html__( 'Empfänger: ausschließlich', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html($mnvtp_h->label . ' · ' . $mnvtp_h->unit_label) ?> <?php echo esc_html__( 'und berechtigte Verwalter.', 'mietnivo-tenant-portal' ); ?></p><button type="submit" <?php echo  $storage ? '' : 'disabled' ?>><?php echo esc_html__('PDF bereitstellen', 'mietnivo-tenant-portal'); ?></button></form>
            <?php $docs = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY id DESC LIMIT 100', MNVTP_Portal::table('documents'), $mnvtp_h->id)); ?><ul class="mnvtp-filelist"><?php foreach ($docs as $mnvtp_doc) :
                ?><li><div><strong><?php echo  esc_html($mnvtp_doc->title) ?></strong><small><?php echo  esc_html($mnvtp_doc->category . ' · ' . $mnvtp_doc->filename) ?></small><small><?php echo  !empty($mnvtp_doc->first_download_at) ? esc_html__('Durch Mietpartei abgerufen: ', 'mietnivo-tenant-portal') . esc_html(get_date_from_gmt($mnvtp_doc->first_download_at, 'd.m.Y H:i:s')) . ' · Konto-ID ' . (int) $mnvtp_doc->first_download_user_id : esc_html__('Noch nicht durch die Mietpartei abgerufen', 'mietnivo-tenant-portal') ?></small></div><a href="<?php echo  esc_url(MNVTP_Portal::download_url((int) $mnvtp_doc->id)) ?>"><?php echo esc_html__('PDF prüfen', 'mietnivo-tenant-portal'); ?></a></li><?php
            endforeach; ?></ul></section>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Messstellen und Zählergeräte der Wohnung', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Messstellen, Geräte und Gültigkeitszeiträume verwalten Sie direkt an der Wohnung.', 'mietnivo-tenant-portal'); ?></p><a class="mnvtp-button" href="<?php echo  esc_url(MNVTP_Units_Admin::url((int)$mnvtp_h->unit_id)) ?>"><?php echo esc_html__('Messstellen und Geräte bearbeiten', 'mietnivo-tenant-portal'); ?></a><?php $mnvtp_meters = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE unit_id=%d ORDER BY label,number', MNVTP_Portal::table('meters'), (int)$mnvtp_h->unit_id)); ?></section>
        <section class="mnvtp-card" id="mnvtp-admin-reading"><h2><?php echo esc_html__('Zählerstand eintragen', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Für Ablesungen der Verwaltung oder eines Messdienstes. Datum und Quelle werden gespeichert; der Stand bleibt dem Wohnungszähler zugeordnet.', 'mietnivo-tenant-portal'); ?></p><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('admin_reading'); ?><input type="hidden" name="household_id" value="<?php echo  (int)$mnvtp_h->id ?>"><label for="mnvtp-admin-meter"><?php echo esc_html__('Zähler', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-admin-meter" name="meter_id" required><option value=""><?php echo esc_html__('Bitte auswählen', 'mietnivo-tenant-portal'); ?></option><?php foreach ($mnvtp_meters as $m) :
            ?><option value="<?php echo  (int)$m->id ?>"><?php echo  esc_html($m->label . ' · ' . $m->number . ' · ' . $m->unit) ?></option><?php
                                                             endforeach; ?></select><label for="mnvtp-admin-read-at"><?php echo esc_html__('Ablesedatum', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-admin-read-at" name="read_at" max="<?php echo  esc_attr(MNVTP_Portal::today()) ?>" required><label for="mnvtp-admin-value"><?php echo esc_html__('Zählerstand (ohne Tausenderpunkte)', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-admin-value" name="value" inputmode="decimal" placeholder="<?php echo esc_attr__( 'z. B. 1234,567', 'mietnivo-tenant-portal' ); ?>" required><label for="mnvtp-admin-source"><?php echo esc_html__('Quelle', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-admin-source" name="source"><option value="verwaltung"><?php echo esc_html__('Eigene Ablesung / Verwaltung', 'mietnivo-tenant-portal'); ?></option><option value="ista"><?php echo esc_html__('ista', 'mietnivo-tenant-portal'); ?></option><option value="messdienst"><?php echo esc_html__('Anderer Messdienst', 'mietnivo-tenant-portal'); ?></option></select><p class="mnvtp-small"><?php echo esc_html__('Verwaltungseinträge werden als bestätigt gespeichert. Es erfolgt keine automatische Übernahme in WISO.', 'mietnivo-tenant-portal'); ?></p><button type="submit"><?php echo esc_html__('Zählerstand speichern', 'mietnivo-tenant-portal'); ?></button></form></section>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Zählerstandsmeldungen prüfen', 'mietnivo-tenant-portal'); ?></h2><?php $mnvtp_readings = MNVTP_Data::rows($wpdb->prepare('SELECT r.*, m.label, m.number, m.unit FROM %i r JOIN %i m ON m.id=r.meter_id WHERE r.household_id=%d ORDER BY r.id DESC LIMIT 100', MNVTP_Portal::table('readings'), MNVTP_Portal::table('meters'), $mnvtp_h->id)); foreach ($mnvtp_readings as $mnvtp_r) :
            ?><details class="mnvtp-thread"><summary><?php echo  esc_html($mnvtp_r->label . ' · ' . $mnvtp_r->number . ' · ' . MNVTP_Domain::reading_display((string)$mnvtp_r->value) . ' ' . $mnvtp_r->unit . ' · ' . $mnvtp_r->read_at . ' · Quelle: ' . $mnvtp_r->source . ' · ' . $mnvtp_r->status) ?></summary><?php if ($mnvtp_r->photo_key) :
    ?><p><a href="<?php echo  esc_url(MNVTP_Portal::download_url((int) $mnvtp_r->id, true)) ?>"><?php echo esc_html__('Zählerfoto herunterladen', 'mietnivo-tenant-portal'); ?></a></p><?php
            endif; ?><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('review_reading'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><input type="hidden" name="reading_id" value="<?php echo  (int) $mnvtp_r->id ?>"><label for="mnvtp-review-<?php echo  (int) $mnvtp_r->id ?>"><?php echo esc_html__('Prüfung', 'mietnivo-tenant-portal'); ?></label><select name="status" id="mnvtp-review-<?php echo  (int) $mnvtp_r->id ?>"><option value="bestaetigt"><?php echo esc_html__('Bestätigt', 'mietnivo-tenant-portal'); ?></option><option value="rueckfrage"><?php echo esc_html__('Rückfrage erforderlich', 'mietnivo-tenant-portal'); ?></option></select><button type="submit"><?php echo esc_html__('Prüfstatus speichern', 'mietnivo-tenant-portal'); ?></button></form><p class="mnvtp-small"><?php echo esc_html__('Die Prüfung überträgt keine Daten automatisch in WISO oder eine Abrechnung.', 'mietnivo-tenant-portal'); ?></p></details><?php
                                      endforeach; ?></section>
            <?php if (MNVTP_Tickets::enabled($mnvtp_h)) :
                MNVTP_Tickets::admin_list($mnvtp_h);
            else : ?>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Nachrichten beantworten', 'mietnivo-tenant-portal'); ?></h2><?php $mnvtp_threads = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY updated_at DESC, id DESC LIMIT 50', MNVTP_Portal::table('threads'), $mnvtp_h->id)); foreach ($mnvtp_threads as $t) :
            ?><details class="mnvtp-thread"><summary><?php echo  esc_html($t->subject . ' · ' . $t->kind . ' · ' . $t->status) ?></summary><?php $mnvtp_messages = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE thread_id=%d ORDER BY id LIMIT 100', MNVTP_Portal::table('messages'), $t->id)); foreach ($mnvtp_messages as $m) :
    ?><article class="mnvtp-message"><p class="mnvtp-small"><?php echo  (int) $m->user_id === (int) $mnvtp_h->user_id ? esc_html__('Mietpartei', 'mietnivo-tenant-portal') : esc_html__('Verwaltung', 'mietnivo-tenant-portal') ?> · <?php echo  esc_html(get_date_from_gmt($m->created_at, 'd.m.Y H:i')) ?></p><p><?php echo  nl2br(esc_html($m->body)) ?></p></article><?php
            endforeach; ?><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('admin_reply'); ?><input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>"><input type="hidden" name="thread_id" value="<?php echo  (int) $t->id ?>"><label for="mnvtp-answer-<?php echo  (int) $t->id ?>"><?php echo esc_html__('Antwort', 'mietnivo-tenant-portal'); ?></label><textarea id="mnvtp-answer-<?php echo  (int) $t->id ?>" name="body" rows="4" maxlength="5000" required></textarea><label for="mnvtp-state-<?php echo  (int) $t->id ?>"><?php echo esc_html__('Status', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-state-<?php echo  (int) $t->id ?>" name="status"><option value="in_bearbeitung"><?php echo esc_html__('In Bearbeitung', 'mietnivo-tenant-portal'); ?></option><option value="offen"><?php echo esc_html__('Offen', 'mietnivo-tenant-portal'); ?></option><option value="erledigt"><?php echo esc_html__('Erledigt', 'mietnivo-tenant-portal'); ?></option></select><button type="submit"><?php echo esc_html__('Antwort senden', 'mietnivo-tenant-portal'); ?></button></form></details><?php
                                      endforeach; ?></section>
            <?php endif; ?>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Dokumentierte Kommunikationswahl', 'mietnivo-tenant-portal'); ?></h2><?php $prefs = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY id DESC LIMIT 30', MNVTP_Portal::table('preferences'), $mnvtp_h->id)); if (!$prefs) :
            ?><p><?php echo esc_html__('Noch keine Erklärung abgegeben.', 'mietnivo-tenant-portal'); ?></p><?php
                                      endif; foreach ($prefs as $mnvtp_p) :
                                            ?><details><summary><?php echo  esc_html($mnvtp_p->choice . ' · ' . get_date_from_gmt($mnvtp_p->created_at, 'd.m.Y H:i') . ' · ' . $mnvtp_p->version) ?></summary><p><?php echo  esc_html($mnvtp_p->wording) ?></p><p><?php echo esc_html__( 'Vertretungsberechtigung bestätigt:', 'mietnivo-tenant-portal' ); ?> <?php echo  (int) $mnvtp_p->authority_confirmed ? esc_html__('Ja', 'mietnivo-tenant-portal') : 'Nein / Widerruf' ?></p></details><?php
                                      endforeach; ?></section>
        <?php endif; ?>
        <section class="mnvtp-card"><h2><?php echo esc_html__('Freigabe der Kommunikationsvereinbarung', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Die Textfassung ist ein Entwurf. Vor einer Freigabe müssen Wortlaut, Vertretung der Mietpartei, Zustellung und alternative Kommunikationswege rechtlich und organisatorisch abgestimmt sein.', 'mietnivo-tenant-portal'); ?></p><details><summary><?php echo esc_html__('Entwurf lesen', 'mietnivo-tenant-portal'); ?></summary><p><?php echo  esc_html(MNVTP_Settings::consent_text()) ?></p><p><?php echo esc_html__( 'Fassung:', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(MNVTP_Settings::consent_version()) ?></p></details><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('settings'); ?><label class="mnvtp-check"><input type="checkbox" name="consent_enabled" value="1" <?php echo  checked((bool) get_option('mnvtp_consent_enabled'), true, false) ?>> <?php echo esc_html__('Der Text und die Abläufe sind abgestimmt. Die freiwillige Wahl darf im Portal angeboten werden.', 'mietnivo-tenant-portal'); ?></label><button type="submit"><?php echo esc_html__('Freigabe speichern', 'mietnivo-tenant-portal'); ?></button></form></section>
        <?php MNVTP_Settings::render(); ?>
        </div><?php
    }
}
