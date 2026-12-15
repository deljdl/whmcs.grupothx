<?php


//Laravel DataBase
use WHMCS\Database\Capsule;

//Bloqueia o acesso direto ao arquivo
if (!defined("WHMCS")){
	die("Acesso restrito!");
}


require_once ROOT_WHMCS . '/tarifasTHX.php';

/**
 * Primeira etapa: automatiza somente a emissão de teste.
 * Retorna false para preservar o aviso antigo fora da homologação.
 */
function thxEmitirNfseAntesDoEmail(int $invoiceId): bool
{
    try {
        $state = ThxNfseHomologacao::environment();
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Falha ao identificar o ambiente da API.');
        return false;
    }

    if (($state['ambiente'] ?? '') !== 'homologacao') {
        return false;
    }

    try {
        if (!$state['pronto']) {
            throw new \DomainException('Ambiente de homologação indisponível.');
        }
        ThxNfseHomologacao::setEnvironment('homologacao');
        $invoice = ThxNfseHomologacao::invoice($invoiceId);
        $dir = ThxNfseHomologacao::directory(true);
        // Sem reemissão e sem publicar o PDF de teste no caminho lido pela cobrança.
        $result = ThxNfseHomologacao::operate($invoice, $dir, 'emitir', [], true);

        if ($result['status'] !== 'autorizada') {
            error_log('[THX NFS-e] Fatura '.$invoiceId.' em homologação: '.$result['status'].'.');
            return true;
        }
        if (empty($result['pdf'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.' autorizada em homologação, mas sem PDF.');
        }
        if (empty($result['new_authorization'])) {
            return true;
        }

        $email = new \PHPMailer\PHPMailer\PHPMailer();
        $email->From = 'financeiro@grupothx.com.br';
        $email->FromName = 'Grupo THX';
        $email->CharSet = 'UTF-8';
        $email->Subject = '[Homologação] Nota fiscal emitida com sucesso - fatura '.$invoiceId;
        $email->Body = 'Nota fiscal emitida com sucesso em homologação para a fatura nº '.$invoiceId.'.'
            .(!empty($result['pdf']) ? ' O PDF está disponível no painel do WHMCS.' : ' O PDF ainda não está disponível.');
        $email->AddAddress('deljdl@gmail.com', 'Admin');
        if (!$email->Send()) {
            error_log('[THX NFS-e] Não foi possível avisar o administrador sobre a fatura '.$invoiceId.'.');
        }
    } catch (\DomainException $e) {
        // Use apenas o motivo conhecido, sem os dados do tomador nem o conteúdo da API.
        error_log('[THX NFS-e] Homologação: operação não concluída para a fatura '.$invoiceId.'. Confira a nota no painel.');
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Fatura '.$invoiceId.': '.get_class($e).' em '.basename($e->getFile()).':'.$e->getLine().'.');
    }
    return true;
}

add_hook('InvoiceCreationPreEmail', 1, function($vars) {

    logModuleCall(
			'/includes/hooks/aviso_envio_nota_fiscal.php',
			__FUNCTION__,
			$vars,
			'',
			$vars
		);

		if(
			empty(
				$vars['invoiceid']
			)
		){
			return;
		}

		$invoice =
			localAPI(
				'GetInvoice',
				array(
					'invoiceid' =>
						$vars['invoiceid']
				),
				false
			);

		logModuleCall(
			'/includes/hooks/aviso_envio_nota_fiscal.php',
			__FUNCTION__,
			$invoice,
			'',
			$invoice
		);

		if(
			empty(
				$invoice['userid']
			)
		){
			return;
		}

		$dadosCliente =
			localAPI(
				'GetClientsDetails',
				array(
					'clientid' =>
						$invoice['userid']
				),
				false
			);

		logModuleCall(
			'/includes/hooks/aviso_envio_nota_fiscal.php',
			__FUNCTION__,
			$dadosCliente,
			'',
			$dadosCliente
		);

		if(
			empty(
				$dadosCliente['customfields7']
			)
			||
			$dadosCliente['customfields7']
				!= 'on'
		){
			return;
		}

        $invoiceId = filter_var($vars['invoiceid'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$invoiceId || thxEmitirNfseAntesDoEmail($invoiceId)) {
            return;
        }

        $invoiceItens = Capsule::select('SELECT * FROM tblinvoiceitems WHERE invoiceid = ?', [$invoiceId]);

        logModuleCall('/includes/hooks/aviso_envio_nota_fiscal.php', __FUNCTION__, $invoiceItens, '', $invoiceItens);

        $linkFatura = getUrlCurta('https://grupothx.com/viewinvoice?i='.base64_encode($vars['invoiceid']));

        $dataFormatoBrasileiro = date('d/m/Y', strtotime($invoice['duedate']));

        $comandoNFSE =
        geraComandoNFSE(
            $vars['invoiceid'],
            $invoice,
            $dadosCliente,
            $invoiceItens
        );


        $html = '
        <h3>Enviar a nota fiscal</h3>
        <strong>Link para gerar:</strong> <a target="_blank" href="https://www.nfse.gov.br/EmissorNacional/DPS/Pessoas">Gerar Nota Fiscal</a>
        <br />
        <strong>Regime de Apuração dos Tributos no Simples Nacional:</strong> Regime de apuração dos tributos federais e municipal pelo Simples Nacional
        <br />
        <strong>Serviços Prestados: </strong> 1.0701.07.01 - Suporte técnico em informática, inclusive instalação, configuração e manutenção de programas de computação e bancos de dados.
        <br />
        <strong>Aliquota: </strong> 4
        <hr />
        <h3>Tomador do Serviço</h3>
        <strong>Cliente:</strong> '.$dadosCliente['firstname'].'
        <br />
        <strong>Empresa:</strong> '.$dadosCliente['companyname'].'
        <br />
        <strong>CPF/CNPJ:</strong> '.$dadosCliente['customfields3'].'
        <br />
        <strong>Telefone:</strong> '.$dadosCliente['phonenumber'].'
        <br />
        <strong>Email:</strong> '.$dadosCliente['email'].'
        <br />
        <h3>Endereço:</h3>
        <strong>CEP:</strong> '.$dadosCliente['postcode'].'
        <br />
        <strong>Endereço:</strong> '.$dadosCliente['address1'].'
        <br />
        <strong>Bairro:</strong> '.$dadosCliente['address2'].'
        <br />
        <strong>Estado:</strong> '.$dadosCliente['state'].'
        <br />
        <strong>Cidade:</strong> '.$dadosCliente['city'].'
        <br />
        <h4>O serviço prestado é um caso de: imunidade, exportação de serviço ou não incidência do ISSQN? Não</h4>

        <strong>Vencimento:</strong> '.$dataFormatoBrasileiro.'
        <br />
        <strong>Link de visualização da fatura:</strong> <a target="_blank" href="'.$linkFatura.'">'.$linkFatura.'</a>
        <hr /><br />
        <strong>Itens da Cobrança '.$vars['invoiceid'].'</strong><br />';

        foreach($invoiceItens as $item)
        {
            $html.= $item->description.': R$ '.$item->amount.'<br />';
        }

        $html.='<br /><strong>Total:</strong> R$ '.$invoice['total'].'<br /><hr /><br />';


$html .= '
<hr />
<h3>Automação NFS-e</h3>

<p>
Copie e cole no console:
</p>

<div style="
background:#f5f5f5;
border:1px solid #ddd;
padding:10px;
font-family:monospace;
font-size:12px;
word-break:break-all;
">
'.$comandoNFSE.'
</div>
';


        $email = new \PHPMailer\PHPMailer\PHPMailer();
        // $email = new PHPMailer(); // Remove this line as it's redundant
        $email->WordWrap = 50;               // set word wrap
        $email->Priority = 1;
        $email->IsHTML(true);
        $email->From      = 'financeiro@grupothx.com.br';
        $email->FromName  = 'Grupo THX';
        $email->Subject   = 'Enviar Nota Fiscal '.$dadosCliente['companyname'].' - '.$vars['invoiceid'];
        $email->Body      = $html;

        $email->AddAddress('deljdl@gmail.com', 'Admin');
        $envio = $email->Send();

        alexa('Enviar a nota fiscal para '.$dadosCliente['firstname'].', '.$dadosCliente['companyname']);
        criaTarefaKamban($html, $invoice['duedate'], 'NOTA FISCAL');
    
});