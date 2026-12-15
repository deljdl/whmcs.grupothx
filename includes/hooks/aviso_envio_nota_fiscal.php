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

/**
 * Chamado pelo e-mail Invoice Created, inclusive no reenvio. Não consulta nem
 * altera cobranças e não pede nova revisão fiscal.
 */
function thxNotaFiscalNoInvoiceCreated(int $invoiceId, array $invoice): bool
{
    try {
        if ($invoiceId < 1 || !thxClienteComNotaFiscal($invoice)) return false;
        $state = thxEstadoNfseDoEnvio();
        $ambiente = $state['ambiente'] ?? '';
        if (!in_array($ambiente, ['producao','homologacao'], true) || empty($state['pronto'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': API fiscal indisponível.');
            return false;
        }

        ThxNfseHomologacao::setEnvironment($ambiente);
        $homologacao = $ambiente === 'homologacao';
        $dir = ThxNfseHomologacao::directory(true);
        $fatura = ThxNfseHomologacao::invoice($invoiceId);
        // A referência é consultada antes de emitir; uma nota já autorizada
        // recupera só o PDF, se faltar. Não use reissue neste fluxo.
        $result = ThxNfseHomologacao::operate($fatura, $dir, 'emitir', [], true);
        if (!in_array($result['status'], ['autorizada','legado'], true) || empty($result['pdf'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': não há PDF autorizado para enviar ('.$result['status'].').');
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
            thxEnviarNotaFiscal($invoiceId, $pdf, $homologacao);
        } catch (\Throwable $e) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': envio fiscal incompleto ('.get_class($e).').');
        }

        return $homologacao && !(defined('DEBUG_NOTAS') && DEBUG_NOTAS);
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Fatura '.$invoiceId.' sem envio fiscal: '.get_class($e).' no Invoice Created.');
        return false;
    }
}
