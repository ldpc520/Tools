<?php
// ===== 内联公共模块：安全会话/配置加载/CSRF/超时 =====
function oss_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    // 仅在明确配置信任反向代理时才看转发头，避免伪造
    if (getenv('OSS_TRUST_PROXY') === '1'
        && !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
    return false;
}

/** 以安全参数启动会话（httponly + SameSite=Lax + HTTPS 时 secure） */
function oss_start_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => oss_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** 确保 data/ 目录存在并写入拒绝访问规则（Apache / IIS），Nginx 规则见 api.php 头部注释 */
function oss_ensure_data_protection() {
    $dataDir = __DIR__ . '/data';
    if (!is_dir($dataDir)) { @mkdir($dataDir, 0755, true); }
    if (!is_dir($dataDir)) return $dataDir;
    $ht = $dataDir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    $wc = $dataDir . '/web.config';
    if (!is_file($wc)) {
        @file_put_contents($wc, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n");
    }
    $idx = $dataDir . '/index.html';
    if (!is_file($idx)) { @file_put_contents($idx, ''); }
    return $dataDir;
}

/**
 * 加载配置。查找顺序：
 *  1) data/config.ini（网站目录下 data/ 文件夹，便于管理；data/ 内自动生成
 *     .htaccess/web.config 拒绝规则，Nginx 不认 .htaccess，需另加规则，
 *     见 api.php 头部注释）
 *  2) Web 根目录外 ../config.ini（兼容旧部署已迁移到上一级的用户）
 *  3) 根目录 config.ini（兼容更旧部署）
 * 自动迁移：data/config.ini 不存在时，若配置在上一级或根目录且 data/
 *     可写，自动创建 data/（含防护文件）并把 config.ini 移入 data/，
 *     之后从 data/ 加载且不再警告；不覆盖已有 data/config.ini；
 *     data/ 不可写/迁移失败则静默回退，配置仍在根目录时维持警告，
 *     根目录另有残留一份时警告提示手动删除。
 * 均不存在时自动生成 data/config.ini 模板。
 * 返回 [config数组|false, 配置文件路径|null, 警告数组]
 */
function oss_load_config() {
    $warnings = [];
    $dataConfig = __DIR__ . '/data/config.ini';
    $parentConfig = dirname(__DIR__) . '/config.ini';
    $rootConfig = __DIR__ . '/config.ini';
    $candidates = [$dataConfig, $parentConfig, $rootConfig];
    $configFile = null;
    foreach ($candidates as $p) {
        if (is_file($p)) { $configFile = $p; break; }
    }
    // 自动迁移：data/config.ini 不存在、配置在上一级或根目录时，
    // 创建 data/（含 .htaccess/web.config 防护）并把 config.ini 移入 data/，
    // 之后从 data/ 加载，根目录警告不再出现；不覆盖已有 data/config.ini。
    // data/ 不可写或迁移失败时静默回退原逻辑，不中断请求。
    // 迁移成功后原位置文件不存在，后续请求不会重复尝试。
    if ($configFile !== null && $configFile !== $dataConfig && !is_file($dataConfig)) {
        $dataDir = oss_ensure_data_protection();
        if (is_dir($dataDir) && is_writable($dataDir)) {
            $moved = @rename($configFile, $dataConfig);
            if (!$moved && @copy($configFile, $dataConfig)) {
                @unlink($configFile);
                $moved = true;
            }
            if ($moved && is_file($dataConfig)) {
                $configFile = $dataConfig;
            }
        }
    }
    if ($configFile === null) {
        $dataDir = oss_ensure_data_protection();
        $target = $dataDir . '/config.ini';
        $sample = <<<'INI'
; ============================================
; 对象存储文档管理器 配置文件（示例，不含真实密钥）
;
; config.ini 放在网站目录下的 data/ 文件夹（data/config.ini），程序优先读取它；
; 其次兼容上一级 ../config.ini，最后兼容网站根目录 config.ini。
; 不要把 config.ini 放在网站根目录，否则可能被直接下载泄露密钥！
; Nginx 用户务必加拒绝规则：location ^~ /data/ { deny all; }
; ============================================

[oss]
; 阿里云 AccessKey ID（必填，建议用 RAM 子账号，只授权目标桶读写）
access_key_id = your_oss_access_key_id

; 阿里云 AccessKey Secret（必填）
access_key_secret = your_oss_access_key_secret

; OSS Endpoint，例如: oss-cn-guangzhou.aliyuncs.com
endpoint = oss-cn-your-region.aliyuncs.com

; Bucket 名称，例如: my-bucket
bucket = your-oss-bucket

[app]
; 管理员账号（首次运行在登录页创建；旧配置留空时首次登录自动补设）
username =

; 登录密码（首次运行创建账号时自动写入哈希）。占位符 your_login_password 和默认值 admin123 表示尚未初始化。
; 强烈建议填 password_hash 哈希而不是明文，生成方法（任选其一）：
; php -r "echo password_hash('你的密码', PASSWORD_DEFAULT), PHP_EOL;"
; 把输出的 $2y$... 整串填到下面。
; 注意：密码若含; 或 # 字符，ini 解析会当注释截断，必须用双引号包起来，
; 例如 password = "abc;123#xyz"（哈希不含这两个字符，无此问题）
password = your_login_password

; 会话超时时间（秒），默认 3600；最小 60，最大 604800（7天）
session_timeout = 3600

; 默认后端：oss / cos / r2 / vercel（设置界面可改，缺省 oss）
default_backend = oss

; 可选：限制只能操作某个目录前缀（留空 = 整个桶）
; 例如 prefix = docs/ 表示只能管理 docs/ 下的文件
prefix =

; 调试模式：1 时接口错误会返回上游详情（仅排障时开启，生产环境务必 0）
debug = 0

; ============================================
; 腾讯云 COS 配置（可选，与阿里云 OSS 切换使用）
; 在网页右上角可切换使用哪一个存储后端
; ============================================
[cos]
; 腾讯云 SecretId（必填，建议用子账号最小权限）
secret_id = your_cos_secret_id

; 腾讯云 SecretKey（必填）
secret_key = your_cos_secret_key

; 地域，例如: ap-guangzhou
region = ap-guangzhou

; 存储桶名称，格式: bucket-appid，例如: mybucket-1250000000
bucket = your-cos-bucket-appid

[r2]
; Cloudflare R2（S3 兼容，可选）
account_id = your_r2_account_id
access_key_id = your_r2_access_key_id
secret_access_key = your_r2_secret_access_key
bucket = your-r2-bucket
; 可选：公开访问域名（r2.dev 或自定义域名，带 https://），用于直链
public_url =

[vercel]
; Vercel Blob（可选）：BLOB_READ_WRITE_TOKEN，Token 本身已绑定某个 Blob Store
token = your_vercel_blob_token
; 可选：Store ID（短ID，如 abcd123），用于拼直链 https://<store_id>.public.blob.vercel-storage.com/文件
store_id =
; 兼容旧配置：store_url = https://<store_id>.public.blob.vercel-storage.com（设置界面保存时自动同步）
store_url =
INI;
        if (@file_put_contents($target, $sample) !== false) {
            $configFile = $target;
            $warnings[] = '已自动生成 data/config.ini，请先在登录页创建管理员账号';
        }
    }
    if ($configFile === $rootConfig) {
        $warnings[] = '警告：config.ini 位于 Web 根目录，可能被直接下载泄露密钥！自动迁移到 data/ 失败，请检查网站目录下 data/ 文件夹的写权限，或手动把 config.ini 移入 data/；Nginx 不认 .htaccess，还须按 api.php 头部注释加 location ^~ /data/ { deny all; } 规则';
    } elseif (is_file($rootConfig)) {
        $warnings[] = '警告：Web 根目录仍残留一份 config.ini，可能被直接下载泄露密钥！当前并未使用根目录这份，请手动删除它';
    }
    if ($configFile === $dataConfig) {
        oss_ensure_data_protection();
    }
    $config = $configFile ? @parse_ini_file($configFile, true) : false;
    return [$config, $configFile, $warnings];
}

/** 会话超时秒数（下限 60，上限 7 天，防止填 0/负数导致登录死循环） */
function oss_session_timeout($config) {
    $t = 3600;
    if (is_array($config) && isset($config['app']['session_timeout'])) {
        $t = intval($config['app']['session_timeout']);
    }
    if ($t < 60) $t = 60;
    if ($t > 604800) $t = 604800;
    return $t;
}

/**
 * 判断登录态（含超时）。已登录且未超时返回 true 并刷新活动时间；
 * 超时则销毁会话返回 false。与 api.php 的 needLogin 逻辑一致。
 */
function oss_is_logged_in($config) {
    oss_start_session();
    if (empty($_SESSION['oss_ok'])) return false;
    $timeout = oss_session_timeout($config);
    $last = isset($_SESSION['oss_time']) ? intval($_SESSION['oss_time']) : 0;
    if ($last <= 0 || time() - $last > $timeout) {
        $_SESSION = [];
        session_destroy();
        return false;
    }
    $_SESSION['oss_time'] = time();
    return true;
}

/** 获取（必要时生成）CSRF token */
function oss_csrf_token() {
    oss_start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** 校验请求携带的 CSRF token（POST 字段 csrf 或请求头 X-CSRF-Token） */
function oss_csrf_valid() {
    oss_start_session();
    $sent = '';
    if (!empty($_POST['csrf'])) $sent = (string)$_POST['csrf'];
    elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) $sent = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
    if ($sent === '' || empty($_SESSION['csrf_token'])) return false;
    return hash_equals((string)$_SESSION['csrf_token'], $sent);
}
// ===== 内联公共模块结束 =====
list($config) = oss_load_config();
$appCfg = (is_array($config) && isset($config['app']) && is_array($config['app'])) ? $config['app'] : [];
$pw = (string)($appCfg['password'] ?? '');
$usernameCfg = trim((string)($appCfg['username'] ?? ''));
if ($pw === '' || $pw === 'your_login_password' || $pw === 'admin123') {
    $accountState = 'setup';   // 首次运行：创建管理员账号
} elseif ($usernameCfg === '' || $usernameCfg === 'your_username') {
    $accountState = 'legacy';  // 旧配置：有密码无账号，首次登录补设
} else {
    $accountState = 'ready';
}
$csrfToken = oss_csrf_token();
$isSetup = ($accountState === 'setup');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OSS 文档管理器 - <?= $isSetup ? '创建管理员账号' : '登录' ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC",
                "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
            background: radial-gradient(circle at 20% 15%, rgba(140,183,130,.24), transparent 34%), linear-gradient(145deg,#F2EFE7,#e8efe0);
            min-height: 100vh;
            display: flex; align-items: center; justify-content: center;
            padding: 24px 16px; color: #2f3a2c;
        }
        .card {
            width: 400px; max-width: 100%;
            background: #fffefa; border: 1px solid #ddd8ca; border-radius: 14px;
            box-shadow: 0 18px 45px rgba(63,84,58,.16);
            padding: 40px 40px 28px;
        }
        .logo { text-align: center; margin-bottom: 28px; }
        .logo-box {
            width: 64px; height: 64px; margin: 0 auto 16px;
            background: linear-gradient(135deg,#8CB782,#5f8f57); border-radius: 14px; box-shadow:0 10px 24px rgba(95,143,87,.28);
            display: flex; align-items: center; justify-content: center;
        }
        .logo-box svg { width: 36px; height: 36px; fill: #F2EFE7; }
        .logo h1 { font-size: 22px; font-weight: 600; color: #2f3a2c; letter-spacing: 1px; }
        .logo p { font-size: 13px; color: #7a8172; margin-top: 6px; }
        .note {
            background: #eef4e8; border: 1px solid #cbdfc1; color: #527f4b;
            border-radius: 6px; padding: 10px 12px;
            font-size: 13px; line-height: 1.7; margin-bottom: 20px;
        }
        .field { position: relative; margin-bottom: 18px; }
        .field .icon {
            position: absolute; left: 13px; top: 50%; transform: translateY(-50%);
            width: 18px; height: 18px; fill: #a8b09f; pointer-events: none;
            transition: fill .2s;
        }
        .field input {
            width: 100%; height: 42px; padding: 0 14px 0 42px;
            border: 1px solid #d8d2c4; border-radius: 8px;
            font-size: 14px; color: #2f3a2c; outline: none; background: #fffefa;
            transition: border-color .2s, box-shadow .2s;
        }
        .field input::placeholder { color: #a8b09f; }
        .field input:focus {
            border-color: #8CB782;
            box-shadow: 0 0 0 3px rgba(140,183,130,.22);
        }
        .field:focus-within .icon { fill: #527f4b; }
        .btn {
            width: 100%; height: 42px; border: 1px solid #8CB782; border-radius: 8px;
            background: #fffefa; color: #527f4b;
            font-size: 15px; font-weight: 600; letter-spacing: 2px; cursor: pointer;
            transition: background .2s;
            display: flex; align-items: center; justify-content: center;
        }
        .btn:hover { background: rgba(140,183,130,.16); border-color:#6fa365; color:#466f40; }
        .btn:active { background: rgba(140,183,130,.24); }
        .btn:disabled { opacity: .55; cursor: not-allowed; }
        .btn .spin {
            display: none; width: 18px; height: 18px;
            border: 2px solid rgba(140,183,130,.35); border-top-color: #527f4b;
            border-radius: 50%; animation: spin .7s linear infinite;
        }
        .btn.loading .spin { display: block; }
        .btn.loading .txt { display: none; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .msg { text-align: center; min-height: 22px; margin-top: 12px; font-size: 13px; }
        .msg.error { color: #f56c6c; }
        .msg.ok { color: #527f4b; }
        .footer {
            text-align: center; margin-top: 22px; padding-top: 18px;
            border-top: 1px solid #e3ded0;
            color: #9aa392; font-size: 12px; line-height: 1.8;
        }
        @media (max-width: 480px) {
            .card { padding: 32px 24px 24px; }
        }

        /* 风格1「宝塔克制动效」：登录卡原位展开入场 */
        body>*{animation:riseIn .4s cubic-bezier(.22,.8,.36,1)}
        button{transition:background .25s,color .25s,border-color .25s,transform .15s}
        button:active{transform:scale(.96)}
        @keyframes riseIn{from{opacity:0;transform:translateY(12px) scale(.98)}to{opacity:1;transform:none}}
        @media(prefers-reduced-motion:reduce){*,*::before,*::after{animation:none !important;transition:none !important}}
    </style>
</head>
<body>
    <div class="card">
        <div class="logo">
            <div class="logo-box">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19.35 10.04A7.49 7.49 0 0 0 12 4a7.5 7.5 0 0 0-7.1 5.16A5.5 5.5 0 0 0 6 20h13a5 5 0 0 0 .35-9.96z"/></svg>
            </div>
            <h1><?= $isSetup ? '创建管理员账号' : 'OSS 文档管理器' ?></h1>
            <p><?= $isSetup ? '首次运行，请设置管理员账号和密码' : '对象存储 · 在线编辑' ?></p>
        </div>

        <?php if ($accountState === 'legacy'): ?>
        <div class="note">首次补设账号：输入想用的账号和现有登录密码，登录成功后自动保存，之后须用该账号登录。</div>
        <?php endif; ?>

        <form id="form" autocomplete="on">
            <div class="field">
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a5 5 0 1 0-5-5 5 5 0 0 0 5 5zm0 2c-3.31 0-10 1.67-10 5v3h20v-3c0-3.33-6.69-5-10-5z"/></svg>
                <input type="text" id="username" name="username"
                       placeholder="<?= $isSetup ? '设置账号' : '请输入账号' ?>"
                       autocomplete="username" autofocus>
            </div>
            <div class="field">
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8h-1V6a5 5 0 0 0-10 0v2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10a2 2 0 0 0-2-2zm-6 9a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm3.1-9H8.9V6a3.1 3.1 0 0 1 6.2 0z"/></svg>
                <input type="password" id="pwd" name="password"
                       placeholder="<?= $isSetup ? '设置密码（至少 8 位）' : '请输入密码' ?>"
                       autocomplete="<?= $isSetup ? 'new-password' : 'current-password' ?>">
            </div>
            <?php if ($isSetup): ?>
            <div class="field">
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8h-1V6a5 5 0 0 0-10 0v2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10a2 2 0 0 0-2-2zm-6 9a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm3.1-9H8.9V6a3.1 3.1 0 0 1 6.2 0z"/></svg>
                <input type="password" id="pwd2" placeholder="确认密码" autocomplete="new-password">
            </div>
            <?php endif; ?>

            <button type="submit" class="btn" id="btn">
                <span class="spin"></span>
                <span class="txt"><?= $isSetup ? '创建并登录' : '登 录' ?></span>
            </button>
            <div class="msg" id="msg"></div>
        </form>

        <div class="footer">
            <?= $isSetup
                ? '创建后自动登录，存储信息在「设置」里填写'
                : 'OSS / COS / R2 / Vercel Blob 对象存储管理' ?>
        </div>
    </div>

    <script>
        const ACCOUNT_STATE = <?= json_encode($accountState) ?>;
        const CSRF_TOKEN = <?= json_encode($csrfToken) ?>;

        // 统一 fetch 封装：先取 text 再 JSON.parse，非 JSON 抛出具体原因
        function errMsg(e) { return (e && e.message) ? e.message : String(e || '未知错误'); }
        async function apiFetch(url, options) {
            let resp;
            try { resp = await fetch(url, options); }
            catch (e) { throw new Error('无法连接服务器：' + errMsg(e)); }
            const text = await resp.text();
            try { return JSON.parse(text); }
            catch (e) {
                const snippet = text.replace(/\s+/g, ' ').trim().slice(0, 120);
                throw new Error('服务器返回非 JSON 内容（HTTP ' + resp.status + '）'
                    + (snippet ? '：' + snippet : '：响应为空')
                    + '。请查看服务器 data/error.log');
            }
        }

        // 已登录自动进入管理页：先调 api check 确认，再跳转；带防循环守卫。
        // 首次创建账号状态下不自动跳（未创建前不能进入管理页）。
        (async function autoEnter() {
            if (ACCOUNT_STATE === 'setup') return;
            const params = new URLSearchParams(location.search);
            if (params.has('manual')) return;
            const msg = document.getElementById('msg');
            function guardAllow() {
                try {
                    const now = Date.now();
                    let g = JSON.parse(sessionStorage.getItem('oss_redirect_guard') || '{}');
                    if (!g.ts || now - g.ts > 10000) g = { count: 0, ts: now };
                    g.count++;
                    sessionStorage.setItem('oss_redirect_guard', JSON.stringify(g));
                    return g.count <= 3;
                } catch (e) { return true; }
            }
            let r;
            try {
                const fd = new FormData();
                fd.append('action', 'check');
                r = await apiFetch('api.php', { method: 'POST', body: fd });
            } catch (e) {
                return; // 检查失败停留登录页，不跳转
            }
            if (r.code !== 200) return;
            if (!guardAllow()) {
                msg.textContent = '检测到页面反复跳转，已停止自动进入。请手动登录，或查看服务器 data/error.log。';
                msg.className = 'msg error';
                return;
            }
            msg.textContent = '已登录，正在进入管理页...';
            msg.className = 'msg ok';
            location.href = 'manager.php';
        })();

        document.getElementById('form').addEventListener('submit', async e => {
            e.preventDefault();
            const username = document.getElementById('username').value.trim();
            const pwd = document.getElementById('pwd').value; // 密码不 trim，可含首尾空格
            const pwd2El = document.getElementById('pwd2');
            const btn = document.getElementById('btn');
            const msg = document.getElementById('msg');
            const fail = t => { msg.textContent = t; msg.className = 'msg error'; };
            msg.textContent = ''; msg.className = 'msg';

            if (!username) { fail('请输入账号'); return; }
            if (!pwd) { fail('请输入密码'); return; }
            if (ACCOUNT_STATE === 'setup') {
                if (pwd.length < 8) { fail('密码至少 8 位'); return; }
                if (pwd !== pwd2El.value) { fail('两次输入的密码不一致'); return; }
            }

            btn.classList.add('loading'); btn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('action', ACCOUNT_STATE === 'setup' ? 'setupAccount' : 'login');
                fd.append('username', username);
                fd.append('password', pwd);
                if (ACCOUNT_STATE === 'setup') {
                    fd.append('confirm_password', pwd2El.value);
                    fd.append('csrf', CSRF_TOKEN);
                }
                const r = await apiFetch('api.php', { method: 'POST', body: fd });
                if (r.code === 200) {
                    try { sessionStorage.removeItem('oss_redirect_guard'); } catch (e) {}
                    msg.textContent = (r.message || '登录成功') + '，正在跳转...';
                    msg.className = 'msg ok';
                    setTimeout(() => { location.href = 'manager.php'; }, 400);
                } else {
                    fail(r.message || '账号或密码错误');
                    btn.classList.remove('loading'); btn.disabled = false;
                    // 已被他人抢先创建/状态变化时刷新页面切到登录窗口
                    if (r.code === 409) setTimeout(() => location.reload(), 1200);
                }
            } catch (e) {
                fail(errMsg(e));
                btn.classList.remove('loading'); btn.disabled = false;
            }
        });
    </script>
</body>
</html>
