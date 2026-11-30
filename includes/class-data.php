<?php

defined('ABSPATH') || exit;

/** Only portal-owned fields are sealed; IDs, indexes and workflow dates stay queryable. */
final class MNVTP_Data
{
    public const FIELDS = [
        'buildings' => ['label','address'], 'units' => ['label'],
        'households' => ['label','unit_label','expected_email'],
        'rent_terms' => ['rent_cents','advance_cents','operating_cents','heating_cents','garage_cents'],
        'documents' => ['title','filename'], 'readings' => ['value'],
        'threads' => ['subject'], 'messages' => ['body'],
    ];
    private static function name(string $table): string
    {
        global $wpdb;
        return str_starts_with($table, MNVTP_Compat::table_prefix()) ? substr($table, strlen(MNVTP_Compat::table_prefix())) : '';
    }
    private static function primary(string $sql): string
    {
        global $wpdb;
        preg_match('/\bFROM\s+`?(' . preg_quote(MNVTP_Compat::table_prefix(), '/') . '[a-z_]+)`?/i', $sql, $m);
        return isset($m[1]) ? $m[1] : '';
    }
    public static function row($sql, $output = OBJECT, $y = 0)
    {
        global $wpdb;
        // Callers supply fixed SQL with bound values/identifiers; this adapter must retain their prepared query.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $row = $wpdb->get_row($sql, $output, $y);
        if (is_object($row)) {
            return self::hydrate(self::primary($sql), $row);
        }if (is_array($row) && $output === ARRAY_A) {
            return (array)self::hydrate(self::primary($sql), (object)$row);
        }return $row;
    }
    public static function rows($sql, $output = OBJECT, ?string $table = null): array
    {
        global $wpdb;
        // Already-prepared internal SELECT; no request string is accepted as SQL by any caller.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results($sql, $output);
        if (!is_array($rows)) {
            return [];
        }foreach ($rows as &$row) {
            if (is_object($row)) {
                $row = self::hydrate($table ?? self::primary($sql), $row);
            } elseif (is_array($row) && $output === ARRAY_A) {
                $row = (array)self::hydrate($table ?? self::primary($sql), (object)$row);
            }
        }return $rows;
    }
    public static function hydrate(string $table, object $row): object
    {
        global $wpdb;
        $name = self::name($table);
        if (!isset(self::FIELDS[$name]) || empty($row->id)) {
            return $row;
        }
        $box = $row->protected_data ?? $wpdb->get_var($wpdb->prepare('SELECT protected_data FROM %i WHERE id=%d', $table, $row->id));
        if (!$box && get_option('mnvtp_data_encryption_required', false)) {
            throw new RuntimeException(esc_html__('Ein unverschlüsselter Datensatz wurde blockiert.', 'mietnivo-tenant-portal'));
        }
        if ($box) {
            $data = json_decode(MNVTP_Crypto::open($box, 'row/' . $name . '/' . $row->id), true, 32, JSON_THROW_ON_ERROR);
            foreach (self::FIELDS[$name] as $field) {
                if (property_exists($row, $field) && array_key_exists($field, $data)) {
                    $row->$field = $data[$field];
                }
            }
        }
        unset($row->protected_data);
        if ($name === 'units' && !empty($row->building_id)) {
            $b = self::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', MNVTP_Portal::table('buildings'), $row->building_id));
            if ($b) {
                if (property_exists($row, 'building_label')) {
                    $row->building_label = $b->label;
                }if (property_exists($row, 'address')) {
                    $row->address = $b->address;
                }
            }
        }
        if ($name === 'households' && !empty($row->unit_id) && (property_exists($row, 'building_label') || property_exists($row, 'building_address'))) {
            $u = MNVTP_Portal::unit((int)$row->unit_id);
            if (property_exists($row, 'building_label')) {
                $row->building_label = $u->building_label;
            }if (property_exists($row, 'building_address')) {
                $row->building_address = $u->address;
            }
        }
        return $row;
    }
    private static function payload(string $name, array $row, array $changes): array
    {
        $data = [];
        if (!empty($row['protected_data'])) {
            $data = json_decode(MNVTP_Crypto::open($row['protected_data'], 'row/' . $name . '/' . $row['id']), true, 32, JSON_THROW_ON_ERROR);
        }
        foreach (self::FIELDS[$name] as $field) {
            if (array_key_exists($field, $changes)) {
                $data[$field] = $changes[$field];
            } elseif (!array_key_exists($field, $data) && array_key_exists($field, $row)) {
                $data[$field] = $row[$field];
            }
        }
        return $data;
    }
    private static function placeholders(string $name, array $data): array
    {
        foreach (self::FIELDS[$name] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = ($data[$field] === null ? null : ($name === 'rent_terms' || ($name === 'readings' && $field === 'value') ? 0 : ''));
            }
        }
        return $data;
    }
    public static function insert(string $table, array $data, $formats = null)
    {
        global $wpdb;
        $name = self::name($table);
        if (!isset(self::FIELDS[$name])) {
            return $wpdb->insert($table, $data, $formats);
        }
        if (!MNVTP_Crypto::configured() && !get_option('mnvtp_data_encryption_required', false)) {
            return $wpdb->insert($table, $data, $formats);
        }
        MNVTP_Crypto::ring();
        $result = $wpdb->insert($table, self::placeholders($name, $data));
        if ($result === false) {
            return false;
        }$id = (int)$wpdb->insert_id;
        try {
            $payload = self::payload($name, [], $data);
            $box = MNVTP_Crypto::seal(json_encode($payload, JSON_THROW_ON_ERROR), 'row/' . $name . '/' . $id);
            if ($wpdb->update($table, ['protected_data' => $box], ['id' => $id]) === false) {
                throw new RuntimeException(esc_html__('Die geschützten Daten konnten nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }
        } catch (Throwable $e) {
            $wpdb->delete($table, ['id' => $id]);
            throw $e;
        }
        $wpdb->insert_id = $id;
        return $result;
    }
    public static function update(string $table, array $data, array $where, $formats = null, $where_formats = null)
    {
        global $wpdb;
        $name = self::name($table);
        if (!isset(self::FIELDS[$name]) || !array_intersect(array_keys($data), self::FIELDS[$name])) {
            return $wpdb->update($table, $data, $where, $formats, $where_formats);
        }
        $clauses = [];
        $args = [$table];
        foreach ($where as $field => $mnvtp_value) {
            if (!preg_match('/^[a-z_]+$/D', $field)) {
                throw new RuntimeException(esc_html__('Ungültiges Datenfeld.', 'mietnivo-tenant-portal'));
            }if ($mnvtp_value === null) {
                $clauses[] = '%i IS NULL';
                $args[] = $field;
            } else {
                $clauses[] = '%i=%s';
                $args[] = $field;
                $args[] = $mnvtp_value;
            }
        }
        if (!$clauses) {
            throw new RuntimeException(esc_html__('Eine gezielte Zuordnung ist erforderlich.', 'mietnivo-tenant-portal'));
        }
        $sql = 'SELECT * FROM %i WHERE ' . implode(' AND ', $clauses);
        // Only fixed AND/IS NULL operators are joined above; every field, table and value is a placeholder.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args));
        $changed = 0;
        foreach ($rows as $row) {
            if (MNVTP_Crypto::configured() || !empty($row->protected_data) || get_option('mnvtp_data_encryption_required', false)) {
                $payload = self::payload($name, (array)$row, $data);
                $values = self::placeholders($name, $data);
                $values['protected_data'] = MNVTP_Crypto::seal(json_encode($payload, JSON_THROW_ON_ERROR), 'row/' . $name . '/' . $row->id);
            } else {
                $values = $data;
            }
            $result = $wpdb->update($table, $values, ['id' => $row->id]);
            if ($result === false) {
                return false;
            }$changed += $result;
        }
        return $changed;
    }
    /** Verify the columns created by WordPress dbDelta during plugin activation. */
    public static function install(): void
    {
        global $wpdb;
        foreach (self::FIELDS as $name => $fields) {
            $table = MNVTP_Portal::table($name);
            if (!$wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'protected_data'))) {
                throw new RuntimeException(esc_html__('Die Sicherheitsmigration konnte nicht vorbereitet werden.', 'mietnivo-tenant-portal'));
            }
        }
    }
    public static function migrate(): array
    {
        global $wpdb;
        MNVTP_Crypto::ring();
        $counts = [];
        foreach (self::FIELDS as $name => $fields) {
            $table = MNVTP_Portal::table($name);
            $count = 0;
            foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i', $table)) as $row) {
                $clear = self::hydrate($table, clone $row);
                $changes = [];
                foreach ($fields as $field) {
                    $changes[$field] = $clear->$field;
                } if (self::update($table, $changes, ['id' => $row->id]) === false) {
                    throw new RuntimeException(esc_html__('Die Sicherheitsmigration wurde angehalten.', 'mietnivo-tenant-portal'));
                }$check = self::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', $table, $row->id));
                foreach ($fields as $field) {
                    if ((string)$check->$field !== (string)$clear->$field) {
                                    throw new RuntimeException(esc_html__('Die Sicherheitsprüfung der Migration ist fehlgeschlagen.', 'mietnivo-tenant-portal'));
                    }
                }$count++;
            }$counts[$name] = $count;
        }
        update_option('mnvtp_data_encryption_required', true, false);
        return $counts;
    }
    public static function search_households(string $search): array
    {
        global $wpdb;
        $rows = self::rows('SELECT h.*,b.label AS building_label,b.address AS building_address FROM ' . MNVTP_Portal::table('households') . ' h LEFT JOIN ' . MNVTP_Portal::table('units') . ' u ON u.id=h.unit_id LEFT JOIN ' . MNVTP_Portal::table('buildings') . ' b ON b.id=u.building_id');
        $ids = [];
        foreach ($rows as $mnvtp_h) {
            $mnvtp_h->unit_reference = !empty($mnvtp_h->unit_id) ? (MNVTP_Portal::unit((int)$mnvtp_h->unit_id)->reference ?? '') : '';
            foreach (['unit_reference','label','reference','unit_label','building_label','building_address'] as $field) {
                if (mb_stripos((string)($mnvtp_h->$field ?? ''), $search) !== false) {
                            $ids[] = (int)$mnvtp_h->id;
                            break;
                }
            }
        }
        return $ids;
    }
}
