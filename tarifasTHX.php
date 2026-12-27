<?php
require_once __DIR__ . '/configuration.php';


//Laravel DataBase
use WHMCS\Database\Capsule;



function normalizaTelefone($telefone)
{
    $telefone = preg_replace('/\D/', '', (string)$telefone);

    if (substr($telefone, 0, 2) == '55') {
        $telefone = substr($telefone, 2);
    }

    return $telefone;
}

function criptX($text)
{
    return rtrim(strtr(
        base64_encode(openssl_encrypt($text, 'AES-256-CBC', CRYPT_KEY, OPENSSL_RAW_DATA, CRYPT_IV)),
        '+/',
        '-_'
    ), '=');
}


function decriptX($text)
{
    $text = strtr($text, '-_', '+/');
    $text .= str_repeat('=', (4 - strlen($text) % 4) % 4);

    return openssl_decrypt(
        base64_decode($text),
        'AES-256-CBC',
        CRYPT_KEY,
        OPENSSL_RAW_DATA,
        CRYPT_IV
    );
}

function linhaDigitavelParaCodigoBarras($linha)
{
    $linha = preg_replace('/\D/', '', $linha);

    if (strlen($linha) != 47) {
        return false;
    }

    return
        substr($linha, 0, 4) .      // Banco + moeda
        substr($linha, 32, 1) .     // DV geral
        substr($linha, 33, 14) .    // Fator + valor
        substr($linha, 4, 5) .      // Campo 1
        substr($linha, 10, 10) .    // Campo 2
        substr($linha, 21, 10);     // Campo 3
}
function getBarCode($codigo, $imgStyle = 'display: block')
{
    require_once ROOT_WHMCS . '/barcode/I2of5.php';

    $codigo = linhaDigitavelParaCodigoBarras($codigo);

    if (!$codigo) {
        return false;
    }

    // ROOT_WHMCS é válido também no cron, onde DOCUMENT_ROOT pode estar vazio.
    $cacheDir = rtrim(ROOT_WHMCS, '/') . '/thx/barcodes';
    $cacheUrl = rtrim(HTTP_WHMCS, '/') . '/thx/barcodes';

    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
        error_log('[THX] Diretório de códigos de barras indisponível.');
        return false;
    }

    $file = $cacheDir . '/' . md5($codigo) . '.png';
    $signature = "\x89PNG\r\n\x1a\n";

    if (!is_file($file) || !is_readable($file) || @filesize($file) <= 8
        || @file_get_contents($file, false, null, 0, 8) !== $signature) {
        // I2of5 devolve uma data URI. Decodificar localmente não depende de allow_url_fopen.
        $prefix = 'data:image/png;base64,';
        $tmp = null;
        try {
            $data = I2of5::picture($codigo);
            $png = is_string($data) && str_starts_with($data, $prefix)
                ? base64_decode(substr($data, strlen($prefix)), true) : false;
            if (!is_string($png) || strlen($png) <= 8 || substr($png, 0, 8) !== $signature) {
                throw new \RuntimeException('PNG inválido.');
            }
            if (!is_writable($cacheDir)) throw new \RuntimeException('Diretório não gravável.');
            $tmp = @tempnam($cacheDir, '.barcode-');
            if ($tmp === false || realpath(dirname($tmp)) !== realpath($cacheDir)
                || @file_put_contents($tmp, $png, LOCK_EX) !== strlen($png)
                || !@chmod($tmp, 0644) || !@rename($tmp, $file)) {
                throw new \RuntimeException('Falha ao salvar PNG.');
            }
            clearstatcache(true, $file);
            $status = 'gerado';
        } catch (\Throwable $e) {
            error_log('[THX] Não foi possível gerar o PNG do código de barras.');
            return false;
        } finally {
            if (is_string($tmp) && is_file($tmp)) @unlink($tmp);
        }
    } else {
        $status = 'cache';
    }

    return sprintf(
		'<img class="barcode" src="%s/%s" data-cache="%s" title="Código de barras" style="%s">',
		$cacheUrl,
		basename($file),
		$status,
		$imgStyle
	);
}


const THX_NFSE_EMAIL_ADMIN = 'deljdl@gmail.com';



/** Envio compartilhado pelo botão fiscal e pela criação da fatura. */
function thxEnviarNotaFiscal(int $idFaturaParaEnvio, string $pathSavedPdfNota, bool $homologacao = false, bool $avisarAlexa = true): array
{
    if ($idFaturaParaEnvio < 1 || !is_file($pathSavedPdfNota) || !is_readable($pathSavedPdfNota)) {
        throw new \DomainException('PDF da nota fiscal indisponível.');
    }
    $dadosCliente = Capsule::select(
        'SELECT c.*, i.userid AS userid, i.total AS total FROM tblinvoices i INNER JOIN tblclients c ON i.userid = c.id WHERE i.id = ?',
        [$idFaturaParaEnvio]
    );
    if (!$dadosCliente) throw new \DomainException('Cliente da fatura não encontrado.');
    $cliente = $dadosCliente[0];
    $debug = defined('DEBUG_NOTAS') && DEBUG_NOTAS;
    // O link sai apenas da cópia salva no caminho canônico do WHMCS.
    $esc = static fn($text): string => htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $linkNota = '';
    $linkHtml = '';
    if ($pathSavedPdfNota === ThxNfseHomologacao::legacyPath($idFaturaParaEnvio)) {
        $url = rtrim(HTTP_WHMCS, '/').'/thx/notasfiscais/'.basename($pathSavedPdfNota);
        $linkNota = getUrlCurta($url, '', '', '', '', 5) ?: $url;
        $linkHtml = '<p>Você também pode baixar sua nota fiscal <strong><a target="_blank" href="'.$esc($linkNota).'">clicando aqui</a>.</strong></p>';
    }
    $contatosCliente = Capsule::select('SELECT * FROM tblcontacts WHERE userid = ?', [$cliente->userid]);
    $invoiceItens = Capsule::select('SELECT * FROM tblinvoiceitems WHERE invoiceid = ?', [$idFaturaParaEnvio]);


    $itensdafatura = '
    <table style="color: #666; font-size: 14px; width: 100%;" border="0" cellspacing="0" cellpadding="5" align="center">
        <tbody>
            <tr class="tabela">
                <td style="background-color: #1a3c6a; color: #fff; padding-left: 15px;" height="23"><strong>Itens da Fatura</strong></td>
            </tr>
        </tbody>
    </table>';

    foreach($invoiceItens as $item)
    {
        $itensdafatura.= '
        <table style="width: 100%; margin: 0;">
            <tbody>
            <tr>
            <td style="text-align: left; padding: 3px; border: solid #CCC 1px;"><strong>'.$esc($item->description).'</strong></td>
            <td style="text-align: right; padding: 3px; border: solid #CCC 1px; width: 100px;"><strong>R$ '.$item->amount.'</strong></td>
            </tr>
            </tbody>
        </table>';
    }

    $itensdafatura.='
    <table style="width: 100%; margin: 0;">
        <tbody>
            <tr>
                <td style="text-align: right; padding: 3px; border: solid #CCC 1px;"><strong>Total</strong></td>
                <td style="text-align: right; padding: 3px; border: solid #CCC 1px; width: 100px;"><strong> R$ '.$dadosCliente[0]->total.'</strong></td>
            </tr>
        </tbody>
    </table>';


    $dadoscabecalho = Capsule::select("SELECT value FROM tblconfiguration WHERE setting IN('EmailGlobalHeader', 'EmailGlobalFooter') ORDER BY setting");
    $html = html_entity_decode($dadoscabecalho[1]->value ?? '');
    if ($homologacao) $html .= '<p><strong>Documento sem validade fiscal.</strong></p>';
    $html.='
    <table style="font-size: 14px; color: #666; width: 100%;" border="0" cellspacing="0" cellpadding="0">
        <tbody>
            <tr>
            <td width="100%">
            <h3 id="grupothx_emails_titulo" class="grupothx_emails_titulo">Olá, '.$esc($dadosCliente[0]->firstname).' :)</h3>
            <p>Segue anexo a <strong>Nota Fiscal</strong> referente aos serviços da fatura <strong>#'.$idFaturaParaEnvio.'</strong>.</p>
            '.$linkHtml.'
            '.$itensdafatura.'
            </td>
            </tr>
        </tbody>
    </table>';



    $html.= html_entity_decode($dadoscabecalho[0]->value ?? '');
    $email = new \PHPMailer\PHPMailer\PHPMailer();
    $email->WordWrap = 50;
    $email->Priority = 1;
    $email->IsHTML(true);
    $email->CharSet = 'UTF-8';
    $email->From = 'financeiro@grupothx.com.br';
    $email->FromName = 'Grupo THX';
    $email->Subject = 'Grupo THX - Nota Fiscal da Fatura '.$idFaturaParaEnvio;
    $email->Body = thxRenderizarPromocaoEmail($html, (int)$cliente->userid);
    $email->AddAddress($debug ? 'deljdl+'.rand(1,1000).'@gmail.com' : $cliente->email, $cliente->firstname);
    $email->AddBcc(THX_NFSE_EMAIL_ADMIN, $cliente->firstname);
    foreach ($contatosCliente as $contato) {
        $email->AddBcc($debug ? 'deljdl+'.rand(1,1000).'@gmail.com' : $contato->email, $contato->firstname);
    }
    $nomePdf = 'Grupo THX - Nota Fiscal da Fatura '.$idFaturaParaEnvio.'.pdf';
    $emailEnviado = $email->AddAttachment($pathSavedPdfNota, $nomePdf) && $email->Send();
    error_log('[THX NFS-e] Fatura '.$idFaturaParaEnvio.' e-mail: '.($emailEnviado ? 'aceito' : 'falhou').'.');

    $dadosContato = Capsule::select(
        'SELECT value FROM tblcustomfieldsvalues WHERE relid = ? AND fieldid IN (2, 1) ORDER BY fieldid',
        [$cliente->userid]
    );
    $whatsapp = isset($dadosContato[0]->value) && $dadosContato[0]->value != 'on' ? ($dadosContato[1]->value ?? '') : '';
    $msg = "Olá *{$cliente->firstname}* 👋,\n\nSua *Nota Fiscal* referente aos serviços da fatura *#{$idFaturaParaEnvio}*"
        ." no valor de *R$ {$cliente->total}* já foi emitida"
        .($emailEnviado ? ' e enviada ao seu e-mail.' : '.')
        .($homologacao ? "\nDocumento sem validade fiscal." : '')
        .($linkNota !== '' ? "\n\n*Você também pode baixar sua nota fiscal clicando no link abaixo:*\n{$linkNota}" : '');
    if ($whatsapp) {
        enviaWhatsApp($debug ? WHATSAPP_ADMIN_JARDEL : $whatsapp, $msg);
    }
    if (!$debug) {
        foreach ($contatosCliente as $contato) {
            if (!empty($contato->phonenumber)) {
                enviaWhatsApp($contato->phonenumber, str_replace("Olá *{$cliente->firstname}*", "Olá *{$contato->firstname}*", $msg));
            }
        }
    }
    if ($emailEnviado && $avisarAlexa) {
        alexa('Nota Fiscal da fatura '.$idFaturaParaEnvio.' enviada para '.$cliente->firstname);
    }
    if ($debug) {
        enviaLogTHXJdl('Envio de teste da nota fiscal da fatura '.$idFaturaParaEnvio.': '.($emailEnviado ? 'e-mail aceito.' : 'e-mail falhou.'));
    }
    return ['userid'=>(int)$cliente->userid, 'email'=>$emailEnviado];
}

