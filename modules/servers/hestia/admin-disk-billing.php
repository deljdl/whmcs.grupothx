<?php
if (!defined('WHMCS')) {http_response_code(404);exit;}
require_once __DIR__.'/admin-service.php';
require_once __DIR__.'/disk-quota.php';
require_once __DIR__.'/admin-disk.php';

require_once __DIR__.'/individual-disk-history.php';

// Individual base is owned by the WHMCS service, not by the shared native package.
function thxHestiaDiskBase(int $id,array $ctx,array $q): ?int
{
    $base=thxHestiaQuotaBase($q);
    if ($base!==null) return $base;
    if (($q['INDIVIDUAL_BASE_SUPPORTED']??null)!=='yes') throw new ThxHestiaError('Atualize o Monitor do servidor antes de definir a cota individual.');
    $path=thxHestiaDiskHistoryPath($id);
    if (file_exists($path.'.pending')) throw new ThxHestiaError('Inicialização pendente de conciliação. Não repita.');
    if (!is_file($path)) return null;
    if (filesize($path)>4*1024*1024) throw new ThxHestiaError('Histórico de espaço necessita revisão.');
    $history=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    $individual=$history['hestia_individual_base']??null;
    $stamp=thxHestiaBinding($ctx);
    if (!is_array($individual)||!is_string($stamp)||($individual['stamp']??null)!==$stamp
        || ($individual['serverid']??null)!==$ctx['serverid']||($individual['username']??null)!==$ctx['username']
        || ($individual['package']??null)!==$q['PACKAGE']|| !is_int($individual['gb']??null)
        || $individual['gb']<1||$individual['gb']>99999
        || (int)($history['serviceid']??0)!==$id) {
        throw new ThxHestiaError('Histórico anterior ou vínculo divergente. Concilie antes de definir a cota inicial.');
    }
    return $individual['gb'];
}

