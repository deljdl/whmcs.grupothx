# NFS-e: integração manual de homologação

O modal existente de notas fiscais ganha duas ações de teste: **Emitir via API (Teste)** e **Cancelar via API (Teste)**. Não altera os botões legados, o cron ou a API. A API é chamada via HTTPS, sem token, pelo IP autorizado do WHMCS. O serviço NFS-e deve permanecer em homologação (produção bloqueada).

## Acesso

As ações aparecem no modal da fatura para quem está no painel administrativo autenticado. Não existe configuração de ID de administrador ou cliente. Selecione uma fatura de exemplo para os testes.

Usa cURL e mbstring. A tabela própria `mod_thx_nfse_homolog` e a pasta privada dos PDFs são preparadas apenas na primeira ação manual. O usuário do MySQL precisa poder criar a tabela, e o PHP precisa poder criar uma pasta privada no diretório pai da raiz web. Nenhuma tabela nativa é alterada. Proteja os backups dessa tabela: o JSON armazenado contém dados do tomador.

## Testar

1. Abra uma fatura em BRL, com valor positivo, do cliente de exemplo. Use uma fatura sem PDF do fluxo antigo; o módulo bloqueia a primeira emissão em faturas que já têm esse PDF.
2. Abra **Gerar Nota Fiscal** e clique em **Emitir via API (Teste)**. Confira a referência, a situação e o link de PDF. Clicar de novo consulta a mesma referência; se só o PDF falhou, recupera apenas o documento.
3. Preencha o motivo e a justificativa e clique em **Cancelar via API (Teste)**. Confira a situação e o PDF cancelado. Em caso de resposta inconclusiva, o mesmo botão retoma o pedido original.
4. Para testar reemissão, clique de novo em **Emitir via API (Teste)** e confirme a reemissão. A API deve confirmar o cancelamento anterior antes de usar a referência com sufixo `-R1`. O histórico anterior permanece na tabela.

O arquivo de teste é guardado em pasta privada e baixado pelo painel. Quando autorizado, o WHMCS também salva uma cópia em thx/notasfiscais/ com o mesmo nome calculado pelo fluxo atual (md5 com NOTAS_TOKEN e o ID da fatura), sem sobrescrever PDF existente. O indicador antigo enxerga essa cópia; o reenvio antigo não envia PDF de homologação a clientes. Nenhum e-mail ou WhatsApp é enviado automaticamente nesta etapa; o fluxo antigo de envio com anexo permanece inalterado. Não use a ação legada de envio com um PDF de teste de uma fatura real. Não apague a tabela nem os PDFs para contornar operações pendentes.
