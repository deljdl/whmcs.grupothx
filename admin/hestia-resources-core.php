<?php
use WHMCS\Database\Capsule;

ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/../init.php';
require_once __DIR__.'/../tarifasTHX.php';
$admin=getLoggedAdmin();
if (!$admin || (int)($admin->roleid??0)!==1) {http_response_code(403);echo 'Acesso administrativo necessário.';exit;}
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$section=$_GET['section']??null;
if (!$id || !in_array($section,['ftp','database','package'],true) || !in_array($_SERVER['REQUEST_METHOD']??'', ['GET','POST'],true)) {
    http_response_code(400);echo 'Solicitação inválida.';exit;
}
if ($section==='ftp') {
    require_once __DIR__.'/../modules/servers/hestia/admin-ftp.php';
    thxHestiaAdminFtpPage($id,$admin);
} elseif ($section==='package') {
    require_once __DIR__.'/../modules/servers/hestia/admin-package.php';
    thxHestiaAdminPackagePage($id,$admin);
} else {
    require_once __DIR__.'/../modules/servers/hestia/admin-database.php';
    thxHestiaAdminDatabasePage($id,$admin);
}
