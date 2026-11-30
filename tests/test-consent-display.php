<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require getenv('MNVTP_TEST_WP_LOAD') ?: '/tmp/belger-portal-runtime/wordpress/wp-load.php';
if(!str_starts_with(home_url(),'http://127.0.0.1:'))throw new RuntimeException('Local fixture required');
$mnvtp_endpoint=admin_url('admin-post.php');$original=get_option('mnvtp_consent_enabled');update_option('mnvtp_consent_enabled',1);
try{
 $cases=[['portal',MNVTP_Domain::CONSENT_VERSION,1,2],['portal','older-version',1,0],['widerrufen',MNVTP_Domain::CONSENT_VERSION,0,0],[null,null,0,0]];
 foreach($cases as [$choice,$version,$authority,$expected]){$mnvtp_preference=$choice?(object)['choice'=>$choice,'version'=>$version,'authority_confirmed'=>$authority,'created_at'=>'2026-11-22 10:00:00']:null;$mnvtp_needs_communication=!$mnvtp_preference||$choice!=='portal'||$version!==MNVTP_Domain::CONSENT_VERSION;ob_start();require __DIR__.'/../includes/view-communication.php';$html=ob_get_clean();$dom=new DOMDocument();@$dom->loadHTML($html);$xp=new DOMXPath($dom);$count=$xp->query('//input[@type="checkbox" and @checked]')->length;if($count!==$expected)throw new RuntimeException('Consent checkbox mismatch');}
 echo "4 consent display checks passed\n";
}finally{update_option('mnvtp_consent_enabled',$original);}
