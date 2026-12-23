<?php

use WHMCS\Database\Capsule;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, max-age=0');
header('Content-Type: application/json; charset=utf-8');

if (!in_array($_SERVER['REQUEST_METHOD'], array('GET', 'HEAD'), true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    echo '{"erro":"Método não permitido."}';
    exit;
}

ini_set('display_errors', '0');
ob_start();
try {
    require __DIR__ . '/init.php';
    $active = Capsule::table('tbladdonmodules')->where('module', 'catalogo_servicos')
        ->where('setting', 'publicar')->value('value');
    if ($active !== 'on' || !Capsule::schema()->hasTable('mod_thx_catalogo_servicos')) {
        http_response_code(404);
        $json = '{"erro":"Catálogo indisponível."}';
    } else {
        require_once __DIR__ . '/modules/addons/catalogo_servicos/catalogo_servicos.php';
        $json = json_encode(catalogo_servicos_dados(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Falha ao gerar JSON.');
        }
    }
} catch (Exception $e) {
    http_response_code(503);
    $json = '{"erro":"Catálogo temporariamente indisponível."}';
} catch (Throwable $e) {
    http_response_code(503);
    $json = '{"erro":"Catálogo temporariamente indisponível."}';
}
ob_end_clean();
header('X-Robots-Tag: noindex, nofollow', true);
header('Cache-Control: no-store, max-age=0', true);
header('Content-Type: application/json; charset=utf-8', true);
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    echo $json;
}
