<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
header('Content-Type: application/json; charset=utf-8');
function api_out(int $status,array $data): never {http_response_code($status);echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
try {
    if($_SERVER['REQUEST_METHOD']!=='POST') api_out(405,['error'=>'POST only']);
    check_csrf();
    $u=me();
    if(!$u)api_out(401,['error'=>'Your session expired. Please sign in again.']);
    if(($_POST['action']??'')==='sync_offline') {
        if(!in_array($u['role'],['admin','verifier'],true))api_out(403,['error'=>'Only administrators and verifiers can sync attendance scans.']);
        $scans=json_decode((string)($_POST['scans']??''),true);
        if(!is_array($scans))api_out(400,['error'=>'Invalid offline scan queue.']);
        api_out(200,['results'=>sync_offline_scans($u,$scans)]);
    }
        api_out(400,['error'=>'Unknown action. Offline attendance sync requires an administrator or verifier account.']);
} catch(DomainException $ex) {
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();api_out(403,['error'=>$ex->getMessage()]);
} catch(Throwable $ex) {
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('Massify API: '.$ex->getMessage());api_out(500,['error'=>'Unable to complete the request.']);
}
