<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }

// A API do WHMCS fornece uso e limite em MB. Não arredondar antes de comparar.
function nivelAvisoQuotaThx($uso, $limite): int
{
   if (!is_numeric($uso) || !is_numeric($limite) || $uso < 0 || $limite <= 0) {
      return 0;
   }

   $livre = max(0, $limite - $uso);
   if ($livre <= 100 || ($livre <= 1024 && $uso * 100 >= $limite * 99)) {
      return 3;
   }
   if ($livre <= 1024 && $uso * 100 >= $limite * 95) {
      return 2;
   }
   if ($livre < 2048 && $uso * 100 >= $limite * 90) {
      return 1;
   }
   return 0;
}

// Classifica pela atribuição atual do serviço, nunca por métricas legadas.
function thxQuotaAvisoHestiaQuery()
{
    return \WHMCS\Database\Capsule::table('tblhosting as h')
        ->leftJoin('tblproducts as p','p.id','=','h.packageid')
        ->leftJoin('tblservers as s','s.id','=','h.server')
        ->where(function ($q) {
            $q->where('p.servertype','hestia')->orWhere('s.type','hestia');
        });
}

function thxQuotaAvisoHestiaAtivos()
{
    return thxQuotaAvisoHestiaQuery()->where('h.domainstatus','Active')
        ->get(['h.id','h.userid as clientid','h.domainstatus as status']);
}

// false = fluxo cPanel/legado intacto; [] = Hestia sem cota válida, não avisar.
// Memoização apenas dentro da requisição, para email e WhatsApp coincidirem.
function thxQuotaAvisoHestiaDados(int $id): array|false
{
    if ($id <= 0) return [];
    $row = thxQuotaAvisoHestiaQuery()->where('h.id',$id)->first([
        'h.id','h.userid','h.server','h.packageid','h.username','h.domain',
        'h.domainstatus','p.name','p.servertype','s.type as server_type','s.disabled',
    ]);
    if (!$row) return false;
    if ($row->domainstatus !== 'Active' || $row->servertype !== 'hestia'
        || $row->server_type !== 'hestia' || !in_array($row->disabled,[0,'0',false,''],true)) return [];

    static $snapshots = [], $servidoresIndisponiveis = [];
    $key = hash('sha256',serialize((array) $row));
    if (array_key_exists($key,$snapshots)) return $snapshots[$key];
    if (isset($servidoresIndisponiveis[(int) $row->server])) return [];

    try {
        require_once dirname(__DIR__,2).'/modules/servers/hestia/admin-service.php';
        require_once dirname(__DIR__,2).'/modules/servers/hestia/disk-quota.php';
        $ctx = thxHestiaAdminServiceContext($id);
        // Confirma o vínculo, o limite individual e a aplicação real no kernel.
        if ($ctx['serverid'] !== (int) $row->server || $ctx['pid'] !== (int) $row->packageid
            || $ctx['username'] !== $row->username || $ctx['domain'] !== strtolower((string)$row->domain)) {
            return $snapshots[$key] = [];
        }
        $q = thxHestiaQuotaRead($ctx);
        if ($q['DISK_QUOTA'] === 'unlimited') return $snapshots[$key] = [];
        $summary = thxHestiaQuotaSummary($q,$ctx['remote_user']);
        return $snapshots[$key] = [
            'id'=>$id, 'clientid'=>(int)$row->userid, 'status'=>'Active',
            'name'=>(string)$row->name, 'domain'=>$ctx['domain'],
            'diskusage'=>$summary['diskused_mb'], 'disklimit'=>$summary['disklimit_mb'],
        ];
    } catch (Throwable $e) {
        // Não envia aviso com cota desconhecida e não divulga credenciais.
        if (str_contains($e->getMessage(),'Falha de comunicação ou certificado TLS do Hestia')) {
            $servidoresIndisponiveis[(int) $row->server] = true;
        }
        error_log('[quota-check] Cota Hestia não confirmada para o serviço '.$id.'; aviso ignorado.');
        return $snapshots[$key] = [];
    }
}

// Revalida o nível também na requisição de envio. Nada de notificar um
// cliente caso a cota já tenha sido ampliada ou o uso tenha sido reduzido.
function thxQuotaAvisoHestiaParaEnvio(int $id): array|false
{
    $dados = thxQuotaAvisoHestiaDados($id);
    if ($dados === false) return false;
    return $dados && nivelAvisoQuotaThx($dados['diskusage'],$dados['disklimit']) ? $dados : [];
}
