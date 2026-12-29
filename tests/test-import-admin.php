<?php
if (PHP_SAPI !== 'cli') { exit(1); }
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/mnvtp-api-wp/wp-load.php';
add_filter('pre_wp_mail', static fn() => true);
if (!str_starts_with(home_url(), 'http://127.0.0.1:')) { throw new RuntimeException('Local fixture only'); }
require_once ABSPATH.'wp-admin/includes/template.php';
function mnvtp_import_admin_die() { throw new RuntimeException('Expected denied request'); }
add_filter('wp_die_handler', static fn() => 'mnvtp_import_admin_die');
$mnvtp_old_sources=get_option('mnvtp_import_sources',null);
$mnvtp_admin=get_users(['role'=>'administrator','number'=>1])[0];
$mnvtp_checks=0;
try {
 wp_set_current_user(0);
 foreach (['page','save'] as $mnvtp_method) {
  try { MNVTP_Import_Admin::$mnvtp_method(); throw new LogicException('Unauthorized configuration accessible'); }
  catch (RuntimeException $e) { $mnvtp_checks++; }
 }
 wp_set_current_user($mnvtp_admin->ID);
 $_POST=[];$_REQUEST=[];
 try { MNVTP_Import_Admin::save(); throw new LogicException('Missing nonce accepted'); }
 catch (RuntimeException $e) { $mnvtp_checks++; }
 $mnvtp_payload='x"><script>alert(1)</script>';
 update_option('mnvtp_import_sources',[$mnvtp_payload=>['enabled'=>false,'meters'=>[]]],false);
 $_GET=['source'=>$mnvtp_payload];
 ob_start();MNVTP_Import_Admin::page();$mnvtp_html=ob_get_clean();
 if (str_contains($mnvtp_html,'<script>alert(1)</script>') || !str_contains($mnvtp_html,'&lt;script&gt;')) { throw new LogicException('Stored configuration not escaped'); }
 $mnvtp_checks++;
 if (!str_contains($mnvtp_html,'name="_wpnonce"') || !str_contains($mnvtp_html,'name="enabled"')) { throw new LogicException('Configuration protections missing'); }
 $mnvtp_checks++;
 $_POST=['source_id'=>$mnvtp_payload];$_REQUEST=['_wpnonce'=>wp_create_nonce('mnvtp_import_source')];
 try { MNVTP_Import_Admin::save(); throw new LogicException('Invalid mapping accepted'); }
 catch (RuntimeException $e) { $mnvtp_checks++; }
 if (get_option('mnvtp_import_sources')!==[$mnvtp_payload=>['enabled'=>false,'meters'=>[]]]) { throw new LogicException('Rejected configuration changed settings'); }
 $mnvtp_checks++;
 echo $mnvtp_checks." API configuration checks passed\n";
} finally {
 if ($mnvtp_old_sources===null) { delete_option('mnvtp_import_sources'); } else { update_option('mnvtp_import_sources',$mnvtp_old_sources,false); }
}
