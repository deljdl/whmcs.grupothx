<?php
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('Acesso restrito!');
}

// Único ponto de emissão de novas cobranças Efí e Asaas.
add_hook('EmailPreSend', 0, function ($vars) {
    if (($vars['messagename'] ?? '') !== 'Invoice Created') {
        return;
    }

    $invoiceId = (int) ($vars['relid'] ?? 0);
    if ($invoiceId < 1) return;

    $lockName = 'thx_gateway_invoice_' . $invoiceId;
    $locked = false;

    try {
        $lock = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$lockName]);
        $locked = (int) ($lock->acquired ?? 0) === 1;
        if (!$locked) return;

        $invoice = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        $gateway = $invoice['paymentmethod'] ?? '';
        if (($invoice['result'] ?? '') !== 'success'
            || ($invoice['status'] ?? '') !== 'Unpaid'
            || (float) ($invoice['balance'] ?? $invoice['total'] ?? 0) <= 0
            || !in_array($gateway, ['asaas', 'gofasgerencianetboleto'], true)) {
            return;
        }

        require_once ROOTDIR . '/includes/gatewayfunctions.php';
        $params = getGatewayVariables($gateway);
        if (empty($params['type'])) return;

        $clientId = (int) $invoice['userid'];
        $client = localAPI('GetClientsDetails', ['clientid' => $clientId]);
        if (($client['result'] ?? '') !== 'success') return;

        $params['invoiceid'] = $invoiceId;
        $params['paymentmethod'] = $gateway;
        $params['clientdetails'] = ($client['client'] ?? $client);
        $params['clientdetails']['id'] = $clientId;
        $params['companyname'] = $params['companyname'] ?? '';
        $params['langpaynow'] = $params['langpaynow'] ?? '';
        $params['name'] = $params['name'] ?? $gateway;

        if ($gateway === 'asaas') {
            require_once ROOTDIR . '/modules/gateways/asaas/api.php';
            asaas_get_or_create_charge($params, true);
        } else {
            if (!function_exists('ggnb_process_billet')) {
                require_once ROOTDIR . '/modules/gateways/gofasgerencianetboleto.php';
            }
            ggnb_process_billet($params, true);
        }
    } catch (\Throwable $e) {
        // Não impedir o envio do email: o Pix simples permanece disponível.
        logActivity('THX: falha na emissão do gateway para a fatura #' . $invoiceId);
    } finally {
        if ($locked) {
            try {
                Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            } catch (\Throwable $e) {
                logActivity('THX: falha ao liberar bloqueio da fatura #' . $invoiceId);
            }
        }
    }
});
