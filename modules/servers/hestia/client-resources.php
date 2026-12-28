<?php
// THX customer self-service. No admin endpoint, API credentials, server
// identifier, arbitrary command, saved password lookup or rate-limit action.
if (!defined('WHMCS')) {http_response_code(404);exit;}
require_once __DIR__.'/admin-service.php';
require_once __DIR__.'/admin-mail.php';
require_once __DIR__.'/admin-ftp.php';
require_once __DIR__.'/admin-database.php';

function thxHestiaClientIdentity(int $id): array
{
    $who=new \WHMCS\Authentication\CurrentUser();
    $client=$who->client();$user=$who->user();$admin=$who->admin();
    if (!$client) throw new ThxHestiaError('Acesso exclusivo ao titular da hospedagem.');
    if ($who->isMasqueradingAdmin() && $admin && (int)($admin->roleid??0)===1) {
        $actor='admin:'.(int)$admin->getKey();
    } elseif ($who->isAuthenticatedUser() && $user && $client->isOwnedBy($user) && !$who->isMasqueradingAdmin()) {
        $actor='user:'.(int)$user->getKey();
    } else {
        throw new ThxHestiaError('Acesso exclusivo ao titular da hospedagem.');
    }
    $cid=(int)$client->getKey();
    $db=\WHMCS\Database\Capsule::class;
    $row=$db::table('tblhosting as h')->join('tblproducts as p','p.id','=','h.packageid')
        ->join('tblservers as s','s.id','=','h.server')->where('h.id',$id)->where('h.userid',$cid)
        ->where('h.domainstatus','Active')->where('p.servertype','hestia')->where('s.type','hestia')
        ->first(['h.id','p.configoption4','p.configoption5']);
    if (!$row || !thxHestiaOn($row->configoption4)) throw new ThxHestiaError('Gerenciamento disponível pelo suporte. Acesse sua hospedagem ativa.');
    $ftpMax=$row->configoption5===''||$row->configoption5===null?5:filter_var($row->configoption5,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>20]]);
    if ($ftpMax===false) throw new ThxHestiaError('Limite de FTP não configurado. Entre em contato com o suporte.');
    return ['service'=>$id,'client'=>$cid,'actor'=>$actor,'ftpMax'=>$ftpMax];
}
function thxHestiaClientNonce(array $identity): string
{
    $key=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    $stored=$_SESSION['thx_hestia_client_nonce']??[];
    if (!is_array($stored)) $stored=[];
    $stored=array_filter($stored,static fn($r)=>is_array($r)&&is_int($r['expires']??null)&&$r['expires']>=time());
    $row=$stored[$key]??null;
    if (!is_array($row)||!is_string($row['token']??null)) $stored[$key]=['token'=>bin2hex(random_bytes(32)),'expires'=>time()+900];
    if (count($stored)>30) $stored=array_slice($stored,-30,null,true);
    $_SESSION['thx_hestia_client_nonce']=$stored;
    return $stored[$key]['token'];
}
function thxHestiaClientConsume(array $identity,array $post): void
{
    $key=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    $row=$_SESSION['thx_hestia_client_nonce'][$key]??null;
    if (!is_array($row)||!is_string($row['token']??null)||!is_int($row['expires']??null)||$row['expires']<time()
        || !is_string($post['thx_client_csrf']??null)||!hash_equals($row['token'],$post['thx_client_csrf'])) {
        throw new ThxHestiaError('Sessão expirada ou operação já processada. Atualize a página.');
    }
    unset($_SESSION['thx_hestia_client_nonce'][$key]);
}
function thxHestiaClientMailContext(array $ctx): array
{
    $mail=thxHestiaDomain($ctx,'v-list-mail-domain');
    if (!$mail||($mail['SUSPENDED']??null)!=='no') throw new ThxHestiaError('E-mail indisponível nesta hospedagem.');
    $ctx['vault']=new ThxHestiaMailVault($ctx);
    return $ctx;
}
function thxHestiaClientMailProtected(#[\SensitiveParameter] array $ctx,string $name): bool
{
    $r=thxHestiaMailRead($ctx,$name);
    return $r['SUSPENDED']!=='no'||$r['RATE_LIMIT']==='0';
}
function thxHestiaClientAction(array $identity,#[\SensitiveParameter] array $ctx,#[\SensitiveParameter] array $post): array
{
    $action=$post['thx_resource_action']??null;
    if (!is_string($action)) throw new ThxHestiaError('Ação inválida.');
    // Only forward explicitly constructed, allowlisted arguments to the
    // existing providers. Administrative copy/test/quota/block/unblock are never exposed.
    if (in_array($action,['mail_create','mail_password','mail_delete'],true)) {
        $ctx=thxHestiaClientMailContext($ctx);
        $name=thxHestiaMailNameFromInput($post['account']??null,$ctx['domain']);
        $email=$name.'@'.$ctx['domain'];
        if ($action!=='mail_create' && thxHestiaClientMailProtected($ctx,$name)) {
            throw new ThxHestiaError('Caixa bloqueada pelo suporte. Entre em contato para alterar ou excluir.');
        }
        if ($action==='mail_delete' && ($post['confirm']??null)!==$email) {
            throw new ThxHestiaError('Confirme o endereço completo da caixa para excluir todas as mensagens.');
        }
        if ($action==='mail_create') {
            $list=thxHestiaMailList($ctx);
            $max=$ctx['remote_user']['MAIL_ACCOUNTS']??null;
            if ($max!=='unlimited'&&(!is_string($max)||!preg_match('/^[0-9]+$/D',$max)||count($list)>=(int)$max)) throw new ThxHestiaError('Limite de contas de e-mail atingido.');
            if (count($list)>=100) throw new ThxHestiaError('Limite de segurança atingido; entre em contato com o suporte.');
        }
        $r=thxHestiaMailAction($ctx,['action'=>substr($action,5),'account'=>$name,'quota'=>'0','confirm'=>$email]);
        return ['message'=>$r['message'],'credentials'=>isset($r['password'])?['E-mail'=>$email,'Senha'=>$r['password'],'Webmail'=>'https://webmail.'.$ctx['domain']]:[]];
    }
    if (in_array($action,['ftp_create','ftp_password','ftp_delete'],true)) {
        $list=thxHestiaFtpList($ctx);
        $name=$post['name']??null;
        if ($action==='ftp_create'&&count($list)>=$identity['ftpMax']) throw new ThxHestiaError('Limite de contas FTP atingido.');
        $path=$post['path']??'/';
        if ($action==='ftp_create'&&!in_array($path,['/','public_html'],true)) throw new ThxHestiaError('Selecione a raiz do domínio ou public_html.');
        if ($action!=='ftp_create'&&(!is_string($name)||!isset($list[$name])||($post['confirm']??null)!==$name)) throw new ThxHestiaError('Confirme o usuário FTP.');
        $r=thxHestiaFtpAction($ctx,['action'=>substr($action,4),'name'=>$name,'path'=>$path,'confirm'=>$name]);
        if($action==='ftp_delete')return ['message'=>$r['message'],'credentials'=>[]];
        return ['message'=>$r['message'],'credentials'=>['Servidor FTPS'=>$r['host'],'Protocolo'=>'FTP explícito sobre TLS (21)','Usuário'=>$r['login'],'Senha'=>$r['password'],'Diretório remoto'=>$r['remote']]];
    }
    if (in_array($action,['db_create','db_password','db_delete'],true)) {
        $name=$post['name']??null;
        $list=thxHestiaDbList($ctx);
        if ($action==='db_create') {
            if(count($list)>=20)throw new ThxHestiaError('Limite de segurança atingido; entre em contato com o suporte.');
            $r=thxHestiaDbAction($ctx,['action'=>'create','name'=>$name,'dbuser'=>$post['dbuser']??null]);
        }else{
            if(!is_string($name)||!isset($list[$name])||($post['confirm']??null)!==$name)throw new ThxHestiaError('Confirme o nome completo do banco.');
            $stamp=$post['stamp']??null;
            if(!is_string($stamp)||!hash_equals(thxHestiaDbStamp($list[$name]),$stamp))throw new ThxHestiaError('Banco alterado desde a consulta. Atualize a página.');
            $r=thxHestiaDbAction($ctx,['action'=>substr($action,3),'name'=>$name,'confirm'=>$stamp]);
        }
        $c=$r['credentials']??[];
        return ['message'=>$r['message'],'credentials'=>$c?['Banco'=>$c['database'],'Usuário'=>$c['user'],'Host local'=>$c['host'],'Host remoto'=>$ctx['host'],'Senha'=>$c['password']]:[]];
    }
    throw new ThxHestiaError('Ação não permitida.');
}
function thxHestiaClientRender(int $id): string
{
    if (!headers_sent()) header('Cache-Control: no-store, private, max-age=0');
    $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $identity=thxHestiaClientIdentity($id);
    $ctx=thxHestiaAdminServiceContext($id);
    $out=null;$error=null;
    $processed=false;
    if (($_SERVER['REQUEST_METHOD']??'')==='POST' && array_key_exists('thx_resource_action',$_POST)) {
        $processed=true;
        try {
            thxHestiaClientConsume($identity,$_POST);
            $out=thxHestiaAdminLocked($ctx,function()use($id,$identity){
                $fresh=thxHestiaClientIdentity($id);
                if($fresh!==$identity)throw new ThxHestiaError('Acesso alterado. Atualize a página.');
                return thxHestiaClientAction($fresh,thxHestiaAdminServiceContext($id),$_POST);
            });
            if(function_exists('logActivity')){
                try{logActivity('THX Hestia autosserviço: '.(string)$_POST['thx_resource_action'].' | serviço '.$id,$identity['client']);}catch(Throwable $ignored){}
            }
        }catch(Throwable $e){$error=$e instanceof ThxHestiaError?preg_replace('/Hestia(?:CP)?/i','painel de controle',$e->getMessage()):'Não foi possível confirmar a operação. Atualize a lista antes de repetir.';}
    }
    $nonce=thxHestiaClientNonce($identity);
    $nativeToken=function_exists('generate_token')?generate_token('plain'):'';
    $url='clientarea.php?action=productdetails&id='.$id;
    $csrf='<input type="hidden" name="token" value="'.$esc($nativeToken).'"><input type="hidden" name="thx_client_csrf" value="'.$esc($nonce).'">';
    $form=static fn($action,$fields=[])=>'<form method="post" action="'.$esc($url).'" class="thx-client-resource-form">'.$csrf.'<input type="hidden" name="thx_resource_action" value="'.$esc($action).'">'.implode('',array_map(fn($k)=>'<input type="hidden" name="'.$esc($k).'" value="'.$esc($fields[$k]).'">',array_keys($fields)));
    $mail=[];$ftp=[];$db=[];$mailError=$ftpError=$dbError=null;
    try{
        $mc=thxHestiaClientMailContext($ctx);
        $rows=thxHestiaMailList($mc);
        foreach($rows as $name=>$r){
            $name=thxHestiaMailAccountName((string)$name);$protected=($r['SUSPENDED']??null)!=='no';
            $mail[$name]=['protected'=>$protected,'quota'=>$r['QUOTA']??'','used'=>$r['U_DISK']??''];
        }
    }catch(Throwable $e){$mailError='Não foi possível carregar as contas de e-mail.';}
    try{$ftp=thxHestiaFtpList($ctx);}catch(Throwable $e){$ftpError='Não foi possível carregar as contas FTP.';}
    try{$db=thxHestiaDbList($ctx);}catch(Throwable $e){$dbError='Não foi possível carregar os bancos.';}

    $panelUrl='https://'.$ctx['host'].':'.$ctx['port'].'/login/';
    $webmailUrl='https://webmail.'.$ctx['domain'].'/';
    ob_start();
    ?>
    <style>
    #thx-hestia-client {text-align:left;margin:32px 0 0;color:inherit;font-size:14px;line-height:1.5}
    #thx-hestia-client * {box-sizing:border-box}
    #thx-hestia-client .thx-top {display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:20px}
    #thx-hestia-client h3,#thx-hestia-client h4 {font-family:inherit;color:inherit;text-align:left;line-height:1.35;margin:0}
    #thx-hestia-client h3 {font-size:22px;font-weight:600}
    #thx-hestia-client h4 {font-size:17px;font-weight:600}
    #thx-hestia-client .thx-muted {font-size:13px;opacity:.78;margin:4px 0 0}
    #thx-hestia-client .thx-panel-link {display:flex;align-items:flex-end;flex-direction:column;gap:4px}
    #thx-hestia-client .thx-card {border:1px solid rgba(128,128,128,.32);border-radius:8px;margin:0 0 20px;overflow:hidden}
    #thx-hestia-client .thx-card-head {display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 18px;border-bottom:1px solid rgba(128,128,128,.25);background:rgba(128,128,128,.055)}
    #thx-hestia-client .thx-card-body {padding:16px 18px}
    #thx-hestia-client .thx-table-wrap {overflow:auto;margin-bottom:14px}
    #thx-hestia-client table {width:100%;margin:0!important;border-collapse:collapse;table-layout:auto}
    #thx-hestia-client td,#thx-hestia-client th {text-align:left!important;vertical-align:middle!important;padding:10px 8px!important;line-height:1.4;font-size:13px;border-bottom:1px solid rgba(128,128,128,.22);background:transparent!important}
    #thx-hestia-client th {font-weight:600;white-space:nowrap}
    #thx-hestia-client .thx-actions {display:flex;align-items:center;justify-content:flex-end;flex-wrap:wrap;gap:6px}
    #thx-hestia-client .thx-actions form {margin:0;display:inline-flex;align-items:center;gap:4px;flex-wrap:wrap}
    #thx-hestia-client .thx-actions-col {text-align:right!important}
    #thx-hestia-client .thx-button {border-radius:5px;white-space:nowrap;font-size:12px;line-height:1.4;padding:7px 10px;margin:0;min-height:32px;text-decoration:none}
    #thx-hestia-client .thx-create {padding:14px 0 0;border-top:1px solid rgba(128,128,128,.25)}
    #thx-hestia-client .thx-fields {display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin:0}
    #thx-hestia-client .thx-field {flex:1 1 180px;min-width:0}
    #thx-hestia-client .thx-field label {display:block;text-align:left;font-size:13px;font-weight:600;margin:0 0 6px}
    #thx-hestia-client .thx-input {display:flex;align-items:stretch;width:100%;border:1px solid rgba(128,128,128,.55);border-radius:5px;overflow:hidden}
    #thx-hestia-client .thx-input span {flex:0 1 auto;display:flex;align-items:center;font-size:13px;padding:0 9px;background:rgba(128,128,128,.12);overflow-wrap:anywhere;min-width:0}
    #thx-hestia-client .thx-input input,#thx-hestia-client .thx-input select {border:0!important;border-radius:0!important;box-shadow:none!important;flex:1 1 110px;min-width:0;width:100%;margin:0}
    #thx-hestia-client input.form-control,#thx-hestia-client select.form-control {height:38px;min-height:38px;font-size:14px;padding:8px 10px;margin:0;background:transparent;color:inherit}
    #thx-hestia-client .thx-input:focus-within {outline:2px solid #5688d0;outline-offset:1px}
    #thx-hestia-client .thx-create .thx-button {height:38px;font-size:13px;padding:8px 14px;flex:0 0 auto}
    #thx-hestia-client .thx-confirm-field {flex:1 0 100%;font-size:12px;display:block;max-width:280px;margin-top:4px}
    #thx-hestia-client .thx-confirm-field input {width:100%;margin-top:4px!important}
    #thx-hestia-client .thx-credentials textarea {width:100%;font-size:13px;min-height:90px;resize:vertical;margin:8px 0;color:inherit}
    #thx-hestia-client .thx-directory {overflow-wrap:anywhere;font-size:12px;color:inherit}
    #thx-hestia-client.thx-native-tab-view {margin-top:0}
    #thx-hestia-client.thx-native-tab-view .thx-card {margin-bottom:0}
    .thx-hosting-panel-access {text-align:center;margin:12px 0 0}
    .thx-hosting-panel-access .thx-panel-link {display:flex;align-items:center;flex-direction:column;gap:6px}
    .thx-hosting-panel-access .thx-muted {font-size:12px;opacity:.8}
    #thx-hestia-client .thx-head-actions {display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap}
    #thx-hestia-client .thx-card-head {flex-wrap:wrap}
    #thx-hestia-client .thx-mail-config {position:fixed;inset:0;margin:auto;width:min(620px,calc(100% - 28px));max-height:calc(100% - 28px);overflow:auto;border:1px solid #bbb;border-radius:8px;background:#fff;color:#222;padding:20px;text-align:left;box-shadow:0 12px 48px rgba(0,0,0,.25);z-index:9999}
    #thx-hestia-client .thx-mail-config:not([open]) {display:none}
    #thx-hestia-client .thx-mail-config::backdrop {background:rgba(0,0,0,.45)}
    #thx-hestia-client .thx-dialog-head {display:flex;align-items:center;justify-content:space-between;gap:12px}
    #thx-hestia-client .thx-dialog-head button {font-size:18px;padding:3px 10px}
    #thx-hestia-client .thx-mail-settings {display:flex;gap:12px;flex-wrap:wrap;margin:12px 0}
    #thx-hestia-client .thx-mail-settings > div {flex:1 1 180px;padding:10px 12px;border:1px solid rgba(128,128,128,.25);border-radius:5px}
    #thx-hestia-client .thx-mail-settings strong {display:block;margin-bottom:3px}
    #thx-hestia-client [hidden] {display:none!important}
    #thx-hestia-client[aria-busy="true"] {opacity:.8}
    @media(max-width:600px){
      #thx-hestia-client .thx-card-head,#thx-hestia-client .thx-card-body{padding:12px}
      #thx-hestia-client .thx-panel-link{align-items:flex-start}
      #thx-hestia-client .thx-fields{gap:10px}
      #thx-hestia-client .thx-field{flex:1 0 100%;min-width:0}
      #thx-hestia-client .thx-create .thx-button{width:100%}
      #thx-hestia-client td,#thx-hestia-client th{font-size:12px;padding:8px 5px!important}
    }
    </style>
    <div id="thx-hestia-client" data-service="<?=$id?>" data-processed="<?=$processed?'1':'0'?>">
      <div class="thx-top">
        <div><h3>Gerenciar hospedagem</h3><p class="thx-muted"><?=$esc($ctx['domain'])?></p></div>
        <div class="thx-panel-link">
          <a href="<?=$esc($panelUrl)?>" class="btn btn-primary thx-button" target="_blank" rel="noopener noreferrer" title="Acessar o painel de controle"><i class="fas fa-sign-in-alt" aria-hidden="true"></i> Painel de controle</a>
        </div>
      </div>
      <div id="thx-client-result" role="status" aria-live="polite">
      <?php if($error): ?><div class="alert alert-danger" role="alert"><?=$esc($error)?></div><?php endif; ?>
      <?php if($out): ?><div class="alert alert-success"><?=$esc($out['message'])?></div>
        <?php if(!empty($out['credentials'])): ?>
        <div class="alert alert-info thx-credentials">
          <strong>Guarde as credenciais agora. A senha é exibida somente nesta tela.</strong>
          <textarea class="form-control" rows="<?=count($out['credentials'])+1?>" readonly id="thxClientCred"><?php foreach($out['credentials'] as $k=>$v) echo $esc($k.': '.$v)."\n"; ?></textarea>
          <button type="button" class="btn btn-default thx-button" data-thx-copy title="Copiar os dados da conta"><i class="fas fa-copy" aria-hidden="true"></i> Copiar</button>
          <button type="button" class="btn btn-default thx-button" data-thx-clear title="Ocultar as credenciais">Ocultar</button>
        </div>
        <?php endif; ?>
      <?php endif; ?>
      </div>
      <section class="thx-card" data-resource-tab="mail">
        <div class="thx-card-head"><h4><i class="far fa-envelope" aria-hidden="true"></i> Contas de e-mail</h4><div class="thx-head-actions"><a class="btn btn-default thx-button" target="_blank" rel="noopener noreferrer" href="<?=$esc($webmailUrl)?>" title="Abrir o webmail"><i class="fas fa-external-link-alt" aria-hidden="true"></i> Webmail</a><button type="button" class="btn btn-default thx-button" data-thx-mail-config-open title="Ver as configurações para o Outlook">Como configurar o e-mail no Outlook</button></div></div>
        <div class="thx-card-body">
          <?php if($mailError): ?><p class="text-danger"><?=$esc($mailError)?></p><?php else: ?>
          <div class="thx-table-wrap"><table>
          <thead><tr><th>E-mail</th><th>Uso (MB)</th><th class="thx-actions-col">Ações</th></tr></thead>
          <tbody><?php if(!$mail): ?><tr><td colspan="3" class="thx-muted">Nenhuma conta criada.</td></tr><?php endif;?>
          <?php foreach($mail as $name=>$m): $address=$name.'@'.$ctx['domain']; ?>
          <tr><td><?=$esc($address)?></td><td><?=$esc($m['used'])?></td><td><div class="thx-actions">
          <?php if($m['protected']): ?><span class="thx-muted">Restrita pelo suporte</span><?php else: ?>
          <?=$form('mail_password',['account'=>$name])?><button type="submit" class="btn btn-default thx-button" data-confirm="Alterar a senha desta caixa?" title="Gerar nova senha de e-mail">Nova senha</button></form>
          <?=$form('mail_delete',['account'=>$name])?><button type="submit" class="btn btn-danger thx-button" data-confirm="Excluir esta caixa e todas as mensagens?" data-confirm-value="<?=$esc($address)?>" title="Excluir conta de e-mail">Excluir</button></form>
          <?php endif;?></div></td></tr><?php endforeach;?>
          </tbody></table></div>
          <div class="thx-create"><?=$form('mail_create')?><div class="thx-fields"><div class="thx-field">
            <label for="thx-mail-name">Nova conta de e-mail</label><div class="thx-input"><input id="thx-mail-name" class="form-control" required name="account" autocomplete="off" maxlength="64" placeholder="contato"><span>@<?=$esc($ctx['domain'])?></span></div>
          </div><button type="submit" class="btn btn-primary thx-button" title="Criar uma nova caixa de e-mail">Criar conta</button></div></form></div>
          <?php endif; ?>
          <dialog id="thx-mail-config-dialog" class="thx-mail-config" aria-labelledby="thx-mail-config-title">
            <div class="thx-dialog-head"><h4 id="thx-mail-config-title">Como configurar o e-mail no Outlook</h4><button type="button" class="btn btn-default thx-button" data-thx-mail-config-close aria-label="Fechar" title="Fechar">×</button></div>
            <div class="thx-mail-settings">
              <div><strong>Saída (SMTP)</strong>Servidor: mail.<?=$esc($ctx['domain'])?><br>Usuário: seu endereço de e-mail completo<br>Porta: 465<br>Criptografia: SSL/TLS<br>Autenticação obrigatória</div>
              <div><strong>Entrada (IMAP)</strong>Servidor: mail.<?=$esc($ctx['domain'])?><br>Usuário: seu endereço de e-mail completo<br>Porta: 993<br>Criptografia: SSL/TLS</div>
            </div>
            <button type="button" class="btn btn-default thx-button" data-thx-mail-config-close>Fechar</button>
          </dialog>
        </div>
      </section>
      <section class="thx-card" data-resource-tab="ftp">
        <div class="thx-card-head"><h4><i class="fas fa-folder-open" aria-hidden="true"></i> Contas FTP</h4></div>
        <div class="thx-card-body">
          <?php if($ftpError): ?><p class="text-danger"><?=$esc($ftpError)?></p><?php else: ?>
          <p class="thx-muted" style="margin:0 0 12px">FTPS: <strong><?=$esc($ctx['host'])?></strong> · porta 21 · FTP explícito sobre TLS.</p>
          <div class="thx-table-wrap"><table><thead><tr><th>Usuário</th><th>Pasta</th><th>Diretório remoto</th><th class="thx-actions-col">Ações</th></tr></thead><tbody>
          <?php if(!$ftp): ?><tr><td colspan="4" class="thx-muted">Nenhuma conta FTP adicional.</td></tr><?php endif;?>
          <?php foreach($ftp as $name=>$r): ?><tr><td><?=$esc($name)?></td><td><?=$esc($r['path'])?></td><td><code class="thx-directory"><?=$esc($r['remote'])?></code></td><td><div class="thx-actions">
          <?=$form('ftp_password',['name'=>$name,'confirm'=>$name])?><button type="submit" class="btn btn-default thx-button" data-confirm="Gerar nova senha FTP?" title="Gerar nova senha FTP">Nova senha</button></form>
          <?=$form('ftp_delete',['name'=>$name,'confirm'=>$name])?><button type="submit" class="btn btn-danger thx-button" data-confirm="Remover apenas o acesso FTP, mantendo os arquivos?" title="Excluir conta FTP, sem excluir arquivos">Excluir</button></form>
          </div></td></tr><?php endforeach;?>
          </tbody></table></div>
          <?php if(count($ftp)<$identity['ftpMax']): ?>
          <div class="thx-create"><?=$form('ftp_create')?><div class="thx-fields">
          <div class="thx-field"><label for="thx-ftp-name">Usuário FTP</label><div class="thx-input"><span><?=$esc($ctx['username'])?>_</span><input id="thx-ftp-name" class="form-control" name="name" required autocomplete="off" maxlength="<?=max(0,31-strlen($ctx['username']))?>" placeholder="deploy"></div></div>
          <div class="thx-field"><label for="thx-ftp-path">Diretório</label><div class="thx-input"><select id="thx-ftp-path" class="form-control" name="path" title="Pasta relativa ao domínio"><option value="/">Raiz do domínio</option><option value="public_html">public_html</option></select></div></div>
          <button type="submit" class="btn btn-primary thx-button" title="Criar uma conta FTP restrita ao diretório escolhido">Criar conta</button></div>
          <p class="thx-muted">Diretório remoto FTP: <code id="thx-ftp-remote-preview" data-prefix="<?=$esc($ctx['username'])?>_">/home/<?=$esc($ctx['username'])?>_…/</code><br>O acesso fica restrito à pasta escolhida. Para outras pastas, fale com o suporte.</p></form></div>
          <?php else: ?><p class="thx-muted">Limite de contas FTP adicionais atingido.</p><?php endif; ?>
          <?php endif; ?>
        </div>
      </section>
      <section class="thx-card" data-resource-tab="db">
        <div class="thx-card-head"><h4><i class="fas fa-database" aria-hidden="true"></i> Bancos de dados</h4></div>
        <div class="thx-card-body">
          <?php if($dbError): ?><p class="text-danger"><?=$esc($dbError)?></p><?php else: ?>
          <div class="thx-table-wrap"><table><thead><tr><th>Banco</th><th>Usuário</th><th class="thx-actions-col">Ações</th></tr></thead><tbody>
          <?php if(!$db): ?><tr><td colspan="3" class="thx-muted">Nenhum banco criado.</td></tr><?php endif;?>
          <?php foreach($db as $name=>$r): ?><tr><td><?=$esc($name)?></td><td><?=$esc($r['DBUSER'])?></td><td><div class="thx-actions">
          <?php if($r['TYPE']==='mysql'&&$r['SUSPENDED']==='no'): ?>
          <?=$form('db_password',['name'=>$name,'confirm'=>$name,'stamp'=>thxHestiaDbStamp($r)])?><button type="submit" class="btn btn-default thx-button" data-confirm="Alterar senha? A aplicação precisará da nova credencial." title="Gerar nova senha do banco de dados">Nova senha</button></form>
          <?=$form('db_delete',['name'=>$name,'stamp'=>thxHestiaDbStamp($r)])?><button type="submit" class="btn btn-danger thx-button" data-confirm="Excluir permanentemente este banco e todos os seus dados?" data-confirm-value="<?=$esc($name)?>" title="Excluir banco de dados">Excluir</button></form>
          <?php endif;?></div></td></tr><?php endforeach;?>
          </tbody></table></div>
          <div class="thx-create"><?=$form('db_create')?><div class="thx-fields">
          <div class="thx-field"><label for="thx-db-name">Nome do banco</label><div class="thx-input"><span><?=$esc($ctx['username'])?>_</span><input id="thx-db-name" class="form-control" name="name" required autocomplete="off" maxlength="<?=max(0,62-strlen($ctx['username']))?>" placeholder="site"></div></div>
          <div class="thx-field"><label for="thx-db-user">Nome do usuário</label><div class="thx-input"><span><?=$esc($ctx['username'])?>_</span><input id="thx-db-user" class="form-control" name="dbuser" required autocomplete="off" maxlength="<?=max(0,31-strlen($ctx['username']))?>" placeholder="site"></div></div>
          <button type="submit" class="btn btn-primary thx-button" title="Criar banco de dados e usuário">Criar banco</button></div></form></div>
          <?php endif; ?>
        </div>
      </section>
    </div>
    <script>
    (function(){
      var root=document.getElementById("thx-hestia-client"); if(!root||root.dataset.bound)return;
      root.dataset.bound="1";var busy=false,blocked=false,armed=null;
      function reset(){
        if(!armed)return;
        armed.textContent=armed.dataset.label;
        armed.title=armed.dataset.originalTitle;
        if(armed.form){var note=armed.form.querySelector(".thx-confirm-field");if(note)note.remove();}
        armed=null;
      }
      function clearCredentials(){
        var cred=root.querySelector(".thx-credentials");
        if(cred){var ta=cred.querySelector("textarea");if(ta)ta.value="";cred.remove();}
      }
      function alertResult(message){
        var box=root.querySelector("#thx-client-result"),alert=document.createElement("div");
        alert.className="alert alert-danger";alert.textContent=message;box.replaceChildren(alert);
        if(!box.hidden)box.scrollIntoView({block:"nearest",behavior:"smooth"});
      }
      // Use the existing theme's product-detail tabs when available. Keep
      // the single authorized AJAX root and move it between resource panes;
      // the unenhanced page continues working in other themes.
      var nativeTabs=null,activeResource=null,resultResource=null;
      function applyResourceTab(){
        if(!nativeTabs)return;
        var header=root.querySelector(".thx-top");if(header)header.remove();
        root.querySelectorAll("[data-resource-tab]").forEach(function(el){el.hidden=el.dataset.resourceTab!==activeResource;});
        var result=root.querySelector("#thx-client-result");if(result)result.hidden=!!resultResource&&resultResource!==activeResource;
      }
      function installNativeTabs(){
        if(nativeTabs)return;
        var $=window.jQuery,domainPane=root.closest(".tab-pane#domain");
        if(!$||!$.fn||typeof $.fn.tab!=="function"||!domainPane)return;
        var container=domainPane.parentElement;
        if(!container||!container.classList.contains("product-details-tab-container"))return;
        var nav=null,navRow=container.previousElementSibling;
        // Six wraps the navigation in a row; Twenty-One/Nexus uses an
        // adjacent UL with a responsive-tabs connector between it and panes.
        for(var i=0;navRow&&i<5;i++,navRow=navRow.previousElementSibling){
          var candidate=navRow.matches(".nav-tabs")?navRow:navRow.querySelector(".nav-tabs");
          if(candidate&&candidate.querySelector('a[href="#domain"]')){nav=candidate;break;}
        }
        if(!nav)return;
        var header=root.querySelector(".thx-top"),panel=header&&header.querySelector(".thx-panel-link");
        if(!panel)return;
        var config=[["mail","E-mail","far fa-envelope"],["ftp","FTP","fas fa-folder-open"],["db","Bancos de dados","fas fa-database"]];
        if(config.some(function(item){return document.getElementById("thx-resource-"+item[0]);}))return;
        nativeTabs={};
        var domainLink=nav.querySelector('a[href="#domain"]'),last=domainLink.closest("li");
        var liClasses=Array.from(last.classList).filter(function(c){return !["active","show","disabled"].includes(c);}).join(" ");
        var aClasses=Array.from(domainLink.classList).filter(function(c){return !["active","show","disabled"].includes(c);}).join(" ");
        config.forEach(function(item){
          var name=item[0],id="thx-resource-"+name;
          var li=document.createElement("li"),a=document.createElement("a"),icon=document.createElement("i");
          li.className=liClasses;a.className=aClasses;
          a.href="#"+id;a.setAttribute("data-toggle","tab");a.setAttribute("role","tab");a.setAttribute("aria-controls",id);
          icon.className=item[2]+" fa-fw";icon.setAttribute("aria-hidden","true");
          a.append(icon,document.createTextNode(" "+item[1]));li.append(a);last.after(li);last=li;
          var pane=document.createElement("div");pane.id=id;pane.className="tab-pane fade";pane.setAttribute("role","tabpanel");
          container.append(pane);nativeTabs[name]=pane;
          $(a).on("shown.bs.tab",function(){reset();activeResource=name;pane.append(root);applyResourceTab();});
        });
        var access=document.createElement("div");access.className="thx-hosting-panel-access";access.append(panel);
        var originalModule=root.closest(".module-client-area");
        if(originalModule&&originalModule.parentElement===domainPane)originalModule.before(access);else domainPane.append(access);
        root.classList.add("thx-native-tab-view");activeResource="mail";nativeTabs.mail.append(root);applyResourceTab();
        // The normal hosting information remains the initial active tab.
        // Re-selecting any resource tab preserves the form state and CSRF.
      }
      if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",installNativeTabs,{once:true});else installNativeTabs();
      if(document.readyState!=="complete")window.addEventListener("load",installNativeTabs,{once:true});
      setTimeout(installNativeTabs,500);
      root.addEventListener("input",function(e){
        if(e.target.id!=="thx-ftp-name")return;
        var p=root.querySelector("#thx-ftp-remote-preview"),n=e.target.value;
        if(p)p.textContent="/home/"+p.dataset.prefix+(/^[a-z0-9][a-z0-9_-]{0,29}$/.test(n)?n:"…")+"/";
      });
      root.addEventListener("click",function(e){
        var configDialog=root.querySelector("#thx-mail-config-dialog"),openConfig=e.target.closest("[data-thx-mail-config-open]"),closeConfig=e.target.closest("[data-thx-mail-config-close]");
        if(openConfig&&configDialog){if(typeof configDialog.showModal==="function"){if(!configDialog.open)configDialog.showModal();}else configDialog.setAttribute("open","");return;}
        if(configDialog&&(closeConfig||e.target===configDialog)){if(typeof configDialog.close==="function")configDialog.close();else configDialog.removeAttribute("open");return;}
        var cp=e.target.closest("[data-thx-copy]"),clear=e.target.closest("[data-thx-clear]");
        if(clear){clearCredentials();return;}
        if(cp){
          var cred=root.querySelector("#thxClientCred");if(!cred)return;
          if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(cred.value).then(function(){cp.textContent="Copiado";},function(){cred.select();});}
          else{cred.select();if(document.execCommand("copy"))cp.textContent="Copiado";}
        }
      });
      root.addEventListener("submit",async function(e){
        var form=e.target;if(!form.matches(".thx-client-resource-form"))return;
        e.preventDefault();if(busy||blocked)return;
        var b=e.submitter||form.querySelector('button[type="submit"]');if(!b)return;
        if(b.dataset.confirm&&armed!==b){
          reset();armed=b;b.dataset.label=b.textContent;b.dataset.originalTitle=b.title;b.textContent="Confirma?";b.title=b.dataset.confirm;
          if(b.dataset.confirmValue){
            var note=document.createElement("label");note.className="thx-confirm-field";note.textContent=b.dataset.confirm;
            var input=document.createElement("input");input.type="text";input.name="confirm";input.required=true;input.autocomplete="off";input.className="form-control";input.placeholder="Digite "+b.dataset.confirmValue;
            input.addEventListener("input",function(){input.setCustomValidity(input.value===b.dataset.confirmValue?"":"Digite o nome completo para confirmar.");});
            note.append(input);form.append(note);input.focus();
          }
          return;
        }
        if(!form.reportValidity())return;
        if(b.dataset.confirmValue&&form.elements.confirm.value!==b.dataset.confirmValue)return;
        var payload=new URLSearchParams(new FormData(form));resultResource=activeResource;reset();clearCredentials();
        busy=true;root.setAttribute("aria-busy","true");root.querySelectorAll("button,input").forEach(function(x){x.disabled=true;});
        var oldText=b.textContent;b.textContent="Aguarde...";
        try{
          var response=await fetch(form.action,{method:"POST",credentials:"same-origin",cache:"no-store",body:payload});
          if(!response.ok||new URL(response.url).origin!==location.origin)throw new Error("response");
          var doc=new DOMParser().parseFromString(await response.text(),"text/html"),next=doc.getElementById("thx-hestia-client");
          if(!next||next.dataset.service!==root.dataset.service||next.dataset.processed!=="1")throw new Error("session");
          root.replaceChildren(...Array.from(next.childNodes));applyResourceTab();
          var result=root.querySelector("#thx-client-result");if(result&&!result.hidden&&result.children.length)result.scrollIntoView({block:"nearest",behavior:"smooth"});
        }catch(err){
          blocked=true;
          alertResult("Não foi possível confirmar o resultado. Recarregue a página para conferir a lista antes de repetir.");
        }finally{
          busy=false;root.removeAttribute("aria-busy");
          if(!blocked){root.querySelectorAll("button,input").forEach(function(x){x.disabled=false;});if(b.isConnected)b.textContent=oldText;}
        }
      });
    })();
    </script>
    <?php
    return ob_get_clean();
}
