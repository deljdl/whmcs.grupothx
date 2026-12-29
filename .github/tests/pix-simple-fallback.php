<?php
namespace WHMCS\Database {
    class Capsule {
        public static $charges = [];
        static function schema() {return new self;}
        static function table($t) {return new self($t);}
        function __construct(private string $t='') {}
        function hasTable($t) {return isset(self::$charges[$t]);}
        function where(...$a) {return $this;}
        function first() {return self::$charges[$this->t] ?? null;}
    }
}
namespace {
define('WHMCS', true);
foreach (['CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_FOLLOWLOCATION','CURLINFO_HTTP_CODE'] as $i=>$k) define($k,$i+1);
$GLOBALS['responses'] = [];
$GLOBALS['calls'] = 0;
function curl_init($url){$GLOBALS['calls']++;$GLOBALS['url']=$url;return new \stdClass;}
function curl_setopt_array($c,$opts){$GLOBALS['opts']=$opts;return true;}
function curl_exec($c){return $GLOBALS['body'];}
function curl_getinfo($c,$i){return $GLOBALS['http'];}
function curl_close($c){}
require __DIR__.'/../../includes/thx_payment.php';
function check($v,$m){if(!$v)throw new \RuntimeException($m);echo "OK: $m\n";}
$invoice=['paymentmethod'=>'gofasgerencianetboleto','total'=>'9.99','duedate'=>'2026-12-30'];
$pix='000201'.str_repeat('1',35).'6304A1B2';
$GLOBALS['body']=$pix;$GLOBALS['http']=200;
$d=thx_payment_data(1234,$invoice);
check($d['pix']===$pix && $d['notify_receipt'] && !$d['boleto'],'Efí recusada: Pix simples sem allow_url_fopen');
check($GLOBALS['url']==='https://pix.grupothx.com/?valor=9.99&id=A1234&cc=true','valor e referencia preservados');
check($GLOBALS['opts'][CURLOPT_SSL_VERIFYPEER]===true && $GLOBALS['opts'][CURLOPT_SSL_VERIFYHOST]===2 && $GLOBALS['opts'][CURLOPT_FOLLOWLOCATION]===false,'TLS preservado');
$invoice['paymentmethod']='asaas';
$d=thx_payment_data(1234,$invoice);
check($d['pix']===$pix && $d['notify_receipt'],'Asaas sem cobranca: Pix simples');
\WHMCS\Database\Capsule::$charges['asaas_cobrancas']=(object)['pix_payload'=>'gateway-pix','identification_field'=>str_repeat('1',47),'bank_slip_url'=>'https://example.com/boleto'];
$n=$GLOBALS['calls']; $d=thx_payment_data(1234,$invoice);
check($d['pix']==='gateway-pix' && !$d['notify_receipt'] && $n===$GLOBALS['calls'],'cobranca Asaas preservada, sem fallback');
\WHMCS\Database\Capsule::$charges=[];
foreach ([[500,$pix],[200,'<html>erro</html>'],[200,false],[200,''],[301,$pix]] as [$http,$body]) {
    $GLOBALS['body']=$body;$GLOBALS['http']=$http;
    $d=thx_payment_data(1234,$invoice);
    check($d['pix']==='' && !$d['notify_receipt'],'falha HTTP/resposta rejeitada');
}
}
