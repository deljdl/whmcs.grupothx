# NFS-e: integração manual de homologação

O modal existente de notas fiscais ganha duas ações de teste: **Emitir via API (Teste)** e **Cancelar via API (Teste)**. Não altera os botões legados, o cron ou a API. A API é chamada via HTTPS, sem token, pelo IP autorizado do WHMCS. O serviço NFS-e deve permanecer em homologação (produção bloqueada).

## Habilitar no servidor

A integração vem desligada. Crie um diretório exclusivo fora da raiz web, gravável pelo usuário do PHP, com permissão 0700. Na configuração privada **já carregada pelo WHMCS**, adicione a constante abaixo, trocando os valores de exemplo pelos IDs do administrador e do cliente de teste e pelo diretório privado. Não faça commit da configuração. O administrador precisa ter acesso normal à fatura no painel.

```php
define('THX_NFSE_HOMOLOGACAO', [
    'admin_id' => 1,
    'client_id' => 123,
    'pdf_dir' => '/home/CONTA/nfse-homologacao',
]);
```

O módulo só aparece para esse administrador, nas faturas desse cliente. Usa cURL e mbstring. A tabela própria `mod_thx_nfse_homolog` será criada no primeiro clique em uma ação de teste; o usuário do MySQL precisa poder criá-la. Nenhuma tabela nativa é alterada. Proteja os backups dessa tabela: o JSON armazenado contém dados do tomador.

## Testar

1. Abra uma fatura em BRL, com valor positivo, do cliente de exemplo. Use uma fatura sem PDF do fluxo antigo; o módulo bloqueia a primeira emissão em faturas que já têm esse PDF.
2. Abra **Gerar Nota Fiscal** e clique em **Emitir via API (Teste)**. Confira a referência, a situação e o link de PDF. Clicar de novo consulta a mesma referência; se só o PDF falhou, recupera apenas o documento.
3. Preencha o motivo e a justificativa e clique em **Cancelar via API (Teste)**. Confira a situação e o PDF cancelado. Em caso de resposta inconclusiva, o mesmo botão retoma o pedido original.
4. Para testar reemissão, clique de novo em **Emitir via API (Teste)** e confirme a reemissão. A API deve confirmar o cancelamento anterior antes de usar a referência com sufixo `-R1`. O histórico anterior permanece na tabela.

Os PDFs de teste são separados dos documentos reais e baixados pelo próprio painel. Nenhum e-mail ou WhatsApp é enviado automaticamente nesta etapa; o fluxo antigo de envio com anexo permanece inalterado. Não use a ação legada de envio com um PDF de teste de uma fatura real. Para desligar os botões, remova a constante privada; não apague a tabela nem os PDFs para contornar operações pendentes.
