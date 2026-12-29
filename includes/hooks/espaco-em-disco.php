<?php


//Laravel DataBase
use WHMCS\Database\Capsule;

//Bloqueia o acesso direto ao arquivo
if (!defined("WHMCS")){
	die("Acesso restrito!");
}




require_once dirname(__DIR__,2).'/thx/crons/quota-avisos-core.php';

// Mantém os limites de alerta de thx/crons/quota-check.php.
function dadosAvisoEspacoDiscoThx(array $dados): array
{
    $uso = $dados['diskusage'] ?? null;
    $limite = $dados['disklimit'] ?? null;
    if (!is_numeric($uso) || !is_numeric($limite) || $uso < 0 || $limite <= 0) {
        return [];
    }

    $livre = max(0, $limite - $uso);
    $percentual = round(min(100, $uso * 100 / $limite), 2);

    if ($uso >= $limite) {
        $assunto = 'Limite de espaço em disco atingido';
        $mensagem = 'Sua hospedagem atingiu o limite de armazenamento. É importante liberar espaço para evitar problemas no site e no recebimento de e-mails.';
        $cor = '🟥';
    } elseif ($livre <= 100 || ($livre <= 1024 && $uso * 100 >= $limite * 99)) {
        $assunto = 'Urgente: espaço em disco quase esgotado';
        $mensagem = 'Sua hospedagem está com espaço disponível crítico. Recomendamos liberar espaço o quanto antes para evitar interrupções no site e nos e-mails.';
        $cor = '🟥';
    } elseif ($livre <= 1024 && $uso * 100 >= $limite * 95) {
        $assunto = 'Atenção: pouco espaço disponível na hospedagem';
        $mensagem = 'Sua hospedagem está com pouco espaço disponível. Recomendamos liberar espaço para manter seu site e seus e-mails funcionando normalmente.';
        $cor = '🟧';
    } else {
        $assunto = 'Aviso preventivo de espaço em disco';
        $mensagem = 'Identificamos que sua hospedagem está se aproximando do limite de armazenamento. Estamos avisando com antecedência para que você possa liberar espaço com tranquilidade.';
        $cor = '🟨';
    }

    $blocos = (int) floor($percentual / 10);
    return [
        'espaco_em_disco_status_assunto' => $assunto,
        'espaco_em_disco_mensagem' => $mensagem,
        'espaco_em_disco_porcentagem_usada' => $percentual,
        'espaco_em_disco_porcentagem_disponivel' => round(100 - $percentual, 2),
        'espaco_em_disco_total' => $limite / 1000,
        'espaco_em_disco_usado' => round($uso / 1000, 2),
        'espaco_em_disco_disponivel' => round($livre / 1000, 2),
        'espaco_em_disco_plano' => $dados['name'],
        'espaco_em_disco_dominio' => $dados['domain'],
        'espaco_em_disco_barra_whatsapp' => str_repeat($cor, $blocos) . str_repeat('⬜', 10 - $blocos) . ' ' . $percentual . '%',
    ];
}

function mensagemWhatsEspacoEmDiscoThx(string $nome, array $aviso): string
{
    return "Olá *{$nome}*! 👋\n\n"
        . "*{$aviso['espaco_em_disco_status_assunto']}*\n\n"
        . "{$aviso['espaco_em_disco_mensagem']}\n\n"
        . "*Domínio:* {$aviso['espaco_em_disco_dominio']}\n"
        . "*Plano:* {$aviso['espaco_em_disco_plano']}\n"
        . "*Espaço contratado:* {$aviso['espaco_em_disco_total']} GB\n"
        . "*Utilizado:* {$aviso['espaco_em_disco_usado']} GB ({$aviso['espaco_em_disco_porcentagem_usada']}%)\n"
        . "*Disponível:* {$aviso['espaco_em_disco_disponivel']} GB\n"
        . "{$aviso['espaco_em_disco_barra_whatsapp']}\n\n"
        . "Podemos ajudar você a liberar espaço gratuitamente, excluindo e-mails com mais de um ano, mediante sua autorização.\n\n"
        . "Se desejar solicitar a limpeza ou, caso prefira, ampliar seu plano, basta responder a esta mensagem.";
}

add_hook('EmailPreSend', 1, function($vars) {
    if ($vars['messagename'] !== 'Espaço em Disco Aviso') {
        return;
    }

    try {
        $hestia = thxQuotaAvisoHestiaParaEnvio((int)$vars['relid']);
    } catch (Throwable $e) {
        return ['abortsend'=>true];
    }
    if ($hestia === []) return ['abortsend'=>true];
    if ($hestia === false) {
        $dadosArray = localAPI('GetClientsProducts', ['serviceid' => $vars['relid']], false);
        $dados = $dadosArray['products']['product'][0] ?? [];
    } else {
        $dados = $hestia;
    }
    $campos = dadosAvisoEspacoDiscoThx($dados);
    if (!$campos) {
        return;
    }

    $campos['espaco_em_disco_inicio'] = 'Não usado, serve apenas para separa na listagem e organizar';
    $campos['espaco_em_disco_fim'] = 'Não usado, serve apenas para separa na listagem e organizar';
    return $campos;
});

add_hook('EmailTplMergeFields', 1, function($vars) {
   $espaco_em_disco_merge_fields = array();
   $espaco_em_disco_merge_fields['espaco_em_disco_inicio'] = 'ESPAÇO EM DISCO 👇';
   $espaco_em_disco_merge_fields['espaco_em_disco_status_assunto'] = 'Situação da cota para o assunto';
   $espaco_em_disco_merge_fields['espaco_em_disco_mensagem'] = 'Mensagem conforme situação da cota';
   $espaco_em_disco_merge_fields['espaco_em_disco_porcentagem_usada'] = 'Quota % Usada';
   $espaco_em_disco_merge_fields['espaco_em_disco_porcentagem_disponivel'] = 'Quota % Disponível';
   $espaco_em_disco_merge_fields['espaco_em_disco_total'] = 'Quota Total';
   $espaco_em_disco_merge_fields['espaco_em_disco_usado'] = 'Quota Utilizado';
   $espaco_em_disco_merge_fields['espaco_em_disco_disponivel'] = 'Quota Disponível';
   $espaco_em_disco_merge_fields['espaco_em_disco_plano'] = 'Quota Plano Contratado';
   $espaco_em_disco_merge_fields['espaco_em_disco_dominio'] = 'Quota Domínio';
   $espaco_em_disco_merge_fields['espaco_em_disco_fim'] = 'ESPAÇO EM DISCO 👆';
    return $espaco_em_disco_merge_fields;
});