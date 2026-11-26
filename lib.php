<?php
declare(strict_types=1);

$config = require __DIR__.'/config.php';
if(!empty($config['require_https'])) {
    if(empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {
        if(PHP_SAPI!=='cli') {http_response_code(403);exit('Massify requires HTTPS on this server.');}
    } else header('Strict-Transport-Security: max-age=31536000');
}
date_default_timezone_set($config['timezone'] ?? 'Asia/Manila');
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure','1');
    session_start();
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
header('Cache-Control: no-store, private');

function db(): PDO {
    static $pdo;
    global $config;
    if ($pdo instanceof PDO) return $pdo;
    try {
        $pdo = new PDO(
            'mysql:host='.$config['db_host'].';port='.$config['db_port'].';dbname='.$config['db_name'].';charset=utf8mb4',
            $config['db_user'], $config['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
        // Manila fixed UTC+8 so database NOW() matches PHP token expiries and schedules.
        $pdo->exec("SET time_zone = '+08:00'");
    } catch (PDOException $e) {
        http_response_code(503);
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Database unavailable</title><style>body{font:16px system-ui;max-width:670px;margin:10vh auto;padding:25px;line-height:1.7;color:#1F2937}pre{background:#F8FAF5;padding:15px;border-radius:12px}</style><h1>Database connection unavailable</h1><p>Start <b>Apache and MySQL</b> in XAMPP, import <b>database.sql</b> using phpMyAdmin, and check <b>config.php</b>.</p><p>Make sure the PHP <b>pdo_mysql</b> extension is enabled. See <b>README.md</b> for setup steps.</p></html>';
        exit;
    }
    return $pdo;
}
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function asset_url(string $path): string {
    static $versions=[];
    $versions[$path]??=substr(hash_file('sha256',__DIR__.'/'.$path),0,12);
    return $path.'?v='.$versions[$path];
}
function sql(string $query, array $params=[]): PDOStatement { $s=db()->prepare($query); $s->execute($params);return $s; }
function one(string $q,array $p=[]): ?array { $r=sql($q,$p)->fetch();return $r===false?null:$r; }
function all(string $q,array $p=[]): array { return sql($q,$p)->fetchAll(); }
function url(string $page='dashboard'): string { return 'index.php?page='.rawurlencode($page); }
function csrf(): string { if(!isset($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(24));return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="'.e(csrf()).'">'; }
function check_csrf(): void { if(!hash_equals(csrf(),(string)($_POST['csrf']??''))) throw new DomainException('Security token invalid. Refresh this page and try again.'); }
function me(): ?array {
    if(empty($_SESSION['user_id'])) return null;
    $u=one('SELECT id,full_name,email,school_id,role,active FROM users WHERE id=?',[(int)$_SESSION['user_id']]);
    if(!$u || !(int)$u['active']) {unset($_SESSION['user_id']);return null;}
    return $u;
}
function need_login(): array { $u=me(); if(!$u){header('Location: index.php');exit;}return $u; }
function need_role(string ...$roles): array { $u=need_login();if(!in_array($u['role'],$roles,true)){http_response_code(403);exit('Access denied.');}return $u; }
function flash(string $type,string $msg): void {$_SESSION['flash']=['type'=>$type,'message'=>$msg];}
function redirect(string $to): never {header('Location: '.$to);exit;}
function audit(int $actor,string $action,string $detail,?int $entity=null): void {sql('INSERT INTO audit_logs(actor_id,action,details,entity_id) VALUES(?,?,?,?)',[$actor,$action,$detail,$entity]);}
function setting(string $name,string $default=''): string {return (string)(one('SELECT setting_value FROM settings WHERE setting_key=?',[$name])['setting_value']??$default);}
function student_credits(int $user): int {return (int)student_totals($user)['credits'];}
function attendance_label(array $attendance): string {
    if(($attendance['status']??'')==='verified'&&($attendance['verification_mode']??'')==='post_event'&&!empty($attendance['verified_at'])&&!empty($attendance['verifier_id']))return 'Verified';
    if(($attendance['status']??'')==='verified' && (empty($attendance['entry_at']) || empty($attendance['exit_at']) || strtotime($attendance['exit_at'])<=strtotime($attendance['entry_at']) || empty($attendance['entry_verifier_id']) || empty($attendance['exit_verifier_id']))) return 'Review approved';
    return ucfirst((string)($attendance['status']??''));
}
function stage_window(array $s,string $stage): bool {
    if(($s['kind']??'legacy')!=='legacy')return false;
    $now=time();$start=strtotime($s['starts_at']);$end=strtotime($s['ends_at']);
    if ($s['status'] !== 'scheduled' || $end <= $start) return false;
    if ($stage==='entry') return $now >= $start - 30*60 && $now <= $end-10*60;
    if ($stage==='exit') return $now >= $end-10*60 && $now <= $end+60*60;
    return false;
}
function can_verify(int $verifierId,int $sessionId,string $role): bool {
    return $role==='admin'||(bool)one('SELECT 1 FROM verifier_assignments WHERE verifier_id=? AND session_id=?',[$verifierId,$sessionId]);
}
function can_scan(string $role): bool {
    return in_array($role,['admin','verifier'],true);
}
function validate_attendance_stage(?array $attendance,string $stage): void {
    if($stage==='entry' && $attendance && ($attendance['entry_at'] || in_array($attendance['status'],['verified','revoked'],true)))throw new DomainException('This student already checked in or has a finalized attendance record for this Mass.');
    if($stage==='exit' && (!$attendance || !$attendance['entry_at'] || $attendance['exit_at'] || $attendance['status']!=='pending'))throw new DomainException('Check-out requires a pending check-in and cannot be repeated.');
}
function lock_verifier_actor(array $actor): void {
    $current=one('SELECT active,role FROM users WHERE id=? LOCK IN SHARE MODE',[$actor['id']]);
    if(!$current || !(int)$current['active'] || $current['role']!==$actor['role'] || !in_array($current['role'],['admin','verifier'],true))throw new DomainException('Your verification access is no longer active.');
}
function request_string(string $key,int $max=255): string {return trim(mb_safe_substr((string)($_POST[$key]??''),$max));}
function utf8_length(string $value): int {return function_exists('mb_strlen')?mb_strlen($value):strlen($value);}
function mb_safe_substr(string $value,int $max): string {return function_exists('mb_substr') ? mb_substr($value,0,$max) : substr($value,0,$max);}
function log_scan(int $verifier,?int $student,?int $session,?string $stage,string $token,string $outcome,string $reason): void {
    sql('INSERT INTO scan_logs(verifier_id,student_id,session_id,stage,token_prefix,outcome,reason) VALUES(?,?,?,?,?,?,?)',
       [$verifier,$student,$session,$stage,substr(hash('sha256',$token),0,10),$outcome,$reason]);
}
function mass_status_label(array $s): string {
    if($s['status']==='closed')return 'Closed';
    if(time() < strtotime($s['starts_at'])-30*60)return 'Upcoming';
    if(time() > strtotime($s['ends_at'])+60*60)return 'Ended';
    return 'In progress';
}
function render_header(string $title,array $u=[],bool $includeScanner=false): void {
    global $config;
    $role=$u['role']??'';
    $links=['dashboard'=>'Overview'];
    if($role==='student')$links+=['card'=>'My Mass Card','attendance'=>'Attendance History','calendar'=>'Catholic Calendar','profile'=>'My Profile','disputes'=>'Reviews'];
    if($role==='verifier')$links+=['scan'=>'Scan & Verify','calendar'=>'Catholic Calendar','scans'=>'Scan History'];
    if($role==='admin')$links+=['sunday'=>'Sunday Masses','events'=>'Event Management','terms'=>'Academic Semesters','calendar'=>'Catholic Calendar','scan'=>'Scan & Verify','scans'=>'Scan History','users'=>'Accounts','disputes'=>'Reviews','reports'=>'Reports'];
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#166534"><title><?=e($title)?> · Massify</title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" type="image/svg+xml" href="assets/massify-logo.svg"><link rel="stylesheet" href="<?=e(asset_url('assets/style.css'))?>"><link rel="stylesheet" href="<?=e(asset_url('assets/mobile.css'))?>"><?php if($includeScanner): ?><script src="<?=e(asset_url('assets/vendor/html5-qrcode.min.js'))?>" defer></script><?php endif; ?></head><body<?=$includeScanner?' class="scanner-page"':''?>>
    <div class="app-shell"><aside class="sidebar"><a href="<?=e(url())?>" class="brand"><img src="assets/massify-logo.svg" width="44" height="44" alt=""><div><strong>Massify</strong><small>Digital Mass Card</small></div></a>
    <nav class="side-nav" aria-label="Main navigation">
    <?php foreach($links as $k=>$v): ?><a class="<?=($_GET['page']??'dashboard')===$k?'active':''?>" <?=($_GET['page']??'dashboard')===$k?'aria-current="page"':''?> href="<?=e(url($k))?>"><?=navigation_icon($k)?><span><?=e($v)?></span></a><?php endforeach; ?>
    </nav><div class="sidebar-foot"><span>Your Mass Attendance,<br>Digitally Verified.</span><small>Academic year <?=e($config['academic_year'])?></small></div></aside>
    <main class="main"><header class="topbar"><div><span class="eyebrow">CAMPUS MINISTRY • SCHOOL ATTENDANCE</span><h1><?=e($title)?></h1></div><div class="user-chip"><div class="avatar"><?=e(strtoupper(substr($u['full_name']??'M',0,1)))?></div><div><strong><?=e($u['full_name']??'Guest')?></strong><small><?=e(ucfirst($role))?></small></div><form method="post" action="logout.php"><?=csrf_field()?><button type="submit" class="signout" title="Sign out">Sign out</button></form></div></header><div class="content">
    <?php if(!empty($_SESSION['flash'])): $f=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert <?=e($f['type'])?>" role="status"><?=e($f['message'])?></div><?php endif; ?>
    <?php
}
function render_footer(): void {echo '</div><footer class="footer">Massify – Your Mass Attendance, Digitally Verified.<br><small>Digital Mass Card and Attendance Verification System · Philippine time (Asia/Manila)</small></footer></main></div><script>if("serviceWorker" in navigator){window.addEventListener("load",()=>navigator.serviceWorker.register("sw.js").catch(()=>{}));}</script><script src="'.e(asset_url('assets/app.js')).'" defer></script><script src="'.e(asset_url('assets/calendar.js')).'" defer></script></body></html>';}

function navigation_icon(string $page): string {
    // Local Lucide SVGs; these paths never come from request data.
    $icons=['dashboard'=>'house','card'=>'id-card','attendance'=>'calendar-days','profile'=>'user-round','disputes'=>'message-square','scan'=>'scan-line','scans'=>'scan-line','sessions'=>'calendar-days','sunday'=>'calendar-days','calendar'=>'calendar-days','events'=>'calendar-days','terms'=>'calendar-days','users'=>'users','reports'=>'chart-no-axes-combined'];
    if(!isset($icons[$page]))return '';
    return str_replace('<svg','<svg aria-hidden="true" focusable="false"',(string)file_get_contents(__DIR__.'/assets/icons/'.$icons[$page].'.svg'));
}
require_once __DIR__.'/scheduling.php';
