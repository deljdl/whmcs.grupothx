<?php
declare(strict_types=1);

namespace THX\NfseHomolog;

use WHMCS\Database\Capsule;

const TABLE = 'mod_thx_nfse_homolog';
const ENDPOINT = 'https://nfse.grupothx.com.br/api.php';

function isAdmin(array $vars): bool
{
    $admin = (int)($_SESSION['adminid'] ?? 0);
    return $admin > 0 && (!isset($vars['adminid']) || (int)$vars['adminid'] === $admin);
}

function adminToken(): string
{
    $token = function_exists('generate_token') ? \generate_token('plain') : '';
    return is_string($token) ? $token : '';
}

function validAdminToken($supplied): bool
{
    $token = adminToken();
    return $token !== '' && is_string($supplied) && hash_equals($token,$supplied);
}

function invoice(int $id): object
{
    $invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
    if (!$invoice) throw new \DomainException('Fatura não encontrada.');
    return $invoice;
}

function directory(bool $create = false): string
{
    if (!function_exists('curl_init') || !function_exists('mb_strlen')) {
        throw new \DomainException('Habilite cURL e mbstring no PHP do WHMCS.');
    }
    $root = realpath(ROOT_WHMCS);
    $web = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
    if (!$root || !$web || dirname($web) === $web) {
        throw new \DomainException('Não foi possível identificar a raiz web para guardar o PDF de teste.');
    }
    $path = dirname($web).'/.whmcs-nfse-homologacao-'.substr(hash('sha256',$root),0,12);
    $outside = static fn(string $dir): bool => $dir !== $root && $dir !== $web
        && strpos($dir,$root.'/') !== 0 && strpos($dir,$web.'/') !== 0;
    if ($create && $outside($path) && !file_exists($path) && !is_link($path)) @mkdir($path,0700);
    $dir = realpath($path);
    if (!$dir || !$outside($dir) || is_link($path) || !is_dir($dir) || !is_writable($dir)
        || (fileperms($dir) & 0077) !== 0) {
        throw new \DomainException('O PHP do WHMCS não conseguiu acessar a pasta privada dos PDFs de teste.');
    }
    return $dir;
}

function lookup(int $id): ?object
{
    if (!Capsule::schema()->hasTable(TABLE)) return null;
    return Capsule::table(TABLE)->where('invoice_id', $id)->orderBy('revision', 'desc')->first();
}

