<?php
if (!defined('WHMCS')) { http_response_code(403); exit; }
require_once __DIR__ . '/recorrencias-lib.php';

if (empty($_SESSION['adminid'])) {
    echo '<div class="alert alert-danger">Acesso administrativo necessário.</div>';
    return;
}
$db = thxFluxoPdo();
$msg = '';
$erro = '';
$editId = isset($_GET['recorrencia']) && is_string($_GET['recorrencia']) ? max(0, (int) $_GET['recorrencia']) : 0;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['recorrencia_acao'])) {
        thxFluxoVerificaToken();
        if ($_POST['recorrencia_acao'] === 'inicializar') {
            if (thxFluxoInicializarRecorrencias($db)) {
                $msg = 'Cadastro inicial importado do padrão atual. Nenhum lançamento antigo foi modificado.';
            } else {
                $msg = 'Cadastro já inicializado; nenhuma despesa foi duplicada.';
            }
        } elseif ($_POST['recorrencia_acao'] === 'salvar' && thxFluxoRecorrenciasProntas($db)) {
            $editId = thxFluxoSalvarRecorrencia($db, $_POST);
            $msg = 'Despesa salva. Somente os próximos meses ainda não gerados usarão essa configuração.';
        }
    }
} catch (RuntimeException $e) {
    $erro = $e instanceof PDOException ? 'Não foi possível salvar a configuração no banco. Nenhum lançamento foi solicitado.' : $e->getMessage();
} catch (Throwable $e) {
    $erro = 'Não foi possível processar o cadastro. Confira e tente novamente.';
}
$url = HTTP_WHMCS_ADMIN . '/addonmodules.php?module=fluxo_de_caixa&tab=despesas-recorrentes';
?>
<style>
.thx-recorrencias .thx-resumo {display:flex;flex-wrap:wrap;gap:12px;margin:12px 0 18px}
.thx-recorrencias .thx-card {flex:1 1 170px;border:1px solid #d9e2ec;border-radius:7px;padding:14px}
.thx-recorrencias .thx-card strong {display:block;font-size:22px}
.thx-recorrencias .thx-actions {display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.thx-recorrencias .thx-lista-nomes {max-height:300px;overflow:auto;border:1px solid #ddd;border-radius:4px;padding:10px}
.thx-recorrencias .thx-lista-nomes label {display:block;font-weight:normal}
.thx-recorrencias .panel-heading h3 {margin:0;font-size:16px}
</style>
<div class="thx-recorrencias">
<h2>Despesas recorrentes</h2>
<p>Configure os lançamentos mensais do Caixa sem editar PHP. O histórico já existente é preservado e os crons continuam lendo a tabela de dívidas original.</p>
<?php if ($msg !== ''): ?><div class="alert alert-success"><?= thxFluxoH($msg) ?></div><?php endif; ?>
<?php if ($erro !== ''): ?><div class="alert alert-danger"><?= thxFluxoH($erro) ?></div><?php endif; ?>
<?php
try {
    $prontas = thxFluxoRecorrenciasProntas($db);
} catch (Throwable $e) {
    echo '<div class="alert alert-danger">Não foi possível consultar o cadastro no banco. O Caixa não foi alterado.</div></div>';
    return;
}
if (!$prontas):
try {
    $modelos = thxFluxoModelosPrevia();
    $ultimos = thxFluxoUltimosPagos($db, $modelos, false);
} catch (Throwable $e) {
    echo '<div class="alert alert-danger">Não foi possível consultar o último pagamento. Nenhuma despesa foi criada.</div></div>';
    return;
}
?>
<div class="panel panel-info">
    <div class="panel-heading"><h3>Começar com as despesas que você já utiliza</h3></div>
    <div class="panel-body">
        <p>Importe os <?= count($modelos) ?> modelos atuais. Por padrão, o valor da próxima cobrança será o último valor quitado da mesma despesa; se não houver pagamento anterior, será usado o valor inicial. Você pode escolher um valor fixo no cadastro. A inicialização não cria nem altera cobranças.</p>
        <div class="table-responsive"><table class="table table-striped table-condensed">
        <thead><tr><th>Despesa</th><th>Valor inicial</th><th>Valor previsto</th><th>Vencimento</th></tr></thead><tbody>
        <?php foreach ($modelos as $r): $previsto = thxFluxoPrevisao($r, $ultimos); ?>
        <tr><td><?= thxFluxoH($r['nome']) ?></td><td><?= thxFluxoReal($r['valor']) ?></td><td><strong><?= thxFluxoReal($previsto['valor']) ?></strong><br><small><?= thxFluxoH($previsto['origem']) ?></small></td><td>Dia <?= (int) $r['dia'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <form method="post" action="<?= thxFluxoH($url) ?>">
            <input type="hidden" name="csrf_recorrencia" value="<?= thxFluxoH(thxFluxoToken()) ?>">
            <button class="btn btn-primary" type="submit" name="recorrencia_acao" value="inicializar">Importar cadastro atual</button>
        </form>
    </div>
</div>
<?php else:
try {
    $recorrencias = thxFluxoRecorrencias($db);
    $historicos = thxFluxoHistoricoNomes($db);
    $ultimos = thxFluxoUltimosPagos($db, $recorrencias);
} catch (Throwable $e) {
    echo '<div class="alert alert-danger">Não foi possível consultar as despesas. Tente novamente.</div></div>';
    return;
}
$ativas = 0;
$totalAtivas = 0;
$ocupados = [];
$edicao = ['id' => 0, 'nome' => '', 'valor' => '', 'dia' => 1, 'ativa' => 1, 'paga_inicial' => 0, 'usar_ultimo_pago' => 1, 'nomes_historicos' => '[]'];
foreach ($recorrencias as $rec) {
    if ((int) $rec['ativa'] === 1) {
        $ativas++;
        $totalAtivas += (float) thxFluxoPrevisao($rec, $ultimos)['valor'];
    }
    if ((int) $rec['id'] === $editId) {
        $edicao = $rec;
    }
    foreach (thxFluxoAliases($rec) as $alias) {
        $ocupados[thxFluxoNomeChave($alias)] = (int) $rec['id'];
    }
}
$selecionados = array_fill_keys(array_map('thxFluxoNomeChave', thxFluxoAliases($edicao)), true);
$historicos = thxFluxoNomesUnicos(array_merge($historicos, thxFluxoAliases($edicao)));
natcasesort($historicos);
?>
<div class="thx-resumo">
    <div class="thx-card">Ativas<strong><?= $ativas ?></strong></div>
    <div class="thx-card">Inativas<strong><?= count($recorrencias) - $ativas ?></strong></div>
    <div class="thx-card">Total mensal previsto<strong><?= thxFluxoReal($totalAtivas) ?></strong></div>
</div>
<div class="alert alert-info">Os valores abaixo são previsões. No modo automático, a próxima cobrança usa o último valor quitado da mesma despesa em uma competência anterior. Meses em aberto e meses já preenchidos não serão recalculados. Ao abrir um mês atual ou futuro vazio no Caixa, serão geradas as despesas ativas uma única vez. Dias 29, 30 e 31 são ajustados ao último dia de meses menores.</div>
<div class="panel panel-default">
    <div class="panel-heading"><h3>Despesas cadastradas</h3></div>
    <div class="panel-body">
        <div class="thx-actions"><a href="<?= thxFluxoH($url . '#editar-recorrencia') ?>" class="btn btn-success"><i class="fa fa-plus"></i> Nova despesa</a>
        <a href="<?= thxFluxoH(HTTP_WHMCS_ADMIN . '/addonmodules.php?module=fluxo_de_caixa&tab=evolucao-dividas') ?>" class="btn btn-default">Ver evolução</a></div>
        <div class="table-responsive"><table class="table table-striped table-hover">
            <thead><tr><th>Despesa</th><th>Valor mensal previsto</th><th>Vencimento</th><th>Status</th><th style="text-align:right">Ações</th></tr></thead>
            <tbody><?php foreach ($recorrencias as $rec): $previsto = thxFluxoPrevisao($rec, $ultimos); ?>
                <tr><td><?= thxFluxoH($rec['nome']) ?></td><td><strong><?= thxFluxoReal($previsto['valor']) ?></strong><br><small><?= thxFluxoH($previsto['origem']) ?></small></td><td>Dia <?= (int) $rec['dia'] ?></td>
                <td><span class="label label-<?= $rec['ativa'] ? 'success' : 'default' ?>"><?= $rec['ativa'] ? 'Ativa' : 'Inativa' ?></span></td>
                <td class="text-right"><a class="btn btn-xs btn-default" href="<?= thxFluxoH($url . '&recorrencia=' . (int) $rec['id'] . '#editar-recorrencia') ?>">Editar</a>
                <a class="btn btn-xs btn-info" href="<?= thxFluxoH(HTTP_WHMCS_ADMIN . '/addonmodules.php?module=fluxo_de_caixa&tab=evolucao-dividas&despesa=r:' . (int) $rec['id']) ?>">Evolução</a></td></tr>
            <?php endforeach; ?></tbody></table></div>
    </div>
</div>
<div class="panel panel-primary" id="editar-recorrencia">
<div class="panel-heading"><h3><?= $edicao['id'] ? 'Editar despesa' : 'Nova despesa' ?></h3></div>
<div class="panel-body">
<form method="post" action="<?= thxFluxoH($url . '&recorrencia=' . (int) $edicao['id'] . '#editar-recorrencia') ?>">
<input type="hidden" name="csrf_recorrencia" value="<?= thxFluxoH(thxFluxoToken()) ?>">
<input type="hidden" name="id" value="<?= (int) $edicao['id'] ?>">
<div class="row">
<div class="col-md-6 form-group"><label for="thx-nome">Nome da despesa</label><input class="form-control" id="thx-nome" name="nome" maxlength="255" required value="<?= thxFluxoH($edicao['nome']) ?>"></div>
<div class="col-md-3 form-group"><label for="thx-valor">Valor inicial / fixo (R$)</label><input class="form-control" id="thx-valor" name="valor" type="number" min="0" step=".01" max="999999999999.99" required value="<?= thxFluxoH($edicao['valor']) ?>"></div>
<div class="col-md-3 form-group"><label for="thx-dia">Dia do vencimento</label><input class="form-control" id="thx-dia" name="dia" type="number" min="1" max="31" required value="<?= (int) $edicao['dia'] ?>"></div>
</div>
<div class="form-group"><label for="thx-modo-valor">Como calcular a próxima cobrança</label>
<select class="form-control" name="modo_valor" id="thx-modo-valor">
<option value="ultimo" <?= thxFluxoUsaUltimoPago($edicao) ? 'selected' : '' ?>>Usar último pagamento (automático)</option>
<option value="fixo" <?= !thxFluxoUsaUltimoPago($edicao) ? 'selected' : '' ?>>Usar valor fixo informado</option>
</select>
<p class="help-block">O valor inicial serve de fallback quando não há pagamento anterior. Lançamentos de controle criados como pagos mantêm o valor fixo.</p>
<?php if (isset($ultimos[(int) $edicao['id']])): $ultimo = $ultimos[(int) $edicao['id']]; ?>
<p><strong>Último pagamento:</strong> <?= thxFluxoReal($ultimo['divida_valor']) ?> · <?= sprintf('%02d/%04d', $ultimo['divida_mes'], $ultimo['divida_ano']) ?></p>
<?php endif; ?>
</div>
<div class="checkbox"><label><input type="checkbox" name="ativa" value="1" <?= $edicao['ativa'] ? 'checked' : '' ?>> Ativa: gerar nos próximos meses vazios</label></div>
<div class="checkbox"><label><input type="checkbox" name="paga_inicial" value="1" <?= $edicao['paga_inicial'] ? 'checked' : '' ?>> Criar como paga (somente lançamentos de controle, como a meta de investimentos)</label></div>
<hr>
<h4>Vincular histórico antigo</h4>
<p>Períodos de cobrança entre parênteses no fim da descrição são agrupados automaticamente. Para nomes-base diferentes, selecione apenas os que correspondem à mesma despesa. Os valores e as descrições originais não serão alterados.</p>
<input type="search" class="form-control" id="thx-filtrar-nomes" placeholder="Buscar nome histórico..." style="margin-bottom:8px">
<div class="thx-lista-nomes" id="thx-nomes">
    <?php foreach ($historicos as $n):
        $chave = thxFluxoNomeChave($n);
        if ($chave === '' || $chave === thxFluxoNomeChave($edicao['nome'])) { continue; }
        $bloqueado = isset($ocupados[$chave]) && $ocupados[$chave] !== (int) $edicao['id'];
    ?>
        <label><input type="checkbox" name="nomes_historicos[]" value="<?= thxFluxoH($n) ?>" <?= isset($selecionados[$chave]) ? 'checked' : '' ?> <?= $bloqueado ? 'disabled' : '' ?>> <?= thxFluxoH($n) ?><?= $bloqueado ? ' (vinculada a outra despesa)' : '' ?></label>
    <?php endforeach; ?>
</div>
<br><div class="thx-actions"><button type="submit" name="recorrencia_acao" value="salvar" class="btn btn-primary">Salvar despesa</button><a class="btn btn-default" href="<?= thxFluxoH($url) ?>">Cancelar</a></div>
</form>
</div></div>
<script>
(function(){
    var busca=document.getElementById('thx-filtrar-nomes');
    if(!busca) return;
    busca.addEventListener('input',function(){
        var termo=busca.value.toLocaleLowerCase();
        document.querySelectorAll('#thx-nomes label').forEach(function(el){el.style.display=el.textContent.toLocaleLowerCase().indexOf(termo)!==-1?'':'none';});
    });
}());
</script>
<?php endif; ?>
</div>
