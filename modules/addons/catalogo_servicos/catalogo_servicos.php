<?php

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('Acesso direto não permitido.');
}

function catalogo_servicos_config()
{
    return array(
        'name' => 'Catálogo de Serviços e Preços',
        'description' => 'Catálogo comercial para consulta por IA e bots.',
        'version' => '1.0',
        'author' => 'Grupo THX',
        'fields' => array(
            'publicar' => array(
                'FriendlyName' => 'Publicar catálogo',
                'Type' => 'yesno',
                'Description' => 'Libera a URL pública, sem login e com noindex.',
            ),
        ),
    );
}

function catalogo_servicos_activate()
{
    if (!Capsule::schema()->hasTable('mod_thx_catalogo_servicos')) {
        Capsule::schema()->create('mod_thx_catalogo_servicos', function ($table) {
            $table->increments('id');
            $table->string('nome', 200);
            $table->string('categoria', 100);
            $table->text('descricao');
            $table->string('unidade', 100);
            $table->string('periodicidade', 20);
            $table->decimal('valor', 12, 2)->nullable();
            $table->decimal('implantacao', 12, 2)->nullable();
            $table->boolean('ativo')->default(true);
            $table->dateTime('atualizado_em');
        });
    }

    return array('status' => 'success', 'description' => 'Catálogo ativado.');
}

function catalogo_servicos_deactivate()
{
    // Desativar a publicação sem excluir os serviços cadastrados.
    Capsule::table('tbladdonmodules')->where('module', 'catalogo_servicos')
        ->where('setting', 'publicar')->delete();

    return array('status' => 'success', 'description' => 'Catálogo desativado. Cadastros preservados.');
}

function catalogo_servicos_periodos()
{
    return array(
        'avulso' => 'Avulso',
        'mensal' => 'Mensal',
        'trimestral' => 'Trimestral',
        'semestral' => 'Semestral',
        'anual' => 'Anual',
        'bienal' => 'Bienal',
        'trienal' => 'Trienal',
    );
}

function catalogo_servicos_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function catalogo_servicos_texto($value)
{
    $value = preg_replace('~<(?:br\s*/?|/p|/li|/div)>~i', "\n", (string) $value);
    return trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8'));
}

function catalogo_servicos_nome_opcao($value)
{
    $parts = explode('|', (string) $value, 2);
    return catalogo_servicos_texto(end($parts));
}

function catalogo_servicos_preco($value)
{
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^\d{1,10}(?:[.,]\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException('Informe valores válidos e não negativos.');
    }
    return number_format((float) str_replace(',', '.', $value), 2, '.', '');
}

function catalogo_servicos_orientacao()
{
    if (Capsule::schema()->hasTable('mod_thx_catalogo_config')) {
        $texto = Capsule::table('mod_thx_catalogo_config')->where('id', 1)->value('orientacao_comercial');
        if ($texto !== null) {
            return $texto;
        }
    }

    return "Este catálogo é a fonte oficial dos serviços padronizados e preços vigentes do Grupo THX. Consulte os dados antes de elaborar propostas.\n"
        . "Use os valores por unidade e periodicidade, incluindo implantação e opções configuráveis. Use somente opções do período selecionado.\n"
        . "O catálogo contém apenas serviços com alguma cobrança positiva. Um preço-base zero não significa que o serviço é gratuito quando existem opções pagas ou implantação. Valores nulos não foram informados.\n"
        . "Não presuma preços, descontos, impostos, capacidade, funcionalidades ou condições não informadas. Serviços personalizados e condições especiais devem ser confirmados com o Grupo THX.\n"
        . "Não inclua custos internos, margens nem informações confidenciais nas propostas.";
}

