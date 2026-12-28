<?php
if (!defined('WHMCS')) {http_response_code(404);exit;}
require_once __DIR__.'/admin-service.php';
require_once __DIR__.'/disk-quota.php';
require_once __DIR__.'/admin-disk.php';

function thxHestiaDiskHistoryPath(int $id): string
{
    $path=getDiskHistoryFile($id);
    $dir=dirname($path);
    if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new ThxHestiaError('Histórico de espaço indisponível.');
    clearstatcache(true,$dir);
    if (is_link($dir)||!is_dir($dir)||(fileperms($dir)&0022)!==0||is_link($path)||is_link($path.'.pending')) {
        throw new ThxHestiaError('Diretório de histórico inseguro; revisão necessária.');
    }
    return $path;
}
function thxHestiaDiskWrite(string $path,array $data): void
{
    if (is_link($path)) throw new ThxHestiaError('Arquivo do histórico inseguro.');
    $tmp=tempnam(dirname($path),'.quota-');
    if ($tmp===false) throw new ThxHestiaError('Falha ao preparar histórico.');
    try{
        $json=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if (!chmod($tmp,0600)||file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)||!rename($tmp,$path)) throw new ThxHestiaError('Falha ao gravar histórico.');
    }finally{if(is_file($tmp))@unlink($tmp);}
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
        $base=thxHestiaQuotaBase($q);
        if ($base===null) throw new ThxHestiaError('Configure um pacote Hestia com quota base finita.');
        if (!is_string($post['expected_mb']??null)||$post['expected_mb']!==$q['DISK_QUOTA']) throw new ThxHestiaError('A cota foi alterada. Reabra o módulo.');
        $path=thxHestiaDiskHistoryPath($id);
        if (file_exists($path.'.pending')) throw new ThxHestiaError('Conciliação pendente; nenhuma alteração executada.');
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

function thxHestiaDiskInitialPage(int $id,array $q,int $base): void
{
    if(!is_string($_SESSION['thx_hestia_disk_csrf'][$id]??null))$_SESSION['thx_hestia_disk_csrf'][$id]=bin2hex(random_bytes(32));
    $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $current=$q['DISK_QUOTA']==='unlimited'?'Ilimitado':number_format((int)$q['DISK_QUOTA']/1000,2,',','.').' GB';
    ?>
    <div id="thxHestiaDiskInit" data-token="<?=$esc($_SESSION['thx_hestia_disk_csrf'][$id])?>" data-expected="<?=$esc($q['DISK_QUOTA'])?>">
      <div class="alert alert-info">Pacote <?=$esc($q['PACKAGE'])?>: <?=$base?> GB de base. Cota atual: <?=$esc($current)?>. A inicialização aplica somente o limite do plano, sem cobrança adicional.</div>
      <button type="button" class="btn btn-success" id="thxInitQuota">Aplicar cota base</button>
      <div id="thxInitQuotaResult" role="status"></div>
    </div>
    <script>
    (function($){
      var root=$("#thxHestiaDiskInit"),btn=root.find("#thxInitQuota"),msg=root.find("#thxInitQuotaResult");
      btn.on("click",function(){
        if(!btn.data("confirm")){btn.data("confirm",true).text("Confirma?");return;}
        btn.prop("disabled",true);
        $.ajax({url:"update-disk-quota-core.php",type:"POST",dataType:"json",data:{id:<?=$id?>,action:"initialize",csrf:root.attr("data-token"),expected_mb:root.attr("data-expected")}})
        .done(function(r){msg.attr("class","alert alert-"+(r.success?"success":"danger")).text(r.message||"Operação não confirmada.");if(!r.success)btn.prop("disabled",false).data("confirm",false).text("Aplicar cota base");})
        .fail(function(){msg.attr("class","alert alert-danger").text("Resultado incerto. Reabra o módulo e confira antes de repetir.");});
      });
    })(jQuery);
    </script>
    <?php
}
