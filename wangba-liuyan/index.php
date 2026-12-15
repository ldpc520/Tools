<?php
/**
* 网吧留言系统 v1.2.1
* 单文件 PHP + SQLite，零依赖。PHP 7.3+（需 pdo_sqlite 扩展）。
* 顾客留言：index.php?pc=12（pc 为机号，可省略）
* 管理后台：index.php?admin（首次访问设置管理员密码）
*/
declare(strict_types=1);

define('APP_NAME', '网吧留言');
define('APP_VERSION', '1.2.1');
define('DATA_DIR', __DIR__. '/data');
define('DB_FILE', DATA_DIR. '/messages.db');

session_name('wangba_liuyan');
session_set_cookie_params([
'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!== 'off'),
]);
session_start();

if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0755, true);}
$db = new PDO('sqlite:'. DB_FILE);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode=WAL');
$db->exec("CREATE TABLE IF NOT EXISTS messages(
id INTEGER PRIMARY KEY AUTOINCREMENT,
pc TEXT NOT NULL DEFAULT '',
type TEXT NOT NULL DEFAULT '其他',
content TEXT NOT NULL,
token_hash TEXT NOT NULL DEFAULT '',
ip TEXT NOT NULL DEFAULT '',
status INTEGER NOT NULL DEFAULT 0,
reply TEXT NOT NULL DEFAULT '',
reply_at TEXT,
created_at TEXT NOT NULL
)");
$db->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL)");
$db->exec("CREATE TABLE IF NOT EXISTS login_attempts(ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, locked_until INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_msg_created ON messages(created_at DESC)");

function setting(PDO $db, string $k):?string {
$s = $db->prepare('SELECT v FROM settings WHERE k=?');
$s->execute([$k]);
$v = $s->fetchColumn();
return $v === false? null: (string)$v;
}
function set_setting(PDO $db, string $k, string $v): void {
$db->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');}
function csrf(): string {
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16));}
return $_SESSION['csrf'];
}
function check_csrf(): void {
if (!hash_equals($_SESSION['csrf']?? '', $_POST['csrf']?? '')) { exit('请求已过期，请返回刷新重试。');}
}
function flash(string $msg): void { $_SESSION['flash'] = $msg;}
function take_flash():?string { $m = $_SESSION['flash']?? null; unset($_SESSION['flash']); return $m;}
function redirect(string $url): void { header('Location: '. $url); exit;}
function client_ip(): string { return $_SERVER['REMOTE_ADDR']?? '';}


