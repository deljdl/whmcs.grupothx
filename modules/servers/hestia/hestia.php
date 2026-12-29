<?php
/**
 * THX HestiaCP provisioning (modern access keys, HTTPS only).
 *
 * Pilot setup: create a product text custom field called
 * "THX Hestia ownership v1", Admin Only, not shown on order/invoice.
 * Do not enable automated provisioning until the isolated lab is validated.
 */
if (!defined('WHMCS')) {
    http_response_code(404);
    exit;
}

final class ThxHestiaError extends RuntimeException {}

function hestia_MetaData(): array
{
    return ['DisplayName'=>'HestiaCP (THX)','APIVersion'=>'1.1','RequiresServer'=>true,
        'DefaultNonSSLPort'=>'8083','DefaultSSLPort'=>'8083'];
}

function hestia_ConfigOptions(): array
{
    // Keep option indices of the old module; SSH is controlled by Hestia packages.
    return [
        'Package Name'=>['Type'=>'text','Default'=>'default'],
        'SSH Access'=>['Type'=>'yesno','Description'=>'Legado: deixe desmarcado. Configure o acesso SSH no pacote Hestia.'],
        'IP Address (optional)'=>['Type'=>'text','Description'=>'IPv4 do domínio; por padrão, usa o IPv4 do servidor atribuído.'],
        'Gerenciamento pelo cliente'=>['Type'=>'yesno','Description'=>'Habilitar e-mail, FTP e bancos na Central do Cliente (somente titular).'],
        'Limite de FTP adicionais (cliente)'=>['Type'=>'text','Default'=>'1','Description'=>'Máximo de contas FTP adicionais que o cliente pode criar; de 0 a 20.'],
    ];
}

function thxHestiaId($value): int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string) $value)
        || (int) $value <= 0) throw new ThxHestiaError('Identificador de serviço ou servidor inválido.');
    return (int) $value;
}

function thxHestiaOn($value): bool
{
    return in_array($value,[true,1,'1','on','yes'],true);
}

function thxHestiaHost($value): string
{
    if (!is_string($value) || trim($value) !== $value || strlen($value)>253
        || !str_contains($value,'.') || !filter_var($value,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        || filter_var($value,FILTER_VALIDATE_IP) || !preg_match('/[.][a-z][a-z0-9-]*$/iD',$value) || str_ends_with($value,'.')) {
        throw new ThxHestiaError('Informe um hostname ou domínio DNS válido, sem protocolo, caminho ou porta.');
    }
    return strtolower($value);
}

function thxHestiaIPv4($value): string
{
    if (!is_string($value) || !filter_var($value,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) {
        throw new ThxHestiaError('Informe um IPv4 válido para o servidor ou domínio.');
    }
    return $value;
}

function thxHestiaPort($value): int
{
    if ($value === null || $value === '') return 8083;
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,4}$/D',(string) $value)
        || (int) $value > 65535) throw new ThxHestiaError('Porta do Hestia inválida.');
    return (int) $value;
}

function thxHestiaUser($value): string
{
    if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_-]{0,28}[a-z0-9]$/D',$value)
        || in_array($value,['root','admin','sudo','mysql','mysql_upgrade','aria','aria_log','ib','ib_buffer',
            'ddl','ddl_recovery','performance','www-data','hestia','nobody','daemon'],true)) {
        throw new ThxHestiaError('Nome de usuário inválido ou reservado.');
    }
    return $value;
}

function thxHestiaPackage($value): string
{
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,64}$/D',$value)
        || str_contains($value,'..')) throw new ThxHestiaError('Informe um pacote Hestia válido.');
    return $value;
}

