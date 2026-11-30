<?php
defined('ABSPATH') || exit;
$mnvtp_current_rent = MNVTP_Portal::current_rent((int) $mnvtp_h->id);
$mnvtp_rent_history = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d ORDER BY effective_from DESC LIMIT 100', MNVTP_Portal::table('rent_terms'), $mnvtp_h->id));
?>
<section class="mnvtp-card">
    <h2><?php echo esc_html__('Vertragliche Mietbeträge', 'mietnivo-tenant-portal'); ?></h2>
    <?php if ($mnvtp_current_rent) :
        $mnvtp_amounts = MNVTP_Rent_Terms::amounts($mnvtp_current_rent); ?>
        <p><strong><?php echo esc_html__( 'Aktuell seit', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_current_rent->effective_from)) ?></strong></p>
        <dl class="mnvtp-data mnvtp-rent-data">
            <?php foreach ($mnvtp_amounts as $mnvtp_label => $mnvtp_cents) : ?>
                <dt><?php echo  esc_html($mnvtp_label) ?></dt><dd><?php echo  esc_html(MNVTP_Portal::euros($mnvtp_cents)) ?></dd>
            <?php endforeach; ?>
            <dt><?php echo esc_html__('Monatlicher Gesamtbetrag', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html(MNVTP_Portal::euros(array_sum($mnvtp_amounts))) ?></dd>
        </dl>
    <?php endif; ?>
    <form method="post" action="<?php echo  esc_url($mnvtp_endpoint) ?>">
        <?php MNVTP_Portal::form('rent'); ?>
        <input type="hidden" name="household_id" value="<?php echo  (int) $mnvtp_h->id ?>">
        <label for="mnvtp-rent-effective"><?php echo esc_html__('Gültig ab', 'mietnivo-tenant-portal'); ?></label><input type="date" id="mnvtp-rent-effective" name="effective_from" required>
        <label for="mnvtp-rent-amount"><?php echo esc_html__('Monatliche Nettokaltmiete (€)', 'mietnivo-tenant-portal'); ?></label><input id="mnvtp-rent-amount" name="rent_amount" inputmode="decimal" required>
        <div class="mnvtp-columns">
            <?php foreach (MNVTP_Rent_Terms::COSTS as $mnvtp_key => $mnvtp_label) : ?>
                <div><label for="mnvtp-rent-<?php echo  esc_attr($mnvtp_key) ?>"><?php echo  esc_html($mnvtp_label) ?> (€)</label>
                <input id="mnvtp-rent-<?php echo  esc_attr($mnvtp_key) ?><?php echo esc_html__( '" name="', 'mietnivo-tenant-portal' ); ?><?php echo  esc_attr($mnvtp_key . '_amount') ?>" inputmode="decimal"></div>
            <?php endforeach; ?>
        </div>
        <label for="mnvtp-advance-amount"><?php echo esc_html__('Nebenkostenvorauszahlung gesamt (€)', 'mietnivo-tenant-portal'); ?></label>
        <input id="mnvtp-advance-amount" name="advance_amount" inputmode="decimal" aria-describedby="mnvtp-rent-cost-help">
        <p id="mnvtp-rent-cost-help" class="mnvtp-small"><?php echo esc_html__('Bei einer Aufteilung bitte Betriebs- und Heizkosten angeben, bei Bedarf jeweils 0,00. Eine leere Garagenmiete behält den bisherigen Betrag bei. Zum Entfernen 0,00 eintragen.', 'mietnivo-tenant-portal'); ?></p>
        <button type="submit"><?php echo esc_html__('Mietbeträge speichern', 'mietnivo-tenant-portal'); ?></button>
    </form>
    <?php if ($mnvtp_rent_history) : ?>
        <h3><?php echo esc_html__('Bisherige und geplante Beträge', 'mietnivo-tenant-portal'); ?></h3>
        <div class="mnvtp-table-scroll"><table>
            <thead><tr><th><?php echo esc_html__('Gültig ab', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Monatliche Mietbestandteile', 'mietnivo-tenant-portal'); ?></th><th><?php echo esc_html__('Gesamt', 'mietnivo-tenant-portal'); ?></th></tr></thead>
            <tbody><?php foreach ($mnvtp_rent_history as $term) :
                $mnvtp_amounts = MNVTP_Rent_Terms::amounts($term); ?>
                <tr>
                    <td><?php echo  esc_html(mysql2date('d.m.Y', $term->effective_from)) ?><?php echo  $term->effective_from > MNVTP_Portal::today() ? esc_html__(' (zukünftig)', 'mietnivo-tenant-portal') : '' ?></td>
                    <td><?php foreach ($mnvtp_amounts as $mnvtp_label => $mnvtp_cents) :
                        ?><div><?php echo  esc_html($mnvtp_label . ': ' . MNVTP_Portal::euros($mnvtp_cents)) ?></div><?php
                        endforeach; ?></td>
                    <td><?php echo  esc_html(MNVTP_Portal::euros(array_sum($mnvtp_amounts))) ?></td>
                </tr>
                   <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
