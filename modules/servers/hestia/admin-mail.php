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

function thxHestiaMailContext(int $id): array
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
    $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
    if (($row['SUSPENDED'] ?? null) !== 'no') throw new ThxHestiaError('Conta de hospedagem suspensa ou estado não confirmado.');
    $mail = thxHestiaDomain($ctx,'v-list-mail-domain');
    if (!$mail || ($mail['SUSPENDED'] ?? null) !== 'no') {
        throw new ThxHestiaError('Domínio de e-mail principal não disponível.');
    }
    return $ctx;
}

function thxHestiaMailList(array $ctx): array
{
    $r = thxHestiaTransport($ctx,'v-list-mail-accounts',[$ctx['username'],$ctx['domain'],'json'],true);
    if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
    return $r['data'];
}

function thxHestiaMailRead(array $ctx,string $name): array
{
    $r=thxHestiaRead($ctx,'v-list-mail-account',[$ctx['username'],$ctx['domain'],$name,'json'],$name);
    if (!$r || !in_array($r['SUSPENDED'] ?? null,['yes','no'],true)
        || !is_string($r['RATE_LIMIT'] ?? null)
        || !preg_match('/^(?:[0-9]+)?$/D',$r['RATE_LIMIT'])) {
        throw new ThxHestiaError('Estado da caixa postal não confirmado pelo Hestia.');
    }
    return $r;
}

function thxHestiaMailWrite(array $ctx,string $cmd,array $args): void
{
    $r=thxHestiaTransport($ctx,$cmd,array_merge([$ctx['username'],$ctx['domain']],$args),false);
    if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
}