function initTable(): void
{
    Capsule::connection()->statement('CREATE TABLE IF NOT EXISTS '.TABLE.' (
        reference VARCHAR(100) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        invoice_id BIGINT UNSIGNED NOT NULL,
        revision INT UNSIGNED NOT NULL,
        payload MEDIUMTEXT NULL,
        cancel_payload TEXT NULL,
        access_key VARCHAR(64) CHARACTER SET ascii NULL,
        fiscal_status VARCHAR(32) CHARACTER SET ascii NOT NULL,
        UNIQUE KEY invoice_revision (invoice_id, revision)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4');
}

function patch(string $ref, array $values): void
{
    Capsule::table(TABLE)->where('reference', $ref)->update($values);
}

function payload(object $invoice, string $ref): string
{
    $client = \localAPI('GetClientsDetails',['clientid'=>(int)$invoice->userid,'stats'=>false],false);
    if (!is_array($client) || ($client['result'] ?? '') !== 'success') throw new \DomainException('Não foi possível carregar os dados do tomador.');
    $digits = static fn($value) => (string)preg_replace('/\D+/', '', (string)$value);
    $clientRow = Capsule::table('tblclients')->where('id',$invoice->userid)->first();
    $currency = $clientRow ? Capsule::table('tblcurrencies')->where('id',$clientRow->currency)->value('code') : '';
    $doc = $digits($client['customfields3'] ?? '');
    $cep = $digits($client['postcode'] ?? '');
    $address = trim((string)($client['address1'] ?? ''));
    $number = 'S/N';
    if (preg_match('/^(.+),\s*([^,]+)$/u', $address, $parts)) {
        $address = trim($parts[1]);
        $number = trim($parts[2]);
    }
    $company = trim((string)($client['companyname'] ?? ''));
    $name = strlen($doc) === 14 ? $company : trim(($client['firstname'] ?? '').' '.($client['lastname'] ?? ''));
    $city = trim((string)($client['city'] ?? ''));
    $state = strtoupper(trim((string)($client['state'] ?? '')));
    $district = trim((string)($client['address2'] ?? ''));
    $fields = [
        'CPF/CNPJ' => in_array(strlen($doc), [11,14], true),
        'nome ou razão social' => $name !== '', 'CEP' => strlen($cep) === 8,
        'cidade' => $city !== '', 'UF (sigla)' => (bool)preg_match('/^[A-Z]{2}$/D', $state),
        'logradouro' => $address !== '', 'bairro (Endereço 2)' => $district !== '',
        'país (BR)' => strtoupper((string)($client['country'] ?? 'BR')) === 'BR',
        'moeda BRL' => $currency === 'BRL',
        'valor positivo' => (float)$invoice->total > 0,
    ];
    $missing = array_keys(array_filter($fields, static fn($valid) => !$valid));
    if ($missing) throw new \DomainException('Confira na fatura ou no cadastro: '.implode(', ', $missing).'.');
    $descriptions = [];
    foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $invoice->id)->orderBy('id')->get() as $item) {
        $text = trim((string)preg_replace('/\s+/u', ' ', strip_tags($item->description)));
        if ($text !== '') $descriptions[] = $text;
    }
    $description = 'Serviços referentes à fatura '.$invoice->id.($descriptions ? ': '.implode('; ', $descriptions) : '.');
    return json_encode([
        'referencia'=>$ref, 'cliente'=>[
            'documento'=>$doc, 'nome'=>$name, 'email'=>(string)($client['email'] ?? ''),
            'telefone'=>$digits($client['phonenumber'] ?? ''), 'endereco'=>[
                'cep'=>$cep,'cidade'=>$city,'uf'=>$state,'logradouro'=>$address,'numero'=>$number,'bairro'=>$district,
            ],
        ],
        'descricao'=>$description,'valor'=>round((float)$invoice->total,2),
        'competencia'=>(new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d'),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function request(array $params, ?string $body = null, bool $pdf = false): array
{
    $buffer = '';
    $max = $pdf ? 15*1024*1024 : 256*1024;
    $url = ENDPOINT.($params ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>$pdf ? 40 : 15,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$buffer,$max): int {
            if (strlen($buffer)+strlen($chunk)>$max) return 0;
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $sent = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if (!$sent) return [0, null];
    if ($pdf) return [$http, stripos($type,'application/pdf') === 0 && strncmp($buffer,'%PDF-',5) === 0 ? $buffer : null];
    $json = json_decode($buffer, true);
    return [$http, is_array($json) ? $json : null];
}

function describe(array $reply): string
{
    [$http,$data] = $reply;
    if (!$data) return $http ? 'Resposta inesperada da API (HTTP '.$http.').' : 'Falha de comunicação com a API.';
    $msg = trim((string)($data['erro'] ?? ''));
    if ($msg === '') $msg = 'API: '.($data['status'] ?? $data['codigo'] ?? 'resposta recebida').'.';
    foreach (array_slice((array)($data['erros_sefin'] ?? []),0,4) as $item) {
        if (is_array($item)) $msg .= ' '.($item['codigo'] ?? '').' '.($item['descricao'] ?? '');
    }
    return mb_substr('HTTP '.$http.': '.$msg,0,900);
}

function readResult(array $reply, string $ref): ?array
{
    [$http,$data] = $reply;
    $status = $data['status'] ?? null;
    if (!in_array($http,[200,202,422],true) || !in_array($status,[
        'autorizada','cancelada','reservada','pendente','enviando','cancelamento_pendente','rejeitada',
    ],true) || ($data['referencia'] ?? '') !== $ref || ($data['origem'] ?? '') !== 'whmcs') return null;
    if (isset($data['ambiente']) && $data['ambiente'] !== 'homologacao') {
        throw new \DomainException('Resposta fora da homologação. Operação interrompida.');
    }
    $key = $data['chave'] ?? null;
    if (in_array($status,['autorizada','cancelada'],true)
        && ($http !== 200 || ($data['sucesso'] ?? false) !== true || ($data['ambiente'] ?? '') !== 'homologacao'
            || !is_string($key) || !preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/D',$key))) return null;
    return [$status,$key];
}

function pdfPath(string $dir, string $ref, string $status): string
{
    return $dir.'/'.$ref.'-'.$status.'.pdf';
}

function legacyPath(int $id): string
{
    return ROOT_WHMCS.'/thx/notasfiscais/'.md5(NOTAS_TOKEN.$id).'.pdf';
}

function samePdf(string $one,string $other): bool
{
    if (!is_file($one) || !is_file($other) || is_link($one) || is_link($other)) return false;
    $hash = @hash_file('sha256',$one);
    $otherHash = @hash_file('sha256',$other);
    return is_string($hash) && is_string($otherHash) && hash_equals($hash,$otherHash);
}

function legacyTestPdf(int $id): bool
{
    $dest = legacyPath($id);
    if (!is_file($dest) || !Capsule::schema()->hasTable(TABLE)) return false;
    $rows = Capsule::table(TABLE)->where('invoice_id',$id)->get(['reference','access_key']);
    if (!$rows->count()) return false;
    try {
        $dir = directory();
    } catch (\DomainException $e) {
        // Sem o arquivo privado para comparar, não reenvie uma possível nota de teste.
        foreach ($rows as $row) if (!empty($row->access_key)) return true;
        return false;
    }
    foreach ($rows as $row) {
        if (samePdf($dest,pdfPath($dir,$row->reference,'autorizada'))) return true;
    }
    return false;
}

function syncPdf(string $dir, string $ref, string $status, string $key): string
{
    $dest = pdfPath($dir,$ref,$status);
    if (is_file($dest)) return $dest;
    [$http,$pdf] = request(['documento'=>'pdf','chave'=>$key],null,true);
    if ($http !== 200 || $pdf === null) {
        $why = $http === 200 ? 'A API não retornou um arquivo PDF válido.' : ($http ? 'A API do PDF retornou HTTP '.$http.'.' : 'A conexão ao baixar o PDF falhou ou excedeu o limite.');
        throw new \DomainException($why);
    }
    $part = @tempnam($dir,'danfse-');
    if ($part === false) throw new \DomainException('O WHMCS não conseguiu preparar o arquivo do PDF.');
    try {
        if (!@chmod($part,0600) || @file_put_contents($part,$pdf,LOCK_EX) !== strlen($pdf) || !@rename($part,$dest)) {
            throw new \DomainException('O WHMCS não conseguiu gravar a cópia privada do PDF.');
        }
        return $dest;
    } finally {
        if (is_file($part)) unlink($part);
    }
}

function publishLegacyPdf(string $source,int $id): void
{
    $dest = legacyPath($id);
    if (samePdf($source,$dest)) return;
    if (file_exists($dest) || is_link($dest)) throw new \DomainException('Já existe outro PDF no destino da fatura. Não foi sobrescrito.');
    $folder = dirname($dest);
    if (!is_dir($folder) && !@mkdir($folder,0755,true) && !is_dir($folder)) {
        throw new \DomainException('Não foi possível criar a pasta de notas do WHMCS.');
    }
    $input = @fopen($source,'rb');
    if (!$input) throw new \DomainException('O PDF privado não pôde ser lido.');
    $output = @fopen($dest,'xb');
    if (!$output) {
        fclose($input);
        if (samePdf($source,$dest)) return;
        throw new \DomainException('A pasta de notas não está gravável ou já existe outro PDF.');
    }
    $stat = fstat($output);
    $ok = false;
    try {
        $length = filesize($source);
        $ok = $length > 0 && @chmod($dest,0600) && stream_copy_to_stream($input,$output) === $length && fflush($output);
    } finally {
        fclose($input);
        fclose($output);
        if (!$ok) {
            clearstatcache(true,$dest);
            $current = @lstat($dest);
            if ($stat && $current && $stat['ino']===$current['ino'] && $stat['dev']===$current['dev']) @unlink($dest);
        }
    }
    if (!$ok) throw new \DomainException('Falha ao salvar o PDF no caminho usado pelo WHMCS.');
}

function applyResult(string $dir,string $ref,array $result, ?string $message = null): array
{
    [$status,$key] = $result;
    $patch = ['fiscal_status'=>$status];
    if ($key) $patch['access_key'] = $key;
    if ($status === 'cancelada') $patch['cancel_payload'] = null;
    patch($ref,$patch);
    $ready = false;
    $id = (int)substr($ref,7);
    $msg = $message ?? 'Situação fiscal: '.$status.'.';
    if (in_array($status,['autorizada','cancelada'],true) && $key) {
        try {
            if ($status === 'cancelada' && samePdf(legacyPath($id),pdfPath($dir,$ref,'autorizada'))) {
                if (!@unlink(legacyPath($id))) $msg .= ' Não foi possível retirar a cópia autorizada da pasta de notas.';
            }
            $pdf = syncPdf($dir,$ref,$status,$key);
            $ready = true;
            if ($status === 'autorizada') publishLegacyPdf($pdf,$id);
        } catch (\DomainException $e) {
            $msg .= ' '.$e->getMessage().' Use o mesmo botão para tentar recuperar só o PDF.';
        }
    }
    return ['reference'=>$ref,'status'=>$status,'pdf'=>$ready,'legacy'=>is_file(legacyPath($id)),'message'=>$msg];
}

function operate(object $invoice,string $dir,string $op,array $input): array
{
    $id = (int)$invoice->id;
    initTable();
    $pdo = Capsule::connection()->getPdo();
    $lock = 'thx-nfse-'.substr(hash('sha256',Capsule::connection()->getDatabaseName().':'.$id),0,48);
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$lock]);
    $granted = (int)$stmt->fetchColumn() === 1;
    $stmt->closeCursor();
    if (!$granted) throw new \DomainException('Já existe uma operação em andamento para esta fatura.');
    try {
        $row = lookup($id);
        if (!$row && $op === 'cancelar') throw new \DomainException('Não há nota de teste local para cancelar. Consulte pelo botão Emitir via API.');
        if (!$row && is_file(ROOT_WHMCS.'/thx/notasfiscais/'.md5(NOTAS_TOKEN.$id).'.pdf')) {
            throw new \DomainException('A fatura já tem um PDF no fluxo antigo. Use outra fatura de exemplo para evitar duplicidade.');
        }
        $revision = (int)($row->revision ?? 0);
        $ref = $row->reference ?? 'fatura-'.$id;
        $remote = request(['referencia'=>$ref]);
        $found = readResult($remote,$ref);
        $reissue = $op === 'emitir' && ($input['reissue'] ?? '') === '1';
        if ($reissue) {
            if (!$row || ($input['reference'] ?? '') !== $ref || ($found[0] ?? '') !== 'cancelada') {
                throw new \DomainException('Reemissão bloqueada: atualize o modal e confirme o cancelamento anterior.');
            }
            applyResult($dir,$ref,$found);
            $ref = 'fatura-'.$id.'-R'.(++$revision);
            $row = null;
            $remote = request(['referencia'=>$ref]);
            $found = readResult($remote,$ref);
        }
        if ($op === 'cancelar') return cancelNote($dir,$row,$remote,$found,$input);
        $new = !$row;
        if ($new && $found) {
            Capsule::table(TABLE)->insert(['reference'=>$ref,'invoice_id'=>$id,'revision'=>$revision,'fiscal_status'=>$found[0]]);
            return applyResult($dir,$ref,$found,describe($remote));
        }
        if ($row && $found && !in_array($found[0],['reservada','pendente'],true)) {
            if ($row->cancel_payload && $found[0] === 'autorizada') {
                return ['reference'=>$ref,'status'=>'cancelamento_pendente','pdf'=>false,
                    'message'=>'O cancelamento ainda precisa ser conferido. Use Cancelar via API para verificar a solicitação original.'];
            }
            return applyResult($dir,$ref,$found,$found[0] === 'autorizada' ? 'Nota já autorizada. Nenhuma nova emissão foi feita.' : ($found[0] === 'rejeitada' ? describe($remote) : null));
        }
        $missing = $remote[0] === 404 && ($remote[1]['codigo'] ?? '') === 'NAO_ENCONTRADO';
        if (!$missing && !in_array($found[0] ?? '', ['reservada','pendente'],true)) {
            throw new \DomainException(describe($remote).' Nenhuma emissão nova foi solicitada.');
        }
        if ($row && (!$row->payload || $row->access_key || $row->cancel_payload
            || !in_array($row->fiscal_status,['reservada','pendente','enviando','indeterminado'],true))) {
            throw new \DomainException('Não é possível repetir esta emissão. Nenhuma referência nova foi criada.');
        }
        $body = $row->payload ?? payload($invoice,$ref);
        if ($new) Capsule::table(TABLE)->insert(['reference'=>$ref,'invoice_id'=>$id,'revision'=>$revision,'payload'=>$body,'fiscal_status'=>'reservada']);
        $reply = request([],$body);
        $result = readResult($reply,$ref);
        if ($result) return applyResult($dir,$ref,$result,describe($reply));
        $message = describe($reply);
        if (in_array($reply[0],[0,202,503],true) || $reply[1] === null || ($reply[1]['codigo'] ?? '') === 'EMISSAO_REJEITADA') {
            $check = request(['referencia'=>$ref]);
            $result = readResult($check,$ref);
            if ($result) return applyResult($dir,$ref,$result,describe($check));
        }
        $status = $reply[0] === 409 ? 'conflito' : ($reply[0] === 422 ? 'rejeitada' : 'indeterminado');
        patch($ref,['fiscal_status'=>$status]);
        return ['reference'=>$ref,'status'=>$status,'pdf'=>false,'message'=>$message.' A referência original foi preservada.'];
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lock]);
        $release->closeCursor();
    }
}

function cancelNote(string $dir,object $row,array $remote,?array $found,array $input): array
{
    $ref = $row->reference;
    if (($input['reference'] ?? '') !== $ref) throw new \DomainException('A nota mudou. Reabra o modal antes de cancelar.');
    if (($found[0] ?? '') === 'cancelada') return applyResult($dir,$ref,$found);
    if (!in_array($found[0] ?? '',['autorizada','cancelamento_pendente'],true) || !$found[1]) {
        throw new \DomainException('Cancelamento bloqueado: '.describe($remote));
    }
    $body = $row->cancel_payload;
    if (!$body) {
        if ($found[0] === 'cancelamento_pendente') throw new \DomainException('Já existe um cancelamento sem dados locais. Consulte a API antes de repetir.');
        $reason = (string)($input['motivo'] ?? '');
        $text = trim((string)($input['justificativa'] ?? ''));
        $len = mb_strlen($text);
        if (!in_array($reason,['1','2','9'],true) || $len < 15 || $len > 255) {
            throw new \DomainException('Selecione o motivo e preencha uma justificativa de 15 a 255 caracteres.');
        }
        $body = json_encode(['chave'=>$found[1],'motivo'=>$reason,'justificativa'=>$text],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        patch($ref,['cancel_payload'=>$body,'access_key'=>$found[1],'fiscal_status'=>'cancelamento_pendente']);
    }
    $reply = request(['acao'=>'cancelar'],$body);
    $result = readResult($reply,$ref);
    if ($result && in_array($result[0],['cancelada','cancelamento_pendente'],true)) return applyResult($dir,$ref,$result,describe($reply));
    if (($reply[1]['codigo'] ?? '') === 'CANCELAMENTO_REJEITADO') {
        patch($ref,['cancel_payload'=>null,'fiscal_status'=>'autorizada']);
        return ['reference'=>$ref,'status'=>'autorizada','pdf'=>is_file(pdfPath($dir,$ref,'autorizada')),'message'=>describe($reply)];
    }
    $check = request(['referencia'=>$ref]);
    $recovered = readResult($check,$ref);
    if (($recovered[0] ?? '') === 'cancelada') return applyResult($dir,$ref,$recovered);
    return ['reference'=>$ref,'status'=>'cancelamento_pendente','pdf'=>false,
        'message'=>describe($reply).' A solicitação original de cancelamento foi preservada; confira pelo mesmo botão.'];
}

function outputJson(array $result,int $buffer): void
{
    while (ob_get_level() >= $buffer) {
        if (!ob_end_clean()) break;
    }
    echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
}

function respond(array $vars): void
{
    $op = $_GET['thx_nfse_api'] ?? '';
    if (!is_string($op) || !in_array($op,['emitir','cancelar','pdf'],true)) return;
    ob_start();
    $buffer = ob_get_level();
    $step = 'validação do pedido';
    $trace = substr(bin2hex(random_bytes(6)),0,12);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: application/json; charset=UTF-8');
    try {
        if (!isAdmin($vars)) { http_response_code(403); throw new \DomainException('Acesso restrito ao painel do WHMCS.'); }
        $verb = $_SERVER['REQUEST_METHOD'] ?? '';
        if (($op === 'pdf' && $verb !== 'GET') || ($op !== 'pdf' && $verb !== 'POST')) {
            http_response_code(405);
            throw new \DomainException('Método inválido.');
        }
        $id = filter_var(($op === 'pdf' ? $_GET : $_POST)['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id) throw new \DomainException('Identificador de fatura inválido.');
        if ($op !== 'pdf' && !validAdminToken($_POST['token'] ?? null)) {
            http_response_code(403);
            throw new \DomainException('A validação de segurança do WHMCS não conferiu. Atualize a fatura e reabra o modal.');
        }
        $step = 'carregar fatura';
        $invoice = invoice($id);
        $step = 'acessar pasta do PDF';
        $dir = directory($op !== 'pdf');
        if ($op === 'pdf') {
            $row = lookup($id);
            if (!$row || $row->cancel_payload || !in_array($row->fiscal_status,['autorizada','cancelada'],true)
                || !is_file($path = pdfPath($dir,$row->reference,$row->fiscal_status))) {
                http_response_code(404);
                throw new \DomainException('PDF de teste indisponível.');
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="homologacao-'.$row->reference.'-'.$row->fiscal_status.'.pdf"');
            while (ob_get_level() >= $buffer) {
                if (!ob_end_clean()) break;
            }
            readfile($path);
            exit;
        }
        $step = $op === 'cancelar' ? 'consultar ou cancelar a nota' : 'consultar, emitir ou recuperar o PDF';
        outputJson(operate($invoice,$dir,$op,$_POST),$buffer);
    } catch (\DomainException $e) {
        if ((int)http_response_code() < 400) http_response_code(422);
        outputJson(['message'=>$e->getMessage()],$buffer);
    } catch (\Throwable $e) {
        error_log('THX NFS-e homologação: diagnóstico '.$trace.' etapa='.$step.' tipo='.get_class($e).' arquivo='.basename($e->getFile()).' linha='.$e->getLine());
        http_response_code(503);
        outputJson(['message'=>'Falha no WHMCS ao '.$step.'. Diagnóstico: '.$trace.'. Nenhuma referência nova deve ser criada para recuperar o PDF.'],$buffer);
    }
    exit;
}

function panel(array $vars,int $id): string
{
    if (!isAdmin($vars) || $id < 1) return '';
    $row = null;
    try {
        $row = lookup($id);
    } catch (\Throwable $e) {
        error_log('THX NFS-e homologação: falha ao carregar o histórico.');
    }
    $esc = static fn(string $v): string => htmlspecialchars($v,ENT_QUOTES,'UTF-8');
    $status = $esc($row->fiscal_status ?? 'não emitida');
    $ref = $esc($row->reference ?? '');
    $cancelDisabled = in_array($status,['autorizada','cancelada','cancelamento_pendente'],true) ? '' : ' disabled';
    $pdf = false;
    if ($row && !$row->cancel_payload && in_array($status,['autorizada','cancelada'],true)) {
        try {
            $pdf = is_file(pdfPath(directory(),$ref,$status));
        } catch (\DomainException $e) {
            // A pasta só é criada na primeira ação. A falta do PDF não oculta os botões.
        }
    }
    $hidden = $pdf ? '' : ' hidden';
    $route = parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH) ?: '';
    if (strpos($route,'/') !== 0 || strpos($route,'//') === 0) $route = '';
    $query = $_GET;
    unset($query['checarnota'],$query['reenviar'],$query['verificar_nota']);
    $query['thx_nfse_api'] = 'pdf';
    $query['invoice_id'] = $id;
    $pdfLink = $esc($route.'?'.http_build_query($query));
    $csrf = $esc(adminToken());
    return <<<HTML
<div class="col-md-12" style="margin:0 0 15px">
  <div class="alert alert-info thx-nfse-homolog" data-invoice="$id" data-csrf="$csrf" data-status="$status" data-reference="$ref">
    <strong>NFS-e via API (Homologação)</strong>
    <p>Sem validade fiscal. Nenhum aviso é enviado ao cliente.</p>
    <p class="thx-nfse-result" role="status">Situação: $status.</p>
    <label>Motivo do cancelamento
      <select class="form-control thx-nfse-reason"><option value="">Selecione</option><option value="1">Erro na emissão</option><option value="2">Serviço não prestado</option><option value="9">Outros</option></select>
    </label>
    <label style="display:block">Justificativa do cancelamento
      <textarea class="form-control thx-nfse-text" rows="2" maxlength="255"></textarea>
    </label>
    <button class="btn btn-primary thx-nfse-action" data-op="emitir" type="button">Emitir via API (Teste)</button>
    <button class="btn btn-danger thx-nfse-action" data-op="cancelar" type="button"$cancelDisabled>Cancelar via API (Teste)</button>
    <a class="thx-nfse-pdf" href="$pdfLink"$hidden>Baixar PDF de teste</a>
  </div>
</div>
HTML;
}
