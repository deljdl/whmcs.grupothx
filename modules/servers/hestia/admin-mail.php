<?php
// Hestia provider for the existing administrative "Contas de E-mail" modal.
// Do not expose this endpoint or the server access key to customer sessions.
if (!defined('WHMCS')) { http_response_code(404); exit; }

function thxHestiaMailAccountName($v): string
{
    if (!is_string($v) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D',$v)
        || str_contains($v,'..') || str_ends_with($v,'.')) {
        throw new ThxHestiaError('Informe somente o nome válido da caixa postal.');
    }
    return $v;
}

function thxHestiaMailQuota($v): string
{
    if ($v === '0' || $v === 'unlimited') return 'unlimited';
    if (!is_string($v) || !preg_match('/^[1-9][0-9]{0,7}$/D',$v)) {
        throw new ThxHestiaError('Cota inválida. Informe MB ou 0 para ilimitada.');
    }
    return $v;
}

function thxHestiaMailContext(int $id,bool $verifyRemote=true): array
{
    $db = \WHMCS\Database\Capsule::class;
    $h = $db::table('tblhosting')->where('id',$id)->first(['id','server','packageid','username','domain','domainstatus']);
    if (!$h || $h->domainstatus !== 'Active') throw new ThxHestiaError('Serviço de hospedagem não ativo.');
    $p = $db::table('tblproducts')->where('id',$h->packageid)->first(['id','type','servertype']);
    $s = $db::table('tblservers')->where('id',$h->server)->first(['id','type','hostname','ipaddress','port','secure','username','accesshash']);
    if (!$p || !$s || $p->servertype !== 'hestia' || $s->type !== 'hestia') {
        throw new ThxHestiaError('Este serviço não está atribuído a HestiaCP.');
    }
    $model = \WHMCS\Service\Service::find($id);
    $ctx = thxHestiaContext([
        'serviceid'=>$id, 'serverid'=>(int)$s->id, 'pid'=>(int)$p->id, 'server'=>true,
        'producttype'=>$p->type, 'username'=>$h->username, 'domain'=>$h->domain,
        'serverhostname'=>$s->hostname, 'serverip'=>$s->ipaddress, 'serverport'=>$s->port,
        'serversecure'=>$s->secure, 'serverusername'=>$s->username,
        'serveraccesshash'=>decryptPassword($s->accesshash), 'model'=>$model
    ]);
    if (!$verifyRemote) {
        if (thxHestiaBinding($ctx)===null) throw new ThxHestiaError('Vínculo do serviço inválido. Atualize a lista.');
        return $ctx;
    }
    $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
    if (($row['SUSPENDED'] ?? null) !== 'no') throw new ThxHestiaError('Conta de hospedagem suspensa ou estado não confirmado.');
    $mail = thxHestiaDomain($ctx,'v-list-mail-domain');
    if (!$mail || ($mail['SUSPENDED'] ?? null) !== 'no') {
        throw new ThxHestiaError('Domínio de e-mail principal não disponível.');
    }
    $ctx['mail_domain_rate']=is_string($mail['RATE_LIMIT']??null)?$mail['RATE_LIMIT']:'';
    return $ctx;
}

