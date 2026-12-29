<?php
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
define('WHMCS',true);
class Props { public $v=null; function get($k){return $this->v;} function save($a){$this->v=reset($a);} }
function thxHestiaContext($p){return $GLOBALS['ctx'];}
function thxHestiaOwnershipField($p){}
function thxHestiaTransport($c,$cmd,$a,$j){
    global $user,$domain,$quota,$limits,$total,$calls,$failure,$supported;
    $calls[]=$cmd.($cmd==='v-thx-change-user-limit'?':'.$a[2]:'');
    $ok=fn()=>['code'=>0];
    $data=fn($k,$v)=>['code'=>0,'data'=>[$k=>$v]];
    $missing=['code'=>3,'missing'=>true];
    switch($cmd){
    case 'v-list-user': return $user?$data($c['username'],$user+array_intersect_key($limits,array_flip(['WEB_DOMAINS','DNS_DOMAINS','MAIL_DOMAINS']))):$missing;
    case 'v-add-user':
        $user=['ROLE'=>'user','DATE'=>'2026-12-29','TIME'=>'12:00:00','PACKAGE'=>$a[3],'SUSPENDED'=>'no','CONTACT'=>$a[2]];
        return $ok();
    case 'v-list-web-domain': case 'v-list-dns-domain': case 'v-list-mail-domain':
        return $domain?$data($c['domain'],['IP'=>$c['ip'],'SUSPENDED'=>'no','SSL'=>'no','LETSENCRYPT'=>'no']):$missing;
    case 'v-add-domain': if ($quota==='unlimited') throw new Exception('Quota must precede domain'); $domain=true; return $ok();
    case 'v-thx-list-user-disk-quota':
        return $data($c['username'],['PACKAGE'=>$user['PACKAGE'],'DATE'=>$user['DATE'],'TIME'=>$user['TIME'],'DISK_QUOTA'=>$quota,'BASE_QUOTA_MB'=>'unlimited','USED_KIB'=>'10','ENFORCED'=>'yes','SOFT_KIB'=>(string)((int)$quota*1024),'HARD_KIB'=>(string)((int)$quota*1024)]);
    case 'v-thx-change-user-disk-quota': if ($failure==='disk') return ['code'=>14]; if($a[1]!==$quota)throw new Exception('CAS'); $quota=$a[2];return $ok();
    case 'v-thx-list-user-limits':
        return $data($c['username'],['PACKAGE'=>$user['PACKAGE'],'DATE'=>$user['DATE'],'TIME'=>$user['TIME']]+$limits);
    case 'v-thx-change-user-limit':
        if ($a[2]===$failure) return ['code'=>14];
        if($limits[$a[2]]!==$a[3])throw new Exception('CAS');
        $limits[$a[2]]=$a[4];
        if($a[2]==='MAIL_RATE_LIMIT') $limits['MAIL_RATE_EFFECTIVE']=$a[4];
        return $ok();
    case 'v-thx-list-domain-smtp-rate':
        return $supported?$data($c['domain'],['SUPPORTED'=>'yes','USER'=>$c['username'],'DATE'=>$user['DATE'],'TIME'=>$user['TIME'],'RATE_LIMIT'=>$total]):['code'=>10];
    case 'v-thx-change-domain-smtp-rate':
        if($total!==$a[2])throw new Exception('CAS');$total=$a[3];return $ok();
    case 'v-schedule-letsencrypt-domain': return $ok();
    default: throw new Exception('Unexpected call '.$cmd);
    }
}
$source=$argv[1]??dirname(__DIR__,2).'/modules/servers/hestia/hestia.php';
$src=file_get_contents($source);
$src=str_replace('__DIR__',var_export(dirname(realpath($source)),true),$src);
$src=str_replace(['function thxHestiaContext(','function thxHestiaOwnershipField(','function thxHestiaTransport('],['function unusedContext(','function unusedField(','function unusedTransport('],$src);
eval('?>'.$src);
function resetTest(){
    global $user,$domain,$quota,$limits,$total,$ctx,$calls,$failure,$supported;
    $ctx=['serviceid'=>1,'serverid'=>1,'pid'=>1,'host'=>'h.example.com','ip'=>'192.0.2.1','port'=>8083,'username'=>'client','domain'=>'example.com','secret'=>str_repeat('A',40),'props'=>new Props];
    $user=null;$domain=false;$quota='unlimited';$total='unlimited';$calls=[];$failure=null;$supported=true;
    $limits=['BACKUPS'=>'1','MAIL_RATE_LIMIT'=>'system','MAIL_RATE_EFFECTIVE'=>'500','MAIL_RATE_SUPPORTED'=>'yes'];
    foreach(['WEB_DOMAINS'=>1,'WEB_ALIASES'=>1,'DNS_DOMAINS'=>1,'DNS_RECORDS'=>17,'MAIL_DOMAINS'=>1,'MAIL_ACCOUNTS'=>0,'DATABASES'=>0,'CRON_JOBS'=>0] as $k=>$n){$limits[$k]='unlimited';$limits['U_'.$k]=(string)$n;}
}
function check($x,$m){if(!$x)throw new Exception($m);}
$p=['configoption1'=>'default','password'=>'abc12345','clientsdetails'=>['email'=>'user@example.com']];
resetTest();
check(hestia_CreateAccount($p)==='success','create');
check($quota==='1000'&&$total==='200'&&$limits['MAIL_RATE_LIMIT']==='200'&&$limits['DNS_RECORDS']==='30'&&$limits['CRON_JOBS']==='0','caps');
check(str_starts_with($ctx['props']->v,'v1:'),'binding complete');
$limits['MAIL_ACCOUNTS']='9';$quota='2000';$calls=[];
check(hestia_CreateAccount($p)==='success'&&$quota==='2000'&&$limits['MAIL_ACCOUNTS']==='9'&&!in_array('v-thx-list-user-limits',$calls),'existing untouched');
resetTest();$failure='disk';
check(hestia_CreateAccount($p)!=='success'&&!$domain&&str_starts_with($ctx['props']->v,'provisioning-v1:'),'disk fail pending');
$failure=null;check(hestia_CreateAccount($p)==='success','disk retry'); 
resetTest();$failure='DATABASES';
check(hestia_CreateAccount($p)!=='success'&&$domain&&str_starts_with($ctx['props']->v,'provisioning-v1:'),'limits fail pending');
try{thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));throw new Exception('exposed');}catch(ThxHestiaError $e){}
$failure=null;$calls=[];check(hestia_CreateAccount($p)==='success'&&!in_array('v-add-domain',$calls),'limits retry');
resetTest();$supported=false;check(hestia_CreateAccount($p)==='success'&&$total==='unlimited'&&$limits['MAIL_RATE_LIMIT']==='200','unsupported optional');
resetTest();$limits['BACKUPS']='unlimited';check(hestia_CreateAccount($p)!=='success'&&str_starts_with($ctx['props']->v,'provisioning-v1:'),'unlimited backups fail');
resetTest();$user=['ROLE'=>'user','DATE'=>'2026-12-29','TIME'=>'12:00:00','PACKAGE'=>'default','SUSPENDED'=>'no','CONTACT'=>'user@example.com'];$domain=true;
thxHestiaBind($ctx,$user,true);$calls=[];
check(hestia_CreateAccount($p)==='success'&&$quota==='unlimited'&&!in_array('v-thx-list-user-limits',$calls),'import unaffected');
resetTest();$q=$p;$q['configoption1']='premium';$quota='20000';$total='900';
foreach(['WEB_DOMAINS','WEB_ALIASES','DNS_DOMAINS','DNS_RECORDS','MAIL_DOMAINS','MAIL_ACCOUNTS','DATABASES','CRON_JOBS'] as $key) $limits[$key]='100';
check(hestia_CreateAccount($q)==='success'&&$quota==='20000'&&$limits['MAIL_ACCOUNTS']==='100'&&$total==='900'&&$limits['MAIL_RATE_EFFECTIVE']==='500','finite explicit plan untouched');
resetTest();check(hestia_CreateAccount($q)!=='success'&&!$domain,'unlimited explicit disk refused');
resetTest();$quota='2000';check(hestia_CreateAccount($q)!=='success'&&$domain,'unlimited explicit resource refused');
resetTest();$failure='disk';check(hestia_CreateAccount($p)!=='success','pending original');
$user['PACKAGE']='premium';$failure=null;check(hestia_CreateAccount($q)!=='success'&&!$domain,'pending package switch blocked');
echo "11 cenários fake API OK\n";
