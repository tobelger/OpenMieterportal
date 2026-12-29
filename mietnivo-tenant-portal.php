<?php

/**
 * Plugin Name: Mietnivo Tenant Portal
 * Plugin URI: https://github.com/tobelger/OpenMieterportal
 * Description: Ein Zugang je Mietpartei: Einladungen, Dokumente, Nachrichten und Zählerstandsmeldungen.
 * Version: 0.13.1
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Requires Plugins: supportcandy
 * Author: Mietnivo Contributors
 * License: GPL-2.0-or-later
 * Domain Path: /languages
 * Text Domain: mietnivo-tenant-portal
 */

defined('ABSPATH') || exit;
define('MNVTP_VERSION', '0.13.1');
defined('MNVTP_FILE') || define('MNVTP_FILE', __FILE__);
require_once __DIR__ . '/includes/class-domain.php';
require_once __DIR__ . '/includes/class-crypto.php';
require_once __DIR__ . '/includes/class-data.php';
require_once __DIR__ . '/includes/class-security.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-privacy.php';
require_once __DIR__ . '/includes/class-maintenance.php';
MNVTP_Maintenance::boot();
require_once __DIR__ . '/includes/class-rent-terms.php';
require_once __DIR__ . '/includes/class-storage.php';
require_once __DIR__ . '/includes/class-portal.php';
require_once __DIR__ . '/includes/class-account.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-meters.php';
require_once __DIR__ . '/includes/class-units-admin.php';
require_once __DIR__ . '/includes/class-tickets.php';
require_once __DIR__ . '/includes/class-import-store.php';
require_once __DIR__ . '/includes/class-import-api.php';
require_once __DIR__ . '/includes/class-import-admin.php';
register_activation_hook(__FILE__, ['MNVTP_Portal', 'activate']);
register_activation_hook(__FILE__, ['MNVTP_Import_API', 'install_role']);
register_deactivation_hook(__FILE__, ['MNVTP_Portal', 'deactivate']);
add_action('plugins_loaded', static function () {
    MNVTP_Portal::boot();
    MNVTP_Security::boot();
    MNVTP_Privacy::boot();
    MNVTP_Account::boot();
    MNVTP_Tickets::boot();
    MNVTP_Import_API::boot();
    if (is_admin()) {
        MNVTP_Admin::boot();
        MNVTP_Units_Admin::boot();
        MNVTP_Import_Admin::boot();
    }
});