function catalogo_servicos_salvar_orientacao($texto)
{
    if (!Capsule::schema()->hasTable('mod_thx_catalogo_config')) {
        Capsule::schema()->create('mod_thx_catalogo_config', function ($table) {
            $table->increments('id');
            $table->longText('orientacao_comercial');
        });
    }

    $config = Capsule::table('mod_thx_catalogo_config');
    if (Capsule::table('mod_thx_catalogo_config')->where('id', 1)->exists()) {
        $config->where('id', 1)->update(array('orientacao_comercial' => $texto));
    } else {
        $config->insert(array('id' => 1, 'orientacao_comercial' => $texto));
    }
}

function catalogo_servicos_output($vars)
{
    if (empty($_SESSION['adminid'])) {
        return;
    }

    if (empty($_SESSION['thx_catalogo_token'])) {
        $_SESSION['thx_catalogo_token'] = bin2hex(openssl_random_pseudo_bytes(32));
    }

    $url = $vars['modulelink'];
    $token = $_SESSION['thx_catalogo_token'];
    $periodos = catalogo_servicos_periodos();
    $message = '';
    $error = '';
    $table = 'mod_thx_catalogo_servicos';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            if (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals($token, $_POST['csrf'])) {
                throw new InvalidArgumentException('Sessão inválida. Recarregue a página.');
            }
            $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
            if ($_POST['acao'] === 'salvar_orientacao') {
                if (!isset($_POST['orientacao_comercial']) || !is_string($_POST['orientacao_comercial'])) {
                    throw new InvalidArgumentException('Informe as orientações comerciais.');
                }
                catalogo_servicos_salvar_orientacao(trim($_POST['orientacao_comercial']));
                $message = 'Orientações comerciais salvas.';
            } elseif ($_POST['acao'] === 'excluir') {
                Capsule::table($table)->where('id', $id)->delete();
                $message = 'Serviço excluído.';
            } elseif ($_POST['acao'] === 'salvar') {
                $data = array(
                    'nome' => trim($_POST['nome']),
                    'categoria' => trim($_POST['categoria']),
                    'descricao' => trim($_POST['descricao']),
                    'unidade' => trim($_POST['unidade']),
                    'periodicidade' => $_POST['periodicidade'],
                    'valor' => catalogo_servicos_preco(trim($_POST['valor'])),
                    'implantacao' => catalogo_servicos_preco(trim($_POST['implantacao'])),
                    'ativo' => isset($_POST['ativo']) ? 1 : 0,
                    'atualizado_em' => date('Y-m-d H:i:s'),
                );
                if ($data['nome'] === '' || $data['categoria'] === '' || $data['unidade'] === '' || !isset($periodos[$data['periodicidade']])) {
                    throw new InvalidArgumentException('Preencha nome, categoria, unidade e periodicidade.');
                }
                if ($id) {
                    Capsule::table($table)->where('id', $id)->update($data);
                } else {
                    Capsule::table($table)->insert($data);
                }
                $message = 'Serviço salvo.';
            }
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Exception $e) {
            $error = 'Não foi possível salvar a alteração.';
        }
    }

    $item = null;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_GET['editar'])) {
        $item = Capsule::table($table)->where('id', (int) $_GET['editar'])->first();
    }
    $item = (array) $item;
    $item += array('id' => 0, 'nome' => '', 'categoria' => '', 'descricao' => '', 'unidade' => 'serviço',
        'periodicidade' => 'mensal', 'valor' => '', 'implantacao' => '', 'ativo' => 1);
    if ($message) {
        echo '<div class="alert alert-success">' . catalogo_servicos_e($message) . '</div>';
    }
    if ($error) {
        echo '<div class="alert alert-danger">' . catalogo_servicos_e($error) . '</div>';
    }

    $base = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    $feed = rtrim($base, '/') . '/catalogo-servicos.php';
    echo '<p><strong>URL pública:</strong> <a href="' . catalogo_servicos_e($feed) . '" target="_blank" rel="noopener noreferrer">' .
        catalogo_servicos_e($feed) . '</a> — ' . (!empty($vars['publicar']) ? 'Publicação habilitada' : 'Publicação desabilitada nas configurações do módulo') . '</p>';
    echo '<p>Os produtos públicos do WHMCS são consultados automaticamente. Cadastre abaixo apenas serviços complementares. Todos os campos dos serviços ativos são públicos; não informe custos internos nem dados de clientes.</p>';
    echo '<h3>Manual / instruções para IA e bots</h3>';
    echo '<p>Este texto será retornado no JSON público. Não inclua custos internos, senhas ou dados confidenciais.</p>';
    echo '<form method="post" action="' . catalogo_servicos_e($url) . '">';
    echo '<input type="hidden" name="csrf" value="' . catalogo_servicos_e($token) . '">';
    echo '<input type="hidden" name="acao" value="salvar_orientacao">';
    echo '<div class="form-group"><textarea class="form-control" name="orientacao_comercial" rows="9">' .
        catalogo_servicos_e(catalogo_servicos_orientacao()) . '</textarea></div>';
    echo '<button class="btn btn-primary" type="submit">Salvar instruções</button></form><hr>';
    echo '<h3>' . ($item['id'] ? 'Editar serviço manual' : 'Adicionar serviço manual') . '</h3>';
    echo '<form method="post" action="' . catalogo_servicos_e($url) . '">';
    echo '<input type="hidden" name="csrf" value="' . catalogo_servicos_e($token) . '">';
    echo '<input type="hidden" name="acao" value="salvar"><input type="hidden" name="id" value="' . (int) $item['id'] . '">';

    foreach (array('nome' => 'Nome', 'categoria' => 'Categoria', 'unidade' => 'Unidade de cobrança (ex.: conta de e-mail, serviço, pacote)') as $name => $label) {
        echo '<div class="form-group"><label>' . catalogo_servicos_e($label) .
            '</label><input class="form-control" required name="' . $name . '" maxlength="' . ($name === 'nome' ? 200 : 100) .
            '" value="' . catalogo_servicos_e($item[$name]) . '"></div>';
    }
    echo '<div class="form-group"><label>Descrição, recursos, limites e condições comerciais</label><textarea class="form-control" name="descricao" rows="4">' .
        catalogo_servicos_e($item['descricao']) . '</textarea></div>';
    echo '<div class="form-group"><label>Periodicidade</label><select class="form-control" name="periodicidade">';
    foreach ($periodos as $key => $label) {
        echo '<option value="' . $key . '"' . ($item['periodicidade'] === $key ? ' selected' : '') . '>' . $label . '</option>';
    }
    echo '</select></div><div class="row">';
    foreach (array('valor' => 'Valor de venda (R$)', 'implantacao' => 'Implantação (R$)') as $name => $label) {
        echo '<div class="col-sm-6 form-group"><label>' . $label . '</label><input class="form-control" type="number" min="0" step="0.01" name="' .
            $name . '" value="' . catalogo_servicos_e($item[$name]) . '" placeholder="Em branco = não informado"></div>';
    }
    echo '</div><div class="checkbox"><label><input type="checkbox" name="ativo" value="1"' .
        ($item['ativo'] ? ' checked' : '') . '> Publicar este serviço</label></div>';
    echo '<button class="btn btn-primary" type="submit">Salvar serviço</button> <a class="btn btn-default" href="' .
        catalogo_servicos_e($url) . '">Novo / cancelar</a></form>';

    echo '<h3>Serviços manuais</h3><div class="table-responsive"><table class="table table-striped"><thead><tr><th>Serviço</th><th>Categoria</th><th>Unidade</th><th>Preço (R$)</th><th>Periodicidade</th><th>Status</th><th>Ações</th></tr></thead><tbody>';
    foreach (Capsule::table($table)->orderBy('nome')->get() as $row) {
        echo '<tr><td>' . catalogo_servicos_e($row->nome) . '</td><td>' . catalogo_servicos_e($row->categoria) .
            '</td><td>' . catalogo_servicos_e($row->unidade) . '</td><td>' . catalogo_servicos_e($row->valor === null ? 'Sob consulta' : $row->valor) .
            '</td><td>' . catalogo_servicos_e($periodos[$row->periodicidade]) . '</td><td>' . ($row->ativo ? 'Ativo' : 'Inativo') .
            '</td><td><a class="btn btn-default btn-sm" href="' . catalogo_servicos_e($url . '&editar=' . $row->id) . '">Editar</a> ';
        echo '<form style="display:inline" method="post" action="' . catalogo_servicos_e($url) .
            '" onsubmit="return confirm(\'Excluir este serviço?\')"><input type="hidden" name="csrf" value="' . catalogo_servicos_e($token) .
            '"><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="' . (int) $row->id .
            '"><button type="submit" class="btn btn-danger btn-sm">Excluir</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
}