function thxHestiaPassword(#[\SensitiveParameter] $value): string
{
    if (!is_string($value) || !preg_match('/^[\x21-\x7E]{8,128}$/D',$value)) {
        throw new ThxHestiaError('A senha deve ter de 8 a 128 caracteres ASCII imprimíveis, sem espaços.');
    }
    return $value;
}

function thxHestiaServer(#[\SensitiveParameter] array $params): array
{
    if (!thxHestiaOn($params['serversecure'] ?? false)) {
        throw new ThxHestiaError('Ative a conexão segura SSL no cadastro do servidor Hestia.');
    }
    $host = thxHestiaHost($params['serverhostname'] ?? null);
    $ip = thxHestiaIPv4($params['serverip'] ?? null);
    $port = thxHestiaPort($params['serverport'] ?? null);
    $hash = $params['serveraccesshash'] ?? null;
    if (!is_string($hash) || !preg_match('/^([A-Za-z0-9]{20}):([A-Za-z0-9_=-]{40})$/D',trim($hash),$m)) {
        throw new ThxHestiaError('Configure o Access Hash moderno do servidor: ACCESS_KEY:SECRET_KEY. Senha de administrador não é utilizada.');
    }
    return ['host'=>$host,'ip'=>$ip,'port'=>$port,'key'=>$m[1],'secret'=>$m[2]];
}

function thxHestiaOwnershipField(int $pid): void
{
    // WHMCS serviceProperties is per-service, backed by a product custom field.
    // Require a pre-existing, unique admin-only field so it never auto-creates
    // a customer-editable property with this name.
    $fields = \WHMCS\Database\Capsule::table('tblcustomfields')->where('type','product')
        ->where('relid',$pid)->where('fieldname','THX Hestia ownership v1')
        ->get(['fieldname','fieldtype','adminonly','showorder','showinvoice']);
    if (count($fields) !== 1) throw new ThxHestiaError('Configure o campo interno de propriedade Hestia no produto.');
    $f = $fields[0];
    if ($f->fieldname !== 'THX Hestia ownership v1' || $f->fieldtype !== 'text'
        || !thxHestiaOn($f->adminonly) || thxHestiaOn($f->showorder) || thxHestiaOn($f->showinvoice)) {
        throw new ThxHestiaError('O campo THX Hestia ownership v1 deve ser texto, somente administrador, fora do pedido e da fatura.');
    }
}

function thxHestiaContext(#[\SensitiveParameter] array $params): array
{
    if (!thxHestiaOn($params['server'] ?? false) || ($params['producttype'] ?? null) !== 'hostingaccount') {
        throw new ThxHestiaError('O serviço de hospedagem precisa estar atribuído a um servidor Hestia.');
    }
    $ctx = thxHestiaServer($params);
    $ctx['serviceid'] = thxHestiaId($params['serviceid'] ?? null);
    $ctx['serverid'] = thxHestiaId($params['serverid'] ?? null);
    $ctx['pid'] = thxHestiaId($params['pid'] ?? null);
    $ctx['username'] = thxHestiaUser($params['username'] ?? null);
    if (strtolower((string) ($params['serverusername'] ?? '')) === $ctx['username']) {
        throw new ThxHestiaError('O usuário de hospedagem não pode ser a conta administrativa do servidor.');
    }
    $ctx['domain'] = thxHestiaHost($params['domain'] ?? null);
    $model = $params['model'] ?? null;
    if (!is_object($model) || !is_callable([$model,'getKey']) || !is_callable([$model,'getTable'])
        || $model->getTable() !== 'tblhosting' || thxHestiaId($model->getKey()) !== $ctx['serviceid']) {
        throw new ThxHestiaError('Modelo do serviço WHMCS não conferiu.');
    }
    $props = $model->serviceProperties;
    if (!is_object($props) || !is_callable([$props,'get']) || !is_callable([$props,'save'])) {
        throw new ThxHestiaError('Propriedades do serviço WHMCS indisponíveis.');
    }
    $row = \WHMCS\Database\Capsule::table('tblhosting')->where('id',$ctx['serviceid'])
        ->first(['id','server','packageid','username','domain']);
    if (!$row || (int) $row->server !== $ctx['serverid'] || (int) $row->packageid !== $ctx['pid']
        || $row->username !== $ctx['username'] || strtolower((string) $row->domain) !== $ctx['domain']) {
        throw new ThxHestiaError('Servidor, produto, usuário ou domínio do serviço WHMCS não conferem. Salve a atribuição antes de executar.');
    }
    thxHestiaOwnershipField($ctx['pid']);
    $ctx['props'] = $props;
    return $ctx;
}

function thxHestiaPackageOptions(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $ctx): array
{
    if (thxHestiaOn($params['configoption2'] ?? false)) {
        throw new ThxHestiaError('Desmarque a opção SSH legada e controle o shell pelo pacote Hestia.');
    }
    $package = thxHestiaPackage($params['configoption1'] ?? null);
    $domainIp = $params['configoption3'] ?? '';
    return [$package,$domainIp === '' || $domainIp === null ? $ctx['ip'] : thxHestiaIPv4($domainIp)];
}

function thxHestiaTransport(#[\SensitiveParameter] array $ctx, string $command,
    #[\SensitiveParameter] array $args, bool $json): array
{
    // Fixed command/argument counts, no caller-supplied API command;
    // the API key on Hestia must use the same restricted command profile.
    $allowed = [
        'v-list-user'=>[2,true], 'v-list-web-domain'=>[3,true],
        'v-list-dns-domain'=>[3,true], 'v-list-mail-domain'=>[3,true],
        'v-add-user'=>[5,false], 'v-add-domain'=>[3,false],
        'v-schedule-letsencrypt-domain'=>[2,false],
        'v-suspend-user'=>[1,false], 'v-unsuspend-user'=>[1,false],
        'v-change-user-package'=>[2,false], 'v-change-user-password'=>[2,false],
        'v-delete-user'=>[1,false],
        'v-list-mail-accounts'=>[3,true], 'v-list-mail-account'=>[4,true],
        'v-add-mail-account'=>[5,false], 'v-delete-mail-account'=>[3,false],
        'v-change-mail-account-password'=>[4,false], 'v-change-mail-account-quota'=>[4,false],
        'v-change-mail-account-rate-limit'=>[4,false],
        'v-add-web-domain-ftp'=>[5,false], 'v-change-web-domain-ftp-password'=>[4,false], 'v-thx-delete-web-domain-ftp'=>[3,false],
        'v-list-databases'=>[2,true], 'v-add-database'=>[5,false],
        'v-change-database-password'=>[3,false], 'v-delete-database'=>[2,false],
        'v-thx-list-domain-smtp-rate'=>[3,true], 'v-thx-change-domain-smtp-rate'=>[6,false],
        'v-thx-list-user-limits'=>[3,true], 'v-thx-change-user-limit'=>[7,false],
        'v-thx-list-user-disk-quota'=>[2,true], 'v-thx-change-user-disk-quota'=>[5,false],
    ];
    $initialQuota = $command==='v-thx-change-user-disk-quota' && !$json && count($args)===6 && ($args[5]??null)==='initial';
    if (!$initialQuota && ($allowed[$command] ?? null) !== [count($args),$json]) {
        throw new ThxHestiaError('Comando API não autorizado pelo módulo.');
    }
    $post = ['access_key'=>$ctx['key'],'secret_key'=>$ctx['secret'],
        'returncode'=>$json ? 'no' : 'yes','cmd'=>$command];
    foreach ($args as $i=>$arg) {
        if (!is_string($arg) || strlen($arg)>256 || preg_match('/[\x00\r\n]/',$arg)) {
            throw new ThxHestiaError('Argumento API inválido.');
        }
        $post['arg'.($i+1)] = $arg;
    }
    $curl = curl_init();
    if ($curl === false) throw new ThxHestiaError('Não foi possível iniciar a conexão Hestia.');
    $body = '';
    $exitHeaders = [];
    try {
        $options = [
            CURLOPT_URL=>'https://'.$ctx['host'].':'.$ctx['port'].'/api/',
            CURLOPT_RESOLVE=>[$ctx['host'].':'.$ctx['port'].':'.$ctx['ip']],
            CURLOPT_PROXY=>'',
            CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>http_build_query($post,'','&',PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_MAXREDIRS=>0,
            CURLOPT_CONNECTTIMEOUT=>8,
            CURLOPT_TIMEOUT=>60,
            CURLOPT_NOSIGNAL=>true,
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HEADERFUNCTION=>static function ($ch,string $line) use (&$exitHeaders): int {
                if (preg_match('~^HTTP/\S+\s+\d{3}~i',$line)) $exitHeaders = [];
                elseif (preg_match('/^Hestia-Exit-Code:\s*([0-9]+)\s*$/iD',rtrim($line,"\r\n"),$m)) $exitHeaders[] = (int) $m[1];
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($ch,string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>262144) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[constant('CURLOPT_PROTOCOLS_STR')] = 'https';
        else $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        if (!curl_setopt_array($curl,$options) || curl_exec($curl) === false) {
            // A mutating request may have executed remotely despite a timeout.
            throw new ThxHestiaError('Falha de comunicação ou certificado TLS do Hestia; resultado incerto. Confira o servidor antes de repetir.');
        }
        $status = (int) curl_getinfo($curl,CURLINFO_HTTP_CODE);
    } finally {
        curl_close($curl);
        unset($post,$options);
    }
    if (count($exitHeaders)!==1 || $exitHeaders[0]<0 || $exitHeaders[0]>21) {
        throw new ThxHestiaError('Resposta Hestia não reconhecida; resultado incerto. Confira o servidor.');
    }
    $code = $exitHeaders[0];
    if ($code === 0 && ($status<200 || $status>=300)) {
        throw new ThxHestiaError('Resposta HTTP incompatível com o resultado Hestia.');
    }
    if (!$json) {
        if (trim($body) !== (string) $code) throw new ThxHestiaError('Código de retorno Hestia inconsistente.');
        return ['code'=>$code,'status'=>$status];
    }
    if ($code !== 0) {
        // Hestia 1.10.x can map E_NOTEXIST to HTTP 400 rather than 404.
        // Require the exact requested object error, never mistake an access-key
        // or missing parent user error for a missing account/domain.
        $object = match ($command) {
            'v-list-user' => 'user '.$args[0],
            'v-list-web-domain' => 'web domain '.$args[1],
            'v-list-dns-domain' => 'dns domain '.$args[1],
            'v-list-mail-domain' => 'mail domain '.$args[1],
            default => null,
        };
        $missing = $code === 3 && in_array($status,[400,404],true) && $object !== null
            && trim($body) === "Error: ".$object." doesn't exist";
        return ['code'=>$code,'status'=>$status,'data'=>null,'missing'=>$missing];
    }
    try { $data = json_decode($body,true,512,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { throw new ThxHestiaError('Consulta Hestia retornou JSON inválido.'); }
    if (!is_array($data) || (array_is_list($data) && !(($command === 'v-list-mail-accounts' && ($data === [] || str_starts_with(ltrim($body),'{'))) || ($command === 'v-list-databases' && $data === [])))) throw new ThxHestiaError('Consulta Hestia retornou estrutura inválida.');
    return ['code'=>0,'status'=>$status,'data'=>$data];
}

function thxHestiaCode(int $code): string
{
    $messages = [1=>'Argumentos insuficientes',2=>'Objeto/argumento inválido',3=>'Objeto não encontrado',
        4=>'Objeto já existe',5=>'Já está suspenso',6=>'Já está ativo',7=>'Objeto em uso',
        8=>'Limite de pacote excedido',9=>'Autenticação/senha recusada',10=>'Acesso proibido',
        11=>'Subsistema desabilitado',12=>'Configuração inválida',13=>'Sem espaço em disco',
        14=>'Servidor sobrecarregado',15=>'Falha de conexão',16=>'Falha FTP',17=>'Falha de banco',
        18=>'Falha RRD',19=>'Falha na atualização',20=>'Falha ao reiniciar serviço',21=>'Falha de backup'];
    return ($messages[$code] ?? 'Falha Hestia').' (código '.$code.').';
}

function thxHestiaRead(#[\SensitiveParameter] array $ctx,string $command,array $args,string $key): ?array
{
    $r = thxHestiaTransport($ctx,$command,$args,true);
    if ($r['missing'] ?? false) return null;
    if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
    $d = $r['data'];
    if (count($d)!==1 || !array_key_exists($key,$d) || !is_array($d[$key])) {
        throw new ThxHestiaError('A resposta Hestia não corresponde ao objeto solicitado.');
    }
    return $d[$key];
}

function thxHestiaRemoteUser(#[\SensitiveParameter] array $ctx): ?array
{
    $r = thxHestiaRead($ctx,'v-list-user',[$ctx['username'],'json'],$ctx['username']);
    if ($r === null) return null;
    // Whitelist the attributes actually required; never expose e.g. RKEY/2FA.
    return array_intersect_key($r,array_flip(['ROLE','DATE','TIME','PACKAGE','CONTACT','SUSPENDED',
        'WEB_DOMAINS','DNS_DOMAINS','MAIL_DOMAINS','MAIL_ACCOUNTS','U_DISK','DISK_QUOTA']));
}

function thxHestiaCreated(array $row): string
{
    if (($row['ROLE'] ?? null) !== 'user' || !is_string($row['DATE'] ?? null)
        || !is_string($row['TIME'] ?? null)) throw new ThxHestiaError('O objeto Hestia não é uma conta de hospedagem identificável.');
    $stamp = $row['DATE'].'T'.$row['TIME'];
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',$stamp,new DateTimeZone('UTC'));
    if (!$dt || $dt->format('Y-m-d\TH:i:s') !== $stamp) throw new ThxHestiaError('Identidade da conta Hestia inválida.');
    return $stamp;
}

function thxHestiaMac(#[\SensitiveParameter] array $ctx,string $stamp,bool $terminated = false,?string $provisioningPackage = null): string
{
    // Account creation time/date is server-managed and survives password/package
    // changes (RKEY does not). Bind to this exact service and server; a rotation
    // of the API key intentionally requires manual ownership revalidation.
    $data = json_encode([$terminated ? 'thx-hestia-terminated-v1' : ($provisioningPackage !== null ? 'thx-hestia-provisioning-v1' : 'thx-hestia-owner-v1'),$ctx['serviceid'],$ctx['serverid'],
        $ctx['host'],$ctx['ip'],$ctx['port'],$ctx['username'],$ctx['domain'],$stamp],JSON_THROW_ON_ERROR);
    if ($provisioningPackage!==null) $data=json_encode([$data,$provisioningPackage],JSON_THROW_ON_ERROR);
    return hash_hmac('sha256',$data,$ctx['secret']);
}

/**
 * A confirmed termination is recorded separately from active ownership.
 * Legacy v1 ownership remains valid, including for an explicit termination retry.
 */
function thxHestiaBindingState(#[\SensitiveParameter] array $ctx): ?array
{
    $stored = $ctx['props']->get('THX Hestia ownership v1');
    if ($stored === null || $stored === '') return null;
    if (is_string($stored)&&preg_match('/^provisioning-v1:([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}):([A-Za-z0-9][A-Za-z0-9_.-]{0,64}):([a-f0-9]{64})$/D',$stored,$pending)
        &&hash_equals(thxHestiaMac($ctx,$pending[1],false,thxHestiaPackage($pending[2])),$pending[3])) {
        return ['stamp'=>$pending[1],'terminated'=>false,'provisioning'=>true,'package'=>$pending[2]];
    }
    if (!is_string($stored) || !preg_match('/^(v1|terminated-v1):([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}):([a-f0-9]{64})$/D',$stored,$m)
        || !hash_equals(thxHestiaMac($ctx,$m[2],$m[1]==='terminated-v1'),$m[3])) {
        throw new ThxHestiaError('Vínculo de propriedade Hestia inválido ou alterado; confira manualmente antes de administrar a conta.');
    }
    return ['stamp'=>$m[2],'terminated'=>$m[1]==='terminated-v1'];
}

function thxHestiaBinding(#[\SensitiveParameter] array $ctx): ?string
{
    $state = thxHestiaBindingState($ctx);
    return $state !== null && !$state['terminated'] && !($state['provisioning']??false) ? $state['stamp'] : null;
}

function thxHestiaMarkTerminated(#[\SensitiveParameter] array $ctx,array $state): void
{
    if ($state['terminated']) return;
    $value = 'terminated-v1:'.$state['stamp'].':'.thxHestiaMac($ctx,$state['stamp'],true);
    try {
        thxHestiaOwnershipField($ctx['pid']);
        if (thxHestiaBindingState($ctx) !== $state) throw new ThxHestiaError('Vínculo alterado.');
        $ctx['props']->save(['THX Hestia ownership v1'=>$value]);
        if ($ctx['props']->get('THX Hestia ownership v1') !== $value) throw new ThxHestiaError('Não confirmou encerramento.');
    } catch (Throwable $e) {
        throw new ThxHestiaError('Usuário Hestia ausente, mas não foi possível gravar o encerramento no WHMCS. Confira e repita Terminate antes de recriar.');
    }
}

function thxHestiaBind(#[\SensitiveParameter] array $ctx,array $row,bool $imported=false): void
{
    $stamp = thxHestiaCreated($row);
    $pkg=$imported?null:thxHestiaPackage($row['PACKAGE']??null);
    $value = $imported?'v1:'.$stamp.':'.thxHestiaMac($ctx,$stamp):'provisioning-v1:'.$stamp.':'.$pkg.':'.thxHestiaMac($ctx,$stamp,false,$pkg);
    try {
        // No schema or custom field is created automatically.
        thxHestiaOwnershipField($ctx['pid']);
        $existing=thxHestiaBindingState($ctx);
        if ($existing!==null&&!$existing['terminated']) throw new ThxHestiaError('Vínculo já existe.');
        $ctx['props']->save(['THX Hestia ownership v1'=>$value]);
        if ($ctx['props']->get('THX Hestia ownership v1') !== $value) throw new ThxHestiaError('Não confirmou vínculo.');
    } catch (Throwable $e) {
        throw new ThxHestiaError($imported ? 'Não foi possível confirmar o vínculo da conta importada. Confira o serviço antes de repetir.' : 'Usuário criado no Hestia, mas não foi possível persistir o vínculo WHMCS. Nenhum domínio foi criado; faça a conciliação manual.');
    }
}

function thxHestiaAssertOwned(#[\SensitiveParameter] array $ctx,?array $row,bool $allowProvisioning=false): array
{
    $binding = thxHestiaBindingState($ctx);
    if (!$allowProvisioning && ($binding['provisioning']??false)) throw new ThxHestiaError('Provisionamento Hestia pendente; conclua com Criar antes de administrar a conta.');
    $stamp = $binding !== null && !$binding['terminated'] ? $binding['stamp'] : null;
    if ($stamp === null || $row === null || !hash_equals($stamp,thxHestiaCreated($row))) {
        throw new ThxHestiaError('Não foi possível provar que a conta Hestia pertence a este serviço. Nenhuma alteração executada.');
    }
    return $row;
}

function thxHestiaQuota(array $row,string $key): bool
{
    $v = $row[$key] ?? null;
    if ($v === 'unlimited') return true;
    if ((!is_int($v) && !is_string($v)) || !preg_match('/^[0-9]+$/D',(string) $v)) {
        throw new ThxHestiaError('Não foi possível determinar os limites do pacote Hestia.');
    }
    return (int) $v>0;
}

function thxHestiaDomain(#[\SensitiveParameter] array $ctx,string $cmd): ?array
{
    $r = thxHestiaRead($ctx,$cmd,[$ctx['username'],$ctx['domain'],'json'],$ctx['domain']);
    return $r === null ? null : array_intersect_key($r,array_flip(['IP','SUSPENDED']));
}

function thxHestiaDomainState(#[\SensitiveParameter] array $ctx,array $row,string $ip): string
{
    if (!thxHestiaQuota($row,'WEB_DOMAINS')) throw new ThxHestiaError('O pacote não permite domínio web.');
    $required = ['WEB_DOMAINS'=>'v-list-web-domain','DNS_DOMAINS'=>'v-list-dns-domain','MAIL_DOMAINS'=>'v-list-mail-domain'];
    $found = $expected = 0;
    foreach ($required as $limit=>$cmd) {
        if (!thxHestiaQuota($row,$limit)) continue;
        $expected++;
        $domain = thxHestiaDomain($ctx,$cmd);
        if ($domain === null) continue;
        if ($cmd !== 'v-list-mail-domain' && ($domain['IP'] ?? null) !== $ip) {
            throw new ThxHestiaError('O domínio existente usa um IP diferente. Confira a conta antes de repetir.');
        }
        $found++;
    }
    return $found===0 ? 'missing' : ($found===$expected ? 'complete' : 'partial');
}

function thxHestiaRequirePrimary(#[\SensitiveParameter] array $ctx): void
{
    if (thxHestiaDomain($ctx,'v-list-web-domain') === null) {
        throw new ThxHestiaError('O domínio principal do serviço não está na conta Hestia vinculada. Confira manualmente.');
    }
}

function thxHestiaRun(callable $operation): string
{
    try { $operation(); return 'success'; }
    catch (ThxHestiaError $e) { return $e->getMessage(); }
    catch (Throwable $e) {
        // Never forward exception text, raw responses, credentials or arguments.
        return 'Falha interna ao comunicar com Hestia. Confira a atribuição do serviço e o resultado no servidor.';
    }
}

/**
 * Request the panel's native initial web certificate scheduler once, after
 * verified new domain creation. SSL is asynchronous; scheduling failure must
 * not mark an existing hosting account as uncreated or repeat a possibly
 * successful request. No raw API response or secrets are logged.
 */
function thxHestiaScheduleWebSsl(#[\SensitiveParameter] array $ctx): void
{
    $message = 'Hestia SSL: agendamento não confirmado; confira a fila nativa antes de repetir.';
    try {
        $domain = thxHestiaRead($ctx,'v-list-web-domain',
            [$ctx['username'],$ctx['domain'],'json'],$ctx['domain']);
        if (is_array($domain) && ($domain['SSL'] ?? null) === 'yes') {
            $message = 'Hestia SSL: domínio já possui certificado; nenhum agendamento adicional.';
        } elseif (is_array($domain) && ($domain['SSL'] ?? null) === 'no'
            && ($domain['SUSPENDED'] ?? null) === 'no'
            && ($domain['LETSENCRYPT'] ?? null) === 'no') {
            $response = thxHestiaTransport($ctx,'v-schedule-letsencrypt-domain',
                [$ctx['username'],$ctx['domain']],false);
            $message = $response['code'] === 0
                ? 'Hestia SSL: primeira emissão web agendada na fila nativa.'
                : 'Hestia SSL: agendamento recusado (código '.(int)$response['code'].'). Revise a fila e a permissão API.';
        }
    } catch (Throwable $e) {
        // Do not resubmit an ambiguous mutating request.
    }
    if (function_exists('logActivity')) {
        try { logActivity($message.' Serviço #'.(int)$ctx['serviceid'].'.'); }
        catch (Throwable $e) { /* Hosting creation remains confirmed. */ }
    }
}

/**
 * Reconcile a pre-existing imported account. This is an explicit admin-only
 * module command, never advertised in ClientAreaAllowedFunctions and never
 * invoked by creation, automation or usage updates.
 */
function hestia_AdminCustomButtonArray(): array
{
    return ['Vincular conta importada'=>'AdoptImportedAccount'];
}

function thxHestiaAdoptionAdmin(): int
{
    $id = $_SESSION['adminid'] ?? null;
    if (!defined('ADMINAREA') || !ADMINAREA || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new ThxHestiaError('Ação disponível exclusivamente na administração do WHMCS.');
    }
    $id = thxHestiaId($id);
    $admin = \WHMCS\Database\Capsule::table('tbladmins')->where('id',$id)->first(['id','roleid']);
    if (!$admin || (int)$admin->roleid !== 1) throw new ThxHestiaError('Ação restrita ao administrador principal.');
    return $id;
}

function thxHestiaAdoptionCheck(array $remote, string $package, string $domainState, ?array $web): void
{
    thxHestiaCreated($remote);
    if (($remote['PACKAGE'] ?? null) !== $package || ($remote['SUSPENDED'] ?? null) !== 'no') {
        throw new ThxHestiaError('Confira o pacote e o estado da conta importada antes de vincular.');
    }
    if ($domainState !== 'complete' || ($web['SUSPENDED'] ?? null) !== 'no') {
        throw new ThxHestiaError('Domínio principal, IP ou serviços da conta importada não foram confirmados.');
    }
}

function hestia_AdoptImportedAccount(#[\SensitiveParameter] array $params): string
{
    return thxHestiaRun(function () use ($params) {
        thxHestiaAdoptionAdmin();
        // The native admin module-action endpoint enforces its own CSRF and
        // permission checks; the additional guard above excludes client/API calls.
        $db = \WHMCS\Database\Capsule::class;
        $sid = thxHestiaId($params['serviceid'] ?? null);
        $serverid = thxHestiaId($params['serverid'] ?? null);
        $pid = thxHestiaId($params['pid'] ?? null);
        $changed = $db::connection()->transaction(function () use ($db,$sid,$serverid,$pid,$params) {
            // Serialize adoption on the target server and ensure that saved
            // service assignment cannot change while the binding is persisted.
            $server = $db::table('tblservers')->where('id',$serverid)->lockForUpdate()->first(['id','type','disabled']);
            $service = $db::table('tblhosting')->where('id',$sid)->lockForUpdate()->first(['id','domainstatus','server','packageid']);
            $product = $db::table('tblproducts')->where('id',$pid)->first(['id','servertype']);
            if (!$server || $server->type !== 'hestia' || thxHestiaOn($server->disabled)
                || !$service || $service->domainstatus !== 'Active' || (int)$service->server !== $serverid
                || (int)$service->packageid !== $pid || !$product || $product->servertype !== 'hestia') {
                throw new ThxHestiaError('Salve primeiro a atribuição do serviço ativo ao produto e servidor Hestia corretos.');
            }
            $ctx = thxHestiaContext($params);
            $duplicate = $db::table('tblhosting')->where('server',$serverid)->where('id','<>',$sid)
                ->where(function ($query) use ($ctx) {
                    $query->where('username',$ctx['username'])->orWhere('domain',$ctx['domain']);
                })->exists();
            if ($duplicate) throw new ThxHestiaError('Outro serviço WHMCS já usa esse usuário ou domínio no servidor. Nenhum vínculo foi gravado.');
            [$package,$ip] = thxHestiaPackageOptions($params,$ctx);
            $binding = thxHestiaBindingState($ctx);
            $row = thxHestiaRemoteUser($ctx);
            if ($row === null) throw new ThxHestiaError('Conta importada não localizada no servidor atribuído.');
            if ($binding !== null) {
                if ($binding['terminated']) throw new ThxHestiaError('Vínculo encerrado anteriormente; revisão manual necessária.');
                thxHestiaAssertOwned($ctx,$row);
                return false; // already bound to this exact service, no change
            }
            thxHestiaAdoptionCheck($row,$package,thxHestiaDomainState($ctx,$row,$ip),thxHestiaDomain($ctx,'v-list-web-domain'));
            thxHestiaBind($ctx,$row,true);
            thxHestiaAssertOwned($ctx,$row);
            return true;
        });
        if ($changed && function_exists('logActivity')) {
            try { logActivity('THX Hestia: vinculada conta importada ao serviço #'.$sid.' (sem provisionamento ou alteração financeira).'); }
            catch (Throwable $ignored) {}
        }
    });
}

function hestia_CreateAccount(#[\SensitiveParameter] array $params): string
{
    return thxHestiaRun(function () use ($params) {
        $ctx = thxHestiaContext($params);
        [$package,$ip] = thxHestiaPackageOptions($params,$ctx);
        $binding = thxHestiaBindingState($ctx);
        $row = thxHestiaRemoteUser($ctx);
        if ($row === null) {
            if ($binding !== null && !$binding['terminated']) throw new ThxHestiaError('O usuário vinculado não existe mais. Não será recriado automaticamente. Confirme o encerramento com Terminate antes de recriar.');
            $password = thxHestiaPassword($params['password'] ?? null);
            $email = $params['clientsdetails']['email'] ?? null;
            if (!is_string($email) || strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)
                || !preg_match('/^[A-Za-z0-9._%+!\-]+@[A-Za-z0-9.\-]+$/D',$email)) {
                throw new ThxHestiaError('E-mail do cliente inválido.');
            }
            $name = trim((string) ($params['clientsdetails']['firstname'] ?? '').' '.(string) ($params['clientsdetails']['lastname'] ?? ''));
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]/u',' ',$name));
            if ($name === '' || strlen($name)>128) $name = 'Cliente';
            $r = thxHestiaTransport($ctx,'v-add-user',[$ctx['username'],$password,$email,$package,$name],false);
            if ($r['code'] !== 0) throw new ThxHestiaError('Criação do usuário interrompida. '.thxHestiaCode($r['code']).' Não associe um usuário existente sem conciliação.');
            $row = thxHestiaRemoteUser($ctx);
            if ($row === null || ($row['PACKAGE'] ?? null) !== $package || ($row['CONTACT'] ?? null) !== $email
                || ($row['SUSPENDED'] ?? null) !== 'no') throw new ThxHestiaError('Usuário criado, mas não foi possível confirmar seus dados. Confira manualmente antes de repetir.');
            thxHestiaBind($ctx,$row);
        }
        $row = thxHestiaAssertOwned($ctx,$row,true);
        $binding=thxHestiaBindingState($ctx);
        $pending=($binding['provisioning']??false)===true;
        if (($row['PACKAGE'] ?? null) !== $package || ($row['SUSPENDED'] ?? null) !== 'no' || ($pending&&($binding['package']??null)!==$package)) {
            throw new ThxHestiaError('A conta vinculada está suspensa ou usa outro pacote; confira o serviço antes de criar.');
        }
        if ($pending) {
            require_once __DIR__.'/initial-limits.php';
            $initialQuota=thxHestiaInitialDisk($ctx,$row);
        }
        $state = thxHestiaDomainState($ctx,$row,$ip);
        if ($state === 'complete') {
            if ($pending) {
                thxHestiaInitialLimits($ctx,$row);
                thxHestiaFinishProvisioning($ctx,$binding,$row,$initialQuota);
                thxHestiaScheduleWebSsl($ctx);
            }
            return;
        }
        if ($state === 'partial') throw new ThxHestiaError('Domínio parcialmente configurado no Hestia. Faça a conciliação manual; nada foi excluído.');
        $r = thxHestiaTransport($ctx,'v-add-domain',[$ctx['username'],$ctx['domain'],$ip],false);
        if ($r['code'] !== 0) throw new ThxHestiaError('Conta vinculada; domínio não confirmado. '.thxHestiaCode($r['code']).' Confira antes de repetir.');
        $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx),$pending);
        if (thxHestiaDomainState($ctx,$row,$ip) !== 'complete') {
            throw new ThxHestiaError('A criação do domínio não foi integralmente confirmada; confira o Hestia antes de repetir.');
        }
        if ($pending) {
            thxHestiaInitialLimits($ctx,$row);
            thxHestiaFinishProvisioning($ctx,$binding,$row,$initialQuota);
        }
        thxHestiaScheduleWebSsl($ctx);
    });
}

function thxHestiaSuspend(#[\SensitiveParameter] array $params,bool $suspend): string
{
    return thxHestiaRun(function () use ($params,$suspend) {
        $ctx = thxHestiaContext($params);
        $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
        thxHestiaRequirePrimary($ctx);
        $target = $suspend ? 'yes' : 'no';
        if (($row['SUSPENDED'] ?? null) === $target) return;
        if (!in_array($row['SUSPENDED'] ?? null,['yes','no'],true)) throw new ThxHestiaError('Estado de suspensão Hestia inválido.');
        $r = thxHestiaTransport($ctx,$suspend?'v-suspend-user':'v-unsuspend-user',[$ctx['username']],false);
        if (!in_array($r['code'],[0,$suspend?5:6],true)) throw new ThxHestiaError(thxHestiaCode($r['code']));
        $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
        if (($row['SUSPENDED'] ?? null) !== $target) throw new ThxHestiaError('Estado de suspensão não confirmado.');
    });
}

function hestia_SuspendAccount(#[\SensitiveParameter] array $params): string { return thxHestiaSuspend($params,true); }
function hestia_UnsuspendAccount(#[\SensitiveParameter] array $params): string { return thxHestiaSuspend($params,false); }

function hestia_ChangePackage(#[\SensitiveParameter] array $params): string
{
    return thxHestiaRun(function () use ($params) {
        $ctx = thxHestiaContext($params);
        [$package] = thxHestiaPackageOptions($params,$ctx);
        $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
        thxHestiaRequirePrimary($ctx);
        if (($row['PACKAGE'] ?? null) === $package) return;
        $r = thxHestiaTransport($ctx,'v-change-user-package',[$ctx['username'],$package],false);
        if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
        $row = thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
        if (($row['PACKAGE'] ?? null) !== $package) throw new ThxHestiaError('Alteração de pacote Hestia não confirmada.');
    });
}

function hestia_ChangePassword(#[\SensitiveParameter] array $params): string
{
    return thxHestiaRun(function () use ($params) {
        $ctx = thxHestiaContext($params);
        $password = thxHestiaPassword($params['password'] ?? null);
        thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
        thxHestiaRequirePrimary($ctx);
        $r = thxHestiaTransport($ctx,'v-change-user-password',[$ctx['username'],$password],false);
        if ($r['code'] !== 0) throw new ThxHestiaError(thxHestiaCode($r['code']));
        thxHestiaAssertOwned($ctx,thxHestiaRemoteUser($ctx));
    });
}

function hestia_TerminateAccount(#[\SensitiveParameter] array $params): string
{
    return thxHestiaRun(function () use ($params) {
        $ctx = thxHestiaContext($params);
        $binding = thxHestiaBindingState($ctx);
        if ($binding === null) throw new ThxHestiaError('Serviço sem vínculo Hestia verificado; não será excluído.');
        $row = thxHestiaRemoteUser($ctx);
        // An explicit Terminate on a previously owned, now absent account
        // also reconciles successful terminations from older module versions.
        if ($row === null) {
            thxHestiaMarkTerminated($ctx,$binding);
            return;
        }
        // Signed termination never authorizes deletion of a recycled username.
        if ($binding['terminated']) throw new ThxHestiaError('Serviço já encerrado, mas existe outro usuário com este nome no Hestia. Nenhuma alteração executada.');
        thxHestiaAssertOwned($ctx,$row);
        thxHestiaRequirePrimary($ctx);
        $r = thxHestiaTransport($ctx,'v-delete-user',[$ctx['username']],false);
        if (!in_array($r['code'],[0,3],true)) throw new ThxHestiaError(thxHestiaCode($r['code']));
        if (thxHestiaRemoteUser($ctx) !== null) throw new ThxHestiaError('Exclusão Hestia não confirmada. Não repita sem conferir.');
        // Record a signed termination only after verifying remote absence.
        thxHestiaMarkTerminated($ctx,$binding);
    });
}

function hestia_TestConnection(#[\SensitiveParameter] array $params): array
{
    $result = thxHestiaRun(function () use ($params) {
        $ctx = thxHestiaServer($params);
        // WHMCS server Username contains the existing Hestia admin's name only.
        $admin = $params['serverusername'] ?? null;
        if (!is_string($admin) || !preg_match('/^[a-z][a-z0-9_-]{0,28}[a-z0-9]$/D',$admin)) {
            throw new ThxHestiaError('Informe o nome da conta administrativa Hestia, sem senha.');
        }
        $row = thxHestiaRead($ctx,'v-list-user',[$admin,'json'],$admin);
        if ($row === null || ($row['ROLE'] ?? null) !== 'admin') {
            throw new ThxHestiaError('Não foi possível confirmar a conta administrativa no Hestia.');
        }
    });
    return ['success'=>$result==='success','error'=>$result==='success'?'':$result];
}

function thxHestiaPanelLink(#[\SensitiveParameter] array $params): string
{
    try {
        $url = 'https://'.thxHestiaHost($params['serverhostname'] ?? null).':'.thxHestiaPort($params['serverport'] ?? null).'/login/';
        return '<a href="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'" target="_blank" rel="noopener noreferrer">Painel de controle</a>';
    } catch (Throwable $e) {
        return '';
    }
}

function hestia_ClientArea(#[\SensitiveParameter] array $params): string
{
    static $rendered=[];
    try {
        $id=thxHestiaId($params['serviceid']??null);
        if(isset($rendered[$id]))return $rendered[$id];
        require_once __DIR__.'/client-resources.php';
        return $rendered[$id]=thxHestiaClientRender($id);
    } catch(Throwable $e) {
        // Do not reveal server credentials, remote host details, or exception traces.
        $message=$e instanceof ThxHestiaError?preg_replace('/Hestia(?:CP)?/i','painel de controle',$e->getMessage()):'Gerenciamento indisponível. Entre em contato com o suporte.';
        return '<div class="alert alert-info">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div>';
    }
}
function hestia_AdminLink(#[\SensitiveParameter] array $params): string { return thxHestiaPanelLink($params); }
function hestia_LoginLink(#[\SensitiveParameter] array $params): string { return thxHestiaPanelLink($params); }

// Intentionally inert during pilot. The WHMCS daily cron must not sweep or
// overwrite unrelated hosting usage/billing before mapping is validated.
function hestia_UsageUpdate(#[\SensitiveParameter] array $params): void {}

