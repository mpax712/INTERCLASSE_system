<?php
// Optional router for PHP's development server; never serve local backups or credentials.
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/');
if(preg_match('~(?:^|/)(?:backup_original_|modelo_ficticio_|credenciais_demo_|manifesto_demo_|validacao_demo_|\.env|\.git)|\.(?:dump|backup|bak|sql)$~i',$path)){
    http_response_code(404);exit;
}
return false;
