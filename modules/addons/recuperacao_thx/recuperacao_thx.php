<?php

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('Acesso restrito');
}

function recuperacao_thx_config()
{
    return [
        'name' => 'Recuperação de Hospedagens THX',
        'description' => 'Identificação de hospedagens inadimplentes para recuperação ou encerramento.',
        'version' => '1.2.0',
        'author' => 'Grupo THX',
    ];
}


function recuperacao_thx_propostas_tabela()
{
    if (!Capsule::schema()->hasTable('mod_recuperacao_thx')) {
        Capsule::schema()->create('mod_recuperacao_thx', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('servico_id')->unique();
            $t->unsignedInteger('cliente_id');
            $t->string('token', 64)->unique();
            $t->string('dominio', 255);
            $t->string('produto', 255);
            $t->unsignedInteger('fatura_pagamento');
            $t->text('faturas');
            $t->decimal('valor', 16, 2);
            $t->decimal('perdao', 16, 2);
            $t->string('status', 32)->default('criada');
            $t->dateTime('created_at');
        });
    }
    // Atualização aditiva: preserva negociações existentes.
    $campos = [
        'enviada_at' => 'dateTime', 'aceita_at' => 'dateTime',
        'aviso_final_at' => 'dateTime', 'pagamento_at' => 'dateTime',
        'concluida_at' => 'dateTime', 'motivo' => 'string',
        'mensagem_apoio' => 'text', 'apoio_at' => 'dateTime', 'pix_notificado_at' => 'dateTime', 'visualizada_at' => 'dateTime', 'url_curta' => 'string', 'ultimo_envio_at' => 'dateTime', 'controle_envios' => 'text',
    ];
    foreach ($campos as $nome => $tipo) {
        if (!Capsule::schema()->hasColumn('mod_recuperacao_thx', $nome)) {
            Capsule::schema()->table('mod_recuperacao_thx', function ($t) use ($nome, $tipo) {
                $t->$tipo($nome)->nullable();
            });
        }
    }
}

function recuperacao_thx_criar_proposta($registro, $simular = false)
{
    $s = $registro['servico'];
    $hoje = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    $faturas = array_values(array_filter($registro['faturas'], static function ($f) use ($hoje) {
        return $f->duedate < $hoje;
    }));
    if (!$faturas) {
        throw new RuntimeException('Não há faturas vencidas elegíveis.');
    }

    $dados = [];
    $compartilhadas = [];
    foreach ($faturas as $f) {
        $prefixo = 'Fatura #'.(int)$f->fatura_id.': ';
        $i = Capsule::table('tblinvoices')->where('id', $f->fatura_id)->where('userid', $s->userid)->first();
        if (!$i) {
            throw new RuntimeException($prefixo.'não encontrada para este cliente.');
        }
        $motivos = [];
        if ($i->status !== 'Unpaid') {
            $motivos[] = 'status atual: '.$i->status.' (esperado: Unpaid)';
        }
        $itens = Capsule::table('tblinvoiceitems')->where('invoiceid', $f->fatura_id)->get();
        $outrosItens = $itens->filter(static function ($item) use ($s) {
            return $item->type !== 'Hosting' || (int)$item->relid !== (int)$s->id;
        });
        if ($outrosItens->count()) {
            $compartilhadas[] = (int)$i->id;
            continue;
        }
        if (!$itens->count()) {
            $motivos[] = 'nenhum item encontrado';
        }
        if ((float)$i->total <= 0) {
            $motivos[] = 'valor total inválido: R$ '.number_format((float)$i->total, 2, ',', '.');
        }
        if ((float)$i->credit != 0) {
            $motivos[] = 'crédito aplicado: R$ '.number_format((float)$i->credit, 2, ',', '.');
        }
        $transacoes = Capsule::table('tblaccounts')->where('invoiceid', $f->fatura_id)
            ->get(['id', 'amountin', 'amountout', 'fees']);
        foreach ($transacoes as $tr) {
            if ((float)$tr->amountin == 0 && (float)$tr->amountout == 0 && (float)$tr->fees == 0) {
                continue;
            }
            $motivos[] = 'Movimentação financeira no registro #'.(int)$tr->id
                .' (entrada: R$ '.number_format((float)$tr->amountin, 2, ',', '.')
                .', saída: R$ '.number_format((float)$tr->amountout, 2, ',', '.')
                .', taxas: R$ '.number_format((float)$tr->fees, 2, ',', '.').')';
        }
        if ($motivos) {
            throw new RuntimeException($prefixo."\n".implode("\n", $motivos).'.');
        }
        $dados[] = ['id' => (int)$i->id, 'vencimento' => $i->duedate, 'valor' => (string)$i->total];
    }

    if (count($dados) < 2) {
        throw new RuntimeException('São necessárias pelo menos duas faturas exclusivas vencidas para negociação.');
    }
    $ultima = end($dados);
    $total = 0;
    foreach ($dados as $item) {
        $total += (int)round((float)$item['valor'] * 100);
    }
    $ultimaCentavos = (int)round((float)$ultima['valor'] * 100);
    $valor = min($total, (int)round($ultimaCentavos * 1.25));
    $perdao = $total - $valor;
    if ($perdao <= 0) {
        throw new RuntimeException('A proposta precisa ter desconto maior que zero.');
    }

    $proposta = [
        'servico_id' => $s->id, 'cliente_id' => $s->userid,
        'token' => $simular ? null : bin2hex(random_bytes(32)), 'dominio' => $s->domain,
        'produto' => $s->produto, 'fatura_pagamento' => $ultima['id'],
        'faturas' => json_encode($dados), 'valor' => number_format($valor / 100, 2, '.', ''),
        'perdao' => number_format($perdao / 100, 2, '.', ''),
        'status' => 'criada', 'created_at' => date('Y-m-d H:i:s'),
    ];
    if ($simular) {
        $proposta['compartilhadas'] = $compartilhadas;
        return (object)$proposta;
    }
    Capsule::table('mod_recuperacao_thx')->insert($proposta);
}

// Prazo contado do primeiro envio, sem reiniciar a cada lembrete.
function recuperacao_thx_prazo_final($p)
{
    if (empty($p->enviada_at)) {
        return null;
    }
    $inicio = new DateTimeImmutable($p->enviada_at, new DateTimeZone('America/Sao_Paulo'));
    $fim = $inicio->modify('+7 days');
    if (!empty($p->aviso_final_at)) {
        $controle = json_decode($p->controle_envios ?? '', true) ?: [];
        if (!empty($controle['final']['prazo_final'])) {
            return new DateTimeImmutable($controle['final']['prazo_final'], $inicio->getTimezone());
        }
        // Avisos anteriores mantêm o prazo original, nunca inferior a cinco dias.
        $cincoDias = (new DateTimeImmutable($p->aviso_final_at, $inicio->getTimezone()))->modify('+5 days');
        return $cincoDias > $fim ? $cincoDias : $fim;
    }
    return $fim;
}

function recuperacao_thx_expirada($p)
{
    if (empty($p->aviso_final_at)) {
        return false;
    }
    $fim = recuperacao_thx_prazo_final($p);
    return $fim && new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')) >= $fim;
}

