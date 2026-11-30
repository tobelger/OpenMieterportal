<?php
defined('ABSPATH') || exit;
$mnvtp_profile_rent = MNVTP_Portal::current_rent((int) $mnvtp_h->id);
$mnvtp_future_rent = MNVTP_Portal::next_rent((int) $mnvtp_h->id);
if ($mnvtp_profile_rent) :
    $mnvtp_amounts = MNVTP_Rent_Terms::amounts($mnvtp_profile_rent);
    foreach ($mnvtp_amounts as $mnvtp_label => $mnvtp_cents) : ?>
        <dt><?php echo  esc_html($mnvtp_label) ?></dt><dd><?php echo  esc_html(MNVTP_Portal::euros($mnvtp_cents)) ?> <?php echo esc_html__( 'monatlich', 'mietnivo-tenant-portal' ); ?></dd>
    <?php endforeach; ?>
    <dt><?php echo esc_html__('Gültig seit', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_profile_rent->effective_from)) ?></dd>
    <dt><?php echo esc_html__('Monatlicher Gesamtbetrag', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo  esc_html(MNVTP_Portal::euros(array_sum($mnvtp_amounts))) ?></dd>
<?php else : ?>
    <dt><?php echo esc_html__('Mietbeträge', 'mietnivo-tenant-portal'); ?></dt><dd><?php echo esc_html__('Noch kein aktuell gültiger Stand hinterlegt', 'mietnivo-tenant-portal'); ?></dd>
<?php endif;
if ($mnvtp_future_rent) : ?>
    <dt><?php echo esc_html__( 'Geplante Beträge ab', 'mietnivo-tenant-portal' ); ?> <?php echo  esc_html(mysql2date('d.m.Y', $mnvtp_future_rent->effective_from)) ?></dt>
    <dd><?php foreach (MNVTP_Rent_Terms::amounts($mnvtp_future_rent) as $mnvtp_label => $mnvtp_cents) : ?>
        <div><?php echo  esc_html($mnvtp_label . ': ' . MNVTP_Portal::euros($mnvtp_cents)) ?></div>
        <?php endforeach; ?></dd>
<?php endif; ?>
