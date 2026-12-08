<?php
require __DIR__ . '/init.php';

use WHMCS\Database\Capsule;

header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
$admin = Capsule::table('tbladmins')->where('id', (int) ($_SESSION['adminid'] ?? 0))->where('roleid', 1)->where('disabled', 0)->first();
if (!$admin) { http_response_code(403); exit('Acesso restrito ao administrador principal do WHMCS.'); }

$services = Capsule::table('tblhosting as h')
    ->join('tblclients as c', 'c.id', '=', 'h.userid')
    ->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')
    ->where('h.domainstatus', 'Active')
    ->whereIn('h.billingcycle', ['Monthly', 'Quarterly', 'Semi-Annually', 'Annually', 'Biennially', 'Triennially'])
    ->where('h.amount', '>', 0)
    ->where('h.nextduedate', '>', '0000-00-00')
    ->orderBy('h.userid')->orderBy('h.nextduedate')
    ->get(['h.id', 'h.userid', 'h.domain', 'h.billingcycle', 'h.nextduedate', 'h.amount', 'c.firstname', 'c.lastname', 'c.companyname', 'p.name as product']);

$groups = [];
foreach ($services as $service) {
    $groups[$service->userid][] = $service;
}
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$adminPath = rawurlencode($customadminpath ?? 'admin');
$cycles = ['Monthly'=>'Mensal', 'Quarterly'=>'Trimestral', 'Semi-Annually'=>'Semestral', 'Annually'=>'Anual', 'Biennially'=>'Bienal', 'Triennially'=>'Trienal'];
echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Revisão de vencimentos</title><style>body{font:15px Arial,sans-serif;margin:24px;color:#222}table{border-collapse:collapse;width:100%;margin-bottom:24px}th,td{padding:8px;border:1px solid #ddd;text-align:left}th{background:#eee}a{color:#1756a0}</style><h1>Serviços recorrentes com vencimentos diferentes</h1><p>Serviços ativos e pagos, agrupados por cliente. Comparação pelo dia do mês do próximo vencimento. Nenhum dado será alterado.</p>';
$count = 0;
foreach ($groups as $id => $rows) {
    $days = array_unique(array_map(static fn($row) => substr($row->nextduedate, 8, 2), $rows));
    if (count($days) < 2) { continue; }
    $count++;
    $client = $rows[0];
    $name = trim($client->firstname . ' ' . $client->lastname);
    if ($client->companyname) { $name .= ' — ' . $client->companyname; }
    echo '<h2>Cliente #' . (int) $id . ' — ' . $escape($name) . '</h2><table><thead><tr><th>Serviço</th><th>Domínio</th><th>Ciclo</th><th>Próximo vencimento</th><th>Valor recorrente</th><th>Ação</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $url = $adminPath . '/clientsservices.php?userid=' . (int) $id . '&id=' . (int) $row->id;
        echo '<tr><td>' . $escape($row->product) . '</td><td>' . $escape($row->domain) . '</td><td>' . $escape($cycles[$row->billingcycle]) . '</td><td>' . $escape(date('d/m/Y', strtotime($row->nextduedate))) . '</td><td>' . number_format((float) $row->amount, 2, ',', '.') . '</td><td><a target="_blank" rel="noopener" href="' . $escape($url) . '">Editar #' . (int) $row->id . '</a></td></tr>';
    }
    echo '</tbody></table>';
}
echo '<p>Clientes encontrados: <strong>' . $count . '</strong></p></html>';
