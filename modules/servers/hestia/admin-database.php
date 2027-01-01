<?php
// Administrative database manager, using Hestia's own DB/user lifecycle.
// No database password is stored or returned by a read operation.
if (!defined('WHMCS')) { http_response_code(404); exit; }

function thxHestiaDbName(array $ctx, $value, int $limit, bool $suffix): string
{
    if (!is_string($value)) throw new ThxHestiaError('Nome de banco ou usuário inválido.');
    $prefix=$ctx['username'].'_';
    if ($suffix) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_]*$/D',$value)) {
            throw new ThxHestiaError('Use somente letras, números e sublinhado após o prefixo.');
        }
        $full=$prefix.$value;
    } else {
        $full=$value;
        if (!str_starts_with($full,$prefix)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_]*$/D',substr($full,strlen($prefix)))) {
            throw new ThxHestiaError('Banco ou usuário fora do serviço, ou formato não permitido.');
        }
    }
    if (strlen($full)>$limit) throw new ThxHestiaError('Nome completo excede '.$limit.' caracteres.');
    return $full;
}

function thxHestiaDbList(#[\SensitiveParameter] array $ctx): array
{
    $out=thxHestiaTransport($ctx,'v-list-databases',[$ctx['username'],'json'],true);
    if ($out['code']!==0) throw new ThxHestiaError(thxHestiaCode($out['code']));
    $list=[];
    foreach ($out['data'] as $key=>$row) {
        if (!is_string($key) || !is_array($row) || ($row['DATABASE']??null)!==$key
            || !is_string($row['DBUSER']??null) || !is_string($row['TYPE']??null)
            || !is_string($row['HOST']??null) || !is_string($row['CHARSET']??null)
            || !is_string($row['U_DISK']??null) || !in_array($row['SUSPENDED']??null,['yes','no'],true)
            || !is_string($row['DATE']??null) || !is_string($row['TIME']??null)
            // Imported accounts may have neither creation date nor time.
            || !(($row['DATE']==='' && $row['TIME']==='')
                || (preg_match('/^\d{4}-\d{2}-\d{2}$/D',$row['DATE'])
                    && preg_match('/^\d{2}:\d{2}:\d{2}$/D',$row['TIME'])))) {
            throw new ThxHestiaError('Estrutura de banco não confirmada pelo Hestia.');
        }
        thxHestiaDbName($ctx,$key,63,false);
        thxHestiaDbName($ctx,$row['DBUSER'],32,false);
        $list[$key]=array_intersect_key($row,array_flip(['DATABASE','DBUSER','HOST','TYPE','CHARSET','U_DISK','SUSPENDED','DATE','TIME']));
    }
    return $list;
}

function thxHestiaDbStamp(array $row): string
{
    return hash('sha256',json_encode([$row['DATABASE'],$row['DBUSER'],$row['HOST'],$row['TYPE'],$row['DATE'],$row['TIME']],JSON_THROW_ON_ERROR));
}

function thxHestiaDbRows(array $list): array
{
    return array_values(array_map(static fn(array $r)=>$r+['stamp'=>thxHestiaDbStamp($r)],$list));
}

function thxHestiaDbPassword(#[\SensitiveParameter] $value): string
{
    if ($value===null || $value==='') return 'Aa1!'.bin2hex(random_bytes(16));
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9!@#%+_=.\-]{12,128}$/D',$value)
        || !preg_match('/[A-Z]/',$value) || !preg_match('/[a-z]/',$value)
        || !preg_match('/[0-9]/',$value) || !preg_match('/[!@#%+_=.\-]/',$value)) {
        throw new ThxHestiaError('Senha: 12 a 128 caracteres, com maiúscula, minúscula, número e símbolo (!@#%+_=.-).');
    }
    return $value;
}

function thxHestiaDbWrite(#[\SensitiveParameter] array $ctx,string $command,#[\SensitiveParameter] array $args): void
{
    $out=thxHestiaTransport($ctx,$command,array_merge([$ctx['username']],$args),false);
    if ($out['code']!==0) throw new ThxHestiaError(thxHestiaCode($out['code']));
}

function thxHestiaDbAction(#[\SensitiveParameter] array $ctx, #[\SensitiveParameter] array $post): array
{
    $action=$post['action']??null;
    if (!in_array($action,['create','password','delete'],true)) throw new ThxHestiaError('Ação inválida.');
    $list=thxHestiaDbList($ctx);
    if ($action==='create') {
        $name=thxHestiaDbName($ctx,$post['name']??null,63,true);
        $dbuser=thxHestiaDbName($ctx,$post['dbuser']??null,32,true);
        if (isset($list[$name])) throw new ThxHestiaError('Este banco já existe.');
        foreach ($list as $r) if ($r['DBUSER']===$dbuser) throw new ThxHestiaError('Este usuário já está associado a um banco.');
        $password=thxHestiaDbPassword($post['password']??null);
        $prefixLen=strlen($ctx['username'])+1;
        thxHestiaDbWrite($ctx,'v-add-database',[substr($name,$prefixLen),substr($dbuser,$prefixLen),$password,'mysql']);
        $after=thxHestiaDbList($ctx);
        $r=$after[$name]??null;
        if (!$r || $r['DBUSER']!==$dbuser || $r['TYPE']!=='mysql' || $r['SUSPENDED']!=='no') {
            throw new ThxHestiaError('Criação não confirmada; confira a lista antes de tentar novamente.');
        }
        return ['message'=>'Banco criado. Guarde a senha; ela não será armazenada.','rows'=>thxHestiaDbRows($after),
            'credentials'=>['database'=>$name,'user'=>$dbuser,'host'=>$r['HOST'],'password'=>$password]];
    }
    $name=thxHestiaDbName($ctx,$post['name']??null,63,false);
    $before=$list[$name]??null;
    if (!$before || !is_string($post['confirm']??null) || !hash_equals(thxHestiaDbStamp($before),$post['confirm'])) {
        throw new ThxHestiaError('Banco não localizado ou alterado desde a listagem. Atualize a lista.');
    }
    if ($before['TYPE']!=='mysql') throw new ThxHestiaError('Esta operação está disponível apenas para MySQL/MariaDB.');
    foreach ($list as $key=>$r) {
        if ($key!==$name && $r['DBUSER']===$before['DBUSER']) {
            throw new ThxHestiaError('Este usuário atende mais de um banco. Alteração automática bloqueada.');
        }
    }
    if ($action==='delete') {
        thxHestiaDbWrite($ctx,'v-delete-database',[$name]);
        $after=thxHestiaDbList($ctx);
        if (isset($after[$name])) throw new ThxHestiaError('Exclusão não confirmada; confira a lista.');
        return ['message'=>'Banco excluído.','rows'=>thxHestiaDbRows($after)];
    }
    if ($before['SUSPENDED']!=='no') throw new ThxHestiaError('Banco suspenso.');
    $password=thxHestiaDbPassword($post['password']??null);
    thxHestiaDbWrite($ctx,'v-change-database-password',[$name,$password]);
    $after=thxHestiaDbList($ctx);
    $r=$after[$name]??null;
    if (!$r || thxHestiaDbStamp($r)!==thxHestiaDbStamp($before)) {
        throw new ThxHestiaError('A identidade do banco após a alteração não conferiu. Verifique antes de repetir.');
    }
    return ['message'=>'Alteração de senha confirmada pelo Hestia. Atualize a configuração da aplicação.','rows'=>thxHestiaDbRows($after),
        'credentials'=>['database'=>$name,'user'=>$r['DBUSER'],'host'=>$r['HOST'],'password'=>$password]];
}

function thxHestiaAdminDatabasePage(int $id,object $admin): void
{
    ini_set('display_errors','0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ((int)($admin->roleid??0)!==1 || !in_array($method,['GET','POST'],true)) {
        http_response_code(403); echo 'Acesso administrativo necessário.'; return;
    }
    try {
        require_once __DIR__.'/admin-service.php';
        if (!is_string($_SESSION['thx_hestia_db_csrf'][$id]??null)) {
            $_SESSION['thx_hestia_db_csrf'][$id]=bin2hex(random_bytes(32));
        }
        $token=$_SESSION['thx_hestia_db_csrf'][$id];
        if ($method==='POST') {
            header('Content-Type: application/json; charset=UTF-8');
            if (!is_string($_POST['csrf']??null) || !hash_equals($token,$_POST['csrf'])) {
                throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
            }
            $ctx=thxHestiaAdminServiceContext($id);
            $out=thxHestiaAdminLocked($ctx,fn()=>thxHestiaDbAction(thxHestiaAdminServiceContext($id),$_POST));
            echo json_encode(['success'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
            return;
        }
        $ctx=thxHestiaAdminServiceContext($id);
        $rows=thxHestiaDbRows(thxHestiaDbList($ctx));
        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='hestia-resources-core.php?id='.$id.'&section=database';
        ?>
        <div id="thx-hestia-db" data-url="<?=$esc($url)?>" data-token="<?=$esc($token)?>" data-rows="<?=$esc(json_encode($rows,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR))?>">
            <h4>Bancos MySQL/MariaDB <small><?=$esc($ctx['domain'])?> · HestiaCP</small></h4>
            <div id="thx-db-msg" role="status" style="white-space:pre-wrap"></div>
            <div id="thx-db-credentials" class="well well-sm" style="display:none">
                <strong>Copie as credenciais agora</strong>
                <pre style="white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0"></pre>
                <button type="button" class="btn btn-default btn-sm" data-db-action="copy"><i class="fa fa-copy"></i> Copiar credenciais</button>
                <button type="button" class="btn btn-default btn-sm" data-db-action="hide">Ocultar</button>
            </div>
            <div class="table-responsive"><table class="table table-condensed table-striped">
                <thead><tr><th>Banco</th><th>Usuário</th><th>Host / tipo</th><th>Espaço (MB)</th><th>Ações</th></tr></thead><tbody></tbody>
            </table></div>
            <div class="well well-sm">
                <h4>Criar banco de dados e usuário</h4>
                <div class="form-group"><label>Banco</label><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span>
                    <input autocomplete="off" maxlength="<?=max(0,63-strlen($ctx['username'])-1)?>" class="form-control" id="thx-db-name" placeholder="site"></div></div>
                <div class="form-group"><label>Usuário</label><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span>
                    <input autocomplete="off" maxlength="<?=max(0,32-strlen($ctx['username'])-1)?>" class="form-control" id="thx-db-user" placeholder="site"></div></div>
                <div class="form-group"><label>Senha (vazio gera uma segura)</label><input type="password" class="form-control" autocomplete="new-password" maxlength="128" id="thx-db-pw"></div>
                <p class="text-muted">O Hestia vincula um usuário ao banco; não é necessário conceder os privilégios separadamente.</p>
                <button type="button" class="btn btn-success" data-db-action="create"><i class="fa fa-plus"></i> Criar banco</button>
            </div>
            <div id="thx-db-reset" class="well well-sm" style="display:none">
                <strong>Alterar senha de <span></span></strong>
                <p class="text-danger">A aplicação que usa este banco precisará da nova senha.</p>
                <div class="form-group"><label>Nova senha (vazio gera uma segura)</label><input type="password" autocomplete="new-password" maxlength="128" class="form-control" id="thx-db-reset-pw"></div>
                <button type="button" class="btn btn-warning" data-db-action="reset-apply">Alterar senha</button>
                <button type="button" class="btn btn-default" data-db-action="reset-cancel">Cancelar</button>
            </div>
        </div>
        <script>
        (function(){
            var $r=$("#thx-hestia-db"), busy=false, chosen=null, rows=JSON.parse($r.attr("data-rows")||"[]");
            var $msg=$r.find("#thx-db-msg"), $credentials=$r.find("#thx-db-credentials"), $reset=$r.find("#thx-db-reset");
            function msg(s,ok){$msg.attr("class","alert alert-"+(ok?"success":"danger")).text(s);}
            function hide(){ $credentials.hide().find("pre").text(""); }
            function cancelReset(){ chosen=null;$reset.hide().find("input").val("");$reset.find("[data-db-action=reset-apply]").text("Alterar senha").removeAttr("data-confirm"); }
            function render(){
                var $body=$r.find("tbody").empty();
                if(!rows.length){$body.append($("<tr>").append($("<td>").attr("colspan",5).text("Nenhum banco de dados.")));return;}
                rows.forEach(function(row,i){
                    var $tr=$("<tr>"), $actions=$("<td>");
                    [row.DATABASE,row.DBUSER,row.HOST+" / "+row.TYPE,row.U_DISK].forEach(function(t){$tr.append($("<td>").text(t));});
                    if(row.TYPE==="mysql"){
                        if(row.SUSPENDED==="no")$actions.append($("<button type='button' class='btn btn-default btn-xs'>").attr({"data-db-action":"reset","data-index":i}).text("Senha"));
                        $actions.append(" ").append($("<button type='button' class='btn btn-danger btn-xs'>").attr({"data-db-action":"delete","data-index":i,"title":"Excluir permanentemente o banco e seus dados"}).text("Excluir"));
                    }
                    if(row.SUSPENDED==="yes")$actions.append(" Suspenso");
                    $body.append($tr.append($actions));
                });
            }
            function request(data){
                if(busy)return;
                busy=true;hide();$r.find("button").prop("disabled",true);
                data.csrf=$r.attr("data-token");
                $.ajax({url:$r.attr("data-url"),type:"POST",dataType:"json",data:data})
                    .done(function(resp){
                        if(!resp.success){msg(resp.message||"Operação não confirmada.",false);return;}
                        rows=resp.rows||[];render();cancelReset();$r.find("#thx-db-name,#thx-db-user").val("");
                        msg(resp.message,true);
                        if(resp.credentials){
                            var c=resp.credentials;
                            $credentials.show().find("pre").text("Banco: "+c.database+"\nUsuário: "+c.user+"\nHost: "+c.host+"\nSenha: "+c.password);
                        }
                    }).fail(function(xhr){
                        msg(xhr.responseJSON&&xhr.responseJSON.message?xhr.responseJSON.message:"Falha de comunicação. Reabra a lista antes de repetir.",false);
                    }).always(function(){busy=false;$r.find("button").prop("disabled",false);$r.find("input[type=password]").val("");});
            }
            $r.on("click","[data-db-action]",function(){
                if(busy)return;
                var $b=$(this), a=$b.attr("data-db-action"), row=rows[Number($b.attr("data-index"))];
                if(a==="hide"){hide();return;}
                if(a==="copy"){if(!navigator.clipboard){msg("Selecione e copie as credenciais manualmente.",false);return;}navigator.clipboard.writeText($credentials.find("pre").text()).then(function(){msg("Credenciais copiadas.",true);}).catch(function(){msg("Selecione e copie as credenciais manualmente.",false);});return;}
                if(a==="create"){request({action:"create",name:$r.find("#thx-db-name").val(),dbuser:$r.find("#thx-db-user").val(),password:$r.find("#thx-db-pw").val()});return;}
                if(a==="reset"&&row){cancelReset();chosen=row;$reset.find("span").text(row.DATABASE);$reset.show();return;}
                if(a==="reset-cancel"){cancelReset();return;}
                if(a==="reset-apply"&&chosen){
                    if($b.attr("data-confirm")!=="yes"){$b.attr("data-confirm","yes").text("Confirma?");return;}
                    request({action:"password",name:chosen.DATABASE,confirm:chosen.stamp,password:$reset.find("input").val()});cancelReset();return;
                }
                if(a==="delete"&&row){
                    if($b.attr("data-confirm")!=="yes"){
                        $r.find("[data-db-action=delete]").removeAttr("data-confirm").text("Excluir");
                        $b.attr("data-confirm","yes").text("Confirma?");
                        msg("A exclusão de "+row.DATABASE+" apagará todos os seus dados.",false);return;
                    }
                    $b.removeAttr("data-confirm").text("Excluir");
                    request({action:"delete",name:row.DATABASE,confirm:row.stamp});
                }
            });
            $r.closest(".modal").one("hidden.bs.modal",function(){hide();cancelReset();$r.find("input[type=password]").val("");});
            render();
        })();
        </script>
        <?php
    } catch (Throwable $e) {
        $message=$e instanceof ThxHestiaError?$e->getMessage():'Falha administrativa. Confira a configuração e tente novamente.';
        if ($method==='POST') {
            http_response_code(400);
            echo json_encode(['success'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            echo '<div class="alert alert-danger">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div>';
        }
    }
}

