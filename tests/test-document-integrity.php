<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$base=sys_get_temp_dir().'/mnvtp-integrity-'.bin2hex(random_bytes(6));mkdir($base,0700);
define('MNVTP_KEY_FILE',$base.'/keys.json');$kid=bin2hex(random_bytes(8));file_put_contents(MNVTP_KEY_FILE,json_encode(['active'=>$kid,'keys'=>[$kid=>base64_encode(random_bytes(32))]]));chmod(MNVTP_KEY_FILE,0600);
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/none/wp-load.php';
if(!str_starts_with(home_url(),'http://127.0.0.1:'))throw new RuntimeException('Local fixture only');
$mnvtp_key=str_repeat('b',48);$original="%PDF-1.4\nOriginal test document\n";$hash=hash('sha256',$original);$checks=0;
function reject(callable $fn):void{global $checks;try{$fn();}catch(RuntimeException $e){$checks++;return;}throw new Exception('Altered document was accepted');}
try{
 MNVTP_Storage::put($mnvtp_key,$original);$handle=MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original));
 if(stream_get_contents($handle)!==$original)throw new Exception('Original mismatch');fclose($handle);$checks++;
 foreach([str_replace('Original','Modified',$original),$original.'x',substr($original,0,-1)]as $changed){$wpdb->update(MNVTP_Portal::table('file_blobs'),['payload'=>MNVTP_Crypto::seal($changed,'file/'.$mnvtp_key)],['storage_key'=>$mnvtp_key]);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original)));}
 $wpdb->update(MNVTP_Portal::table('file_blobs'),['payload'=>MNVTP_Crypto::seal($original,'file/'.$mnvtp_key)],['storage_key'=>$mnvtp_key]);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,'',strlen($original)));
 reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,0));
 $handle=MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original));$wpdb->update(MNVTP_Portal::table('file_blobs'),['payload'=>MNVTP_Crypto::seal('changed after verification','file/'.$mnvtp_key)],['storage_key'=>$mnvtp_key]);
 if(stream_get_contents($handle)!==$original)throw new Exception('Snapshot changed after check');fclose($handle);$checks++;
 $wpdb->delete(MNVTP_Portal::table('file_blobs'),['storage_key'=>$mnvtp_key]);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original)));
 echo "$checks document integrity checks passed\n";
}finally{$wpdb->delete(MNVTP_Portal::table('file_blobs'),['storage_key'=>$mnvtp_key]);unlink(MNVTP_KEY_FILE);rmdir($base);}
