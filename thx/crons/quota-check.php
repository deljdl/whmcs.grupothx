<?php
require_once __DIR__ . '/quota-avisos-core.php';

function podeRepetirAvisoQuotaThx(int $nivel, int $nivelAnterior, int $diaAnterior, DateTimeImmutable $hoje): bool
{
   $intervalo = [1 => 7, 2 => 3, 3 => 1][$nivel];
   return $nivel > $nivelAnterior
      || $diaAnterior <= $hoje->modify("-$intervalo days")->getTimestamp();
}

function listaHospedagemsComQuotaNoLImite(string $controleDir)
{
   $ch = curl_init();
   curl_setopt($ch, CURLOPT_URL, HTTP_WHMCS . '/includes/api.php');
   curl_setopt($ch, CURLOPT_POST, 1);
   curl_setopt($ch, CURLOPT_POSTFIELDS,
      http_build_query(
         array(
               'action' => 'GetClientsProducts',
               'username' => 'deljdl',
               'password' => API_MD5_PASSWORD,
               'responsetype' => 'json',
         )
      )
   );
   curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
   $response = curl_exec($ch);
   curl_close($ch);

   $lista = json_decode($response);

   if (($lista->result ?? null) !== 'success') {
      throw new RuntimeException('Erro ao consultar as cotas no WHMCS.');
   }

   // O WHMCS pode devolver métricas antigas do cPanel ou uma lista paginada.
   // Acrescenta todos os serviços Hestia ativos sem criar um segundo cron.
   $servicos = [];
   foreach (($lista->products->product ?? []) as $res) {
      $servicos[(int) ($res->id ?? 0)] = $res;
   }
   foreach (thxQuotaAvisoHestiaAtivos() as $res) {
      $servicos[(int) $res->id] = $res;
   }
   $hoje = new DateTimeImmutable('today');
   foreach ($servicos as $res) {
      if (($res->status ?? null) !== 'Active') {
         continue;
      }
      $servico = (int) ($res->id ?? 0);
      $hestia = thxQuotaAvisoHestiaDados($servico);
      if ($hestia === []) {
         continue;
      }
      if ($hestia !== false) {
         $res = (object) array_replace((array) $res, $hestia);
      }
      $nivel = nivelAvisoQuotaThx($res->diskusage ?? null, $res->disklimit ?? null);
      $cliente = (int) ($res->clientid ?? 0);
      if (!$nivel || $servico <= 0 || $cliente <= 0) {
         continue;
      }

      $registro = $controleDir . '/quota-aviso-' . $servico . '.json';
      $anterior = [];
      if (is_file($registro)) {
         $dados = file_get_contents($registro);
         $anterior = $dados === false ? null : json_decode($dados, true);
         if (!is_array($anterior) || !isset($anterior['nivel'], $anterior['dia'])) {
            throw new RuntimeException('Não foi possível ler o controle de aviso de quota.');
         }
      }

      if (!podeRepetirAvisoQuotaThx($nivel, (int) ($anterior['nivel'] ?? 0), (int) ($anterior['dia'] ?? 0), $hoje)
          || !clienteAceitaReceberAvisosDeEspacoEmDisco($cliente)) {
         continue;
      }

      // Grave primeiro um arquivo temporário: não envie se o controle não for gravável.
      $temporario = $registro . '.tmp';
      if (file_put_contents($temporario, json_encode(['nivel' => $nivel, 'dia' => $hoje->getTimestamp()])) === false) {
         throw new RuntimeException('Não foi possível preparar o controle de aviso de quota.');
      }
      try {
         if (enviaAvisoDeEspacoEmDisco($res) && !rename($temporario, $registro)) {
            throw new RuntimeException('Aviso enviado, mas não foi possível confirmar o controle de quota.');
         }
      } finally {
         if (is_file($temporario)) {
            unlink($temporario);
         }
      }
   }
}

function clienteAceitaReceberAvisosDeEspacoEmDisco($clientid)
{
   $ch = curl_init();
   curl_setopt($ch, CURLOPT_URL, HTTP_WHMCS . '/includes/api.php');
   curl_setopt($ch, CURLOPT_POST, 1);
   curl_setopt($ch, CURLOPT_POSTFIELDS,
      http_build_query(
         array(
               'action' => 'GetClientsDetails',
               // See https://developers.whmcs.com/api/authentication
               'username' => 'deljdl',
               'password' => API_MD5_PASSWORD,
               'clientid' => $clientid,
               'stats' => true,
               'responsetype' => 'json',
         )
      )
   );
   curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
   $response = curl_exec($ch);
   curl_close($ch);

   $lista = json_decode($response);
   if (($lista->result ?? null) !== 'success') {
      error_log('[quota-check] Não foi possível consultar a preferência de aviso do cliente.');
      return false;
   }
   return ($lista->customfields[5]->value ?? null) !== 'on';

}


function enviaAvisoDeEspacoEmDisco($res): bool
{

   $service_id = $res->id;

   $ch = curl_init();
   curl_setopt($ch, CURLOPT_URL, HTTP_WHMCS . '/includes/api.php');
   curl_setopt($ch, CURLOPT_POST, 1);
   curl_setopt($ch, CURLOPT_POSTFIELDS,
      http_build_query(
         array(
               'action' => 'SendEmail',
               // See https://developers.whmcs.com/api/authentication
               'username' => 'deljdl',
               'password' => API_MD5_PASSWORD,
               'messagename' => 'Espaço em Disco Aviso',
               'id' => $service_id,
               'responsetype' => 'json',
         )
      )
   );
   curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
   $response = curl_exec($ch);
   curl_close($ch);

   $lista = json_decode($response);
   if (($lista->result ?? null) !== 'success') {
      error_log('[quota-check] Falha ao enviar aviso de quota para o serviço ' . (int) $service_id);
      return false;
   }
   return true;
}


listaHospedagemsComQuotaNoLImite($controleDirCronThx);
