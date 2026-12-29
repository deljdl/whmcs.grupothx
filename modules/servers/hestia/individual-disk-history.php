<?php
if (!defined('WHMCS')) {http_response_code(404);exit;}
function thxHestiaDiskHistoryPath(int $id): string
{
    if ($id<1 || !defined('DISK_DIR_HISTORY') || !is_string(DISK_DIR_HISTORY) || DISK_DIR_HISTORY==='') {
        throw new ThxHestiaError('Diretório de histórico indisponível.');
    }
    $path=DISK_DIR_HISTORY.$id.'.json';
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

// Establish the contracted baseline from verified finite quota. No quota,
// invoice, recurring amount or product modification is performed here.
function thxHestiaDiskSeedIndividual(int $id,array $ctx,array $q,string $operator,bool $provisioning=false): float
{
    $stamp=thxHestiaBinding($ctx);
    $mb=$q['DISK_QUOTA']??null;
    if ($id!==$ctx['serviceid'] || !is_string($stamp) || $stamp!==($q['DATE']??'').'T'.($q['TIME']??'')
        || ($q['BASE_QUOTA_MB']??null)!=='unlimited'||($q['ENFORCED']??null)!=='yes'
        || ($q['INDIVIDUAL_BASE_SUPPORTED']??null)!=='yes'
        || !is_string($mb)||!preg_match('/^[1-9][0-9]{0,7}$/D',$mb)||(int)$mb%1000!==0
        || ($q['SOFT_KIB']??null)!==(string)((int)$mb*1024)||($q['HARD_KIB']??null)!==(string)((int)$mb*1024)) {
        throw new ThxHestiaError('Cota existente ou vínculo não confirmado.');
    }
    $gb=intdiv((int)$mb,1000);
    $db=\WHMCS\Database\Capsule::class;
    return $db::connection()->transaction(function() use($id,$ctx,$q,$stamp,$gb,$operator,$provisioning,$db){
        $svc=$db::table('tblhosting')->where('id',$id)->lockForUpdate()->first();
        $states=$provisioning?['Pending','Active']:['Active'];
        if(!$svc||(int)$svc->server!==$ctx['serverid']||(int)$svc->packageid!==$ctx['pid']
            ||$svc->username!==$ctx['username']||strtolower($svc->domain)!==$ctx['domain']||!in_array($svc->domainstatus,$states,true)
            ||!is_numeric($svc->amount)||(float)$svc->amount<0||!is_finite((float)$svc->amount)
            ||thxHestiaBinding($ctx)!==$stamp) throw new ThxHestiaError('Serviço alterado desde a consulta.');
        $product=$db::table('tblproducts')->where('id',$svc->packageid)->first();
        if(!$product||$product->servertype!=='hestia')throw new ThxHestiaError('Produto Hestia não encontrado.');
        $path=thxHestiaDiskHistoryPath($id);
        if(file_exists($path)||file_exists($path.'.pending')) throw new ThxHestiaError('Histórico já existente ou pendente; não será substituído.');
        $amount=(float)$svc->amount;$now=date('Y-m-d H:i:s');
        $entry=['id'=>bin2hex(random_bytes(12)),'date'=>$now,'admin'=>$operator,'reason'=>'Snapshot Inicial',
            'plan'=>$product->name,'cpanel_package'=>$q['PACKAGE'],'gb_change'=>0,'gb_before'=>$gb,'gb_after'=>$gb,
            'price_change'=>0,'price_before'=>$amount,'price_after'=>$amount];
        $individual=['gb'=>$gb,'serverid'=>$ctx['serverid'],'username'=>$ctx['username'],'stamp'=>$stamp,'package'=>$q['PACKAGE']];
        thxHestiaDiskWrite($path,['serviceid'=>$id,'plan'=>$product->name,'cpanel_package'=>$q['PACKAGE'],
            'created'=>$now,'updated'=>$now,'hestia_individual_base'=>$individual,'history'=>[$entry]]);
        return $amount;
    });
}