function getNotaFiscal($idFatura, $class='btn-copy btn-nota', $style = 'display: block', $mostrarNotaTeste = false)
{
    $arquivo = md5(NOTAS_TOKEN . $idFatura) . '.pdf';

    $path = ROOT_WHMCS . '/thx/notasfiscais/' . $arquivo;

    if (!file_exists($path)) {
        return '';
    }
    try {
        $teste = ThxNfseHomologacao::legacyTestPdf((int)$idFatura);
        if ($teste && !$mostrarNotaTeste) return '';
    } catch (\Throwable $e) {
        error_log('THX NFS-e: não foi possível conferir o ambiente do PDF na cobrança.');
        return '';
    }

    $url = rtrim(HTTP_WHMCS, '/') . '/thx/notasfiscais/' . $arquivo;

    return sprintf(
        '<a href="%s" target="_blank" title="%s" class="%s" style="%s">📄 %s</a>',
        $url,
        'Baixar Nota Fiscal',
        $class,
        $style,
        'Baixar Nota Fiscal'
    );
}

#Funcões de manipulação de contas direto no WHM

function getAuthHeader($server)
{
	$accesshash = decryptPassword($server->accesshash);
    return array(
        'Authorization: WHM '.$server->username.':'.$accesshash
    );
}

// function getEmailsCpanel($hospedagem, $server)
// {
// 		$params = array(
// 		'cpanel_jsonapi_user'       => $hospedagem['username'],
// 		'cpanel_jsonapi_apiversion' => 2,
// 		'cpanel_jsonapi_module'     => 'Email',
// 		'cpanel_jsonapi_func'       => 'listpops'
// 	);

//     return executarRequisicaoCpanel($server, $params);
// }

function getEmailsCpanel($hospedagem, $server)
{
    $params = array(
        'cpanel_jsonapi_user'       => $hospedagem['username'],
        'cpanel_jsonapi_apiversion' => 3,
        'cpanel_jsonapi_module'     => 'Email',
        'cpanel_jsonapi_func'       => 'list_pops_with_disk',
        'get_restrictions'          => 1
    );

    return executarRequisicaoCpanel($server, $params);
}

function decryptPassword($password)
{
    $resultado = localAPI('DecryptPassword', array(
        'password2' => (string) $password
    ), false);

    if (is_array($resultado) && isset($resultado['result']) && $resultado['result'] === 'success' && isset($resultado['password'])) {
        return (string) $resultado['password'];
    }

    return $password;
}


function executarRequisicaoCpanel($server, $params)
{
    $url = 'https://' . $server->hostname . ':2087/json-api/cpanel';
    $ch = curl_init();
    curl_setopt_array($ch, array(
        CURLOPT_URL => $url . '?' . http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => getAuthHeader($server),
        CURLOPT_TIMEOUT => 60
    ));

    $raw = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);

    if($error) {
        return array('error_msg' => "Erro de Conexão cURL: " . $error, 'raw' => $raw, 'params' => $params);
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return array('error_msg' => "Resposta inválida do servidor (Não é JSON)", 'raw' => $raw, 'params' => $params);
    }

    $resultado = array('params' => $params, 'retorno' => $decoded, 'raw' => $raw);

    return $resultado;
}

function executarRequisicaoWHM($server, $params)
{
    $url = 'https://' . $server->hostname . ':2087/json-api/modifyacct';

    $ch = curl_init();

    curl_setopt_array($ch, array(
        CURLOPT_URL => $url . '?' . http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => getAuthHeader($server),
        CURLOPT_TIMEOUT => 60
    ));

    $raw = curl_exec($ch);
    $error = curl_error($ch);

    curl_close($ch);

    if($error)
    {
        return array(
            'error_msg' => 'Erro de Conexão cURL: ' . $error,
            'raw' => $raw,
            'params' => $params
        );
    }

    $decoded = json_decode($raw, true);

    if(json_last_error() !== JSON_ERROR_NONE)
    {
        return array(
            'error_msg' => 'Resposta inválida do servidor (Não é JSON)',
            'raw' => $raw,
            'params' => $params
        );
    }

    return array(
        'params' => $params,
        'retorno' => $decoded,
        'raw' => $raw
    );
}

function getPromocao($slugOrId = null, bool $montarHtml = true)
{
	if ($slugOrId === null) {
		$campanha = Capsule::table('mod_promocoes_thx')->where('ativo', 1)->orderByDesc('divulgar_email')->inRandomOrder()->first();
	} else {
	$isInt = ctype_digit((string)$slugOrId);
	if($isInt)
	{
		$campanha = Capsule::table('mod_promocoes_thx')
			->where('id', (int)$slugOrId)
			->first();
	}
	else
	{
		$campanha = Capsule::table('mod_promocoes_thx')
			->where('slug', $slugOrId)
			->first();
	}
	}

	if (!$campanha) {
		return null;
	}

	$url = HTTP_WHMCS . '/thx/promocao/'.$campanha->slug;
	$urlImg = HTTP_WHMCS . '/thx/promocao/' . $campanha->imagem;
    if (!$montarHtml) {
        $campanha->urlImg = $urlImg;
        return $campanha;
    }

	$tituloSeo = $campanha->seo_titulo ?: $campanha->titulo;
	if (!str_contains(mb_strtolower($tituloSeo), 'grupo thx')) {
		$tituloSeo .= ' | Grupo THX';
	}
	$descricaoSeo = $campanha->seo_descricao ?: $campanha->descricao;
	$imagemSeo = !empty($campanha->imagem) ? $urlImg : HTTP_WHMCS . '/thx/promocao/og-image.jpg';

	$url = getUrlCurta($url, $tituloSeo, $descricaoSeo, '', $imagemSeo);

	$html = '
	<a href="' . $url . '">
		<img style="width:100%; max-width:700px;" src="' . $urlImg . '"  alt="' . $campanha->titulo . '" title="' . $campanha->titulo . '" />
	</a>';

	$campanha->html = $html;
	$campanha->url = $url;
	$campanha->urlImg = $urlImg;


	return $campanha;
}


/** Mesmo banner para templates do WHMCS e e-mails montados diretamente em PHP. */
function thxPromocaoEmailHtml(int $clienteId = 0): string
{
    static $renderizados = [];
    if (array_key_exists($clienteId, $renderizados)) return $renderizados[$clienteId];
    $renderizados[$clienteId] = '';

    try {
        // O site mantém a montagem completa; o e-mail só precisa dos dados.
        $campanha = getPromocao(null, false);
        $slug = (string)($campanha->slug ?? '');
        if (!$campanha || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) return '';

        $base = rtrim(HTTP_WHMCS, '/').'/thx/promocao/';
        $url = $base.rawurlencode($slug);
        if ($clienteId > 0) {
            $token = criptX($clienteId.'|'.(int)$campanha->id);
            if ($token !== '') $url .= '/'.rawurlencode($token);
        }
        // Se o encurtador falhar, a promoção continua disponível no link original.
        $linkCurto = @getUrlCurta($url, '', '', '', '', 3);
        if (is_string($linkCurto) && preg_match('~^https?://~i', $linkCurto)) $url = $linkCurto;
        $img = !empty($campanha->imagem) ? $campanha->urlImg : $base.'og-image.jpg';
        $esc = static fn($valor): string => htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $titulo = $esc($campanha->titulo ?? 'Promoção Grupo THX');
        return $renderizados[$clienteId] = '<a href="'.$esc($url).'">'
            .'<img style="width:100%; max-width:700px;" src="'.$esc($img).'" alt="'.$titulo.'" title="'.$titulo.'" />'
            .'</a>';
    } catch (\Throwable $e) {
        // A publicidade não deve impedir o envio de uma cobrança ou nota.
        error_log('Promoções THX: não foi possível montar o banner para e-mail.');
        return '';
    }
}

function thxRenderizarPromocaoEmail(string $html, int $clienteId = 0): string
{
    return preg_replace_callback('/\{\s*\$promocoes_thx_html\s*\}/',
        static fn(): string => thxPromocaoEmailHtml($clienteId), $html) ?? $html;
}

function getPromocoes($excluirId = 0)
{
    $query = Capsule::table('mod_promocoes_thx')->where('ativo', 1);

    if ($excluirId) {
        $query->where('id', '<>', (int)$excluirId);
    }

    $promocoes = $query->orderBy('id', 'desc')->get();

    foreach ($promocoes as $key => $promocao) {
        $promocoes[$key] = getPromocao($promocao->id);
    }

    return $promocoes;
}


