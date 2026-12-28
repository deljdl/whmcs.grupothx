<?php
use WHMCS\Database\Capsule;
add_hook('AdminAreaHeaderOutput',1,function($vars){
    if (($vars['filename']??'')!=='clientsservices' || !defined('ROOT_WHMCS')) return;
    require_once ROOT_WHMCS.'/tarifasTHX.php';
    $admin=getLoggedAdmin();
    if (!$admin || (int)($admin->roleid??0)!==1) return;
    $id=filter_var($_GET['id']??$_GET['productselect']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || !Capsule::table('tblhosting as h')->join('tblproducts as p','p.id','=','h.packageid')
        ->join('tblservers as s','s.id','=','h.server')->where('h.id',$id)->where('h.domainstatus','Active')
        ->where('p.servertype','hestia')->where('s.type','hestia')->exists()) return;
    return '
    <div class="modal fade" id="thxHestiaResourcesModal">
        <div class="modal-dialog modal-lg"><div class="modal-content">
            <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 id="thxHestiaResourcesTitle"></h4></div>
            <div class="modal-body" id="thxHestiaResourcesBody"></div>
        </div></div>
    </div>
    <script>
    $(function(){
        var modal=$("#thxHestiaResourcesModal"),body=$("#thxHestiaResourcesBody"),generation=0;
        $("#modcmdbtns").append(\'<button type="button" class="btn btn-default thx-hestia-resource" data-section="package" style="margin:3px;background:#337ab7;color:white" title="Gerenciar pacote Hestia"><i class="bx bxs-package"></i> Hestia</button>\');
        $("#modcmdbtns").append(\'<button type="button" class="btn btn-default thx-hestia-resource" data-section="ftp" style="margin:3px;background:#337ab7;color:white" title="Gerenciar FTP"><i class="fa fa-folder-open"></i> FTP</button>\');
        $("#modcmdbtns").append(\'<button type="button" class="btn btn-default thx-hestia-resource" data-section="database" style="margin:3px;background:#337ab7;color:white" title="Gerenciar bancos de dados"><i class="fa fa-database"></i> Bancos</button>\');
        $(document).on("click",".thx-hestia-resource",function(){
            var section=$(this).attr("data-section"),current=++generation;
            if(!["ftp","database","package"].includes(section))return;
            $("#thxHestiaResourcesTitle").text(section==="ftp"?"Contas FTP":section==="database"?"Bancos de dados":"Gerenciar Pacote Hestia");
            body.text("Carregando...");modal.modal("show");
            $.ajax({url:"hestia-resources-core.php",data:{id:'.$id.',section:section},cache:false,timeout:60000}).done(function(html){if(current===generation)body.html(html);}).fail(function(){if(current===generation)body.text("Não foi possível carregar. Reabra o módulo.");});
        });
        modal.on("hidden.bs.modal",function(){generation++;body.empty();});
    });
    </script>';
});
