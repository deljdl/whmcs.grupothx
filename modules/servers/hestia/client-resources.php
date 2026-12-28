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
    if (in_array($action,['ftp_create','ftp_password'],true)) {
        $list=thxHestiaFtpList($ctx);
        $name=$post['name']??null;
        if ($action==='ftp_create'&&count($list)>=$identity['ftpMax']) throw new ThxHestiaError('Limite de contas FTP atingido.');
        $path=$post['path']??'/';
        if ($action==='ftp_create'&&!in_array($path,['/','public_html'],true)) throw new ThxHestiaError('Selecione a raiz do domínio ou public_html.');
        if ($action==='ftp_password'&&(!is_string($name)||!isset($list[$name])||($post['confirm']??null)!==$name)) throw new ThxHestiaError('Confirme o usuário FTP.');
        $r=thxHestiaFtpAction($ctx,['action'=>substr($action,4),'name'=>$name,'path'=>$path,'confirm'=>$name]);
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
    if (($_SERVER['REQUEST_METHOD']??'')==='POST' && array_key_exists('thx_resource_action',$_POST)) {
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
        }catch(Throwable $e){$error=$e instanceof ThxHestiaError?$e->getMessage():'Não foi possível confirmar a operação. Atualize a lista antes de repetir.';}
    }
    $nonce=thxHestiaClientNonce($identity);
    $nativeToken=function_exists('generate_token')?generate_token('plain'):'';
    $url='clientarea.php?action=productdetails&id='.$id;
    $csrf='<input type="hidden" name="token" value="'.$esc($nativeToken).'"><input type="hidden" name="thx_client_csrf" value="'.$esc($nonce).'">';
    $form=static fn($action,$fields=[])=>'<form method="post" action="'.$esc($url).'" class="thx-client-resource-form" style="display:inline-block;margin:2px 0">'.$csrf.'<input type="hidden" name="thx_resource_action" value="'.$esc($action).'">'.implode('',array_map(fn($k)=>'<input type="hidden" name="'.$esc($k).'" value="'.$esc($fields[$k]).'">',array_keys($fields)));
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
    ob_start();
    ?>
    <div id="thx-hestia-client">
      <h3>Gerenciar hospedagem <small><?= $esc($ctx['domain']) ?></small></h3>
      <?php if($error): ?><div class="alert alert-danger" role="alert"><?=$esc($error)?></div><?php endif; ?>
      <?php if($out): ?><div class="alert alert-success" role="status"><?=$esc($out['message'])?></div>
        <?php if(!empty($out['credentials'])): ?>
        <div class="well well-sm alert alert-info">
          <strong>Guarde as credenciais agora. A senha é exibida somente nesta tela.</strong>
          <textarea class="form-control" rows="<?=count($out['credentials'])+1?>" readonly id="thxClientCred"><?php foreach($out['credentials'] as $k=>$v) echo $esc($k.': '.$v)."\n"; ?></textarea>
          <button type="button" class="btn btn-default btn-sm" id="thxClientCopy">Copiar</button>
        </div>
        <?php endif; ?>
      <?php endif; ?>
      <div class="panel panel-default">
        <div class="panel-heading"><strong>Contas de e-mail</strong> <a class="pull-right" target="_blank" rel="noopener noreferrer" href="https://webmail.<?=$esc($ctx['domain'])?>">Abrir webmail</a></div>
        <div class="panel-body">
          <?php if($mailError): ?><p class="text-danger"><?=$esc($mailError)?></p><?php else: ?>
          <div class="table-responsive"><table class="table table-striped table-condensed">
          <thead><tr><th>E-mail</th><th>Uso (MB)</th><th>Ações</th></tr></thead>
          <tbody><?php if(!$mail): ?><tr><td colspan="3">Nenhuma conta criada.</td></tr><?php endif;?>
          <?php foreach($mail as $name=>$m): $address=$name.'@'.$ctx['domain']; ?>
          <tr><td><?=$esc($address)?></td><td><?=$esc($m['used'])?></td><td>
          <?php if($m['protected']): ?><span class="text-muted">Restrita pelo suporte</span><?php else: ?>
          <?=$form('mail_password',['account'=>$name])?><button type="submit" class="btn btn-default btn-xs" data-confirm="Alterar a senha desta caixa?">Nova senha</button></form>
          <?=$form('mail_delete',['account'=>$name])?><button type="submit" class="btn btn-danger btn-xs" data-confirm="Excluir esta caixa e todas as mensagens?" data-confirm-value="<?=$esc($address)?>">Excluir</button></form>
          <?php endif;?></td></tr><?php endforeach;?>
          </tbody></table></div>
          <?=$form('mail_create')?><div class="input-group"><input class="form-control" required name="account" autocomplete="off" maxlength="64" placeholder="Nome da caixa"><span class="input-group-addon">@<?=$esc($ctx['domain'])?></span></div>
          <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px">Criar conta de e-mail</button></form>
          <?php endif; ?>
        </div>
      </div>
      <div class="panel panel-default">
        <div class="panel-heading"><strong>Contas FTP</strong></div>
        <div class="panel-body">
          <?php if($ftpError): ?><p class="text-danger"><?=$esc($ftpError)?></p><?php else: ?>
          <p>Servidor FTPS: <?=$esc($ctx['host'])?> · porta 21 · FTP explícito sobre TLS.</p>
          <div class="table-responsive"><table class="table table-striped table-condensed"><thead><tr><th>Usuário</th><th>Pasta</th><th>Diretório remoto</th><th>Ações</th></tr></thead><tbody>
          <?php if(!$ftp): ?><tr><td colspan="4">Nenhuma conta FTP adicional.</td></tr><?php endif;?>
          <?php foreach($ftp as $name=>$r): ?><tr><td><?=$esc($name)?></td><td><?=$esc($r['path'])?></td><td><code><?=$esc($r['remote'])?></code></td><td><?=$form('ftp_password',['name'=>$name,'confirm'=>$name])?><button type="submit" class="btn btn-default btn-xs" data-confirm="Gerar nova senha FTP?">Nova senha</button></form></td></tr><?php endforeach;?>
          </tbody></table></div>
          <?php if(count($ftp)<$identity['ftpMax']): ?>
          <?=$form('ftp_create')?><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span><input class="form-control" name="name" required autocomplete="off" maxlength="<?=max(0,31-strlen($ctx['username']))?>" placeholder="Usuário FTP"></div>
          <div class="form-group"><label>Diretório</label><select class="form-control" name="path"><option value="/">Raiz do domínio</option><option value="public_html">Somente public_html</option></select></div>
          <button type="submit" class="btn btn-primary btn-sm">Criar conta FTP</button></form>
          <?php else: ?><p class="text-muted">Limite de contas FTP adicionais atingido.</p><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="panel panel-default">
        <div class="panel-heading"><strong>Bancos de dados</strong></div>
        <div class="panel-body">
          <?php if($dbError): ?><p class="text-danger"><?=$esc($dbError)?></p><?php else: ?>
          <div class="table-responsive"><table class="table table-striped table-condensed"><thead><tr><th>Banco</th><th>Usuário</th><th>Ações</th></tr></thead><tbody>
          <?php if(!$db): ?><tr><td colspan="3">Nenhum banco criado.</td></tr><?php endif;?>
          <?php foreach($db as $name=>$r): ?><tr><td><?=$esc($name)?></td><td><?=$esc($r['DBUSER'])?></td><td>
          <?php if($r['TYPE']==='mysql'&&$r['SUSPENDED']==='no'): ?>
          <?=$form('db_password',['name'=>$name,'confirm'=>$name,'stamp'=>thxHestiaDbStamp($r)])?><button type="submit" class="btn btn-default btn-xs" data-confirm="Alterar senha? A aplicação precisará da nova credencial.">Nova senha</button></form>
          <?=$form('db_delete',['name'=>$name,'stamp'=>thxHestiaDbStamp($r)])?><button type="submit" class="btn btn-danger btn-xs" data-confirm="Excluir permanentemente este banco e todos os seus dados?" data-confirm-value="<?=$esc($name)?>">Excluir</button></form>
          <?php endif;?></td></tr><?php endforeach;?>
          </tbody></table></div>
          <?=$form('db_create')?><label>Nome do banco</label><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span><input class="form-control" name="name" required autocomplete="off" maxlength="<?=max(0,62-strlen($ctx['username']))?>" placeholder="site"></div>
          <label>Nome do usuário</label><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span><input class="form-control" name="dbuser" required autocomplete="off" maxlength="<?=max(0,31-strlen($ctx['username']))?>" placeholder="site"></div>
          <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px">Criar banco</button></form>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <script>
    (function(){
      var root=document.getElementById("thx-hestia-client"); if(!root)return;
      root.querySelectorAll("button[data-confirm]").forEach(function(b){
        b.addEventListener("click",function(e){
          if(b.dataset.armed==="yes")return;
          e.preventDefault(); root.querySelectorAll("button[data-confirm]").forEach(function(x){if(x.dataset.armed==="yes"){x.textContent=x.dataset.label;x.dataset.armed="";}});
          b.dataset.label=b.textContent;b.dataset.armed="yes";b.textContent="Confirma?";b.title=b.dataset.confirm;
          var note=document.createElement("small"); note.className="text-danger"; note.textContent=b.dataset.confirm;
          root.querySelectorAll("[data-thx-confirm-note]").forEach(function(x){x.remove();});
          root.querySelectorAll("input[data-thx-confirm-input]").forEach(function(x){x.remove();});
          note.setAttribute("data-thx-confirm-note","yes");b.after(note);
          if(b.dataset.confirmValue){
            var input=document.createElement("input");input.type="text";input.name="confirm";input.required=true;input.autocomplete="off";input.className="form-control input-sm";input.placeholder="Digite "+b.dataset.confirmValue;input.setAttribute("data-thx-confirm-input","yes");note.after(input);input.focus();
          }
        });
      });
      var cp=document.getElementById("thxClientCopy"),cred=document.getElementById("thxClientCred");
      if(cp&&cred)cp.addEventListener("click",function(){if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(cred.value).then(function(){cp.textContent="Copiado";},function(){cred.select();});}else{cred.select();document.execCommand("copy");}});
    })();
    </script>
    <?php
    return ob_get_clean();
}