function catalogo_servicos_precos_whmcs($pricing, $paytype)
{
    if ($paytype === 'free') {
        return array(array('periodicidade' => 'gratuito', 'valor' => 0, 'implantacao' => 0));
    }
    $cycles = array(
        'monthly' => array('mensal', 'msetupfee'),
        'quarterly' => array('trimestral', 'qsetupfee'),
        'semiannually' => array('semestral', 'ssetupfee'),
        'annually' => array('anual', 'asetupfee'),
        'biennially' => array('bienal', 'bsetupfee'),
        'triennially' => array('trienal', 'tsetupfee'),
    );
    $result = array();
    foreach ($cycles as $key => $cycle) {
        if ($paytype === 'onetime' && $key !== 'monthly') {
            continue;
        }
        if (isset($pricing[$key]) && is_numeric($pricing[$key]) && $pricing[$key] >= 0) {
            $setup = isset($pricing[$cycle[1]]) && is_numeric($pricing[$cycle[1]]) && $pricing[$cycle[1]] >= 0
                ? (float) $pricing[$cycle[1]] : null;
            $result[] = array('periodicidade' => $paytype === 'onetime' ? 'avulso' : $cycle[0],
                'valor' => (float) $pricing[$key], 'implantacao' => $setup);
        }
    }
    return $result;
}

