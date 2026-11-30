<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$private = sys_get_temp_dir() . '/mnvtp-review-' . bin2hex(random_bytes(8));
mkdir($private, 0700);
define('MNVTP_KEY_FILE', $private . '/keys.json');
$kid = bin2hex(random_bytes(8));
file_put_contents(MNVTP_KEY_FILE, json_encode(['active'=>$kid,'keys'=>[$kid=>base64_encode(random_bytes(32))]]));
chmod(MNVTP_KEY_FILE, 0600);
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/belger-portal-runtime/wordpress/wp-load.php';
if (!str_starts_with(home_url(), 'http://127.0.0.1:')) throw new RuntimeException('Local synthetic fixture only.');
add_filter('pre_wp_mail', static fn()=>true, PHP_INT_MAX);
$checks = 0; $bid = 0; $mnvtp_unit = 0; $mnvtp_meters = []; $keys = [];
function review_check($ok, $mnvtp_label) { global $checks; if (!$ok) throw new RuntimeException($mnvtp_label); $checks++; }
function review_reject(callable $fn, $mnvtp_label) { try { $fn(); } catch (RuntimeException $e) { review_check(true, $mnvtp_label); return; } throw new RuntimeException($mnvtp_label); }
global $wpdb;
try {
    $mnvtp_key = bin2hex(random_bytes(24)); $keys[]=$mnvtp_key; $plain="%PDF-1.4\nReview fixture\n";
    MNVTP_Storage::put($mnvtp_key, $plain);
    $raw=$wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE storage_key=%s',MNVTP_Portal::table('file_blobs'),$mnvtp_key));
    review_check(MNVTP_Crypto::sealed($raw) && !str_contains($raw,'%PDF'), 'Database blob is encrypted');
    review_check(MNVTP_Storage::plaintext($mnvtp_key)===$plain, 'Encrypted DB download roundtrip without document directory');
    $snapshot=MNVTP_Storage::verified_document($mnvtp_key, hash('sha256',$plain),strlen($plain));
    review_check(stream_get_contents($snapshot)===$plain,'Verified document is exact plaintext'); fclose($snapshot);
    $old=$wpdb->suppress_errors(true);
    review_reject(fn()=>MNVTP_Storage::put($mnvtp_key,'replacement'),'Existing blob cannot be overwritten');
    $wpdb->suppress_errors($old);
    review_check(MNVTP_Storage::plaintext($mnvtp_key)===$plain,'Failed replacement leaves original untouched');
    review_reject(fn()=>MNVTP_Storage::plaintext('../../etc/passwd'),'Traversal rejected before lookup');
    review_reject(fn()=>MNVTP_Storage::put(str_repeat('a',48),''),'Empty upload rejected');
    review_reject(fn()=>MNVTP_Storage::put(str_repeat('a',48),str_repeat('x',15*1024*1024+1)),'Oversized blob rejected');
    $other=bin2hex(random_bytes(24));$keys[]=$other;
    $wpdb->insert(MNVTP_Portal::table('file_blobs'),['storage_key'=>$other,'payload'=>$raw]);
    review_reject(fn()=>MNVTP_Storage::plaintext($other),'Copied ciphertext denied at different storage key');
    $keyhash=hash_file('sha256',MNVTP_KEY_FILE);

    review_check(hash_file('sha256',MNVTP_KEY_FILE)===$keyhash,'Key file unchanged');
    review_reject(fn()=>MNVTP_Account::decrypt(base64_encode(random_bytes(64)),1),'Unknown profile format fails closed');
    wp_set_current_user(0);
    $_SERVER["HTTP_HOST"]="127.0.0.1:8974";
    $_SERVER["SERVER_NAME"]="127.0.0.1";
    $filter=static fn($mnvtp_value,$text,$domain)=>$domain==='mietnivo-tenant-portal' && in_array($text,['Passwort','Anmelden','E-Mail-Adresse oder Benutzername'],true) ? '<img src=x onerror=alert(1)>' : $mnvtp_value;
    add_filter('gettext',$filter,10,3);$html=do_shortcode('[mnvtp_admin_login]');remove_filter('gettext',$filter,10);
    review_check(!str_contains($html,'<img src=x') && str_contains($html,'&lt;img'),'Login label translations escaped');
    $old_query=$GLOBALS['wp_query'];
    $GLOBALS['wp_query']=new WP_Query();
    $GLOBALS['wp_query']->is_singular=true;
    $GLOBALS['wp_query']->queried_object_id=(int)get_option('mnvtp_page_id');
    $GLOBALS['wp_query']->queried_object=get_post((int)get_option('mnvtp_page_id'));
    $probe=static function(){echo '<!--later-theme-probe-->';};
    add_action('wp_head',$probe,-1999);
    ob_start();do_action('wp_head');$head=ob_get_clean();
    remove_action('wp_head',$probe,-1999);$GLOBALS['wp_query']=$old_query;
    $bootstrap=strpos($head,'token-bootstrap.js');$later=strpos($head,'<!--later-theme-probe-->');
    review_check($bootstrap!==false && $later!==false && $bootstrap<$later,'Enqueued security bootstrap precedes later theme head callbacks');
    review_check(substr_count($head,'token-bootstrap.js')===1,'WordPress prints security bootstrap only once');
    $localized=wp_scripts()->get_data('mnvtp-portal','data');
    if(!preg_match('/var MietnivoPortalI18n = (\{[^\n]*?\});/',$localized,$match))throw new RuntimeException('Missing JS localization');
    $messages=json_decode($match[1],true,16,JSON_THROW_ON_ERROR);
    review_check(sprintf($messages['documentCount'],1,2)==='1 von 2 Dokumenten','Server localization preserves the JS document-count placeholder contract');
    MNVTP_Storage::discard_unlinked($mnvtp_key);
    review_check(!$wpdb->get_var($wpdb->prepare('SELECT storage_key FROM %i WHERE storage_key=%s',MNVTP_Portal::table('file_blobs'),$mnvtp_key)),'Failed unlinked upload can be discarded');
    wp_set_current_user(get_users(['role'=>'administrator','number'=>1])[0]->ID);
    $tag='REVIEW-'.bin2hex(random_bytes(5));
    MNVTP_Portal::insert('buildings',['reference'=>$tag,'label'=>'Synthetic','address'=>'Example']);$bid=(int)$wpdb->insert_id;
    MNVTP_Portal::insert('units',['reference'=>$tag,'building_id'=>$bid,'label'=>'Synthetic']);$mnvtp_unit=(int)$wpdb->insert_id;
    for($i=0;$i<205;$i++) {
        MNVTP_Portal::insert('meters',['number'=>$tag.'-'.$i,'label'=>'Water','unit'=>'m³','unit_id'=>$mnvtp_unit,'active'=>1]);$mid=(int)$wpdb->insert_id;$mnvtp_meters[]=$mid;
        MNVTP_Portal::insert('readings',['household_id'=>0,'meter_id'=>$mid,'value'=>'123.456','read_at'=>'2025-12-31','source'=>'verwaltung','status'=>'bestaetigt','photo_key'=>'','created_at'=>MNVTP_Portal::now()]);
    }
    $snapshots=[];
    $query_filter=static function($query)use(&$snapshots){ if(str_contains($query,'ORDER BY id LIMIT 100'))$snapshots[]=$query; return $query; };
    add_filter('query',$query_filter);
    review_check(MNVTP_Meters::migrate(),'Batched measuring-point migration succeeds across three pages');
    remove_filter('query',$query_filter);
    review_check(count($snapshots)>=15,'Snapshot and device reads are bounded across batches');
    review_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE unit_id=%d AND point_id IS NOT NULL',MNVTP_Portal::table('meters'),$mnvtp_unit))===205,'All devices assigned exactly once');
    review_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE unit_id=%d',MNVTP_Portal::table('meter_points'),$mnvtp_unit))===205,'All measuring points preserved');
    $snapshots=[];
    add_filter('query',$query_filter);
    MNVTP_Meters::migrate();
    remove_filter('query',$query_filter);
    review_check(count($snapshots)===0,'Ordinary upgrades skip historic snapshot scans');
    echo "$checks review regression checks passed; no mail sent.\n";
} finally {
    foreach($keys as $mnvtp_key)$wpdb->delete(MNVTP_Portal::table('file_blobs'),['storage_key'=>$mnvtp_key]);
    foreach($mnvtp_meters as $mid){$wpdb->delete(MNVTP_Portal::table('readings'),['meter_id'=>$mid]);$wpdb->delete(MNVTP_Portal::table('meters'),['id'=>$mid]);}
    if($mnvtp_unit){$wpdb->delete(MNVTP_Portal::table('meter_points'),['unit_id'=>$mnvtp_unit]);$wpdb->delete(MNVTP_Portal::table('units'),['id'=>$mnvtp_unit]);}
    if($bid)$wpdb->delete(MNVTP_Portal::table('buildings'),['id'=>$bid]);
    unlink(MNVTP_KEY_FILE);rmdir($private);
}
