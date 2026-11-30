<?php
defined('ABSPATH') || exit;
$mnvtp_has_current_consent = $mnvtp_preference && $mnvtp_preference->choice === 'portal' && $mnvtp_preference->version === MNVTP_Settings::consent_version();
$mnvtp_has_current_authority = $mnvtp_has_current_consent && (int)$mnvtp_preference->authority_confirmed === 1;
?>
  <section class="mnvtp-card <?php echo  $mnvtp_needs_communication ? 'mnvtp-communication-prompt' : '' ?>" id="mnvtp-preference" aria-labelledby="mnvtp-communication-title"><h3 id="mnvtp-communication-title"><?php echo  $mnvtp_needs_communication ? esc_html__('Bitte entscheiden Sie über die elektronische Zustellung', 'mietnivo-tenant-portal') : esc_html__('Digitale Kommunikation', 'mietnivo-tenant-portal') ?></h3><p><?php echo esc_html__('Ihre Mietpartei kann ausdrücklich die ausschließlich elektronische Übermittlung der in der Vereinbarung genannten Unterlagen wählen. Die Nutzung des Portals setzt keine Zustimmung zur digitalen Zustellung voraus.', 'mietnivo-tenant-portal'); ?></p>
    <p><strong><?php echo esc_html__('Aktuelle Wahl:', 'mietnivo-tenant-portal'); ?></strong> <?php echo  esc_html($mnvtp_preference && $mnvtp_preference->choice === 'portal' ? esc_html__('Elektronische Zustellung vereinbart', 'mietnivo-tenant-portal') : esc_html__('Keine aktive Vereinbarung zur digitalen Zustellung', 'mietnivo-tenant-portal')) ?><?php if ($mnvtp_preference) :
        ?> · <?php echo  esc_html(get_date_from_gmt($mnvtp_preference->created_at, 'd.m.Y H:i') . ' · Fassung ' . $mnvtp_preference->version) ?><?php
               endif; ?></p>
    <?php if (get_option('mnvtp_consent_enabled')) : ?>
      <details <?php echo  $mnvtp_needs_communication ? 'open' : '' ?>><summary><?php echo esc_html__('Vereinbarung lesen', 'mietnivo-tenant-portal'); ?></summary><p><?php echo  esc_html(MNVTP_Settings::consent_text()) ?></p><p class="mnvtp-small"><?php echo esc_html__( 'Textfassung', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(MNVTP_Settings::consent_version()) ?></p></details>
      <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('preference'); ?><input type="hidden" name="choice" value="portal"><label class="mnvtp-check"><input name="agree" type="checkbox" value="1" <?php echo  checked((bool)$mnvtp_has_current_consent, true, false) ?> required> <?php echo esc_html__('Ich stimme der Vereinbarung ausdrücklich zu: Für die erfassten Unterlagen genügt die elektronische Übermittlung; zusätzliche Papierbriefe entfallen.', 'mietnivo-tenant-portal'); ?></label><label class="mnvtp-check"><input name="authority" type="checkbox" value="1" <?php echo  checked((bool)$mnvtp_has_current_authority, true, false) ?> required> <?php echo esc_html__('Ich bin berechtigt, diese Wahl für die Mietpartei zu erklären, und habe sie mit den weiteren Vertragspartnern abgestimmt.', 'mietnivo-tenant-portal'); ?></label><button type="submit"><?php echo esc_html__('Wahl dokumentieren', 'mietnivo-tenant-portal'); ?></button></form>
    <?php else :
        ?><p class="mnvtp-empty"><?php echo esc_html__('Die Vereinbarung zur digitalen Zustellung wird noch vorbereitet. Bis zur Freigabe gelten Ihre bisherigen Kommunikationswege weiter.', 'mietnivo-tenant-portal'); ?></p><?php
    endif; ?>
    <?php if ($mnvtp_preference && $mnvtp_preference->choice === 'portal') :
        ?><form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>"><?php MNVTP_Portal::form('preference'); ?><input type="hidden" name="choice" value="widerrufen"><button type="submit" class="mnvtp-secondary"><?php echo esc_html__('Digitale Zustellung für die Zukunft widerrufen', 'mietnivo-tenant-portal'); ?></button></form><?php
    endif; ?>
    <p class="mnvtp-small"><?php echo esc_html__('Die Erklärung gilt für den gemeinsamen Zugang Ihrer Mietpartei. Sie ersetzt keine gesetzlich vorgeschriebene Form und bestätigt nicht automatisch den Zugang einzelner Schreiben.', 'mietnivo-tenant-portal'); ?></p>
  </section>
