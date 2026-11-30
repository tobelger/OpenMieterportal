<?php

defined('ABSPATH') || exit;

/** No attachment records or public upload URLs are created. */
final class MNVTP_Storage
{
    public static function root(): string
    {
        if (!defined('MNVTP_PRIVATE_DIR') || !is_string(MNVTP_PRIVATE_DIR)) {
            throw new RuntimeException(esc_html__('Der geschützte Dateispeicher wurde noch nicht eingerichtet.', 'mietnivo-tenant-portal'));
        }
        $root = realpath(MNVTP_PRIVATE_DIR);
        if (!$root || !is_dir($root) || !is_readable($root)) {
            throw new RuntimeException(esc_html__('Der geschützte Dateispeicher ist nicht verfügbar.', 'mietnivo-tenant-portal'));
        }
        $public_roots = [realpath(ABSPATH)];
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            // Server configuration, canonicalized by realpath and checked against the private path; not an HTML/text field.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $public_roots[] = realpath(wp_unslash($_SERVER['DOCUMENT_ROOT']));
        }
        if (defined('MNVTP_PUBLIC_ROOT')) {
            $public_roots[] = realpath(MNVTP_PUBLIC_ROOT);
        }
        foreach (array_filter($public_roots) as $public) {
            if (MNVTP_Domain::within($root, $public)) {
                throw new RuntimeException(esc_html__('Der Dateispeicher muss außerhalb des öffentlich erreichbaren Webverzeichnisses liegen.', 'mietnivo-tenant-portal'));
            }
        }
        return $root;
    }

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
        $path = self::path($mnvtp_key);
        $size = filesize($path);
        if ($size === false || $size < 1 || $size > 32 * 1024 * 1024) {
            throw new RuntimeException(esc_html__('Die Datei hat eine ungültige Größe.', 'mietnivo-tenant-portal'));
        }
        $stored = file_get_contents($path);
        if (MNVTP_Crypto::sealed($stored)) {
            return MNVTP_Crypto::open($stored, 'file/' . $mnvtp_key);
        }
        if (!$migration && get_option('mnvtp_files_encryption_required', false)) {
            throw new RuntimeException(esc_html__('Eine unverschlüsselte Datei wurde blockiert.', 'mietnivo-tenant-portal'));
        }
        return $stored;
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
    /** Legacy files are read only; do not rewrite or remove operator-managed storage. */
    public static function migrate_files(): int
    {
        global $wpdb;
        MNVTP_Crypto::ring();
        if (!defined('MNVTP_PRIVATE_DIR')) {
            update_option('mnvtp_files_encryption_required', true, false);
            return 0;
        }
        $root = self::root();
        $count = 0;
        foreach (new DirectoryIterator($root) as $entry) {
            $mnvtp_key = $entry->getFilename();
            if (!preg_match('/^[a-f0-9]{48}$/D', $mnvtp_key) || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            $plain = self::plaintext($mnvtp_key, true);
            $mnvtp_doc = MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE storage_key=%s', MNVTP_Portal::table('documents'), $mnvtp_key));
            if ($mnvtp_doc && (strlen($plain) !== (int)$mnvtp_doc->bytes || !hash_equals($mnvtp_doc->sha256, hash('sha256', $plain)))) {
                throw new RuntimeException(esc_html__('Eine Bestandsdatei hat die Integritätsprüfung nicht bestanden.', 'mietnivo-tenant-portal'));
            }
            $exists = $wpdb->get_var($wpdb->prepare('SELECT storage_key FROM %i WHERE storage_key=%s', MNVTP_Portal::table('file_blobs'), $mnvtp_key));
            if (!$exists) {
                self::put($mnvtp_key, $plain);
            }
            if (!hash_equals($plain, self::plaintext($mnvtp_key))) {
                throw new RuntimeException(esc_html__('Die Dateimigration konnte nicht verifiziert werden.', 'mietnivo-tenant-portal'));
            }
            $count++;
        }
        update_option('mnvtp_files_encryption_required', true, false);
        return $count;
    }

    public static function path(string $mnvtp_key): string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $mnvtp_key)) {
            throw new RuntimeException(esc_html__('Ungültiger Dateischlüssel.', 'mietnivo-tenant-portal'));
        }
        $root = self::root();
        $path = realpath($root . '/' . $mnvtp_key);
        if (!$path || is_link($root . '/' . $mnvtp_key) || !MNVTP_Domain::within($path, $root) || !is_file($path)) {
            throw new RuntimeException(esc_html__('Die Datei ist nicht verfügbar.', 'mietnivo-tenant-portal'));
        }
        return $path;
    }
}
