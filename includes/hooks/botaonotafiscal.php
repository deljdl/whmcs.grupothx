<?php

use WHMCS\Database\Capsule;

// Usa o index.php existente do admin, que já recebe POST dos widgets do WHMCS.
$thxNfseAdminRequest = static function ($vars) {
    if (!isset($_GET['thx_nfse_api'])) return;
    $page = pathinfo((string)($vars['filename'] ?? ''),PATHINFO_FILENAME);
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($page !== 'index' && $script !== 'index.php') return;
    require_once dirname(__DIR__,2).'/tarifasTHX.php';
    // A chamada AJAX abre no index.php; a sessão e o token nativos valem
    // também fora da tela da fatura, sem depender das permissões do template.
    ThxNfseHomologacao::respond([]);
};
add_hook('AdminAreaPage',1,$thxNfseAdminRequest);
add_hook('AdminAreaHeaderOutput',0,$thxNfseAdminRequest);

add_hook('AdminAreaHeaderOutput', 1, function($vars)
{

    if (!empty($_GET['verificar_nota'])) {
        $idFaturaParaEnvio = $_GET['verificar_nota'];
        $arquivoName = md5(NOTAS_TOKEN . $idFaturaParaEnvio) . '.pdf';
        $pathSavedPdfNota = ROOT_WHMCS . '/thx/notasfiscais/' . $arquivoName;

        header('Content-Type: application/json');
        echo json_encode(['existe' => file_exists($pathSavedPdfNota)]);
        exit;
    }




    $debugMail = '';
    $pathSavedPdfNota = false;
    if ($vars['filename'] == 'invoices' || $vars['filename'] == 'clientsinvoices' || (isset($vars['pageicon']) && $vars['pageicon'] == 'invoices') || preg_match('~/billing/invoice/[0-9]+/?~', $_SERVER['REQUEST_URI'] ?? ''))
    {
        ## chamada segura cli e http do tarifasTHX
        require_once(dirname(dirname(__DIR__)) . '/tarifasTHX.php');

        function urlAtual()
        {
            {
                $protocolo =  isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off' ? "https://" : 'http://';
                $retorno = $protocolo.$_SERVER['HTTP_HOST'].$_SERVER['REQUEST_URI'];
                return $retorno;
            }
        }

        if(! empty($_GET['checarnota']))
        {
            header('Cache-Control: no-store');
            $idFaturaParaEnvio = $_GET['checarnota'];
            $arquivoName = md5(NOTAS_TOKEN.$idFaturaParaEnvio).'.pdf';
            $pathSavedPdfNota = ROOT_WHMCS.'/thx/notasfiscais/'.$arquivoName;

            if (!empty($_GET['reenviar']) && file_exists($pathSavedPdfNota)) {
                // Reenvia o PDF já salvo, sem exigir novo upload.
            }

            $blocoGerarNota = '
            <div class="col-md-12" style="margin-bottom:15px;">
                <div style="padding:15px;border:1px solid #ddd;border-radius:8px;background:#f8f9fa;">

                    <h4 style="margin-top:0;">
                        <i class="fas fa-sync-alt text-warning"></i>
                        Gerar nota fiscal
                    </h4>

                    <p style="margin-bottom:15px;">
                        Gere ou regenere a nota fiscal desta fatura.
                    </p>

                    '.botaoNFSE($_GET['checarnota']).'<br /><br />

                </div>
            </div>'.ThxNfseHomologacao::panel($vars,(int)$idFaturaParaEnvio);

            if (is_file($pathSavedPdfNota) && ThxNfseHomologacao::legacyTestPdf((int)$idFaturaParaEnvio))
            {
                // Um PDF de homologação usa o nome legado, mas nunca deve ser reenviado para o cliente.
                die('<div class="row"><div class="col-md-12"><p class="alert alert-success">PDF de homologação disponível. Nenhum envio ao cliente foi feito.</p></div>'.$blocoGerarNota.'</div>');
            }

            if(file_exists($pathSavedPdfNota))
            {
                if (empty($_GET['reenviar']))
                {
                die('
                <div class="row" style="margin-top:15px;">

                    <div class="col-md-6" style="margin-bottom:15px;">
                        <div style="padding:15px;border:1px solid #ddd;border-radius:8px;background:#f8f9fa;">

                            <h4 style="margin-top:0;">
                                <i class="fas fa-check-circle text-success"></i>
                                Nota já enviada
                            </h4>

                            <p style="margin-bottom:15px;">
                                A nota <strong>#'.$_GET['checarnota'].'</strong> já foi enviada.
                            </p>

                            <a class="btn btn-primary" href="'.urlAtual().'&reenviar=true">
                                <i class="fas fa-file-invoice" style="margin-right:5px;"></i>
                                Reenviar a mesma nota
                            </a>

                        </div>
                    </div>

                    <div class="col-md-6" style="margin-bottom:15px;">
                        <div style="padding:15px;border:1px solid #ddd;border-radius:8px;background:#f8f9fa;">

                            <h4 style="margin-top:0;">
                                <i class="fas fa-file-pdf text-success"></i>
                                Nota enviada
                            </h4>

                            <p style="margin-bottom:15px;">
                                Visualizar a nota fiscal já enviada.
                            </p>

                            <a class="btn btn-success" target="_blank" href="'.rtrim(HTTP_WHMCS, '/').'/thx/notasfiscais/'.$arquivoName.'">
                                <i class="fas fa-file-invoice" style="margin-right:5px;"></i>
                                Abrir Nota Enviada
                            </a>

                        </div>
                    </div>

                    '.$blocoGerarNota.'

                </div>');
                }
            }
            else
            {
                die('
                <div class="row" style="margin-top:15px;">

                    <div class="col-md-6" style="margin-bottom:15px;">
                        <div style="padding:15px;border:1px solid #ddd;border-radius:8px;background:#f8f9fa;">

                            <h4 style="margin-top:0;">
                                <i class="fas fa-exclamation-circle text-danger"></i>
                                Nota ainda não enviada
                            </h4>

                            <p style="margin-bottom:0;">
                                A nota <strong>#'.$_GET['checarnota'].'</strong> ainda <strong>não</strong> foi enviada.
                            </p>

                        </div>
                    </div>

                    '.$blocoGerarNota.'

                </div>');
            }

        }



        if(!empty($_FILES['notafiscal']))
        {
            $idFaturaParaEnvio = $_POST['iddafatura'];
            $arquivoName = md5(NOTAS_TOKEN.$idFaturaParaEnvio).'.pdf';
            $pathSavedPdfNota = ROOT_WHMCS.'/thx/notasfiscais/'.$arquivoName;
            if (!is_dir(dirname($pathSavedPdfNota))) {
                mkdir(dirname($pathSavedPdfNota), 0755, true);
            }
            $uploadOk = move_uploaded_file($_FILES['notafiscal']['tmp_name'], $pathSavedPdfNota);

            if (!$uploadOk || !file_exists($pathSavedPdfNota)) {
                die(
                    'Falha ao salvar a nota fiscal.<br>' .
                    'ROOT_WHMCS: ' . ROOT_WHMCS . '<br>' .
                    'Caminho destino: ' . $pathSavedPdfNota . '<br>' .
                    'Pasta existe: ' . (is_dir(dirname($pathSavedPdfNota)) ? 'sim' : 'não') . '<br>' .
                    'Pasta gravável: ' . (is_writable(dirname($pathSavedPdfNota)) ? 'sim' : 'não') . '<br>' .
                    'Erro do upload: ' . ($_FILES['notafiscal']['error'] ?? 'desconhecido')
                );
            }

            error_log('[botaonotafiscal] Nota salva em: ' . $pathSavedPdfNota);
        }

        $linkNota = getUrlCurta(rtrim(HTTP_WHMCS, "/")."/thx/notasfiscais/{$arquivoName}");


        if($pathSavedPdfNota)
        {

            $dadosCliente = Capsule::select("SELECT * FROM tblinvoices
                                                INNER JOIN tblclients ON tblinvoices.userid = tblclients.id
                                                        WHERE tblinvoices.id =  {$idFaturaParaEnvio}");

            $dadosContato = Capsule::select("SELECT * FROM tblcustomfieldsvalues WHERE relid =  {$dadosCliente[0]->userid} AND fieldid IN(2, 1) ORDER BY fieldid");




            $whatsapp = isset($dadosContato[0]->value) && $dadosContato[0]->value != 'on' ? $dadosContato[1]->value : false;


            $contatosCliente = Capsule::select("SELECT * FROM tblcontacts WHERE userid =  {$dadosCliente[0]->userid}");

            $msgWhats = "
            Olá *{$dadosCliente[0]->firstname}* 👋,

Sua *Nota Fiscal* referente aos serviços da fatura *#{$idFaturaParaEnvio}*
no valor de *R$ {$dadosCliente[0]->total}* já foi emitida e enviada aqui e *em seu email*.

*Você também pode baixar sua nota fiscal clicando no link abaixo:*
{$linkNota}";

            if($whatsapp)
            {
                if(DEBUG_NOTAS)
                {
                    enviaWhatsApp(WHATSAPP_ADMIN_JARDEL , $msgWhats);
                    $debugMail.= "<br />Whatsapp de teste enviado para: {$whatsapp} {$dadosCliente[0]->firstname}";
                }
                else
                {
                    enviaWhatsApp($whatsapp , $msgWhats);
                    $debugMail.= "<br />Whatsapp enviado para: {$whatsapp} {$dadosCliente[0]->firstname}";
                }
            }

            if(!DEBUG_NOTAS)
            {
                foreach($contatosCliente as $contato)
                {
                    if(!empty($contato->phonenumber))
                    {
                        $msgWhatsContato = str_replace(
                            "Olá *{$dadosCliente[0]->firstname}*",
                            "Olá *{$contato->firstname}*",
                            $msgWhats
                        );
                        enviaWhatsApp($contato->phonenumber, $msgWhatsContato);
                        $debugMail.= "<br />Whatsapp enviado para contato: {$contato->phonenumber} {$contato->firstname}";
                    }
                }
            }





            $invoiceItens = Capsule::select("SELECT * FROM tblinvoiceitems WHERE invoiceid =  {$idFaturaParaEnvio}");


            $itensdafatura = '
            <table style="color: #666; font-size: 14px; width: 100%;" border="0" cellspacing="0" cellpadding="5" align="center">
                <tbody>
                    <tr class="tabela">
                        <td style="background-color: #1a3c6a; color: #fff; padding-left: 15px;" height="23"><strong>Itens da Fatura</strong></td>
                    </tr>
                </tbody>
            </table>';

            foreach($invoiceItens as $item)
            {
                $itensdafatura.= '
                <table style="width: 100%; margin: 0;">
                    <tbody>
                    <tr>
                    <td style="text-align: left; padding: 3px; border: solid #CCC 1px;"><strong>'.$item->description.'</strong></td>
                    <td style="text-align: right; padding: 3px; border: solid #CCC 1px; width: 100px;"><strong>R$ '.$item->amount.'</strong></td>
                    </tr>
                    </tbody>
                </table>';
            }

            $itensdafatura.='
            <table style="width: 100%; margin: 0;">
                <tbody>
                    <tr>
                        <td style="text-align: right; padding: 3px; border: solid #CCC 1px;"><strong>Total</strong></td>
                        <td style="text-align: right; padding: 3px; border: solid #CCC 1px; width: 100px;"><strong> R$ '.$dadosCliente[0]->total.'</strong></td>
                    </tr>
                </tbody>
            </table>';


            $dadoscabecalho = Capsule::select("SELECT value FROM tblconfiguration WHERE setting IN('EmailGlobalHeader', 'EmailGlobalFooter') ORDER BY setting");
            $html = html_entity_decode($dadoscabecalho[1]->value);
            $html.='
            <table style="font-size: 14px; color: #666; width: 100%;" border="0" cellspacing="0" cellpadding="0">
                <tbody>
                    <tr>
                    <td width="100%">
                    <h3 id="grupothx_emails_titulo" class="grupothx_emails_titulo">Olá, '.$dadosCliente[0]->firstname.' :)</h3>
                    <p>Segue anexo a <strong>Nota Fiscal</strong> referente aos serviços da fatura <strong>#'.$idFaturaParaEnvio.'</strong>.</p>
                    <p>Você também pode baixar sua nota fiscal <strong><a target="_blank" href="'.$linkNota.'">clicando aqui</a>.</strong></p>
                    '.$itensdafatura.'
                    </td>
                    </tr>
                </tbody>
            </table>';



            $html.= html_entity_decode($dadoscabecalho[0]->value);




            $msg = '';
            $msg = '<div class="successbox"><strong><span class="title">Nota enviada com sucesso</span></strong><br>A nota fiscal foi enviada para o cliente</div>';
            $email = new \PHPMailer\PHPMailer\PHPMailer();
            $email->WordWrap = 50;               // set word wrap
            $email->Priority = 1;
            $email->IsHTML(true);
            $email->From      = 'financeiro@grupothx.com.br';
            $email->FromName  = 'Grupo THX';
            $email->Subject   = 'Grupo THX - Nota Fiscal da Fatura '.$idFaturaParaEnvio;
            $email->Body      = utf8_decode($html);

            if(DEBUG_NOTAS)
            {
                $emailRand = 'deljdl+'.rand(1,1000).'@gmail.com';
                $email->AddAddress($emailRand, $dadosCliente[0]->firstname);
                $debugMail.= "<br />Email enviado para CLIENTE: {$dadosCliente[0]->email} {$dadosCliente[0]->firstname}";
            }
            else
            {
                $email->AddAddress( $dadosCliente[0]->email, $dadosCliente[0]->firstname);
                $debugMail.= "<br />Email  enviado para CLIENTE: : {$dadosCliente[0]->email} {$dadosCliente[0]->firstname}";
            }

            $email->AddBcc( 'deljdl@gmail.com', $dadosCliente[0]->firstname);


            foreach($contatosCliente as $contato)
            {

                if(DEBUG_NOTAS)
                {
                    $emailRand = 'deljdl+'.rand(1,1000).'@gmail.com';
                    $email->AddBcc($emailRand, 'CONTATO: '.$contato->firstname);
                    $debugMail.= "<br />Email enviado para CONTATO: {$contato->email} {$contato->firstname}";
                }
                else
                {
                    $emailRand = 'deljdl+'.rand(1,1000).'@gmail.com';
                    $email->AddBcc($contato->email,$contato->firstname);
                    $debugMail.= "<br />Email enviado para CONTATO: {$contato->email} {$contato->firstname}";
                }

            }
            $email->AddAttachment( $pathSavedPdfNota , 'Grupo THX - Nota Fiscal da Fatura '.$idFaturaParaEnvio.'.pdf' );

            $emailEnviado = $email->Send();
            error_log('[botaonotafiscal] Anexo: ' . $pathSavedPdfNota . ' | existe: ' . (file_exists($pathSavedPdfNota) ? 'sim' : 'não') . ' | envio email: ' . ($emailEnviado ? 'sucesso' : 'falhou: ' . $email->ErrorInfo));

            alexa('Nota Fiscal da fatura '.$idFaturaParaEnvio.' enviada para '.$dadosCliente[0]->firstname);

            if(DEBUG_NOTAS)
            {
                enviaLogTHXJdl($debugMail);
            }

            die("<script>top.location='".HTTP_WHMCS_ADMIN."/clientsinvoices.php?userid={$dadosCliente[0]->userid}&notaEnviada={$idFaturaParaEnvio}'</script>");
        }

        $notaEnviada = !empty($_GET['notaEnviada']) ? $_GET['notaEnviada'] : 0;
        $output .= <<<HTML
                    <div class="modal whmcs-modal fade" id="modalNotas" role="dialog">
                        <div class="modal-dialog">
                            <div class="modal-content panel panel-primary">
                                <div class="modal-header panel-heading">
                                <button type="button" class="close" data-dismiss="modal" style="color: #FFFFFF;">&times;</button>
                                <h4 class="modal-title">Envio de Nota Fiscal para Fatura <span id="faturaselecionada"></span></h4>
                                </div>
                                <div class="modal-body panel-body">
                                    <form id="sendnotafiscal" action="">

                                        <div class="row" style="margin-top:15px;">

                                            <div class="col-md-12">
                                                <div style="padding:15px;border:1px solid #ddd;border-radius:8px;background:#f8f9fa;">

                                                    <h4 style="margin-top:0;">
                                                        <i class="fas fa-file-upload text-primary"></i>
                                                        Enviar nova nota fiscal
                                                    </h4>

                                                    <p style="margin-bottom:15px;">
                                                        Selecione o PDF da nota fiscal para envio manual.
                                                    </p>

                                                    <div class="form-group" style="margin-bottom:15px;">
                                                        <label style="font-weight:600;display:block;margin-bottom:8px;">
                                                            Procurar PDF da Nota Fiscal:
                                                        </label>

                                                        <input
                                                            type="file"
                                                            name="notafiscal"
                                                            required
                                                            class="form-control"
                                                        >
                                                    </div>

                                                    <button class="btn btn-primary" type="submit" style="width: 100%;">
                                                        <i class="fas fa-paper-plane" style="margin-right:5px;"></i>
                                                        Enviar Nova Nota Fiscal
                                                    </button>

                                                    <input
                                                        type="hidden"
                                                        name="iddafatura"
                                                        id="iddafatura"
                                                        value=""
                                                        required
                                                    >

                                                </div>
                                            </div>

                                        </div>

                                    </form>

                                    <div class="row" style="margin-top: 10px; padding:5px 20px" id="notajaenviada"></div>
                                </div>
                                <div class="modal-footer panel-footer">
                                <button type="button" class="btn btn-default" data-dismiss="modal">Fechar</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <script type="text/javascript">
                        function currentInvoiceId()
                        {
                            let match = window.location.pathname.match(/\\/invoice\\/(\\d+)/);
                            return match ? match[1] : new URLSearchParams(window.location.search).get('id');
                        }

                        function atualizarStatusNota(botao, id)
                        {
                            let url = new URL(window.location.href);
                            url.searchParams.set('verificar_nota', id);
                            $.getJSON(url.toString(), function(response) {
                                if (response.existe) {
                                    botao.removeClass('btn-default').addClass('btn-success');
                                }
                            });
                        }

                        function openModalNota(id, botao)
                        {
                            if (botao.data('loading')) return;
                            botao.data('loading', true);

                            $("#faturaselecionada").text(id);
                            $('#sendnotafiscal').hide();
                            $('#notajaenviada').html('<div class="text-center" style="padding:30px;"><i class="fas fa-spinner fa-spin fa-2x"></i><p>Carregando nota fiscal...</p></div>');
                            $('#modalNotas').modal('show');

                            let url = new URL(window.location.href);
                            url.searchParams.set('checarnota', id);

                            $.ajax({url:url.toString(),cache:false}).done(function(data) {
                                $('#notajaenviada').html(data);

                                document.getElementById("sendnotafiscal").setAttribute("method", "POST");
                                document.getElementById("sendnotafiscal").setAttribute("enctype", "multipart/form-data");
                                document.getElementById("sendnotafiscal").setAttribute("action", window.location.href);

                                $("#iddafatura").val(id);
                                $('#sendnotafiscal').show();
                            }).fail(function() {
                                $('#notajaenviada').html('<div class="alert alert-danger">Não foi possível carregar a nota fiscal.</div>');
                            }).always(function() {
                                botao.removeData('loading');
                            });
                        }

                        function mensagemNfse(action, data, statusAnterior) {
                            const raw = String(data.message || '').trim();
                            let detalhe = raw.replace(/^HTTP [1-5][0-9]{2}:\s*/, '')
                                .replace(/^(?:API:|Situação fiscal:)\s*[a-z_]+\.\s*/i, '');
                            const erro = action === 'cancelar' ? 'Erro ao cancelar a nota fiscal.' : 'Erro ao emitir a nota fiscal.';
                            let mensagem;
                            if (data.status === 'autorizada' && action === 'emitir') {
                                const jaEmitida = statusAnterior === 'autorizada' || /^Nota já autorizada\./i.test(raw);
                                mensagem = jaEmitida ? 'A nota fiscal já está emitida. Nenhuma nota nova foi gerada.' : 'Nota fiscal emitida com sucesso.';
                                detalhe = detalhe.replace(/^Nota já autorizada\. Nenhuma nova emissão foi feita\.\s*/i,'');
                            } else if (data.status === 'cancelada') {
                                mensagem = action === 'cancelar' ? 'Nota fiscal cancelada com sucesso.' : 'A nota fiscal está cancelada.';
                            } else if (data.status === 'cancelamento_pendente') {
                                mensagem = 'Cancelamento aguardando confirmação.';
                            } else if (['reservada','pendente','enviando'].includes(data.status)) {
                                mensagem = 'Emissão aguardando confirmação.';
                            } else if (data.status === 'indeterminado') {
                                mensagem = action === 'cancelar' ? 'Não foi possível confirmar o cancelamento.' : 'Não foi possível confirmar a emissão.';
                            } else {
                                mensagem = erro;
                            }
                            const fatura = /^fatura-(\d+)(?:-R\d+)?$/.exec(String(data.reference || ''));
                            if (fatura) mensagem += ' Fatura nº ' + fatura[1] + '.';
                            return mensagem + (detalhe ? ' ' + detalhe : '');
                        }

                        $(document).on('click', '.thx-nfse-action', function() {
                            const panel = $(this).closest('.thx-nfse-homolog');
                            const clicked = $(this);
                            const caption = clicked.text();
                            const action = clicked.attr('data-op');
                            const status = panel.attr('data-status');
                            const ref = panel.attr('data-reference');
                            const environment = panel.attr('data-environment');
                            const production = environment === 'producao';
                            const reissue = action === 'emitir' && status === 'cancelada';
                            if (production && !window.confirm(action === 'emitir' ? 'Confirmar a emissão desta nota fiscal com validade fiscal?' : 'Confirmar o cancelamento desta nota fiscal?')) return;
                            if (!production && reissue && !window.confirm('Solicitar reemissão em homologação após o cancelamento de ' + ref + '?')) return;
                            if (!production && action === 'cancelar' && status === 'autorizada' && !window.confirm('Cancelar a nota de homologação ' + ref + '?')) return;
                            const result = panel.find('.thx-nfse-result');
                            const controls = panel.find('.thx-nfse-action');
                            controls.prop('disabled',true);
                            panel.attr('aria-busy','true');
                            clicked.empty()
                                .append('<i class="fas fa-spinner fa-spin" aria-hidden="true"></i>')
                                .append(document.createTextNode(' Aguarde…'));
                            result.text(action === 'cancelar' ? 'Solicitando o cancelamento…' : 'Processando a nota fiscal…');
                            const url = new URL(panel.attr('data-endpoint'),window.location.origin);
                            url.searchParams.set('thx_nfse_api',action);
                            $.ajax({
                                url:url.toString(),type:'POST',dataType:'json',
                                data:{invoice_id:panel.attr('data-invoice'),token:panel.attr('data-csrf'),
                                      reference:ref,reissue:reissue?'1':'0',ambiente:environment,confirmar_producao:production?'1':'0',
                                      motivo:panel.find('.thx-nfse-reason').val(),justificativa:panel.find('.thx-nfse-text').val()}
                            }).done(function(data) {
                                panel.attr('data-status',data.status).attr('data-reference',data.reference);
                                result.text(mensagemNfse(action, data, status));
                                if (typeof data.legacy === 'boolean') {
                                    $('.abrir-modal-nota').filter(function() {
                                        return $(this).attr('data-id') === panel.attr('data-invoice');
                                    }).toggleClass('btn-success',data.legacy).toggleClass('btn-default',!data.legacy);
                                }
                                const pdfUrl = new URL(url);
                                pdfUrl.searchParams.set('thx_nfse_api','pdf');
                                pdfUrl.searchParams.set('invoice_id',panel.attr('data-invoice'));
                                pdfUrl.searchParams.set('ambiente',environment);
                                panel.find('.thx-nfse-pdf').attr('href',pdfUrl.toString()).prop('hidden',!data.pdf);
                            }).fail(function(xhr,reason) {
                                const code = xhr.status ? 'HTTP ' + xhr.status : 'sem resposta HTTP';
                                const detail = reason === 'parsererror' ? 'O painel devolveu uma resposta que não era JSON.'
                                    : reason === 'timeout' ? 'O painel demorou demais para responder.'
                                    : 'O painel não confirmou o resultado da operação.';
                                const erro = action === 'cancelar' ? 'Erro ao cancelar a nota fiscal.' : 'Erro ao emitir a nota fiscal.';
                                const detalhe = xhr.responseJSON?.message || detail + ' (' + code + ')';
                                result.text(erro + ' ' + detalhe);
                            }).always(function() {
                                clicked.text(caption);
                                panel.removeAttr('aria-busy');
                                controls.prop('disabled',false);
                                const state = panel.attr('data-status');
                                panel.find('[data-op="cancelar"]').prop('disabled',!['autorizada','cancelada','cancelamento_pendente'].includes(state));
                            });
                        });

                        $(document).ready(function() {
                            let paginaFatura = /\\/billing\\/invoice\\/\\d+/.test(window.location.pathname)
                                || new URLSearchParams(window.location.search).get('action') === 'edit';

                            if (paginaFatura && currentInvoiceId()) {
                                let idfatura = currentInvoiceId();
                                let botao = $('<a class="btn btn-default abrir-modal-nota" data-id="' + idfatura + '" title="Gerar Nota Fiscal" style="cursor:pointer;margin-right:5px;"><i class="fas fa-file-invoice"></i> Gerar Nota Fiscal</a>');
                                let area = $('#btnShowAttemptCaptureDialog');
                                if (!area.length) area = $('a[href="#tab1"]').first().closest('ul');
                                if (!area.length) area = $('#tab1');
                                if (area.length) {
                                    area.before(botao);
                                    atualizarStatusNota(botao, idfatura);
                                }
                            } else if (!document.getElementById("tab1")) {
                                $('.datatable tbody tr').each(function() {
                                    let idfatura = $(this).find('input[name="selectedinvoices[]"]').val();
                                    if (!idfatura) return;

                                    let button = $(this).children('td').last();
                                    button.css('white-space', 'nowrap');

                                    let botao = $('<a class="btn btn-default btn-xs abrir-modal-nota hook-thx-buttons" data-id="' + idfatura + '" title="Enviar Nota" style="cursor:pointer;margin:2px;padding:2px 5px;"><i class="fas fa-file-invoice"></i></a>');

                                    let grupoBotoes = button.find('.btn-group').first();
                                    if (grupoBotoes.length) {
                                        grupoBotoes.append(botao);
                                    } else {
                                        button.append(botao);
                                    }

                                    atualizarStatusNota(botao, idfatura);
                                });
                            }

                            $(document).on('click', '.abrir-modal-nota', function(e) {
                                e.preventDefault();
                                openModalNota($(this).data('id'), $(this));
                            });
                        });



                    </script>
HTML;

        return $output;
    }
});