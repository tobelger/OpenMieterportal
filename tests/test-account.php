<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$keydir=sys_get_temp_dir().'/mnvtp-account-key-'.bin2hex(random_bytes(6));mkdir($keydir,0700);
define('MNVTP_KEY_FILE',$keydir.'/keys.json');$kid=bin2hex(random_bytes(8));file_put_contents(MNVTP_KEY_FILE,json_encode(['active'=>$kid,'keys'=>[$kid=>base64_encode(random_bytes(32))]]));chmod(MNVTP_KEY_FILE,0600);
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/belger-portal-runtime/wordpress/wp-load.php';
if(!str_starts_with(home_url(),'http://127.0.0.1:'))throw new RuntimeException('Local fixture required');
global $wpdb;$checks=0;$mails=[];$mail_ok=true;
add_filter('pre_wp_mail',static function($pre,$args)use(&$mails,&$mail_ok){$mails[]=$args;return $mail_ok;},PHP_INT_MAX,2);
function account_check($mnvtp_value,$mnvtp_label){global $checks;if(!$mnvtp_value)throw new RuntimeException($mnvtp_label);$checks++;}
function account_reject(callable $fn){try{$fn();}catch(RuntimeException|InvalidArgumentException $e){account_check(true,'rejection');return;}throw new RuntimeException('Expected rejection');}
$tag=bin2hex(random_bytes(5));$uids=[];$hids=[];
try{
 foreach(['a','b']as $party){$uid=wp_insert_user(['user_login'=>'account-'.$tag.$party,'user_email'=>'account-'.$tag.$party.'@example.test','user_pass'=>'Local fixture test password 2026!','role'=>'mnvtp_tenant']);if(is_wp_error($uid))throw new Exception('User failed');$uids[]=$uid;
 MNVTP_Portal::insert('households',['reference'=>'TEST-ACCOUNT-'.$tag.$party,'label'=>'Test '.$party,'unit_label'=>'Musterstraße 1, 12345 Teststadt','user_id'=>$uid,'status'=>'active','created_at'=>MNVTP_Portal::now()]);$hids[]=(int)$wpdb->insert_id;}
 $mnvtp_h=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.MNVTP_Portal::table('households').' WHERE id=%d',$hids[0]));$other=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.MNVTP_Portal::table('households').' WHERE id=%d',$hids[1]));wp_set_current_user($uids[0]);
 $profile=['address'=>"Musterstraße 2\n12345 Teststadt",'phone'=>'+49 30 123456','holder'=>'Test Mietpartei','iban'=>'DE89 3704 0044 0532 0130 00','bic'=>'COBADEFFXXX','current_password'=>'Local fixture test password 2026!'];
 account_reject(fn()=>MNVTP_Account::save_profile($other,$profile));
 account_reject(fn()=>MNVTP_Account::save_profile($mnvtp_h,array_merge($profile,['iban'=>''])));
 account_reject(fn()=>MNVTP_Account::save_profile($mnvtp_h,array_merge($profile,['iban'=>'DE88370400440532013000'])));
 account_reject(fn()=>MNVTP_Account::save_profile($mnvtp_h,array_merge($profile,['holder'=>''])));
 MNVTP_Account::save_profile($mnvtp_h,$profile);$saved=MNVTP_Account::profile($mnvtp_h);
 account_check($saved['iban']==='DE89370400440532013000','IBAN normalized');account_check($saved['address']===$profile['address'],'Address saved');
 $encrypted=get_user_meta($uids[0],'mnvtp_account_profile',true);account_check(!str_contains($encrypted,'DE8937')&&!str_contains($encrypted,'Musterstraße'),'Encrypted at rest');
 account_reject(fn()=>MNVTP_Account::decrypt(substr($encrypted,0,-5).'xxxxx'));
 foreach(['immediate','daily','weekly']as $f){MNVTP_Account::save_settings($mnvtp_h,$f);account_check(MNVTP_Account::frequency($uids[0])===$f,'Frequency');}
 account_reject(fn()=>MNVTP_Account::save_settings($mnvtp_h,'never'));
 account_reject(fn()=>MNVTP_Account::request_email($mnvtp_h,'new-'.$tag.'@example.test','wrong'));
 $before=get_userdata($uids[0])->user_email;$new='new-'.$tag.'@example.test';MNVTP_Account::request_email($mnvtp_h,$new,'Local fixture test password 2026!');
 $mail=end($mails);preg_match('/email-bestaetigen=([a-f0-9]{64})/',$mail['message'],$match);$token=$match[1];
 account_check(get_userdata($uids[0])->user_email===$before,'Old email stays active');account_check(!str_contains(wp_json_encode(get_user_meta($uids[0],'mnvtp_pending_email',true)),$token),'Only token digest stored');
 wp_set_current_user($uids[1]);account_reject(fn()=>MNVTP_Account::confirm_email($other,$token));wp_set_current_user($uids[0]);
 $pending=get_user_meta($uids[0],'mnvtp_pending_email',true);$expired=$pending;$expired['expires']=time()-1;update_user_meta($uids[0],'mnvtp_pending_email',$expired);account_reject(fn()=>MNVTP_Account::confirm_email($mnvtp_h,$token));update_user_meta($uids[0],'mnvtp_pending_email',$pending);
 MNVTP_Account::confirm_email($mnvtp_h,$token);account_check(get_userdata($uids[0])->user_email===$new,'Confirmed email applied');account_check(!MNVTP_Account::pending($uids[0]),'Pending cleared');account_reject(fn()=>MNVTP_Account::confirm_email($mnvtp_h,$token));
 delete_user_meta($uids[0],'mnvtp_email_requested_at');$mail_ok=false;account_reject(fn()=>MNVTP_Account::request_email($mnvtp_h,'retry-'.$tag.'@example.test','Local fixture test password 2026!'));account_check(!MNVTP_Account::pending($uids[0]),'Failed mail rolled back');$mail_ok=true;
 MNVTP_Account::save_settings($mnvtp_h,'daily');$count=count($mails);MNVTP_Account::notify($mnvtp_h->id);MNVTP_Account::digest($mnvtp_h->id);account_check(count($mails)===$count,'Daily queued without immediate mail');
 $wpdb->query($wpdb->prepare('UPDATE '.MNVTP_Portal::table('notification_queue').' SET created_at=%s WHERE household_id=%d',gmdate('Y-m-d H:i:s',time()-86401),$mnvtp_h->id));MNVTP_Account::digest($mnvtp_h->id);account_check(count($mails)===$count+1,'Daily sends one summary');
 account_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.MNVTP_Portal::table('notification_queue').' WHERE household_id=%d',$mnvtp_h->id))===0,'Queue cleared');
 MNVTP_Account::save_settings($mnvtp_h,'weekly');$count=count($mails);MNVTP_Account::notify($mnvtp_h->id);$wpdb->query($wpdb->prepare('UPDATE '.MNVTP_Portal::table('notification_queue').' SET created_at=%s WHERE household_id=%d',gmdate('Y-m-d H:i:s',time()-86401),$mnvtp_h->id));MNVTP_Account::digest($mnvtp_h->id);account_check(count($mails)===$count,'Weekly waits longer');
 $wpdb->query($wpdb->prepare('UPDATE '.MNVTP_Portal::table('notification_queue').' SET created_at=%s WHERE household_id=%d',gmdate('Y-m-d H:i:s',time()-7*86400-1),$mnvtp_h->id));MNVTP_Account::digest($mnvtp_h->id);account_check(count($mails)===$count+1,'Weekly summary');
 MNVTP_Account::save_settings($mnvtp_h,'immediate');$mail_ok=false;MNVTP_Account::notify($mnvtp_h->id);account_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.MNVTP_Portal::table('notification_queue').' WHERE household_id=%d',$mnvtp_h->id))===1,'Failed notice retained');$mail_ok=true;MNVTP_Account::digest($mnvtp_h->id);account_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.MNVTP_Portal::table('notification_queue').' WHERE household_id=%d',$mnvtp_h->id))===0,'Failed notice retried');
 $html=MNVTP_Portal::render();
 account_check(str_contains($html,'Vertragsübersicht'),'Contract overview label');
 account_check(str_contains($html,'mnvtp-user-menu'),'Account menu rendered');
 account_check(str_contains($html,'id="mnvtp-account-iban" name="iban" maxlength="50" required'),'Required bank field');
 account_check(!str_contains($html,'Kontakt-E-Mail</dt>'),'Email removed from contract overview');
 file_put_contents('/tmp/mnvtp-account-fixture.html',$html);
 echo "$checks account security and notification checks passed\n";
}finally{foreach($hids as $mnvtp_hid){foreach(['households','notification_queue','events']as $table)$wpdb->delete(MNVTP_Portal::table($table),[$table==='households'?'id':'household_id'=>$mnvtp_hid]);}require_once ABSPATH.'wp-admin/includes/user.php';foreach($uids as $uid)wp_delete_user($uid);unlink(MNVTP_KEY_FILE);rmdir($keydir);}