/* ---------------- 设置与通知 ---------------- */
function cfg(PDO $db, string $k, string $def = ''): string {
    $v = setting($db, $k);
    return $v === null ? $def : $v;
}
function send_webhook(string $url, string $title, string $text): bool {
    if ($url === '' || !preg_match('#^https?://#i', $url)) { return false; }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (strpos($host, 'qyapi.weixin.qq.com') !== false) {
        $payload = ['msgtype' => 'text', 'text' => ['content' => $title . "\n" . $text]];
    } elseif (strpos($host, 'pushplus') !== false) {
        // PushPlus 需在请求体带 token：从地址 ?token=xxx 或 /send/xxx 里取
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $token = $q['token'] ?? '';
        if ($token === '' && preg_match('#/send/([A-Za-z0-9]+)#', (string)parse_url($url, PHP_URL_PATH), $mm)) { $token = $mm[1]; }
        $payload = ['token' => $token, 'title' => $title, 'content' => $text, 'template' => 'txt'];
        $url = 'https://www.pushplus.plus/send';
    } else { // Server酱及通用 Webhook
        $payload = ['title' => $title, 'desp' => $text, 'content' => $text, 'text' => $title . "\n" . $text];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 3, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\n",
        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]]);
    return @file_get_contents($url, false, $ctx) !== false;
}
function smtp_read($fp): string {
    $data = '';
    while (($line = fgets($fp, 512)) !== false) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') { break; }
    }
    return $data;
}
function smtp_cmd($fp, string $cmd, array $ok): bool {
    fwrite($fp, $cmd . "\r\n");
    $resp = smtp_read($fp);
    return in_array((int)substr($resp, 0, 3), $ok, true);
}
function send_email(array $c, string $subject, string $body): bool {
    $host = preg_replace('/[^A-Za-z0-9.\-]/', '', trim($c['host'] ?? ''));
    $port = (int)($c['port'] ?? 465);
    $user = trim(str_replace(["\r", "\n"], '', $c['user'] ?? '')); $pass = (string)($c['pass'] ?? '');
    $from = trim(str_replace(["\r", "\n"], '', $c['from'] ?? '')) ?: $user;
    $to = trim(str_replace(["\r", "\n"], '', $c['to'] ?? ''));
    $enc = $c['enc'] ?? 'ssl';
    if ($host === '' || $port < 1 || $port > 65535 || $pass === ''
        || !filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 5, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]));
    if (!$fp) { return false; }
    stream_set_timeout($fp, 5);
    $ok = (int)substr(smtp_read($fp), 0, 3) === 220;
    $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', $_SERVER['HTTP_HOST'] ?? '') ?: 'localhost';
    if ($ok) { $ok = smtp_cmd($fp, 'EHLO ' . $ehloHost, [250]); }
    if ($ok && $enc === 'tls') {
        $ok = smtp_cmd($fp, 'STARTTLS', [220])
            && stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
            && smtp_cmd($fp, 'EHLO ' . $ehloHost, [250]);
    }
    if ($ok) { $ok = smtp_cmd($fp, 'AUTH LOGIN', [334]); }
    if ($ok) { $ok = smtp_cmd($fp, base64_encode($user), [334]); }
    if ($ok) { $ok = smtp_cmd($fp, base64_encode($pass), [235]); }
    if ($ok) { $ok = smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250]); }
    if ($ok) { $ok = smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]); }
    if ($ok) { $ok = smtp_cmd($fp, 'DATA', [354]); }
    if ($ok) {
        $headers = 'From: ' . $from . "\r\nTo: " . $to . "\r\nSubject: =?UTF-8?B?" . base64_encode($subject)
            . "?=\r\nDate: " . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
        $bodyCrlf = str_replace(["\r\n", "\r"], "\n", $body);
        $bodyCrlf = str_replace("\n", "\r\n", $bodyCrlf);
        $bodyCrlf = preg_replace('/^\./m', '..', $bodyCrlf);
        $ok = smtp_cmd($fp, $headers . $bodyCrlf . "\r\n.", [250]);
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return $ok;
}
function notify_new_message(PDO $db, string $pc, string $type, string $content): void {
    $title = '【网吧留言】' . ($pc !== '' ? $pc . ' 号机' : '未填机号') . ' · ' . $type;
    $text = $content . "\n\n时间：" . date('Y-m-d H:i:s');
    $url = cfg($db, 'notify_webhook');
    if ($url !== '') { send_webhook($url, $title, $text); }
    if (cfg($db, 'notify_email_on') === '1') {
        send_email([
            'host' => cfg($db, 'smtp_host', 'smtp.qq.com'), 'port' => cfg($db, 'smtp_port', '465'),
            'enc' => cfg($db, 'smtp_enc', 'ssl'), 'user' => cfg($db, 'smtp_user'),
            'pass' => cfg($db, 'smtp_pass'), 'from' => cfg($db, 'smtp_from'), 'to' => cfg($db, 'notify_email_to'),
        ], $title, $text);
    }
}

$allTypes = ['报修', '建议', '投诉', '呼叫网管', '其他'];
$enabledTypes = json_decode(cfg($db, 'enabled_types', ''), true);
if (!is_array($enabledTypes) || !$enabledTypes) { $enabledTypes = $allTypes; }
$enabledTypes = array_values(array_intersect($allTypes, $enabledTypes));
if (!$enabledTypes) { $enabledTypes = $allTypes; }
$types = $enabledTypes;
$visibility = cfg($db, 'visibility', 'admin');
function pc_map(PDO $db): array {
    $map = [];
    foreach (preg_split('/\r\n|\r|\n/', cfg($db, 'pc_map')) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '=') === false) { continue; }
        list($ip, $pc) = array_map('trim', explode('=', $line, 2));
        if ($ip !== '' && $pc !== '') { $map[$ip] = mb_substr($pc, 0, 20); }
    }
    return $map;
}
$autoPc = pc_map($db)[client_ip()] ?? '';
$isAdminPage = isset($_GET['admin']);
$adminHash = setting($db, 'admin_password_hash');
$isLoggedIn =!empty($_SESSION['admin']);

