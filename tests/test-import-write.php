<?php
if (PHP_SAPI !== 'cli') { exit(1); }
$mnvtp_keyfile='/tmp/mnvtp-write-key-'.bin2hex(random_bytes(6)).'.json';
$kid=bin2hex(random_bytes(8));file_put_contents($mnvtp_keyfile,json_encode(['active'=>$kid,'keys'=>[$kid=>base64_encode(random_bytes(32))]]));chmod($mnvtp_keyfile,0600);define('MNVTP_KEY_FILE',$mnvtp_keyfile);
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/mnvtp-api-wp/wp-load.php';
if (!str_starts_with(home_url(), 'http://127.0.0.1:')) { throw new RuntimeException('Local fixture only'); }
add_filter('pre_wp_mail',static fn()=>true);
MNVTP_Import_API::install_role();MNVTP_Import_Store::install();
$tag='WRITETEST-'.bin2hex(random_bytes(5));$checks=0;$ids=[];
function mnvtp_write_check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function mnvtp_write_request($body,$route=null){$r=new WP_REST_Request('POST',$route??MNVTP_Import_API::IMPORT_ROUTE);$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));return $r;}
function mnvtp_write_call($body){global $wpdb;$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s',$wpdb->options,$wpdb->esc_like('mnvtp_limit_').'%'));return MNVTP_Import_API::import_readings(mnvtp_write_request($body));}
function mnvtp_write_snapshot(){global $wpdb;$all=[];foreach($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'mnvtp_').'%')) as $table){$all[$table]=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY 1',$table),ARRAY_A);}return hash('sha256',wp_json_encode($all));}
$old_sources=get_option('mnvtp_import_sources',null);
$uid=wp_create_user(strtolower($tag),wp_generate_password(32),strtolower($tag).'@example.invalid');$user=get_userdata($uid);$user->set_role(MNVTP_Import_API::ROLE);
[$plain,$app]=WP_Application_Passwords::create_new_application_password($uid,['name'=>'Write fixture']);
$_SERVER['HTTPS']='on';$_SERVER['REMOTE_ADDR']='127.0.0.2';
try{
 foreach([0,0,1] as $i=>$building){
  if(!isset($ids['buildings'][$building])){MNVTP_Portal::insert('buildings',['reference'=>$tag.'B'.$building,'label'=>'Fixture','address'=>'Test']);$ids['buildings'][$building]=(int)$wpdb->insert_id;}
  MNVTP_Portal::insert('units',['building_id'=>$ids['buildings'][$building],'reference'=>$tag.'U'.$i,'label'=>'Fixture']);$ids['units'][]=(int)$wpdb->insert_id;
  MNVTP_Portal::insert('meter_points',['unit_id'=>$ids['units'][$i],'label'=>'Fixture','unit'=>'kWh']);$ids['meter_points'][]=(int)$wpdb->insert_id;
  MNVTP_Portal::insert('meters',['unit_id'=>$ids['units'][$i],'point_id'=>$ids['meter_points'][$i],'number'=>$tag.'M'.$i,'label'=>'Fixture','unit'=>'kWh','active'=>1,'installed_on'=>'2020-01-01']);$ids['meters'][]=(int)$wpdb->insert_id;
 }
 MNVTP_Portal::insert('households',['reference'=>$tag,'label'=>'Synthetic','unit_label'=>'Fixture','unit_id'=>$ids['units'][0],'status'=>'active','tenancy_start'=>'2020-01-01','created_at'=>MNVTP_Portal::now()]);$ids['households'][]=(int)$wpdb->insert_id;
 $config=['enabled'=>true,'allow_import'=>false,'user_id'=>$uid,'app_uuid'=>$app['uuid'],'building_ids'=>[$ids['buildings'][0]],'meters'=>['a'=>$ids['meters'][0],'b'=>$ids['meters'][1],'foreign'=>$ids['meters'][2]]];update_option('mnvtp_import_sources',[$tag=>$config],false);
 wp_set_current_user($uid);MNVTP_Import_API::authenticated(get_userdata($uid),$app);
 $body=['source'=>$tag,'batch_id'=>'initial','dry_run'=>false,'cutoff_date'=>'2025-12-31','readings'=>[['device_id'=>'a','measured_on'=>'2025-12-31','observed_at'=>'2026-01-01T10:00:00.123456Z','value'=>'123.456','unit'=>'kWh'],['device_id'=>'b','measured_on'=>'2025-12-31','observed_at'=>'2026-01-01T10:00:00.123456Z','value'=>'200','unit'=>'kWh']]];
 $before=mnvtp_write_snapshot();$r=mnvtp_write_call($body);mnvtp_write_check(is_wp_error($r)&&$r->get_error_data()['status']===403,'Import must be separately enabled');
 $preview=$body;$preview['dry_run']=true;$r=mnvtp_write_call($preview);mnvtp_write_check($r->get_data()['stored']===0&&$r->get_data()['valid'],'Import-route dry run is permitted without write enablement');
 mnvtp_write_check($before===mnvtp_write_snapshot(),'Disabled writes and dry runs leave all business tables unchanged');
 $config['allow_import']=true;update_option('mnvtp_import_sources',[$tag=>$config],false);
 $missing=$body;unset($missing['readings'][0]['observed_at']);$r=mnvtp_write_call($missing);mnvtp_write_check($r->get_status()===422&&$r->get_data()['stored']===0,'Write requires a separate observation timestamp');
 $r=mnvtp_write_call($body);mnvtp_write_check($r instanceof WP_REST_Response&&$r->get_data()['counts']===['inserted'=>2,'updated'=>0,'unchanged'=>0],'New batch inserts both readings atomically');
 $readings=MNVTP_Data::rows($wpdb->prepare('SELECT * FROM %i WHERE meter_id IN (%d,%d) ORDER BY meter_id',MNVTP_Portal::table('readings'),$ids['meters'][0],$ids['meters'][1]));$rid=(int)$readings[0]->id;
 mnvtp_write_check(count($readings)===2&&(int)$readings[0]->household_id===$ids['households'][0]&&(int)$readings[1]->household_id===0,'Historical contract and vacant apartment assignment are correct');
 mnvtp_write_check((float)$wpdb->get_var($wpdb->prepare('SELECT value FROM %i WHERE id=%d',MNVTP_Portal::table('readings'),$rid))===0.0,'Imported values are encrypted, no plaintext fallback');
 $baseline=mnvtp_write_snapshot();$r=mnvtp_write_call($body);mnvtp_write_check($r->get_data()['replayed']===true&&$r->get_data()['stored']===0&&mnvtp_write_snapshot()===$baseline,'Exact replay performs no writes');
 $saved_ring=json_decode(file_get_contents($mnvtp_keyfile),true);$new_key_id=bin2hex(random_bytes(8));$saved_ring['keys'][$new_key_id]=base64_encode(random_bytes(32));$saved_ring['active']=$new_key_id;file_put_contents($mnvtp_keyfile,json_encode($saved_ring));
 $r=mnvtp_write_call($body);mnvtp_write_check($r->get_data()['replayed']===true&&mnvtp_write_snapshot()===$baseline,'Idempotency survives key rotation with retained original key');
 $bad=$body;$bad['readings'][0]['value']='124';$r=mnvtp_write_call($bad);mnvtp_write_check(is_wp_error($r)&&$r->get_error_code()==='mnvtp_batch_id_conflict'&&mnvtp_write_snapshot()===$baseline,'A batch ID cannot be reused for changed contents');
 $next=$body;$next['batch_id']='correction-1';foreach($next['readings'] as &$row)$row['observed_at']='2026-01-02T10:00:00.123456Z';unset($row);$next['readings'][0]['value']='124';
 $preview=$next;$preview['dry_run']=true;$r=mnvtp_write_call($preview);mnvtp_write_check($r->get_data()['results'][0]['status']==='would_update'&&mnvtp_write_snapshot()===$baseline,'Correction preview predicts update without history or reading writes');
 $r=mnvtp_write_call($next);mnvtp_write_check($r->get_data()['counts']===['inserted'=>0,'updated'=>1,'unchanged'=>1],'Correction updates only changed values');
 $current=MNVTP_Data::row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',MNVTP_Portal::table('readings'),$rid));mnvtp_write_check(MNVTP_Domain::reading((string)$current->value)==='124.000'&&(int)$current->id===$rid,'Reading identity retained after correction');
 $history=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE reading_id=%d',MNVTP_Portal::table('reading_history'),$rid));
 mnvtp_write_check(MNVTP_Crypto::sealed($history->previous_payload)&&!str_contains($history->previous_payload,'123.456'),'Old reading encrypted in history');
 $snapshot=json_decode(MNVTP_Crypto::open($history->previous_payload,'reading-history/'.$history->id),true);mnvtp_write_check(MNVTP_Domain::reading((string)$snapshot['reading']['value'])==='123.456','Archived value restores exactly');
 $baseline=mnvtp_write_snapshot();$r=mnvtp_write_call($body);mnvtp_write_check($r->get_data()['replayed']&&mnvtp_write_snapshot()===$baseline,'Delayed replay of older committed batch never rolls back latest value');
 $stale=$body;$stale['batch_id']='stale';$r=mnvtp_write_call($stale);mnvtp_write_check(is_wp_error($r)&&$r->get_error_code()==='mnvtp_stale_observation'&&mnvtp_write_snapshot()===$baseline,'Older source observation cannot overwrite newer one');
 $same=$next;$same['batch_id']='same-time';$same['readings'][0]['value']='125';$r=mnvtp_write_call($same);mnvtp_write_check(is_wp_error($r)&&$r->get_error_code()==='mnvtp_observation_conflict'&&mnvtp_write_snapshot()===$baseline,'Contradictory value at identical observation time rejected');
 $failure=$next;$failure['batch_id']='retry-after-failure';foreach($failure['readings'] as &$row)$row['observed_at']='2026-01-03T10:00:00Z';unset($row);$failure['readings'][0]['value']='125';$failure['readings'][1]['value']='201';
 $inserts=0;$filter=static function($sql)use(&$inserts,$wpdb){if(str_starts_with($sql,'INSERT INTO `'.MNVTP_Portal::table('import_items').'`')&&++$inserts===2)return 'INVALID IMPORT TEST QUERY';return $sql;};
 $old_suppress=$wpdb->suppress_errors(true);add_filter('query',$filter);$r=mnvtp_write_call($failure);remove_filter('query',$filter);$wpdb->suppress_errors($old_suppress);
 mnvtp_write_check(is_wp_error($r)&&$r->get_error_data()['status']===503&&mnvtp_write_snapshot()===$baseline,'Mid-batch storage failure rolls back readings, history, provenance and batch reservation');
 $r=mnvtp_write_call($failure);mnvtp_write_check($r->get_data()['stored']===2,'Rolled-back batch can be safely retried');
 $bad=$failure;$bad['batch_id']='foreign';$bad['readings'][1]['device_id']='foreign';$before=mnvtp_write_snapshot();$r=mnvtp_write_call($bad);mnvtp_write_check($r->get_status()===422&&mnvtp_write_snapshot()===$before,'Foreign device aborts complete batch without partial writes');
 try{MNVTP_Import_Store::history($rid);throw new LogicException('Source read manager history');}catch(RuntimeException $e){mnvtp_write_check(true,'Source cannot retrieve historical values');}
 wp_set_current_user(0);$r=MNVTP_Import_Store::commit(mnvtp_write_request($failure),[]);mnvtp_write_check(is_wp_error($r)&&mnvtp_write_snapshot()===$before,'Direct writer helper also enforces authentication');
 $admin=get_users(['role'=>'administrator','number'=>1])[0];wp_set_current_user($admin->ID);$records=MNVTP_Import_Store::history($rid);mnvtp_write_check(count($records)===2,'Manager can inspect each historical revision');
 $raw=$wpdb->get_var($wpdb->prepare('SELECT previous_payload FROM %i WHERE id=%d',MNVTP_Portal::table('reading_history'),$history->id));$wpdb->update(MNVTP_Portal::table('reading_history'),['previous_payload'=>'MNV1.invalid'],['id'=>$history->id]);
 try{MNVTP_Import_Store::history($rid);throw new LogicException('Tampered history accepted');}catch(RuntimeException|JsonException $e){mnvtp_write_check(true,'Tampered history fails closed');}finally{$wpdb->update(MNVTP_Portal::table('reading_history'),['previous_payload'=>$raw],['id'=>$history->id]);}
 echo $checks." transactional import/history checks passed\n";
}finally{
 // Delete only this fixture's rows, including committed provenance and encrypted history.
 $batch_ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE source_id=%s',MNVTP_Portal::table('import_batches'),$tag));
 foreach($batch_ids as $id){$wpdb->delete(MNVTP_Portal::table('import_items'),['batch_id'=>$id]);$wpdb->delete(MNVTP_Portal::table('reading_history'),['batch_id'=>$id]);$wpdb->delete(MNVTP_Portal::table('import_batches'),['id'=>$id]);}
 foreach($ids['meters']??[] as $id)$wpdb->delete(MNVTP_Portal::table('readings'),['meter_id'=>$id]);
 foreach(['meters','meter_points','households','units','buildings'] as $name)foreach($ids[$name]??[] as $id)$wpdb->delete(MNVTP_Portal::table($name),['id'=>$id]);
 if($old_sources===null)delete_option('mnvtp_import_sources');else update_option('mnvtp_import_sources',$old_sources,false);
 require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($uid);unlink($mnvtp_keyfile);
}
