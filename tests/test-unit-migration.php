<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
// Disposable local fixture only; never run this test against production.
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/belger-portal-runtime/wordpress/wp-load.php';
if (!class_exists(MNVTP_Admin::class)) { require_once __DIR__ . '/../includes/class-admin.php'; }
if (!class_exists(MNVTP_Units_Admin::class)) { require_once __DIR__ . '/../includes/class-units-admin.php'; }
if (!str_starts_with(home_url(), 'http://127.0.0.1:')) { throw new RuntimeException('Local fixture required.'); }
$checks=0;
function ok($v,$mnvtp_label){global $checks;if(!$v){throw new Exception($mnvtp_label);}echo "OK $mnvtp_label\n";$checks++;}
function denied($f,$mnvtp_label){try{$f();}catch(InvalidArgumentException $e){ok(true,$mnvtp_label);return;}throw new Exception($mnvtp_label);}
global $wpdb;
$wpdb->query('BEGIN');
try {
 $tag=bin2hex(random_bytes(6));
 MNVTP_Portal::insert('households',['reference'=>'TEST-'.$tag,'label'=>'Migration fixture','unit_label'=>'Testgebäude '.$tag.' · EG links','status'=>'invited','created_at'=>MNVTP_Portal::now(),'tenancy_start'=>'2020-01-01']);$mnvtp_hid=(int)$wpdb->insert_id;
 MNVTP_Portal::insert('meters',['household_id'=>$mnvtp_hid,'number'=>'TEST-'.$tag,'label'=>'Kaltwasser','unit'=>'m³','active'=>1]);$mid=(int)$wpdb->insert_id;
 MNVTP_Portal::migrate_units();
 $mnvtp_h=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.MNVTP_Portal::table('households').' WHERE id=%d',$mnvtp_hid));
 $m=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.MNVTP_Portal::table('meters').' WHERE id=%d',$mid));
 ok($mnvtp_h->unit_id>0 && $m->unit_id===$mnvtp_h->unit_id,'Legacy contract and meter migrated to same apartment');
 $count=$wpdb->get_var('SELECT COUNT(*) FROM '.MNVTP_Portal::table('units'));MNVTP_Portal::migrate_units();ok($count===$wpdb->get_var('SELECT COUNT(*) FROM '.MNVTP_Portal::table('units')),'Migration repeated without duplicate apartments');
 ok(count(MNVTP_Portal::meters_for($mnvtp_h))===1,'Current tenant sees apartment meter');
 ok(MNVTP_Portal::meter_for_reading($mid,$mnvtp_h,'2020-01-01')->id===$m->id,'Reading on lease start accepted');
 denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$mnvtp_h,'2019-12-31'),'Reading before lease rejected');
 $wrong=clone $mnvtp_h;$wrong->unit_id=(int)$mnvtp_h->unit_id+10000;denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$wrong,'2026-01-01'),'Other apartment denied');
 $old=clone $mnvtp_h;$old->tenancy_end='2025-12-31';ok(MNVTP_Portal::meters_for($old)===[],'Former tenant has no current meter view');
 denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$old,'2026-01-01'),'Old contract cannot submit next tenant period');
 $new=clone $mnvtp_h;$new->id+=10000;$new->tenancy_start='2026-01-01';ok(count(MNVTP_Portal::meters_for($new))===1,'Successor inherits apartment meter without reassignment');
 denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$new,'2025-12-31'),'Successor cannot submit predecessor period');
 MNVTP_Portal::insert('documents',['household_id'=>$mnvtp_hid,'title'=>'Private','category'=>'vertrag','storage_key'=>str_repeat('a',48),'filename'=>'x.pdf','mime'=>'application/pdf','bytes'=>0,'sha256'=>str_repeat('b',64),'created_at'=>MNVTP_Portal::now()]);$did=(int)$wpdb->insert_id;
 try{MNVTP_Portal::owned('documents',$did,$new->id);throw new Exception('Document leaked');}catch(RuntimeException $e){ok(true,'Successor denied predecessor document despite same apartment');}
 $wpdb->update(MNVTP_Portal::table('meters'),['installed_on'=>'2024-01-01','removed_on'=>'2025-01-01'],['id'=>$mid]);
 denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$mnvtp_h,'2023-12-31'),'Before device installation denied');
 denied(fn()=>MNVTP_Portal::meter_for_reading($mid,$mnvtp_h,'2025-01-02'),'After device removal denied');
 ok(count(MNVTP_Portal::meters_for($mnvtp_h))===0,'Removed meter hidden from current selection');
 echo "$checks checks passed\n";
} finally {$wpdb->query('ROLLBACK');}