/* ---------------- POST 处理 ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
check_csrf();
$action = $_POST['action']?? '';

if ($action === 'submit') { // 顾客留言
if (!empty($_POST['website'])) { redirect('?ok=1');} // 蜜罐
$pc = mb_substr(trim($_POST['pc']?? ''), 0, 20);
$type = in_array($_POST['type']?? '', $types, true)? $_POST['type']: $types[0];
$content = mb_substr(trim($_POST['content']?? ''), 0, 1000);
if ($content === '') { flash('留言内容不能为空。'); redirect('?pc='. urlencode($pc));}
// created_at 存的是 PHP 本地时间，限频阈值也用 PHP 本地时间算，避免 SQLite datetime('now') 是 UTC 导致时区差 8 小时误判
$s = $db->prepare("SELECT COUNT(*) FROM messages WHERE ip=? AND created_at > ?");
$s->execute([client_ip(), date('Y-m-d H:i:s', time() - 60)]);
if ((int)$s->fetchColumn() >= 3) { flash('提交太频繁了，请稍等一分钟再试。'); redirect('?pc='. urlencode($pc));}
$token = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO messages(pc,type,content,token_hash,ip,created_at) VALUES(?,?,?,?,?,?)')
->execute([$pc, $type, $content, hash('sha256', $token), client_ip(), date('Y-m-d H:i:s')]);
$_SESSION['my_tokens'][] = $token;
$_SESSION['my_tokens'] = array_slice($_SESSION['my_tokens'], -20);
notify_new_message($db, $pc, $type, $content);
flash('留言已提交，网管看到后会处理。回复会显示在本页下方。');
redirect('?ok=1'. ($pc!== ''? '&pc='. urlencode($pc): ''));
}

if ($action === 'setup' && $adminHash === null) { // 首次设置密码
$pw = $_POST['password']?? '';
if (mb_strlen($pw) < 6) { flash('密码至少 6 位。'); redirect('?admin');}
if ($pw!== ($_POST['password2']?? '')) { flash('两次输入的密码不一致。'); redirect('?admin');}
set_setting($db, 'admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
session_regenerate_id(true);
$_SESSION['admin'] = true;
flash('管理员密码已设置。');
redirect('?admin');
}

if ($action === 'login') {
$ip = client_ip();
$row = $db->prepare('SELECT fails, locked_until FROM login_attempts WHERE ip=?');
$row->execute([$ip]); $att = $row->fetch(PDO::FETCH_ASSOC);
if ($att && (int)$att['locked_until'] > time()) {
flash('登录失败次数过多，请 5 分钟后再试。'); redirect('?admin');
}
if ($adminHash !== null && password_verify($_POST['password'] ?? '', $adminHash)) {
$db->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]);
session_regenerate_id(true);
$_SESSION['admin'] = true;
redirect('?admin');
}
$fails = ($att ? (int)$att['fails'] : 0) + 1;
$lock = $fails >= 5 ? time() + 300 : 0;
$db->prepare('INSERT INTO login_attempts(ip,fails,locked_until) VALUES(?,?,?) ON CONFLICT(ip) DO UPDATE SET fails=excluded.fails, locked_until=excluded.locked_until')
->execute([$ip, $lock ? 0 : $fails, $lock]);
flash($lock ? '登录失败次数过多，请 5 分钟后再试。' : '密码不正确。');
redirect('?admin');
}

if ($isLoggedIn) {
$id = (int)($_POST['id']?? 0);
if ($action === 'logout') { $_SESSION = []; session_destroy(); redirect('?admin');}
if ($action === 'toggle' && $id > 0) {
$db->prepare('UPDATE messages SET status=1-status WHERE id=?')->execute([$id]);
redirect('?admin'. (($_POST['filter']?? '') === 'open'? '&filter=open': ''));
}
if ($action === 'reply' && $id > 0) {
$reply = mb_substr(trim($_POST['reply']?? ''), 0, 1000);
$db->prepare('UPDATE messages SET reply=?, reply_at=?, status=1 WHERE id=?')
->execute([$reply, $reply === ''? null: date('Y-m-d H:i:s'), $id]);
flash('回复已保存。');
redirect('?admin'. (($_POST['filter']?? '') === 'open'? '&filter=open': ''));
}
if ($action === 'delete' && $id > 0) {
$db->prepare('DELETE FROM messages WHERE id=?')->execute([$id]);
flash('留言已删除。');
redirect('?admin'. (($_POST['filter']?? '') === 'open'? '&filter=open': ''));
}

if ($action === 'save_settings') {
    $sel = array_values(array_intersect($allTypes, (array)($_POST['enabled_types'] ?? [])));
    if (!$sel) { flash('至少勾选一个留言类型。'); redirect('?admin'); }
    set_setting($db, 'enabled_types', json_encode($sel, JSON_UNESCAPED_UNICODE));
    set_setting($db, 'visibility', (($_POST['visibility'] ?? '') === 'public') ? 'public' : 'admin');
    set_setting($db, 'notify_webhook', trim($_POST['notify_webhook'] ?? ''));
    set_setting($db, 'pc_map', trim($_POST['pc_map'] ?? ''));
    set_setting($db, 'notify_email_on', !empty($_POST['notify_email_on']) ? '1' : '0');
    set_setting($db, 'smtp_host', trim($_POST['smtp_host'] ?? 'smtp.qq.com'));
    set_setting($db, 'smtp_port', (string)max(1, (int)($_POST['smtp_port'] ?? 465)));
    set_setting($db, 'smtp_enc', in_array($_POST['smtp_enc'] ?? '', ['ssl', 'tls', 'none'], true) ? $_POST['smtp_enc'] : 'ssl');
    set_setting($db, 'smtp_user', trim($_POST['smtp_user'] ?? ''));
    if (($_POST['smtp_pass'] ?? '') !== '') { set_setting($db, 'smtp_pass', $_POST['smtp_pass']); }
    set_setting($db, 'smtp_from', trim($_POST['smtp_from'] ?? ''));
    set_setting($db, 'notify_email_to', trim($_POST['notify_email_to'] ?? ''));
    flash('设置已保存。');
    redirect('?admin');
}
if ($action === 'test_notify') {
    $sent = [];
    $url = cfg($db, 'notify_webhook');
    if ($url !== '') { $sent[] = 'Webhook' . (send_webhook($url, '【网吧留言】测试提醒', '这是一条测试提醒，收到说明推送通道正常。') ? '已发送' : '发送失败'); }
    if (cfg($db, 'notify_email_on') === '1') {
        $ok = send_email(['host'=>cfg($db,'smtp_host','smtp.qq.com'),'port'=>cfg($db,'smtp_port','465'),'enc'=>cfg($db,'smtp_enc','ssl'),
            'user'=>cfg($db,'smtp_user'),'pass'=>cfg($db,'smtp_pass'),'from'=>cfg($db,'smtp_from'),'to'=>cfg($db,'notify_email_to')],
            '【网吧留言】测试提醒', '这是一条测试提醒，收到说明邮件通道正常。');
        $sent[] = '邮件' . ($ok ? '已发送' : '发送失败（检查 SMTP 地址、授权码和收件邮箱）');
    }
    flash($sent ? implode('；', $sent) . '。' : '还没有配置任何提醒通道，先保存设置再测试。');
    redirect('?admin');
}
if ($action === 'change_password') {
$pw = $_POST['password']?? '';
if (!password_verify($_POST['old_password']?? '', (string)$adminHash)) { flash('原密码不正确。');}
elseif (mb_strlen($pw) < 6) { flash('新密码至少 6 位。');}
elseif ($pw!== ($_POST['password2']?? '')) { flash('两次输入的新密码不一致。');}
else { set_setting($db, 'admin_password_hash', password_hash($pw, PASSWORD_DEFAULT)); session_regenerate_id(true); flash('密码已修改。');}
redirect('?admin');
}
}
redirect($isAdminPage? '?admin': '?');
}

/* 新留言数接口（后台自动刷新用） */
if (isset($_GET['api']) && $_GET['api'] === 'count' && $isLoggedIn) {
header('Content-Type: application/json');
$open = (int)$db->query('SELECT COUNT(*) FROM messages WHERE status=0')->fetchColumn();
$max = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM messages')->fetchColumn();
echo json_encode(['open' => $open, 'max' => $max]);
exit;
}

