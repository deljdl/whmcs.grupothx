<?php
require __DIR__ . '/init.php';
require_once ROOTDIR . '/includes/gatewayfunctions.php';
require_once ROOTDIR . '/modules/gateways/asaas/api.php';

use WHMCS\Database\Capsule;

header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
$admin = Capsule::table('tbladmins')->where('id', (int) ($_SESSION['adminid'] ?? 0))->where('roleid', 1)->where('disabled', 0)->first();
if (!$admin) { http_response_code(403); exit('Acesso restrito ao administrador principal do WHMCS.'); }
$_SESSION['asaas_review_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['asaas_review_token'];
$environment = 'production';
$apply = ($_POST['action'] ?? '') === 'apply';
$only = (int) ($_POST['client_id'] ?? 0);
echo '<h2>Revisão de clientes Asaas — Produção</h2><form method="post"><input type="hidden" name="token" value="' . $token . '"><label>ID do cliente (vazio = todos): <input type="number" min="1" name="client_id"></label> <button name="action" value="check">Consultar</button> <button name="action" value="apply" onclick="return confirm(\'Atualizar somente o nome dos clientes elegíveis no Asaas? Sem ID, todos serão corrigidos.\')">Corrigir (todos se ID vazio)</button></form>';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { exit; }
if (!hash_equals($token, (string) ($_POST['token'] ?? '')) || !in_array($_POST['action'] ?? '', ['check', 'apply'], true) || ($only < 0) || (!empty($_POST['client_id']) && !ctype_digit((string) $_POST['client_id']))) { http_response_code(400); exit('Solicitação inválida.'); }
echo '<pre>';
$gateway = getGatewayVariables('asaas');
$key = trim((string) ($gateway['productionApiKey'] ?? ''));
if (!$key) { exit("Token indisponível.\n"); }
$offset = 0;
$errors = 0;
try {
do {
    $page = asaas_api($key, 'GET', 'customers?limit=100&offset=' . $offset . ($only ? '&externalReference=whmcs-client-' . $only : ''), null, $environment);
    foreach ($page['data'] ?? [] as $customer) {
        if (!preg_match('/^whmcs-client-([1-9][0-9]*)$/D', $customer['externalReference'] ?? '', $m)) { continue; }
        $id = (int) $m[1];
        if ($only && $id !== $only) { continue; }
        if ($id === 71) { echo "Cliente 71: revisão manual necessária; ignorado.\n"; continue; }
        try {
            $client = Capsule::table('tblclients')->where('id', $id)->first();
            $name = trim((string) ($client->companyname ?? ''));
            $doc = preg_replace('/\D/', '', (string) ($customer['cpfCnpj'] ?? ''));
            if (strlen($doc) !== 14) { continue; }
            if (!$client || !$name || asaas_cpf_cnpj($id, true) !== $doc) {
                echo "Cliente $id: divergência cadastral; ignorado.\n"; continue;
            }
            if ($name === trim((string) ($customer['name'] ?? ''))) { continue; }
            $matches = asaas_api($key, 'GET', 'customers?externalReference=' . rawurlencode($m[0]) . '&limit=10', null, $environment);
            if (count($matches['data'] ?? []) !== 1 || ($matches['data'][0]['id'] ?? '') !== $customer['id'] || !empty($matches['hasMore'])) {
                echo "Cliente $id: vínculo ambíguo; ignorado.\n"; continue;
            }
            echo "Cliente $id: nome divergente.\n";
            $rows = Capsule::table('asaas_cobrancas')->where('environment', $environment)->where('customer_id', $customer['id'])->get();
            foreach ($rows as $row) {
                $payment = asaas_api($key, 'GET', 'payments/' . rawurlencode($row->charge_id), null, $environment);
                if (($payment['customer'] ?? '') !== $customer['id'] || ($payment['externalReference'] ?? '') !== 'whmcs-invoice-' . $row->invoice_id) {
                    throw new RuntimeException('Vínculo de cobrança divergente.');
                }
                if (in_array($payment['status'] ?? '', ['PENDING', 'OVERDUE'], true)) {
                    echo "  Fatura {$row->invoice_id}: {$payment['status']}\n";
                }
            }
            if ($apply) {
                $updated = asaas_api($key, 'PUT', 'customers/' . rawurlencode($customer['id']), ['name' => $name], $environment);
                if (($updated['id'] ?? '') !== $customer['id'] || ($updated['name'] ?? '') !== $name) { throw new RuntimeException('Atualização não confirmada; consulte novamente.'); }
                echo "  Nome atualizado.\n";
            }
        } catch (Throwable $e) { $errors++; echo "Cliente $id: falha; revisão necessária.\n"; }
    }
    $offset += 100;
} while (!empty($page['hasMore']));
} catch (Throwable $e) { $errors++; echo "Consulta interrompida.\n"; }
echo "\nConcluído. Falhas: $errors</pre>";