function getLoggedAdmin()
{
    if (empty($_SESSION['adminid']))
    {
        http_response_code(403);

        if ($_SERVER['REQUEST_METHOD'] == 'POST')
        {
            header('Content-Type: application/json');

            echo json_encode(array(
                'success' => false,
                'message' => 'Sessão administrativa inválida.'
            ));
        }
        else
        {
            die('Sessão administrativa inválida.');
        }

        exit;
    }

    $admin = Capsule::table('tbladmins')
        ->where('id', $_SESSION['adminid'])
        ->first();

    if (!$admin)
    {
        http_response_code(403);

        if ($_SERVER['REQUEST_METHOD'] == 'POST')
        {
            header('Content-Type: application/json');

            echo json_encode(array(
                'success' => false,
                'message' => 'Administrador não encontrado.'
            ));
        }
        else
        {
            die('Administrador não encontrado.');
        }

        exit;
    }

    return $admin;
}
function executarRequisicaoWHMPHPFPM($server, $acao, $dados)
{
    $url = 'https://' . $server->hostname . ':2087/json-api/' . $acao;

    $headers = getAuthHeader($server);

    // Remove eventual Content-Type definido pela função de autenticação.
    $headers = array_filter($headers, function($header) {
        return stripos($header, 'Content-Type:') !== 0;
    });

    $headers[] = 'Content-Type: application/json';

    $dados['api.version'] = 1;

	$json = json_encode($dados);

    $ch = curl_init();

    curl_setopt_array($ch, array(
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 60
    ));

    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return array(
        'success' => empty($error),
        'http_code' => $httpCode,
        'curl_error' => $error,
        'url' => $url,
        'request' => $dados,
        'raw' => $raw,
        'retorno' => json_decode($raw, true)
    );
}


function reportarErro($mensagem)
{
    error_log('[WHMCS] ' . $mensagem);

    @error_log(
        $mensagem,
        1,
        'deljdl@gmail.com'
    );
}

function alterarQuotaWHM($server, $usuarioCpanel, $gb)
{
    $quota = ($gb < 1000) ? $gb * 1000 : $gb;

	$url = 'https://' . $server->hostname .
		':2087/json-api/editquota?api.version=1'
		. '&user=' . urlencode($usuarioCpanel)
		. '&quota=' . $quota;

	$ch = curl_init($url);

	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => false,
		CURLOPT_HTTPHEADER => getAuthHeader($server),
		CURLOPT_TIMEOUT => 60
	));

    $retorno = curl_exec($ch);

	if (curl_errno($ch))
	{
		$erro = curl_error($ch);

		logModuleCall(
			'DiskQuota',
			'editquota',
			array(
				'url'   => $url,
				'user'  => $usuarioCpanel,
				'quota' => $quota
			),
			$erro
		);

		curl_close($ch);

		return array(
			'success' => false,
			'message' => $erro
		);
	}

	curl_close($ch);

	$json = json_decode($retorno, true);

	logModuleCall(
		'DiskQuota',
		'editquota',
		array(
			'url'   => $url,
			'user'  => $usuarioCpanel,
			'quota' => $quota
		),
		$retorno
	);

    if (
        isset($json['metadata']['result']) &&
        $json['metadata']['result'] == 1
    ) {
        return array(
            'success' => true
        );
    }

    return array(
        'success' => false,
        'message' => isset($json['metadata']['reason'])
            ? $json['metadata']['reason']
            : $retorno
    );
}

function consultarQuotaWHM($server, $usuarioCpanel)
{
    $url = 'https://' . $server->hostname .
        ':2087/json-api/accountsummary?api.version=1'
        . '&user=' . urlencode($usuarioCpanel);

    $ch = curl_init($url);

    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER     => getAuthHeader($server),
        CURLOPT_TIMEOUT        => 60
    ));

    $retorno = curl_exec($ch);

    if (curl_errno($ch))
    {
        $erro = curl_error($ch);

        logModuleCall(
            'DiskQuota',
            'accountsummary',
            array(
                'url'  => $url,
                'user' => $usuarioCpanel
            ),
            $erro
        );

        curl_close($ch);

        return array(
            'success' => false,
            'message' => $erro
        );
    }

    curl_close($ch);

    $json = json_decode($retorno, true);

    logModuleCall(
        'DiskQuota',
        'accountsummary',
        array(
            'url'  => $url,
            'user' => $usuarioCpanel
        ),
        $retorno
    );

    if (
        isset($json['metadata']['result']) &&
        $json['metadata']['result'] == 1 &&
        !empty($json['data']['acct'][0])
    ) {
        $dados = $json['data']['acct'][0];

        $diskusedMB  = (int)str_replace('M', '', $dados['diskused']);
        $disklimitMB = (int)str_replace('M', '', $dados['disklimit']);

        return array(
            'success' => true,

            // Valores originais retornados pela API
            'diskused'  => $dados['diskused'],
            'disklimit' => $dados['disklimit'],

            // Valores numéricos
            'diskused_mb'  => $diskusedMB,
            'disklimit_mb' => $disklimitMB,

            // Valores em GB
            'diskused_gb'  => round($diskusedMB / 1000, 2),
            'disklimit_gb' => round($disklimitMB / 1000, 2),

            // Percentual
            'percentual' => ($disklimitMB > 0)
                ? round(($diskusedMB / $disklimitMB) * 100)
                : 0,

            // Dados completos da API
            'dados' => $dados
        );
    }

    return array(
        'success' => false,
        'message' => isset($json['metadata']['reason'])
            ? $json['metadata']['reason']
            : $retorno
    );
}
#Funcões de manipulação de contas direto no WHM / Fim


