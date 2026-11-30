<?php

defined('ABSPATH') || exit;

/** Stable apartment measuring points and replaceable physical devices. */
final class MNVTP_Meters
{
    private static function manager(): void
    {
        if (!MNVTP_Portal::manager()) {
            throw new RuntimeException(esc_html__('Keine Berechtigung.', 'mietnivo-tenant-portal'));
        }
    }
    public static function point(int $id, int $unit_id): object
    {
        global $wpdb;
        $mnvtp_p = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND unit_id=%d', MNVTP_Portal::table('meter_points'), $id, $unit_id));
        if (!$mnvtp_p) {
            throw new InvalidArgumentException(esc_html__('Diese Messstelle gehört nicht zur Wohnung.', 'mietnivo-tenant-portal'));
        } return $mnvtp_p;
    }
    /** Idempotent additive conversion: one point per existing device, without guessing room/installation dates. */
    public static function migrate(): bool
    {
        global $wpdb;
        $pending = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE point_id IS NULL AND unit_id IS NOT NULL AND unit_id>0 LIMIT 1', MNVTP_Portal::table('meters')));
        if ($wpdb->last_error) {
            throw new RuntimeException(esc_html__('Die Messstellen konnten nicht geprüft werden.', 'mietnivo-tenant-portal'));
        }
        if (!$pending) {
            return true; // Ordinary upgrades do not rescan all historic readings.
        }
        $lock = 'mnvtp_meter_points_migration_lock';
        if (!add_option($lock, time(), '', 'no')) {
            if ((int)get_option($lock) > time() - 120) {
                return false;
            }
            delete_option($lock);
            if (!add_option($lock, time(), '', 'no')) {
                return false;
            }
        }
        $wpdb->query('START TRANSACTION');
        try {
            $snapshot = static function () use ($wpdb): array {
                $result = [];
                foreach (['meters' => 'id,household_id,unit_id,number,label,unit,active,installed_on,removed_on', 'readings' => '*'] as $name => $columns) {
                    $hash = hash_init('sha256');
                    $cursor = 0;
                    $count = 0;
                    do {
                        // Fixed allow-listed column lists only; identifiers and cursor are bound.
                        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $batch = MNVTP_Data::rows($wpdb->prepare("SELECT {$columns} FROM %i WHERE id>%d ORDER BY id LIMIT 100", MNVTP_Portal::table($name), $cursor), ARRAY_A);
                        if ($wpdb->last_error) {
                            throw new RuntimeException('Migration snapshot failed.');
                        }
                        foreach ($batch as $row) {
                            hash_update($hash, wp_json_encode($row) . "\n");
                            $cursor = (int)$row['id'];
                            $count++;
                        }
                    } while (count($batch) === 100);
                    $result[$name] = ['count' => $count, 'sha256' => hash_final($hash)];
                }
                return $result;
            };
            $before = $snapshot();
            do {
                $mnvtp_meters = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE point_id IS NULL AND unit_id IS NOT NULL AND unit_id>0 ORDER BY id LIMIT 100', MNVTP_Portal::table('meters')));
                foreach ($mnvtp_meters as $m) {
                    $pid = (int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE legacy_meter_id=%d', MNVTP_Portal::table('meter_points'), $m->id));
                    if (!$pid) {
                        MNVTP_Portal::insert('meter_points', ['unit_id' => $m->unit_id,'label' => $m->label,'unit' => $m->unit,'legacy_meter_id' => $m->id]);
                        $pid = (int)$wpdb->insert_id;
                    }
                    if (MNVTP_Data::update(MNVTP_Portal::table('meters'), ['point_id' => $pid], ['id' => $m->id]) === false) {
                        throw new RuntimeException(esc_html__('Die Messstellen konnten nicht übernommen werden.', 'mietnivo-tenant-portal'));
                    }
                }
            } while (count($mnvtp_meters) === 100);
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('Die Messstellen konnten nicht übernommen werden.', 'mietnivo-tenant-portal'));
            }
            $after = $snapshot();
            if ($before !== $after) {
                throw new RuntimeException(esc_html__('Die Datenprüfung der Messstellen-Umstellung ist fehlgeschlagen.', 'mietnivo-tenant-portal'));
            }
            $wpdb->query('COMMIT');
            if (!get_option('mnvtp_meter_points_migration_report')) {
                update_option('mnvtp_meter_points_migration_report', ['devices' => $before['meters']['count'],'readings' => $before['readings']['count'],'unchanged' => true,'at' => MNVTP_Portal::now(),'sha256' => hash('sha256', wp_json_encode($before))], false);
            }
            return true;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        } finally {
            delete_option($lock);
        }
    }
    private static function text(array $mnvtp_d, string $mnvtp_key, int $max): string
    {
        $v = sanitize_text_field((string)($mnvtp_d[$mnvtp_key] ?? ''));
        if ($v === '' || mb_strlen($v) > $max) {
            throw new InvalidArgumentException(esc_html__('Bitte alle Pflichtfelder in der erlaubten Länge ausfüllen.', 'mietnivo-tenant-portal'));
        } return $v;
    }
    private static function transaction(int $point_id, callable $work)
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            // Portable write lock: serialize changes to a single measuring point.
            if ($point_id && $wpdb->query($wpdb->prepare('UPDATE %i SET id=id WHERE id=%d', MNVTP_Portal::table('meter_points'), $point_id)) === false) {
                throw new RuntimeException(esc_html__('Die Messstelle konnte nicht gesperrt werden.', 'mietnivo-tenant-portal'));
            }
            $out = $work();
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('Die Angaben konnten nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
            $wpdb->query('COMMIT');
            return $out;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }
    private static function point_values(array $data): array
    {
        $mnvtp_label = self::text($data, 'point_label', 160);
        $mnvtp_unit = (string)($data['unit'] ?? '');
        if (!in_array($mnvtp_unit, ['m³','kWh',__('Einheiten', 'mietnivo-tenant-portal')], true)) {
            throw new InvalidArgumentException(esc_html__('Ungültige Einheit.', 'mietnivo-tenant-portal'));
        }
        return ['label' => $mnvtp_label,'unit' => $mnvtp_unit];
    }
    public static function save_point(int $unit_id, int $id, array $data): int
    {
        self::manager();
        MNVTP_Portal::unit($unit_id);
        $values = self::point_values($data);
        if ($id) {
            self::point($id, $unit_id);
        }
        return self::transaction($id, static function () use ($unit_id, $id, $values) {
            global $wpdb;
            if ($id) {
                $mnvtp_p = self::point($id, $unit_id);
                if ($mnvtp_p->unit !== $values['unit'] && $wpdb->get_var($wpdb->prepare('SELECT r.id FROM %i r JOIN %i m ON m.id=r.meter_id WHERE m.point_id=%d LIMIT 1', MNVTP_Portal::table('readings'), MNVTP_Portal::table('meters'), $id))) {
                    throw new InvalidArgumentException(esc_html__('Die Einheit einer Messstelle mit Ablesungen darf nicht geändert werden.', 'mietnivo-tenant-portal'));
                }
                if (MNVTP_Data::update(MNVTP_Portal::table('meter_points'), $values, ['id' => $id]) === false || MNVTP_Data::update(MNVTP_Portal::table('meters'), $values, ['point_id' => $id]) === false) {
                    throw new RuntimeException(esc_html__('Messstelle konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
                }
                $pid = $id;
            } else {
                MNVTP_Portal::insert('meter_points', array_merge($values, ['unit_id' => $unit_id]));
                $pid = (int)$wpdb->insert_id;
            }
            MNVTP_Portal::event('meter_point_saved', 0, $pid);
            return $pid;
        });
    }
    private static function device_locked(object $mnvtp_p, array $data): int
    {
        global $wpdb;
        $id = absint($data['meter_id'] ?? 0);
        $old = null;
        if ($id) {
            $old = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND point_id=%d AND unit_id=%d', MNVTP_Portal::table('meters'), $id, $mnvtp_p->id, $mnvtp_p->unit_id));
            if (!$old) {
                throw new InvalidArgumentException(esc_html__('Dieses Gerät gehört nicht zu dieser Messstelle.', 'mietnivo-tenant-portal'));
            }
        }
        $number = self::text($data, 'number', 100);
        $from = MNVTP_Domain::tenancy_date(trim((string)($data['installed_on'] ?? '')));
        $until = MNVTP_Domain::tenancy_date(trim((string)($data['removed_on'] ?? '')));
        if (!$id && !$from) {
            throw new InvalidArgumentException(esc_html__('Für ein neues Gerät bitte „Gültig ab“ angeben.', 'mietnivo-tenant-portal'));
        }
        if ($from && $until && $until < $from) {
            throw new InvalidArgumentException(esc_html__('Das Gültigkeitsende liegt vor dem Beginn.', 'mietnivo-tenant-portal'));
        }
        if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE number=%s AND id<>%d', MNVTP_Portal::table('meters'), $number, $id))) {
            throw new InvalidArgumentException(esc_html__('Diese Gerätenummer ist bereits vergeben.', 'mietnivo-tenant-portal'));
        }
        if ($id) {
            $dates = MNVTP_Data::row($wpdb->prepare('SELECT MIN(read_at) AS first_date,MAX(read_at) AS last_date FROM %i WHERE meter_id=%d', MNVTP_Portal::table('readings'), $id));
            if ($dates->first_date && (($from && $from > $dates->first_date) || ($until && $until < $dates->last_date))) {
                throw new InvalidArgumentException(esc_html__('Der Gültigkeitszeitraum muss die vorhandenen Ablesungen einschließen.', 'mietnivo-tenant-portal'));
            }
        }
        // Date-only boundaries may touch on the actual replacement day; interiors must not overlap.
        foreach (MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE point_id=%d AND id<>%d', MNVTP_Portal::table('meters'), $mnvtp_p->id, $id)) as $other) {
            if (($from ?: '0000-01-01') < ($other->removed_on ?: '9999-12-31') && ($other->installed_on ?: '0000-01-01') < ($until ?: '9999-12-31')) {
                throw new InvalidArgumentException(esc_html__('Die Gültigkeit überschneidet sich mit einem anderen Gerät dieser Messstelle. Bitte „Zählerwechsel erfassen“ verwenden.', 'mietnivo-tenant-portal'));
            }
        }
        $v = ['number' => $number,'label' => $mnvtp_p->label,'unit' => $mnvtp_p->unit,'installed_on' => $from,'removed_on' => $until,'active' => empty($data['active']) ? 0 : 1];
        if ($id) {
            if (MNVTP_Data::update(MNVTP_Portal::table('meters'), $v, ['id' => $id,'point_id' => $mnvtp_p->id]) === false) {
                throw new RuntimeException(esc_html__('Gerät konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
        } else {
            MNVTP_Portal::insert('meters', array_merge($v, ['unit_id' => $mnvtp_p->unit_id,'point_id' => $mnvtp_p->id,'household_id' => 0]));
            $id = (int)$wpdb->insert_id;
        }
        MNVTP_Portal::event('meter_device_saved', 0, $id);
        return $id;
    }
    public static function save_device(int $unit_id, int $point_id, array $data): int
    {
        self::manager();
        self::point($point_id, $unit_id);
        return self::transaction($point_id, static fn()=>self::device_locked(self::point($point_id, $unit_id), $data));
    }
    private static function exchange_reading(int $meter_id, int $unit_id, string $date, string $raw): void
    {
        global $wpdb;
        if (trim($raw) === '') {
            return;
        }$mnvtp_value = MNVTP_Domain::reading($raw);
        if ($date > MNVTP_Portal::today()) {
            throw new InvalidArgumentException(esc_html__('Für einen künftigen Wechsel können noch keine tatsächlichen Wechselstände gespeichert werden.', 'mietnivo-tenant-portal'));
        }
        $existing = MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE meter_id=%d AND read_at=%s', MNVTP_Portal::table('readings'), $meter_id, $date));
        if ($existing) {
            if (count($existing) !== 1 || MNVTP_Domain::reading((string)$existing[0]->value) !== $mnvtp_value) {
                throw new InvalidArgumentException(esc_html__('Für den Wechseltag ist bereits ein abweichender Stand gespeichert.', 'mietnivo-tenant-portal'));
            }return;
        }
        $households = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE unit_id=%d AND tenancy_start<=%s AND (tenancy_end IS NULL OR tenancy_end>=%s)', MNVTP_Portal::table('households'), $unit_id, $date, $date));
        $mnvtp_hid = count($households) === 1 ? (int)$households[0] : 0;
        MNVTP_Portal::insert('readings', ['household_id' => $mnvtp_hid,'meter_id' => $meter_id,'value' => $mnvtp_value,'read_at' => $date,'source' => 'verwaltung','status' => 'bestaetigt','photo_key' => '','created_at' => MNVTP_Portal::now()]);
        MNVTP_Portal::event('exchange_reading_created', $mnvtp_hid, (int)$wpdb->insert_id);
    }
    public static function exchange(int $unit_id, int $point_id, array $data): int
    {
        self::manager();
        self::point($point_id, $unit_id);
        return self::transaction($point_id, static function () use ($unit_id, $point_id, $data) {
            global $wpdb;
            $mnvtp_p = self::point($point_id, $unit_id);
            $old_id = absint($data['old_meter_id'] ?? 0);
            $old = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND point_id=%d AND unit_id=%d', MNVTP_Portal::table('meters'), $old_id, $point_id, $unit_id));
            if (!$old || $old->removed_on) {
                throw new InvalidArgumentException(esc_html__('Bitte ein Gerät ohne bereits erfasstes Gültigkeitsende auswählen.', 'mietnivo-tenant-portal'));
            }
            $date = MNVTP_Domain::tenancy_date(trim((string)($data['change_date'] ?? '')));
            if (!$date || ($old->installed_on && $date < $old->installed_on)) {
                throw new InvalidArgumentException(esc_html__('Bitte ein gültiges Wechseldatum angeben.', 'mietnivo-tenant-portal'));
            }
            $mnvtp_last = $wpdb->get_var($wpdb->prepare('SELECT MAX(read_at) FROM %i WHERE meter_id=%d', MNVTP_Portal::table('readings'), $old_id));
            if ($mnvtp_last && $date < $mnvtp_last) {
                throw new InvalidArgumentException(esc_html__('Nach dem gewählten Wechseldatum bestehen bereits Ablesungen des bisherigen Geräts.', 'mietnivo-tenant-portal'));
            }
            if (MNVTP_Data::update(MNVTP_Portal::table('meters'), ['removed_on' => $date], ['id' => $old_id,'point_id' => $point_id]) === false) {
                throw new RuntimeException(esc_html__('Der Wechsel konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
            $new_id = self::device_locked($mnvtp_p, ['number' => $data['new_number'] ?? '','installed_on' => $date,'removed_on' => '','active' => 1]);
            self::exchange_reading($old_id, $unit_id, $date, (string)($data['end_value'] ?? ''));
            self::exchange_reading($new_id, $unit_id, $date, (string)($data['start_value'] ?? ''));
            MNVTP_Portal::event('meter_device_replaced', 0, $new_id);
            return $new_id;
        });
    }
    /** Compatibility with the previous apartment form and existing admin entry points. */
    public static function legacy_save(int $unit_id, array $data): int
    {
        self::manager();
        global $wpdb;
        MNVTP_Portal::unit($unit_id);
        $id = absint($data['meter_id'] ?? 0);
        if ($id) {
            $m = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND unit_id=%d', MNVTP_Portal::table('meters'), $id, $unit_id));
            if (!$m) {
                throw new InvalidArgumentException(esc_html__('Dieser Zähler gehört nicht zur Wohnung.', 'mietnivo-tenant-portal'));
            }if (!$m->point_id) {
                self::migrate();
            }$pid = (int)$wpdb->get_var($wpdb->prepare('SELECT point_id FROM %i WHERE id=%d', MNVTP_Portal::table('meters'), $id));
            // Legacy form edits are still subject to the same point and device guards.
            $mnvtp_p = self::point($pid, $unit_id);
            if (($data['unit'] ?? $mnvtp_p->unit) !== $mnvtp_p->unit) {
                throw new InvalidArgumentException(esc_html__('Bitte die Einheit an der Messstelle prüfen.', 'mietnivo-tenant-portal'));
            }
            $mnvtp_label = self::text($data, 'meter_label', 160);
            return self::transaction($pid, static function () use ($unit_id, $pid, $data, $mnvtp_label) {
                global $wpdb;
                $mnvtp_p = self::point($pid, $unit_id);
                if (MNVTP_Data::update(MNVTP_Portal::table('meter_points'), ['label' => $mnvtp_label], ['id' => $pid]) === false || MNVTP_Data::update(MNVTP_Portal::table('meters'), ['label' => $mnvtp_label], ['point_id' => $pid]) === false) {
                    throw new RuntimeException(esc_html__('Messstelle konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
                }return self::device_locked(self::point($pid, $unit_id), $data);
            });
        }
        $v = self::point_values(['point_label' => $data['meter_label'] ?? '','unit' => $data['unit'] ?? '']);
        return self::transaction(0, static function () use ($unit_id, $v, $data) {
            global $wpdb;
            MNVTP_Portal::insert('meter_points', array_merge($v, ['unit_id' => $unit_id]));
            $pid = (int)$wpdb->insert_id;
            return self::device_locked(self::point($pid, $unit_id), $data);
        });
    }
    public static function legacy_assign(int $unit_id, int $meter_id): void
    {
        self::manager();
        global $wpdb;
        MNVTP_Portal::unit($unit_id);
        self::transaction(0, static function () use ($unit_id, $meter_id) {
            global $wpdb;
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i m SET unit_id=%d WHERE m.id=%d AND (m.unit_id IS NULL OR m.unit_id=0) AND m.household_id=0 AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.meter_id=m.id)', MNVTP_Portal::table('meters'), $unit_id, $meter_id, MNVTP_Portal::table('readings')));
            if ($changed !== 1) {
                throw new InvalidArgumentException(esc_html__('Dieses Gerät ist bereits zugeordnet oder hat Ablesungen.', 'mietnivo-tenant-portal'));
            }$m = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('meters'), $meter_id));
            MNVTP_Portal::insert('meter_points', ['unit_id' => $unit_id,'label' => $m->label,'unit' => $m->unit]);
            $pid = (int)$wpdb->insert_id;
            if (MNVTP_Data::update(MNVTP_Portal::table('meters'), ['point_id' => $pid], ['id' => $meter_id]) === false) {
                throw new RuntimeException(esc_html__('Zuordnung fehlgeschlagen.', 'mietnivo-tenant-portal'));
            }MNVTP_Portal::event('unit_meter_assigned', 0, $meter_id);
        });
    }
}
