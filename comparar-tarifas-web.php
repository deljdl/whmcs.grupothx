<?php
require __DIR__ . '/init.php';
use WHMCS\Database\Capsule;
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
$admin = Capsule::table('tbladmins')->where('id', (int) ($_SESSION['adminid'] ?? 0))->where('roleid', 1)->where('disabled', 0)->first();
if (!$admin) { http_response_code(403); exit('Acesso restrito ao administrador principal do WHMCS.'); }
$end = new DateTimeImmutable('first day of this month midnight');
$start = $end->modify('-3 months');
$gateways = ['asaas'=>'Asaas', 'gerencianetcharge'=>'Efí', 'gofasgerencianetboleto'=>'Efí'];
$rows = Capsule::table('tblaccounts')->whereIn('gateway', array_keys($gateways))
    ->where('date', '>=', $start->format('Y-m-d'))->where('date', '<', $end->format('Y-m-d'))
    ->where('amountin', '>', 0)->where('invoiceid', '>', 0)
    ->selectRaw('gateway, COUNT(*) as quantity, SUM(fees) as fees')->groupBy('gateway')->get();
$data = ['Asaas'=>['n'=>0,'fees'=>0], 'Efí'=>['n'=>0,'fees'=>0]];
foreach ($rows as $row) {
    $g = $gateways[$row->gateway];
    $data[$g]['n'] += (int) $row->quantity;
    $data[$g]['fees'] += (float) $row->fees;
}
$money = static fn($v) => 'R$ ' . number_format($v, 2, ',', '.');
$rates = [];
foreach ($data as $g => $d) {
    $key = $g === 'Asaas' ? 'asaas' : 'efi';
    $input = $_GET[$key] ?? '';
    $rates[$g] = is_string($input) && is_numeric(str_replace(',', '.', $input)) && (float) str_replace(',', '.', $input) >= 0
        ? (float) str_replace(',', '.', $input) : ($d['n'] && $d['fees'] > 0 ? $d['fees'] / $d['n'] : null);
}
echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Comparativo de tarifas</title><style>body{font:15px Arial,sans-serif;margin:24px;color:#222}table{border-collapse:collapse;width:100%;margin:16px 0}th,td{padding:10px;border:1px solid #ddd;text-align:left}th{background:#eee}input{width:100px;padding:6px}button{padding:6px}</style><h1>Comparativo de custos — Asaas x Efí</h1><p>Período: '.$start->format('d/m/Y').' a '.$end->modify('-1 day')->format('d/m/Y').' (3 meses completos). Base: transações positivas vinculadas a faturas, registradas no WHMCS.</p>';
echo '<table><tr><th>Gateway</th><th>Pagamentos no período</th><th>Média mensal</th><th>Tarifas registradas</th><th>Tarifa média registrada</th></tr>';
foreach ($data as $g=>$d) {
    echo '<tr><td>'.$g.'</td><td>'.$d['n'].'</td><td>'.number_format($d['n']/3,1,',','.').'</td><td>'.$money($d['fees']).'</td><td>'.($d['n'] ? $money($d['fees']/$d['n']) : 'Sem dados').'</td></tr>';
}
echo '</table><form method="get"><h2>Tarifas efetivas por pagamento</h2><p>Informe as tarifas contratadas ou médias efetivas. Os valores iniciais vêm das taxas registradas no WHMCS, quando disponíveis. Taxas ausentes ou incompletas podem distorcer a estimativa.</p>';
foreach ($rates as $g=>$rate) {
    echo '<label>'.$g.': R$ <input type="number" min="0" step="0.0001" required name="'.($g==='Asaas'?'asaas':'efi').'" value="'.($rate===null?'':number_format($rate,4,'.','')).'"></label> ';
}
echo '<button>Calcular</button></form>';
if ($rates['Asaas'] !== null && $rates['Efí'] !== null) {
    $a=$data['Asaas']['n']/3; $e=$data['Efí']['n']/3;
    $current=$a*$rates['Asaas']+$e*$rates['Efí'];
    $scenarios=['Manter os dois'=>$current,'Todos no Asaas'=>($a+$e)*$rates['Asaas'],'Todos no Efí'=>($a+$e)*$rates['Efí']];
    echo '<h2>Estimativa mensal</h2><table><tr><th>Cenário</th><th>Custo mensal</th><th>Economia mensal</th><th>Economia anual</th></tr>';
    foreach ($scenarios as $label=>$cost) {
        echo '<tr><td>'.$label.'</td><td>'.$money($cost).'</td><td>'.$money($current-$cost).'</td><td>'.$money(($current-$cost)*12).'</td></tr>';
    }
    echo '</table>';
}
echo '<p>Estimativa baseada em pagamentos realizados, não em faturas futuras. Não diferencia Pix e boleto, nem inclui mensalidades, tarifas de emissão sem pagamento ou outros custos. Nenhum dado é alterado.</p></html>';