function thxHestiaDiskHistory(int $id,object $servico,object $produto,object $admin,array $q,int $base): array
{
    $path=thxHestiaDiskHistoryPath($id);
    if (file_exists($path.'.pending')) throw new ThxHestiaError('Operação anterior pendente de conciliação. Não altere a cobrança novamente.');
    $amount=(float)$servico->amount;
    if (!is_file($path)){
        if ($q['DISK_QUOTA']!==(string)($base*1000)) throw new ThxHestiaError('Cota inicial diferente da base. Inicialize antes de faturar.');
        $now=date('Y-m-d H:i:s');
        $history=['serviceid'=>$id,'plan'=>$produto->name,'cpanel_package'=>$q['PACKAGE'],'created'=>$now,'updated'=>$now,
            'history'=>[['id'=>bin2hex(random_bytes(12)),'date'=>$now,'admin'=>$admin->username,'reason'=>'Snapshot Inicial',
             'plan'=>$produto->name,'cpanel_package'=>$q['PACKAGE'],'gb_change'=>0,'gb_before'=>$base,'gb_after'=>$base,
             'price_change'=>0,'price_before'=>$amount,'price_after'=>$amount]]];
        thxHestiaDiskWrite($path,$history);
    }else{
        if (filesize($path)>4*1024*1024) throw new ThxHestiaError('Histórico de espaço necessita revisão.');
        $history=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    }
    if (!is_array($history)|| (int)($history['serviceid']??0)!==$id || empty($history['history']) || !is_array($history['history'])) {
        throw new ThxHestiaError('Histórico de espaço inválido.');
    }
    $last=end($history['history']);$first=reset($history['history']);
    if (!is_array($last)||!is_array($first)|| (int)($first['gb_after']??0)!==$base
        || ($last['cpanel_package']??null)!==$q['PACKAGE'] || !is_numeric($last['price_after']??null)
        || !is_numeric($first['price_after']??null) || !is_numeric($last['gb_after']??null)
        || (string)((int)$last['gb_after']*1000)!==$q['DISK_QUOTA']
        || abs((float)$last['price_after']-$amount)>0.005) {
        throw new ThxHestiaError('Pacote, quota ou valor diverge do histórico. Concilie antes de alterar a cobrança.');
    }
    return $history;
}
function thxHestiaDiskInitializeIndividual(int $id,object $admin,array $post,array $ctx,array $q,string $path): array
{
    if (file_exists($path)||file_exists($path.'.pending')||$q['DISK_QUOTA']!=='unlimited'||thxHestiaQuotaBase($q)!==null||($q['INDIVIDUAL_BASE_SUPPORTED']??null)!=='yes') {
        throw new ThxHestiaError('Cota já definida ou histórico existente. Reabra o módulo.');
    }
    $gb=filter_var($post['gb']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99999]]);
    if($gb===false||$gb*1000*1024<max((int)$q['USED_KIB'],(int)$q['U_DISK']*1024)) {
        throw new ThxHestiaError('Informe uma cota em GB inteiros maior ou igual ao espaço ocupado.');
    }
    $stamp=thxHestiaBinding($ctx);
    if(!is_string($stamp))throw new ThxHestiaError('Vínculo de propriedade não confirmado.');
    $db=\WHMCS\Database\Capsule::class;
    $pending=false;
    try{
        $amount=$db::connection()->transaction(function()use($id,$admin,$ctx,$q,$path,$gb,$stamp,$db,&$pending){
            $svc=$db::table('tblhosting')->where('id',$id)->lockForUpdate()->first();
            if(!$svc||(int)$svc->server!==$ctx['serverid']||(int)$svc->packageid!==$ctx['pid']||$svc->username!==$ctx['username']||$svc->domainstatus!=='Active')throw new ThxHestiaError('Serviço alterado desde a consulta.');
            $product=$db::table('tblproducts')->where('id',$svc->packageid)->first();
            if(!$product||$product->servertype!=='hestia')throw new ThxHestiaError('Produto Hestia não encontrado.');
            $amount=(float)$svc->amount;
            $now=date('Y-m-d H:i:s');
            $entry=['id'=>bin2hex(random_bytes(12)),'date'=>$now,'admin'=>$admin->username,'reason'=>'Snapshot Inicial',
                'plan'=>$product->name,'cpanel_package'=>$q['PACKAGE'],'gb_change'=>0,'gb_before'=>$gb,'gb_after'=>$gb,
                'price_change'=>0,'price_before'=>$amount,'price_after'=>$amount];
            $individual=['gb'=>$gb,'serverid'=>$ctx['serverid'],'username'=>$ctx['username'],'stamp'=>$stamp,'package'=>$q['PACKAGE']];
            $history=['serviceid'=>$id,'plan'=>$product->name,'cpanel_package'=>$q['PACKAGE'],'created'=>$now,'updated'=>$now,
                'hestia_individual_base'=>$individual,'history'=>[$entry]];
            thxHestiaDiskWrite($path.'.pending',['serviceid'=>$id,'serverid'=>$ctx['serverid'],'binding'=>$stamp,'entry'=>$entry,'initial_history'=>$history]);
            $pending=true;
            $after=thxHestiaQuotaSet($ctx,$q,(string)($gb*1000));
            if($after['BASE_QUOTA_MB']!==$q['BASE_QUOTA_MB'])throw new ThxHestiaError('Pacote alterado durante a inicialização.');
            thxHestiaDiskWrite($path,$history);
            // No WHMCS price update: this is the already contracted allowance.
            return $amount;
        });
        if(!unlink($path.'.pending'))throw new ThxHestiaError('Cota aplicada; registro pendente requer revisão.');
        return ['success'=>true,'amount'=>$amount,'message'=>'Cota inicial aplicada sem alterar a cobrança. Reabra o módulo.'];
    }catch(Throwable $e){
        if(!$pending)throw $e;
        throw new ThxHestiaError('Inicialização pendente de conciliação. Nenhuma cobrança alterada; não repita.');
    }
}