// Avisos do encerramento, compartilhados entre a listagem e o checklist.
function recuperacao_thx_bloqueio_encerramento($p)
{
    if ($p->status === 'paga' || !empty($p->pagamento_at)) {
        return 'Pagamento registrado.';
    }
    if (!empty($p->concluida_at) || !in_array($p->status, ['criada', 'enviada', 'pix_visualizado'], true)) {
        return 'Negociação já finalizada.';
    }
    if (empty($p->enviada_at)) {
        return 'Aguardando envio da proposta.';
    }
    $prazo = recuperacao_thx_prazo_final($p);
    if (empty($p->aviso_final_at)) {
        if ($prazo && new DateTimeImmutable('now', $prazo->getTimezone()) < $prazo) {
            return 'Prazo inicial até '.$prazo->format('d/m/Y H:i').'; depois, aguardar aviso final.';
        }
        return 'Aguardando envio do aviso final.';
    }
    if (!recuperacao_thx_expirada($p)) {
        return 'Prazo do aviso final até '.$prazo->format('d/m/Y H:i').'.';
    }
    return '';
}

// Consulta as faturas vencidas atuais, preservando o valor pactuado e o registro original.
function recuperacao_thx_proposta_atual($p)
{
    $originais = json_decode($p->faturas, true);
    $dataCriacao = substr($p->created_at, 0, 10);
    $vencidasOriginais = array_filter($originais ?: [], static function ($f) use ($dataCriacao) {
        return !empty($f['vencimento']) && $f['vencimento'] < $dataCriacao;
    });
    if (count($vencidasOriginais) < 2 || (float)$p->perdao <= 0) {
        throw new RuntimeException('Proposta original inválida: menos de duas faturas vencidas ou sem desconto.');
    }
    $s = Capsule::table('tblhosting as h')->join('tblproducts as pr', 'pr.id', '=', 'h.packageid')
        ->where('h.id', $p->servico_id)->where('h.userid', $p->cliente_id)
        ->whereIn('h.domainstatus', ['Active', 'Suspended'])->whereIn('pr.type', ['hostingaccount', 'reselleraccount'])
        ->first(['h.id', 'h.userid', 'h.domain', 'pr.name as produto']);
    if (!$s) {
        throw new RuntimeException('Hospedagem indisponível.');
    }
    $faturas = Capsule::table('tblinvoices as i')->join('tblinvoiceitems as ii', 'ii.invoiceid', '=', 'i.id')
        ->where('i.userid', $p->cliente_id)->where('i.status', 'Unpaid')
        ->where('ii.type', 'Hosting')->where('ii.relid', $p->servico_id)
        ->where('i.duedate', '>', '0000-00-00')
        ->select('i.id as fatura_id', 'i.duedate')->distinct()->orderBy('i.duedate')->orderBy('i.id')->get()->all();
    $elegiveis = array_column($faturas, null, 'fatura_id');
    foreach ($originais ?: [] as $f) {
        $id = (int)$f['id'];
        $i = Capsule::table('tblinvoices')->where('id', $id)->where('userid', $p->cliente_id)->first();
        $prefixo = 'Fatura #'.$id.': ';
        if (!$i) {
            throw new RuntimeException($prefixo.'não encontrada para este cliente.');
        }
        if ($i->status !== 'Unpaid') {
            throw new RuntimeException($prefixo.'status atual: '.$i->status.' (esperado: Unpaid).');
        }
        if ((float)$i->total !== (float)$f['valor']) {
            throw new RuntimeException($prefixo.'valor original R$ '.number_format((float)$f['valor'], 2, ',', '.').'; valor atual R$ '.number_format((float)$i->total, 2, ',', '.').'.');
        }
        if (!isset($elegiveis[$id]) || $i->duedate >= (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d')) {
            throw new RuntimeException($prefixo.'não está mais entre as faturas vencidas do serviço. Vencimento atual: '.$i->duedate.'.');
        }
        $outrosItens = Capsule::table('tblinvoiceitems')->where('invoiceid', $id)->get()->filter(static function ($item) use ($s) {
            return $item->type !== 'Hosting' || (int)$item->relid !== (int)$s->id;
        });
        if ($outrosItens->count()) {
            throw new RuntimeException($prefixo.'passou a conter itens de outros serviços ou tipos de cobrança.');
        }
    }
    $atual = recuperacao_thx_criar_proposta(['servico' => $s, 'faturas' => $faturas], true);
    $dados = json_decode($atual->faturas, true);
    if (!$originais || !$dados) {
        throw new RuntimeException('Proposta inválida.');
    }
    $porId = array_column($dados, null, 'id');
    foreach ($originais as $f) {
        if (!isset($porId[$f['id']]) || (float)$porId[$f['id']]['valor'] !== (float)$f['valor']) {
            throw new RuntimeException('Fatura #'.(int)$f['id'].': deixou de integrar o acordo ou teve seu valor alterado.');
        }
    }
    $total = array_sum(array_map(static function ($f) {
        return (int)round((float)$f['valor'] * 100);
    }, $dados));
    $valor = (int)round((float)$p->valor * 100);
    if ($valor <= 0 || $total < $valor) {
        throw new RuntimeException('Valor da proposta incompatível.');
    }
    $atualizada = clone $p;
    $atualizada->faturas = $atual->faturas;
    $atualizada->perdao = number_format(($total - $valor) / 100, 2, '.', '');
    $atualizada->compartilhadas = $atual->compartilhadas;
    return $atualizada;
}

function recuperacao_thx_servicos($hoje, $limite2)
{
    // Apenas produtos Shared Hosting e Reseller Hosting; não inclui VPS, domínios ou outros serviços.
    $faturas = Capsule::table('tblhosting as h')
        ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
        ->join('tblclients as c', 'c.id', '=', 'h.userid')
        ->join('tblinvoiceitems as ii', function ($join) {
            $join->on('ii.relid', '=', 'h.id')->where('ii.type', '=', 'Hosting');
        })
        ->join('tblinvoices as i', function ($join) {
            $join->on('i.id', '=', 'ii.invoiceid')->on('i.userid', '=', 'h.userid');
        })
        ->whereIn('p.type', ['hostingaccount', 'reselleraccount'])
        ->whereIn('h.domainstatus', ['Active', 'Suspended'])
        ->where('i.status', 'Unpaid')
        ->where('i.duedate', '>', '0000-00-00')
        ->select('h.id', 'h.userid', 'h.domain', 'h.domainstatus', 'p.name as produto',
            'c.firstname', 'c.lastname', 'c.companyname', 'i.id as fatura_id', 'i.duedate')
        ->selectRaw('SUM(ii.amount) as valor')
        ->groupBy('h.id', 'h.userid', 'h.domain', 'h.domainstatus', 'p.name',
            'c.firstname', 'c.lastname', 'c.companyname', 'i.id', 'i.duedate')
        ->havingRaw('SUM(ii.amount) > 0')
        ->orderBy('i.duedate')->orderBy('i.id')->get();

    $servicos = [];
    foreach ($faturas as $fatura) {
        if (!isset($servicos[$fatura->id])) {
            if ($fatura->duedate > $limite2) {
                continue;
            }
            $servicos[$fatura->id] = ['servico' => $fatura, 'faturas' => [], 'valor' => 0];
        }
        $servicos[$fatura->id]['faturas'][] = $fatura;
        if ($fatura->duedate < $hoje->format('Y-m-d')) {
            $servicos[$fatura->id]['valor'] += (float)$fatura->valor;
        }
    }

    $servicos = array_filter($servicos, static function ($registro) use ($hoje) {
        return count(array_filter($registro['faturas'], static function ($f) use ($hoje) {
            return $f->duedate < $hoje->format('Y-m-d');
        })) >= 2;
    });

    return [$faturas, $servicos];
}

function recuperacao_thx_link($p, $urlBase)
{
    $url = $urlBase.'/modules/addons/recuperacao_thx/proposta.php?t='.$p->token;
    if (!empty($p->url_curta) && preg_match('~^https://l\.grupothx\.com\.br/[^\s]+$~D', $p->url_curta)) {
        return $p->url_curta;
    }
    try {
        require_once dirname(__DIR__, 3).'/tarifasTHX.php';
        $curta = getUrlCurta($url, 'Condição especial para regularizar seus débitos',
            'Confira sua proposta de regularização', '', $urlBase.'/thx/assets/images/cabecalho-negociacao.jpg', 5);
        if (is_string($curta) && preg_match('~^https://l\.grupothx\.com\.br/[^\s]+$~D', $curta)) {
            Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->where('token', $p->token)
                ->update(['url_curta' => $curta]);
            $p->url_curta = $curta;
            return $curta;
        }
    } catch (\Throwable $e) {
        logActivity('Recuperação THX: falha ao encurtar proposta #'.(int)$p->id);
    }
    return $url;
}


function recuperacao_thx_prever_cancelamentos($p)
{
    $atual = recuperacao_thx_proposta_atual($p);
    $ids = array_column(json_decode($atual->faturas, true), 'id');
    $linhas = [];
    foreach ($ids as $id) {
        $f = Capsule::table('tblinvoices')->where('id', $id)->first(['id', 'total', 'paymentmethod']);
        $linhas[] = '#'.$id.' R$ '.$f->total.' ('.$f->paymentmethod.')';
    }
    return 'SIMULAÇÃO: conferir e cancelar cobranças nos gateways e faturas exclusivas: '.implode('; ', $linhas)
        .'. Não cancelar compartilhadas: '.implode(', ', $atual->compartilhadas).'. Conferir pagamentos externos antes de qualquer alteração.';
}

function recuperacao_thx_prever_encerramento($p)
{
    return recuperacao_thx_prever_cancelamentos($p).'; SIMULAÇÃO: finalizar somente serviço #'.(int)$p->servico_id.' ('.$p->dominio.'). Conferir Pix e aviso final antes da exclusão.';
}

function recuperacao_thx_comunicar($p, $tipo)
{
    require_once dirname(__DIR__, 3).'/tarifasTHX.php';
    $base = rtrim((string)Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), '/');
    $link = recuperacao_thx_link($p, $base);
    if (!preg_match('~^https://l\.grupothx\.com\.br/[^\s]+$~D', $link)) {
        throw new RuntimeException('Link curto indisponível; nenhum envio realizado.');
    }
    $cliente = Capsule::table('tblclients')->where('id', $p->cliente_id)->first();
    if (!$cliente) { throw new RuntimeException('Cliente não encontrado.'); }
    $imagem = $base.'/thx/assets/images/cabecalho-negociacao.jpg';
    $assunto = 'Condição especial para regularizar seus débitos';
    $original = 'R$ '.number_format((float)$p->valor + (float)$p->perdao, 2, ',', '.');
    $valor = 'R$ '.number_format((float)$p->valor, 2, ',', '.');
    $msg = "Olá, {primeiro_nome}!\n\nPreparamos uma condição especial para regularizar os débitos de seu serviço de hospedagem (".$p->dominio.").\n\nDe ".$original." por apenas ".$valor.".\n\nCom a confirmação do pagamento, os débitos anteriores referentes ao serviço serão cancelados e o serviço será reativado.\n\nConfira sua proposta:\n".$link;
    $controle = json_decode($p->controle_envios ?? '', true) ?: [];
    $chave = $tipo === 'final' ? 'final' : 'proposta';
    $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $lote = $controle[$chave] ?? [];
    if ($tipo === 'final') {
        $lote['inicio_aviso'] = $lote['inicio_aviso'] ?? $agora;
        $lote['prazo_final'] = $lote['prazo_final'] ?? (new DateTimeImmutable($lote['inicio_aviso'], new DateTimeZone('America/Sao_Paulo')))->modify('+3 days')->format('Y-m-d H:i:s');
        $dataLimite = (new DateTimeImmutable($lote['prazo_final'], new DateTimeZone('America/Sao_Paulo')))->format('d/m/Y \à\s H:i:s');
        $servico = $p->produto.(!empty($p->dominio) ? ' ('.$p->dominio.')' : '');
        $assunto = 'AVISO FINAL — ENCERRAMENTO DE SERVIÇO';
        $avisoTexto = "Até o momento, não identificamos o pagamento do acordo referente ao serviço ".$servico.".\n\nVocê tem até ".$dataLimite." para regularizar seu serviço.\n\nApós essa data, o serviço será encerrado definitivamente, incluindo a exclusão de todos os arquivos, bancos de dados e contas de e-mail vinculados ao serviço.\n\nAproveite esta última oportunidade para regularizar sua situação.";
        $msg = "*".$assunto."*\n\nOlá, {primeiro_nome}!\n\n".$avisoTexto."\n\nValor para regularização: ".$valor."\n\nConfira sua proposta:\n".$link;
    }
    $propostaPrazo = clone $p;
    if (empty($propostaPrazo->enviada_at)) {
        $propostaPrazo->enviada_at = $agora;
    }
    $prazo = $tipo === 'final'
        ? new DateTimeImmutable($lote['prazo_final'], new DateTimeZone('America/Sao_Paulo'))
        : recuperacao_thx_prazo_final($propostaPrazo);
    $tituloProposta = 'Proposta de regularização válida até '.$prazo->format('d/m/Y \à\s H:i');
    $msg = str_replace("Olá, {primeiro_nome}!\n\n", "Olá, {primeiro_nome}!\n\n*".$tituloProposta."*\n\n", $msg);
    if ($tipo === 'reenvio' && !empty($lote['concluido'])) { $lote = []; }
    $salvar = static function () use (&$controle, &$lote, $chave, $p) {
        $controle[$chave] = $lote;
        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->update(['controle_envios' => json_encode($controle)]);
    };
    $resultado = [];
    foreach (['email', 'whatsapp'] as $canal) {
        if (isset($lote[$canal])) {
            $resultado[] = $canal.': '.$lote[$canal];
            continue;
        }
        // Registra antes da chamada externa: resultado incerto não será reenviado automaticamente.
        $lote[$canal] = 'tentativa incerta';
        $salvar();
        try {
            if ($canal === 'email') {
                if (!filter_var($cliente->email, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('E-mail inválido'); }
                $esc = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
                $aviso = $tipo === 'final'
                    ? '<p style="font-size:16px;line-height:1.5;color:#9b2828;margin:0 0 16px">'.nl2br($esc($avisoTexto)).'</p>'
                    : '<p style="font-size:17px;margin:0 0 12px">Preparamos uma condição especial para regularizar os débitos de seu serviço: '.$esc($p->produto).' <strong>'.$esc($p->dominio).'</strong></p>';
                $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;margin:0 auto;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;color:#142237;background:#ffffff;border:1px solid #d5dfe9;border-radius:14px">'
                    .'<tr><td><img src="'.$esc($imagem).'" width="600" alt="Grupo THX - Renegociação de dívidas" style="display:block;width:100%;max-width:600px;height:auto;border:0;border-radius:14px 14px 0 0"></td></tr>'
                    .'<tr><td style="padding:20px">'
                    .'<p style="font-size:25px;line-height:1.25;font-weight:bold;margin:0 0 10px;color:#142237">Olá, '.$esc($cliente->firstname).'!</p>'
                    .'<p style="font-size:19px;font-weight:bold;margin:0 0 10px">'.$esc($tipo === 'final' ? $assunto : $tituloProposta).'</p>'
                    .$aviso
                     .($tipo === 'final' ? '<p style="font-size:17px;margin:0 0 16px"><strong>'.$esc($p->dominio).'</strong><br>'.$esc($p->produto).'</p>' : '')
                    .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f1f5f9" style="width:100%;background:#f1f5f9;border-radius:9px"><tr><td style="padding:16px">'
                    .'<p style="font-size:14px;color:#415675;margin:0 0 4px">Valor total devido</p>'
                    .'<p style="font-size:18px;font-weight:bold;margin:0 0 4px"><s>'.$esc($original).'</s></p>'
                    .'<p style="font-size:14px;color:#415675;margin:0 0 14px">Desconto concedido: R$ '.number_format((float)$p->perdao, 2, ',', '.').'</p>'
                    .'<p style="font-size:17px;margin:0 0 3px">Valor para regularização</p>'
                    .'<p style="font-size:32px;line-height:1.2;font-weight:bold;color:#086344;margin:0 0 15px">'.$esc($valor).'</p>'
                    .($tipo === 'final' ? '' : '<p style="font-size:16px;line-height:1.55;margin:0">Com a confirmação do pagamento, os débitos anteriores referentes ao serviço serão cancelados e o serviço será reativado.</p>')
                    .'</td></tr></table>'
                    .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:16px"><tr><td align="center" bgcolor="#17395c" style="background:#17395c;border-radius:6px;padding:0"><a href="'.$esc($link).'" style="display:block;padding:14px 10px;font-family:Arial,Helvetica,sans-serif;font-size:18px;font-weight:bold;color:#ffffff;text-decoration:none !important">Quero pagar o acordo</a></td></tr></table>'
                    .'<p style="font-size:12px;line-height:1.5;color:#64748b;margin:16px 0 3px;text-align:center">Caso seu navegador ou programa de e-mail bloqueie o botão acima, copie o link abaixo e cole-o na barra de endereços.</p>'
                    .'<p style="font-size:13px;line-height:1.5;text-align:center;margin:0;word-break:break-all"><a href="'.$esc($link).'" style="color:#17395c;text-decoration:none !important">'.$esc($link).'</a></p>'
                    .'</td></tr></table>';
                $retorno = enviaEmailTHX('', $cliente->id, $assunto, $html, true);
                if (($retorno['result'] ?? '') !== 'success') {
                    throw new RuntimeException('WHMCS: '.($retorno['message'] ?? 'Envio não confirmado'));
                }
                $lote[$canal] = 'aceito';
            } else {
                $lote[$canal] = enviaWhatsAppTodosOsContatos(
                    $cliente->id, $msg, $imagem, '', '', 2, 'Confira sua negociação', $assunto, $link, 1
                );
            }
        } catch (\Throwable $e) {
            $lote[$canal] = 'revisão necessária: '.(get_class($e) === RuntimeException::class ? $e->getMessage() : 'falha não confirmada');
        }
        $salvar();
        $resultado[] = $canal.': '.$lote[$canal];
    }
    $ok = ($lote['email'] ?? '') === 'aceito' || ($lote['whatsapp'] ?? '') === 'na fila';
    if ($ok && empty($lote['concluido'])) {
        $update = ['ultimo_envio_at' => $agora];
        if (empty($p->enviada_at)) {
            $update['enviada_at'] = $agora;
        }
        if ($tipo === 'final') { $update['aviso_final_at'] = $lote['inicio_aviso']; }
        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->update($update);
        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->where('status', 'criada')->update(['status' => 'enviada']);
        $lote['concluido'] = $agora;
        $salvar();
    }
    return implode('; ', $resultado);
}

function recuperacao_thx_novo_vencimento($p, $ciclo)
{
    $meses = ['Monthly' => 1, 'Quarterly' => 3, 'Semi-Annually' => 6, 'Annually' => 12, 'Biennially' => 24, 'Triennially' => 36];
    $datas = array_column(json_decode($p->faturas, true) ?: [], 'vencimento');
    if (!isset($meses[$ciclo]) || !$datas) { return null; }
    $data = new DateTimeImmutable(max($datas), new DateTimeZone('America/Sao_Paulo'));
    $mes = $data->modify('first day of this month')->modify('+'.$meses[$ciclo].' months');
    return $mes->setDate((int)$mes->format('Y'), (int)$mes->format('m'), min((int)$data->format('d'), (int)$mes->format('t')));
}

function recuperacao_thx_agradecer($p)
{
    require_once dirname(__DIR__, 3).'/tarifasTHX.php';
    $cliente = Capsule::table('tblclients')->where('id', $p->cliente_id)->first();
    if (!$cliente) { throw new RuntimeException('Cliente não encontrado para agradecimento.'); }
    $base = rtrim((string)Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), '/');
    $imagem = $base.'/thx/assets/images/cabecalho-negociacao.jpg';
    $assunto = 'Negociação concluída com sucesso!';
    $paragrafos = [
        'Olá, {primeiro_nome}!',
        'Parabéns pela regularização do seu serviço!',
        'Agradecemos pela confiança no Grupo THX e ficamos felizes em continuar fazendo parte da trajetória do seu negócio.',
        'Desejamos muito sucesso, crescimento e excelentes resultados nessa nova etapa.',
        'Conte sempre com nossa equipe para ajustes, melhorias em seu site, desenvolvimento de novas funcionalidades e soluções que possam contribuir para o crescimento da sua empresa.',
        'Estamos à disposição!',
        'Equipe Grupo THX',
    ];
    $destaques = [1, 5, 6];
    $msg = implode("\n\n", array_map(static function ($texto, $i) use ($destaques) {
        return in_array($i, $destaques, true) ? '*'.$texto.'*' : $texto;
    }, $paragrafos, array_keys($paragrafos)));
    $controle = json_decode($p->controle_envios ?? '', true) ?: [];
    $resultado = [];
    foreach (['email', 'whatsapp'] as $canal) {
        if (isset($controle['agradecimento'][$canal])) { continue; }
        $controle['agradecimento'][$canal] = 'tentativa incerta';
        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->update(['controle_envios' => json_encode($controle)]);
        try {
            if ($canal === 'email') {
                $textoHtml = '';
                foreach ($paragrafos as $i => $texto) {
                    $texto = htmlspecialchars(str_replace('{primeiro_nome}', $cliente->firstname, $texto), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    if (in_array($i, $destaques, true)) { $texto = '<strong>'.$texto.'</strong>'; }
                    $textoHtml .= '<p style="margin:0 0 12px;line-height:1.5">'.$texto.'</p>';
                }
                $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;margin:0 auto;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#142237;background:#ffffff">'
                    .'<tr><td><img src="'.htmlspecialchars($imagem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" width="600" alt="Grupo THX" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>'
                    .'<tr><td style="padding:20px">'.$textoHtml.'</td></tr></table>';
                $retorno = enviaEmailTHX('', $cliente->id, $assunto, $html, true);
                if (($retorno['result'] ?? '') !== 'success') { throw new RuntimeException('Envio não confirmado.'); }
                $controle['agradecimento'][$canal] = 'aceito';
            } else {
                $controle['agradecimento'][$canal] = enviaWhatsAppTodosOsContatos($cliente->id, $msg, $imagem, '', '', 1, '', '', '', 1);
            }
        } catch (\Throwable $e) {
            $controle['agradecimento'][$canal] = 'revisão necessária';
        }
        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->update(['controle_envios' => json_encode($controle)]);
        $resultado[] = $canal.': '.$controle['agradecimento'][$canal];
    }
    return implode('; ', $resultado);
}

function recuperacao_thx_output($vars)
{
    $hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
    // Subtração de meses pelo calendário, sem transbordar para o mês seguinte.
    $limite = static function ($meses) use ($hoje) {
        $mes = $hoje->modify('first day of this month')->modify('-'.$meses.' months');
        return $mes->setDate((int)$mes->format('Y'), (int)$mes->format('m'),
            min((int)$hoje->format('d'), (int)$mes->format('t')))->format('Y-m-d');
    };
    $limite2 = $limite(2);
    $esc = static function ($valor) {
        return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    [$faturas, $servicos] = recuperacao_thx_servicos($hoje, $limite2);

    $recuperacao = $servicos;

    recuperacao_thx_propostas_tabela();
    if (empty($_SESSION['recuperacao_thx_csrf'])) {
        $_SESSION['recuperacao_thx_csrf'] = bin2hex(random_bytes(32));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['excluir_proposta'])) {
        if (!is_string($_POST['csrf_recuperacao'] ?? null) || !hash_equals($_SESSION['recuperacao_thx_csrf'], $_POST['csrf_recuperacao'])) {
            echo '<div class="alert alert-warning">Solicitação inválida.</div>';
        } else {
            $lock = fopen(sys_get_temp_dir().'/thx-recuperacao-cron.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                echo '<div class="alert alert-warning">Outra execução de recuperação está em andamento.</div>';
                if ($lock) { fclose($lock); }
            } else {
                try {
                    $p = Capsule::table('mod_recuperacao_thx')->where('id', (int)$_POST['excluir_proposta'])->first();
                    if ($p && (!Capsule::table('tblclients')->where('id', $p->cliente_id)->exists() || !Capsule::table('tblhosting')->where('id', $p->servico_id)->where('userid', $p->cliente_id)->exists())) {
                        Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->delete();
                        echo '<div class="alert alert-success">Proposta excluída.</div>';
                    } else {
                        echo '<div class="alert alert-warning">Exclusão permitida somente para propostas de clientes ou hospedagens inexistentes.</div>';
                    }
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['finalizar_negociacao'])) {
        if (!is_string($_POST['csrf_recuperacao'] ?? null) || !hash_equals($_SESSION['recuperacao_thx_csrf'], $_POST['csrf_recuperacao']) || ($_POST['confirmar_checklist'] ?? '') !== '1') {
            echo '<div class="alert alert-warning">Confirme a execução do checklist.</div>';
        } else {
            $lock = fopen(sys_get_temp_dir().'/thx-recuperacao-cron.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                echo '<div class="alert alert-warning">Outra execução de recuperação está em andamento.</div>';
                if ($lock) { fclose($lock); }
            } else {
                try {
                    $p = Capsule::table('mod_recuperacao_thx')->where('id', (int)$_POST['finalizar_negociacao'])->first();
                    $tipo = $_POST['resultado_negociacao'] ?? '';
                    if (!$p || !empty($p->concluida_at) || !in_array($p->status, ['criada', 'enviada', 'pix_visualizado', 'paga'], true) || !in_array($tipo, ['recuperar', 'encerrar'], true)) {
                        throw new RuntimeException('Negociação indisponível ou já concluída.');
                    }
                    $agora = new DateTimeImmutable('now', $hoje->getTimezone());
                    $update = ['concluida_at' => $agora->format('Y-m-d H:i:s'), 'status' => $tipo === 'recuperar' ? 'concluida' : 'encerrada'];
                    $servico = Capsule::table('tblhosting')->where('id', $p->servico_id)->where('userid', $p->cliente_id)->first(['domainstatus', 'billingcycle', 'nextduedate', 'nextinvoicedate']);
                    if ($tipo === 'recuperar') {
                        $entrada = $_POST['data_pagamento'] ?? '';
                        $data = is_string($entrada) ? DateTimeImmutable::createFromFormat('!Y-m-d', $entrada, $hoje->getTimezone()) : false;
                        if (!$data || $data->format('Y-m-d') !== $entrada || $data > $hoje || $entrada < substr($p->created_at, 0, 10)) {
                            throw new RuntimeException('Informe a data real do pagamento.');
                        }
                        if (!$servico || $servico->domainstatus !== 'Active') {
                            throw new RuntimeException('Reative o serviço antes de concluir.');
                        }
                        $vencimento = recuperacao_thx_novo_vencimento($p, $servico->billingcycle);
                        if (!$vencimento || $servico->nextduedate !== $vencimento->format('Y-m-d') || $servico->nextinvoicedate !== $vencimento->format('Y-m-d')) {
                            throw new RuntimeException('Confira e ajuste o próximo vencimento e a próxima data de faturamento antes de concluir.');
                        }
                        $update['pagamento_at'] = !empty($p->pagamento_at) && substr($p->pagamento_at, 0, 10) === $entrada ? $p->pagamento_at : $data->format('Y-m-d H:i:s');
                    } elseif ($p->status === 'paga' || !empty($p->pagamento_at) || ($servico && !in_array($servico->domainstatus, ['Terminated', 'Cancelled'], true))) {
                        throw new RuntimeException('Confira o pagamento e finalize o serviço antes de concluir sem sucesso.');
                    }
                    foreach (json_decode($p->faturas, true) ?: [] as $f) {
                        $statusFatura = Capsule::table('tblinvoices')->where('id', (int)$f['id'])->where('userid', $p->cliente_id)->value('status');
                        if ($statusFatura !== null && $statusFatura !== 'Cancelled') {
                            throw new RuntimeException('Confira a fatura #'.(int)$f['id'].' antes de concluir.');
                        }
                    }
                    Capsule::table('mod_recuperacao_thx')->where('id', $p->id)->update($update);
                    echo '<div class="alert alert-success">Negociação #'.(int)$p->id.' finalizada.</div>';
                    if ($tipo === 'recuperar') {
                        try {
                            echo '<div class="alert alert-info">Agradecimento: '.$esc(recuperacao_thx_agradecer($p)).'</div>';
                        } catch (\Throwable $e) {
                            echo '<div class="alert alert-warning">Negociação concluída; agradecimento pendente de conferência.</div>';
                        }
                    }
                } catch (\Throwable $e) {
                    echo '<div class="alert alert-warning">'.$esc(get_class($e) === RuntimeException::class ? $e->getMessage() : 'Falha no processamento; verificar logs.').'</div>';
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
    }
    $propostas = Capsule::table('mod_recuperacao_thx')->get()->keyBy('servico_id');
    $urlBase = rtrim((string)Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), '/');
    echo '<div class="alert alert-info">Envio real de propostas por e-mail e WhatsApp. Cancelamentos de faturas e finalização de serviços permanecem em simulação.</div>';
    echo '<p>Data de referência: '.$hoje->format('d/m/Y').' | Elegíveis a partir de 2 meses de atraso: '.$esc($limite2).'</p>';
    echo '<p><strong>Prazos:</strong> negociação inicial de 7 dias; aviso final de 3 dias após o envio (10 dias nominais).</p>';
    echo '<form id="simulacao-negociacoes" method="post"><input type="hidden" name="csrf_recuperacao" value="'.$esc($_SESSION['recuperacao_thx_csrf']).'">
        <label><input type="checkbox" id="selecionar-todas-negociacoes"> Selecionar todas para negociação</label>
        <button type="submit" class="btn btn-primary" name="enviar_negociacoes" value="1" onclick="return confirm(&quot;Enviar propostas reais aos serviços selecionados?&quot;)">Enviar propostas (e-mail e WhatsApp)</button></form>';
    echo '<script>document.getElementById("selecionar-todas-negociacoes").addEventListener("change",function(){document.querySelectorAll(".selecionar-negociacao").forEach(e=>e.checked=this.checked);});</script>';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['enviar_negociacoes']) || isset($_POST['criar_proposta']))) {
        if (!is_string($_POST['csrf_recuperacao'] ?? null) || !hash_equals($_SESSION['recuperacao_thx_csrf'], $_POST['csrf_recuperacao'])) {
            echo '<div class="alert alert-warning">Solicitação inválida.</div>';
        } else {
            $selecionados = isset($_POST['criar_proposta']) ? [(int)$_POST['criar_proposta']] : array_map('intval', (array)($_POST['servicos_simulacao'] ?? []));
            echo '<h2>Resultado do envio</h2>';
            $relatorioEnvio = [];
            if (!$selecionados) {
                echo '<p>Selecione ao menos uma hospedagem.</p>';
            }
            $lock = fopen(sys_get_temp_dir().'/thx-recuperacao-cron.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                echo '<div class="alert alert-warning">Outra execução de recuperação está em andamento.</div>';
            } else {
                try {
                    foreach ($servicos as $registro) {
                        $s = $registro['servico'];
                        if (!in_array((int)$s->id, $selecionados, true)) { continue; }
                        try {
                            $p = Capsule::table('mod_recuperacao_thx')->where('servico_id', $s->id)->first();
                            if (!$p) {
                                recuperacao_thx_criar_proposta($registro);
                                $p = Capsule::table('mod_recuperacao_thx')->where('servico_id', $s->id)->first();
                            }
                            if (!$p || $p->status !== 'criada' || !empty($p->enviada_at) || recuperacao_thx_expirada($p)) {
                                throw new RuntimeException('Proposta já enviada, iniciada ou encerrada.');
                            }
                            $p = recuperacao_thx_proposta_atual($p);
                            $resultado = recuperacao_thx_comunicar($p, 'inicial');
                            $relatorioEnvio[] = $s->domain.': '.$resultado;
                            echo '<div class="alert alert-info">'.$esc($s->domain).': '.$esc($resultado).'</div>';
                        } catch (\Throwable $e) {
                            $relatorioEnvio[] = $s->domain.': '.(get_class($e) === RuntimeException::class ? $e->getMessage() : 'Falha no processamento; verificar logs.');
                            echo '<div class="alert alert-warning">'.$esc(end($relatorioEnvio)).'</div>';
                        }
                    }
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
            if ($relatorioEnvio) {
                try {
                    $email = new \PHPMailer\PHPMailer\PHPMailer();
                    $email->CharSet = 'UTF-8';
                    $email->IsHTML(true);
                    $email->From = 'financeiro@grupothx.com.br';
                    $email->FromName = 'Grupo THX';
                    $email->AddAddress('deljdl@gmail.com', 'Admin');
                    $email->Subject = '[THX] Recuperação de clientes — envio manual';
                    $email->Body = '<h2>Resultado dos envios</h2>'.nl2br($esc(implode("\n", $relatorioEnvio))).'<p>Confira a entrada do WhatsApp na fila, o e-mail e o link curto. Cancelamento e encerramento permanecem em simulação.</p>';
                    if (!$email->Send()) { throw new RuntimeException($email->ErrorInfo); }
                    echo '<div class="alert alert-success">Relatório administrativo enviado.</div>';
                } catch (\Throwable $e) {
                    echo '<div class="alert alert-warning">Falha no relatório administrativo: '.$esc($e->getMessage()).'</div>';
                }
            }
            $propostas = Capsule::table('mod_recuperacao_thx')->get()->keyBy('servico_id');
        }
    }

    // Checklist somente leitura: nenhuma operação financeira ou de hospedagem.
    if (isset($_GET['checklist'], $_GET['proposta_id'])) {
        $tipo = $_GET['checklist'];
        $p = Capsule::table('mod_recuperacao_thx')->where('id', (int)$_GET['proposta_id'])->first();
        if ($p && in_array($tipo, ['recuperar', 'encerrar'], true) && empty($p->concluida_at) && in_array($p->status, ['criada', 'enviada', 'pix_visualizado', 'paga'], true)) {
            $recuperar = $tipo === 'recuperar';
            echo '<div id="checklist-negociacao" class="panel panel-default"><div class="panel-heading"><strong>Checklist — '.($recuperar ? 'Recuperar cliente' : 'Encerrar negociação').' — '.$esc($p->dominio).' (#'.(int)$p->id.')</strong></div><div class="panel-body">';
            echo '<p>Simulação para execução manual. Marcar os itens não altera dados nem confirma pagamentos.</p>';
            echo '<p><a target="_blank" rel="noopener" href="clientsservices.php?userid='.(int)$p->cliente_id.'&amp;id='.(int)$p->servico_id.'">Abrir serviço #'.(int)$p->servico_id.'</a> | <a target="_blank" rel="noopener" href="clientsinvoices.php?userid='.(int)$p->cliente_id.'&amp;serviceid='.(int)$p->servico_id.'&amp;status=Unpaid">Ver todas as faturas em aberto</a></p>';
            $bloqueio = $recuperar ? '' : recuperacao_thx_bloqueio_encerramento($p);
            $bloqueado = !$recuperar && ($p->status === 'paga' || !empty($p->pagamento_at) || !empty($p->concluida_at));
            if ($bloqueio !== '') {
                echo '<div class="alert alert-warning">'.($bloqueado ? 'Encerramento bloqueado: ' : 'Atenção: ').$esc($bloqueio).'</div>';
            }
            if (!$bloqueado) {
            $dataPagamento = !empty($p->pagamento_at) ? substr($p->pagamento_at, 0, 10) : $hoje->format('Y-m-d');
            $servico = Capsule::table('tblhosting')->where('id', $p->servico_id)->where('userid', $p->cliente_id)->first(['billingcycle']);
            $ciclo = $servico->billingcycle ?? '';
            if ($recuperar) {
                $vencimento = recuperacao_thx_novo_vencimento($p, $ciclo);
                echo '<div class="alert alert-info"><label>Data real do pagamento: <input type="date" form="finalizar-checklist" name="data_pagamento" id="recuperacao-data-pagamento" value="'.$esc($dataPagamento).'" max="'.$hoje->format('Y-m-d').'" required></label><br>Ciclo: '.$esc(['Monthly'=>'Mensal','Quarterly'=>'Trimestral','Semi-Annually'=>'Semestral','Annually'=>'Anual','Biennially'=>'Bienal','Triennially'=>'Trienal'][$ciclo] ?? $ciclo).'<br><strong>Próximo vencimento e próxima data de faturamento (ciclo original): <span id="recuperacao-vencimento">'.($vencimento ? $vencimento->format('d/m/Y') : 'Conferir ciclo contratado').'</span></strong></div>';
            }
            try {
                $atual = recuperacao_thx_proposta_atual($p);
                $item = static function ($texto) { echo '<div class="checkbox"><label><input type="checkbox"> '.$texto.'</label></div>'; };
                $item(($recuperar ? 'Confirmar recebimento de ' : 'Confirmar ausência de recebimento de ').'R$ '.number_format((float)$p->valor, 2, ',', '.').' pelo Pix <strong>R'.(int)$p->id.'S'.(int)$p->servico_id.'</strong> ou por outro meio, conferindo o recebimento.');
                if (!$recuperar) {
                    $item('Conferir o prazo e o aviso final; se ainda estiver em andamento, confirmar a decisão de encerramento antecipado.');
                }
                echo '<h4>Faturas exclusivas do serviço</h4>';
                foreach (json_decode($atual->faturas, true) as $f) {
                    $id = (int)$f['id'];
                    $gateway = Capsule::table('tblinvoices')->where('id', $id)->value('paymentmethod');
                    $item('Conferir situação e pagamentos no gateway '.$esc($gateway).'; cancelar a cobrança externa se aplicável e somente após confirmar que não está paga.');
                    $item('Cancelar no WHMCS a fatura <a target="_blank" rel="noopener" href="invoices.php?action=edit&amp;id='.$id.'">#'.$id.'</a> — R$ '.number_format((float)$f['valor'], 2, ',', '.').' — '.$esc($f['vencimento']).', sem gerar crédito indevido.');
                }
                if ($atual->compartilhadas) {
                    echo '<div class="alert alert-warning"><strong>Não cancelar faturas compartilhadas:</strong> #'.implode(', #', array_map('intval', $atual->compartilhadas)).'. Conferir os itens separadamente.</div>';
                    $item('Preservar as cobranças compartilhadas e revisar os itens de cada serviço.');
                }
                if ($recuperar) {
                    $item('Reativar somente o serviço #'.(int)$p->servico_id.' e conferir funcionamento da hospedagem.');
                    $item('Ajustar o próximo vencimento e a próxima data de faturamento conforme o calendário original do serviço, sem reiniciar o ciclo na data do pagamento.');
                } else {
                    $item('Finalizar somente o serviço #'.(int)$p->servico_id.' ('.$esc($p->dominio).'), após conferir os avisos e confirmar a ausência de pagamento.');
                    $item('Verificar se o cliente possui outros serviços ou domínios ativos ou pendentes. Se não possuir, conferir eventuais pendências financeiras e obrigações de retenção de dados antes de excluir manualmente a conta do cliente no WHMCS. Caso possua, preservar a conta.');
                }
                $item('Conferir resultado no WHMCS e registrar a conclusão da negociação.');
                echo '<p>Os itens são executados manualmente. A conclusão registra somente a negociação.</p>';
            } catch (\Throwable $e) {
                echo '<div class="alert alert-danger">Checklist bloqueado: '.$esc(get_class($e) === RuntimeException::class ? $e->getMessage() : 'Falha na consulta; verificar logs.').'</div>';
            }
            echo '<form id="finalizar-checklist" method="post"><input type="hidden" name="csrf_recuperacao" value="'.$esc($_SESSION['recuperacao_thx_csrf']).'"><input type="hidden" name="resultado_negociacao" value="'.$esc($tipo).'"><div class="checkbox"><label><input type="checkbox" name="confirmar_checklist" value="1" required> Confirmo que executei todos os procedimentos e conferi '.($recuperar ? 'o recebimento do pagamento' : 'a ausência de pagamento').'.</label></div><button type="submit" class="btn btn-'.($recuperar ? 'success' : 'danger').'" name="finalizar_negociacao" value="'.(int)$p->id.'" onclick="return confirm(&quot;Confirmar conclusão da negociação?&quot;)">Finalizar negociação '.($recuperar ? 'com sucesso' : 'sem sucesso').'</button></form>';
            }
            echo '</div></div>';
        }
    }

    // Uma linha por serviço, incluindo negociações que já saíram da lista de inadimplência.
    $registros = $recuperacao;
    foreach ($propostas as $p) {
        if (isset($registros[$p->servico_id])) {
            continue;
        }
        $s = Capsule::table('tblhosting as h')
            ->leftJoin('tblproducts as pr', 'pr.id', '=', 'h.packageid')
            ->leftJoin('tblclients as c', 'c.id', '=', 'h.userid')
            ->where('h.id', $p->servico_id)->where('h.userid', $p->cliente_id)
            ->first(['h.id', 'h.userid', 'h.domain', 'h.domainstatus', 'pr.name as produto',
                'c.firstname', 'c.lastname', 'c.companyname']);
        if (!$s) {
            $s = (object)['id' => $p->servico_id, 'userid' => $p->cliente_id, 'domain' => $p->dominio,
                'domainstatus' => 'Indisponível', 'produto' => $p->produto, 'firstname' => 'Cliente #'.$p->cliente_id,
                'lastname' => '', 'companyname' => ''];
        }
        $s->duedate = null;
        $abertas = $faturas->filter(static function ($f) use ($s) {
            return (int)$f->id === (int)$s->id && (int)$f->userid === (int)$s->userid;
        })->values()->all();
        $valor = 0;
        foreach ($abertas as $f) {
            if ($f->duedate <= $hoje->format('Y-m-d')) {
                $valor += (float)$f->valor;
                if (!$s->duedate) {
                    $s->duedate = $f->duedate;
                }
            }
        }
        $registros[$p->servico_id] = ['servico' => $s, 'faturas' => $abertas, 'valor' => $valor];
    }

    echo '<h2>Negociações de hospedagem ('.count($registros).')</h2>';
    echo '<div class="table-responsive" style="overflow-x:auto"><table class="table table-striped table-bordered" style="width:100%;min-width:1250px;table-layout:fixed;overflow-wrap:anywhere">
        <colgroup><col style="width:14%"><col style="width:18%"><col style="width:8%"><col style="width:9%"><col style="width:11%"><col style="width:12%"><col style="width:10%"><col style="width:9%"><col style="width:9%"></colgroup>
        <thead><tr><th>Cliente</th><th>Hospedagem</th><th>Status do serviço</th><th>Atraso</th><th>Faturas em aberto do serviço</th><th>Negociação / ID Pix</th><th>Valores do acordo</th><th>Status da negociação</th><th>Ações</th></tr></thead><tbody>';
    if (!$registros) {
        echo '<tr><td colspan="9">Nenhuma hospedagem encontrada.</td></tr>';
    }
    $statusServico = ['Active' => 'Ativo', 'Suspended' => 'Suspenso', 'Terminated' => 'Finalizado', 'Cancelled' => 'Cancelado'];
    $statusNegociacao = ['criada' => 'Criada', 'enviada' => 'Enviada', 'pix_visualizado' => 'Pix visualizado',
        'paga' => 'Paga', 'concluida' => 'Recuperada com sucesso', 'cancelada' => 'Cancelada', 'encerrada' => 'Encerrada sem sucesso'];
    foreach ($registros as $registro) {
        $s = $registro['servico'];
        $p = $propostas[$s->id] ?? null;
        $clienteExcluido = $p && !Capsule::table('tblclients')->where('id', $p->cliente_id)->exists();
        $links = [];
        foreach ($registro['faturas'] as $f) {
            $links[] = '<a target="_blank" rel="noopener" href="invoices.php?action=edit&amp;id='.(int)$f->fatura_id.'">#'.(int)$f->fatura_id.'</a> ('.$esc(date('d/m/Y', strtotime($f->duedate))).')';
        }
        $selecionavel = isset($servicos[$s->id]) && (!$p || ($p->status === 'criada' && empty($p->enviada_at) && !recuperacao_thx_expirada($p)));
        $checkbox = $selecionavel ? '<label><input type="checkbox" class="selecionar-negociacao" form="simulacao-negociacoes" name="servicos_simulacao[]" value="'.(int)$s->id.'"> Negociar</label><br>' : '';
        $identificador = $valores = '—';
        $status = 'Sem proposta';
        $acao = '—';
        if (($clienteExcluido || ($p && $s->domainstatus === 'Indisponível')) && empty($p->concluida_at)) {
            $identificador = '#'.(int)$p->id.'<br><strong>R'.(int)$p->id.'S'.(int)$p->servico_id.'</strong><br><small>'.$esc($p->created_at).'</small>';
            $status = $clienteExcluido ? '<strong style="color:#dc2626">Cliente excluído</strong><br><small>O cliente não existe mais no WHMCS.</small>' : '<strong style="color:#dc2626">Hospedagem indisponível</strong><br><small>O serviço não existe mais para este cliente.</small>';
            $acao = '<form method="post" action="addonmodules.php?module=recuperacao_thx"><input type="hidden" name="csrf_recuperacao" value="'.$esc($_SESSION['recuperacao_thx_csrf']).'"><button type="submit" class="btn btn-danger btn-xs" name="excluir_proposta" value="'.(int)$p->id.'" onclick="return confirm(&quot;Excluir definitivamente esta proposta?&quot;)">Excluir proposta</button></form>';
        } elseif ($p) {
            $identificador = '#'.(int)$p->id.'<br><strong>R'.(int)$p->id.'S'.(int)$p->servico_id.'</strong><br><small>'.$esc($p->created_at).'</small>';
            $etapas = [];
            foreach (['created_at' => ['Criada', '#64748b'], 'enviada_at' => ['Enviada', '#2563eb'],
                'visualizada_at' => ['Visualizada', '#0891b2'], 'aceita_at' => ['Aceita', '#9333ea'],
                'pix_notificado_at' => ['Primeiro Pix disponibilizado', '#a16207'], 'aviso_final_at' => ['Aviso final', '#b45309'],
                'pagamento_at' => ['Pagamento confirmado', '#15803d'], 'concluida_at' => ['Concluída', '#15803d']] as $campo => [$rotulo, $cor]) {
                if (!empty($p->$campo)) {
                    $etapas[] = ['data' => $p->$campo, 'rotulo' => $rotulo, 'cor' => $cor];
                }
            }
            $etapas = array_reverse($etapas);
            usort($etapas, static function ($a, $b) { return strcmp($b['data'], $a['data']); });
            $titulo = $statusNegociacao[$p->status] ?? $p->status;
            $cor = '#64748b';
            if (in_array($p->status, ['criada', 'enviada', 'pix_visualizado'], true) && $etapas) {
                $titulo = $etapas[0]['rotulo'];
                $cor = $etapas[0]['cor'];
            } elseif (in_array($p->status, ['paga', 'concluida'], true)) {
                $cor = '#15803d';
            } elseif (in_array($p->status, ['cancelada', 'encerrada'], true)) {
                $cor = '#dc2626';
            }
            $status = '<strong style="color:'.$cor.'">'.$esc($titulo).'</strong>';
            if ($etapas) {
                $historico = [];
                foreach ($etapas as $etapa) {
                    $historico[] = '<span style="color:'.$etapa['cor'].'">'.$esc($etapa['rotulo']).'</span>: '.$esc(date('d/m/Y H:i', strtotime($etapa['data'])));
                }
                $status .= '<details style="margin-top:5px"><summary style="cursor:pointer">Etapas</summary><small>'.implode('<br>', $historico).'</small></details>';
            }
            $ativa = in_array($p->status, ['criada', 'enviada', 'pix_visualizado'], true);
            $expirada = $ativa && recuperacao_thx_expirada($p);
            if ($ativa && ($prazo = recuperacao_thx_prazo_final($p))) {
                $agora = new DateTimeImmutable('now', $prazo->getTimezone());
                $restante = $agora < $prazo ? $agora->diff($prazo)->format('%a d %h h %i min') : 'prazo atingido';
                $status .= '<br><small><strong>'.(empty($p->aviso_final_at) ? 'Prazo inicial: ' : 'Expiração: ').$esc($prazo->format('d/m/Y H:i')).'</strong><br>'.$esc($restante).'</small>';
            }
            if ($expirada) {
                $status .= '<br><small>Prazo encerrado</small>';
            }
            $revisao = false;
            if ($ativa || $p->status === 'paga') {
                try {
                    $p = recuperacao_thx_proposta_atual($p);
                    if ($p->compartilhadas) {
                        $status .= '<br><small style="color:#a66b00">Faturas compartilhadas fora do acordo: #'.implode(', #', array_map('intval', $p->compartilhadas)).'</small>';
                    }
                } catch (\Throwable $e) {
                    $revisao = true;
                    $motivo = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Falha na consulta; verificar logs.';
                    $status = '<strong style="color:#dc2626">Revisão necessária</strong><br><small style="color:#dc2626">'.nl2br($esc($motivo)).'</small><br>'.$status;
                }
                if ($ativa) {
                    $acao = '<a class="btn btn-default btn-xs" target="_blank" rel="noopener noreferrer" href="'.$esc(recuperacao_thx_link($p, $urlBase)).'">Abrir proposta</a>';
                }
            }
            $valores = '<small>Total: R$ '.number_format((float)$p->valor + (float)$p->perdao, 2, ',', '.').'</small><br><strong>R$ '.number_format((float)$p->valor, 2, ',', '.').'</strong><br><small>Desconto: R$ '.number_format((float)$p->perdao, 2, ',', '.').'</small>';
            if (($ativa || $p->status === 'paga') && empty($p->concluida_at)) {
                $urlChecklist = 'addonmodules.php?module=recuperacao_thx&amp;proposta_id='.(int)$p->id.'&amp;checklist=';
                $acao .= '<br><a class="btn btn-success btn-xs" style="white-space:normal;margin-top:5px" href="'.$urlChecklist.'recuperar#checklist-negociacao">Confirmar pagamento</a>';
                $bloqueio = recuperacao_thx_bloqueio_encerramento($p);
                if ($bloqueio === '' && $revisao) {
                    $bloqueio = 'Proposta com revisão necessária; confira o motivo no status.';
                }
                if ($p->status === 'paga' || !empty($p->pagamento_at)) {
                    $acao .= '<br><button type="button" class="btn btn-danger btn-xs" style="white-space:normal;margin-top:5px" disabled>Encerrar por inadimplência</button>';
                } else {
                    $acao .= '<br><a class="btn btn-danger btn-xs" style="white-space:normal;margin-top:5px" href="'.$urlChecklist.'encerrar#checklist-negociacao">Encerrar por inadimplência</a>';
                }
                if ($bloqueio !== '') {
                    $acao .= '<br><small style="color:#a66b00">Atenção: '.$esc($bloqueio).'</small>';
                }
            }
        } elseif (isset($servicos[$s->id])) {
            $acao = '<form method="post"><input type="hidden" name="csrf_recuperacao" value="'.$esc($_SESSION['recuperacao_thx_csrf']).'"><button class="btn btn-primary btn-xs" name="criar_proposta" value="'.(int)$s->id.'" onclick="return confirm(&quot;Enviar proposta real para este serviço?&quot;)">Criar e enviar proposta</button></form>';
        }
        $atraso = $s->duedate ? $esc(date('d/m/Y', strtotime($s->duedate))).'<br><small>'.$hoje->diff(new DateTimeImmutable($s->duedate, $hoje->getTimezone()))->days.' dias</small>' : '—';
        echo '<tr>
            <td>'.($clienteExcluido ? 'Cliente #'.(int)$s->userid : $checkbox.'<a href="clientssummary.php?userid='.(int)$s->userid.'">'.$esc(trim($s->firstname.' '.$s->lastname.' '.$s->companyname)).'</a>').'</td>
            <td><a href="clientsservices.php?userid='.(int)$s->userid.'&amp;id='.(int)$s->id.'">'.$esc($s->produto.' / '.$s->domain).'</a></td>
            <td>'.$esc($statusServico[$s->domainstatus] ?? $s->domainstatus).'</td>
            <td>'.$atraso.'</td>
            <td><a target="_blank" rel="noopener" href="clientsinvoices.php?userid='.(int)$s->userid.'&amp;serviceid='.(int)$s->id.'&amp;status=Unpaid">Ver faturas do serviço</a><br><details><summary style="cursor:pointer">'.count($links).' fatura(s)</summary><div style="margin-top:8px">'.implode('<br>', $links).'</div></details><small>Vencidos: R$ '.number_format($registro['valor'], 2, ',', '.').'</small></td>
            <td>'.$identificador.'</td><td>'.$valores.'</td><td>'.$status.'</td><td>'.$acao.'</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p>Valores dos itens antes de eventuais créditos, impostos ou pagamentos parciais. Não representam saldo confirmado do gateway.</p>';
}
