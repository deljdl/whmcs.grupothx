<?php
if (!defined('WHMCS')) { http_response_code(403); exit; }
require_once __DIR__ . '/recorrencias-lib.php';

try {
    $db = thxFluxoPdo();
    $prontas = thxFluxoRecorrenciasProntas($db);
    $recorrencias = $prontas ? thxFluxoRecorrencias($db) : [];
    $nomesMap = [];
    $opcoesRec = [];
    foreach ($recorrencias as $rec) {
        $chave = 'r:' . (int) $rec['id'];
        $opcoesRec[$chave] = $rec['nome'] . ($rec['ativa'] ? '' : ' (inativa)');
        foreach (thxFluxoAliases($rec) as $nome) {
            $chaveNome = thxFluxoNomeChave($nome);
            if (array_key_exists($chaveNome, $nomesMap) && $nomesMap[$chaveNome] !== $chave) {
                $nomesMap[$chaveNome] = null; // nomes ambíguos ficam como histórico avulso.
            } else {
                $nomesMap[$chaveNome] = $chave;
            }
        }
    }
    $sql = 'SELECT d.divida_id, d.divida_descricao, d.divida_valor, d.divida_paga, d.divida_ano, d.divida_mes, d.divida_data_pagamento';
    $sql .= $prontas ? ', g.recorrencia_id FROM dividas d LEFT JOIN thx_fluxo_recorrencia_geracoes g ON g.divida_id=d.divida_id' : ', NULL AS recorrencia_id FROM dividas d';
    $linhas = $db->query($sql . ' ORDER BY d.divida_ano, d.divida_mes, d.divida_id')->fetchAll(PDO::FETCH_ASSOC);
    $opcoesHistorico = [];
    foreach ($linhas as &$linha) {
        $nome = thxFluxoNomeBase($linha['divida_descricao']);
        $chaveNome = thxFluxoNomeChave($nome);
        $chaveRec = 'r:' . (int) $linha['recorrencia_id'];
        if (!empty($linha['recorrencia_id']) && isset($opcoesRec[$chaveRec])) {
            $linha['grupo'] = $chaveRec;
        } elseif (isset($nomesMap[$chaveNome])) {
            $linha['grupo'] = $nomesMap[$chaveNome];
        } else {
            $chave = 'h:' . hash('sha256', $chaveNome);
            $linha['grupo'] = $chave;
            $opcoesHistorico[$chave] = $nome !== '' ? $nome : '(sem descrição)';
        }
    }
    unset($linha);
    natcasesort($opcoesRec);
    natcasesort($opcoesHistorico);
    $despesa = is_string($_GET['despesa'] ?? null) ? $_GET['despesa'] : 'todas';
    if ($despesa !== 'todas' && !isset($opcoesRec[$despesa]) && !isset($opcoesHistorico[$despesa])) {
        $despesa = 'todas';
    }
    $modo = ($_GET['situacao'] ?? '') === 'todas' ? 'todas' : 'pagas';
    $selecionadas = array_values(array_filter($linhas, function ($l) use ($despesa, $modo) {
        return ($despesa === 'todas' || $l['grupo'] === $despesa)
            && ($modo === 'todas' || (int) $l['divida_paga'] === 1);
    }));
    $serie = thxFluxoSerieHistorica($selecionadas);
    $ultimoPagamento = null;
    if ($despesa !== 'todas') {
        foreach ($selecionadas as $linha) {
            $ultimoPagamento = thxFluxoPagamentoMaisRecente($ultimoPagamento, $linha);
        }
    }
} catch (Throwable $e) {
    echo '<div class="alert alert-danger">Não foi possível carregar a evolução das dívidas. Nenhum dado foi alterado.</div>';
    return;
}
$titulo = $despesa === 'todas' ? 'Todas as despesas' : ($opcoesRec[$despesa] ?? $opcoesHistorico[$despesa]);
$label = $modo === 'pagas' ? 'Pago' : 'Lançado';
?>
<style>
.thx-evolucao .thx-contadores {display:flex;flex-wrap:wrap;gap:10px;margin:18px 0}
.thx-evolucao .thx-contador {flex:1 1 150px;border:1px solid #d9e2ec;border-radius:7px;padding:13px;text-align:center}
.thx-evolucao .thx-contador strong {display:block;font-size:22px;margin:4px 0}
.thx-evolucao .thx-grafico {position:relative;height:340px;min-height:220px}
.thx-evolucao .thx-periodos {max-height:360px;overflow:auto}
.thx-evolucao .thx-acoes {display:flex;gap:8px;flex-wrap:wrap;align-items:center}
@media(max-width:767px){.thx-evolucao .thx-grafico{height:280px}.thx-evolucao .thx-contador{flex-basis:120px}}
</style>
<div class="thx-evolucao">
    <h2>Evolução de despesas</h2>
    <p>Escolha uma despesa do histórico ou do cadastro recorrente. Os nomes vinculados são reunidos na mesma série; períodos de cobrança no final da descrição são agrupados automaticamente. Despesas diferentes não são misturadas por palavras parecidas.</p>
    <form method="get" action="<?= thxFluxoH(HTTP_WHMCS_ADMIN . '/addonmodules.php') ?>">
        <input type="hidden" name="module" value="fluxo_de_caixa">
        <input type="hidden" name="tab" value="evolucao-dividas">
        <div class="row">
            <div class="form-group col-md-6"><label for="thx-despesa">Despesa</label>
                <select class="form-control" name="despesa" id="thx-despesa">
                    <option value="todas" <?= $despesa === 'todas' ? 'selected' : '' ?>>Todas as despesas</option>
                    <?php if ($opcoesRec): ?><optgroup label="Despesas recorrentes">
                    <?php foreach ($opcoesRec as $key => $nome): ?><option value="<?= thxFluxoH($key) ?>" <?= $key === $despesa ? 'selected' : '' ?>><?= thxFluxoH($nome) ?></option><?php endforeach; ?>
                    </optgroup><?php endif; ?>
                    <?php if ($opcoesHistorico): ?><optgroup label="Outras despesas do histórico">
                    <?php foreach ($opcoesHistorico as $key => $nome): ?><option value="<?= thxFluxoH($key) ?>" <?= $key === $despesa ? 'selected' : '' ?>><?= thxFluxoH($nome) ?></option><?php endforeach; ?>
                    </optgroup><?php endif; ?>
                </select>
            </div>
            <div class="form-group col-md-3"><label for="thx-situacao">Situação</label><select class="form-control" id="thx-situacao" name="situacao">
                <option value="pagas" <?= $modo === 'pagas' ? 'selected' : '' ?>>Apenas pagas</option>
                <option value="todas" <?= $modo === 'todas' ? 'selected' : '' ?>>Todas (incluindo abertas)</option>
            </select></div>
            <div class="form-group col-md-3"><label>&nbsp;</label><div class="thx-acoes"><button class="btn btn-primary" type="submit">Consultar</button>
            <a class="btn btn-default" href="<?= thxFluxoH(HTTP_WHMCS_ADMIN . '/addonmodules.php?module=fluxo_de_caixa&tab=despesas-recorrentes') ?>">Gerenciar recorrentes</a></div></div>
        </div>
    </form>
    <h3><?= thxFluxoH($titulo) ?></h3>
    <?php if (!$serie): ?>
    <div class="alert alert-info">Nenhum lançamento encontrado para a seleção. Se houver descrições antigas diferentes, vincule-as à mesma despesa no cadastro recorrente.</div>
    <?php else:
        $primeiroMes = array_key_first($serie);
        $ultimoMes = array_key_last($serie);
        $primeiro = $serie[$primeiroMes]['valor'];
        $ultimo = $serie[$ultimoMes]['valor'];
        $variacao = $ultimo - $primeiro;
        $soma = array_sum(array_column($serie, 'valor'));
        $quantidade = array_sum(array_column($serie, 'quantidade'));
        $pct = $primeiro !== 0 ? number_format(($variacao / $primeiro) * 100, 1, ',', '.') . '%' : '—';
        if ($variacao > 0 && $primeiro > 0) { $pct = '+' . $pct; }
        $periodoBR = function ($mes) { return substr($mes, 5, 2) . '/' . substr($mes, 0, 4); };
        $labels = $valores = [];
        $cursor = new DateTimeImmutable($primeiroMes . '-01');
        $fim = new DateTimeImmutable($ultimoMes . '-01');
        while ($cursor <= $fim) {
            $periodo = $cursor->format('Y-m');
            $labels[] = $cursor->format('m/Y');
            $valores[] = isset($serie[$periodo]) ? $serie[$periodo]['valor'] / 100 : null;
            $cursor = $cursor->modify('+1 month');
        }
    ?>
    <div class="thx-contadores">
        <div class="thx-contador">Primeiro mês<strong><?= thxFluxoReal($primeiro / 100) ?></strong><?= $periodoBR($primeiroMes) ?></div>
        <div class="thx-contador">Último mês com registro<strong><?= thxFluxoReal($ultimo / 100) ?></strong><?= $periodoBR($ultimoMes) ?></div>
        <?php if ($ultimoPagamento !== null): ?><div class="thx-contador">Último pagamento individual<strong><?= thxFluxoReal($ultimoPagamento['divida_valor']) ?></strong><?= sprintf('%02d/%04d', $ultimoPagamento['divida_mes'], $ultimoPagamento['divida_ano']) ?></div><?php endif; ?>
        <div class="thx-contador">Variação<strong><?= $variacao > 0 ? '+' : '' ?><?= thxFluxoReal($variacao / 100) ?></strong><?= thxFluxoH($pct) ?></div>
        <div class="thx-contador">Total <?= strtolower($label) ?><strong><?= thxFluxoReal($soma / 100) ?></strong><?= (int) $quantidade ?> lançamentos · <?= count($serie) ?> meses</div>
        <div class="thx-contador">Média mensal<strong><?= thxFluxoReal($soma / count($serie) / 100) ?></strong>Meses com registros</div>
    </div>
    <div class="panel panel-default"><div class="panel-body">
        <div class="thx-grafico"><canvas id="thx-grafico-evolucao"></canvas></div>
        <p class="text-muted">Valores históricos reais agrupados pela competência no Caixa. Se houver mais de um lançamento no mês, o gráfico mostra a soma; o último pagamento individual é o lançamento quitado mais recente por competência. Meses sem lançamento ficam em branco. O último mês pode ainda estar incompleto.</p>
    </div></div>
    <div class="row"><div class="col-sm-6"><p><strong>Menor valor mensal:</strong> <?= thxFluxoReal(min(array_column($serie, 'valor')) / 100) ?></p></div>
    <div class="col-sm-6"><p><strong>Maior valor mensal:</strong> <?= thxFluxoReal(max(array_column($serie, 'valor')) / 100) ?></p></div></div>
    <div class="panel panel-default"><div class="panel-heading">Histórico mensal</div>
    <div class="thx-periodos table-responsive"><table class="table table-striped table-condensed"><thead><tr><th>Mês</th><th>Lançamentos</th><th class="text-right">Valor <?= strtolower($label) ?></th></tr></thead><tbody>
    <?php foreach (array_reverse($serie, true) as $periodo => $dados): ?><tr><td><?= $periodoBR($periodo) ?></td><td><?= (int) $dados['quantidade'] ?></td><td class="text-right"><?= thxFluxoReal($dados['valor'] / 100) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
    (function(){
        var canvas=document.getElementById('thx-grafico-evolucao');
        if(!canvas || typeof Chart==='undefined') return;
        var formato=new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'});
        new Chart(canvas,{type:'line',
            data:{labels:<?= json_encode($labels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                datasets:[{label:<?= json_encode($label) ?>,data:<?= json_encode($valores) ?>,borderColor:'#2876bd',backgroundColor:'rgba(40,118,189,.12)',fill:true,tension:0,pointRadius:3,spanGaps:false}]},
            options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},
                scales:{y:{beginAtZero:false,ticks:{callback:function(v){return formato.format(v);}}}},
                plugins:{tooltip:{callbacks:{label:function(ctx){return formato.format(ctx.parsed.y);}}}}}
        });
    }());
    </script>
    <?php endif; ?>
</div>
