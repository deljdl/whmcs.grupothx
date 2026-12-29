<?php
if (!defined('WHMCS')) {http_response_code(404);exit;}
require_once __DIR__.'/admin-service.php';

// Account-specific native limits. No shared-package writes, shell, resource
// quotas, generic config setter or billing operation is exposed.
function thxHestiaLimitFields(): array
{
    return [
        'MAIL_ACCOUNTS'=>['Contas de e-mail','Máximo por domínio de e-mail.'],
        'DATABASES'=>['Bancos de dados SQL','Quantidade máxima de bancos na hospedagem.'],
        'WEB_DOMAINS'=>['Domínios web','Inclui domínios adicionais e subdomínios criados como sites.'],
        'WEB_ALIASES'=>['Aliases de domínio','Número máximo de aliases por domínio web; www também conta.'],
        'MAIL_DOMAINS'=>['Domínios de e-mail','Quantidade de domínios que podem possuir contas de e-mail.'],
        'DNS_DOMAINS'=>['Zonas DNS','Quantidade máxima de zonas DNS da hospedagem.'],
        'DNS_RECORDS'=>['Registros DNS','Quantidade máxima por zona DNS.'],
        'CRON_JOBS'=>['Tarefas cron','Quantidade máxima de tarefas agendadas.'],
    ];
}
function thxHestiaLimitValue($value,bool $rate=false): string
{
    if (!is_string($value)) throw new ThxHestiaError('Informe um limite válido.');
    if (($rate && $value==='system') || (!$rate && $value==='unlimited')) return $value;
    if (!preg_match('/^(?:0|[1-9][0-9]{0,8})$/D',$value)) throw new ThxHestiaError('Informe um número inteiro válido.');
    return $value;
}
function thxHestiaDomainRateValue($value): string
{
    if ($value==='unlimited') return $value;
    if (!is_string($value)||!preg_match('/^(?:[1-9][0-9]{0,5}|1000000)$/D',$value)) throw new ThxHestiaError('Informe um limite total entre 1 e 1.000.000 destinatários por hora ou marque sem teto total.');
    return $value;
}
function thxHestiaLimitsBinding(array $ctx,array $row): array
{
    return ['serviceid'=>$ctx['serviceid'],'serverid'=>$ctx['serverid'],'username'=>$ctx['username'],'domain'=>$ctx['domain'],
        'package'=>$row['PACKAGE'],'date'=>$row['DATE'],'time'=>$row['TIME']];
}
function thxHestiaLimitsRead(#[\SensitiveParameter] array $ctx): array
{
    $row=thxHestiaRead($ctx,'v-thx-list-user-limits',[$ctx['username'],$ctx['domain'],'json'],$ctx['username']);
    if (!$row || ($row['PACKAGE']??null)!==($ctx['remote_user']['PACKAGE']??null)
        || ($row['DATE']??null)!==($ctx['remote_user']['DATE']??null)
        || ($row['TIME']??null)!==($ctx['remote_user']['TIME']??null)) {
        throw new ThxHestiaError('Identidade da hospedagem ou pacote não confirmado.');
    }
    $values=[];$usage=[];
    foreach(thxHestiaLimitFields() as $key=>$label){
        $values[$key]=thxHestiaLimitValue($row[$key]??null);
        $n=thxHestiaLimitValue($row['U_'.$key]??null);
        if($n==='unlimited')throw new ThxHestiaError('Uso atual não confirmado.');
        $usage[$key]=$n;
    }
    $rateSupported=($row['MAIL_RATE_SUPPORTED']??null)==='yes';
    $rate=$row['MAIL_RATE_LIMIT']??null;
    if($rate==='')$rate='system';
    $rate=is_string($rate)&&($rate==='system'||preg_match('/^(?:0|[1-9][0-9]{0,8})$/D',$rate))?$rate:null;
    if($rateSupported){
        if($rate===null)throw new ThxHestiaError('Limite de envio atual não confirmado.');
        $values['MAIL_RATE_LIMIT']=$rate;
    }
    // The total is an independently managed SMTP policy, not the Hestia
    // native per-mailbox package value. Older/unconfigured servers remain usable.
    $domainRateSupported=false;
    try {
        $total=thxHestiaRead($ctx,'v-thx-list-domain-smtp-rate',[$ctx['username'],$ctx['domain'],'json'],$ctx['domain']);
        if (is_array($total)&&($total['SUPPORTED']??null)==='yes'
            &&($total['USER']??null)===$ctx['username']&&($total['DATE']??null)===$row['DATE']&&($total['TIME']??null)===$row['TIME']) {
            $values['DOMAIN_SMTP_RATE']=thxHestiaDomainRateValue($total['RATE_LIMIT']??null);
            $domainRateSupported=true;
        }
    } catch (Throwable $ignored) { /* No edit without an authoritative read. */ }
    $backups=$row['BACKUPS']??null;
    $backupUsage=$row['U_BACKUPS']??null;
    return ['binding'=>thxHestiaLimitsBinding($ctx,$row),'values'=>$values,'usage'=>$usage,'rate'=>$rate,'rateSupported'=>$rateSupported,'domainRateSupported'=>$domainRateSupported,
        'rateEffective'=>is_string($row['MAIL_RATE_EFFECTIVE']??null)?$row['MAIL_RATE_EFFECTIVE']:null,'backups'=>is_string($backups)?$backups:null,'backupUsage'=>is_string($backupUsage)?$backupUsage:null];
}
function thxHestiaLimitsPlan(array $snapshot,array $current,$requested): array
{
    if($snapshot['binding']!==$current['binding']||$snapshot['values']!==$current['values']){
        throw new ThxHestiaError('Configurações alteradas desde a abertura. Reabra o módulo antes de salvar.');
    }
    $values=$current['values'];
    if(!is_array($requested)||count($values)!==count($requested)||array_diff_key($values,$requested)||array_diff_key($requested,$values)){
        throw new ThxHestiaError('Configuração incompleta ou campo não permitido.');
    }
    $plan=[];
    foreach($values as $key=>$old){
        $new=$key==='DOMAIN_SMTP_RATE'?thxHestiaDomainRateValue($requested[$key]):thxHestiaLimitValue($requested[$key],$key==='MAIL_RATE_LIMIT');
        if($new===$old)continue;
        if(!in_array($key,['MAIL_RATE_LIMIT','DOMAIN_SMTP_RATE'],true)&&$new!=='unlimited'&&(int)$new<(int)$current['usage'][$key]) {
            throw new ThxHestiaError(thxHestiaLimitFields()[$key][0].': o novo limite é inferior ao uso atual.');
        }
        $plan[$key]=[$old,$new];
    }
    return $plan;
}
function thxHestiaLimitsApply(#[\SensitiveParameter] array $ctx,array $snapshot,$requested): array
{
    $current=thxHestiaLimitsRead($ctx);
    $plan=thxHestiaLimitsPlan($snapshot,$current,$requested);
    if(!$plan)return ['success'=>true,'message'=>'Nenhuma configuração alterada.','state'=>$current,'confirmed'=>[]];
    $confirmed=[];$failure=null;
    foreach($plan as $key=>[$old,$new]){
        try{
            $r=$key==='DOMAIN_SMTP_RATE'
                ?thxHestiaTransport($ctx,'v-thx-change-domain-smtp-rate',[$ctx['username'],$ctx['domain'],$old,$new,$current['binding']['date'],$current['binding']['time']],false)
                :thxHestiaTransport($ctx,'v-thx-change-user-limit',[$ctx['username'],$ctx['domain'],$key,$old,$new,$current['binding']['date'],$current['binding']['time']],false);
            if($r['code']!==0){
                $msg=match($r['code']){
                    8=>'Limite inferior ao uso existente.',
                    9,10=>'Alteração recusada por proteção da conta ou configuração.',
                    14=>'Não foi possível confirmar a alteração com segurança.',
                    default=>thxHestiaCode($r['code'])
                };
                throw new ThxHestiaError($msg);
            }
            $confirmed[]=$key;
        }catch(Throwable $e){
            $label=match($key){'MAIL_RATE_LIMIT'=>'E-mails por hora / caixa','DOMAIN_SMTP_RATE'=>'Destinatários por hora / domínio',default=>thxHestiaLimitFields()[$key][0]};
            $failure=$label.': '.($e instanceof ThxHestiaError?$e->getMessage():'Resultado não confirmado.');
            break;
        }
    }
    // Remote helper verifies each write. Read the final state once; a timeout
    // is never retried automatically, and the form must be reopened if a
    // post-write read fails.
    try{
        $after=thxHestiaLimitsRead($ctx);
        if($after['binding']!==$current['binding'])throw new ThxHestiaError('Identidade alterada.');
        foreach($confirmed as $key){
            if(($after['values'][$key]??null)!==$plan[$key][1])throw new ThxHestiaError('Resultado divergente.');
        }
        if(!$failure){
            foreach($current['values'] as $key=>$old){
                if(($after['values'][$key]??null)!==($plan[$key][1]??$old))throw new ThxHestiaError('Outro limite mudou durante a operação.');
            }
        }
    }catch(Throwable $e){
        return ['success'=>false,'message'=>'Não foi possível confirmar o estado final. Reabra o módulo e confira os valores antes de repetir.','state'=>null,'confirmed'=>$confirmed];
    }
    if($failure)return ['success'=>false,'message'=>count($confirmed).' alteração(ões) confirmada(s). '.$failure.' Confira os valores atuais antes de repetir.','state'=>$after,'confirmed'=>$confirmed];
    return ['success'=>true,'message'=>'Configurações da hospedagem salvas. O pacote padrão e a cobrança não foram alterados.','state'=>$after,'confirmed'=>$confirmed];
}
function thxHestiaLimitsToken(int $id,object $admin,array $state): string
{
    $token=bin2hex(random_bytes(32));
    $_SESSION['thx_hestia_package_'.$id]=['csrf'=>$token,'admin'=>(int)($admin->id??0),'expires'=>time()+900,'snapshot'=>$state];
    return $token;
}
function thxHestiaAdminPackagePage(int $id,object $admin): void
{
    $method=$_SERVER['REQUEST_METHOD']??'';
    if((int)($admin->roleid??0)!==1||(int)($admin->id??0)<1||!in_array($method,['GET','POST'],true)){http_response_code(403);echo 'Acesso administrativo necessário.';return;}
    header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
    $key='thx_hestia_package_'.$id;
    try{
        $ctx=thxHestiaAdminServiceContext($id);
        if($method==='POST'){
            header('Content-Type: application/json; charset=UTF-8');
            $saved=$_SESSION[$key]??null;
            if(!is_array($saved)||($saved['admin']??null)!==(int)($admin->id??0)||($saved['expires']??0)<time()
                ||!is_string($_POST['csrf']??null)||!is_string($saved['csrf']??null)||!hash_equals($saved['csrf'],$_POST['csrf']))throw new ThxHestiaError('Sessão expirada. Reabra o módulo.');
            unset($_SESSION[$key]);
            $out=thxHestiaAdminLocked($ctx,fn()=>thxHestiaLimitsApply(thxHestiaAdminServiceContext($id),$saved['snapshot'],$_POST['limits']??null));
            if(is_array($out['state']??null))$out['csrf']=thxHestiaLimitsToken($id,$admin,$out['state']);
            if(!empty($out['confirmed'])&&function_exists('logActivity'))try{logActivity('THX Hestia limites da hospedagem '.$id.': '.implode(', ',$out['confirmed']));}catch(Throwable $ignored){}
            echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);return;
        }
        $state=thxHestiaLimitsRead($ctx);
        $token=thxHestiaLimitsToken($id,$admin,$state);
        $esc=static fn($x)=>htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='hestia-resources-core.php?id='.$id.'&section=package';
        $fields=thxHestiaLimitFields();
        if($state['rateSupported'])$fields['MAIL_RATE_LIMIT']=['E-mails por hora / caixa','Limite padrão de envio para cada caixa do domínio. Exceções individuais continuam valendo; 0 bloqueia as caixas que herdam o padrão.'];
        if($state['domainRateSupported'])$fields['DOMAIN_SMTP_RATE']=['Destinatários por hora / domínio','Teto compartilhado entre todas as caixas deste domínio, para SMTP autenticado. A contagem considera cada destinatário e usa a média móvel do Exim.'];
        ?>
        <div id="thx-package" data-url="<?=$esc($url)?>" data-token="<?=$esc($token)?>">
          <div class="panel panel-default"><div class="panel-body">
            <h4 style="margin-top:0"><i class="fa fa-cogs"></i> Configurações da conta: <?=$esc($ctx['domain'])?> (<?=$esc($ctx['username'])?>)</h4>
            <p class="text-muted" style="margin-bottom:0">Pacote atual: <strong><?=$esc($state['binding']['package'])?></strong>. As alterações são exclusivas deste cliente. O espaço em disco e a cobrança continuam no módulo de disco.</p>
          </div></div>
          <div class="panel panel-default"><div class="panel-body">
            <h4>Dados da conta</h4>
            <form id="thx-package-form" autocomplete="off">
            <div class="row" style="display:flex;flex-wrap:wrap">
              <?php foreach($fields as $field=>$label):
                $val=$state['values'][$field];$isTotal=$field==='DOMAIN_SMTP_RATE';$special=$field==='MAIL_RATE_LIMIT'?'system':'unlimited';
                $isSpecial=$val===$special;?>
              <div class="col-xs-12 col-sm-6 col-md-3 form-group" style="margin-bottom:22px" data-field="<?=$esc($field)?>" data-special="<?=$esc($special)?>">
                <label for="thx-package-<?=$esc($field)?>"><?=$esc($label[0])?> <i class="fa fa-question-circle text-muted" title="<?=$esc($label[1])?>"></i></label>
                <input id="thx-package-<?=$esc($field)?>" class="form-control" type="number" min="<?=$isTotal?'1':'0'?>" max="<?=$isTotal?'1000000':'999999999'?>" step="1" <?=$isSpecial?'disabled':''?> value="<?=$isSpecial?'':$esc($val)?>" required>
                <label style="font-weight:normal;margin-top:5px"><input type="checkbox" <?=$isSpecial?'checked':''?>> <?=$field==='MAIL_RATE_LIMIT'?'Herdar do servidor':($isTotal?'Sem teto total':'Ilimitado')?></label>
                <?php if($isTotal): ?><small class="text-muted" style="display:block">Total de todas as caixas · SMTP autenticado</small><?php endif; ?>
                <?php if(isset($state['usage'][$field])): ?><small class="text-muted" style="display:block">Em uso: <span data-used><?=$esc($state['usage'][$field])?></span></small><?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
            <?php if(!$state['rateSupported']): ?><p class="text-muted">E-mails por hora / caixa: <strong><?=$esc($state['rate']==='system'?('Padrão do servidor'.($state['rateEffective']!==null&&$state['rateEffective']!=='unavailable'?' ('.$state['rateEffective'].')':'')):($state['rate']??'Não disponível'))?></strong> (consulta; ajuste protegido ainda não disponível).</p><?php endif;?>
            <?php if(!$state['domainRateSupported']): ?><p class="text-muted">Destinatários por hora / domínio: <strong>Não disponível para edição neste servidor.</strong></p><?php endif; ?>
            <?php if($state['backups']!==null): ?><p class="text-muted">Backups configurados: <strong><?=$esc($state['backups'])?></strong> (retenção definida pelo pacote nativo).</p><?php endif;?>
            <p class="text-muted">FTP: o limite da Central do Cliente é configurado no produto; o painel nativo não oferece limite por pacote equivalente. Limites de aliases, contas de e-mail e registros DNS são por domínio; o uso mostra o maior número em um domínio.</p>
            <button type="submit" class="btn btn-primary" id="thx-package-save"><i class="fa fa-save"></i> Salvar configurações</button>
            <button type="button" class="btn btn-success" id="thx-package-copy"><i class="fa fa-whatsapp"></i> Copiar dados para WhatsApp</button>
            <p class="text-warning" style="margin-top:12px">Reatribuir ou atualizar o pacote no painel nativo pode reaplicar os limites padrão.</p>
            <div id="thx-package-result" role="status" aria-live="polite"></div>
            </form>
          </div></div>
        </div>
        <script>
        (function($){
          var root=$("#thx-package"),form=root.find("#thx-package-form"),busy=false,blocked=false,initial={};
          if(!root.length)return;
          function current(){var out={};root.find("[data-field]").each(function(){var x=$(this);out[x.attr("data-field")]=x.find("input[type=checkbox]").prop("checked")?x.attr("data-special"):String(x.find("input[type=number]").val());});return out;}
          initial=current();
          function result(message,ok){root.find("#thx-package-result").attr("class","alert alert-"+(ok?"success":"danger")).text(message);}
          function render(state){
            root.find("[data-field]").each(function(){var x=$(this),key=x.attr("data-field"),value=state.values[key],isSpecial=value===x.attr("data-special");x.find("input[type=checkbox]").prop("checked",isSpecial);x.find("input[type=number]").val(isSpecial?"":value).prop("disabled",isSpecial);if(state.usage&&Object.prototype.hasOwnProperty.call(state.usage,key))x.find("[data-used]").text(state.usage[key]);});
            initial=current();
          }
          root.on("change","[data-field] input[type=checkbox]",function(){var x=$(this).closest("[data-field]"),n=x.find("input[type=number]");n.prop("disabled",this.checked);if(!this.checked&&!n.val()&&x.attr("data-field")!=="DOMAIN_SMTP_RATE")n.val("0");});
          form.on("submit",function(e){
            e.preventDefault();if(busy||blocked)return;var values=current();
            if(JSON.stringify(values)===JSON.stringify(initial)){result("Nenhuma configuração alterada.",true);return;}
            busy=true;root.find("button").prop("disabled",true);
            $.ajax({url:root.attr("data-url"),method:"POST",data:{csrf:root.attr("data-token"),limits:values},dataType:"json",cache:false,timeout:180000}).done(function(r){
              result(r.message||"Operação não confirmada.",!!r.success);if(r.state&&r.csrf){root.attr("data-token",r.csrf);render(r.state);}else blocked=true;
            }).fail(function(){blocked=true;result("Resultado não confirmado. Reabra o módulo antes de repetir.",false);}).always(function(){busy=false;root.find("button").prop("disabled",blocked);});
          });
          root.find("#thx-package-copy").on("click",function(){
            var lines=["Configurações da hospedagem <?=$esc($ctx['domain'])?>"];root.find("[data-field]").each(function(){var x=$(this),key=x.attr("data-field"),value=initial[key];lines.push(x.find("label").first().text().trim()+": "+(value==="unlimited"?"Ilimitado":value==="system"?"Padrão do servidor":value));});
            var str=lines.join("\n");if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(str).then(function(){result("Dados copiados.",true);},function(){result("Não foi possível copiar.",false);});}else{var t=$("<textarea>").val(str).appendTo(root);t[0].select();var ok=document.execCommand("copy");t.remove();result(ok?"Dados copiados.":"Não foi possível copiar.",ok);}
          });
        })(jQuery);
        </script>
        <?php
    }catch(Throwable $e){
        $message=$e instanceof ThxHestiaError?$e->getMessage():'Não foi possível consultar as configurações da hospedagem.';
        if($method==='POST'){header('Content-Type: application/json; charset=UTF-8');echo json_encode(['success'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);}
        else echo '<div class="alert alert-danger">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').' Atualize o Monitor e reabra o módulo.</div>';
    }
}