function catalogo_servicos_cobranca_positiva($preco)
{
    return (isset($preco['valor']) && $preco['valor'] > 0)
        || (isset($preco['implantacao']) && $preco['implantacao'] > 0);
}

function catalogo_servicos_periodos_pagos($precos, $configuracoes = array())
{
    $opcoesPagas = array();
    foreach ($configuracoes as $configuracao) {
        foreach ($configuracao['opcoes'] as $opcao) {
            foreach ($opcao['precos_adicionais'] as $preco) {
                if (catalogo_servicos_cobranca_positiva($preco)) {
                    $opcoesPagas[$preco['periodicidade']] = true;
                }
            }
        }
    }
    return array_values(array_filter($precos, function ($preco) use ($opcoesPagas) {
        return catalogo_servicos_cobranca_positiva($preco) || isset($opcoesPagas[$preco['periodicidade']]);
    }));
}

function catalogo_servicos_dados()
{
    $query = Capsule::table('tblproducts as p')->join('tblproductgroups as g', 'p.gid', '=', 'g.id')
        ->where('p.hidden', 0)->where('g.hidden', 0);
    if (Capsule::schema()->hasColumn('tblproducts', 'retired')) {
        $query->where('p.retired', 0);
    }
    $publicos = array();
    foreach ($query->select('p.id', 'g.name as categoria', 'p.tax')->get() as $row) {
        $publicos[$row->id] = $row;
    }
    $servicos = array();
    if ($publicos) {
        $api = localAPI('GetProducts', array('pid' => implode(',', array_keys($publicos))));
        if (!isset($api['result']) || $api['result'] !== 'success') {
            throw new RuntimeException('Falha na consulta dos produtos.');
        }
        $products = isset($api['products']['product']) ? $api['products']['product'] : array();
        if (count($products) !== count($publicos)) {
            throw new RuntimeException('Consulta incompleta dos produtos.');
        }
        // Somente nomes comerciais e preços BRL, sem devolver a resposta bruta da API.
        foreach ($products as $product) {
            if (!isset($publicos[$product['pid']])) {
                continue;
            }
            $meta = $publicos[$product['pid']];
            $paytype = $product['paytype'];
            $pricing = isset($product['pricing']['BRL']) ? $product['pricing']['BRL'] : array();
            $precos = catalogo_servicos_precos_whmcs($pricing, $paytype);
            $configuracoes = array();
            $options = isset($product['configoptions']['configoption']) ? $product['configoptions']['configoption'] : array();
            foreach ($options as $option) {
                // Não divulgar opções ocultas que eventualmente sejam devolvidas pela API.
                $visible = Capsule::table('tblproductconfigoptions')->where('id', $option['id'])->where('hidden', 0)->exists();
                if (!$visible) {
                    continue;
                }
                $types = array(1 => 'lista', 2 => 'escolha', 3 => 'sim_nao', 4 => 'quantidade');
                $entry = array('nome' => catalogo_servicos_nome_opcao($option['name']),
                    'tipo' => isset($types[$option['type']]) ? $types[$option['type']] : 'outro',
                    'quantidade_minima' => isset($option['minqty']) ? (int) $option['minqty'] : null,
                    'quantidade_maxima' => isset($option['maxqty']) ? (int) $option['maxqty'] : null,
                    'opcoes' => array());
                $values = isset($option['options']['option']) ? $option['options']['option'] : array();
                foreach ($values as $value) {
                    if (!Capsule::table('tblproductconfigoptionssub')->where('id', $value['id'])->where('hidden', 0)->exists()) {
                        continue;
                    }
                    $prices = isset($value['pricing']['BRL']) ? $value['pricing']['BRL'] : array();
                    $entry['opcoes'][] = array('nome' => catalogo_servicos_nome_opcao($value['name']),
                        'precos_adicionais' => catalogo_servicos_precos_whmcs($prices, $paytype === 'free' ? 'recurring' : $paytype));
                }
                $configuracoes[] = $entry;
            }
            $precos = catalogo_servicos_periodos_pagos($precos, $configuracoes);
            if (!$precos) {
                continue;
            }
            $periodosValidos = array_column($precos, 'periodicidade');
            foreach ($configuracoes as &$configuracao) {
                foreach ($configuracao['opcoes'] as &$opcao) {
                    $opcao['precos_adicionais'] = array_values(array_filter($opcao['precos_adicionais'], function ($preco) use ($periodosValidos) {
                        return in_array($preco['periodicidade'], $periodosValidos, true);
                    }));
                }
                unset($opcao);
            }
            unset($configuracao);
            $servicos[] = array(
                'id' => 'whmcs-' . $product['pid'], 'origem' => 'whmcs',
                'nome' => catalogo_servicos_texto($product['name']),
                'categoria' => catalogo_servicos_texto($meta->categoria),
                'descricao' => catalogo_servicos_texto($product['description']),
                'unidade' => 'produto/plano',
                'taxavel' => (bool) $meta->tax,
                'precos' => $precos, 'configuracoes' => $configuracoes,
            );
        }
    }
    foreach (Capsule::table('mod_thx_catalogo_servicos')->where('ativo', 1)->orderBy('nome')->get() as $row) {
        if ($row->valor <= 0 && $row->implantacao <= 0) {
            continue;
        }
        $servicos[] = array(
            'id' => 'manual-' . $row->id, 'origem' => 'manual',
            'nome' => $row->nome, 'categoria' => $row->categoria, 'descricao' => $row->descricao,
            'unidade' => $row->unidade, 'precos' => array(array('periodicidade' => $row->periodicidade,
                'valor' => $row->valor === null ? null : (float) $row->valor,
                'implantacao' => $row->implantacao === null ? null : (float) $row->implantacao)),
            'atualizado_em' => $row->atualizado_em,
        );
    }
    return array(
        'versao' => 1, 'empresa' => 'Grupo THX', 'moeda' => 'BRL',
        'consultado_em' => gmdate('c'),
        'orientacao_comercial' => catalogo_servicos_orientacao(),
        'servicos' => $servicos,
    );
}
