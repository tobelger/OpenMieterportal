<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/bootstrap-standalone.php';
$base=sys_get_temp_dir().'/mnvtp-integrity-'.bin2hex(random_bytes(6));
mkdir($base,0700);mkdir($base.'/public',0700);mkdir($base.'/private',0700);
define('ABSPATH',$base.'/public/');define('MNVTP_PRIVATE_DIR',$base.'/private');
require __DIR__.'/../includes/class-domain.php';
require __DIR__.'/../includes/class-crypto.php';
function get_option($mnvtp_key,$default=false){return $default;}
require __DIR__.'/../includes/class-storage.php';
$mnvtp_key=str_repeat('b',48);$path=$base.'/private/'.$mnvtp_key;$original="%PDF-1.4\nOriginal test document\n";$hash=hash('sha256',$original);$checks=0;
function reject(callable $fn):void{global $checks;try{$fn();}catch(RuntimeException $e){$checks++;return;}throw new Exception('Altered document was accepted');}
try{
 file_put_contents($path,$original);$handle=MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original));
 if(stream_get_contents($handle)!==$original)throw new Exception('Original mismatch');fclose($handle);$checks++;
 foreach([str_replace('Original','Modified',$original),$original.'x',substr($original,0,-1)]as $changed){file_put_contents($path,$changed);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original)));}
 file_put_contents($path,$original);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,'',strlen($original)));
 reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,0));
 $handle=MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original));file_put_contents($path,'changed after verification');
 if(stream_get_contents($handle)!==$original)throw new Exception('Snapshot changed after check');fclose($handle);$checks++;
 unlink($path);reject(fn()=>MNVTP_Storage::verified_document($mnvtp_key,$hash,strlen($original)));
 echo "$checks document integrity checks passed\n";
}finally{@unlink($path);rmdir($base.'/private');rmdir($base.'/public');rmdir($base);}
