<?php
if (PHP_SAPI !== 'cli') { exit(1); }
if (getenv('MNVTP_TEST_API_ENCRYPTION')) {
 $mnvtp_api_keyfile='/tmp/mnvtp-api-key-'.bin2hex(random_bytes(6)).'.json';
 $kid=bin2hex(random_bytes(8));file_put_contents($mnvtp_api_keyfile,json_encode(['active'=>$kid,'keys'=>[$kid=>base64_encode(random_bytes(32))]]));chmod($mnvtp_api_keyfile,0600);define('MNVTP_KEY_FILE',$mnvtp_api_keyfile);
}
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/mnvtp-api-wp/wp-load.php';
add_filter('pre_wp_mail', static fn() => true);
if (!str_starts_with(home_url(), 'http://127.0.0.1:')) { throw new RuntimeException('Local fixture only'); }
MNVTP_Import_API::install_role();
$tag = 'APITEST-' . bin2hex(random_bytes(5));
$checks = 0;
function mnvtp_api_check($ok, $label) { global $checks; if (!$ok) { throw new RuntimeException($label); } $checks++; }
function mnvtp_api_request($data) { $r = new WP_REST_Request('POST', MNVTP_Import_API::ROUTE); $r->set_header('Content-Type','application/json'); $r->set_body(is_string($data) ? $data : wp_json_encode($data)); return $r; }
function mnvtp_api_reset_limits() { global $wpdb; $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('mnvtp_limit_') . '%')); }
function mnvtp_api_snapshot() { global $wpdb; $out=[]; foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix.'mnvtp_').'%')) as $table) { $out[$table]=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY 1', $table), ARRAY_A); } return hash('sha256',wp_json_encode($out)); }
$old_sources = get_option('mnvtp_import_sources', null);
$uid=wp_create_user(strtolower($tag), wp_generate_password(32), strtolower($tag).'@example.invalid');
$user=get_userdata($uid);$user->set_role(MNVTP_Import_API::ROLE);
[$plain,$app]=WP_Application_Passwords::create_new_application_password($uid,['name'=>'API regression']);
$ids=[];
$_SERVER['HTTPS']='on'; $_SERVER['REMOTE_ADDR']='127.0.0.1';
try {
 foreach (['A','B'] as $label) { MNVTP_Portal::insert('buildings',['reference'=>$tag.$label,'label'=>$label,'address'=>'Synthetic']);$ids['buildings'][]=(int)$wpdb->insert_id;MNVTP_Portal::insert('units',['building_id'=>(int)$wpdb->insert_id,'reference'=>$tag.$label,'label'=>$label]);$ids['units'][]=(int)$wpdb->insert_id; }
 foreach ([0,0,1] as $i=>$unit) { MNVTP_Portal::insert('meter_points',['unit_id'=>$ids['units'][$unit],'label'=>'Water','unit'=>'m³']);$ids['meter_points'][]=(int)$wpdb->insert_id;MNVTP_Portal::insert('meters',['unit_id'=>$ids['units'][$unit],'point_id'=>(int)$wpdb->insert_id,'number'=>$tag.$i,'label'=>'Water','unit'=>'m³','active'=>1,'installed_on'=>'2020-01-01','removed_on'=>$i===1?'2024-12-31':null]);$ids['meters'][]=(int)$wpdb->insert_id; }
 $config=['enabled'=>true,'user_id'=>$uid,'app_uuid'=>$app['uuid'],'building_ids'=>[$ids['buildings'][0]],'meters'=>['water-1'=>$ids['meters'][0],'old'=>$ids['meters'][1],'foreign'=>$ids['meters'][2]]];update_option('mnvtp_import_sources',[$tag=>$config],false);
 $body=['source'=>$tag,'batch_id'=>'fixture-1','dry_run'=>true,'cutoff_date'=>'2025-12-31','readings'=>[['device_id'=>'water-1','measured_at'=>'2025-12-31T23:00:00+01:00','value'=>'123.450','unit'=>'m3']]];
 wp_set_current_user($uid);MNVTP_Import_API::authenticated(get_userdata($uid),$app);
 $snapshot=mnvtp_api_snapshot();
 $r=MNVTP_Import_API::validate(mnvtp_api_request($body));mnvtp_api_check($r instanceof WP_REST_Response && $r->get_data()['results'][0]['status']==='ready' && $r->get_data()['stored']===0,'Valid authorized payload is a dry run');
 foreach (['<script>alert(1)</script>',"' OR 1=1 --",'../../etc/passwd','javascript:alert(1)'] as $bad) { $b=$body;$b['readings'][0]['device_id']=$bad;$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='invalid_reading' && !str_contains(wp_json_encode($response->get_data()),$bad),'XSS/SQL/path inputs rejected and never reflected'); }
 foreach (['foreign'=>'device_not_authorized','unknown'=>'device_not_authorized','old'=>'device_not_valid_on_date'] as $device=>$expected) { $b=$body;$b['readings'][0]['device_id']=$device;$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']===$expected,'Foreign, unmapped and expired device restricted'); }
 foreach (['-1','NaN','1e3','1,25','0.0001','99999999999','<img src=x onerror=alert(1)>',123.45] as $value) { $b=$body;$b['readings'][0]['value']=$value;$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='invalid_reading','Only exact bounded decimal strings accepted'); }
 foreach (['2025-12-31T23:00:00','2025-02-31T23:00:00Z','2026-01-01T10:00:00Z','2025-12-31T23:00:00+14:59'] as $time) { $b=$body;$b['readings'][0]['measured_at']=$time;$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='measurement_date_mismatch','Timestamp, timezone and true cutoff date validated'); }
 $b=$body;$b['readings'][0]['measured_at']='2025-12-31T23:30:00Z';$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='measurement_date_mismatch','UTC crossing Berlin midnight is not relabelled');
 $b=$body;unset($b['readings'][0]['measured_at']);$b['readings'][0]['measured_on']='2025-12-31';
 $response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='ready','Date-only stored cutoff register accepted without invented timestamp');
 $b['readings'][0]['measured_on']='2025-12-30';mnvtp_api_check(MNVTP_Import_API::validate(mnvtp_api_request($b))->get_data()['results'][0]['status']==='measurement_date_mismatch','Wrong date-only cutoff register rejected');
 $b['readings'][0]['measured_on']='2025-12-31';$b['readings'][0]['measured_at']='2025-12-31T23:00:00+01:00';mnvtp_api_check(MNVTP_Import_API::validate(mnvtp_api_request($b))->get_data()['results'][0]['status']==='invalid_reading','Ambiguous dual measurement dates rejected');
 mnvtp_api_reset_limits();
 $b=$body;$b['readings'][0]['unit']='kWh';$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='unit_mismatch','Meter unit mismatch rejected');
 $b=$body;$b['readings'][]=$b['readings'][0];$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][1]['status']==='duplicate_device_in_batch','Duplicate device rejected');
 mnvtp_api_check(mnvtp_api_snapshot()===$snapshot,'All portal tables unchanged by successful and invalid preflights');
 mnvtp_api_reset_limits();
 $b=$body;$b['dry_run']=false;mnvtp_api_check(is_wp_error(MNVTP_Import_API::validate(mnvtp_api_request($b))),'Writing cannot be enabled by client');
 $b=$body;$b['admin']=true;mnvtp_api_check(is_wp_error(MNVTP_Import_API::validate(mnvtp_api_request($b))),'Unknown envelope fields rejected');
 $b=$body;$b['readings'][0]['html']='<script>';mnvtp_api_check(MNVTP_Import_API::validate(mnvtp_api_request($b))->get_data()['results'][0]['status']==='invalid_reading','Unknown reading fields rejected');
 $b=$body;$b['readings']=array_fill(0,51,$b['readings'][0]);mnvtp_api_check(is_wp_error(MNVTP_Import_API::validate(mnvtp_api_request($b))),'Batch row limit enforced');
 $large=mnvtp_api_request(str_repeat(' ',65537));mnvtp_api_check(MNVTP_Import_API::permission($large)->get_error_data()['status']===413,'Raw body limit enforced before parsing');
 $type=mnvtp_api_request($body);$type->set_header('Content-Type','text/plain');mnvtp_api_check(MNVTP_Import_API::permission($type)->get_error_data()['status']===415,'Content type required');
 $type=mnvtp_api_request($body);$type->set_header('Content-Encoding','gzip');mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission($type)),'Compressed request rejected');
 $query=mnvtp_api_request($body);$query->set_query_params(['key'=>'secret']);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission($query)),'Credentials/data in URL denied');
 $b=$body;$b['source']='another-source';mnvtp_api_check(MNVTP_Import_API::validate(mnvtp_api_request($b))->get_error_data()['status']===403,'Other source cannot be selected');
 update_option('mnvtp_import_sources',[$tag=>array_merge($config,['enabled'=>false])]);mnvtp_api_check(MNVTP_Import_API::validate(mnvtp_api_request($body))->get_error_data()['status']===403,'Disabled source immediately blocked');update_option('mnvtp_import_sources',[$tag=>$config]);
 $_SERVER['HTTPS']='off';mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))), 'HTTPS required');
 $_SERVER['HTTPS']='on';
 $other_route=new WP_REST_Request('GET','/wp/v2/users/me');mnvtp_api_check(is_wp_error(MNVTP_Import_API::restrict_source(null,null,$other_route)),'Machine cannot read own WordPress profile via other REST routes');
 mnvtp_api_check(is_wp_error(MNVTP_Import_API::deny_browser_login(get_userdata($uid),'ignored')),'Machine browser login denied');
 mnvtp_api_check(is_wp_error(MNVTP_Import_API::restrict_login(get_userdata($uid),'ignored','ignored')),'Machine XML-RPC/non-REST login denied');
 wp_set_current_user(0);mnvtp_api_check(is_wp_error(MNVTP_Import_API::validate(mnvtp_api_request($body))),'Anonymous direct callback denied');
 $admin=get_users(['role'=>'administrator','number'=>1])[0];wp_set_current_user($admin->ID);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))),'Administrator credentials not accepted as source credentials');
 wp_set_current_user($uid);$user=get_userdata($uid);$user->add_cap('read');wp_set_current_user(0);wp_set_current_user($uid);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))),'Overprivileged technical user fails closed');$user->remove_cap('read');wp_set_current_user(0);wp_set_current_user($uid);
 MNVTP_Import_API::authenticated(get_userdata($uid),['uuid'=>'invalid']);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))),'Different/revoked application password denied');MNVTP_Import_API::authenticated(get_userdata($uid),$app);
 $headers=MNVTP_Import_API::headers(new WP_REST_Response(['ok'=>true]),null,mnvtp_api_request($body))->get_headers();mnvtp_api_check($headers['Cache-Control']==='no-store, private' && $headers['X-Content-Type-Options']==='nosniff','Sensitive responses not cached or interpreted as HTML');
 MNVTP_Portal::insert('readings',['household_id'=>0,'meter_id'=>$ids['meters'][0],'value'=>'123.450','read_at'=>'2025-12-31','source'=>'verwaltung','status'=>'bestaetigt','photo_key'=>'','created_at'=>MNVTP_Portal::now()]);$ids['readings'][]=(int)$wpdb->insert_id;
 $before=mnvtp_api_snapshot();$response=MNVTP_Import_API::validate(mnvtp_api_request($body));mnvtp_api_check($response->get_data()['results'][0]['status']==='already_present','Exact repeat recognized without duplicate');
 $b=$body;$b['readings'][0]['value']='124.000';$response=MNVTP_Import_API::validate(mnvtp_api_request($b));mnvtp_api_check($response->get_data()['results'][0]['status']==='would_update','Different existing value only previewed, not overwritten');
 mnvtp_api_check(mnvtp_api_snapshot()===$before,'Existing encrypted or plaintext measurements unchanged');
 $method=mnvtp_api_request($body);$method->set_method('GET');mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission($method)), 'Direct callback enforces POST');
 MNVTP_Import_API::authenticated(new WP_User(0),[]);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))), 'Cookie/user ID alone cannot authenticate a machine');MNVTP_Import_API::authenticated(get_userdata($uid),$app);
 mnvtp_api_reset_limits();for($i=0;$i<30;$i++){ $response=MNVTP_Import_API::validate(mnvtp_api_request($body));mnvtp_api_check($response instanceof WP_REST_Response,'Within source rate limit'); }
 $response=MNVTP_Import_API::validate(mnvtp_api_request($body));mnvtp_api_check(is_wp_error($response)&&$response->get_error_data()['status']===429,'Source rate limit enforced');
 WP_Application_Passwords::delete_application_password($uid,$app['uuid']);mnvtp_api_check(is_wp_error(MNVTP_Import_API::permission(mnvtp_api_request($body))), 'Revocation takes effect immediately');
 echo $checks." API security checks passed\n";
} finally {
 foreach (['readings','meters','meter_points','units','buildings'] as $name) { foreach ($ids[$name]??[] as $id) { $wpdb->delete(MNVTP_Portal::table($name),['id'=>$id]); } }
 if ($old_sources===null) { delete_option('mnvtp_import_sources'); } else { update_option('mnvtp_import_sources',$old_sources,false); }
 require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($uid);mnvtp_api_reset_limits();if(isset($mnvtp_api_keyfile))unlink($mnvtp_api_keyfile);
}