function thxHestiaDiskMonths(string $cycle): int
{
    $months=['Monthly'=>1,'Quarterly'=>3,'Semi-Annually'=>6,'Annually'=>12,'Biennially'=>24,'Triennially'=>36];
    if (!isset($months[$cycle])) throw new ThxHestiaError('Periodicidade não suportada para cobrança recorrente.');
    return $months[$cycle];
}
function thxHestiaDiskPrice(float $current,float $minimum,int $delta,int $months): float
{
    if (!defined('DISK_GB_PRICE')||!is_numeric(DISK_GB_PRICE)||DISK_GB_PRICE<0) throw new ThxHestiaError('Tarifa de GB inválida.');
    return round(max($minimum,$current+$delta*(float)DISK_GB_PRICE*$months),2);
}
function thxHestiaDiskPost(int $id,object $admin,array $post): array
{
    $token=$_SESSION['thx_hestia_disk_csrf'][$id]??null;
    if (!is_string($token)||!is_string($post['csrf']??null)||!hash_equals($token,$post['csrf'])) throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
    $first=thxHestiaAdminServiceContext($id);
    return thxHestiaAdminLocked($first,function()use($id,$admin,$post){
        $ctx=thxHestiaAdminServiceContext($id);
        $q=thxHestiaQuotaRead($ctx);
        $base=thxHestiaDiskBase($id,$ctx,$q);
        if (!is_string($post['expected_mb']??null)||$post['expected_mb']!==$q['DISK_QUOTA']) throw new ThxHestiaError('A cota foi alterada. Reabra o módulo.');
        $path=thxHestiaDiskHistoryPath($id);
        if (file_exists($path.'.pending')) throw new ThxHestiaError('Conciliação pendente; nenhuma alteração executada.');
        if (($post['action']??'')==='adopt_individual') {
            if ($base!==null||$q['DISK_QUOTA']==='unlimited') throw new ThxHestiaError('Cota existente não é elegível.');
            $amount=thxHestiaDiskSeedIndividual($id,$ctx,$q,$admin->username);
            return ['success'=>true,'amount'=>$amount,'message'=>'Cota contratada registrada sem alterar a cobrança. Reabra o módulo.'];
        }
        if (($post['action']??'')==='initialize_individual') {
            return thxHestiaDiskInitializeIndividual($id,$admin,$post,$ctx,$q,$path);
        }
        if ($base===null) throw new ThxHestiaError('Defina primeiro a cota inicial desta conta.');
        $db=\WHMCS\Database\Capsule::class;
        $connection=$db::connection();
        $now=date('Y-m-d H:i:s');
        // New accounts created from a finite package already have the base;
        // this explicit action reconciles an existing, never-billed lab account.
        if (($post['action']??'')==='initialize'){
            if(file_exists($path))throw new ThxHestiaError('Histórico existente: não reinicialize a cota.');
            $after=thxHestiaQuotaSet($ctx,$q,(string)($base*1000));
            $svc=$db::table('tblhosting')->where('id',$id)->first();
            $product=$svc?$db::table('tblproducts')->where('id',$svc->packageid)->first():null;
            if(!$svc||!$product)throw new ThxHestiaError('Cota aplicada; serviço não encontrado para o histórico. Reabra.');
            thxHestiaDiskHistory($id,$svc,$product,$admin,$after,$base);
            return ['success'=>true,'amount'=>(float)$svc->amount,'message'=>'Cota base aplicada sem alterar a cobrança. Reabra o módulo.'];
        }
        $gb=filter_var($post['gb']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$base,'max_range'=>99999]]);
        if($gb===false||$q['DISK_QUOTA']==='unlimited'||(int)$q['DISK_QUOTA']%1000!==0)throw new ThxHestiaError('Cota inválida ou ainda não inicializada.');
        $oldGb=intdiv((int)$q['DISK_QUOTA'],1000);
        if($gb===$oldGb)throw new ThxHestiaError('Nenhuma alteração de espaço solicitada.');
        if($gb*1000*1024<max((int)$q['USED_KIB'],(int)$q['U_DISK']*1024))throw new ThxHestiaError('O espaço utilizado excede a nova cota.');
        $remoteChanged=false;$journalWritten=false;$historyChanged=false;$previousHistory=null;
        try{
            $amount=$connection->transaction(function()use($db,$id,$admin,$post,$ctx,$q,$base,$gb,$oldGb,$path,$now,&$remoteChanged,&$journalWritten,&$historyChanged,&$previousHistory){
                $svc=$db::table('tblhosting')->where('id',$id)->lockForUpdate()->first();
                if(!$svc||(int)$svc->server!==$ctx['serverid']||(int)$svc->packageid!==$ctx['pid']||$svc->username!==$ctx['username']||$svc->domainstatus!=='Active')throw new ThxHestiaError('Serviço alterado desde a consulta.');
                $product=$db::table('tblproducts')->where('id',$svc->packageid)->first();
                if(!$product||$product->servertype!=='hestia')throw new ThxHestiaError('Produto Hestia não encontrado.');
                $history=thxHestiaDiskHistory($id,$svc,$product,$admin,$q,$base);
                $previousHistory=$history;
                $before=(float)$svc->amount;
                $expectedPrice=$post['expected_price']??null;
                if(!is_string($expectedPrice)||!is_numeric($expectedPrice)||abs((float)$expectedPrice-$before)>0.005)throw new ThxHestiaError('O valor do serviço mudou. Reabra o módulo.');
                $min=(float)$history['history'][0]['price_after'];
                $amount=thxHestiaDiskPrice($before,$min,$gb-$oldGb,thxHestiaDiskMonths($svc->billingcycle));
                $entry=['id'=>bin2hex(random_bytes(12)),'date'=>$now,'admin'=>$admin->username,'reason'=>$gb>$oldGb?'Upgrade':'Downgrade','plan'=>$product->name,
                    'cpanel_package'=>$q['PACKAGE'],'gb_change'=>$gb-$oldGb,'gb_before'=>$oldGb,'gb_after'=>$gb,
                    'price_change'=>round($amount-$before,2),'price_before'=>$before,'price_after'=>$amount];
                thxHestiaDiskWrite($path.'.pending',['serviceid'=>$id,'serverid'=>$ctx['serverid'],'binding'=>thxHestiaBinding($ctx),'entry'=>$entry]);
                $journalWritten=true;
                $after=thxHestiaQuotaSet($ctx,$q,(string)($gb*1000));
                $remoteChanged=true;
                if($after['BASE_QUOTA_MB']!==$q['BASE_QUOTA_MB'])throw new ThxHestiaError('Pacote base alterado durante a operação.');
                $history['updated']=$now;$history['history'][]=$entry;
                thxHestiaDiskWrite($path,$history);$historyChanged=true;
                if(abs($amount-$before)>0.005&&$db::table('tblhosting')->where('id',$id)->where('amount',$svc->amount)->update(['amount'=>$amount])!==1)throw new ThxHestiaError('Valor no WHMCS não confirmado.');
                return $amount;
            });
            if(!unlink($path.'.pending'))throw new ThxHestiaError('Cota e valor confirmados; registro pendente requer revisão.');
            return ['success'=>true,'amount'=>$amount,'message'=>'Quota e valor recorrente atualizados.'];
        }catch(Throwable $e){
            if($journalWritten){
                // If the row may have committed, or the API result is uncertain,
                // keep a durable pending record and do not guess or charge twice.
                try{
                    $svc=$db::table('tblhosting')->where('id',$id)->first();
                    $last=$previousHistory?end($previousHistory['history']):null;
                    $actual=thxHestiaQuotaRead($ctx);
                    if($svc&&$last&&abs((float)$svc->amount-(float)$last['price_after'])<0.005){
                        if($actual['DISK_QUOTA']===(string)($gb*1000))$actual=thxHestiaQuotaSet($ctx,$actual,$q['DISK_QUOTA']);
                        if($actual['DISK_QUOTA']===$q['DISK_QUOTA']){
                            if($historyChanged)thxHestiaDiskWrite($path,$previousHistory);
                            if(!unlink($path.'.pending'))throw new RuntimeException('pending');
                            throw new ThxHestiaError('Não foi possível aplicar a alteração. Cota e cobrança anteriores preservadas.');
                        }
                    }
                }catch(ThxHestiaError $reverted){if($reverted->getMessage()==='Não foi possível aplicar a alteração. Cota e cobrança anteriores preservadas.')throw $reverted;}catch(Throwable $ignored){}
                throw new ThxHestiaError('Resultado incerto; registro pendente salvo para conciliação. Não repita nem fature novamente.');
            }
            throw $e;
        }
    });
}