function thxHestiaMailAction(array $ctx,array $post): array
{
    $name=thxHestiaMailAccountName(strtolower(is_string($post['account'] ?? null)?$post['account']:''));
    $action=$post['action'] ?? '';
    if (!in_array($action,['create','password','quota','delete','block','unblock'],true)) {
        throw new ThxHestiaError('Ação inválida.');
    }
    $list=thxHestiaMailList($ctx);
    if ($action==='create') {
        if (array_key_exists($name,$list)) throw new ThxHestiaError('A caixa postal já existe.');
        $quota=thxHestiaMailQuota($post['quota'] ?? '0');
        $password='Aa1!'.bin2hex(random_bytes(10));
        thxHestiaMailWrite($ctx,'v-add-mail-account',[$name,$password,$quota]);
        $row=thxHestiaMailRead($ctx,$name);
        if (($row['QUOTA'] ?? null)!==$quota || $row['SUSPENDED']!=='no') throw new ThxHestiaError('Criação não confirmada; confira antes de repetir.');
        return ['message'=>'Caixa criada. Copie a senha abaixo.','password'=>$password];
    }
    if (!array_key_exists($name,$list)) throw new ThxHestiaError('Caixa postal não localizada.');
    $before=thxHestiaMailRead($ctx,$name);
    if ($action==='delete') {
        if (($post['confirm'] ?? '') !== $name.'@'.$ctx['domain']) throw new ThxHestiaError('Confirme o endereço para excluir a caixa e suas mensagens.');
        thxHestiaMailWrite($ctx,'v-delete-mail-account',[$name]);
        if (array_key_exists($name,thxHestiaMailList($ctx))) throw new ThxHestiaError('Exclusão não confirmada; confira antes de repetir.');
        return ['message'=>'Caixa excluída.'];
    }
    if ($before['SUSPENDED']!=='no') throw new ThxHestiaError('Caixa suspensa no Hestia. Confira antes de modificar.');
    if ($action==='password') {
        $password='Aa1!'.bin2hex(random_bytes(10));
        thxHestiaMailWrite($ctx,'v-change-mail-account-password',[$name,$password]);
        thxHestiaMailRead($ctx,$name);
        return ['message'=>'Senha alterada. Copie a nova senha abaixo.','password'=>$password];
    }
    if ($action==='quota') {
        $quota=thxHestiaMailQuota($post['quota'] ?? null);
        thxHestiaMailWrite($ctx,'v-change-mail-account-quota',[$name,$quota]);
        if ((thxHestiaMailRead($ctx,$name)['QUOTA'] ?? null)!==$quota) throw new ThxHestiaError('Cota não confirmada; confira antes de repetir.');
        return ['message'=>'Cota alterada.'];
    }
    $rate=$before['RATE_LIMIT'];
    if (($action==='block' && $rate==='0') || ($action==='unblock' && $rate!=='0')) {
        return ['message'=>'A caixa já está no estado solicitado. Nenhum aviso reenviado.'];
    }
    // Preserve custom rate policy: a caller must explicitly approve replacing
    // a non-default limit; release restores inherited system/domain rate.
    if ($action==='block' && $rate!=='' && ($post['confirmRate'] ?? '')!==$rate) {
        throw new ThxHestiaError('Há limite individual de '.$rate.' envios/hora. Confirme a substituição antes de bloquear.');
    }
    $new=$action==='block'?'0':'system';
    thxHestiaMailWrite($ctx,'v-change-mail-account-rate-limit',[$name,$new]);
    $after=thxHestiaMailRead($ctx,$name);
    if ($after['RATE_LIMIT']!==($action==='block'?'0':'') || $after['SUSPENDED']!=='no') {
        throw new ThxHestiaError('Estado de envio não confirmado. Confira o Hestia antes de repetir.');
    }
    $msg=$action==='block'?'Envio bloqueado; recebimento e login permanecem ativos.':'Envio liberado com limite padrão.';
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
        if ($method==='POST') {
            header('Content-Type: application/json; charset=UTF-8');
            $token=$_SESSION['thx_hestia_mail_csrf'] ?? '';
            if (!is_string($token) || $token==='' || !is_string($_POST['csrf'] ?? null) || !hash_equals($token,$_POST['csrf'])) {
                throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
            }
            $ctx=thxHestiaMailContext($id);
            $out=thxHestiaMailAction($ctx,$_POST);
            echo json_encode(['success'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        $ctx=thxHestiaMailContext($id); $list=thxHestiaMailList($ctx);
        if (!is_string($_SESSION['thx_hestia_mail_csrf'] ?? null)) $_SESSION['thx_hestia_mail_csrf']=bin2hex(random_bytes(32));
        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $endpoint='automacao-emails-core.php?id='.$id;
        ?>
        <div id="thx-hestia-mail" data-url="<?=$esc($endpoint)?>" data-token="<?=$esc($_SESSION['thx_hestia_mail_csrf'])?>" data-domain="<?=$esc($ctx['domain'])?>">
            <h4><?=count($list)?> contas de e-mail <small><?=$esc($ctx['domain'])?> · HestiaCP</small></h4>
            <div class="form-inline" style="margin:12px 0">
                <input class="form-control" id="thx-mail-new" placeholder="Nome da caixa" maxlength="64">
                <input class="form-control" id="thx-mail-quota" type="number" min="0" value="0" title="Cota em MB (0 = ilimitada)" style="width:120px">
                <button type="button" class="btn btn-success" data-action="create">Criar conta</button>
                <button type="button" class="btn btn-default" data-action="refresh">Atualizar</button>
                <small>Cota em MB; 0 = ilimitada.</small>
            </div>
            <div id="thx-mail-result" role="status" style="white-space:pre-wrap"></div>
            <input type="search" class="form-control" id="thx-mail-filter" placeholder="Pesquisar e-mail...">
            <div class="table-responsive"><table class="table table-condensed table-striped"><thead><tr><th>E-mail</th><th>Cota</th><th>Uso (MB)</th><th>Envio</th><th>Ações</th></tr></thead><tbody>
            <?php foreach ($list as $name=>$row):
                try { $name=thxHestiaMailAccountName((string)$name); $mail=thxHestiaMailRead($ctx,$name); } catch (Throwable $e) { $mail=null; }
                $rate=$mail['RATE_LIMIT'] ?? null; $suspended=$mail['SUSPENDED'] ?? null; $full=$name.'@'.$ctx['domain'];
            ?>
                <tr data-email="<?=$esc($full)?>">
                    <td><?=$esc($full)?></td>
                    <td><?=$esc(($row['QUOTA'] ?? '')==='unlimited'?'Ilimitada':($row['QUOTA'] ?? 'Não confirmado').' MB')?></td>
                    <td><?=$esc($row['U_DISK'] ?? 'Não confirmado')?></td>
                    <td><?php if ($mail && $suspended==='no'): ?>
                        <button type="button" class="btn btn-xs btn-<?=$rate==='0'?'danger':'success'?>" data-account="<?=$esc($name)?>" data-rate="<?=$esc($rate)?>" data-action="<?=$rate==='0'?'unblock':'block'?>"><?=$rate==='0'?'Desbloquear envio':'Bloquear envio'?></button>
                        <?php else: ?><?=$suspended==='yes'?'Caixa suspensa':'Não confirmado'?><?php endif; ?></td>
                    <td><?php if ($mail && $suspended==='no'): ?>
                        <button type="button" class="btn btn-xs btn-primary" data-account="<?=$esc($name)?>" data-action="password">Alterar senha</button>
                        <button type="button" class="btn btn-xs btn-default" data-account="<?=$esc($name)?>" data-quota="<?=$esc($row['QUOTA'] ?? '')?>" data-action="quota">Alterar cota</button>
                        <?php endif; ?>
                        <?php if ($mail): ?><button type="button" class="btn btn-xs btn-danger" data-account="<?=$esc($name)?>" data-action="delete">Excluir</button><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?></tbody></table></div>
        </div>
        <script>
        (function($){
            var $root=$("#thx-hestia-mail"), url=$root.attr("data-url"), domain=$root.attr("data-domain"), busy=false;
            function show(msg,ok){$root.find("#thx-mail-result").attr("class","alert alert-"+(ok?"success":"danger")).text(msg);}
            function refresh(message,password){ $.get(url).done(function(html){
                var $body=$root.parent(); $body.html(html);
                if(message) { var el=$body.find("#thx-mail-result"); el.attr("class","alert alert-success").text(message+(password?"\nSenha: "+password:"")); }
            }).fail(function(){show((message?message+"\n":"")+(password?"Senha: "+password+"\n":"")+"Não foi possível atualizar a lista. Confira o estado antes de repetir.",false);busy=false;$root.find("button").prop("disabled",false);}); }
            $root.on("input","#thx-mail-filter",function(){ var s=this.value.toLowerCase(); $root.find("tbody tr").each(function(){ $(this).toggle(String($(this).attr("data-email")).toLowerCase().indexOf(s)!==-1); }); });
            $root.on("click","button[data-action]",function(){
                if(busy) return;
                var $b=$(this), action=$b.attr("data-action"), account=$b.attr("data-account")||"", data={action:action,account:account,csrf:$root.attr("data-token")};
                if(action==="refresh"){busy=true; refresh(); return;}
                if(action==="create"){data.account=$root.find("#thx-mail-new").val();data.quota=$root.find("#thx-mail-quota").val();}
                else if(action==="password"){if(!confirm("Gerar nova senha para "+account+"@"+domain+"?")) return;}
                else if(action==="quota"){var v=prompt("Cota em MB (0 = ilimitada)",$b.attr("data-quota")==="unlimited"?"0":$b.attr("data-quota"));if(v===null)return;data.quota=v;}
                else if(action==="delete"){var confirmacao=prompt("Excluir a caixa e suas mensagens é irreversível. Digite "+account+"@"+domain);if(confirmacao!==account+"@"+domain)return;data.confirm=confirmacao;}
                else if(action==="block"){var rate=$b.attr("data-rate")||"";if(!confirm("Bloquear somente o envio?"+(rate?" O limite individual "+rate+" será substituído; a liberação retoma o padrão.":"")))return;data.confirmRate=rate;}
                else if(action==="unblock"){if(!confirm("Liberar envio com o limite padrão?"))return;}
                busy=true;$root.find("button").prop("disabled",true);
                $.ajax({url:url,type:"POST",data:data,dataType:"json"}).done(function(r){
                    if(r.success){refresh(r.message,r.password||"");}
                    else{show(r.message||"Operação não confirmada.",false);busy=false;$root.find("button").prop("disabled",false);}
                }).fail(function(){show("Resultado não confirmado. Atualize a lista antes de repetir.",false);busy=false;$root.find("button").prop("disabled",false);});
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
