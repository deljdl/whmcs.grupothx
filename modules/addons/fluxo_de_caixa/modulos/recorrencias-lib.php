<?php
if (!defined('WHMCS')) {
    http_response_code(403);
    exit;
}

function thxFluxoPadroesRecorrentes()
{
    return [
        ['VPS Standard - grupothx.com.br', '204.89', 1, 0],
        ['Servidor Dedicado Black - tihospedagem.com', '707.79', 21, 0],
        ['VPS Platinum - lojagavioes.com.br', '316.24', 3, 0],
        ['Servidor EVEO - server2.thxhost.com', '1069.00', 13, 0],
        ['Servidor VPS KingHost - vps1.thxhost.com', '47.90', 25, 0],
        ['Licença cPanel', '375.00', 17, 0],
        ['API WhatsApp', '100.00', 28, 0],
        ['NitroNews SBI', '119.00', 15, 0],
        ['Google Workspace ricoolog.com', '274.50', 1, 0],
        ['Contador', '325.50', 15, 0],
        ['Das', '300.00', 20, 0],
        ['GPS', '220.00', 20, 0],
        ['Pensão Alimentícia Thayná', '405.25', 1, 0],
        ['Pensão Alimentícia Alice', '405.25', 1, 0],
        ['Convênio Hapvida Notredame', '387.32', 20, 0],
        ['Condomínio Apartamento', '500.00', 10, 0],
        ['Gás Apartamento', '60.00', 15, 0],
        ['Luz Apartamento', '200.00', 8, 0],
        ['IPTU do Apartamento', '77.00', 10, 0],
        ['Claro - Telefone Fixo e Internet', '130.90', 20, 0],
        ['Internet - RedFox', '99.99', 10, 0],
        ['Cartão Efí', '100.00', 23, 0],
        ['Cartão Mercado Pago', '300.00', 6, 0],
        ['Investimentos - Meta R$ 1500.00', '0.00', 1, 1],
        ['Claro - Telefone Móvel', '50.38', 15, 0],
    ];
}

function thxFluxoPdo()
{
    return \WHMCS\Database\Capsule::connection()->getPdo();
}

function thxFluxoH($valor)
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function thxFluxoNomeBase($nome)
{
    $nome = trim((string) $nome);
    // Remove apenas um intervalo de datas válido no FINAL da descrição.
    // Ex.: VPS Platinum - dominio (03/01/2023 - 02/02/2023).
    // Parcelas, nomes diferentes, planos e outros parênteses continuam distintos.
    if (preg_match('/^(.+?)\s*\(\s*(\d{2})\/(\d{2})\/(\d{4})\s*[-–—]\s*(\d{2})\/(\d{2})\/(\d{4})\s*\)$/uD', $nome, $m)
        && checkdate((int) $m[3], (int) $m[2], (int) $m[4])
        && checkdate((int) $m[6], (int) $m[5], (int) $m[7])
        && [(int) $m[4], (int) $m[3], (int) $m[2]] <= [(int) $m[7], (int) $m[6], (int) $m[5]]) {
        $nome = trim($m[1]);
    }
    return $nome;
}

function thxFluxoNomeChave($nome)
{
    return mb_strtolower(thxFluxoNomeBase($nome), 'UTF-8');
}

function thxFluxoNomesUnicos($nomes)
{
    $unicos = [];
    foreach ($nomes as $nome) {
        $base = thxFluxoNomeBase($nome);
        $chave = thxFluxoNomeChave($base);
        if ($chave !== '' && !isset($unicos[$chave])) {
            $unicos[$chave] = $base;
        }
    }
    return array_values($unicos);
}

function thxFluxoReal($valor)
{
    return 'R$ ' . number_format((float) $valor, 2, ',', '.');
}