function thxHestiaMailList(#[\SensitiveParameter] array $ctx): array
{
    $r = thxHestiaTransport($ctx,'v-list-mail-accounts',[$ctx['username'],$ctx['domain'],'json'],true);
    if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
    return $r['data'];
}

function thxHestiaMailRead(#[\SensitiveParameter] array $ctx,string $name): array
{
    $r=thxHestiaRead($ctx,'v-list-mail-account',[$ctx['username'],$ctx['domain'],$name,'json'],$name);
    if (!$r || !in_array($r['SUSPENDED'] ?? null,['yes','no'],true)
        || !is_string($r['RATE_LIMIT'] ?? null)
        || !preg_match('/^(?:[0-9]+)?$/D',$r['RATE_LIMIT'])) {
        throw new ThxHestiaError('Estado da caixa postal não confirmado pelo Hestia.');
    }
    return $r;
}

function thxHestiaMailWrite(#[\SensitiveParameter] array $ctx,string $cmd,array $args): void
{
    $r=thxHestiaTransport($ctx,$cmd,array_merge([$ctx['username'],$ctx['domain']],$args),false);
    if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
}


function thxHestiaMailNameFromInput($value,string $domain): string
{
    if (!is_string($value)) throw new ThxHestiaError('Informe uma caixa postal.');
    $v=strtolower(trim($value));
    if (str_contains($v,'@')) {
        $parts=explode('@',$v);
        if (count($parts)!==2 || $parts[1]!==$domain) throw new ThxHestiaError('Domínio diferente do serviço.');
        $v=$parts[0];
    }
    return thxHestiaMailAccountName($v);
}

function thxHestiaMailSaved(#[\SensitiveParameter] array $ctx,string $name,array $row,#[\SensitiveParameter] string $password,string $message): array
{
    try {$ctx['vault']->save($name,$row,$password);}
    catch (Throwable $e) {return ['message'=>$message.' ATENÇÃO: a senha não foi salva no cofre; copie agora.','password'=>$password];}
    return ['message'=>$message,'password'=>$password];
}

function thxHestiaMailTest(#[\SensitiveParameter] array $ctx,string $name,#[\SensitiveParameter] string $password): array
{
    $mail=$name.'@'.$ctx['domain']; $host='mail.'.$ctx['domain'];
    $to='deljdl+test@gmail.com';
    $body="From: ".$mail."\r\nTo: ".$to."\r\nSubject: Teste de envio do suporte THX\r\nDate: ".date(DATE_RFC2822)."\r\n\r\nTeste de envio solicitado pelo administrador.\r\n";
    $stream=fopen('php://temp','w+b');
    if (!$stream) throw new ThxHestiaError('Não foi possível preparar a mensagem de teste.');
    fwrite($stream,$body);rewind($stream);
    $ch=curl_init();
    if ($ch===false) {fclose($stream);throw new ThxHestiaError('Não foi possível abrir a conexão SMTP.');}
    try {
        if (!curl_setopt_array($ch,[CURLOPT_URL=>'smtps://'.$host.':465',CURLOPT_RESOLVE=>[$host.':465:'.$ctx['ip']],
            CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,CURLOPT_CONNECTTIMEOUT=>8,
            CURLOPT_TIMEOUT=>20,CURLOPT_RETURNTRANSFER=>true,CURLOPT_USERNAME=>$mail,CURLOPT_PASSWORD=>$password,
            CURLOPT_MAIL_FROM=>'<'.$mail.'>',CURLOPT_MAIL_RCPT=>['<'.$to.'>'],CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$stream,CURLOPT_INFILESIZE=>strlen($body)])) {
            throw new ThxHestiaError('Não foi possível configurar o cliente SMTP.');
        }
        $protocolOk=defined('CURLOPT_PROTOCOLS_STR') ? curl_setopt($ch,constant('CURLOPT_PROTOCOLS_STR'),'smtps') : curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_SMTPS);
        if (!$protocolOk) throw new ThxHestiaError('O cliente cURL não confirmou suporte a SMTPS.');
        $ok=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if ($ok===false || $code<200 || $code>=300) {
            $errno=curl_errno($ch);
            $cause=match($errno) {
                1=>'protocolo SMTPS indisponível no PHP',
                6=>'não foi possível resolver o servidor',
                7=>'conexão TCP recusada ou bloqueada na porta 465',
                26=>'falha ao ler a mensagem',
                28=>'tempo de conexão ou resposta excedido',
                35=>'falha na negociação TLS',
                51,60=>'certificado TLS não corresponde ao servidor ou não é confiável',
                55,56=>'a conexão foi interrompida durante o envio',
                67=>'autenticação SMTP recusada',
                77=>'certificados CA indisponíveis no servidor WHMCS',
                default=>'o servidor não confirmou a entrega ao SMTP'
            };
            throw new ThxHestiaError('SMTP não confirmou o envio (SMTP '.$code.', cURL '.$errno.'): '.$cause.'.');
        }
        return ['message'=>'SMTP aceitou o teste para '.$to.'. Confira a caixa de destino.'];
    } finally {curl_close($ch);fclose($stream);}
}

// Fast, local copying only. The remote identity was confirmed while rendering
// this admin-only list; never send all passwords in HTML or store them in session.
function thxHestiaMailCopyIdentity(array $ctx): array
{
    $stamp=thxHestiaBinding($ctx);
    if (!is_string($stamp)) throw new ThxHestiaError('Vínculo do serviço inválido. Atualize a lista.');
    return [$ctx['serviceid'],$ctx['serverid'],$ctx['pid'],$ctx['host'],$ctx['ip'],$ctx['port'],
        $ctx['username'],$ctx['domain'],$stamp];
}
function thxHestiaMailCopyView(array $ctx): array
{
    return ['token'=>bin2hex(random_bytes(24)),'expires'=>time()+900,
        'identity'=>thxHestiaMailCopyIdentity($ctx),'rows'=>[]];
}
function thxHestiaMailStoreCopyView(int $id,array $view): void
{
    $views=$_SESSION['thx_hestia_mail_copy_views']??[];
    if(!is_array($views))$views=[];
    foreach($views as $key=>$old) if(!is_array($old)||($old['expires']??0)<time())unset($views[$key]);
    unset($views[$id]);
    while(count($views)>=10)unset($views[array_key_first($views)]);
    $views[$id]=$view;
    $_SESSION['thx_hestia_mail_copy_views']=$views;
}
function thxHestiaMailLocalCopy(array $ctx,array $post): array
{
    $view=$_SESSION['thx_hestia_mail_copy_views'][$ctx['serviceid']]??null;
    if(!is_array($view)||!is_string($post['view']??null)||!is_string($view['token']??null)
        ||!hash_equals($view['token'],$post['view'])||($view['expires']??0)<time()
        ||($view['identity']??null)!==thxHestiaMailCopyIdentity($ctx)||!is_array($view['rows']??null)) {
        throw new ThxHestiaError('Lista expirada ou serviço alterado. Atualize a lista de e-mails.');
    }
    $single=($post['action']??'')==='copy';
    $names=$single?[$post['account']??null]:($post['accounts']??null);
    if(!is_array($names)||!array_is_list($names)||count($names)<1||count($names)>500) {
        throw new ThxHestiaError('Selecione de 1 a 500 contas da lista.');
    }
    $result=[];$missing=0;$seen=[];
    foreach($names as $name){
        $name=thxHestiaMailNameFromInput($name,$ctx['domain']);
        if(isset($seen[$name]))continue;
        $seen[$name]=true;
        $row=$view['rows'][$name]??null;
        if(!is_array($row))throw new ThxHestiaError('Conta não confirmada nesta lista. Atualize a lista de e-mails.');
        $password=$ctx['vault']->get($name,$row);
        if($password===null){$missing++;continue;}
        $result[]=['account'=>$name,'password'=>$password];
    }
    if($single){
        if(count($result)!==1)throw new ThxHestiaError('Nenhuma senha salva para esta caixa.');
        return ['message'=>'Senha recuperada.','password'=>$result[0]['password']];
    }
    return ['accounts'=>$result,'missing'=>$missing,'message'=>'Senhas recuperadas.'];
}
// Newer Hestia versions can include the relevant account fields in the list.
// If fields are absent, retain the existing per-account verification.
function thxHestiaMailListRow(array $ctx,string $name,array $row): array
{
    if(in_array($row['SUSPENDED']??null,['yes','no'],true)
        &&is_string($row['RATE_LIMIT']??null)&&preg_match('/^(?:[0-9]+)?$/D',$row['RATE_LIMIT'])
        &&is_string($row['DATE']??null)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$row['DATE'])
        &&is_string($row['TIME']??null)&&preg_match('/^\d{2}:\d{2}:\d{2}$/D',$row['TIME'])) return $row;
    return thxHestiaMailRead($ctx,$name);
}

function thxHestiaMailAction(#[\SensitiveParameter] array $ctx,array $post): array
{
    $name=thxHestiaMailNameFromInput($post['account'] ?? null,$ctx['domain']);
    $action=$post['action'] ?? '';
    if (!in_array($action,['create','password','quota','rate','delete','block','unblock','test'],true)) {
        throw new ThxHestiaError('Ação inválida.');
    }
    $list=thxHestiaMailList($ctx);
    if ($action==='create') {
        if (array_key_exists($name,$list)) throw new ThxHestiaError('A caixa postal já existe.');
        $quota=thxHestiaMailQuota($post['quota'] ?? '0');
        $ctx['vault']->check();
        $password='Aa1!'.bin2hex(random_bytes(10));
        thxHestiaMailWrite($ctx,'v-add-mail-account',[$name,$password,$quota]);
        $row=thxHestiaMailRead($ctx,$name);
        if (($row['QUOTA'] ?? null)!==$quota || $row['SUSPENDED']!=='no') throw new ThxHestiaError('Criação não confirmada; confira antes de repetir.');
        return thxHestiaMailSaved($ctx,$name,$row,$password,'Caixa criada.');
    }
    if (!array_key_exists($name,$list)) throw new ThxHestiaError('Caixa postal não localizada.');
    $before=thxHestiaMailRead($ctx,$name);
    if ($action==='test') {
        $password=$ctx['vault']->get($name,$before);
        if ($password===null) throw new ThxHestiaError('Nenhuma senha salva para esta caixa.');
        if ($before['SUSPENDED']!=='no' || $before['RATE_LIMIT']==='0') throw new ThxHestiaError('Envio indisponível para esta caixa.');
        return thxHestiaMailTest($ctx,$name,$password);
    }
    if ($action==='delete') {
        if (($post['confirm'] ?? '') !== $name.'@'.$ctx['domain']) throw new ThxHestiaError('Confirme o endereço para excluir a caixa e suas mensagens.');
        thxHestiaMailWrite($ctx,'v-delete-mail-account',[$name]);
        if (array_key_exists($name,thxHestiaMailList($ctx))) throw new ThxHestiaError('Exclusão não confirmada; confira antes de repetir.');
        $ctx['vault']->forget($name);
        $ctx['vault']->forgetRate($name);
        return ['message'=>'Caixa excluída.'];
    }
    if ($before['SUSPENDED']!=='no') throw new ThxHestiaError('Caixa suspensa no Hestia. Confira antes de modificar.');
    if ($action==='password') {
        $ctx['vault']->check();
        $ctx['vault']->forget($name);
        $password='Aa1!'.bin2hex(random_bytes(10));
        thxHestiaMailWrite($ctx,'v-change-mail-account-password',[$name,$password]);
        $after=thxHestiaMailRead($ctx,$name);
        return thxHestiaMailSaved($ctx,$name,$after,$password,'Senha alterada.');
    }
    if ($action==='quota') {
        $quota=thxHestiaMailQuota($post['quota'] ?? null);
        thxHestiaMailWrite($ctx,'v-change-mail-account-quota',[$name,$quota]);
        if ((thxHestiaMailRead($ctx,$name)['QUOTA'] ?? null)!==$quota) throw new ThxHestiaError('Cota não confirmada; confira antes de repetir.');
        return ['message'=>'Cota alterada.'];
    }
    $rate=$before['RATE_LIMIT'];
    // Native Hestia uses a regular expression for the effective Exim limits
    // file. Refuse ambiguous dotted-account matches before invoking it.
    foreach(array_keys($list) as $other){
        if($other!==$name&&preg_match('/^'.$name.'$/D',(string)$other)===1)
            throw new ThxHestiaError('Nome de caixa possui correspondência ambígua na rotina nativa. Confira ambas as contas antes de alterar.');
    }
    if($action==='rate'){
        $expected=$post['expectedRate']??null;
        $new=$post['rate']??null;
        if(!is_string($expected)||$expected!==$rate)throw new ThxHestiaError('O limite mudou. Atualize a lista antes de salvar.');
        if($rate==='0')throw new ThxHestiaError('Caixa bloqueada para envio. Desbloqueie antes de alterar o limite.');
        if(!is_string($new)||($new!=='system'&&!preg_match('/^[1-9][0-9]{0,5}$/D',$new)))throw new ThxHestiaError('Informe um limite positivo ou use o padrão do domínio.');
        $target=$new==='system'?'':$new;
        if($target===$rate)return ['message'=>'O limite já está configurado.'];
        thxHestiaMailWrite($ctx,'v-change-mail-account-rate-limit',[$name,$new]);
        $after=thxHestiaMailRead($ctx,$name);
        if($after['RATE_LIMIT']!==$target||$after['SUSPENDED']!=='no')throw new ThxHestiaError('Limite não confirmado. Confira antes de repetir.');
        $ctx['vault']->forgetRate($name);
        if(function_exists('logActivity'))try{logActivity('THX Hestia: limite de envio de '.$name.'@'.$ctx['domain'].' alterado para '.$new.' (serviço '.$ctx['serviceid'].')');}catch(Throwable $ignored){}
        return ['message'=>$new==='system'?'Limite padrão do domínio restaurado.':'Limite individual configurado: '.$new.' envios/hora.'];
    }
    if (($action==='block' && $rate==='0') || ($action==='unblock' && $rate!=='0')) {
        return ['message'=>'A caixa já está no estado solicitado. Nenhum aviso reenviado.'];
    }
    // Preserve custom rate policy: a caller must explicitly approve replacing
    // a non-default limit; release restores inherited system/domain rate.
    if ($action==='block' && $rate!=='' && ($post['confirmRate'] ?? '')!==$rate) {
        throw new ThxHestiaError('Há limite individual de '.$rate.' envios/hora. Confirme o bloqueio temporário.');
    }
    // Keep any previous individual limit when blocking, and restore it on
    // unblock instead of silently switching to the default.
    if($action==='block'){
        if($rate!=='')$ctx['vault']->saveRate($name,$before,$rate);
        else $ctx['vault']->forgetRate($name);
        $new='0';
    }else{
        $new=$ctx['vault']->getRate($name,$before)??'system';
    }
    thxHestiaMailWrite($ctx,'v-change-mail-account-rate-limit',[$name,$new]);
    $after=thxHestiaMailRead($ctx,$name);
    if ($after['RATE_LIMIT']!==($new==='system'?'':$new) || $after['SUSPENDED']!=='no') {
        throw new ThxHestiaError('Estado de envio não confirmado. Confira o Hestia antes de repetir.');
    }
    if($action==='unblock')$ctx['vault']->forgetRate($name);
    $msg=$action==='block'?'Envio bloqueado; recebimento e login permanecem ativos.':($new==='system'?'Envio liberado com limite padrão.':'Envio liberado com limite anterior de '.$new.' envios/hora.');
    $msg.=' '.notificarStatusEnvioEmail(['id'=>$ctx['serviceid'],'domain'=>$ctx['domain']],$action==='block'?'bloquear':'desbloquear',$name.'@'.$ctx['domain']);
    return ['message'=>$msg];
}

function thxHestiaAdminMailPage(int $id,object $admin): void
{
    ini_set('display_errors','0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method=$_SERVER['REQUEST_METHOD'] ?? '';
    if ((int)($admin->roleid ?? 0)!==1 || !in_array($method,['GET','POST'],true)) {
        http_response_code(403); echo 'Acesso administrativo necessário.'; return;
    }
    try {
        require_once __DIR__.'/hestia.php';
        require_once __DIR__.'/mail-credentials.php';
        if ($method==='POST') {
            header('Content-Type: application/json; charset=UTF-8');
            $token=$_SESSION['thx_hestia_mail_csrf'] ?? '';
            if (!is_string($token) || $token==='' || !is_string($_POST['csrf'] ?? null) || !hash_equals($token,$_POST['csrf'])) {
                throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
            }
            $copy=in_array($_POST['action']??null,['copy','copy-list'],true);
            $ctx=thxHestiaMailContext($id,!$copy);
            $ctx['vault']=new ThxHestiaMailVault($ctx);
            $out=$ctx['vault']->locked(fn()=>$copy?thxHestiaMailLocalCopy($ctx,$_POST):thxHestiaMailAction($ctx,$_POST));
            echo json_encode(['success'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        $ctx=thxHestiaMailContext($id); $list=thxHestiaMailList($ctx);
        $ctx['vault']=new ThxHestiaMailVault($ctx);
        $copyView=thxHestiaMailCopyView($ctx);
        if (!is_string($_SESSION['thx_hestia_mail_csrf'] ?? null)) $_SESSION['thx_hestia_mail_csrf']=bin2hex(random_bytes(32));
        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $endpoint='automacao-emails-core.php?id='.$id;
        ?>
        <div id="thx-hestia-mail" data-url="<?=$esc($endpoint)?>" data-token="<?=$esc($_SESSION['thx_hestia_mail_csrf'])?>" data-domain="<?=$esc($ctx['domain'])?>" data-copy-view="<?=$esc($copyView['token'])?>">
            <div id="thx-mail-result" role="status" style="white-space:pre-wrap;overflow-wrap:anywhere"></div>
            <div id="thx-mail-whats" style="display:none;margin:10px 0">
                <pre id="thx-mail-whats-text" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-bottom:6px"></pre>
                <button type="button" class="btn btn-success btn-sm" id="thx-mail-copy-result" data-action="copy-result"><i class="fa fa-whatsapp"></i> Copiar WhatsApp</button>
            </div>
            <div id="thx-mail-edit-quota" class="well well-sm" style="display:none">
                <label id="thx-mail-edit-quota-label" for="thx-mail-edit-quota-value">Cota (MB; 0 = ilimitada)</label>
                <input type="number" min="0" step="1" class="form-control input-sm" id="thx-mail-edit-quota-value" style="display:inline-block;width:120px">
                <button type="button" class="btn btn-success btn-sm" data-action="save-quota">Salvar Cota</button>
                <button type="button" class="btn btn-default btn-sm" data-action="cancel-quota">Cancelar</button>
            </div>
            <div id="thx-mail-edit-rate" class="well well-sm" style="display:none">
                <label id="thx-mail-edit-rate-label" for="thx-mail-edit-rate-value">Limite individual de envios por hora</label><br>
                <input type="number" min="1" max="999999" step="1" class="form-control input-sm" id="thx-mail-edit-rate-value" style="display:inline-block;width:120px">
                <label style="font-weight:normal;margin:0 8px"><input type="checkbox" id="thx-mail-edit-rate-inherit"> Usar padrão do domínio</label>
                <button type="button" class="btn btn-success btn-sm" data-action="save-rate">Salvar limite</button>
                <button type="button" class="btn btn-default btn-sm" data-action="cancel-rate">Cancelar</button>
            </div>
            <div id="thx-mail-list">
                <div class="row">
                    <div class="col-md-6"><h4 style="margin-top:0"><?=count($list)?> contas de e-mail <small><?=$esc($ctx['domain'])?> · HestiaCP</small></h4></div>
                    <div class="col-md-6 text-right">
                        <button type="button" class="btn btn-info" data-action="refresh" title="Atualizar Lista"><i class="fa fa-refresh"></i></button>
                        <button type="button" class="btn btn-default" data-action="instructions" title="Copiar Instruções de Configuração"><i class="fa fa-info-circle"></i></button>
                        <button type="button" class="btn btn-default" data-action="list" title="Copiar Lista de E-mails"><i class="fa fa-list"></i></button>
                        <button type="button" class="btn btn-default" data-action="list-passwords" title="Copiar Lista com Senhas"><i class="fa fa-key"></i></button>
                        <button type="button" class="btn btn-success" data-action="show-create" title="Criar Nova Conta de E-mail"><i class="fa fa-plus"></i></button>
                    </div>
                </div>
                <div class="well well-sm" style="margin:15px 0 10px">
                    <b>Ações em massa:</b> (<span id="thx-mail-count">0</span> selecionados)
                    <button type="button" class="btn btn-sm btn-primary" data-action="password-batch">Alterar Senhas</button>
                    <button type="button" class="btn btn-sm btn-danger" data-action="delete-batch">Excluir Selecionados</button>
                </div>
                <input type="search" class="form-control" id="thx-mail-filter" placeholder="Pesquisar e-mail...">
                <div class="table-responsive" style="margin-top:10px">
                    <table class="table table-condensed table-striped">
                        <thead><tr><th width="30"><input type="checkbox" id="thx-mail-select-all"></th><th>E-mail</th><th>Cota</th><th>Uso</th><th>%</th><th>Envios/h</th><th>Envio</th><th width="180"></th></tr></thead>
                        <tbody>
                        <?php foreach ($list as $name=>$row):
                            try {$name=thxHestiaMailAccountName((string)$name);$mail=thxHestiaMailListRow($ctx,$name,is_array($row)?$row:[]);} catch(Throwable $e){$mail=null;}
                            $rate=$mail['RATE_LIMIT'] ?? null; $suspended=$mail['SUSPENDED'] ?? null; $full=$name.'@'.$ctx['domain'];
                            $saved=$mail && $ctx['vault']->has($name,$mail);
                            if($saved)$copyView['rows'][$name]=['DATE'=>$mail['DATE'],'TIME'=>$mail['TIME']];
                            $q=$row['QUOTA'] ?? ''; $used=$row['U_DISK'] ?? '';
                            $pct=is_numeric($q)&& (float)$q>0 && is_numeric($used) ? number_format(100*(float)$used/(float)$q,1,',','.') .'%' : '—';
                        ?>
                            <tr data-email="<?=$esc($full)?>" data-account="<?=$esc($name)?>" data-saved="<?=$saved?'1':'0'?>">
                                <td><input type="checkbox" class="thx-mail-check" value="<?=$esc($name)?>" <?=$mail?'':'disabled'?>></td>
                                <td><?=$esc($full)?></td>
                                <td><?=$esc($q==='unlimited'?'∞':($q===''?'Não confirmado':$q.' MB'))?></td>
                                <td><?=$esc($used===''?'Não confirmado':$used.' MB')?></td>
                                <td><?=$esc($pct)?></td>
                                <td>
                                <?php if($mail&&$suspended==='no'&&$rate!=='0'):
                                    $inherited=$ctx['mail_domain_rate']??'';
                                    $label=$rate!==''?$rate:($inherited!==''?$inherited.' (padrão)':'Padrão');
                                ?>
                                    <button type="button" class="btn btn-default btn-xs" data-account="<?=$esc($name)?>" data-rate="<?=$esc($rate)?>" data-action="rate" title="Alterar limite de envios por hora"><?=$esc($label)?> <i class="fa fa-pencil"></i></button>
                                <?php else: ?><?=$rate==='0'?'Bloqueado':'—'?><?php endif;?>
                                </td>
                                <td><?php if ($mail && $suspended==='no'): ?>
                                    <button type="button" class="btn btn-xs btn-<?=$rate==='0'?'danger':'success'?>" data-account="<?=$esc($name)?>" data-rate="<?=$esc($rate)?>" data-action="<?=$rate==='0'?'unblock':'block'?>" title="<?=$rate==='0'?'Envio bloqueado':'Envio ativo'?>"><i class="fa fa-<?=$rate==='0'?'unlock':'ban'?>"></i> <?=$rate==='0'?'Desbloquear Envio':'Bloquear Envio'?></button>
                                <?php else: ?><?=$suspended==='yes'?'Caixa suspensa':'Não confirmado'?><?php endif; ?></td>
                                <td class="text-right" style="white-space:nowrap">
                                    <?php if ($mail && $suspended==='no'): ?>
                                        <button type="button" class="btn btn-xs btn-primary" data-account="<?=$esc($name)?>" data-action="password" title="Alterar Senha"><i class="fa fa-pencil"></i></button>
                                        <button type="button" class="btn btn-xs btn-default" data-account="<?=$esc($name)?>" data-quota="<?=$esc($q)?>" data-action="quota" title="Alterar Cota"><i class="fa fa-hdd-o"></i></button>
                                    <?php endif; ?>
                                    <?php if ($saved): ?>
                                        <button type="button" class="btn btn-xs btn-success" data-account="<?=$esc($name)?>" data-action="copy-message" title="Copiar dados para enviar ao cliente"><i class="fa fa-whatsapp"></i></button>
                                        <button type="button" class="btn btn-xs btn-default" data-account="<?=$esc($name)?>" data-action="copy-password" title="Copiar apenas a senha"><i class="fa fa-key"></i></button>
                                        <?php if ($suspended==='no' && $rate!=='0'): ?><button type="button" class="btn btn-xs btn-info" data-account="<?=$esc($name)?>" data-action="test" title="Testar envio"><i class="fa fa-paper-plane"></i></button><?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($mail): ?><button type="button" class="btn btn-xs btn-danger" data-account="<?=$esc($name)?>" data-action="delete" title="Excluir E-mail"><i class="fa fa-trash"></i></button><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div id="thx-mail-new-panel" style="display:none" class="panel panel-default">
                <div class="panel-heading">Nova Conta de E-mail</div>
                <div class="panel-body">
                    <div class="form-group"><label>Contas (uma por linha)</label><textarea class="form-control" id="thx-mail-new" rows="8" placeholder="contato&#10;financeiro&#10;suporte@<?=$esc($ctx['domain'])?>"></textarea></div>
                    <div class="form-group"><label>Cota por conta (MB; 0 = ilimitada)</label><input class="form-control" id="thx-mail-quota" type="number" min="0" value="0"></div>
                    <button type="button" class="btn btn-success" data-action="create-batch">Criar Contas</button>
                    <button type="button" class="btn btn-default" data-action="cancel-create">Cancelar</button>
                </div>
            </div>
        </div>
        <?php thxHestiaMailStoreCopyView($id,$copyView); ?>
        <script>
        (function($){
            var $root=$("#thx-hestia-mail"), url=$root.attr("data-url"), domain=$root.attr("data-domain"), busy=false, token=$root.attr("data-token");
            var shortFooter=<?=json_encode(getFooterWhatsApp($ctx['domain']),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
            var headers=<?=json_encode([
                'criado'=>[getHeaderWhatsApp($ctx['domain'],'criado',1),getHeaderWhatsApp($ctx['domain'],'criado',2)],
                'senha'=>[getHeaderWhatsApp($ctx['domain'],'senha',1),getHeaderWhatsApp($ctx['domain'],'senha',2)],
            ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
            function supportFooter(requestChange){
                return "-------------\n\n"+
                    "Para acessar os e-mails @"+domain+" pelo navegador acesse o link https://webmail."+domain+"\n\n"+
                    (requestChange?"Você pode solicitar a alteração das senhas dos e-mails sempre que desejar.":"Você pode alterar as senhas dos e-mails sempre que desejar.")+"\n\n"+
                    "Caso precise configurar e-mails @"+domain+" em gerenciadores de e-mail (*outlook*, *livemail*, *gmail*, *hotmail*, etc) ou em outros dispositivos (*celular*, *ipad*, *iphone*, etc) basta solicitar.\n\n"+
                    "Sempre que precisar que um e-mail seja criado ou excluído é só falar conosco por qualquer um dos canais de atendimento.";
            }
            function credentialText(kind,parts){
                return parts.length?headers[kind][parts.length===1?0:1]+parts.join("")+shortFooter:"";
            }
            function listPasswordsText(parts){
                var total=parts.length;
                return "📋 *Lista de E-mails @"+domain+"*\n📋*"+total+" e-mail"+(total!==1?"s":"")+" com as senhas salvas no sistema*\n\n"+parts.join("")+supportFooter(true);
            }
            function listEmailsText(emails){
                var total=emails.length;
                return "📋 *Lista de E-mails @"+domain+"*\n📋*"+total+" e-mail"+(total!==1?"s":"")+"*\n\n"+
                    emails.map(function(e){return "📧 "+e+"\n";}).join("")+"\n\n"+
                    "🌐 *Para acessar os e-mails @"+domain+" pelo navegador acesse o link:* https://webmail."+domain;
            }
            function instructionsText(){
                return "Para configurar os e-mails @"+domain+" em gerenciadores de e-mail (*outlook*, *livemail*, *gmail*, *hotmail*, etc) ou em outros dispositivos (*celular*, *ipad*, *iphone*, etc)\n\n"+
                    "_Com SSL/TLS (Recomendado)_\n"+
                    "*Servidor de Entrada:* mail."+domain+"\n"+
                    "*Porta do servidor de Entrada:* 993 para IMAP e 995 para POP3\n"+
                    "*Servidor de Saída:* mail."+domain+"\n"+
                    "*Porta do servidor de Saída:* 465 (SSL/TLS) ou 587 (STARTTLS)\n"+
                    "*Usuário:* endereço de e-mail completo\n"+
                    "*Senha:* senha da caixa postal\n"+
                    "Autenticação SMTP obrigatória.\n\n"+supportFooter(false);
            }
            function show(msg,ok){$root.find("#thx-mail-result").attr("class","alert alert-"+(ok?"success":"danger")).text(msg);}
            function lock(){busy=true;$root.find("button").prop("disabled",true);}
            function unlock(){busy=false;$root.find("button").prop("disabled",false);}
            function putWhats($scope,whats){
                $scope.find("#thx-mail-whats-text").text(whats||"");
                $scope.find("#thx-mail-whats").toggle(Boolean(whats));
            }
            function refresh(message,ok,whats){$.get(url).done(function(html){
                var $body=$root.parent();$body.html(html);
                if(message)$body.find("#thx-mail-result").attr("class","alert alert-"+(ok?"success":"warning")).text(message);
                putWhats($body,whats);
            }).fail(function(){show((message?message+"\n":"")+"Não foi possível atualizar a lista. Confira o estado antes de repetir.",false);putWhats($root,whats);unlock();});}
            function confirmButton($b,key){
                var old=$b.data("thx-confirm");
                function reset(state){clearTimeout(state.timer);$b.attr("class",state.classes).html(state.html).removeData("thx-confirm");}
                if(old){var same=old.key===key;reset(old);if(same)return true;}
                var state={key:key,classes:$b.attr("class"),html:$b.html()};
                $b.removeClass("btn-primary btn-danger btn-success btn-default btn-info").addClass("btn-warning").text("Confirma?");
                state.timer=setTimeout(function(){if($b.data("thx-confirm")===state)reset(state);},5000);
                $b.data("thx-confirm",state);return false;
            }
            function api(action,account,extra){
                return $.ajax({url:url,type:"POST",data:$.extend({action:action,account:account,csrf:token,view:$root.attr("data-copy-view")},extra||{}),dataType:"json"});
            }
            function copyText(text,$b){
                function feedback(){var old=$b.html();$b.text("Copiado!");setTimeout(function(){$b.html(old);},2000);}
                function fallback(){var t=$("<textarea>").css({position:"fixed",top:"0",left:"0",opacity:"0"}).val(text).appendTo("body");t[0].select();var ok=false;try{ok=document.execCommand("copy");}catch(e){}t.remove();if(ok)feedback();else putWhats($root,text);}
                if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(text).then(feedback,fallback);}else fallback();
            }
            function visibleRows(){return $root.find("tbody tr:visible");}
            function selected(){return $root.find(".thx-mail-check:checked").map(function(){return this.value;}).get();}
            function updateCount(){$root.find("#thx-mail-count").text(selected().length);}
            function formatSaved(account,password){return "*Email:* "+account+"@"+domain+"\n*Senha:* "+password+"\n\n";}
            function batch(action,accounts,extra,done){
                if(!accounts.length){show("Nenhuma conta selecionada.",false);return;}
                if(accounts.length>50){show("Processe até 50 contas por vez.",false);return;}
                lock();var i=0,lines=[],passwords=[],failed=0;
                function next(){
                    if(i>=accounts.length){
                        done(lines,passwords,failed,accounts.length-failed);return;
                    }
                    var account=accounts[i++];show("Processando "+i+" de "+accounts.length+"...",true);
                    var data=$.extend({},extra||{});
                    if(action==="delete")data.confirm=account+"@"+domain;
                    api(action,account,data).done(function(r){
                        if(r.success){
                            if(String(r.message||"").includes("ATENÇÃO"))lines.push(account+": "+r.message);
                            if(r.password)passwords.push(formatSaved(account.split("@")[0],r.password));
                        }else{failed++;lines.push(account+": "+(r.message||"Falhou"));}
                        next();
                    }).fail(function(){failed++;lines.push(account+": resultado incerto; confira antes de repetir.");next();});
                }next();
            }
            $root.on("input","#thx-mail-filter",function(){var s=this.value.toLowerCase();$root.find("tbody tr").each(function(){$(this).toggle(String($(this).attr("data-email")).toLowerCase().indexOf(s)!==-1);});});
            $root.on("change","#thx-mail-select-all",function(){visibleRows().find(".thx-mail-check:not(:disabled)").prop("checked",this.checked);updateCount();});
            $root.on("change",".thx-mail-check",updateCount);
            $root.on("change","#thx-mail-edit-rate-inherit",function(){$root.find("#thx-mail-edit-rate-value").prop("disabled",this.checked);});
            $root.on("click","button[data-action]",function(){
                if(busy)return;
                var $b=$(this), action=$b.attr("data-action"), account=$b.attr("data-account")||"", data={};
                if(action==="copy-result"){copyText($root.find("#thx-mail-whats-text").text(),$b);return;}
                if(action==="refresh"){lock();refresh();return;}
                if(action==="show-create"){$root.find("#thx-mail-list").hide();$root.find("#thx-mail-new-panel").show();return;}
                if(action==="cancel-create"){$root.find("#thx-mail-new-panel").hide();$root.find("#thx-mail-list").show();return;}
                if(action==="instructions"){
                    copyText(instructionsText(),$b);return;
                }
                if(action==="list"){
                    var emails=visibleRows().map(function(){return $(this).attr("data-email");}).get();
                    copyText(listEmailsText(emails),$b);return;
                }
                if(action==="list-passwords"){
                    var names=visibleRows().filter('[data-saved="1"]').map(function(){return $(this).attr("data-account");}).get();
                    if(!names.length){show("Nenhuma senha salva na lista.",false);return;}
                    if(names.length>500){show("Filtre até 500 contas por vez.",false);return;}
                    lock();api("copy-list","",{accounts:names}).done(function(r){
                        unlock();
                        if(!r.success){show(r.message||"Não foi possível recuperar as senhas.",false);return;}
                        var passwords=(r.accounts||[]).map(function(item){return formatSaved(item.account,item.password);});
                        if(passwords.length)copyText(listPasswordsText(passwords),$b);
                        if(r.missing)show(r.missing+" senha(s) não localizada(s). Atualize a lista.",false);
                    }).fail(function(){unlock();show("Não foi possível recuperar as senhas.",false);});return;
                }
                if(action==="create-batch"){
                    var names=Array.from(new Set($root.find("#thx-mail-new").val().split(/\r?\n/).map(function(v){return v.trim().toLowerCase();}).filter(Boolean)));
                    batch("create",names,{quota:$root.find("#thx-mail-quota").val()},function(lines,passwords,failed,ok){refresh(ok+" conta(s) criada(s)."+(lines.length?"\n"+lines.join("\n"):""),!failed,credentialText("criado",passwords));});return;
                }
                if(action==="password-batch"||action==="delete-batch"){
                    var names=selected();if(!names.length){show("Selecione ao menos uma conta.",false);return;}
                    if(!confirmButton($b,action+":"+JSON.stringify(names)))return;
                    batch(action==="password-batch"?"password":"delete",names,{},function(lines,passwords,failed,ok){refresh(ok+" conta(s) processada(s)."+(lines.length?"\n"+lines.join("\n"):""),!failed,credentialText("senha",passwords));});return;
                }
                if(action==="copy-message"||action==="copy-password"){
                    lock();api("copy",account).done(function(r){unlock();if(r.success&&r.password){copyText(action==="copy-password"?r.password:credentialText("criado",[formatSaved(account,r.password)]),$b);}else show(r.message||"Senha não localizada.",false);}).fail(function(){unlock();show("Não foi possível recuperar a senha.",false);});return;
                }
                if(action==="rate"){
                    $root.find("#thx-mail-edit-quota").hide();
                    var rate=$b.attr("data-rate")||"";
                    $root.find("#thx-mail-edit-rate-label").text("Envios por hora de "+account+"@"+domain);
                    $root.find("#thx-mail-edit-rate-value").val(rate).prop("disabled",rate==="");
                    $root.find("#thx-mail-edit-rate-inherit").prop("checked",rate==="");
                    $root.find('[data-action="save-rate"]').attr("data-account",account).attr("data-expected-rate",rate);
                    $root.find("#thx-mail-edit-rate").show();return;
                }
                if(action==="cancel-rate"){$root.find("#thx-mail-edit-rate").hide();return;}
                if(action==="save-rate"){
                    data.rate=$root.find("#thx-mail-edit-rate-inherit").prop("checked")?"system":$root.find("#thx-mail-edit-rate-value").val();
                    data.expectedRate=$b.attr("data-expected-rate")||"";
                    if(data.rate!=="system"&&!/^[1-9][0-9]{0,5}$/.test(data.rate)){show("Informe um limite positivo ou use o padrão do domínio.",false);return;}
                    if(!confirmButton($b,"rate:"+account+":"+data.rate+":"+data.expectedRate))return;
                    action="rate";
                }
                else if(action==="quota"){
                    $root.find("#thx-mail-edit-rate").hide();
                    $root.find("#thx-mail-edit-quota-label").text("Cota de "+account+"@"+domain+" (MB; 0 = ilimitada)");
                    $root.find("#thx-mail-edit-quota-value").val($b.attr("data-quota")==="unlimited"?"0":$b.attr("data-quota"));
                    $root.find('[data-action="save-quota"]').attr("data-account",account);
                    $root.find("#thx-mail-edit-quota").show();
                    return;
                }
                if(action==="cancel-quota"){$root.find("#thx-mail-edit-quota").hide();return;}
                if(action==="save-quota"){
                    data.quota=$root.find("#thx-mail-edit-quota-value").val();
                    if(!/^(0|[1-9][0-9]{0,7})$/.test(data.quota)){show("Informe uma cota válida em MB.",false);return;}
                    if(!confirmButton($b,"quota:"+account+":"+data.quota))return;
                    action="quota";
                }
                else if(action==="password"){if(!confirmButton($b,"password:"+account))return;}
                else if(action==="delete"){if(!confirmButton($b,"delete:"+account))return;data.confirm=account+"@"+domain;}
                else if(action==="block"){
                    var rate=$b.attr("data-rate")||"";
                    if(!confirmButton($b,"block:"+account+":"+rate))return;
                    data.confirmRate=rate;
                }
                else if(action==="unblock"){if(!confirmButton($b,"unblock:"+account))return;}
                else if(action==="test"){if(!confirmButton($b,"test:"+account))return;}
                lock();api(action,account,data).done(function(r){
                    if(r.success)refresh(r.message,true,r.password?credentialText(action==="password"?"senha":"criado",[formatSaved(account,r.password)]):"");
                    else {show(r.message||"Operação não confirmada.",false);unlock();}
                }).fail(function(){show("Resultado não confirmado. Atualize a lista antes de repetir.",false);unlock();});
            });
        })(jQuery);
        </script>
        <?php
    } catch (Throwable $e) {
        $message=$e instanceof ThxHestiaError?$e->getMessage():'Falha interna ao consultar Hestia. Confira o serviço, permissões e resultado remoto.';
        if ($method==='POST') echo json_encode(['success'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
        else echo '<div class="alert alert-danger">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div>';
    }
}
