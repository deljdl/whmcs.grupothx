<?php


//Laravel DataBase
use WHMCS\Database\Capsule;

//Bloqueia o acesso direto ao arquivo
if (!defined("WHMCS")){
	die("Acesso restrito!");
}


require_once ROOT_WHMCS . '/tarifasTHX.php';

/**
 * A marcação fiscal é a mesma do aviso antigo. Não depende do meio de pagamento.
 */
function thxClienteComNotaFiscal(array $invoice): ?array
{
    $clientId = (int)($invoice['userid'] ?? 0);
    if ($clientId < 1) return null;
    $client = localAPI('GetClientsDetails', ['clientid'=>$clientId], false);
    return ($client['customfields7'] ?? '') === 'on' ? $client : null;
}

function thxEstadoNfseDoEnvio(): array
{
    static $state = null;
    if ($state === null) {
        try {
            $state = ThxNfseHomologacao::environment();
        } catch (\Throwable $e) {
            $state = ['ambiente'=>'','pronto'=>false];
            error_log('[THX NFS-e] Não foi possível consultar o ambiente da API.');
        }
    }
    return $state;
}

/**
 * Chamado pelo e-mail Invoice Created, inclusive no reenvio. Não consulta nem
 * altera cobranças e não pede nova revisão fiscal.
 */
function thxNotaFiscalNoInvoiceCreated(int $invoiceId, array $invoice): ?array
{
    try {
        if ($invoiceId < 1 || !thxClienteComNotaFiscal($invoice)) return null;
        $state = thxEstadoNfseDoEnvio();
        // A liberação da emissão automática real ainda não faz parte do teste.
        if (($state['ambiente'] ?? '') !== 'homologacao' || empty($state['pronto'])) return null;

        ThxNfseHomologacao::setEnvironment('homologacao');
        $dir = ThxNfseHomologacao::directory(true);
        $fatura = ThxNfseHomologacao::invoice($invoiceId);
        // A referência é consultada antes de emitir; uma nota já autorizada
        // recupera só o PDF, se faltar. Não use reissue neste fluxo.
        $result = ThxNfseHomologacao::operate($fatura, $dir, 'emitir', [], true);
        if ($result['status'] !== 'autorizada' || empty($result['pdf'])) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': não há PDF autorizado para enviar ('.$result['status'].').');
            return null;
        }

        $pdf = ThxNfseHomologacao::pdfPath($dir, $result['reference'], 'autorizada');
        try {
            // Primeiro envio e reenvio usam o mesmo remetente, destinatários e
            // preferências do botão manual, sem gerar uma segunda nota.
            thxEnviarNotaFiscal($invoiceId, $pdf, true);
        } catch (\Throwable $e) {
            error_log('[THX NFS-e] Fatura '.$invoiceId.': envio fiscal incompleto ('.get_class($e).').');
        }

        // Em teste, entregue também junto à cobrança, sem criar uma URL pública
        // para o documento. Respeite o modo de envio de teste já existente.
        if (defined('DEBUG_NOTAS') && DEBUG_NOTAS) return null;
        $data = @file_get_contents($pdf, false, null, 0, 15*1024*1024+1);
        if (!is_string($data) || strlen($data) > 15*1024*1024 || strncmp($data,'%PDF-',5) !== 0) return null;
        return ['filename'=>'Teste - Grupo THX - Nota Fiscal da Fatura '.$invoiceId.'.pdf','data'=>$data];
    } catch (\Throwable $e) {
        error_log('[THX NFS-e] Fatura '.$invoiceId.' sem envio fiscal: '.get_class($e).' no Invoice Created.');
        return null;
    }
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

        $dadosCliente = thxClienteComNotaFiscal($invoice);
        if (!$dadosCliente) return;

        $invoiceId = filter_var($vars['invoiceid'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        // Na homologação, somente Invoice Created emite e envia a nota.
        // O aviso antigo em produção permanece até a virada ser aprovada.
        if (!$invoiceId || (thxEstadoNfseDoEnvio()['ambiente'] ?? '') === 'homologacao') return;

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