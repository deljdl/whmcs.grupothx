<?php
// Initial restrictions only for a signed, newly created pending account.
// No billing, package writes, or modification of imported/existing services.
if (!defined('WHMCS')) {http_response_code(404);exit;}

function thxHestiaInitialNumber($value,bool $unlimited=false): string
{
    if ($unlimited && $value==='unlimited') return $value;
    if (!is_string($value)||!preg_match('/^(?:0|[1-9][0-9]{0,11})$/D',$value)) {
        throw new ThxHestiaError('Provisionamento pendente: limite Hestia não confirmado.');
    }
    return $value;
}
function thxHestiaInitialIdentity(array $row,?array $read): array
{
    if ($read===null || ($read['PACKAGE']??null)!==($row['PACKAGE']??null)
        || ($read['DATE']??null)!==($row['DATE']??null)||($read['TIME']??null)!==($row['TIME']??null)) {
        throw new ThxHestiaError('Provisionamento pendente: identidade ou pacote não confirmado.');
    }
    return $read;
}
function thxHestiaInitialCap(string $current,int $maximum): string
{
    return $current==='unlimited'?(string)$maximum:(string)min((int)$current,$maximum);
}
function thxHestiaInitialDisk(#[\SensitiveParameter] array $ctx,array $row): array
{
    $read=fn()=>thxHestiaInitialIdentity($row,thxHestiaRead($ctx,'v-thx-list-user-disk-quota',[$ctx['username'],'json'],$ctx['username']));
    try {
        $q=$read();
    } catch (ThxHestiaError $e) {
        // Only hestia_CreateAccount with a signed pending binding calls
        // this function. The bridge verifies empty account, exact identity,
        // unlimited default config and inherited nonzero kernel quota.
        if (($row['PACKAGE']??null)!=='default'||($row['DISK_QUOTA']??null)!=='unlimited') throw $e;
        $r=thxHestiaTransport($ctx,'v-thx-change-user-disk-quota',
            [$ctx['username'],'unlimited','1000',$row['DATE'],$row['TIME'],'initial'],false);
        if ($r['code']!==0) throw new ThxHestiaError('Provisionamento pendente: não conciliou a cota inicial de disco.');
        $q=$read();
    }
    $current=thxHestiaInitialNumber($q['DISK_QUOTA']??null,true);
    $base=thxHestiaInitialNumber($q['BASE_QUOTA_MB']??null,true);
    // Existing finite package floors must not be reduced, or raised by an initial override.
    $cap=max(1000,$base==='unlimited'?0:(int)$base);
    if ($row['PACKAGE']!=='default'&&$current==='unlimited') throw new ThxHestiaError('Provisionamento pendente: pacote explícito com cota ilimitada.');
    $target=$row['PACKAGE']==='default'?thxHestiaInitialCap($current,$cap):$current;
    if ((int)$target===0||($q['ENFORCED']??null)!=='yes'
        || (int)thxHestiaInitialNumber($q['USED_KIB']??null)>(int)$target*1024) {
        throw new ThxHestiaError('Provisionamento pendente: cota de disco não confirmada.');
    }
    if ($current!==$target) {
        $r=thxHestiaTransport($ctx,'v-thx-change-user-disk-quota',[$ctx['username'],$current,$target,$row['DATE'],$row['TIME']],false);
        if ($r['code']!==0) throw new ThxHestiaError('Provisionamento pendente: não aplicou a cota inicial de disco.');
    }
    $q=$read();
    if (($q['DISK_QUOTA']??null)!==$target||($q['ENFORCED']??null)!=='yes'
        || thxHestiaInitialNumber($q['SOFT_KIB']??null)!==(string)((int)$target*1024)
        || thxHestiaInitialNumber($q['HARD_KIB']??null)!==(string)((int)$target*1024)) {
        throw new ThxHestiaError('Provisionamento pendente: cota inicial de disco não confirmada.');
    }
    return $q;
}
function thxHestiaInitialLimits(#[\SensitiveParameter] array $ctx,array $row): void
{
    $read=fn()=>thxHestiaInitialIdentity($row,thxHestiaRead($ctx,'v-thx-list-user-limits',[$ctx['username'],$ctx['domain'],'json'],$ctx['username']));
    $limits=$read();
    $caps=['WEB_DOMAINS'=>1,'WEB_ALIASES'=>1,'DNS_DOMAINS'=>1,'DNS_RECORDS'=>30,
        'MAIL_DOMAINS'=>1,'MAIL_ACCOUNTS'=>1,'DATABASES'=>1,'CRON_JOBS'=>0];
    // Backups remain native/read-only; refuse an unbounded/unverified value.
    thxHestiaInitialNumber($limits['BACKUPS']??null);
    $targets=[];
    foreach ($caps as $key=>$cap) {
        $old=thxHestiaInitialNumber($limits[$key]??null,true);
        if ($row['PACKAGE']!=='default'&&$old==='unlimited') throw new ThxHestiaError('Provisionamento pendente: pacote explícito com limite '.$key.' ilimitado.');
        $target=$row['PACKAGE']==='default'?thxHestiaInitialCap($old,$cap):$old;
        if ((int)$target<(int)thxHestiaInitialNumber($limits['U_'.$key]??null)) {
            throw new ThxHestiaError('Provisionamento pendente: uso inicial acima do limite '.$key.'.');
        }
        $targets[$key]=[$old,$target];
    }
    $effective=thxHestiaInitialNumber($limits['MAIL_RATE_EFFECTIVE']??null);
    if ($row['PACKAGE']==='default'&&(int)$effective>200) {
        if (($limits['MAIL_RATE_SUPPORTED']??null)!=='yes') throw new ThxHestiaError('Provisionamento pendente: limite de envio por caixa não confirmado.');
        $old=$limits['MAIL_RATE_LIMIT']??null;
        if ($old!=='system') thxHestiaInitialNumber($old);
        $targets['MAIL_RATE_LIMIT']=[$old,'200'];
    }
    foreach ($targets as $key=>[$old,$target]) {
        if ($old===$target) continue;
        $r=thxHestiaTransport($ctx,'v-thx-change-user-limit',[$ctx['username'],$ctx['domain'],$key,$old,$target,$row['DATE'],$row['TIME']],false);
        if ($r['code']!==0) throw new ThxHestiaError('Provisionamento pendente: não aplicou '.$key.'.');
    }
    $final=$read();
    thxHestiaInitialNumber($final['BACKUPS']??null);
    foreach ($targets as $key=>[$old,$target]) if (($final[$key]??null)!==$target) {
        throw new ThxHestiaError('Provisionamento pendente: não confirmou '.$key.'.');
    }
    if ((int)thxHestiaInitialNumber($final['MAIL_RATE_EFFECTIVE']??null)>200 && $row['PACKAGE']==='default') {
        throw new ThxHestiaError('Provisionamento pendente: não confirmou limite de envio por caixa.');
    }
    // Older servers may not implement the optional recipient rate bridge.
    // Do not claim to enforce a recipient cap in that case.
    $readTotal=fn()=>thxHestiaRead($ctx,'v-thx-list-domain-smtp-rate',[$ctx['username'],$ctx['domain'],'json'],$ctx['domain']);
    try {$total=$readTotal();}catch(ThxHestiaError $e){$total=null;}
    if (($total['SUPPORTED']??null)==='yes') {
        if (($total['USER']??null)!==$ctx['username']||($total['DATE']??null)!==$row['DATE']||($total['TIME']??null)!==$row['TIME']) {
            throw new ThxHestiaError('Provisionamento pendente: identidade do limite SMTP não confirmada.');
        }
        $old=thxHestiaInitialNumber($total['RATE_LIMIT']??null,true);
        $target=$row['PACKAGE']==='default'||$old==='unlimited'?thxHestiaInitialCap($old,200):$old;
        if ((int)$target===0) throw new ThxHestiaError('Provisionamento pendente: limite SMTP inválido.');
        if ($target!==$old) {
            $r=thxHestiaTransport($ctx,'v-thx-change-domain-smtp-rate',[$ctx['username'],$ctx['domain'],$old,$target,$row['DATE'],$row['TIME']],false);
            if ($r['code']!==0) throw new ThxHestiaError('Provisionamento pendente: não aplicou limite SMTP do domínio.');
        }
        $total=$readTotal();
        if (($total['SUPPORTED']??null)!=='yes'||($total['USER']??null)!==$ctx['username']||($total['DATE']??null)!==$row['DATE']||($total['TIME']??null)!==$row['TIME']||($total['RATE_LIMIT']??null)!==$target) {
            throw new ThxHestiaError('Provisionamento pendente: limite SMTP do domínio não confirmado.');
        }
    } elseif(function_exists('logActivity')) {
        try {logActivity('THX Hestia: limite SMTP total por domínio indisponível para o serviço #'.$ctx['serviceid'].'; limite por caixa confirmado.');}catch(Throwable $ignored){}
    }
}
function thxHestiaFinishProvisioning(#[\SensitiveParameter] array $ctx,array $binding,array $row,array $q): void
{
    thxHestiaOwnershipField($ctx['pid']);
    $fresh=thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx),true);
    if (($fresh['PACKAGE']??null)!==($row['PACKAGE']??null)||($fresh['SUSPENDED']??null)!=='no'
        || ($binding['provisioning']??false)!==true||($binding['package']??null)!==($row['PACKAGE']??null)||thxHestiaBindingState($ctx)!==$binding) {
        throw new ThxHestiaError('Provisionamento pendente: vínculo alterado antes de concluir.');
    }
    $stamp=$binding['stamp'];
    $value='v1:'.$stamp.':'.thxHestiaMac($ctx,$stamp);
    $ctx['props']->save(['THX Hestia ownership v1'=>$value]);
    if ($ctx['props']->get('THX Hestia ownership v1')!==$value) {
        throw new ThxHestiaError('Provisionamento pendente: não confirmou vínculo final no WHMCS.');
    }
    // Administrative history is independent of provisioning success. If
    // storage is unavailable, explicit adoption in the disk UI remains safe.
    if (($q['BASE_QUOTA_MB']??null)==='unlimited'&&($q['PACKAGE']??null)==='default') {
        try {
            if (($fresh['DISK_QUOTA']??null)!==($q['DISK_QUOTA']??null)) throw new ThxHestiaError('Cota alterada durante o provisionamento.');
            require_once __DIR__.'/individual-disk-history.php';
            thxHestiaDiskSeedIndividual($ctx['serviceid'],$ctx,$q,'Provisionamento automático',true);
        } catch(Throwable $e) {
            if(function_exists('logActivity')) {
                try {logActivity('THX Hestia: histórico inicial de espaço pendente de registro no serviço #'.$ctx['serviceid'].'.');}catch(Throwable $ignored){}
            }
        }
    }
}