$flash = take_flash();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(APP_NAME)?><?= $isAdminPage? ' · 后台': ''?></title>
<style>
:root{--green:#20a53a;--green-dark:#178a2f;--border:#dcdfe6;--text:#303133;--muted:#909399;--bg:#f5f7fa;--red:#f56c6c}
*{box-sizing:border-box}
body{margin:0;font-family:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;background:var(--bg);color:var(--text);font-size:15px}
.wrap{max-width:980px;margin:0 auto;padding:20px 14px 40px}
h1{font-size:22px;margin:8px 0 4px}
.sub{color:var(--muted);font-size:13px;margin-bottom:16px}
.card{background:#fff;border:1px solid var(--border);border-radius:8px;padding:18px;margin-bottom:14px}
label{display:block;font-size:13px;color:var(--muted);margin:12px 0 6px}
label:first-child{margin-top:0}
input[type=text],input[type=password],select,textarea{width:100%;padding:9px 11px;border:1px solid var(--border);border-radius:6px;font-size:15px;font-family:inherit;background:#fff}
textarea{min-height:110px;resize:vertical}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--green)}
.row{display:flex;gap:12px}.row>div{flex:1}
.btn{display:inline-block;background:#fff;color:var(--green);border:1px solid var(--green);border-radius:6px;padding:8px 22px;font-size:15px;cursor:pointer;font-family:inherit;text-decoration:none;line-height:1.4}
.btn:hover,.btn:active{background:var(--green);color:#fff}
.btn.small{padding:4px 14px;font-size:13px}
.btn.danger{color:var(--red);border-color:var(--red)}
.btn.danger:hover{background:var(--red);color:#fff}
.btn.gray{color:#606266;border-color:var(--border)}
.btn.gray:hover{background:#f0f2f5;color:#606266}
.flash{background:#f0f9eb;border:1px solid #c2e7b0;color:#529b2e;border-radius:6px;padding:10px 14px;margin-bottom:14px}
.msg{border-left:3px solid var(--border);padding:10px 0 10px 14px;margin-bottom:6px}
.msg.open{border-left-color:var(--green)}
.meta{font-size:13px;color:var(--muted);margin-bottom:4px}
.tag{display:inline-block;background:#f0f9eb;color:var(--green-dark);border:1px solid #c2e7b0;border-radius:4px;padding:0 7px;font-size:12px;margin-right:6px}
.tag.done{background:#f4f4f5;color:var(--muted);border-color:var(--border)}
.content{white-space:pre-wrap;word-break:break-word}
.reply{background:#f5f7fa;border-radius:6px;padding:8px 12px;margin-top:8px;font-size:14px}
.reply b{color:var(--green-dark)}
.ops{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center}
.ops form{display:inline}
.reply-form{display:flex;gap:8px;margin-top:10px}
.reply-form input{flex:1}
.toolbar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:14px}
.toolbar.spacer{flex:1}
.empty{color:var(--muted);text-align:center;padding:30px 0}
.foot{text-align:center;color:var(--muted);font-size:12px;margin-top:24px}
.foot a{color:var(--muted)}
.hp{position:absolute;left:-9999px}
.checks{display:flex;gap:16px;flex-wrap:wrap;margin:6px 0 4px}.checks label{display:flex;align-items:center;gap:6px;margin:0;font-size:15px;color:var(--text);cursor:pointer}.checks input{width:17px;height:17px;accent-color:var(--green)}.grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}@media(max-width:640px){.grid2{grid-template-columns:1fr}}details{margin-top:14px}summary{cursor:pointer;color:var(--muted);font-size:13px}
</style>
</head>
<body>
<div class="wrap">
<?php if (!$isAdminPage): /* ---------- 顾客端 ---------- */?>
<h1><?= h(APP_NAME)?></h1>
<div class="sub">机器有问题、有建议，直接留言，网管看到就处理。</div>
<?php if ($flash):?><div class="flash"><?= h($flash)?></div><?php endif;?>
<div class="card">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="submit">
<input class="hp" type="text" name="website" tabindex="-1" autocomplete="off">
<div class="row">
<div>
<label>机号</label>
<input type="text" name="pc" value="<?= h(!empty($_GET['pc']) ? $_GET['pc'] : $autoPc) ?>" placeholder="如 12" maxlength="20">
<?php if ($autoPc !== '' && empty($_GET['pc'])): ?><div style="font-size:12px;color:var(--muted);margin-top:4px">已按本机 IP 自动识别机号</div><?php endif; ?>
</div>
<div>
<label>类型</label>
<select name="type">
<?php foreach ($types as $t):?><option><?= h($t)?></option><?php endforeach;?>
</select>
</div>
</div>
<label>留言内容</label>
<textarea name="content" maxlength="1000" placeholder="写清楚一点，网管处理得更快…" required></textarea>
<div style="margin-top:16px"><button class="btn" type="submit">提交留言</button></div>
</form>
</div>
<?php
$tokens = $_SESSION['my_tokens']?? [];
if ($visibility === 'public') {
$mine = $db->query('SELECT * FROM messages ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
} elseif ($tokens) {
$in = implode(',', array_fill(0, count($tokens), '?'));
$s = $db->prepare("SELECT * FROM messages WHERE token_hash IN ($in) ORDER BY id DESC LIMIT 10");
$s->execute(array_map(function($t){ return hash('sha256', $t); }, $tokens));
$mine = $s->fetchAll(PDO::FETCH_ASSOC);
} else { $mine = [];}
?>
<?php if ($mine):?>
<div class="card">
<div style="font-weight:600;margin-bottom:8px"><?= $visibility === 'public' ? '大家的留言' : '我的留言' ?></div>
<?php foreach ($mine as $m):?>
<div class="msg <?= $m['status']? '': 'open'?>">
<div class="meta"><span class="tag <?= $m['status']? 'done': ''?>"><?= h($m['type'])?></span>
<?= $m['pc']!== ''? h($m['pc']). ' 号机 · ': ''?><?= h($m['created_at'])?> · <?= $m['status']? '已处理': '待处理'?></div>
<div class="content"><?= h($m['content'])?></div>
<?php if ($m['reply']!== ''):?><div class="reply"><b>网管回复：</b><?= h($m['reply'])?></div><?php endif;?>
</div>
<?php endforeach;?>
</div>
<?php endif;?>
<div class="foot"><?= h(APP_NAME)?> v<?= h(APP_VERSION)?> · <a href="?admin">网管入口</a></div>

<?php elseif ($adminHash === null): /* ---------- 首次设置 ---------- */?>
<h1>设置管理员密码</h1>
<div class="sub">第一次使用，先设置后台密码（至少 6 位）。</div>
<?php if ($flash):?><div class="flash"><?= h($flash)?></div><?php endif;?>
<div class="card">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="setup">
<label>管理员密码</label>
<input type="password" name="password" required autofocus>
<label>再输一次</label>
<input type="password" name="password2" required>
<div style="margin-top:16px"><button class="btn" type="submit">保存设置</button></div>
</form>
</div>

<?php elseif (!$isLoggedIn): /* ---------- 登录 ---------- */?>
<h1>网管登录</h1>
<div class="sub">输入管理员密码查看留言。</div>
<?php if ($flash):?><div class="flash"><?= h($flash)?></div><?php endif;?>
<div class="card">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="login">
<label>管理员密码</label>
<input type="password" name="password" required autofocus>
<div style="margin-top:16px"><button class="btn" type="submit">登录</button></div>
</form>
</div>

<?php else: /* ---------- 后台 ---------- */?>
<?php
$filter = ($_GET['filter']?? '') === 'open'? 'open': 'all';
$openCount = (int)$db->query('SELECT COUNT(*) FROM messages WHERE status=0')->fetchColumn();
$maxId = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM messages')->fetchColumn();
$sql = 'SELECT * FROM messages'. ($filter === 'open'? ' WHERE status=0': ''). ' ORDER BY status ASC, id DESC LIMIT 200';
$list = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
?>
<h1>留言管理</h1>
<div class="sub">未处理 <b id="open-count" style="color:var(--green-dark)"><?= $openCount?></b> 条 · 页面会自动检查新留言，有新留言会响提示音。</div>
<?php if ($flash):?><div class="flash"><?= h($flash)?></div><?php endif;?>
<div class="toolbar">
<a class="btn small <?= $filter === 'all'? '': 'gray'?>" href="?admin">全部</a>
<a class="btn small <?= $filter === 'open'? '': 'gray'?>" href="?admin&filter=open">未处理（<?= $openCount?>）</a>
<span class="spacer"></span>
<form method="post" style="display:inline">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="logout">
<button class="btn small gray" type="submit">退出登录</button>
</form>
</div>
<div class="card">
<?php if (!$list):?><div class="empty">暂无留言</div><?php endif;?>
<?php foreach ($list as $m):?>
<div class="msg <?= $m['status']? '': 'open'?>">
<div class="meta"><span class="tag <?= $m['status']? 'done': ''?>"><?= h($m['type'])?></span>
<b><?= $m['pc']!== ''? h($m['pc']). ' 号机': '未填机号'?></b> · <?= h($m['created_at'])?> · <?= $m['status']? '已处理': '未处理'?></div>
<div class="content"><?= h($m['content'])?></div>
<?php if ($m['reply']!== ''):?><div class="reply"><b>已回复：</b><?= h($m['reply'])?> <span style="color:var(--muted)">（<?= h($m['reply_at'])?>）</span></div><?php endif;?>
<form class="reply-form" method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="reply">
<input type="hidden" name="id" value="<?= (int)$m['id']?>">
<input type="hidden" name="filter" value="<?= h($filter)?>">
<input type="text" name="reply" value="<?= h($m['reply'])?>" placeholder="回复顾客（可空）" maxlength="1000">
<button class="btn small" type="submit">回复</button>
</form>
<div class="ops">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="toggle">
<input type="hidden" name="id" value="<?= (int)$m['id']?>">
<input type="hidden" name="filter" value="<?= h($filter)?>">
<button class="btn small" type="submit"><?= $m['status']? '标为未处理': '标记已处理'?></button>
</form>
<form method="post" onsubmit="return confirm('确定删除这条留言？')">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="delete">
<input type="hidden" name="id" value="<?= (int)$m['id']?>">
<input type="hidden" name="filter" value="<?= h($filter)?>">
<button class="btn small danger" type="submit">删除</button>
</form>
</div>
</div>
<?php endforeach;?>
</div>

<details>
<summary>系统设置（留言类型 / 公开范围 / 新留言提醒）</summary>
<div class="card" style="margin-top:10px">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
<input type="hidden" name="action" value="save_settings">
<label>顾客端显示的留言类型（勾选才显示）</label>
<div class="checks">
<?php foreach ($allTypes as $t): ?>
<label><input type="checkbox" name="enabled_types[]" value="<?= h($t) ?>" <?= in_array($t, $enabledTypes, true) ? 'checked' : '' ?>><?= h($t) ?></label>
<?php endforeach; ?>
</div>
<label>留言可见范围</label>
<div class="checks">
<label><input type="radio" name="visibility" value="admin" <?= $visibility !== 'public' ? 'checked' : '' ?>>仅管理员可见（顾客只能看自己的）</label>
<label><input type="radio" name="visibility" value="public" <?= $visibility === 'public' ? 'checked' : '' ?>>公开，所有人可见</label>
</div>
<label>机号自动识别 · IP 对照表（每行一条，格式 IP=机号，如 192.168.9.101=12；顾客打开留言页会按本机 IP 自动填机号，留空不启用。需顾客机固定 IP 或路由器 DHCP 绑定）</label>
<div style="font-size:13px;color:var(--muted);margin:4px 0 6px">服务器看到你当前访问的 IP 是 <b><?= h(client_ip()) ?></b><?= $autoPc !== '' ? '，已匹配机号 ' . h($autoPc) : '，对照表里没有这个 IP' ?>。填表时以这个 IP 为准（走反向代理或 Docker 转发时，看到的可能不是顾客机真实 IP）。</div>
<textarea name="pc_map" style="min-height:90px" placeholder="192.168.9.101=1&#10;192.168.9.102=2&#10;192.168.9.103=3"><?= h(cfg($db, 'pc_map')) ?></textarea>
<label>新留言提醒 · Webhook 地址（Server酱 / PushPlus / 企业微信机器人，推到微信或 QQ 类工具，留空不启用）</label>
<input type="text" name="notify_webhook" value="<?= h(cfg($db, 'notify_webhook')) ?>" placeholder="Server酱: https://sctapi.ftqq.com/你的SendKey.send ；PushPlus: https://www.pushplus.plus/send?token=你的token ；或企业微信机器人地址">
<label>新留言提醒 · 邮件</label>
<div class="checks"><label><input type="checkbox" name="notify_email_on" value="1" <?= cfg($db, 'notify_email_on') === '1' ? 'checked' : '' ?>>启用邮件提醒</label></div>
<div class="grid2">
<div><label>SMTP 服务器（QQ邮箱填 smtp.qq.com）</label><input type="text" name="smtp_host" value="<?= h(cfg($db, 'smtp_host', 'smtp.qq.com')) ?>"></div>
<div><label>端口</label><input type="text" name="smtp_port" value="<?= h(cfg($db, 'smtp_port', '465')) ?>"></div>
<div><label>加密方式</label><select name="smtp_enc">
<option value="ssl" <?= cfg($db, 'smtp_enc', 'ssl') === 'ssl' ? 'selected' : '' ?>>SSL（465）</option>
<option value="tls" <?= cfg($db, 'smtp_enc', 'ssl') === 'tls' ? 'selected' : '' ?>>STARTTLS（587）</option>
<option value="none" <?= cfg($db, 'smtp_enc', 'ssl') === 'none' ? 'selected' : '' ?>>不加密（25）</option>
</select></div>
<div><label>发件邮箱账号</label><input type="text" name="smtp_user" value="<?= h(cfg($db, 'smtp_user')) ?>" placeholder="如 123456@qq.com"></div>
<div><label>SMTP 授权码（QQ邮箱在设置里开启 SMTP 后生成，不是登录密码；留空不修改）</label><input type="password" name="smtp_pass" value="" placeholder="<?= cfg($db, 'smtp_pass') !== '' ? '已保存，留空不修改' : '填授权码' ?>"></div>
<div><label>发件人（可空，默认同账号）</label><input type="text" name="smtp_from" value="<?= h(cfg($db, 'smtp_from')) ?>"></div>
<div><label>接收提醒的邮箱</label><input type="text" name="notify_email_to" value="<?= h(cfg($db, 'notify_email_to')) ?>" placeholder="提醒发到这个邮箱"></div>
</div>
<div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap">
<button class="btn" type="submit">保存设置</button>
</div>
</form>
<form method="post" style="margin-top:10px">
<input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
<input type="hidden" name="action" value="test_notify">
<button class="btn small" type="submit">发送测试提醒</button>
<span style="color:var(--muted);font-size:13px">先保存设置，再点测试。</span>
</form>
</div>
</details>
<details>
<summary>修改管理员密码</summary>
<div class="card" style="margin-top:10px">
<form method="post">
<input type="hidden" name="csrf" value="<?= h(csrf())?>">
<input type="hidden" name="action" value="change_password">
<label>原密码</label><input type="password" name="old_password" required>
<label>新密码</label><input type="password" name="password" required>
<label>再输一次新密码</label><input type="password" name="password2" required>
<div style="margin-top:14px"><button class="btn" type="submit">保存设置</button></div>
</form>
</div>
</details>
<div class="foot"><?= h(APP_NAME)?> v<?= h(APP_VERSION)?> · <a href="?">顾客留言页</a></div>
<script>
var lastMax = <?= $maxId?>, baseTitle = document.title;
function beep(){try{var c=new (window.AudioContext||window.webkitAudioContext)(),o=c.createOscillator(),g=c.createGain();
o.connect(g);g.connect(c.destination);o.frequency.value=880;g.gain.value=0.15;o.start();o.stop(c.currentTime+0.25);}catch(e){}}
setInterval(function(){
fetch('?admin&api=count').then(function(r){return r.json();}).then(function(d){
document.getElementById('open-count').textContent=d.open;
if(d.max>lastMax){lastMax=d.max;beep();document.title=''+baseTitle;
setTimeout(function(){location.reload();},600);}
}).catch(function(){});
},15000);
</script>
<?php endif;?>
</div>
</body>
</html>