function thxFluxoToken()
{
    if (empty($_SESSION['thx_fluxo_recorrencia_token'])) {
        $_SESSION['thx_fluxo_recorrencia_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['thx_fluxo_recorrencia_token'];
}

function thxFluxoVerificaToken()
{
    if (empty($_SESSION['adminid']) || !is_string($_POST['csrf_recorrencia'] ?? null)
        || !hash_equals(thxFluxoToken(), $_POST['csrf_recorrencia'])) {
        throw new RuntimeException('Sessão inválida. Recarregue a página.');
    }
}

function thxFluxoBloqueio($db, $funcao)
{
    // O mesmo bloqueio protege cadastro, inicialização e geração de qualquer mês.
    $chave = 'thx_fluxo_' . substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $stmt = $db->prepare('SELECT GET_LOCK(?, 10)');
    $stmt->execute([$chave]);
    if ((int) $stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Outro processamento está em andamento. Tente novamente.');
    }
    try {
        return $funcao();
    } finally {
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$chave]);
    }
}

function thxFluxoTabelasRecorrencias($db)
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('thx_fluxo_recorrencias', 'thx_fluxo_recorrencia_geracoes')");
    return (int) $stmt->fetchColumn();
}

function thxFluxoRecorrenciasProntas($db)
{
    if (thxFluxoTabelasRecorrencias($db) !== 2) {
        return false;
    }
    return (int) $db->query('SELECT COUNT(*) FROM thx_fluxo_recorrencias')->fetchColumn() > 0;
}

