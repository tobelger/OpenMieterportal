<?php

defined('ABSPATH') || exit;

/** No attachment records or public upload URLs are created. */
final class MNVTP_Storage
{
    public static function upload(array $file, bool $pdf): array
    {
        MNVTP_Crypto::ring();
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new InvalidArgumentException(esc_html__('Die Datei konnte nicht hochgeladen werden.', 'mietnivo-tenant-portal'));
        }
        $tmp = $file['tmp_name'];
        $size = filesize($tmp);
        if ($size === false || $size < 1 || $size > ($pdf ? 15 : 8) * 1024 * 1024) {
            throw new InvalidArgumentException(esc_html__('Die Datei ist leer oder zu groß (PDF: 15 MB, Foto: 8 MB).', 'mietnivo-tenant-portal'));
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $mnvtp_key = bin2hex(random_bytes(24));
        if ($pdf) {
            if ($mime !== 'application/pdf' || file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
                throw new InvalidArgumentException(esc_html__('Bitte eine gültige PDF-Datei auswählen.', 'mietnivo-tenant-portal'));
            }
            $plain = file_get_contents($tmp);
            $name = sanitize_file_name($file['name']);
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
                $name .= '.pdf';
            }
        } else {
            if (!in_array($mime, ['image/jpeg','image/png'], true) || !extension_loaded('gd')) {
                throw new InvalidArgumentException(esc_html__('Bitte ein JPG- oder PNG-Foto auswählen.', 'mietnivo-tenant-portal'));
            }
            $info = @getimagesize($tmp);
            if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 12000000) {
                throw new InvalidArgumentException(esc_html__('Das Foto darf höchstens 12 Megapixel groß sein.', 'mietnivo-tenant-portal'));
            }
            $image = $mime === 'image/jpeg' ? @imagecreatefromjpeg($tmp) : @imagecreatefrompng($tmp);
            if (!$image) {
                throw new InvalidArgumentException(esc_html__('Das Foto ist nicht lesbar.', 'mietnivo-tenant-portal'));
            }
            imagealphablending($image, true);
            ob_start();
            try {
                $ok = imagejpeg($image, null, 88);
                $plain = ob_get_contents();
            } finally {
                ob_end_clean();
                imagedestroy($image);
            }
            if (!$ok) {
                throw new RuntimeException(esc_html__('Das Foto konnte nicht gespeichert werden.', 'mietnivo-tenant-portal'));
            }$mime = 'image/jpeg';
            $name = 'zaehlerfoto.jpg';
        }
        if (!is_string($plain) || $plain === '') {
            throw new RuntimeException(esc_html__('Die Datei konnte nicht vollständig gelesen werden.', 'mietnivo-tenant-portal'));
        }
        $bytes = strlen($plain);
        $hash = hash('sha256', $plain);
        self::put($mnvtp_key, $plain);
        return ['storage_key' => $mnvtp_key,'filename' => $name,'mime' => $mime,'bytes' => $bytes,'sha256' => $hash];
    }
    public static function plaintext(string $mnvtp_key, bool $migration = false): string
    {
        self::validate_key($mnvtp_key);
        global $wpdb;
        $stored = isset($wpdb) ? $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE storage_key=%s', MNVTP_Portal::table('file_blobs'), $mnvtp_key)) : null;
        if ($stored !== null) {
            return MNVTP_Crypto::open($stored, 'file/' . $mnvtp_key);
        }
        throw new RuntimeException(esc_html__('Die Datei ist nicht verfügbar.', 'mietnivo-tenant-portal'));
    }
    /** Plaintext snapshots stay in memory and are returned only after access checks. */
    public static function verified_document(string $mnvtp_key, string $sha256, int $bytes)
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha256) || $bytes < 1 || $bytes > 15 * 1024 * 1024) {
            throw new RuntimeException(esc_html__('Das Dokument konnte nicht geprüft werden.', 'mietnivo-tenant-portal'));
        }
        $plain = self::plaintext($mnvtp_key);
        if (strlen($plain) !== $bytes || !hash_equals($sha256, hash('sha256', $plain))) {
            throw new RuntimeException(esc_html__('Die Integritätsprüfung dieses Dokuments ist fehlgeschlagen.', 'mietnivo-tenant-portal'));
        }
        // Private local storage requires exclusive creation, restrictive modes and atomic replacement; streams stay in memory.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $snapshot = fopen('php://memory', 'w+b');
        // Private local storage requires exclusive creation, restrictive modes and atomic replacement; streams stay in memory.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        if (!$snapshot || fwrite($snapshot, $plain) !== $bytes) {
            if (is_resource($snapshot)) {
                // Private local storage requires exclusive creation, restrictive modes and atomic replacement; streams stay in memory.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($snapshot);
            }throw new RuntimeException(esc_html__('Das Dokument konnte nicht bereitgestellt werden.', 'mietnivo-tenant-portal'));
        }rewind($snapshot);
        return $snapshot;
    }
    /** Encrypted database storage has no file URL or public attachment record. */
    public static function put(string $mnvtp_key, string $plain): void
    {
        global $wpdb;
        self::validate_key($mnvtp_key);
        if ($plain === '' || strlen($plain) > 15 * 1024 * 1024) {
            throw new RuntimeException(esc_html__('Ungültige Dateigröße.', 'mietnivo-tenant-portal'));
        }
        $stored = MNVTP_Crypto::seal($plain, 'file/' . $mnvtp_key);
        if ($wpdb->insert(MNVTP_Portal::table('file_blobs'), ['storage_key' => $mnvtp_key, 'payload' => $stored]) === false) {
            throw new RuntimeException(esc_html__('Die verschlüsselte Datei konnte nicht gespeichert werden. Bitte Datenbank-Paketgrenze prüfen.', 'mietnivo-tenant-portal'));
        }
    }
    /** Used only for a new upload whose corresponding document/reading insert failed. */
    public static function discard_unlinked(string $mnvtp_key): void
    {
        global $wpdb;
        self::validate_key($mnvtp_key);
        $mnvtp_documents = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE storage_key=%s', MNVTP_Portal::table('documents'), $mnvtp_key));
        $mnvtp_readings = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE photo_key=%s', MNVTP_Portal::table('readings'), $mnvtp_key));
        if ($wpdb->last_error || $mnvtp_documents === null || $mnvtp_readings === null || (int)$mnvtp_documents || (int)$mnvtp_readings) {
            return;
        }
        $wpdb->delete(MNVTP_Portal::table('file_blobs'), ['storage_key' => $mnvtp_key]);
    }
    private static function validate_key(string $mnvtp_key): void
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $mnvtp_key)) {
            throw new RuntimeException(esc_html__('Ungültiger Dateischlüssel.', 'mietnivo-tenant-portal'));
        }
    }
    /** Explicit maintenance: re-encrypt database blobs using the operator's active key. */
    public static function reencrypt(): int
    {
        global $wpdb;
        $cursor = '';
        $count = 0;
        do {
            $keys = $wpdb->get_col($wpdb->prepare('SELECT storage_key FROM %i WHERE storage_key>%s ORDER BY storage_key LIMIT 100', MNVTP_Portal::table('file_blobs'), $cursor));
            foreach ($keys as $key) {
                $plain = self::plaintext($key);
                $stored = MNVTP_Crypto::seal($plain, 'file/' . $key);
                if ($wpdb->update(MNVTP_Portal::table('file_blobs'), ['payload' => $stored], ['storage_key' => $key]) === false || !hash_equals($plain, self::plaintext($key))) {
                    throw new RuntimeException(esc_html__('Die Dateiverschlüsselung konnte nicht geprüft werden.', 'mietnivo-tenant-portal'));
                }
                $cursor = $key;
                $count++;
            }
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('Die Dateiverschlüsselung ist fehlgeschlagen.', 'mietnivo-tenant-portal'));
            }
        } while (count($keys) === 100);
        return $count;
    }
}
