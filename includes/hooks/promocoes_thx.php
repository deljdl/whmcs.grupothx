<?php

require_once ROOTDIR . '/tarifasTHX.php';

add_hook('EmailPreSend', 1, function ($vars) {
    return ['promocoes_thx_html' => thxPromocaoEmailHtml((int)($vars['mergefields']['client_id'] ?? 0))];
});