function thxFluxoInicializarRecorrencias($db)
{
    return thxFluxoBloqueio($db, function () use ($db) {
        if (thxFluxoRecorrenciasProntas($db)) {
            return false;
        }
        // Somente tabelas novas. Nunca ALTER, UPDATE ou DELETE na tabela dividas.
        $db->exec("CREATE TABLE IF NOT EXISTS thx_fluxo_recorrencias (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(255) NOT NULL,
            valor DECIMAL(14,2) NOT NULL,
            dia TINYINT UNSIGNED NOT NULL,
            ativa TINYINT(1) NOT NULL DEFAULT 1,
            paga_inicial TINYINT(1) NOT NULL DEFAULT 0,
            usar_ultimo_pago TINYINT(1) NOT NULL DEFAULT 1,
            nomes_historicos TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS thx_fluxo_recorrencia_geracoes (
            ano SMALLINT UNSIGNED NOT NULL,
            mes TINYINT UNSIGNED NOT NULL,
            recorrencia_id INT UNSIGNED NOT NULL,
            divida_id BIGINT UNSIGNED NULL,
            PRIMARY KEY (ano, mes, recorrencia_id),
            UNIQUE KEY divida_id (divida_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        thxFluxoGarantirModoValor($db);
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('INSERT INTO thx_fluxo_recorrencias (nome, valor, dia, ativa, paga_inicial, usar_ultimo_pago, nomes_historicos) VALUES (?, ?, ?, 1, ?, ?, ?)');
            foreach (thxFluxoPadroesRecorrentes() as $padrao) {
                $stmt->execute([$padrao[0], $padrao[1], $padrao[2], $padrao[3], $padrao[3] ? 0 : 1, '[]']);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return true;
    });
}

// Compatibilidade com quem já importou a primeira versão do cadastro.
// Apenas o cadastro auxiliar recebe uma coluna nova, e somente ao inicializar/salvar.
function thxFluxoGarantirModoValor($db)
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thx_fluxo_recorrencias' AND COLUMN_NAME = 'usar_ultimo_pago'");
    if ((int) $stmt->fetchColumn() === 0) {
        $db->exec('ALTER TABLE thx_fluxo_recorrencias ADD COLUMN usar_ultimo_pago TINYINT(1) NOT NULL DEFAULT 1');
    }
}

function thxFluxoUsaUltimoPago($rec)
{
    // Lançamentos de controle já quitados na criação conservam o valor fixo.
    return empty($rec['paga_inicial']) && (int) ($rec['usar_ultimo_pago'] ?? 1) === 1;
}

function thxFluxoModelosPrevia()
{
    $modelos = [];
    foreach (thxFluxoPadroesRecorrentes() as $i => $p) {
        $modelos[] = ['id' => $i + 1, 'nome' => $p[0], 'valor' => $p[1], 'dia' => $p[2],
            'ativa' => 1, 'paga_inicial' => $p[3], 'usar_ultimo_pago' => $p[3] ? 0 : 1, 'nomes_historicos' => '[]'];
    }
    return $modelos;
}

function thxFluxoRecorrencias($db)
{
    return $db->query('SELECT * FROM thx_fluxo_recorrencias ORDER BY ativa DESC, nome, id')->fetchAll(PDO::FETCH_ASSOC);
}

function thxFluxoAliases($rec)
{
    $nomes = json_decode($rec['nomes_historicos'], true);
    if (!is_array($nomes)) {
        throw new RuntimeException('Não foi possível ler os nomes históricos.');
    }
    return thxFluxoNomesUnicos(array_merge([$rec['nome']], $nomes));
}

// Busca uma vez o histórico quitado, nunca usa valores em aberto nem mistura nomes semelhantes.
// A referência é a competência mais recente, com data de pagamento/id como desempate.
function thxFluxoPagamentoMaisRecente($atual, $candidato)
{
    if ((int) ($candidato['divida_paga'] ?? 0) !== 1 || !is_numeric($candidato['divida_valor'] ?? null)
        || (float) $candidato['divida_valor'] < 0) {
        return $atual;
    }
    $ano = (int) ($candidato['divida_ano'] ?? 0);
    $mes = (int) ($candidato['divida_mes'] ?? 0);
    if ($ano < 1900 || $ano > 2100 || $mes < 1 || $mes > 12) {
        return $atual;
    }
    $ordem = [$ano, $mes, (string) ($candidato['divida_data_pagamento'] ?? ''), (int) $candidato['divida_id']];
    if ($atual === null) {
        return $candidato;
    }
    $anterior = [(int) $atual['divida_ano'], (int) $atual['divida_mes'], (string) ($atual['divida_data_pagamento'] ?? ''), (int) $atual['divida_id']];
    return $ordem > $anterior ? $candidato : $atual;
}

function thxFluxoUltimosPagos($db, $recorrencias, $comVinculos = true, $antesAno = null, $antesMes = null)
{
    if (!$recorrencias) {
        return [];
    }
    $porId = $porNome = [];
    foreach ($recorrencias as $rec) {
        $id = (int) $rec['id'];
        $porId[$id] = true;
        foreach (thxFluxoAliases($rec) as $nome) {
            $chave = thxFluxoNomeChave($nome);
            if (array_key_exists($chave, $porNome) && $porNome[$chave] !== $id) {
                $porNome[$chave] = 0; // ambíguo: não adivinhar qual cadastro recebe esse histórico.
            } else {
                $porNome[$chave] = $id;
            }
        }
    }
    $sql = 'SELECT d.divida_id, d.divida_descricao, d.divida_valor, d.divida_paga, d.divida_ano, d.divida_mes, d.divida_data_pagamento';
    $sql .= $comVinculos
        ? ', g.recorrencia_id FROM dividas d LEFT JOIN thx_fluxo_recorrencia_geracoes g ON g.divida_id=d.divida_id'
        : ', NULL AS recorrencia_id FROM dividas d';
    $sql .= ' WHERE d.divida_paga=1 AND d.divida_valor >= 0 AND d.divida_ano BETWEEN 1900 AND 2100 AND d.divida_mes BETWEEN 1 AND 12';
    $params = [];
    if ($antesAno !== null && $antesMes !== null) {
        $sql .= ' AND (d.divida_ano < ? OR (d.divida_ano = ? AND d.divida_mes < ?))';
        $params = [(int) $antesAno, (int) $antesAno, (int) $antesMes];
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $ultimos = [];
    while ($linha = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // O ID gravado na geração tem prioridade; nunca atribua vínculo alheio por descrição.
        $id = (int) ($linha['recorrencia_id'] ?? 0);
        if ($id !== 0) {
            if (!isset($porId[$id])) {
                continue;
            }
        } else {
            $id = $porNome[thxFluxoNomeChave($linha['divida_descricao'])] ?? 0;
            if (!$id) {
                continue;
            }
        }
        $ultimos[$id] = thxFluxoPagamentoMaisRecente($ultimos[$id] ?? null, $linha);
    }
    return $ultimos;
}

function thxFluxoPrevisao($rec, $ultimos)
{
    $ultimo = $ultimos[(int) $rec['id']] ?? null;
    if (thxFluxoUsaUltimoPago($rec) && $ultimo !== null) {
        return ['valor' => $ultimo['divida_valor'], 'origem' => 'Último pago · ' . sprintf('%02d/%04d', $ultimo['divida_mes'], $ultimo['divida_ano'])];
    }
    return ['valor' => $rec['valor'], 'origem' => thxFluxoUsaUltimoPago($rec) ? 'Valor inicial (sem pagamento anterior)' : 'Valor fixo'];
}

function thxFluxoHistoricoNomes($db)
{
    // Converte a descrição para UTF-8 antes da comparação binária, inclusive em tabelas legadas latin1.
    $nomes = $db->query("SELECT DISTINCT CONVERT(divida_descricao USING utf8mb4) COLLATE utf8mb4_bin AS nome FROM dividas WHERE divida_descricao IS NOT NULL AND divida_descricao <> '' ORDER BY nome")->fetchAll(PDO::FETCH_COLUMN);
    return thxFluxoNomesUnicos($nomes);
}

function thxFluxoSalvarRecorrencia($db, $post)
{
    if (!is_array($post) || !is_string($post['nome'] ?? null) || !is_string($post['valor'] ?? null)
        || !is_string($post['dia'] ?? null) || !is_string($post['id'] ?? null)) {
        throw new RuntimeException('Preencha os campos corretamente.');
    }
    $nome = trim($post['nome']);
    $valor = str_replace(',', '.', trim($post['valor']));
    $dia = filter_var($post['dia'], FILTER_VALIDATE_INT);
    $id = filter_var($post['id'], FILTER_VALIDATE_INT);
    if ($nome === '' || !mb_check_encoding($nome, 'UTF-8') || mb_strlen($nome, 'UTF-8') > 255
        || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $valor)
        || $dia === false || $dia < 1 || $dia > 31 || $id === false || $id < 0) {
        throw new RuntimeException('Informe nome, valor positivo ou zero e dia entre 1 e 31.');
    }
    $nomes = $post['nomes_historicos'] ?? [];
    if (!is_array($nomes) || count($nomes) > 1000) {
        throw new RuntimeException('Lista de nomes históricos inválida.');
    }
    foreach ($nomes as $n) {
        if (!is_string($n) || !mb_check_encoding($n, 'UTF-8') || mb_strlen($n, 'UTF-8') > 255) {
            throw new RuntimeException('Nome histórico inválido.');
        }
    }
    return thxFluxoBloqueio($db, function () use ($db, $post, $id, $nome, $valor, $dia, $nomes) {
        $registros = thxFluxoRecorrencias($db);
        $atual = null;
        foreach ($registros as $rec) {
            if ((int) $rec['id'] === $id) {
                $atual = $rec;
                break;
            }
        }
        if ($id && !$atual) {
            throw new RuntimeException('Despesa não encontrada.');
        }
        // Somente nomes existentes ou já vinculados; nunca agrupamento automático por substring.
        $permitidos = array_fill_keys(array_map('thxFluxoNomeChave', thxFluxoHistoricoNomes($db)), true);
        if ($atual) {
            foreach (thxFluxoAliases($atual) as $n) {
                $permitidos[thxFluxoNomeChave($n)] = true;
            }
            if (thxFluxoNomeChave($nome) !== thxFluxoNomeChave($atual['nome'])) {
                $nomes[] = $atual['nome']; // Uma troca de nome não quebra o histórico.
            }
        }
        $selecionados = [];
        foreach ($nomes as $n) {
            $key = thxFluxoNomeChave($n);
            if (!isset($permitidos[$key])) {
                throw new RuntimeException('Nome histórico não encontrado.');
            }
            if ($key !== thxFluxoNomeChave($nome)) {
                $selecionados[$key] = $n;
            }
        }
        $chaves = $selecionados;
        $chaves[thxFluxoNomeChave($nome)] = $nome;
        foreach ($registros as $rec) {
            if ((int) $rec['id'] === $id) {
                continue;
            }
            foreach (thxFluxoAliases($rec) as $alias) {
                if (array_key_exists(thxFluxoNomeChave($alias), $chaves)) {
                    throw new RuntimeException('Um nome selecionado já pertence à despesa: ' . $rec['nome']);
                }
            }
        }
        $pagaInicial = isset($post['paga_inicial']) ? 1 : 0;
        $usarUltimoPago = !$pagaInicial && ($post['modo_valor'] ?? 'ultimo') === 'ultimo' ? 1 : 0;
        thxFluxoGarantirModoValor($db);
        $dados = [$nome, $valor, $dia, isset($post['ativa']) ? 1 : 0, $pagaInicial, $usarUltimoPago,
            json_encode(array_values($selecionados), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        if ($id) {
            $dados[] = $id;
            $stmt = $db->prepare('UPDATE thx_fluxo_recorrencias SET nome=?, valor=?, dia=?, ativa=?, paga_inicial=?, usar_ultimo_pago=?, nomes_historicos=? WHERE id=?');
        } else {
            $stmt = $db->prepare('INSERT INTO thx_fluxo_recorrencias (nome, valor, dia, ativa, paga_inicial, usar_ultimo_pago, nomes_historicos) VALUES (?, ?, ?, ?, ?, ?, ?)');
        }
        $stmt->execute($dados);
        return $id ?: (int) $db->lastInsertId();
    });
}

function thxFluxoPeriodo($ano, $mes)
{
    $ano = filter_var($ano, FILTER_VALIDATE_INT);
    // FILTER_VALIDATE_INT rejeita meses com zero à esquerda.
    $mes = is_scalar($mes) && preg_match('/^\d{1,2}$/D', (string) $mes) ? (int) $mes : 0;
    if (!$ano || $ano < 2012 || $ano > 2100 || $mes < 1 || $mes > 12) {
        throw new RuntimeException('Período inválido.');
    }
    return [$ano, $mes, sprintf('%04d-%02d', $ano, $mes)];
}

function thxFluxoVencimento($ano, $mes, $dia)
{
    list($ano, $mes, $periodo) = thxFluxoPeriodo($ano, $mes);
    $inicio = new DateTimeImmutable($periodo . '-01');
    return sprintf('%s-%02d', $periodo, min(max(1, (int) $dia), (int) $inicio->format('t')));
}

function thxFluxoGerarMes($db, $ano, $mes)
{
    list($ano, $mes, $periodo) = thxFluxoPeriodo($ano, $mes);
    // Visitar um período antigo vazio não inventa registros históricos.
    if ($periodo < date('Y-m')) {
        return 0;
    }
    return thxFluxoBloqueio($db, function () use ($db, $ano, $mes) {
        $existentes = $db->prepare('SELECT COUNT(*) FROM dividas WHERE divida_ano=? AND divida_mes=?');
        $existentes->execute([$ano, $mes]);
        if ((int) $existentes->fetchColumn() > 0) {
            return 0;
        }
        $prontas = thxFluxoRecorrenciasProntas($db);
        if (!$prontas && thxFluxoTabelasRecorrencias($db) > 0) {
            throw new RuntimeException('Conclua a inicialização na aba Despesas recorrentes.');
        }
        if (!$prontas) {
            // Antes da inicialização explícita, os mesmos modelos legados continuam disponíveis.
            $params = [];
            $padroes = thxFluxoPadroesRecorrentes();
            foreach ($padroes as $p) {
                array_push($params, $p[0], $p[1], $p[3], thxFluxoVencimento($ano, $mes, $p[2]), $ano, $mes);
            }
            $stmt = $db->prepare('INSERT INTO dividas (divida_descricao, divida_valor, divida_paga, divida_vencimento, divida_ano, divida_mes) VALUES ' .
                implode(',', array_fill(0, count($padroes), '(?,?,?,?,?,?)')));
            $stmt->execute($params);
            return count($padroes);
        }
        $gerado = $db->prepare('SELECT COUNT(*) FROM thx_fluxo_recorrencia_geracoes WHERE ano=? AND mes=?');
        $gerado->execute([$ano, $mes]);
        if ((int) $gerado->fetchColumn() > 0) {
            return 0;
        }
        $regs = array_values(array_filter(thxFluxoRecorrencias($db), function ($rec) {
            return (int) $rec['ativa'] === 1;
        }));
        $nomesAtivos = [];
        foreach ($regs as $r) {
            $chave = thxFluxoNomeChave($r['nome']);
            if (isset($nomesAtivos[$chave])) {
                throw new RuntimeException('Há despesas ativas com o mesmo nome-base. Revise o cadastro antes de gerar.');
            }
            $nomesAtivos[$chave] = true;
        }
        $db->beginTransaction();
        try {
            // Insere tudo de uma vez, inclusive em instalações legadas com dividas não transacional.
            if ($regs) {
                $params = [];
                $ultimos = thxFluxoUltimosPagos($db, $regs, true, $ano, $mes);
                foreach ($regs as $r) {
                    $previsto = thxFluxoPrevisao($r, $ultimos);
                    array_push($params, $r['nome'], $previsto['valor'], $r['paga_inicial'], thxFluxoVencimento($ano, $mes, $r['dia']), $ano, $mes);
                }
                $insert = $db->prepare('INSERT INTO dividas (divida_descricao, divida_valor, divida_paga, divida_vencimento, divida_ano, divida_mes) VALUES ' .
                    implode(',', array_fill(0, count($regs), '(?,?,?,?,?,?)')));
                $insert->execute($params);
                $select = $db->prepare('SELECT divida_id, divida_descricao FROM dividas WHERE divida_ano=? AND divida_mes=?');
                $select->execute([$ano, $mes]);
                $map = [];
                foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $linha) {
                    $chave = thxFluxoNomeChave($linha['divida_descricao']);
                    if (isset($map[$chave])) {
                        throw new RuntimeException('Há lançamentos simultâneos no mês. Confira o Caixa.');
                    }
                    $map[$chave] = $linha['divida_id'];
                }
                $link = $db->prepare('INSERT INTO thx_fluxo_recorrencia_geracoes (ano, mes, recorrencia_id, divida_id) VALUES (?,?,?,?)');
                foreach ($regs as $r) {
                    $chave = thxFluxoNomeChave($r['nome']);
                    if (!isset($map[$chave])) {
                        throw new RuntimeException('Não foi possível confirmar um lançamento. Confira o Caixa.');
                    }
                    $link->execute([$ano, $mes, $r['id'], $map[$chave]]);
                }
            }
            // Marcador inclusive quando não há despesas ativas, impedindo replicação após exclusões.
            $stmt = $db->prepare('INSERT INTO thx_fluxo_recorrencia_geracoes (ano, mes, recorrencia_id, divida_id) VALUES (?, ?, 0, NULL)');
            $stmt->execute([$ano, $mes]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return count($regs);
    });
}

function thxFluxoSerieHistorica($linhas)
{
    $meses = [];
    foreach ($linhas as $linha) {
        $ano = (int) $linha['divida_ano'];
        $mes = (int) $linha['divida_mes'];
        if ($ano < 1900 || $ano > 2100 || $mes < 1 || $mes > 12) {
            continue;
        }
        $periodo = sprintf('%04d-%02d', $ano, $mes);
        if (!isset($meses[$periodo])) {
            $meses[$periodo] = ['valor' => 0, 'quantidade' => 0];
        }
        // Inteiros em centavos para a soma e diferenças.
        $meses[$periodo]['valor'] += (int) round((float) $linha['divida_valor'] * 100);
        $meses[$periodo]['quantidade']++;
    }
    ksort($meses);
    return $meses;
}
