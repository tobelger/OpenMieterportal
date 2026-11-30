<?php

defined('ABSPATH') || exit;

final class MNVTP_Rent_Terms
{
    public const COSTS = [
        'operating' => 'Betriebskostenvorauszahlung (BKV)',
        'heating' => 'Heizkostenvorauszahlung (HK)',
        'garage' => 'Garagenmiete',
    ];

    public static function amounts(object $term): array
    {
        $mnvtp_amounts = [__('Nettokaltmiete', 'mietnivo-tenant-portal') => (int) $term->rent_cents];
        if (isset($term->operating_cents, $term->heating_cents)) {
            $mnvtp_amounts[self::COSTS['operating']] = (int) $term->operating_cents;
            $mnvtp_amounts[self::COSTS['heating']] = (int) $term->heating_cents;
        } else {
            $mnvtp_amounts[__('Nebenkostenvorauszahlung', 'mietnivo-tenant-portal')] = (int) $term->advance_cents;
        }
        if (!empty($term->garage_cents)) {
            $mnvtp_amounts[self::COSTS['garage']] = (int) $term->garage_cents;
        }
        return $mnvtp_amounts;
    }

    private static function form_amounts(array $data, ?object $existing): array
    {
        $rent = MNVTP_Domain::money_cents((string) ($data['rent_amount'] ?? ''));
        $advance = trim((string) ($data['advance_amount'] ?? ''));
        $operating = trim((string) ($data['operating_amount'] ?? ''));
        $heating = trim((string) ($data['heating_amount'] ?? ''));
        $garage = trim((string) ($data['garage_amount'] ?? ''));

        $mnvtp_amounts = ['rent_cents' => $rent];
        if ($garage !== '') {
            $mnvtp_amounts['garage_cents'] = MNVTP_Domain::money_cents($garage);
        }
        if ($operating === '' && $heating === '') {
            $mnvtp_cents = MNVTP_Domain::money_cents($advance);
            if (isset($existing->operating_cents, $existing->heating_cents) && $mnvtp_cents !== (int) $existing->advance_cents) {
                throw new InvalidArgumentException(esc_html__('Bitte Betriebskosten und Heizkosten getrennt angeben, um die vorhandene Aufteilung zu ändern.', 'mietnivo-tenant-portal'));
            }
            return $mnvtp_amounts + ['advance_cents' => $mnvtp_cents];
        }
        if ($operating === '' || $heating === '') {
            throw new InvalidArgumentException(esc_html__('Bitte Betriebskosten und Heizkosten angeben, bei Bedarf mit 0,00 Euro.', 'mietnivo-tenant-portal'));
        }
        $operating_cents = MNVTP_Domain::money_cents($operating);
        $heating_cents = MNVTP_Domain::money_cents($heating);
        $combined = $operating_cents + $heating_cents;
        if ($advance !== '' && MNVTP_Domain::money_cents($advance) !== $combined) {
            throw new InvalidArgumentException(esc_html__('Die Gesamtsumme der Vorauszahlung muss Betriebskosten und Heizkosten entsprechen.', 'mietnivo-tenant-portal'));
        }
        return $mnvtp_amounts + ['advance_cents' => $combined, 'operating_cents' => $operating_cents, 'heating_cents' => $heating_cents];
    }

    public static function save(object $household, array $input): void
    {
        global $wpdb;
        $effective = MNVTP_Domain::tenancy_date(trim((string) ($input['effective_from'] ?? '')));
        if (!$effective) {
            throw new InvalidArgumentException(esc_html__('Bitte das Gültigkeitsdatum angeben.', 'mietnivo-tenant-portal'));
        }
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException(esc_html__('Die Speicherung konnte nicht gestartet werden.', 'mietnivo-tenant-portal'));
        }
        try {
            $table = MNVTP_Portal::table('rent_terms');
            $households = MNVTP_Portal::table('households');
            if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d FOR UPDATE', $households, $household->id))) {
                throw new InvalidArgumentException(esc_html__('Die Mietpartei wurde nicht gefunden.', 'mietnivo-tenant-portal'));
            }
            $existing = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE household_id=%d AND effective_from=%s FOR UPDATE', $table, $household->id, $effective));
            $data = self::form_amounts($input, $existing) + [
                'household_id' => (int) $household->id,
                'effective_from' => $effective,
                'updated_at' => MNVTP_Portal::now(),
                'actor_id' => get_current_user_id(),
            ];
            if ($existing) {
                if (MNVTP_Data::update($table, $data, ['id' => $existing->id]) === false) {
                    throw new RuntimeException(esc_html__('Die Mietbeträge konnten nicht gespeichert werden.', 'mietnivo-tenant-portal'));
                }
                $id = (int) $existing->id;
            } else {
                MNVTP_Portal::insert('rent_terms', $data + ['created_at' => MNVTP_Portal::now()]);
                $id = (int) $wpdb->insert_id;
            }
            MNVTP_Portal::event('rent_terms_saved', (int) $household->id, $id);
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException(esc_html__('Die Mietbeträge konnten nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }
}
