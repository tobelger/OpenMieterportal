<?php
defined('ABSPATH') || exit;
$mnvtp_h = MNVTP_Portal::household();
$mnvtp_endpoint = admin_url('admin-post.php');
?>
<div class="mnvtp-portal">
  <?php if ($show_header ?? true) :
        ?><header class="mnvtp-head"><p class="mnvtp-eyebrow"><?php echo  esc_html(MNVTP_Settings::value('name')) ?></p><h2><?php echo esc_html__('Ihr Mieterportal', 'mietnivo-tenant-portal'); ?></h2><p><?php echo esc_html__('Ein gemeinsamer Zugang. Alles rund um Ihr Mietverhältnis.', 'mietnivo-tenant-portal'); ?></p></header><?php
  endif; ?>
<?php if (!is_user_logged_in()) : ?>
  <div class="mnvtp-columns">
    <?php if (!MNVTP_Portal::is_activation()) :
        ?><section class="mnvtp-card"><h3><?php echo esc_html__('Willkommen zurück', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Melden Sie sich mit dem gemeinsamen Zugang Ihrer Mietpartei an.', 'mietnivo-tenant-portal'); ?></p>
        <?php wp_login_form(['redirect' => MNVTP_Portal::url(), 'label_username' => __('E-Mail-Adresse oder Benutzername', 'mietnivo-tenant-portal'), 'label_password' => __('Passwort', 'mietnivo-tenant-portal'), 'label_remember' => __('Angemeldet bleiben', 'mietnivo-tenant-portal'), 'label_log_in' => __('Anmelden', 'mietnivo-tenant-portal')]); ?>
      <p><a href="<?php echo  esc_url(wp_lostpassword_url(MNVTP_Portal::url())) ?>"><?php echo esc_html__('Passwort vergessen?', 'mietnivo-tenant-portal'); ?></a></p>
    </section>
    <?php endif; if (MNVTP_Portal::is_activation()) :
        ?><section class="mnvtp-card" id="mnvtp-activation"><h3><?php echo esc_html__('Einladung erhalten?', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Scannen Sie den QR-Code auf Ihrem Brief oder geben Sie den Einladungscode ein. Pro Mietpartei wird genau ein Zugang eingerichtet.', 'mietnivo-tenant-portal'); ?></p>
      <form action="<?php echo  esc_url($mnvtp_endpoint) ?>" method="post" autocomplete="off"><?php MNVTP_Portal::form('activate'); ?>
        <label for="mnvtp-code"><?php echo esc_html__('Einladungscode', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-code" name="invite_code" required minlength="16" maxlength="64" spellcheck="false" autocapitalize="characters" autocomplete="off">
        <label for="mnvtp-email"><?php echo esc_html__('Gemeinsame Kontakt-E-Mail-Adresse', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-email" name="email" type="email" required maxlength="190" autocomplete="email">
        <p class="mnvtp-small"><?php echo esc_html__('An diese Adresse senden wir einen Link zur Bestätigung und zum Festlegen Ihres Passworts. Ihre Entscheidung zur digitalen Kommunikation treffen Sie anschließend separat im Portal.', 'mietnivo-tenant-portal'); ?></p>
        <?php if (get_privacy_policy_url()) : ?><p class="mnvtp-small"><?php echo esc_html__('Informationen zur Datenverarbeitung finden Sie in der', 'mietnivo-tenant-portal'); ?> <a href="<?php echo esc_url(get_privacy_policy_url()); ?>"><?php echo esc_html__('Datenschutzerklärung', 'mietnivo-tenant-portal'); ?></a>.</p><?php else : ?><p class="mnvtp-small"><?php echo esc_html__('Informationen zur Datenverarbeitung erhalten Sie von Ihrer Verwaltung.', 'mietnivo-tenant-portal'); ?></p><?php endif; ?>
        <button type="submit"><?php echo esc_html__('Aktivierungslink anfordern', 'mietnivo-tenant-portal'); ?></button>
      </form>
    </section>
    <?php else :
        ?><section class="mnvtp-card"><h3><?php echo esc_html__('Einladung erhalten?', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Aktivieren Sie den gemeinsamen Zugang mit dem Code aus Ihrem Einladungsbrief.', 'mietnivo-tenant-portal'); ?></p><a class="mnvtp-button" href="<?php echo  esc_url(MNVTP_Portal::activation_url()) ?>"><?php echo esc_html__('Zugang aktivieren', 'mietnivo-tenant-portal'); ?></a></section><?php
    endif; ?>
  </div>
<?php elseif (!MNVTP_Portal::can_access($mnvtp_h)) : ?>
  <section class="mnvtp-card"><h3><?php echo  MNVTP_Portal::manager() ? esc_html__('Verwaltungszugang', 'mietnivo-tenant-portal') : esc_html__('Zugang nicht verfügbar', 'mietnivo-tenant-portal') ?></h3>
    <p><?php echo  MNVTP_Portal::manager() ? 'Mietparteien, Einladungen und Inhalte verwalten Sie im WordPress-Verwaltungsbereich. Ihr Verwalterkonto wird keiner Mietpartei zugeordnet.' : esc_html__('Für dieses Konto ist der Mieterzugang noch nicht aktiviert, gesperrt oder die Zugangsfrist ist abgelaufen. Bitte verwenden Sie den Bestätigungslink aus Ihrer E-Mail oder wenden Sie sich an die Verwaltung.', 'mietnivo-tenant-portal') ?></p>
    <?php if (MNVTP_Portal::manager()) :
        ?><a class="mnvtp-button" href="<?php echo  esc_url(admin_url('admin.php?page=mietnivo-tenant-portal')) ?>"><?php echo esc_html__('Portal verwalten', 'mietnivo-tenant-portal'); ?></a><?php
    endif; ?>
    <p><a href="<?php echo  esc_url(wp_logout_url(MNVTP_Portal::url())) ?>"><?php echo esc_html__('Abmelden', 'mietnivo-tenant-portal'); ?></a></p>
  </section>
<?php else :
    $mnvtp_hid = (int) $mnvtp_h->id;
    $mnvtp_documents = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY created_at DESC, id DESC LIMIT 100', MNVTP_Portal::table('documents'), $mnvtp_hid));
    $mnvtp_meters = MNVTP_Portal::meters_for($mnvtp_h);
    $mnvtp_readings = MNVTP_Data::rows($wpdb->prepare('SELECT r.*, m.number, m.label, m.unit FROM %i r JOIN %i m ON m.id=r.meter_id WHERE r.household_id=%d ORDER BY r.read_at DESC, r.id DESC LIMIT 50', MNVTP_Portal::table('readings'), MNVTP_Portal::table('meters'), $mnvtp_hid));
    $mnvtp_threads = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY updated_at DESC, id DESC LIMIT 30', MNVTP_Portal::table('threads'), $mnvtp_hid));
    $mnvtp_preference = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY id DESC LIMIT 1', MNVTP_Portal::table('preferences'), $mnvtp_hid));
    $mnvtp_needs_communication = (bool) get_option('mnvtp_consent_enabled') && (!$mnvtp_preference || $mnvtp_preference->choice !== 'portal' || $mnvtp_preference->version !== MNVTP_Settings::consent_version());
    ?>
    <?php if ($mnvtp_needs_communication) :
        require __DIR__ . '/view-communication.php';
    endif; ?>
  <div class="mnvtp-account"><div><strong><?php echo  esc_html($mnvtp_h->label) ?></strong><span><?php echo  esc_html($mnvtp_h->unit_label) ?></span></div><details class="mnvtp-user-menu"><summary aria-label="<?php echo esc_attr__('Benutzerkonto', 'mietnivo-tenant-portal'); ?>"><svg viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="7" r="4"/><path d="M4 22v-2a8 8 0 0 1 16 0v2"/></svg><span class="screen-reader-text"><?php echo esc_html__('Benutzerkonto', 'mietnivo-tenant-portal'); ?></span><span aria-hidden="true">▾</span></summary><div class="mnvtp-user-dropdown"><a href="#mnvtp-account-profile"><?php echo esc_html__('Mein Profil', 'mietnivo-tenant-portal'); ?></a><a href="#mnvtp-settings"><?php echo esc_html__('Einstellungen', 'mietnivo-tenant-portal'); ?></a><a href="<?php echo  esc_url(wp_logout_url(MNVTP_Portal::url())) ?>"><?php echo esc_html__('Abmelden', 'mietnivo-tenant-portal'); ?></a></div></details></div>
    <?php if (isset($_GET['mnvtp_done'])) :
        ?><p class="mnvtp-notice" role="status"><?php echo esc_html__('Ihre Angaben wurden gespeichert. Vielen Dank.', 'mietnivo-tenant-portal'); ?></p><?php
    endif; ?>
  <nav class="mnvtp-nav" aria-label="<?php echo esc_attr__('Mieterportal', 'mietnivo-tenant-portal'); ?>"><a href="#mnvtp-contact"><?php echo esc_html__('Vertragsübersicht', 'mietnivo-tenant-portal'); ?></a><a href="#mnvtp-documents"><?php echo esc_html__('Dokumente', 'mietnivo-tenant-portal'); ?></a><a href="#mnvtp-messages"><?php echo esc_html__('Nachrichten', 'mietnivo-tenant-portal'); ?></a><a href="#mnvtp-readings"><?php echo esc_html__('Zählerstände', 'mietnivo-tenant-portal'); ?></a><a href="#mnvtp-preference"><?php echo esc_html__('Kommunikation', 'mietnivo-tenant-portal'); ?></a></nav>
  <section class="mnvtp-card" id="mnvtp-documents"><h3><?php echo esc_html__('Ihre Dokumente', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Der erste vollständige Abruf wird mit Zeitpunkt und Benutzerkonto gespeichert. Verträge, Abrechnungen und weitere Unterlagen für Ihre Mietpartei. Sie können die Dateien herunterladen und dauerhaft speichern.', 'mietnivo-tenant-portal'); ?></p>
    <?php if (!$mnvtp_documents) :
        ?><p class="mnvtp-empty"><?php echo esc_html__('Für Ihre Mietpartei wurden noch keine Dokumente bereitgestellt.', 'mietnivo-tenant-portal'); ?></p><?php
    endif; ?>
    <div class="mnvtp-doc-controls"><label for="mnvtp-document-type"><?php echo esc_html__('Dokumententyp', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-document-type"><option value=""><?php echo esc_html__('Alle Dokumententypen', 'mietnivo-tenant-portal'); ?></option><?php foreach (['vertrag','abrechnung','mitteilung','sonstiges'] as $mnvtp_category) :
        ?><option value="<?php echo  esc_attr($mnvtp_category) ?>"><?php echo  esc_html(MNVTP_Portal::category_label($mnvtp_category)) ?></option><?php
                                                                 endforeach; ?></select><label for="mnvtp-document-search"><?php echo esc_html__('Dokumente durchsuchen', 'mietnivo-tenant-portal'); ?></label><input type="search" id="mnvtp-document-search" placeholder="<?php echo esc_attr__('Titel oder Dateiname', 'mietnivo-tenant-portal'); ?>"></div>
    <div class="mnvtp-table-scroll"><table id="mnvtp-document-table"><thead><tr><th scope="col" aria-sort="none"><button type="button" data-mnvtp-sort="0"><?php echo esc_html__('Titel', 'mietnivo-tenant-portal'); ?> <span class="mnvtp-sort-icons" aria-hidden="true"><span>▲</span><span>▼</span></span></button></th><th scope="col" aria-sort="none"><button type="button" data-mnvtp-sort="1"><?php echo esc_html__('Dokumententyp', 'mietnivo-tenant-portal'); ?> <span class="mnvtp-sort-icons" aria-hidden="true"><span>▲</span><span>▼</span></span></button></th><th scope="col" aria-sort="descending"><button type="button" data-mnvtp-sort="2"><?php echo esc_html__('Bereitgestellt', 'mietnivo-tenant-portal'); ?> <span class="mnvtp-sort-icons" aria-hidden="true"><span>▲</span><span>▼</span></span></button></th><th scope="col" aria-sort="none"><button type="button" data-mnvtp-sort="3"><?php echo esc_html__('Abgerufen', 'mietnivo-tenant-portal'); ?> <span class="mnvtp-sort-icons" aria-hidden="true"><span>▲</span><span>▼</span></span></button></th><th scope="col"><?php echo esc_html__('Datei', 'mietnivo-tenant-portal'); ?></th></tr></thead><tbody><?php foreach ($mnvtp_documents as $mnvtp_doc) :
        ?><tr data-category="<?php echo  esc_attr($mnvtp_doc->category) ?>"><td><?php echo  esc_html($mnvtp_doc->title) ?></td><td><?php echo  esc_html(MNVTP_Portal::category_label($mnvtp_doc->category)) ?></td><td data-sort-value="<?php echo  esc_attr($mnvtp_doc->created_at) ?>"><?php echo  esc_html(get_date_from_gmt($mnvtp_doc->created_at, 'd.m.Y H:i')) ?></td><td data-sort-value="<?php echo  esc_attr($mnvtp_doc->first_download_at ?? '') ?>"><?php echo  !empty($mnvtp_doc->first_download_at) ? esc_html(get_date_from_gmt($mnvtp_doc->first_download_at, 'd.m.Y H:i:s')) : esc_html__('Noch nicht abgerufen', 'mietnivo-tenant-portal') ?></td><td><a href="<?php echo  esc_url(MNVTP_Portal::download_url((int)$mnvtp_doc->id)) ?>"><?php echo esc_html__('PDF herunterladen', 'mietnivo-tenant-portal'); ?><span class="screen-reader-text">: <?php echo  esc_html($mnvtp_doc->title) ?></span></a></td></tr><?php
                                                                                                                                                     endforeach; ?></tbody></table></div><p id="mnvtp-document-result" class="mnvtp-small" role="status"></p>

  </section>
    <?php if (MNVTP_Tickets::enabled($mnvtp_h)) :
        // SupportCandy shortcode HTML: authorization and escaped portal markup are handled in render().
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo MNVTP_Tickets::render($mnvtp_h);
    else : ?>
  <section class="mnvtp-card" id="mnvtp-messages"><h3><?php echo esc_html__('Nachrichten und Anliegen', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Für Ihre Fragen und Meldungen an die Verwaltung. Für akute Gefahren nutzen Sie bitte die zuständigen Notdienste. Das Portal ist kein Notrufdienst.', 'mietnivo-tenant-portal'); ?></p>
    <details class="mnvtp-compose"><summary><?php echo esc_html__('Neue Nachricht schreiben', 'mietnivo-tenant-portal'); ?></summary>
      <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('message'); ?>
        <label for="mnvtp-kind"><?php echo esc_html__('Worum geht es?', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-kind" name="kind"><option value="anliegen"><?php echo esc_html__('Allgemeines Anliegen', 'mietnivo-tenant-portal'); ?></option><option value="schaden"><?php echo esc_html__('Schaden oder Mangel melden', 'mietnivo-tenant-portal'); ?></option><option value="stammdaten"><?php echo esc_html__('Stammdatenänderung mitteilen', 'mietnivo-tenant-portal'); ?></option></select>
        <label for="mnvtp-subject"><?php echo esc_html__('Betreff', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-subject" name="subject" maxlength="160" required>
        <label for="mnvtp-body"><?php echo esc_html__('Ihre Nachricht', 'mietnivo-tenant-portal'); ?></label><textarea id="mnvtp-body" name="body" maxlength="5000" rows="5" required></textarea>
        <button type="submit"><?php echo esc_html__('Nachricht senden', 'mietnivo-tenant-portal'); ?></button>
      </form>
    </details>
        <?php if (!$mnvtp_threads) :
            ?><p class="mnvtp-empty"><?php echo esc_html__('Hier finden Sie künftig Ihre Nachrichten und die Antworten der Verwaltung.', 'mietnivo-tenant-portal'); ?></p><?php
        endif; ?>
        <?php foreach ($mnvtp_threads as $mnvtp_thread) :
            $mnvtp_messages = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE thread_id=%d ORDER BY id ASC LIMIT 100', MNVTP_Portal::table('messages'), $mnvtp_thread->id)); ?>
      <details class="mnvtp-thread"><summary><?php echo  esc_html($mnvtp_thread->subject) ?> <span class="mnvtp-badge"><?php echo  esc_html(str_replace('_', ' ', $mnvtp_thread->status)) ?></span></summary>
            <?php foreach ($mnvtp_messages as $mnvtp_message) :
                ?><article class="mnvtp-message"><p class="mnvtp-small"><strong><?php echo  (int) $mnvtp_message->user_id === (int) $mnvtp_h->user_id ? esc_html__('Ihre Mietpartei', 'mietnivo-tenant-portal') : esc_html__('Verwaltung', 'mietnivo-tenant-portal') ?></strong> · <?php echo  esc_html(get_date_from_gmt($mnvtp_message->created_at, 'd.m.Y H:i')) ?></p><p><?php echo  nl2br(esc_html($mnvtp_message->body)) ?></p></article><?php
            endforeach; ?>
        <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('reply'); ?><input type="hidden" name="thread_id" value="<?php echo  (int) $mnvtp_thread->id ?>"><label for="mnvtp-reply-<?php echo  (int) $mnvtp_thread->id ?>"><?php echo esc_html__('Antwort', 'mietnivo-tenant-portal'); ?></label><textarea id="mnvtp-reply-<?php echo  (int) $mnvtp_thread->id ?>" name="body" rows="3" maxlength="5000" required></textarea><button type="submit"><?php echo esc_html__('Antwort senden', 'mietnivo-tenant-portal'); ?></button></form>
      </details>
        <?php endforeach; ?>
  </section>
    <?php endif; ?>
  <section class="mnvtp-card" id="mnvtp-readings"><h3><?php echo esc_html__('Zählerstände', 'mietnivo-tenant-portal'); ?></h3><p><?php echo esc_html__('Bitte melden Sie nur die Werte der angezeigten Geräte. Geben Sie das tatsächliche Ablesedatum an. Meldungen werden vor einer Übernahme in die Abrechnung geprüft.', 'mietnivo-tenant-portal'); ?></p>
    <?php if ($mnvtp_meters) : ?>
      <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>" enctype="multipart/form-data"><?php MNVTP_Portal::form('reading'); ?>
        <label for="mnvtp-meter"><?php echo esc_html__('Zähler', 'mietnivo-tenant-portal'); ?></label><select id="mnvtp-meter" name="meter_id" required><?php foreach ($mnvtp_meters as $mnvtp_meter) :
            ?><option value="<?php echo  (int) $mnvtp_meter->id ?>"><?php echo  esc_html($mnvtp_meter->label . ' · Nr. ' . $mnvtp_meter->number . ' · ' . $mnvtp_meter->unit) ?></option><?php
                               endforeach; ?></select>
        <div class="mnvtp-columns"><div><label for="mnvtp-value"><?php echo esc_html__('Abgelesener Zählerstand', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-value" name="value" inputmode="decimal" pattern="[0-9]{1,10}([.,][0-9]{1,3})?" required placeholder="<?php echo esc_attr__( 'z. B. 123,456', 'mietnivo-tenant-portal' ); ?>"><small><?php echo esc_html__('Höchstens drei Nachkommastellen. Einheit siehe Zählerauswahl.', 'mietnivo-tenant-portal'); ?></small></div><div><label for="mnvtp-read-at"><?php echo esc_html__('Tatsächliches Ablesedatum', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-read-at" name="read_at" min="2000-01-01" max="<?php echo  esc_attr(wp_date('Y-m-d')) ?>" required></div></div>
        <label for="mnvtp-photo"><?php echo esc_html__('Zählerfoto (optional)', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-photo" name="photo" type="file" accept="image/jpeg,image/png"><small><?php echo esc_html__('JPG oder PNG, maximal 8 MB und 12 Megapixel. Bitte Gerätenummer und Anzeige lesbar fotografieren.', 'mietnivo-tenant-portal'); ?></small>
        <button type="submit"><?php echo esc_html__('Zählerstand melden', 'mietnivo-tenant-portal'); ?></button>
      </form>
    <?php else :
        ?><p class="mnvtp-empty"><?php echo esc_html__('Es wurden noch keine Zähler für Ihre Mietpartei zugeordnet. Bitte wenden Sie sich an die Verwaltung.', 'mietnivo-tenant-portal'); ?></p><?php
    endif; ?>
    <?php if ($mnvtp_readings) :
        ?><h4><?php echo esc_html__('Ihre letzten Meldungen', 'mietnivo-tenant-portal'); ?></h4><div class="mnvtp-table-scroll"><table><thead><tr><th><?php echo esc_html__('Gerät', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Abgelesen am', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Stand', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Bearbeitung', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Foto', 'mietnivo-tenant-portal'); ?></th></tr></thead><tbody><?php foreach ($mnvtp_readings as $mnvtp_r) :
    ?><tr><td><?php echo  esc_html($mnvtp_r->label . ' · ' . $mnvtp_r->number) ?></td><td><?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_r->read_at)) ?></td><td><?php echo  esc_html(MNVTP_Domain::reading_display((string)$mnvtp_r->value) . ' ' . $mnvtp_r->unit) ?></td><td><?php echo  esc_html($mnvtp_r->status === 'ungeprueft' ? esc_html__('Eingegangen, noch ungeprüft', 'mietnivo-tenant-portal') : ($mnvtp_r->status === 'bestaetigt' ? esc_html__('Von Verwaltung bestätigt', 'mietnivo-tenant-portal') : esc_html__('Rückfrage erforderlich', 'mietnivo-tenant-portal'))) ?></td><td><?php if ($mnvtp_r->photo_key) :
    ?><a href="<?php echo  esc_url(MNVTP_Portal::download_url((int) $mnvtp_r->id, true)) ?>"><?php echo esc_html__('Foto herunterladen', 'mietnivo-tenant-portal'); ?></a><?php
    else :
        ?>—<?php
    endif; ?></td></tr><?php
        endforeach; ?></tbody></table></div><?php
    endif; ?>
  </section>
  <section class="mnvtp-card" id="mnvtp-contact"><h3><?php echo esc_html__('Vertragsübersicht', 'mietnivo-tenant-portal'); ?></h3><dl class="mnvtp-data"><dt><?php echo esc_html__('Mietpartei', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html($mnvtp_h->label) ?></dd><dt><?php echo esc_html__('Wohnung / Vertrag', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html($mnvtp_h->unit_label) ?></dd><dt><?php echo esc_html__('Vertrags-/Mietparteiennummer', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html($mnvtp_h->reference) ?></dd><dt><?php echo esc_html__('Mietbeginn', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  !empty($mnvtp_h->tenancy_start) ? esc_html(mysql2date('d.m.Y', $mnvtp_h->tenancy_start)) : esc_html__('Noch nicht hinterlegt', 'mietnivo-tenant-portal') ?></dd><dt><?php echo esc_html__('Mietende', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  !empty($mnvtp_h->tenancy_end) ? esc_html(mysql2date('d.m.Y', $mnvtp_h->tenancy_end)) : 'Unbefristet / noch kein Mietende hinterlegt' ?></dd><dt><?php echo esc_html__('Mietverhältnis', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  !empty($mnvtp_h->tenancy_end) && $mnvtp_h->tenancy_end < MNVTP_Portal::today() ? esc_html__('Beendet', 'mietnivo-tenant-portal') : (!empty($mnvtp_h->tenancy_start) && $mnvtp_h->tenancy_start > MNVTP_Portal::today() ? esc_html__('Beginnt zukünftig', 'mietnivo-tenant-portal') : esc_html__('Laufend', 'mietnivo-tenant-portal')) ?></dd><?php if (!empty($mnvtp_h->notice_received)) :
        ?><dt><?php echo esc_html__('Kündigung / Vereinbarung erfasst', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_h->notice_received)) ?></dd><?php
                                                 endif; ?><?php $mnvtp_profile_deadline = MNVTP_Domain::access_deadline($mnvtp_h->tenancy_end ?? null); if ($mnvtp_profile_deadline) :
    ?><dt><?php echo esc_html__('Portalzugang längstens bis', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_profile_deadline)) ?> <?php echo esc_html__( 'einschließlich', 'mietnivo-tenant-portal' ); ?></dd><?php
                                                 endif; ?><?php require __DIR__ . '/view-rent-tenant.php'; ?></dl><p><?php echo esc_html__('Ihre Anschrift, Bankverbindung und Kontaktdaten können Sie unter', 'mietnivo-tenant-portal'); ?> <a href="#mnvtp-account-profile"><?php echo esc_html__('Mein Profil', 'mietnivo-tenant-portal'); ?></a> <?php echo esc_html__('pflegen. Bei Fragen zu Ihren Vertragsdaten schreiben Sie uns über', 'mietnivo-tenant-portal'); ?> <a href="#mnvtp-messages"><?php echo esc_html__('Nachrichten', 'mietnivo-tenant-portal'); ?></a>.</p></section>
    <?php if (!$mnvtp_needs_communication) :
        require __DIR__ . '/view-communication.php';
    endif; ?>
    <?php require __DIR__ . '/view-account.php'; ?>
<?php endif; ?>
  <footer class="mnvtp-foot"><p><?php echo esc_html__('Fragen zum Zugang?', 'mietnivo-tenant-portal'); ?> <a href="<?php echo  esc_url(home_url('/kontakt/')) ?>"><?php echo esc_html__('Kontakt zur Verwaltung', 'mietnivo-tenant-portal'); ?></a></p></footer>
</div>
