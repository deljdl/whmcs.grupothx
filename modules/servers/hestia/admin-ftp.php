<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }
require_once __DIR__.'/admin-service.php';

function thxHestiaFtpSuffix($value,string $user): string
{
    if (!is_string($value) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,29}$/D',$value)
        || strlen($user.'_'.$value)>32) throw new ThxHestiaError('Informe um nome FTP válido (letras minúsculas, números, hífen ou _; até 32 caracteres com o prefixo).');
    return $value;
}
function thxHestiaFtpPath($value): string
{
    if (!is_string($value) || strlen($value)>160 || $value==='') throw new ThxHestiaError('Informe um diretório do domínio.');
    // A single / selects the domain directory, the expected default for THX hosting.
    if ($value==='/') return '/';
    $value=trim($value,'/');
    if (!preg_match('~^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}(?:/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63})*$~D',$value)
        || in_array('..',explode('/',$value),true)) {
        throw new ThxHestiaError('Use /, public_html ou uma pasta relativa ao domínio, sem .. ou espaços.');
    }
    return '/'.$value;
}
function thxHestiaFtpList(#[\SensitiveParameter] array $ctx): array
{
    $row=thxHestiaRead($ctx,'v-list-web-domain',[$ctx['username'],$ctx['domain'],'json'],$ctx['domain']);
    if (!$row || ($row['SUSPENDED']??null)!=='no'
        || !is_string($row['FTP_USER']??null) || !is_string($row['FTP_PATH']??null)) {
        throw new ThxHestiaError('Estado do domínio/FTP não confirmado pelo Hestia.');
    }
    if ($row['FTP_USER']==='') {
        if ($row['FTP_PATH']!=='') throw new ThxHestiaError('Cadastro FTP inconsistente no Hestia.');
        return [];
    }
    $names=explode(':',$row['FTP_USER']);$paths=explode(':',$row['FTP_PATH']);
    if (count($names)!==count($paths) || count($names)>1000) throw new ThxHestiaError('Cadastro FTP inconsistente no Hestia.');
    $out=[];$prefix=$ctx['username'].'_';
    foreach($names as $i=>$name){
        if (!str_starts_with($name,$prefix) || !preg_match('/^[a-z0-9_-]{1,32}$/D',$name)
            || isset($out[$name])) throw new ThxHestiaError('Identidade de conta FTP inválida.');
        $path=$paths[$i];
        // Hestia stores the first FTP_PATH as originally supplied (e.g.
        // public_html), while subsequent entries can use /public_html.
        // Validate both representations, then compare the canonical path.
        try {
            $path=thxHestiaFtpPath($path===''?'/':$path);
        } catch (ThxHestiaError $e) {
            throw new ThxHestiaError('Diretório FTP inválido na resposta.');
        }
        $out[$name]=['path'=>$path,'remote'=>'/home/'.$name.'/'];
    }
    return $out;
}
function thxHestiaFtpAction(#[\SensitiveParameter] array $ctx, array $post): array
{
    $action=$post['action']??null;
    if (!in_array($action,['create','password','delete'],true)) throw new ThxHestiaError('Ação FTP inválida.');
    $before=thxHestiaFtpList($ctx);
    $password='Aa1!'.bin2hex(random_bytes(12));
    if ($action==='create') {
        $suffix=thxHestiaFtpSuffix($post['name']??null,$ctx['username']);
        $name=$ctx['username'].'_'.$suffix;
        $path=thxHestiaFtpPath($post['path']??null);
        if (isset($before[$name])) throw new ThxHestiaError('Conta FTP já existe.');
        $r=thxHestiaTransport($ctx,'v-add-web-domain-ftp',[$ctx['username'],$ctx['domain'],$suffix,$password,$path==='/'?'/':ltrim($path,'/')],false);
    } else {
        $name=$post['name']??null;
        if (!is_string($name) || !isset($before[$name]) || ($post['confirm']??null)!==$name) throw new ThxHestiaError('Confirme a conta FTP existente.');
        $path=$before[$name]['path'];
        $r=$action==='delete'?thxHestiaTransport($ctx,'v-thx-delete-web-domain-ftp',[$ctx['username'],$ctx['domain'],$name],false):thxHestiaTransport($ctx,'v-change-web-domain-ftp-password',[$ctx['username'],$ctx['domain'],$name,$password],false);
    }
    if ($r['code']!==0) {
        if($action==='delete'){
            if($r['code']===9)throw new ThxHestiaError('Exclusão interrompida: configuração FTP não confirmou isolamento seguro. Os arquivos não devem ser removidos manualmente.');
            if($r['code']===14)throw new ThxHestiaError('Não foi possível concluir a exclusão FTP com segurança. Feche conexões FTP e confira a lista antes de repetir.');
            if($r['code']===10)throw new ThxHestiaError('Exclusão FTP indisponível. Verifique se o Monitor está atualizado.');
        }
        throw new ThxHestiaError(thxHestiaCode($r['code']));
    }
    $after=thxHestiaFtpList($ctx);
    if ($action==='delete') {
        if(isset($after[$name]) || array_diff_key($before,[$name=>true])!==$after) throw new ThxHestiaError('Resultado de exclusão não confirmado. Confira no painel antes de repetir.');
        return ['message'=>'Conta FTP excluída. Os arquivos do domínio foram mantidos.','accounts'=>$after];
    }
    if (!isset($after[$name]) || $after[$name]['path']!==$path) throw new ThxHestiaError('Resultado ou diretório FTP divergente. Confira no Hestia antes de repetir.');
    return ['message'=>$action==='create'?'Conta FTP registrada. Teste o FTPS antes do deploy.':'Nova senha FTP definida.',
        'login'=>$name,'password'=>$password,'path'=>$path,'remote'=>$after[$name]['remote'],'host'=>$ctx['host'],'plainhost'=>$ctx['domain'],'accounts'=>$after];
}
function thxHestiaAdminFtpPage(int $id,object $admin): void
{
    ini_set('display_errors','0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ((int)($admin->roleid??0)!==1 || !in_array($method,['GET','POST'],true)) {http_response_code(403);echo 'Acesso administrativo necessário.';return;}
    try {
        $ctx=thxHestiaAdminServiceContext($id);
        $tokenKey='thx_hestia_ftp_csrf_'.$id;
        if ($method==='POST'){
            header('Content-Type: application/json; charset=UTF-8');
            $token=$_SESSION[$tokenKey]??'';
            if (!is_string($token)||$token===''||!is_string($_POST['csrf']??null)||!hash_equals($token,$_POST['csrf'])) throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
            // Reload the bound identity inside the operation lock before a write.
            $out=thxHestiaAdminLocked($ctx,fn()=>thxHestiaFtpAction(thxHestiaAdminServiceContext($id),$_POST));
            echo json_encode(['success'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);return;
        }
        $list=thxHestiaFtpList($ctx);
        if (!is_string($_SESSION[$tokenKey]??null)) $_SESSION[$tokenKey]=bin2hex(random_bytes(32));
        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='hestia-resources-core.php?id='.$id.'&section=ftp';
        ?>
        <div id="thx-hestia-ftp" data-url="<?=$esc($url)?>" data-token="<?=$esc($_SESSION[$tokenKey])?>">
            <h4>Contas FTP adicionais <small><?=$esc($ctx['domain'])?> · HestiaCP</small></h4>
            <p><strong>FTPS recomendado:</strong> <?=$esc($ctx['host'])?> · FTP explícito sobre TLS · porta 21.<br><strong>FTP simples (sem criptografia):</strong> <?=$esc($ctx['domain'])?> · porta 21.<br>Use o diretório remoto indicado para o deploy; a raiz virtual é protegida.</p>
            <div id="thx-ftp-result" role="status"></div>
            <div id="thx-ftp-credentials" class="well well-sm" style="display:none">
                <label>Dados da nova credencial (exibidos uma vez)</label>
                <textarea class="form-control" rows="6" readonly></textarea>
                <button type="button" class="btn btn-default btn-sm" data-action="copy"><i class="fa fa-copy"></i> Copiar</button>
                <button type="button" class="btn btn-default btn-sm" data-action="clear">Ocultar</button>
            </div>
            <table class="table table-striped table-condensed">
                <thead><tr><th>Usuário</th><th>Pasta do domínio</th><th>Diretório remoto FTP</th><th>Ações</th></tr></thead>
                <tbody id="thx-ftp-rows"><?php foreach($list as $name=>$r): ?>
                    <tr><td><?=$esc($name)?></td><td><?=$esc($r['path'])?></td><td><code><?=$esc($r['remote'])?></code></td><td><button type="button" class="btn btn-default btn-xs" data-action="password" data-name="<?=$esc($name)?>" title="Gerar nova senha FTP">Nova senha</button> <button type="button" class="btn btn-danger btn-xs" data-action="delete" data-name="<?=$esc($name)?>" title="Excluir acesso FTP, mantendo os arquivos">Excluir</button></td></tr>
                <?php endforeach; ?></tbody>
            </table>
            <div class="well well-sm">
                <h4>Criar conta FTP</h4>
                <div class="form-group"><label>Usuário</label><div class="input-group"><span class="input-group-addon"><?=$esc($ctx['username'])?>_</span><input type="text" class="form-control" id="thx-ftp-name" maxlength="<?=max(0,31-strlen($ctx['username']))?>" autocomplete="off"></div></div>
                <div class="form-group"><label>Diretório relativo ao domínio</label><input type="text" class="form-control" id="thx-ftp-path" value="/" maxlength="160" autocomplete="off"><small>/ = raiz do domínio (padrão); public_html = somente pasta pública; /teste = pasta específica. O FTP permanece isolado no diretório escolhido.</small></div>
                <p class="help-block">Diretório remoto FTP: <code id="thx-ftp-remote-preview" data-prefix="<?=$esc($ctx['username'])?>_">/home/<?=$esc($ctx['username'])?>_…/</code></p>
                <button type="button" class="btn btn-success" data-action="create">Criar conta</button>
            </div>
        </div>
        <script>
        (function($){
            var $root=$("#thx-hestia-ftp"), token=$root.attr("data-token"), url=$root.attr("data-url"), busy=false, armed=null;
            if(!$root.length)return;
            function message(s,ok){$root.find("#thx-ftp-result").attr("class","alert alert-"+(ok?"success":"danger")).text(s);}
            function clear(){ $root.find("#thx-ftp-credentials textarea").val("");$root.find("#thx-ftp-credentials").hide(); }
            function reset(){if(armed){armed.text(armed.attr("data-label")).removeClass("btn-warning");armed=null;}}
            function render(rows){var t=$root.find("#thx-ftp-rows").empty();Object.keys(rows||{}).forEach(function(n){
                var r=rows[n], tr=$("<tr>");tr.append($("<td>").text(n),$("<td>").text(r.path),$("<td>").append($("<code>").text(r.remote)));
                tr.append($("<td>").append($("<button>",{type:"button",class:"btn btn-default btn-xs","data-action":"password","data-name":n}).text("Nova senha").attr("title","Gerar nova senha FTP")," ",$("<button>",{type:"button",class:"btn btn-danger btn-xs","data-action":"delete","data-name":n,title:"Excluir acesso FTP, mantendo os arquivos"}).text("Excluir")));t.append(tr);
            });}
            function preview(){
                var p=$root.find("#thx-ftp-remote-preview"),n=$root.find("#thx-ftp-name").val()||"";
                p.text("/home/"+p.attr("data-prefix")+(/^[a-z0-9][a-z0-9_-]{0,29}$/.test(n)?n:"…")+"/");
            }
            $root.off(".thxFtp").on("input.thxFtp","#thx-ftp-name",preview).on("click.thxFtp","button[data-action]",function(){
                if(busy)return;var b=$(this),a=b.attr("data-action"),name=b.attr("data-name");
                if(a==="clear"){clear();return;}
                if(a==="copy"){var x=$root.find("#thx-ftp-credentials textarea")[0];if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(x.value).then(function(){message("Dados copiados.",true);},function(){x.select();});}else{x.select();document.execCommand("copy");}return;}
                if((a==="password"||a==="delete") && (!armed||armed[0]!==b[0])){reset();b.attr("data-label",b.text()).text("Confirma?").addClass("btn-warning");armed=b;return;}
                reset();clear();busy=true;$root.find("button").prop("disabled",true);
                var data={csrf:token,action:a,name:a==="create"?$root.find("#thx-ftp-name").val():name,path:$root.find("#thx-ftp-path").val(),confirm:name||""};
                $.ajax({url:url,method:"POST",data:data,dataType:"json",cache:false,timeout:60000}).done(function(r){
                    if(!r.success){message(r.message||"Operação não confirmada.",false);return;}
                    render(r.accounts);message(r.message,true);
                    if(a==="delete")return;
                    var cred=["FTPS recomendado: "+r.host+" (FTP explícito sobre TLS, porta 21)","FTP simples (sem criptografia): "+r.plainhost+" (porta 21)","Usuário: "+r.login,"Senha: "+r.password,"Diretório remoto: "+r.remote].join("\n");
                    $root.find("#thx-ftp-credentials textarea").val(cred);$root.find("#thx-ftp-credentials").show();
                    if(a==="create"){$root.find("#thx-ftp-name").val("");$root.find("#thx-ftp-path").val("/");preview();}
                }).fail(function(){message("Não foi possível confirmar o resultado. Reabra a lista antes de repetir.",false);}).always(function(){busy=false;$root.find("button").prop("disabled",false);});
            });
            $root.closest(".modal").one("hidden.bs.modal",clear);
        })(jQuery);
        </script>
        <?php
    } catch(Throwable $e) {
        $message=$e instanceof ThxHestiaError?$e->getMessage():'Não foi possível consultar ou alterar o FTP. Confira antes de repetir.';
        if ($method==='POST'){header('Content-Type: application/json; charset=UTF-8');echo json_encode(['success'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);}
        else echo '<div class="alert alert-danger">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div>';
    }
}

