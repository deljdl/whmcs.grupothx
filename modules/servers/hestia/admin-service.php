<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }
require_once __DIR__.'/hestia.php';
require_once __DIR__.'/mail-credentials.php';

function thxHestiaAdminServiceContext(int $id): array
{
    $db = \WHMCS\Database\Capsule::class;
    $h = $db::table('tblhosting')->where('id',$id)->first(['id','server','packageid','username','domain','domainstatus']);
    if (!$h || $h->domainstatus !== 'Active') throw new ThxHestiaError('Serviço de hospedagem não ativo.');
    $p = $db::table('tblproducts')->where('id',$h->packageid)->first(['id','type','servertype']);
    $s = $db::table('tblservers')->where('id',$h->server)->first(['id','type','hostname','ipaddress','port','secure','username','accesshash']);
    if (!$p || !$s || $p->servertype !== 'hestia' || $s->type !== 'hestia') {
        throw new ThxHestiaError('Este serviço não está atribuído a HestiaCP.');
    }
    $ctx = thxHestiaContext([
        'serviceid'=>$id, 'serverid'=>(int)$s->id, 'pid'=>(int)$p->id, 'server'=>true,
        'producttype'=>$p->type, 'username'=>$h->username, 'domain'=>$h->domain,
        'serverhostname'=>$s->hostname, 'serverip'=>$s->ipaddress, 'serverport'=>$s->port,
        'serversecure'=>$s->secure, 'serverusername'=>$s->username,
        'serveraccesshash'=>decryptPassword($s->accesshash), 'model'=>\WHMCS\Service\Service::find($id)
    ]);
    $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
    if (($row['SUSPENDED'] ?? null) !== 'no') throw new ThxHestiaError('Conta de hospedagem suspensa ou estado não confirmado.');
    $ctx['remote_user']=$row;
    return $ctx;
}

function thxHestiaAdminLocked(#[\SensitiveParameter] array $ctx, callable $op)
{
    return (new ThxHestiaMailVault($ctx))->locked($op);
}
