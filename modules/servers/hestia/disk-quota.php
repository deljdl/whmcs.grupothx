<?php
if (!defined('WHMCS')) {http_response_code(404);exit;}
// Hestia native disk quota differs from cPanel; only the narrow THX bridge may mutate it.
function thxHestiaQuotaBase(array $q): ?int
{
    $v=$q['BASE_QUOTA_MB']??null;
    if ($v==='unlimited') return null;
    if (!is_string($v)||!preg_match('/^[1-9][0-9]{0,8}$/D',$v)||(int)$v%1000!==0) throw new ThxHestiaError('Cota base do pacote deve ser expressa em múltiplos de 1000 MB (GB inteiros).');
    return intdiv((int)$v,1000);
}
function thxHestiaQuotaRead(#[\SensitiveParameter] array $ctx): array
{
    $owner=thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
    if (($owner['SUSPENDED']??null)!=='no') throw new ThxHestiaError('Conta suspensa.');
    $q=thxHestiaRead($ctx,'v-thx-list-user-disk-quota',[$ctx['username'],'json'],$ctx['username']);
    if (!$q || ($q['ENFORCED']??null)!=='yes'
        || ($q['PACKAGE']??null)!==($owner['PACKAGE']??null) || ($q['DATE']??null)!==($owner['DATE']??null)
        || ($q['TIME']??null)!==($owner['TIME']??null) || ($q['DISK_QUOTA']??null)!==($owner['DISK_QUOTA']??null)) {
        throw new ThxHestiaError('A cota real do Hestia não foi confirmada.');
    }
    foreach(['USED_KIB','SOFT_KIB','HARD_KIB','U_DISK'] as $k) {
        if (!is_string($q[$k]??null)||!preg_match('/^[0-9]{1,14}$/D',$q[$k])) throw new ThxHestiaError('Dados de cota inválidos.');
    }
    $mb=$q['DISK_QUOTA'];
    if ($mb!=='unlimited' && (!is_string($mb)||!preg_match('/^[1-9][0-9]{0,8}$/D',$mb))) throw new ThxHestiaError('Limite Hestia inválido.');
    $expected=$mb==='unlimited'?0:(int)$mb*1024;
    if ((int)$q['SOFT_KIB']!==$expected || (int)$q['HARD_KIB']!==$expected) throw new ThxHestiaError('Limite do kernel diverge da cota configurada.');
    return array_intersect_key($q,array_flip(['PACKAGE','DATE','TIME','DISK_QUOTA','BASE_QUOTA_MB','U_DISK','USED_KIB','SOFT_KIB','HARD_KIB','ENFORCED','INDIVIDUAL_BASE_SUPPORTED']));
}
function thxHestiaQuotaSet(#[\SensitiveParameter] array $ctx,array $before,string $target): array
{
    if ($target!=='unlimited'&&!preg_match('/^[1-9][0-9]{0,8}$/D',$target)) throw new ThxHestiaError('Cota de destino inválida.');
    $current=thxHestiaQuotaRead($ctx);
    foreach(['PACKAGE','DATE','TIME','DISK_QUOTA','BASE_QUOTA_MB','HARD_KIB','SOFT_KIB'] as $k) {
        if (($current[$k]??null)!==($before[$k]??null)) throw new ThxHestiaError('Cota alterada desde a consulta; atualize a página.');
    }
    if ($target===$current['DISK_QUOTA']) return $current;
    $r=thxHestiaTransport($ctx,'v-thx-change-user-disk-quota',[$ctx['username'],$current['DISK_QUOTA'],$target,$current['DATE'],$current['TIME']],false);
    if ($r['code']!==0) throw new ThxHestiaError('A cota não foi confirmada pelo Hestia. Confira a situação antes de repetir.');
    $after=thxHestiaQuotaRead($ctx);
    if ($after['DISK_QUOTA']!==$target || $after['PACKAGE']!==$current['PACKAGE']) {
        throw new ThxHestiaError('Cota não confirmada ou pacote alterado; conciliação necessária.');
    }
    return $after;
}
function thxHestiaQuotaSummary(array $q,array $user): array
{
    if ($q['DISK_QUOTA']==='unlimited') throw new ThxHestiaError('Configure o espaço base primeiro.');
    $limit=(int)$q['DISK_QUOTA'];
    $used=max((int)$q['U_DISK'], (int)ceil((int)$q['USED_KIB']/1024));
    return ['success'=>true,'diskused_mb'=>$used,'disklimit_mb'=>$limit,'diskused_gb'=>$used/1000,
        'disklimit_gb'=>$limit/1000,'percentual'=>round($used*100/$limit,1),
        'dados'=>['maxpop'=>$user['MAIL_ACCOUNTS']??0]];
}