function getUrlCurta($url, $title = '', $description = '',  $hash = '', $img = '', $timeout = 0)
{
	$curl = curl_init();

	curl_setopt_array($curl, array(
	CURLOPT_URL => 'https://l.grupothx.com.br/api/shortlinks',
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_ENCODING => '',
	CURLOPT_MAXREDIRS => 10,
	CURLOPT_TIMEOUT => (int)$timeout,
	CURLOPT_FOLLOWLOCATION => true,
	CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
	CURLOPT_CUSTOMREQUEST => 'POST',
	CURLOPT_POSTFIELDS => json_encode([
		'url' => $url,
		'title' => $title,
		'img' => $img,
		'description' => $description,
		'hash' => $hash
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
	CURLOPT_HTTPHEADER => array(
		'Content-Type: application/json',
		'token: '.TOKEN_SHORT_LINKS
	),
	));

	$response = curl_exec($curl);
	curl_close($curl);

	$response = json_decode($response);

	if(isset($response->erro))
	{
		return $url;
	}

	return $response->url;
}

##retirados do hook whatsapp
function getDadosInvoiceById($id)
{

	$ret = localAPI( 'GetInvoice', array('invoiceid' => $id), false);
	logModuleCall('/tarifasTHX.php', __FUNCTION__ , $ret, '', '');
	return $ret;
}


function getClientContacts($clientId)
{
    $ret = Capsule::select("
        SELECT *
        FROM tblcontacts
        WHERE userid = " . (int)$clientId
    );

    return $ret ? json_decode(json_encode($ret), true) : [];
}


function geraComandoNFSE(
	$invoiceId,
	$invoice = array(),
	$dadosCliente = array(),
	$invoiceItens = array()
)
{

	$invoiceId =
		(int)
		$invoiceId;

	if(empty($invoiceId))
	{
		return false;
	}


	if(empty($invoice))
	{
		$invoice =
			getDadosInvoiceById(
				$invoiceId
			);
	}

	if(
		empty($invoice)
		|| empty($invoice['userid'])
	)
	{
		return false;
	}



	if(empty($dadosCliente))
	{
		$dadosCliente =
			getDadosClienteById(
				$invoice['userid']
			);
	}

	if(empty($dadosCliente))
	{
		return false;
	}

	if(empty($invoiceItens))
	{
		$invoiceItens =
			Capsule::select(
				"SELECT *
				FROM tblinvoiceitems
				WHERE invoiceid = {$invoiceId}"
			);
	}

	$descricaoServico =
		'Itens da Cobrança '.
		$invoiceId.
		"\n";

	foreach($invoiceItens as $item)
	{
		$descricaoItem =
			trim(
				strip_tags(
					$item->description
				)
			);

		// remove excesso de espaços/quebras
		$descricaoItem =
			preg_replace(
				'/\s+/',
				' ',
				$descricaoItem
			);

		$descricaoServico .=
			$descricaoItem.
			' - R$ '.
			moeda2(
				$item->amount
			).
			"\n";
	}

	$descricaoServico .=
		"\nTotal: R$ ".
		moeda2(
			$invoice['total']
		);

	$logradouro =
	!empty(
		$dadosCliente['address1']
	)
	?
	$dadosCliente['address1']
	:
	'';


	$numero = '';

	if(
		strpos(
			$dadosCliente['address1'],
			','
		) !== false
	)
	{
		$posicaoVirgula =
			strrpos(
				$dadosCliente['address1'],
				','
			);

		$logradouro =
			trim(
				substr(
					$dadosCliente['address1'],
					0,
					$posicaoVirgula
				)
			);

		$numero =
			trim(
				substr(
					$dadosCliente['address1'],
					$posicaoVirgula + 1
				)
			);
	}

	$jsonNota = json_encode(
		array(

			'simples_nacional' =>
				array(
					'regime_apuracao' => '1',
					'aliquota' => 4
				),

			'tomador' =>
				array(
					'nome' =>
						$dadosCliente['firstname'],

					'empresa' =>
						$dadosCliente['companyname'],

					'cpf_cnpj' =>
						soNumeros(
							$dadosCliente['customfields3']
						),

					'telefone' =>
						soNumeros(
							$dadosCliente['phonenumber']
						),

					'email' =>
						$dadosCliente['email'],

					'endereco' =>
						array(
							'cep' =>
								soNumeros(
									$dadosCliente['postcode']
								),

							'logradouro' =>
								$logradouro,

							'numero' =>
							!empty($numero)
							? $numero
							: 'S/N',

							'bairro' =>
								$dadosCliente['address2'],

							'estado' =>
								$dadosCliente['state'],

							'cidade' =>
								$dadosCliente['city'],

							'complemento' =>
								''
						)
				),

			'servico' =>
				array(
					'descricao' =>
						str_replace(
							array(
								"\r\n",
								"\r",
								"\n"
							),
							'\n',
							$descricaoServico
						),

					'valor' =>
						(float)
						$invoice['total']
				),

			'fatura' =>
				array(
					'numero' =>
						$invoiceId,

					'vencimento' =>
						$invoice['duedate'],

					'link_visualizacao' =>
						getUrlCurta(
							'https://grupothx.com/viewinvoice?i='.
							base64_encode(
								$invoiceId
							)
						)
				),

			'issqn' =>
				array(
					'caso_especial' =>
						false
				)

		), JSON_UNESCAPED_UNICODE
	);

	return
	'NFSE.start(JSON.parse(new TextDecoder().decode(Uint8Array.from(atob("' .
	base64_encode(
		$jsonNota
	) .
	'"), c => c.charCodeAt(0)))))';
}

function botaoNFSE($invoiceId)
{
	$comando = geraComandoNFSE($invoiceId);

	if(!$comando){
		return '';
	}

	$comando = json_encode($comando);

	return '
	<a
		class="btn btn-warning"
		onclick=\'
			var comando = '.$comando.';

			navigator.clipboard.writeText(comando);

			window.open(
				"https://www.nfse.gov.br/EmissorNacional/DPS/Pessoas?auto_nfse=1",
				"_blank"
			);

			return false;
		\'
		title="Gerar NFS-e '.$invoiceId.'"
	>
		<i class="fas fa-bolt"></i>
		Gerar NFS-e
	</a>';
}



function getDadosClienteById($id)
{
	$ret = localAPI( 'GetClientsDetails', array('clientid' => $id), false);
	logModuleCall('/tarifasTHX.php', __FUNCTION__ , $ret, '', '');
	return $ret;
}

// As ferramentas administrativas WHM/cPanel só se aplicam a serviços cPanel.
function thxServicoUsaCpanel(int $idServico): bool
{
    if ($idServico <= 0) {
        return false;
    }
    return Capsule::table('tblhosting as h')
        ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
        ->join('tblservers as s', 's.id', '=', 'h.server')
        ->where('h.id', $idServico)
        ->where('p.servertype', 'cpanel')
        ->where('s.type', 'cpanel')
        ->exists();
}

function getDadosHospedagemById($id)
{
    $ret = localAPI('GetClientsProducts', ['serviceid' => $id], false);
    logModuleCall('/tarifasTHX.php', __FUNCTION__, ['serviceid' => $id], $ret, '', []);

    return isset($ret['products']['product'][0]) ? $ret['products']['product'][0] : [];
}
function getDadosTicketById($id)
{
	$ret = localAPI( 'GetTicket', array('ticketid' => $id), false);
	logModuleCall('/tarifasTHX.php', __FUNCTION__ , $ret, '', '');
	return $ret;
}



function getEmailTemplate($name, $vars)
{
	$assunto = '-';
	$html = '--';

	foreach( Capsule::table('tblemailtemplates') -> where('name', '=', $name) -> get() as $template )
	{
			$assunto = $template->subject;
			$html = $template->message;
	}

	logModuleCall('/tarifasTHX.php', __FUNCTION__ , $vars, $assunto, $html);
	return $html;
}

function replaceVars($str, $variaveis)
{
    logModuleCall('/tarifasTHX.php', __FUNCTION__, $variaveis, $variaveis, $str);

    if (isset($variaveis['mergefields'])) {
        foreach ($variaveis['mergefields'] as $key => $valor) {
            if (is_scalar($valor) || $valor === null) {
                $str = str_replace('{$' . $key . '}', (string) $valor, $str);
            }
        }

        return $str;
    }

    return $str;
}
##fim hoohk whatsapp
function soNumeros($str)
{
	return preg_replace("/[^0-9]/", "", $str);
}

function setDescontoAvista($valor)
{
	try
	{
		$valor -= 2.5;
		return @number_format($valor, 2, '.', '');
	}
	catch( Exception $e )
	{
		X::sendErrors($e->getMessage(), __CLASS__.'>'.__FUNCTION__.'>'.__LINE__);
	}
}

function moeda2($valor,$separador='.')
{
	try
	{
		return @number_format($valor, 2, $separador, '');
	}
	catch( Exception $e )
	{
		X::sendErrors($e->getMessage(), __CLASS__.'>'.__FUNCTION__.'>'.__LINE__);
	}
}

function checkJuros($valor, $vencimento)
{
	$ret = array('valor' => $valor, 'multa' => 0, 'juros' => 0, 'dias_atrasados' => 0);


	$diferenca = strtotime(date('Y-m-d')) - strtotime($vencimento);
    $ret['dias_atrasados'] = (int)floor( $diferenca / (60 * 60 * 24));

    if($ret['dias_atrasados'] > LIMITE_ATRAZO)
    {
		$ret['multa'] = $valor * PERCENTUAL_MULTA;
		$ret['juros'] = $valor * (PERCENTUAL_JUROS * $ret['dias_atrasados']);
		$ret['valor'] += ($ret['multa'] + $ret['juros']);
		$ret['valor'] = round($ret['valor'], 2);
		$ret['multa'] = round($ret['multa'], 2);
		$ret['juros'] = round($ret['juros'], 2);
		$ret['dias_atrasados'] = ($ret['dias_atrasados']);
	}
	else
	{
		$ret['dias_atrasados'] = 0;
	}


	//echo $ret['dias_atrasados'];

	return $ret;


}

function formataData($data)
{
	$padrao = '%d de %B de %Y';
	return strftime($padrao, strtotime($data));
}


function alexa($msg, int $timeout = 0)
{
    $url = 'https://alexa.grupothx.com.br/'.urlencode($msg);
    if ($timeout < 1) {
        my_file_get_contents($url);
        return;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>min(3,$timeout),
        CURLOPT_TIMEOUT=>$timeout,
    ]);
    curl_exec($ch);
    curl_close($ch);
}


function criaTarefaKamban($tarefa, $prazo = '1 hora', $cliente = 'WHMCS')
{
	$ch = curl_init();
	curl_setopt($ch, CURLOPT_URL, 'https://kamban.grupothx.com.br/addtarefa/'.urlencode($tarefa).'/'.urlencode($prazo).'/'.urlencode($cliente).'/'.urlencode('https://grupothx.com.br/whmcs-ico.png'));
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
	$response = curl_exec($ch);
	curl_close($ch);
}

function my_file_get_contents( $site_url ){
	$ch = curl_init();
	$timeout = 5; // set to zero for no timeout
	curl_setopt ($ch, CURLOPT_URL, $site_url);
	curl_setopt ($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
	ob_start();
	curl_exec($ch);
	curl_close($ch);
	$file_contents = ob_get_contents();
	ob_end_clean();
	return $file_contents;
}

//?TOKEN_CIELO=hTHXgTFRDE4321EGrupoDERFRE321lL
$formasdepagamento = array(
'deposito_ou_transferencia' => array('D','Depósito ou Transferência', 0,0, 0, 'N', 'success','deposito_ou_transferencia'),
'gofasgerencianetboleto' => array('G','Gerencianet Boleto',TAXA_GERENCIANET, 0, 0, 'G', 'danger', 'gofasgerencianetboleto')
);

function logoffX()
{
	#LOGOFF DE SEGURANCA RECOLOCAR ASSIMQUE PUDER
	 if(isset($_SESSION))
	 {
	 	unset($_SESSION);
	 	session_destroy();
	 }
}
function logoffSecurity()
{
	if(isset($_GET['nowlogin']))
	{
		return logoffX();
	}
	if(! isset($_SERVER['HTTP_REFERER'][1]))
	{
		return logoffX();
	}
	$referer = parse_url($_SERVER['HTTP_REFERER']);
	if($referer['host'] != DOMINIO_WHMCS)
	{
		return logoffX();
	}
	return;
}
function tiracento($texto)
{
    $trocarIsso = array('à','á','â','ã','ä','å','ç','è','é','ê','ë','ì','í','î','ï','ñ','ò','ó','ô','õ','ö','ù','ü','ú','ÿ','À','Á','Â','Ã','Ä','Å','Ç','È','É','Ê','Ë','Ì','Í','Î','Ï','Ñ','Ò','Ó','Ô','Õ','Ö','O','Ù','Ü','Ú','Ÿ');
    $porIsso = array('a','a','a','a','a','a','c','e','e','e','e','i','i','i','i','n','o','o','o','o','o','u','u','u','y','A','A','A','A','A','A','C','E','E','E','E','I','I','I','I','N','O','O','O','O','O','o','U','U','U','Y');
    $titletext = str_replace($trocarIsso, $porIsso, $texto);
    return $titletext;
}

// Padrão THX: templates existentes ou conteúdo personalizado, pela API nativa WHMCS.
// O retorno booleano padrão preserva as chamadas antigas.
function enviaEmailTHX($template, $id, $assunto = '', $html = '', $retornoCompleto = false)
{
    if ($html !== '') {
        $values = [
            'id' => (int)$id,
            'customtype' => 'general',
            'customsubject' => $assunto,
            'custommessage' => $html
        ];
    } else {
        $values = [
            'messagename' => $template,
            'id' => $id
        ];
    }

    $results = localAPI('SendEmail', $values, 'deljdl');

    return $retornoCompleto ? $results : (($results['result'] ?? '') === 'success');
}

function getDadosBoletoHtmlTHX($invoiceId, $html = false)
{
	return;
	$ret = '';

	foreach (Capsule::table('gofasgerencianetboleto')->where("invoice_id", '=', $invoiceId)->get() as $gorfas)
	{
		if($html)
		{
			$ret='
			<br />Linha Digitável do Boleto
			<br /><strong>'.$gorfas->barcode.'</strong>
			<br /><br />
			Vencimento do Boleto
			<br />
			<strong>'.$gorfas->expire_at.'</strong>
			<br /><br />
			<a href="'.$gorfas->link.'"><strong>Imprimir Boleto</strong></a>
			<br />
			Caso seu programa de email bloqueie o link acima, copie o endereço abaixo:
			<br />'.$gorfas->link.'<br />';
		}
		else
		{
			$ret=
'Linha Digitável do Boleto
*'.$gorfas->barcode.'*


Vencimento do Boleto
*'.$gorfas->expire_at.'*


Imprimir Boleto
*'.$gorfas->link.'*';
		}
	}

	return $ret;
}

function enviaWhatsAppTodosOsContatos($clienteId, $msg, $imagem = '', $code = '', $document = '', $tipo_msg = 1, $title = '', $linkDescription = '', $linkUrl = '', $prioridade = 0)
{
    $cliente = Capsule::table('tblclients')->where('id', $clienteId)->first();
    if (!$cliente) { throw new RuntimeException('Cliente não encontrado.'); }

    $campo = Capsule::table('tblcustomfields')->where('type', 'client')->orderBy('sortorder')->orderBy('id')->first(['id', 'fieldname']);
    if (!$campo || !preg_match('/whats/i', $campo->fieldname)) {
        return 'bloqueado: conferir campo de preferência WhatsApp';
    }
    if (Capsule::table('tblcustomfieldsvalues')->where('fieldid', $campo->id)->where('relid', $clienteId)->value('value') === 'on') {
        return 'bloqueado pelo cliente';
    }

    $primeiro = static function ($nome) {
        return preg_split('/\s+/u', trim((string)$nome))[0];
    };
    $nomeCliente = trim($cliente->firstname.' '.$cliente->lastname);
    $contatos = array_merge([(array)$cliente], getClientContacts($clienteId));
    $telefones = [];
    $confirmados = 0;
    $falhas = 0;
    foreach ($contatos as $contato) {
        $telefone = normalizaTelefone($contato['phonenumber'] ?? '');
        if ($telefone === '' || isset($telefones[$telefone])) { continue; }
        $telefones[$telefone] = true;
        $mensagem = strtr($msg, [
            '{primeiro_nome}' => $primeiro($contato['firstname'] ?? ''),
            '{nome}' => trim(($contato['firstname'] ?? '').' '.($contato['lastname'] ?? '')),
            '{primeiro_nome_cliente}' => $primeiro($cliente->firstname),
            '{nome_cliente}' => $nomeCliente,
        ]);
        if (enviaWhatsApp($telefone, $mensagem, $imagem, $code, $document, $tipo_msg, $title, $linkDescription, $linkUrl, $prioridade, true)) {
            $confirmados++;
        } else {
            $falhas++;
        }
    }
    if (!$telefones) { return 'bloqueado: nenhum telefone disponível'; }
    if ($falhas) {
        return 'revisão necessária: '.$confirmados.' na fila; '.$falhas.' sem confirmação';
    }
    return 'na fila';
}

function enviaWhatsApp($whatsNumber, $msg, $imagem = '', $code = '', $document = '', $tipo_msg = 1, $title = '', $linkDescription = '', $linkUrl = '', $prioridade = 0, $confirmarFila = false)
{
    if ($whatsNumber == '') {
        return false;
    }

    // Mantém o comportamento original.
    preg_match_all('!\d+!', $whatsNumber, $matches);
    $whatsNumber = implode('', $matches[0]);
    $msg = strip_tags($msg);

    $host = 'autoresponder.grupothx.com.br';
    $path = '/api/createMessage';

    $dados = [
        'whatsnumber'     => $whatsNumber,
        'mensagem'        => $msg,
        'imagemcabecalho' => $imagem,
        'tipo_msg'        => $tipo_msg,
        'code'            => $code,
        'document'        => $document,
        'arquivo_local'   => $title,
        'tipo_arquivo'    => $linkDescription,
        'url_arquivo'     => $linkUrl,
        'prioridade'      => $prioridade
    ];

    $json = json_encode(
        $dados,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );

    // Confirmação opcional da fila, sem alterar o retorno dos usos antigos.
    if ($confirmarFila) {
        $ch = curl_init('https://'.$host.$path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $resp = json_decode((string)$body, true);
        return $http === 202 && ($resp['status'] ?? $resp['success'] ?? false) === true;
    }

    // Mantém a validação do certificado TLS habilitada.
    $context = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'peer_name'        => $host
        ]
    ]);

    $socket = @stream_socket_client(
        'tls://' . $host . ':443',
        $errno,
        $errstr,
        2,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if ($socket) {
        stream_set_timeout($socket, 2);

        $request = "POST {$path} HTTP/1.1\r\n"
            . "Host: {$host}\r\n"
            . "Content-Type: application/json\r\n"
            . "Accept: application/json\r\n"
            . "Content-Length: " . strlen($json) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $json;

        // Envia todo o conteúdo, tratando escritas parciais.
        $total = strlen($request);
        $enviado = 0;

        while ($enviado < $total) {
            $bytes = @fwrite($socket, substr($request, $enviado));

            if ($bytes === false || $bytes === 0) {
                break;
            }

            $enviado += $bytes;
        }

        @fflush($socket);
        fclose($socket);
    }

    // Preserva o retorno esperado pelo sistema antigo.
    return true;
}

function logSlack($msg, $assunto = '')
{
		$message = '{"text": "*'.$assunto.'* ```'.$msg.'```"}';
		$ch = curl_init(URL_LOG_SLACK);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
		curl_setopt($ch, CURLOPT_POSTFIELDS, $message);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		$result = curl_exec($ch);
		curl_close($ch);
		return $result;
}


function enviaLogTHX($custommessage)
{
	return logSlack($custommessage, 'enviaLogTHX');
}


function enviaLogTHXJdl($msg)
{
	return logSlack($msg, "Notificação Grupo THX Log");
	$command = "sendadminemail";
	 $adminuser = "deljdl"; // nome de usuário do Admin
	 $values["messagename"] = "Mention Notification";
	 $values["custommessage"] = $msg;
	 $values["customsubject"] = "Notificação Grupo THX Log :: ".date('d/m/Y G:s');
	 $results = localAPI($command,$values,$adminuser);
	 return $results;
}

function sendErrorsToAdmin($msg, $subject ='Houve um erro no sistema')
{
	if (!is_string($msg)) {
        $msg = print_r($msg, true);
    }

	$command = "sendadminemail";
	$adminuser = "deljdl"; // nome de usuário do Admin
	$values["messagename"] = "Mention Notification";
	$values["custommessage"] = $msg;
	$values["customsubject"] = $subject;
	$results = localAPI($command,$values,$adminuser);

	criaTarefaKamban($msg, '1 hora', $subject);
	alexa($subject);

	return $results;
}

function logGateways($dados, $path = false, $filename = false){


	if(! $path)
	{
		$path = date('d-m-Y');
	}

	if(! $filename)
	{
		$filename = 'log.txt';
	}

	$dirToLog = ROOT_WHMCS.'thx/logs-gateways/'.$path;

	if(! is_dir($dirToLog))
	{
		mkdir($dirToLog);
	}

	$quebra = chr(13).chr(10);
    $cabecalho = $quebra.date('d/m/Y G:s:i').$quebra;
    $fim = $quebra.$quebra.$quebra;
    $dados = $cabecalho.'<pre>'.print_r($dados,1).'</pre>'.$fim;
	$dados.= '<hr />POST<pre>'.print_r($_POST,1).'</pre>'.$fim;
	$dados.= '<hr />GET<pre>'.print_r($_GET,1).'</pre>'.$fim;
    $abre = fopen($dirToLog.'/'.$filename, 'a');
    $escreve = fwrite($abre, $quebra.$dados);
    fclose($abre);
}

function logGrupoTHX($dados, $path, $filename){
	$quebra = chr(13).chr(10);
    $cabecalho = $quebra.date('d/m/Y G:s:i').$quebra;
    $fim = $quebra.$quebra.$quebra;
    $dados = $cabecalho.'<pre>'.print_r($dados,1).'</pre>'.$fim;
    $abre = fopen(ROOT_WHMCS.'thx/logs-gateways-todos/'.$path.'/'.$filename, 'a');
    $escreve = fwrite($abre, $quebra.$dados);
    fclose($abre);
}


function criaNovaFatura($userid, $descricao, $valor, $diasParaVencimento = 1, $avisaAgoraPorEmail = '1')
{
	logSlack("$userid, $descricao, $valor, $diasParaVencimento, $avisaAgoraPorEmail", 'criaNovaFatura WHMCS');

	$command = 'CreateInvoice';
	$postData = array(
	    'userid' => $userid,
	    'status' => 'Unpaid',
	    'sendinvoice' => $avisaAgoraPorEmail,
	    'paymentmethod' => '',
	    'taxrate' => '',
	    'date' => date('Y-m-d'),
	    'duedate' => date('Y-m-d', mktime(0, 0, 0, date('m'), date('d') + $diasParaVencimento, date('Y'))),
	    'itemdescription1' => $descricao,
	    'itemamount1' => $valor,
	    'itemtaxed1' => '0',
	    'autoapplycredit' => '0'
	);

	logSlack(print_r($postData, 1), 'criaNovaFatura WHMCS postData');


	$adminUsername = ADMIN_THX; // Optional for WHMCS 7.2 and later

	$result = localAPI($command, $postData, $adminUsername);


	if(isset($result['invoiceid']))
	{
		##############################Tentando atualizar o valor
		$command = 'UpdateInvoice';
		$postData = array(
			'invoiceid' => $result['invoiceid'],
			'itemamount' => array(1 => $valor),
		);

		$results = localAPI($command, $postData, $adminUsername);
		logSlack(print_r($postData, 1), 'UpdateInvoice WHMCS postData');
		logSlack(print_r($results, 1), 'UpdateInvoice WHMCS results');

	}
	##############################TEntando atualizar o valor fim

	// Array
	// (
	//     [result] => success
	//     [invoiceid] => 7044
	//     [status] => Unpaid
	// )

	return isset($result['invoiceid']) ? $result['invoiceid'] : 0;
}

function checkLoginWHMCS()
{
    if(empty($_SESSION['adminid']) || $_SESSION['adminid'] != 1)
    {
        http_response_code(403);
        die('Acesso negado');
    }

	//chamada e includes
	//if(!function_exists('checkLoginWHMCS')) die('Acesso negado'); checkLoginWHMCS();
}

// Integração NFS-e compartilhada. Nenhuma operação é executada ao carregar o arquivo.
final class ThxNfseEmissaoNaoAplicavel extends \DomainException {}

final class ThxNfseHomologacao
{
    const TABLE = 'mod_thx_nfse_homolog';
    const ENDPOINT = 'https://nfse.grupothx.com.br/api.php';
    private static string $ambiente = 'homologacao';

    public static function table(): string
    {
        return self::$ambiente === 'producao' ? 'mod_thx_nfse_producao' : self::TABLE;
    }

    public static function setEnvironment(string $ambiente): void
    {
        if (!in_array($ambiente,['homologacao','producao'],true)) {
            throw new \DomainException('Ambiente da NFS-e indisponível. Reabra o modal.');
        }
        self::$ambiente = $ambiente;
    }

    public static function environment(): array
    {
        [$http,$reply] = self::request(['acao'=>'ambiente']);
        if ($http !== 200 || !in_array($reply['ambiente'] ?? '',['homologacao','producao'],true)
            || !is_bool($reply['pronto'] ?? null)) return ['ambiente'=>'','pronto'=>false];
        return $reply;
    }

    public static function isAdmin(array $vars): bool
    {
        $admin = (int)($_SESSION['adminid'] ?? 0);
        return $admin > 0 && (!isset($vars['adminid']) || (int)$vars['adminid'] === $admin);
    }

    public static function adminToken(): string
    {
        $token = function_exists('generate_token') ? \generate_token('plain') : '';
        return is_string($token) ? $token : '';
    }

    public static function validAdminToken($supplied): bool
    {
        $token = self::adminToken();
        return $token !== '' && is_string($supplied) && hash_equals($token,$supplied);
    }

    public static function invoice(int $id): object
    {
        $invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
        if (!$invoice) throw new \DomainException('Fatura não encontrada.');
        return $invoice;
    }

    public static function directory(bool $create = false, ?string $ambiente = null): string
    {
        if (!function_exists('curl_init') || !function_exists('mb_strlen')) {
            throw new \DomainException('Habilite cURL e mbstring no PHP do WHMCS.');
        }
        $root = realpath(ROOT_WHMCS);
        $web = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
        $suffix = '.whmcs-nfse-'.($ambiente ?? self::$ambiente).'-'.substr(hash('sha256',(string)$root),0,12);
        if (!$web && $root && PHP_SAPI === 'cli') {
            // Cron não recebe DOCUMENT_ROOT. Reuse só a pasta privada que o
            // painel já criou para este checkout e ambiente, sem criá-la no CLI.
            $candidates = [];
            for ($parent = dirname($root); dirname($parent) !== $parent; $parent = dirname($parent)) {
                $candidate = $parent.'/'.$suffix;
                if (is_dir($candidate) && !is_link($candidate)) $candidates[] = $candidate;
            }
            if (count($candidates) === 1) {
                $path = $candidates[0];
                $web = $root;
                $create = false;
            }
        }
        if (!$root || !$web || dirname($web) === $web) {
            throw new \DomainException('Não foi possível identificar a pasta privada dos PDFs.');
        }
        $path = $path ?? dirname($web).'/'.$suffix;
        $outside = static fn(string $dir): bool => $dir !== $root && $dir !== $web
            && strpos($dir,$root.'/') !== 0 && strpos($dir,$web.'/') !== 0;
        if ($create && $outside($path) && !file_exists($path) && !is_link($path)) @mkdir($path,0700);
        $dir = realpath($path);
        if (!$dir || !$outside($dir) || is_link($path) || !is_dir($dir) || !is_writable($dir)
            || (fileperms($dir) & 0077) !== 0) {
            throw new \DomainException('O PHP do WHMCS não conseguiu acessar a pasta privada dos PDFs.');
        }
        return $dir;
    }

    public static function lookup(int $id): ?object
    {
        if (!Capsule::schema()->hasTable(self::table())) return null;
        return Capsule::table(self::table())->where('invoice_id', $id)->orderBy('revision', 'desc')->first();
    }

    public static function initTable(): void
    {
        Capsule::connection()->statement('CREATE TABLE IF NOT EXISTS '.self::table().' (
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

    public static function patch(string $ref, array $values): void
    {
        Capsule::table(self::table())->where('reference', $ref)->update($values);
    }

    public static function payload(object $invoice, string $ref): string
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

    public static function request(array $params, ?string $body = null, bool $pdf = false): array
    {
        $buffer = '';
        $max = $pdf ? 15*1024*1024 : 256*1024;
        $discovery = ($params['acao'] ?? '') === 'ambiente' && $body === null;
        $url = self::ENDPOINT.($params ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CONNECTTIMEOUT=>$discovery ? 3 : 5, CURLOPT_TIMEOUT=>$discovery ? 6 : ($pdf ? 40 : ($body !== null && ($params['acao'] ?? '') !== 'cancelar' ? 45 : 15)),
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$buffer,$max): int {
                if (strlen($buffer)+strlen($chunk)>$max) return 0;
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        $headers = $discovery ? [] : ['X-THX-NFSE-Ambiente: '.self::$ambiente];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($ch,CURLOPT_HTTPHEADER,$headers);
        $sent = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if (!$sent) return [0, null];
        if ($pdf) return [$http, stripos($type,'application/pdf') === 0 && strncmp($buffer,'%PDF-',5) === 0 ? $buffer : null];
        $json = json_decode($buffer, true);
        return [$http, is_array($json) ? $json : null];
    }

    public static function describe(array $reply): string
    {
        [$http,$data] = $reply;
        if (!$data) return $http ? 'Resposta inesperada da API (HTTP '.$http.').' : 'Falha de comunicação com a API.';
        $msg = trim((string)($data['erro'] ?? ''));
        if ($msg === '') $msg = 'API: '.($data['status'] ?? $data['codigo'] ?? 'resposta recebida').'.';
        foreach (array_slice((array)($data['erros_sefin'] ?? []),0,4) as $item) {
            if (is_array($item)) $msg .= ' '.($item['codigo'] ?? '').' '.($item['descricao'] ?? '');
        }
        $msg = mb_substr('HTTP '.$http.': '.$msg,0,900);
        $codes = self::errorCodes($reply);
        if (in_array('E0244',$codes,true)) {
            $msg .= ' Ação: confira o endereço fiscal do CNPJ do tomador (cidade, UF, CEP, logradouro, número e bairro) no cadastro oficial. Salve os dados corretos no WHMCS e use Emitir NFS-e novamente. Não altere apenas o município mantendo um CEP incompatível.';
        } elseif (in_array('E0008',$codes,true)) {
            $msg .= ' Ação: confira a sincronização do relógio do servidor e a diferença de horário da SEFIN. Consulte a mesma referência antes de qualquer nova tentativa.';
        }
        return $msg;
    }

    public static function errorCodes(array $reply): array
    {
        $codes = [];
        foreach ((array)($reply[1]['erros_sefin'] ?? []) as $item) {
            if (is_array($item) && is_string($item['codigo'] ?? null)) $codes[] = $item['codigo'];
        }
        return array_values(array_unique($codes));
    }

    public static function isMunicipalityRejection(array $reply, string $ref): bool
    {
        [$http,$data] = $reply;
        return $http === 422 && ($data['codigo'] ?? '') === 'EMISSAO_REJEITADA'
            && ($data['status'] ?? '') === 'rejeitada'
            && ($data['referencia'] ?? '') === $ref && ($data['origem'] ?? '') === 'whmcs'
            && ($data['ambiente'] ?? '') === self::$ambiente
            && empty($data['chave']) && self::errorCodes($reply) === ['E0244'];
    }

    public static function municipalityCorrectionPayload(string $original, string $current, string $ref): ?string
    {
        $old = json_decode($original,true,512,JSON_THROW_ON_ERROR);
        $new = json_decode($current,true,512,JSON_THROW_ON_ERROR);
        if (($old['cliente']['documento'] ?? '') === '' || ($old['cliente']['documento'] ?? '') !== ($new['cliente']['documento'] ?? '')) {
            throw new \DomainException('O CPF/CNPJ do tomador foi alterado. Confira a nota e o cadastro antes de reemitir.');
        }
        $before = $old['cliente']['endereco'] ?? [];
        $after = $new['cliente']['endereco'] ?? [];
        $normalize = static fn($v) => preg_replace('/\\s+/u',' ',mb_strtoupper(trim((string)$v),'UTF-8'));
        if ($normalize($before['cidade'] ?? '') === $normalize($after['cidade'] ?? '')
            && $normalize($before['uf'] ?? '') === $normalize($after['uf'] ?? '')) return null;
        foreach (['cidade','uf','cep','logradouro','numero','bairro'] as $field) {
            if (empty($after[$field])) throw new \DomainException('Complete o endereço fiscal do tomador antes de reemitir.');
        }
        // Preserve CNPJ, competência, valor e descrição da operação rejeitada.
        // A nova DPS só recebe uma correção de endereço, com histórico separado.
        $old['referencia'] = $ref;
        $old['cliente']['endereco'] = $after;
        return json_encode($old,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function readResult(array $reply, string $ref): ?array
    {
        [$http,$data] = $reply;
        $status = $data['status'] ?? null;
        if (!in_array($http,[200,202,422],true) || !in_array($status,[
            'autorizada','cancelada','reservada','pendente','enviando','cancelamento_pendente','rejeitada',
        ],true) || ($data['referencia'] ?? '') !== $ref || ($data['origem'] ?? '') !== 'whmcs') return null;
        if (isset($data['ambiente']) && $data['ambiente'] !== self::$ambiente) {
            throw new \DomainException('Resposta de outro ambiente. Operação interrompida.');
        }
        $key = $data['chave'] ?? null;
        if (in_array($status,['autorizada','cancelada'],true)
            && ($http !== 200 || ($data['sucesso'] ?? false) !== true || ($data['ambiente'] ?? '') !== self::$ambiente
                || !is_string($key) || !preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/D',$key))) return null;
        return [$status,$key];
    }

    public static function pdfPath(string $dir, string $ref, string $status): string
    {
        return $dir.'/'.$ref.'-'.$status.'.pdf';
    }

    public static function legacyPath(int $id): string
    {
        return ROOT_WHMCS.'/thx/notasfiscais/'.md5(NOTAS_TOKEN.$id).'.pdf';
    }

    public static function samePdf(string $one,string $other): bool
    {
        if (!is_file($one) || !is_file($other) || is_link($one) || is_link($other)) return false;
        $hash = @hash_file('sha256',$one);
        $otherHash = @hash_file('sha256',$other);
        return is_string($hash) && is_string($otherHash) && hash_equals($hash,$otherHash);
    }

    public static function legacyTestPdf(int $id, bool $confirmarArquivo = false): bool
    {
        $dest = self::legacyPath($id);
        if (!is_file($dest) || !Capsule::schema()->hasTable(self::TABLE)) return false;
        $rows = Capsule::table(self::TABLE)->where('invoice_id',$id)->get(['reference','access_key']);
        if (!$rows->count()) return false;
        try {
            $dir = self::directory(false,'homologacao');
        } catch (\DomainException $e) {
            if ($confirmarArquivo) return false;
            // Sem o arquivo privado para comparar, não reenvie uma possível nota de teste.
            foreach ($rows as $row) if (!empty($row->access_key)) return true;
            return false;
        }
        foreach ($rows as $row) {
            if (self::samePdf($dest,self::pdfPath($dir,$row->reference,'autorizada'))) return true;
        }
        return false;
    }

    public static function syncPdf(string $dir, string $ref, string $status, string $key): string
    {
        $dest = self::pdfPath($dir,$ref,$status);
        if (is_file($dest)) return $dest;
        [$http,$pdf] = self::request(['documento'=>'pdf','chave'=>$key],null,true);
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

    public static function publishLegacyPdf(string $source,int $id): void
    {
        $dest = self::legacyPath($id);
        if (self::samePdf($source,$dest)) {
            if (!@chmod($dest,0644)) throw new \DomainException('Não foi possível liberar a leitura do PDF.');
            return;
        }
        // Só a cópia comprovadamente de teste pode dar lugar a uma nota real.
        // O documento de teste original continua no histórico privado.
        if (self::$ambiente === 'producao' && self::legacyTestPdf($id,true) && @unlink($dest)) {
            clearstatcache(true,$dest);
        }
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
            if (self::samePdf($source,$dest)) return;
            throw new \DomainException('A pasta de notas não está gravável ou já existe outro PDF.');
        }
        $stat = fstat($output);
        $ok = false;
        try {
            $length = filesize($source);
            $ok = $length > 0 && @chmod($dest,0644) && stream_copy_to_stream($input,$output) === $length && fflush($output);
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

    public static function applyResult(string $dir,string $ref,array $result, ?string $message = null, bool $publishLegacy = true): array
    {
        [$status,$key] = $result;
        $patch = ['fiscal_status'=>$status];
        if ($key) $patch['access_key'] = $key;
        if ($status === 'cancelada') $patch['cancel_payload'] = null;
        self::patch($ref,$patch);
        $ready = false;
        $id = (int)substr($ref,7);
        $msg = $message ?? 'Situação fiscal: '.$status.'.';
        if (in_array($status,['autorizada','cancelada'],true) && $key) {
            try {
                if ($publishLegacy && $status === 'cancelada' && self::samePdf(self::legacyPath($id),self::pdfPath($dir,$ref,'autorizada'))) {
                    if (!@unlink(self::legacyPath($id))) $msg .= ' Não foi possível retirar a cópia autorizada da pasta de notas.';
                }
                $pdf = self::syncPdf($dir,$ref,$status,$key);
                $ready = true;
                if ($status === 'autorizada' && $publishLegacy) self::publishLegacyPdf($pdf,$id);
            } catch (\DomainException $e) {
                $msg .= ' '.$e->getMessage().' Use o mesmo botão para tentar recuperar só o PDF.';
            }
        }
        return ['reference'=>$ref,'status'=>$status,'pdf'=>$ready,'legacy'=>is_file(self::legacyPath($id)),'message'=>$msg];
    }

    private static function finishNewEmission(string $dir,string $ref,array $result,string $message,bool $automatico): array
    {
        $out = self::applyResult($dir,$ref,$result,$message);
        // O cron já faz o envio no hook Invoice Created. Consultas/reenvios
        // de uma nota autorizada não passam por aqui.
        if ($automatico || ($out['status'] ?? '') !== 'autorizada') return $out;
        $id = (int)substr($ref,7);
        $pdf = self::legacyPath($id);
        if (empty($out['pdf']) || !self::samePdf($pdf,self::pdfPath($dir,$ref,'autorizada'))) {
            $out['message'] .= ' PDF indisponível para envio; recupere o documento e use Reenviar a mesma nota.';
            return $out;
        }
        try {
            $sent = thxEnviarNotaFiscal($id,$pdf,self::$ambiente === 'homologacao',false);
            $out['message'] .= !empty($sent['email'])
                ? ' Envio por e-mail aceito; notificação WhatsApp processada conforme os contatos cadastrados.'
                : ' Não foi possível confirmar o envio por e-mail. Confira antes de usar Reenviar a mesma nota.';
        } catch (\Throwable $e) {
            error_log('[THX NFS-e] Fatura '.$id.': envio manual incompleto ('.get_class($e).').');
            $out['message'] .= ' A nota está autorizada, mas o envio não foi confirmado por completo. Confira antes de reenviar.';
        }
        return $out;
    }

    public static function verificarSePodeEmitir(int $id): void
    {
        $status = Capsule::table('tblinvoices')->where('id',$id)->value('status');
        $cancelled = ['cancelled','canceled'];
        $orderCancelled = Capsule::table('tblorders')->where('invoiceid',$id)->whereIn('status',['Cancelled','Canceled'])->exists();
        if (!is_string($status) || in_array(strtolower($status),$cancelled,true) || $orderCancelled) {
            throw new ThxNfseEmissaoNaoAplicavel('Fatura ou pedido cancelado. Nenhuma nota foi solicitada.');
        }
    }

    public static function operate(object $invoice,string $dir,string $op,array $input,bool $automatico = false): array
    {
        $id = (int)$invoice->id;
        if ($op==='emitir' && (self::$ambiente==='producao' || $automatico)) {
            self::verificarSePodeEmitir($id);
        }
        self::initTable();
        $pdo = Capsule::connection()->getPdo();
        $lock = 'thx-nfse-'.substr(hash('sha256',Capsule::connection()->getDatabaseName().':'.self::$ambiente.':'.$id),0,48);
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$lock]);
        $granted = (int)$stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        if (!$granted) throw new ThxNfseEmissaoNaoAplicavel('Já existe uma operação em andamento para esta fatura.');
        try {
            $row = self::lookup($id);
            if (!$row && $op === 'cancelar') throw new \DomainException('Não há nota emitida por esta integração para cancelar. Consulte pelo botão Emitir via API.');
            if (!$row && is_file(self::legacyPath($id))
                && !(self::$ambiente === 'producao' && self::legacyTestPdf($id,true))) {
                if ($automatico && self::$ambiente === 'producao'
                    && !self::legacyTestPdf($id)
                    && @file_get_contents(self::legacyPath($id), false, null, 0, 5) === '%PDF-') {
                    return ['reference'=>'fatura-'.$id, 'status'=>'legado', 'pdf'=>true, 'legacy'=>true];
                }
                throw new \DomainException('A fatura já tem um PDF no fluxo antigo. Confirme o histórico antes de tentar emitir outra nota.');
            }
            $correctedBody = null;
            $revision = (int)($row->revision ?? 0);
            $ref = $row->reference ?? 'fatura-'.$id;
            $remote = self::request(['referencia'=>$ref]);
            $found = self::readResult($remote,$ref);
            $reissue = $op === 'emitir' && ($input['reissue'] ?? '') === '1';
            if ($reissue) {
                if (!$row || ($input['reference'] ?? '') !== $ref || ($found[0] ?? '') !== 'cancelada') {
                    throw new \DomainException('Reemissão bloqueada: atualize o modal e confirme o cancelamento anterior.');
                }
                self::applyResult($dir,$ref,$found);
                $ref = 'fatura-'.$id.'-R'.(++$revision);
                $row = null;
                $remote = self::request(['referencia'=>$ref]);
                $found = self::readResult($remote,$ref);
            }
            if ($op === 'cancelar') return self::cancelNote($dir,$row,$remote,$found,$input);
            // Somente ação manual, após uma rejeição fiscal definitiva e uma mudança
            // de município no cadastro. GET por referência reconcilia a DPS na SEFIN.
            if (!$automatico && !$reissue && $row && $row->fiscal_status === 'rejeitada'
                && $row->payload && !$row->access_key && !$row->cancel_payload
                && ($input['reference'] ?? '') === $ref && self::isMunicipalityRejection($remote,$ref)) {
                $next = 'fatura-'.$id.'-R'.($revision+1);
                $correctedBody = self::municipalityCorrectionPayload($row->payload,self::payload($invoice,$next),$next);
                if ($correctedBody !== null) {
                    if (is_file(self::legacyPath($id)) && !self::legacyTestPdf($id,true)) {
                        throw new \DomainException('Já existe PDF fiscal para esta fatura. Confira antes de reemitir.');
                    }
                    $nextRemote = self::request(['referencia'=>$next]);
                    if ($nextRemote[0] !== 404 || ($nextRemote[1]['codigo'] ?? '') !== 'NAO_ENCONTRADO') {
                        throw new \DomainException('Não foi possível confirmar que a próxima referência está livre. Nenhuma nota nova foi solicitada.');
                    }
                    self::applyResult($dir,$ref,$found);
                    $ref = $next;
                    ++$revision;
                    $row = null;
                    $remote = $nextRemote;
                    $found = null;
                }
            }
            $new = !$row;
            if ($new && $found) {
                Capsule::table(self::table())->insert(['reference'=>$ref,'invoice_id'=>$id,'revision'=>$revision,'fiscal_status'=>$found[0]]);
                return self::applyResult($dir,$ref,$found,self::describe($remote));
            }
            if ($row && $found && !in_array($found[0],['reservada','pendente'],true)) {
                if ($row->cancel_payload && $found[0] === 'autorizada') {
                    return ['reference'=>$ref,'status'=>'cancelamento_pendente','pdf'=>false,
                        'message'=>'O cancelamento ainda precisa ser conferido. Use Cancelar via API para verificar a solicitação original.'];
                }
                return self::applyResult($dir,$ref,$found,$found[0] === 'autorizada' ? 'Nota já autorizada. Nenhuma nova emissão foi feita.' : ($found[0] === 'rejeitada' ? self::describe($remote) : null));
            }
            $missing = $remote[0] === 404 && ($remote[1]['codigo'] ?? '') === 'NAO_ENCONTRADO';
            if (!$missing && !in_array($found[0] ?? '', ['reservada','pendente'],true)) {
                throw new \DomainException(self::describe($remote).' Nenhuma emissão nova foi solicitada.');
            }
            if ($row && (!$row->payload || $row->access_key || $row->cancel_payload
                || !in_array($row->fiscal_status,['reservada','pendente','enviando','indeterminado'],true))) {
                throw new \DomainException('Não é possível repetir esta emissão. Nenhuma referência nova foi criada.');
            }
            $body = $correctedBody ?? $row->payload ?? self::payload($invoice,$ref);
            if ($new) Capsule::table(self::table())->insert(['reference'=>$ref,'invoice_id'=>$id,'revision'=>$revision,'payload'=>$body,'fiscal_status'=>'reservada']);
            $reply = self::request([],$body);
            $result = self::readResult($reply,$ref);
            if ($result) return self::finishNewEmission($dir,$ref,$result,self::describe($reply),$automatico);
            $message = self::describe($reply);
            if (in_array($reply[0],[0,202,503],true) || $reply[1] === null || ($reply[1]['codigo'] ?? '') === 'EMISSAO_REJEITADA') {
                $check = self::request(['referencia'=>$ref]);
                $result = self::readResult($check,$ref);
                if ($result) return self::finishNewEmission($dir,$ref,$result,self::describe($check),$automatico);
            }
            $status = $reply[0] === 409 ? 'conflito' : ($reply[0] === 422 ? 'rejeitada' : 'indeterminado');
            self::patch($ref,['fiscal_status'=>$status]);
            return ['reference'=>$ref,'status'=>$status,'pdf'=>false,'message'=>$message.' A referência original foi preservada.'];
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
            $release->closeCursor();
        }
    }

    public static function cancelNote(string $dir,object $row,array $remote,?array $found,array $input): array
    {
        $ref = $row->reference;
        if (($input['reference'] ?? '') !== $ref) throw new \DomainException('A nota mudou. Reabra o modal antes de cancelar.');
        if (($found[0] ?? '') === 'cancelada') return self::applyResult($dir,$ref,$found);
        if (!in_array($found[0] ?? '',['autorizada','cancelamento_pendente'],true) || !$found[1]) {
            throw new \DomainException('Cancelamento bloqueado: '.self::describe($remote));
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
            self::patch($ref,['cancel_payload'=>$body,'access_key'=>$found[1],'fiscal_status'=>'cancelamento_pendente']);
        }
        $reply = self::request(['acao'=>'cancelar'],$body);
        $result = self::readResult($reply,$ref);
        if ($result && in_array($result[0],['cancelada','cancelamento_pendente'],true)) return self::applyResult($dir,$ref,$result,self::describe($reply));
        if (($reply[1]['codigo'] ?? '') === 'CANCELAMENTO_REJEITADO') {
            self::patch($ref,['cancel_payload'=>null,'fiscal_status'=>'autorizada']);
            return ['reference'=>$ref,'status'=>'autorizada','pdf'=>is_file(self::pdfPath($dir,$ref,'autorizada')),'message'=>self::describe($reply)];
        }
        $check = self::request(['referencia'=>$ref]);
        $recovered = self::readResult($check,$ref);
        if (($recovered[0] ?? '') === 'cancelada') return self::applyResult($dir,$ref,$recovered);
        return ['reference'=>$ref,'status'=>'cancelamento_pendente','pdf'=>false,
            'message'=>self::describe($reply).' A solicitação original de cancelamento foi preservada; confira pelo mesmo botão.'];
    }

    public static function outputJson(array $result,int $buffer): void
    {
        while (ob_get_level() >= $buffer) {
            if (!ob_end_clean()) break;
        }
        echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
    }

    public static function respond(array $vars): void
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
            if (!self::isAdmin($vars)) { http_response_code(403); throw new \DomainException('Acesso restrito ao painel do WHMCS.'); }
            $verb = $_SERVER['REQUEST_METHOD'] ?? '';
            if (($op === 'pdf' && $verb !== 'GET') || ($op !== 'pdf' && $verb !== 'POST')) {
                http_response_code(405);
                throw new \DomainException('Método inválido.');
            }
            $id = filter_var(($op === 'pdf' ? $_GET : $_POST)['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new \DomainException('Identificador de fatura inválido.');
            if ($op !== 'pdf' && !self::validAdminToken($_POST['token'] ?? null)) {
                http_response_code(403);
                throw new \DomainException('A validação de segurança do WHMCS não conferiu. Atualize a fatura e reabra o modal.');
            }
            $ambiente = ($op==='pdf' ? $_GET : $_POST)['ambiente'] ?? 'homologacao';
            if (!is_string($ambiente)) throw new \DomainException('Ambiente inválido.');
            self::setEnvironment($ambiente);
            if ($op !== 'pdf') {
                $state = self::environment();
                if ($state['ambiente']!==$ambiente) {
                    throw new \DomainException('O ambiente da NFS-e mudou ou está indisponível. Reabra o modal; nenhuma operação fiscal foi solicitada.');
                }
                if (!$state['pronto']) throw new \DomainException('Produção ainda não validada. Nenhuma operação fiscal foi solicitada.');
                if ($ambiente==='producao' && ($_POST['confirmar_producao']??'')!=='1') {
                    throw new \DomainException('Confirme a operação de produção no modal.');
                }
            }
            $step = 'carregar fatura';
            $invoice = self::invoice($id);
            $step = 'acessar pasta do PDF';
            $dir = self::directory($op !== 'pdf');
            if ($op === 'pdf') {
                $row = self::lookup($id);
                if (!$row || $row->cancel_payload || !in_array($row->fiscal_status,['autorizada','cancelada'],true)
                    || !is_file($path = self::pdfPath($dir,$row->reference,$row->fiscal_status))) {
                    http_response_code(404);
                    throw new \DomainException('PDF da nota fiscal indisponível.');
                }
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="'.self::$ambiente.'-'.$row->reference.'-'.$row->fiscal_status.'.pdf"');
                while (ob_get_level() >= $buffer) {
                    if (!ob_end_clean()) break;
                }
                readfile($path);
                exit;
            }
            $step = $op === 'cancelar' ? 'consultar ou cancelar a nota' : 'consultar, emitir ou recuperar o PDF';
            self::outputJson(self::operate($invoice,$dir,$op,$_POST),$buffer);
        } catch (\DomainException $e) {
            if ((int)http_response_code() < 400) http_response_code(422);
            self::outputJson(['message'=>$e->getMessage()],$buffer);
        } catch (\Throwable $e) {
            error_log('THX NFS-e: diagnóstico '.$trace.' etapa='.$step.' tipo='.get_class($e).' arquivo='.basename($e->getFile()).' linha='.$e->getLine());
            http_response_code(503);
            self::outputJson(['message'=>'Falha no WHMCS ao '.$step.'. Diagnóstico: '.$trace.'. Nenhuma referência nova deve ser criada para recuperar o PDF.'],$buffer);
        }
        exit;
    }

    public static function panel(array $vars,int $id): string
    {
        if (!self::isAdmin($vars) || $id < 1) return '';
        $row = null;
        $api = ['ambiente'=>'','pronto'=>false];
        try {
            $api = self::environment();
            if ($api['ambiente']!=='') {
                self::setEnvironment($api['ambiente']);
                $row = self::lookup($id);
            }
        } catch (\Throwable $e) {
            error_log('THX NFS-e: falha ao carregar o histórico.');
        }
        $esc = static fn(string $v): string => htmlspecialchars($v,ENT_QUOTES,'UTF-8');
        $status = $esc($row->fiscal_status ?? 'não emitida');
        $ambiente = $esc($api['ambiente']);
        $production = $ambiente === 'producao';
        $title = 'NFS-e via API';
        $subtitle = !$api['pronto'] ? 'A API fiscal está indisponível.'
            : ($production ? '' : 'Documento sem validade fiscal.');
        $emitLabel = 'Emitir NFS-e';
        $cancelLabel = 'Cancelar NFS-e';
        $emitDisabled = $api['pronto'] ? '' : ' disabled';
        $ref = $esc($row->reference ?? '');
        $cancelDisabled = $api['pronto'] && in_array($status,['autorizada','cancelada','cancelamento_pendente'],true) ? '' : ' disabled';
        $pdf = false;
        if ($row && !$row->cancel_payload && in_array($status,['autorizada','cancelada'],true)) {
            try {
                $pdf = is_file(self::pdfPath(self::directory(),$ref,$status));
            } catch (\DomainException $e) {
                // A pasta só é criada na primeira ação. A falta do PDF não oculta os botões.
            }
        }
        $hidden = $pdf ? '' : ' hidden';
        $adminPath = trim((string)parse_url(HTTP_WHMCS_ADMIN,PHP_URL_PATH),'/');
        $route = '/'.($adminPath !== '' ? $adminPath.'/' : '').'index.php';
        $endpoint = $esc($route);
        $pdfLink = $esc($route.'?'.http_build_query(['thx_nfse_api'=>'pdf','invoice_id'=>$id,'ambiente'=>$ambiente]));
        $csrf = $esc(self::adminToken());
        $subtitleHtml = $subtitle === '' ? '' : '<p>'.$esc($subtitle).'</p>';
        return <<<HTML
    <div class="col-md-12" style="margin:0 0 15px">
      <div class="alert alert-info thx-nfse-homolog" data-invoice="$id" data-environment="$ambiente" data-endpoint="$endpoint" data-csrf="$csrf" data-status="$status" data-reference="$ref">
        <strong>$title</strong>
        $subtitleHtml
        <p class="thx-nfse-result" role="status">Situação: $status.</p>
        <label>Motivo do cancelamento
          <select class="form-control thx-nfse-reason"><option value="">Selecione</option><option value="1">Erro na emissão</option><option value="2">Serviço não prestado</option><option value="9">Outros</option></select>
        </label>
        <label style="display:block">Justificativa do cancelamento
          <textarea class="form-control thx-nfse-text" rows="2" maxlength="255"></textarea>
        </label>
        <button class="btn btn-primary thx-nfse-action" data-op="emitir" type="button"$emitDisabled>$emitLabel</button>
        <button class="btn btn-danger thx-nfse-action" data-op="cancelar" type="button"$cancelDisabled>$cancelLabel</button>
        <a class="thx-nfse-pdf" href="$pdfLink"$hidden>Baixar PDF</a>
      </div>
    </div>
    HTML;
    }
}
