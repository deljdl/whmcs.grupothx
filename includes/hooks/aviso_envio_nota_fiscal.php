<?php


//Bloqueia o acesso direto ao arquivo
if (!defined("WHMCS")){
	die("Acesso restrito!");
}


require_once ROOT_WHMCS . '/tarifasTHX.php';

/**
 * Marca fiscal já configurada no cadastro. Não depende do meio de pagamento.
 */
function thxClienteComNotaFiscal(array $invoice): ?array
{
    $clientId = (int)($invoice['userid'] ?? 0);
    if ($clientId < 1) return null;
    $client = localAPI('GetClientsDetails', ['clientid'=>$clientId], false);
    return ($client['customfields7'] ?? '') === 'on' ? $client : null;
}

function thxEstadoNfseDoEnvio(): array
{
    static $state = null;
    if ($state === null) {
        try {
            $state = ThxNfseHomologacao::environment();
        } catch (\Throwable $e) {
            $state = ['ambiente'=>'','pronto'=>false];
            error_log('[THX NFS-e] Não foi possível consultar o ambiente da API.');
        }
    }
    return $state;
}

/** Pede intervenção só quando o fluxo fiscal não consegue concluir a emissão. */
function thxAvisarFalhaEmissaoNfse(int $invoiceId, string $motivo, bool $resultadoIncerto = false): void
{
    $assunto = 'Falha na emissão da nota fiscal da fatura #'.$invoiceId;
    $orientacao = $resultadoIncerto
        ? 'Consulte a situação da mesma fatura no WHMCS antes de emitir manualmente. Não gere outra nota se já houver autorização.'
        : 'Confira o motivo no painel de notas do WHMCS. Corrija a causa e, se a nota ainda não existir, faça a emissão manual.';
    $url = rtrim(HTTP_WHMCS_ADMIN, '/').'/invoices.php?action=edit&id='.$invoiceId;

    try {
        $email = new \PHPMailer\PHPMailer\PHPMailer();
        $email->CharSet = 'UTF-8';
        $email->From = 'financeiro@grupothx.com.br';
        $email->FromName = 'Grupo THX';
        $email->Subject = $assunto;
        $email->Body = $motivo."\n\n".$orientacao."\n\nFatura no WHMCS: ".$url;
        $email->AddAddress(THX_NFSE_EMAIL_ADMIN, 'Admin');
        if (!$email->Send()) error_log('[THX NFS-e] Falha ao enviar o alerta da fatura '.$invoiceId.'.');
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Falha ao preparar o alerta da fatura '.$invoiceId.'.');
    }

    try {
        alexa($assunto.($resultadoIncerto ? '. Confira se a nota já existe antes de emitir.' : '. Confira no WHMCS.'), 5);
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Falha ao avisar pela Alexa sobre a fatura '.$invoiceId.'.');
    }
}

/**
 * Chamado pelo e-mail Invoice Created, inclusive no reenvio. Não consulta nem
 * altera cobranças e não pede nova revisão fiscal.
 */
function thxNotaFiscalNoInvoiceCreated(int $invoiceId, array $invoice): bool
{
    $clienteMarcado = false;
    try {
        if ($invoiceId < 1 || !thxClienteComNotaFiscal($invoice)) return false;
        $clienteMarcado = true;
        ThxNfseHomologacao::verificarSePodeEmitir($invoiceId);
        $state = thxEstadoNfseDoEnvio();
        $ambiente = $state['ambiente'] ?? '';
        if (!in_array($ambiente, ['producao','homologacao'], true) || empty($state['pronto'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': API fiscal indisponível.');
            thxAvisarFalhaEmissaoNfse($invoiceId, 'A API fiscal está indisponível e não foi possível verificar a nota.', true);
            return false;
        }

        ThxNfseHomologacao::setEnvironment($ambiente);
        $homologacao = $ambiente === 'homologacao';
        $dir = ThxNfseHomologacao::directory(true);
        $fatura = ThxNfseHomologacao::invoice($invoiceId);
        // A referência é consultada antes de emitir; uma nota já autorizada
        // recupera só o PDF, se faltar. Não use reissue neste fluxo.
        $result = ThxNfseHomologacao::operate($fatura, $dir, 'emitir', [], true);
        $status = $result['status'] ?? '';
        if (!in_array($status, ['autorizada','legado'], true) || empty($result['pdf'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': não há PDF autorizado para enviar ('.$status.').');
            if ($status === 'rejeitada') {
                thxAvisarFalhaEmissaoNfse($invoiceId, (string)($result['message'] ?? 'A API fiscal rejeitou a emissão.'));
            } elseif (in_array($status, ['indeterminado','conflito','reservada','pendente','enviando'], true)) {
                thxAvisarFalhaEmissaoNfse($invoiceId, (string)($result['message'] ?? 'A API fiscal não confirmou a emissão. A referência da fatura foi preservada.'), true);
            } elseif ($status === 'autorizada') {
                thxAvisarFalhaEmissaoNfse($invoiceId, (string)($result['message'] ?? 'Nota autorizada, mas PDF indisponível.'). ' Use o mesmo botão no WHMCS para recuperar o PDF; não emita outra nota.', true);
            }
            return false;
        }

        $pdf = ThxNfseHomologacao::legacyPath($invoiceId);
        if ($result['status'] === 'autorizada' && !ThxNfseHomologacao::samePdf(
            $pdf, ThxNfseHomologacao::pdfPath($dir, $result['reference'], 'autorizada')
        )) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': PDF autorizado não foi publicado no caminho padrão.');
            return false;
        }
        try {
            // Primeiro envio e reenvio usam o mesmo remetente, destinatários e
            // preferências do botão manual, sem gerar uma segunda nota.
            thxEnviarNotaFiscal($invoiceId, $pdf, $homologacao, false);
        } catch (\Throwable $e) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': envio fiscal incompleto ('.get_class($e).').');
        }

        return $homologacao && !(defined('DEBUG_NOTAS') && DEBUG_NOTAS);
    } catch (ThxNfseEmissaoNaoAplicavel $e) {
        // Fatura/pedido cancelado ou outra execução já em andamento: sem alerta.
        return false;
    } catch (\DomainException $e) {
        if ($clienteMarcado) thxAvisarFalhaEmissaoNfse($invoiceId, $e->getMessage(), true);
        return false;
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Fatura '.$invoiceId.' sem envio fiscal: '.get_class($e).' no Invoice Created.');
        if ($clienteMarcado) {
            thxAvisarFalhaEmissaoNfse($invoiceId, 'Não foi possível concluir a emissão automática da nota.', true);
        }
        return false;
    }
}
