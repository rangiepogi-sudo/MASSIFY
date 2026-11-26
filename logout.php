<?php
require __DIR__.'/lib.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {http_response_code(405);header('Allow: POST');exit('Use the Sign out button.');}
try {check_csrf();} catch (DomainException $ex) {http_response_code(403);exit('Security token invalid.');}
$_SESSION=[];
if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);}
session_destroy();
header('Location: index.php');
exit;
