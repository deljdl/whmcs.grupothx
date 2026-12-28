<?php
// Read-only: do not charge until filesystem quota enforcement has been validated.
if (!defined('WHMCS')) { http_response_code(404); exit; }
function thxHestiaAdminDiskPage(int $id,object $admin): void
{
    ini_set('display_errors','0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ((int)($admin->roleid ?? 0)!==1) {http_response_code(403);echo 'Acesso administrativo necessário.';return;}
    if (($_SERVER['REQUEST_METHOD'] ?? '')!=='GET') {
        http_response_code(405);header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success'=>false,'message'=>'Alteração de cota Hestia ainda não habilitada.']);return;
    }
    $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    try {
        require_once __DIR__.'/admin-service.php';
        $ctx=thxHestiaAdminServiceContext($id);
        $r=$ctx['remote_user'];
        $used=$r['U_DISK'] ?? null;
        $quota=$r['DISK_QUOTA'] ?? null;
        if (!is_string($used)||!preg_match('/^[0-9]{1,12}$/D',$used) || !is_string($quota)
            || ($quota!=='unlimited' && !preg_match('/^[1-9][0-9]{0,11}$/D',$quota))) {
            throw new ThxHestiaError('Não foi possível confirmar os valores de uso e limite no Hestia.');
        }
        $usedMb=(int)$used;$quotaMb=$quota==='unlimited'?null:(int)$quota;
        $pct=$quotaMb===null?null:round($usedMb*100/$quotaMb,1);
        $format=static fn($v)=>number_format($v/1000,2,',','.').' GB';
        $color=$pct>=90?'progress-bar-danger':($pct>=75?'progress-bar-warning':'progress-bar-success');
        ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Espaço em Disco · HestiaCP</strong></div>
            <div class="panel-body">
                <p>Pacote no Hestia: <strong><?=$esc($r['PACKAGE'] ?? '')?></strong></p>
                <?php if ($pct!==null): ?>
                    <div class="progress" style="height:22px;margin-bottom:10px">
                        <div class="progress-bar <?=$color?>" role="progressbar" aria-valuenow="<?=$esc($pct)?>" aria-valuemin="0" aria-valuemax="100" style="width:<?=$esc(min(100,$pct))?>%"><?=$esc($pct)?>%</div>
                    </div>
                <?php endif; ?>
                <table class="table table-condensed" style="margin-bottom:0">
                    <tr><th>Utilizado</th><th>Disponível (nominal)</th><th>Limite informado</th></tr>
                    <tr><td><?=$esc($format($usedMb))?></td><td><?=$esc($quotaMb===null?'Sem limite definido':$format(max(0,$quotaMb-$usedMb)))?></td><td><?=$esc($quotaMb===null?'Ilimitado':$format($quotaMb))?></td></tr>
                </table>
                <p class="text-muted" style="margin-top:10px">Estatística do Hestia atualizada pelo cron; o limite informado não comprova imposição pelo sistema de arquivos.</p>
            </div>
        </div>
        <div class="alert alert-info">Alteração de espaço e cobrança será habilitada após validação da imposição de cotas neste servidor. Nenhum valor será alterado nesta consulta.</div>
        <?php
    } catch (ThxHestiaError $e) {
        echo '<div class="alert alert-danger" role="alert">'.$esc($e->getMessage()).'</div>';
    } catch (Throwable $e) {
        echo '<div class="alert alert-danger" role="alert">Não foi possível consultar o espaço em disco do Hestia.</div>';
    }
}