function thxHestiaDiskInitialPage(int $id,array $q,?int $base): void
{
    if(!is_string($_SESSION['thx_hestia_disk_csrf'][$id]??null))$_SESSION['thx_hestia_disk_csrf'][$id]=bin2hex(random_bytes(32));
    $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $current=$q['DISK_QUOTA']==='unlimited'?'Ilimitado':number_format((int)$q['DISK_QUOTA']/1000,2,',','.').' GB';
    $adopt=$base===null && $q['DISK_QUOTA']!=='unlimited';
    if($adopt && ((int)$q['DISK_QUOTA']%1000!==0)) {
        echo '<div class="alert alert-warning">Defina uma cota em GB inteiros antes de registrar a base contratada.</div>';return;
    }
    $label=$adopt?'Registrar cota atual':'Aplicar cota base';
    $action=$adopt?'adopt_individual':($base===null?'initialize_individual':'initialize');
    ?>
    <div id="thxHestiaDiskInit" data-token="<?=$esc($_SESSION['thx_hestia_disk_csrf'][$id])?>" data-expected="<?=$esc($q['DISK_QUOTA'])?>" data-action="<?=$esc($action)?>" data-label="<?=$esc($label)?>">
      <?php if($adopt): ?>
      <div class="alert alert-info">Cota atual confirmada no servidor: <strong><?=$esc($current)?></strong>. Registre-a como espaço contratado para esta conta, mantendo o valor recorrente atual. Nenhum limite ou preço será alterado.</div>
      <?php elseif($base===null): ?>
      <div class="alert alert-info">Defina o espaço contratado para esta conta. O pacote compartilhado permanece ilimitado e o valor recorrente não muda. Esta será a base para os próximos upgrades.</div>
      <div class="form-group"><label for="thxInitialGb">Cota inicial (GB)</label><input type="number" min="<?=max(1,(int)ceil(max((int)$q['USED_KIB'],(int)$q['U_DISK']*1024)/1024000))?>" max="99999" step="1" class="form-control" id="thxInitialGb" style="max-width:180px" required></div>
      <?php else: ?>
      <div class="alert alert-info">Pacote <?=$esc($q['PACKAGE'])?>: <?=$base?> GB de base. Cota atual: <?=$esc($current)?>. A inicialização aplica somente o limite do plano, sem cobrança adicional.</div>
      <?php endif; ?>
      <button type="button" class="btn btn-success" id="thxInitQuota"><?=$esc($label)?></button>
      <div id="thxInitQuotaResult" role="status"></div>
    </div>
    <script>
    (function($){
      var root=$("#thxHestiaDiskInit"),btn=root.find("#thxInitQuota"),msg=root.find("#thxInitQuotaResult");
      root.find("#thxInitialGb").on("input",function(){btn.data("confirm",false).text(root.attr("data-label"));});
      btn.on("click",function(){
        var input=root.find("#thxInitialGb");if(input.length&&!input[0].reportValidity())return;
        if(!btn.data("confirm")){btn.data("confirm",true).text("Confirma?");return;}
        btn.prop("disabled",true);
        $.ajax({url:"update-disk-quota-core.php",type:"POST",dataType:"json",data:{id:<?=$id?>,action:root.attr("data-action"),gb:input.length?input.val():null,csrf:root.attr("data-token"),expected_mb:root.attr("data-expected")}})
        .done(function(r){msg.attr("class","alert alert-"+(r.success?"success":"danger")).text(r.message||"Operação não confirmada.");if(!r.success)btn.prop("disabled",false).data("confirm",false).text(root.attr("data-label"));})
        .fail(function(){msg.attr("class","alert alert-danger").text("Resultado incerto. Reabra o módulo e confira antes de repetir.");});
      });
    })(jQuery);
    </script>
    <?php
}
