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
// 未登录或会话超时跳回登录页（先判超时再刷新，与 api.php 一致）
if (!oss_is_logged_in($config)) {
    header('Location: index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OSS 文档管理器</title>
    <style>
        /* ============ 主题变量 ============ */
        :root, [data-theme="dark"] {
            --bg1:#172118; --bg2:#202b20; --bg3:#2b382b;
            --tx1:#F2EFE7; --tx2:#b7c0af;
            --ac:#8CB782; --ac2:#a9cca1; --ac-deep:#527f4b;
            --gr:#8CB782; --rd:#ff8a80; --yw:#ffd43b;
            --bd:rgba(242,239,231,0.11);
            --ln-bg:#1b261c; --ln-tx:rgba(242,239,231,0.28);
            --row-hover:rgba(140,183,130,0.10);
            --row-on:rgba(140,183,130,0.22);
            --r:10px;
            --shadow:0 10px 30px rgba(0,0,0,0.35);
        }
        [data-theme="light"] {
            --bg1:#F2EFE7; --bg2:#fffefa; --bg3:#e9e5d9;
            --tx1:#2f3a2c; --tx2:#6e7768;
            --ac:#8CB782; --ac2:#527f4b; --ac-deep:#466f40;
            --gr:#527f4b; --rd:#d64545; --yw:#c47b12;
            --bd:rgba(82,127,75,0.16);
            --ln-bg:#ece8dc; --ln-tx:rgba(47,58,44,0.32);
            --row-hover:rgba(140,183,130,0.13);
            --row-on:rgba(140,183,130,0.26);
            --r:10px;
            --shadow:0 10px 30px rgba(63,84,58,0.13);
        }

        * { margin:0; padding:0; box-sizing:border-box; }
        html,body { height:100%; }
        body {
            font-family:'Segoe UI','PingFang SC','Microsoft YaHei','Consolas',monospace;
            background:var(--bg1); color:var(--tx1);
            height:100vh; display:flex; flex-direction:column; overflow:hidden;
            transition:background .3s, color .3s;
        }
        ::-webkit-scrollbar { width:6px; height:6px; }
        ::-webkit-scrollbar-track { background:transparent; }
        ::-webkit-scrollbar-thumb { background:var(--bd); border-radius:4px; }
        ::-webkit-scrollbar-thumb:hover { background:var(--ac); }

        /* ============ 顶部栏 ============ */
        .topbar {
            display:flex; align-items:center; justify-content:space-between;
            flex-wrap:wrap; gap:8px; padding:9px 16px;
            background:var(--bg2); border-bottom:1px solid var(--bd);
            flex-shrink:0; z-index:10; box-shadow:var(--shadow);
        }
        .top-l { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
        .top-r { display:flex; align-items:center; gap:8px; flex-wrap:wrap; flex:1; justify-content:center; min-width:260px; }
        .brand { display:flex; align-items:center; gap:8px; font-size:16px; font-weight:700; }
        .brand .bicon {
            width:32px; height:32px; background:linear-gradient(135deg,var(--ac),var(--ac2));
            border-radius:9px; display:flex; align-items:center; justify-content:center; font-size:16px;
            box-shadow:0 4px 12px rgba(140,183,130,.38);
        }
        .brand span:last-child { letter-spacing:.5px; }

        .btn {
            height:30px; padding:0 15px; border:none; border-radius:9px; font-size:13px;
            font-weight:600; cursor:pointer; transition:all .2s; display:inline-flex;
            align-items:center; justify-content:center; gap:5px; white-space:nowrap;
            box-sizing:border-box; line-height:1; font-family:inherit;
        }
        #themebtn { width:30px; padding:0; }
        /* 荷叶绿按钮：浅底、绿边、深绿字、圆角；删除类红边红字 */
        .btn-p, .btn-s, .btn-o { background:#fff; border:1px solid var(--ac); color:var(--ac); border-radius:9px; }
        .btn-p:hover, .btn-s:hover, .btn-o:hover { background:rgba(140,183,130,.16); border-color:var(--ac2); color:var(--ac2); }
        .btn-d { background:#fff; border:1px solid var(--rd); color:var(--rd); border-radius:9px; }
        .btn-d:hover { background:rgba(255,107,107,.08); border-color:var(--rd); }
        .btn:disabled { opacity:.4; cursor:not-allowed; transform:none!important; box-shadow:none!important; }

        /* 新建下拉菜单 */
        .menu-wrap { position:relative; display:inline-flex; }
        .dropdown {
            position:absolute; top:calc(100% + 6px); left:0; min-width:150px; z-index:1000;
            background:var(--bg2); border:1px solid var(--bd); border-radius:10px;
            box-shadow:var(--shadow); padding:5px; display:none;
        }
        .dropdown.show { display:block; }
        .dropdown .ctx-item { white-space:nowrap; }
        /* 当前目录面包屑 */
        .crumb {
            display:flex; align-items:center; gap:6px; padding:7px 10px;
            border-bottom:1px solid var(--bd); font-size:12px; color:var(--tx2);
            overflow:hidden; white-space:nowrap;
        }
        .crumb .path { overflow:hidden; text-overflow:ellipsis; flex:1; }
        .crumb button {
            background:#fff; border:1px solid var(--ac); color:var(--ac);
            border-radius:9px; height:30px; padding:0 15px; font-size:13px; font-weight:600;
            cursor:pointer; flex-shrink:0; box-sizing:border-box; font-family:inherit;
        }
        .crumb button:hover { background:rgba(140,183,130,.16); border-color:var(--ac2); color:var(--ac2); }
        .fitem.folder .fn { color:var(--tx1); font-weight:600; }

        /* 后端切换下拉框 */
        .sel {
            height:30px; padding:0 12px; border-radius:9px; font-size:13px; font-weight:600; box-sizing:border-box;
            background:var(--bg3); color:var(--tx1); border:1px solid var(--bd);
            outline:none; cursor:pointer; transition:all .2s; max-width:160px;
        }
        .sel:hover, .sel:focus { border-color:var(--ac); }
        .sel option { background:var(--bg2); color:var(--tx1); }

        /* ============ 直链区 ============ */
        .link-wrap {
            display:inline-flex; align-items:center; gap:6px;
            background:color-mix(in srgb, var(--ac) 10%, transparent);
            border:1px solid var(--ac); border-radius:9px; padding:0 0 0 12px; height:30px; box-sizing:border-box;
            transition:all .3s; max-width:100%;
        }
        .link-wrap.hidden { display:none; }
        .link-wrap #link {
            background:transparent; border:none; outline:none; height:28px;
            color:var(--ac); font-size:13px; font-family:'Consolas','Courier New',monospace;
            width:min(55vw, 480px);
        }
        .link-wrap #link::placeholder { color:var(--tx2); opacity:.7; }
        .link-wrap .btn { flex-shrink:0; height:30px; margin:-1px 0; }

        /* ============ 主区域 ============ */
        .main { display:flex; flex:1; overflow:hidden; }
        .sidebar {
            width:280px; background:var(--bg2); border-right:1px solid var(--bd);
            display:flex; flex-direction:column; flex-shrink:0; transition:width .25s;
        }
        .sb-head {
            padding:13px 16px; border-bottom:1px solid var(--bd);
            display:flex; align-items:center; justify-content:space-between;
        }
        .sb-head h3 { font-size:12px; font-weight:600; color:var(--tx2); text-transform:uppercase; letter-spacing:1px; display:flex; align-items:center; gap:6px; }
        .sb-head h3::before { content:''; width:4px; height:14px; border-radius:2px; background:linear-gradient(135deg,var(--ac),var(--ac2)); }
        .sb-list { flex:1; overflow-y:auto; padding:6px; }
        .fitem {
            display:flex; align-items:center; gap:8px; padding:9px 10px; border-radius:8px;
            cursor:pointer; transition:all .15s; font-size:12.5px; color:var(--tx2); margin-bottom:1px;
            -webkit-touch-callout:none; -webkit-user-select:none; user-select:none;
        }
        .fitem:hover { background:var(--row-hover); color:var(--tx1); }
        .fitem.on { background:var(--row-on); color:var(--ac); }
        .fitem .fi { font-size:15px; flex-shrink:0; display:inline-flex; align-items:center; }
        .fitem .fn { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; flex:1; }
        .fitem .fs { font-size:10px; color:var(--tx2); opacity:.6; margin-left:auto; flex-shrink:0; }
        .fitem .fm { font-size:10px; color:var(--tx2); opacity:.5; flex-shrink:0; display:none; }
        .sb-empty { text-align:center; padding:40px 20px; color:var(--tx2); font-size:12px; line-height:1.7; }

        /* 编辑器 */
        .editor-wrap { flex:1; display:flex; flex-direction:column; overflow:hidden; }
        .e-toolbar {
            display:flex; align-items:center; justify-content:space-between; gap:10px;
            padding:8px 18px; background:var(--bg2); border-bottom:1px solid var(--bd);
        }
        .e-toolbar .cur {
            font-size:12px; color:var(--tx2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
            background:var(--bg3); border:1px solid var(--bd); padding:5px 12px; border-radius:20px;
            display:inline-flex; align-items:center; gap:6px; max-width:60%;
        }
        .e-toolbar .cur::before { content:'📄'; font-size:13px; }
        .e-toolbar .cur b { color:var(--ac); font-weight:600; }
        .e-toolbar .acts { display:flex; gap:6px; flex-shrink:0; }
        .e-body { flex:1; position:relative; overflow:hidden; }
        .ln {
            position:absolute; left:0; top:0; bottom:0; width:48px; background:var(--ln-bg);
            border-right:1px solid var(--bd); padding:12px 0; text-align:right;
            font-family:'Consolas','Courier New',monospace; font-size:13px; line-height:1.65;
            color:var(--ln-tx); overflow:hidden; user-select:none;
        }
        .ln span { display:block; padding-right:10px; }
        textarea#ed {
            position:absolute; left:48px; top:0; right:0; bottom:0; width:calc(100% - 48px);
            background:var(--bg1); color:var(--tx1); border:none; outline:none; resize:none;
            padding:12px 18px; font-family:'Consolas','Courier New','Microsoft YaHei',monospace;
            font-size:13px; line-height:1.65; tab-size:4; white-space:pre; transition:background .3s,color .3s;
        }
        textarea#ed::placeholder { color:var(--tx2); opacity:.6; }

        /* 状态栏 */
        .status {
            display:flex; align-items:center; justify-content:space-between; gap:10px;
            padding:5px 18px; background:var(--bg2); border-top:1px solid var(--bd);
            font-size:11px; color:var(--tx2); flex-shrink:0;
        }
        .status .sl { display:flex; gap:14px; align-items:center; }
        .sd { width:7px; height:7px; border-radius:50%; background:var(--tx2); }
        .sd.ok { background:var(--gr); box-shadow:0 0 6px rgba(64,192,87,.4); }
        .sd.dirty { background:var(--yw); box-shadow:0 0 6px rgba(255,212,59,.4); animation:blink 1.4s infinite; }
        .sd.err { background:var(--rd); box-shadow:0 0 6px rgba(255,107,107,.4); }
        @keyframes blink { 0%,100%{opacity:1;} 50%{opacity:.3;} }

        /* Toast：底部居中、层级低于设置弹窗(1100)、不拦截点击，不挡操作 */
        #toasts {
            position:fixed; left:50%; bottom:22px; transform:translateX(-50%);
            z-index:900; display:flex; flex-direction:column; align-items:center;
            gap:8px; pointer-events:none; width:max-content; max-width:92vw;
        }
        .toast {
            padding:11px 22px; border-radius:var(--r); text-align:center;
            color:#fff; font-size:13px; font-weight:500;
            animation:tin .35s cubic-bezier(.16,1,.3,1); box-shadow:0 10px 30px rgba(0,0,0,.4);
            backdrop-filter:blur(10px); max-width:92vw; pointer-events:none;
        }
        .toast.g { background:rgba(64,192,87,.92); }
        .toast.r { background:rgba(255,107,107,.92); }
        .toast.b { background:rgba(82,127,75,.94); }
        @keyframes tin { from{opacity:0;transform:translateY(16px);} to{opacity:1;transform:translateY(0);} }

        /* 右键菜单 */
        .ctxmenu {
            position:fixed; display:none; z-index:1000; min-width:150px;
            background:var(--bg2); border:1px solid var(--bd); border-radius:10px;
            box-shadow:var(--shadow); padding:5px; overflow:hidden;
        }
        .ctx-item {
            height:30px; padding:0 12px; border-radius:7px; font-size:13px; box-sizing:border-box; color:var(--tx1);
            cursor:pointer; display:flex; align-items:center; gap:8px; transition:background .15s;
        }
        .ctx-item:hover { background:var(--row-hover); }
        .ctx-item.danger { color:var(--rd); }
        .ctx-item.danger:hover { background:rgba(255,107,107,.1); }

        /* 设置面板 */
        .modal-mask {
            position:fixed; inset:0; z-index:1100; display:none;
            background:rgba(0,0,0,.55); backdrop-filter:blur(3px);
            align-items:flex-start; justify-content:center; overflow-y:auto; padding:24px 12px;
        }
        .modal-mask.show { display:flex; }
        .modal {
            width:min(640px,100%); background:var(--bg2); border:1px solid var(--bd);
            border-radius:16px; box-shadow:var(--shadow); padding:20px 22px 22px;
        }
        .modal h2 { font-size:16px; display:flex; align-items:center; justify-content:space-between; }
        .modal .sub { font-size:12px; color:var(--tx2); margin:6px 0 4px; line-height:1.6; }
        .set-sec { margin-top:12px; border:1px solid var(--bd); border-radius:12px; padding:6px 16px 14px; }
        .set-head {
            width:100%; background:none; border:none; cursor:pointer; text-align:left;
            min-height:30px; padding:5px 0; display:flex; align-items:center; gap:7px;
            font-size:13.5px; font-weight:700; color:var(--tx1); font-family:inherit;
        }
        .set-head .chev {
            margin-left:auto; font-size:12px; color:var(--tx2); flex-shrink:0;
            transition:transform .25s; display:inline-block;
        }
        .set-sec.collapsed .set-head .chev { transform:rotate(-90deg); }
        .set-sec.collapsed { padding-bottom:6px; }
        .set-sec.collapsed .set-body { display:none; }
        .set-body { padding-top:6px; }
        .set-sec h3 { font-size:13.5px; display:flex; align-items:center; gap:6px; }
        .test-status { font-size:12px; align-self:center; }
        .test-status.ok { color:var(--gr); }
        .test-status.err { color:var(--rd); }
        .test-status.ing { color:var(--tx2); }
        .set-head .tag { font-size:10.5px; font-weight:600; padding:2px 8px; border-radius:20px; }
        .tag.ok { background:rgba(64,192,87,.15); color:var(--gr); }
        .tag.no { background:rgba(255,107,107,.12); color:var(--rd); }
        .set-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px 14px; }
        .set-field { display:flex; flex-direction:column; gap:4px; }
        .set-field.full { grid-column:1 / -1; }
        .set-field label { font-size:11.5px; color:var(--tx2); font-weight:600; }
        .set-field input, .set-field select {
            height:30px; padding:0 11px; border-radius:9px; box-sizing:border-box; border:1px solid var(--bd);
            background:var(--bg3); color:var(--tx1); outline:none; font-size:13px; width:100%;
        }
        .set-field input:focus, .set-field select:focus { border-color:var(--ac); }
        .set-field .hint { font-size:11px; color:var(--tx2); opacity:.8; }
        .set-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
        .modal-foot { display:flex; gap:8px; justify-content:flex-end; margin-top:18px; flex-wrap:wrap; }
        @media (max-width:560px) { .set-grid { grid-template-columns:1fr; } }

        /* ============ 图片预览（内嵌在编辑器区域，不弹窗） ============ */
        .img-view {
            position:absolute; inset:0; display:flex; flex-direction:column;
            background:var(--bg1);
        }
        .img-view[hidden] { display:none; }
        .img-stage {
            flex:1; min-height:0; display:flex; align-items:center; justify-content:center;
            padding:18px; overflow:hidden;
            background:
                repeating-conic-gradient(var(--bg3) 0% 25%, var(--bg2) 0% 50%) 0 0/24px 24px;
        }
        .img-stage img {
            max-width:100%; max-height:100%; object-fit:contain;
            border-radius:8px; box-shadow:var(--shadow);
        }
        .img-bar {
            display:flex; align-items:center; gap:8px; flex-wrap:wrap;
            padding:9px 18px; background:var(--bg2); border-top:1px solid var(--bd);
        }
        .preview-meta {
            font-size:12.5px; color:var(--tx2); word-break:break-all;
            flex:1; min-width:160px;
        }
        .preview-actions { display:flex; gap:8px; flex-wrap:wrap; margin-left:auto; }

        /* ============ 响应式 ============ */
        #sbToggle { display:inline-flex; padding:0 10px; }
        #sbBackdrop { display:none; }
        @media (max-width:768px) {
            .topbar { padding:8px 10px; gap:6px; }
            .top-l { gap:6px; }
            .brand span:last-child { display:none; }
            #sbToggle { display:inline-flex; padding:0 10px; }
            .btn { padding:0 10px; font-size:12.5px; }
            .top-r { min-width:100%; justify-content:flex-start; gap:6px; }
            .link-wrap { flex:1 1 100%; order:2; }
            .link-wrap #link { flex:1; width:auto; min-width:0; }
            .sel { max-width:130px; padding:0 8px; }
            .main { position:relative; }
            .sidebar {
                position:fixed; left:0; top:0; bottom:0; z-index:60;
                width:min(84vw,300px); transform:translateX(-105%);
                transition:transform .25s; box-shadow:var(--shadow);
            }
            .sidebar.show { transform:translateX(0); }
            #sbBackdrop {
                display:block; position:fixed; inset:0; z-index:55;
                background:rgba(0,0,0,.45); opacity:0; pointer-events:none; transition:opacity .25s;
            }
            #sbBackdrop.show { opacity:1; pointer-events:auto; }
            .fitem { padding:11px 10px; font-size:13px; }
            .e-toolbar { padding:7px 10px; }
            .e-toolbar .cur { max-width:100%; }
            .ln { width:36px; font-size:12px; }
            .ln span { padding-right:7px; }
            textarea#ed { left:36px; width:calc(100% - 36px); padding:10px; font-size:14px; }
            .status { padding:5px 10px; flex-wrap:wrap; }
            #chars, #lines { display:none; }
            .img-stage { padding:10px; }
            .img-bar { padding:8px 10px; }
            .preview-actions { margin-left:0; }
            .modal-mask { padding:12px 8px; }
            .modal { padding:16px 14px; border-radius:12px; }
            .set-field input, .set-field select, #search { font-size:16px; }
            .ctxmenu { min-width:170px; }
            .ctx-item { height:38px; font-size:14px; }
            .dropdown { min-width:170px; }
        }

        /* 风格1「宝塔克制动效」：入场错落/原位展开/克制过渡 */
        .topbar{animation:riseIn .35s cubic-bezier(.22,.8,.36,1)}
        .sidebar{animation:riseIn .4s cubic-bezier(.22,.8,.36,1)}
        .editor-wrap{animation:riseIn .45s cubic-bezier(.22,.8,.36,1)}
        .btn{transition:background .25s,color .25s,border-color .25s,transform .15s}
        .btn:active{transform:scale(.96)}
        .fitem{animation:itemIn .32s cubic-bezier(.22,.8,.36,1) backwards}
        .sb-list .fitem:nth-child(2){animation-delay:40ms}
        .sb-list .fitem:nth-child(3){animation-delay:80ms}
        .sb-list .fitem:nth-child(4){animation-delay:120ms}
        .sb-list .fitem:nth-child(5){animation-delay:160ms}
        .sb-list .fitem:nth-child(6){animation-delay:200ms}
        .sb-list .fitem:nth-child(7){animation-delay:240ms}
        .sb-list .fitem:nth-child(8){animation-delay:280ms}
        .sb-list .fitem:nth-child(n+9){animation-delay:320ms}
        .dropdown.show{animation:dropIn .22s cubic-bezier(.22,.8,.36,1);transform-origin:top left}
        .ctxmenu{animation:dropIn .2s cubic-bezier(.22,.8,.36,1);transform-origin:top left}
        .modal-mask.show .modal{animation:modalIn .3s cubic-bezier(.22,.8,.36,1)}
        @keyframes riseIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}
        @keyframes itemIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
        @keyframes dropIn{from{opacity:0;transform:scale(.96) translateY(-4px)}to{opacity:1;transform:none}}
        @keyframes modalIn{from{opacity:0;transform:scale(.96) translateY(10px)}to{opacity:1;transform:none}}
        /* 上传进度面板 + 拖放提示 */
        #upPanel{position:fixed;right:18px;bottom:18px;z-index:950;width:min(340px,92vw);
          background:var(--bg2);border:1px solid var(--bd);border-radius:12px;box-shadow:var(--shadow);
          padding:14px 16px;display:none}
        #upPanel.show{display:block;animation:riseIn .3s cubic-bezier(.22,.8,.36,1)}
        #upPanel .up-title{font-size:13px;font-weight:600;color:var(--tx1);margin-bottom:8px}
        #upPanel .up-bar{height:8px;border-radius:99px;background:var(--bg3);overflow:hidden}
        #upPanel .up-fill{height:100%;width:0;background:var(--ac);border-radius:99px;transition:width .3s}
        #upPanel .up-info{font-size:12px;color:var(--tx2);margin-top:8px;word-break:break-all}
        #dropMask{position:fixed;inset:0;z-index:1200;display:none;align-items:center;justify-content:center;
          background:rgba(140,183,130,.14);border:3px dashed var(--ac);color:var(--ac2);
          font-size:20px;font-weight:700;pointer-events:none}
        #dropMask.show{display:flex}
        @media(prefers-reduced-motion:reduce){
          *,*::before,*::after{animation:none !important;transition:none !important}
        }

        /* ===== UI 配色 v1.2.2：荷叶绿 #8CB782 + 珍珠灰 #F2EFE7 素雅配色 ===== */
        .topbar { background:linear-gradient(90deg,#F2EFE7,#eef3e7 58%,#e2ecda); border-bottom:1px solid #d5dfca; box-shadow:0 2px 12px rgba(95,143,87,.14); }
        [data-theme="dark"] .topbar { background:linear-gradient(90deg,#202b20,#273627 58%,#1d291e); border-bottom-color:rgba(140,183,130,.28); }
        .topbar .brand span { color:#3f633a; }
        [data-theme="dark"] .topbar .brand span { color:#F2EFE7; }
        .sidebar { background:linear-gradient(180deg,#f8f6ef,#edf3e7); border-right:1px solid #d5dfca; transition:margin-left .35s cubic-bezier(.4,0,.2,1); }
        [data-theme="dark"] .sidebar { background:linear-gradient(180deg,#202b20,#192419); border-right-color:rgba(140,183,130,.22); }
        .sidebar .sb-head h3 { color:#466f40; letter-spacing:2px; }
        [data-theme="dark"] .sidebar .sb-head h3 { color:#cfe2c6; }
        .sidebar #search { background:#fffefa !important; border-color:#c9dcc0 !important; color:#2f3a2c !important; }
        [data-theme="dark"] .sidebar #search { background:rgba(242,239,231,.07) !important; border-color:rgba(140,183,130,.34) !important; color:#F2EFE7 !important; }
        .fitem { position:relative; overflow:hidden; border-radius:10px; }
        .fitem::before { content:''; position:absolute; inset:0; pointer-events:none; opacity:0; transition:opacity .25s;
            background:radial-gradient(180px circle at var(--mx,50%) var(--my,50%), rgba(140,183,130,.24), transparent 65%); }
        .fitem:hover::before { opacity:1; }
        .fitem:hover { background:rgba(140,183,130,.13); }
        .fitem.on { background:rgba(140,183,130,.26); box-shadow:inset 3px 0 0 #8CB782; color:#3f633a; }
        [data-theme="dark"] .fitem.on { color:#dcebd4; }
        body.sb-collapsed .sidebar { margin-left:-280px; }
        /* 形变提交：保存按钮 */
        #saveBtn { position:relative; overflow:hidden; transition:all .3s cubic-bezier(.4,0,.2,1); min-width:64px; }
        #saveBtn.morph-loading { min-width:40px; border-radius:99px; pointer-events:none; }
        #saveBtn.morph-ok { background:#527f4b !important; color:#F2EFE7 !important; border-color:#527f4b !important; }
        #saveBtn.morph-err { background:#e03131 !important; color:#fff !important; border-color:#e03131 !important; }
        .spin { display:inline-block; width:14px; height:14px; border:2px solid rgba(255,255,255,.4); border-top-color:#fff; border-radius:50%; animation:spin .7s linear infinite; vertical-align:-2px; }
        @keyframes spin { to { transform:rotate(360deg); } }
        /* 长按确认：批量删除进度填充 */
        #batchDelBtn { position:relative; overflow:hidden; }
        #batchDelBtn .hold-fill { position:absolute; inset:0; width:0; background:rgba(224,49,49,.35); pointer-events:none; }
        /* 果冻开关：设置里的复选框 */
        .set-sec input[type=checkbox], .modal input[type=checkbox] { appearance:none; width:42px; height:24px; border-radius:99px;
            background:var(--bg3); border:1px solid var(--bd); position:relative; cursor:pointer; vertical-align:middle; transition:background .25s; flex-shrink:0; }
        .set-sec input[type=checkbox]::after, .modal input[type=checkbox]::after { content:''; position:absolute; top:2px; left:2px; width:18px; height:18px;
            border-radius:50%; background:#fff; box-shadow:0 1px 4px rgba(0,0,0,.25); transition:left .35s cubic-bezier(.34,1.8,.4,1), width .2s; }
        .set-sec input[type=checkbox]:checked, .modal input[type=checkbox]:checked { background:#8CB782; border-color:#6fa365; }
        .set-sec input[type=checkbox]:checked::after, .modal input[type=checkbox]:checked::after { left:20px; }
        .set-sec input[type=checkbox]:active::after, .modal input[type=checkbox]:active::after { width:24px; }
        /* Popover 上传菜单 */
        .dropdown { border-radius:12px; box-shadow:0 12px 32px rgba(47,58,44,.18); transform-origin:top left; }
        /* Toast/Message 圆角化 */
        .toast { border-radius:12px !important; box-shadow:0 10px 28px rgba(0,0,0,.22); }
        @media (prefers-reduced-motion: reduce) { .sidebar, #saveBtn { transition:none; } .spin { animation:none; } }
        /* 荷叶绿作强调、珍珠灰作底色；文字按钮使用同色系深一档，保证可读性 */
        ::selection { background:rgba(140,183,130,.38); color:var(--tx1); }
        .brand .bicon { background:linear-gradient(135deg,#8CB782,#5f8f57); color:#F2EFE7; }
        .btn-p, .btn-s, .btn-o, .crumb button { background:#fffefa; border-color:#8CB782; color:#527f4b; }
        .btn-p:hover, .btn-s:hover, .btn-o:hover, .crumb button:hover { background:rgba(140,183,130,.16); border-color:#6fa365; color:#466f40; }
        .btn-d { background:#fffefa; }
        [data-theme="dark"] .btn-p, [data-theme="dark"] .btn-s, [data-theme="dark"] .btn-o, [data-theme="dark"] .crumb button {
            background:rgba(242,239,231,.07); border-color:rgba(140,183,130,.72); color:#b9d8af;
        }
        [data-theme="dark"] .btn-p:hover, [data-theme="dark"] .btn-s:hover, [data-theme="dark"] .btn-o:hover, [data-theme="dark"] .crumb button:hover {
            background:rgba(140,183,130,.18); border-color:#8CB782; color:#F2EFE7;
        }
        [data-theme="dark"] .btn-d { background:rgba(242,239,231,.07); }
        .link-wrap { background:rgba(140,183,130,.13); border-color:rgba(140,183,130,.75); }
        .link-wrap #link, .e-toolbar .cur b { color:var(--ac2); }
        .fitem.on .fn { color:inherit; }
        .set-sec { background:rgba(242,239,231,.55); }
        [data-theme="dark"] .set-sec { background:rgba(242,239,231,.035); }
        .set-field input:focus, .set-field select:focus { box-shadow:0 0 0 3px rgba(140,183,130,.18); }
        #upPanel .up-fill { background:linear-gradient(90deg,#8CB782,#5f8f57); }
        .toast.g { background:rgba(82,127,75,.94); }
    </style>
</head>
<body>

    <!-- 顶部栏 -->
    <div class="topbar">
        <div class="top-l">
            <button class="btn btn-o" id="sbToggle" onclick="toggleSidebar()" title="文件列表">☰</button>
            <div class="brand"><div class="bicon">☁️</div><span>OSS Editor</span></div>
            <span class="menu-wrap">
                <button class="btn btn-o" onclick="toggleNewMenu(event)">新建 ▾</button>
                <span class="dropdown" id="newMenu">
                    <span class="ctx-item" onclick="hideNewMenu(); newFile()">新建文件</span>
                    <span class="ctx-item" onclick="hideNewMenu(); newFolder()">新建文件夹</span>
                </span>
            </span>
            <span class="menu-wrap">
                <button class="btn btn-o" onclick="toggleUpMenu(event)">上传 ▾</button>
                <span class="dropdown" id="upMenu">
                    <span class="ctx-item" onclick="hideUpMenu(); document.getElementById('uploadInput').click()">上传文件（可多选）</span>
                    <span class="ctx-item" onclick="hideUpMenu(); document.getElementById('uploadDirInput').click()">上传文件夹（保留目录结构）</span>
                </span>
            </span>
            <button class="btn btn-s" id="saveBtn" onclick="saveFile()">保存</button>
            <input type="file" id="uploadInput" multiple style="display:none;" onchange="uploadFiles(this.files); this.value='';">
            <input type="file" id="uploadDirInput" webkitdirectory style="display:none;" onchange="uploadFiles(this.files); this.value='';">
        </div>
        <!-- 隐藏的文件名输入框，供内部逻辑使用 -->
        <input type="hidden" id="fp">
        <div class="top-r">
            <div class="link-wrap hidden" id="linkwrap">
                <input id="link" readonly placeholder="加载文件后显示直链地址">
                <button class="btn btn-o" id="copybtn" onclick="copyLink()">复制</button>
                <button class="btn btn-o" onclick="signLink()" title="生成带过期时间的临时直链（私有桶可用）">临时直链</button>
            </div>
            <select class="sel" id="backendSel" onchange="switchBackend(this.value)" title="切换存储后端">
                <option value="oss">阿里云 OSS</option>
                <option value="cos">腾讯云 COS</option>
                <option value="r2">Cloudflare R2</option>
                <option value="vercel">Vercel Blob</option>
            </select>
            <button class="btn btn-o" id="settingsBtn" onclick="openSettings()" title="填写对象存储信息、修改密码">设置<span id="upBadge" style="display:none;background:#e53935;color:#fff;border-radius:99px;padding:0 6px;margin-left:5px;font-size:11px;">新版</span></button>
            <button class="btn btn-d" onclick="logout()">退出</button>
            <button class="btn btn-o" id="themebtn" onclick="toggleTheme()" title="切换主题">🌙</button>
        </div>
    </div>

    <div id="sbBackdrop" onclick="closeSidebar()"></div>
    <!-- 主区域 -->
    <div class="main">
        <aside class="sidebar" id="sb">
            <div class="sb-head">
                <h3>文件列表</h3>
                <span>
                    <button class="btn btn-d" id="batchDelBtn" style="display:none;" onclick="batchDelete()">批量删除</button>
                </span>
            </div>
            <div class="crumb" id="crumb" style="display:none;">
                <button onclick="goUp()" title="返回上级目录">上级</button>
                <span class="path" id="crumbPath"></span>
            </div>
            <div style="padding:8px 10px;border-bottom:1px solid var(--bd);">
                <input id="search" placeholder="搜索文件名..." autocomplete="off"
                    style="width:100%;height:30px;padding:0 10px;border-radius:9px;box-sizing:border-box;border:1px solid var(--bd);background:var(--bg3);color:var(--tx1);outline:none;font-size:12.5px;"
                    oninput="renderList()">
            </div>
            <div class="sb-list" id="flist">
                <div class="sb-empty">⏳ 加载中...</div>
            </div>
        </aside>

        <div class="editor-wrap">
            <div class="e-toolbar">
                <div class="cur">当前文件: <b id="curn">—</b></div>
            </div>
            <div class="e-body">
                <div class="ln" id="ln"></div>
                <textarea id="ed" placeholder="从左侧列表选择文件，或点击「新建」创建文件..." spellcheck="false"></textarea>
                <div class="img-view" id="imgView" hidden>
                    <div class="img-stage"><img id="previewImg" alt="图片预览"></div>
                    <div class="img-bar">
                        <div class="preview-meta" id="previewMeta"></div>
                        <div class="preview-actions">
                            <button class="btn btn-o" onclick="previewStep(-1)">上一张</button>
                            <button class="btn btn-o" onclick="previewStep(1)">下一张</button>
                            <button class="btn btn-o" onclick="downloadByName(previewName)">下载</button>
                            <button class="btn btn-o" onclick="copyPreviewLink()">复制直链</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="status">
                <div class="sl">
                    <span style="display:flex;align-items:center;gap:5px;">
                        <span class="sd ok" id="sdot"></span>
                        <span id="stxt">就绪</span>
                    </span>
                    <span id="chars">字符: 0</span>
                    <span id="lines">行: 0</span>
                </div>
                <span id="fsize">大小: —</span>
            </div>
        </div>
    </div>

    <!-- 右键菜单 -->
    <div id="ctxmenu" class="ctxmenu">
        <div class="ctx-item" id="ctxPreviewItem" onclick="ctxPreview()">预览</div>
        <div class="ctx-item" id="ctxRenameItem" onclick="ctxRename()">重命名</div>
        <div class="ctx-item" id="ctxDownloadItem" onclick="ctxDownload()">下载</div>
        <div class="ctx-item danger" id="ctxDeleteItem" onclick="ctxDelete()">删除</div>
        <div class="ctx-item danger" id="ctxDeleteFolderItem" style="display:none;" onclick="ctxDeleteFolder()">删除文件夹</div>
    </div>

    <!-- 设置面板 -->
    <div class="modal-mask" id="settingsMask" onclick="if(event.target===this) closeSettings()">
        <div class="modal">
            <h2>设置
                <button class="btn btn-o" onclick="closeSettings()">关闭</button>
            </h2>
            <p class="sub" id="settingsSub">在这里填写对象存储信息，保存后写入 data/config.ini（自动备份），不用手动改配置文件。密钥不会回显：已设置的只显示末 4 位，留空表示不修改。</p>

            <div class="set-sec" data-sec="oss">
                <button type="button" class="set-head" onclick="toggleSetSec('oss')">阿里云 OSS <span class="tag no" id="tagOss">未配置</span><span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field"><label>AccessKey ID</label>
                        <input id="setOssAkId" class="secret-input" name="setOssAkId_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置">
                        <span class="hint">建议 RAM 子账号，只授权目标桶</span></div>
                    <div class="set-field"><label>AccessKey Secret</label>
                        <input id="setOssAkSecret" type="password" class="secret-input" name="setOssAkSecret_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置"></div>
                    <div class="set-field"><label>Bucket 名称</label>
                        <input id="setOssBucket" autocomplete="off" placeholder="如 my-bucket"></div>
                    <div class="set-field"><label>Endpoint</label>
                        <input id="setOssEndpoint" autocomplete="off" placeholder="如 oss-cn-guangzhou.aliyuncs.com"></div>
                </div>
                <div class="set-actions">
                    <button class="btn btn-o" id="testOssBtn" onclick="testConnection('oss')">测试 OSS 连接</button>
                    <span class="test-status" id="testOssStatus"></span>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="cos">
                <button type="button" class="set-head" onclick="toggleSetSec('cos')">腾讯云 COS <span class="tag no" id="tagCos">未配置</span><span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field"><label>SecretId</label>
                        <input id="setCosSecretId" class="secret-input" name="setCosSecretId_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置">
                        <span class="hint">建议子账号最小权限</span></div>
                    <div class="set-field"><label>SecretKey</label>
                        <input id="setCosSecretKey" type="password" class="secret-input" name="setCosSecretKey_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置"></div>
                    <div class="set-field"><label>Bucket（bucket-appid）</label>
                        <input id="setCosBucket" autocomplete="off" placeholder="如 mybucket-1250000000"></div>
                    <div class="set-field"><label>Region 地域</label>
                        <input id="setCosRegion" autocomplete="off" placeholder="如 ap-guangzhou"></div>
                </div>
                <div class="set-actions">
                    <button class="btn btn-o" id="testCosBtn" onclick="testConnection('cos')">测试 COS 连接</button>
                    <span class="test-status" id="testCosStatus"></span>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="r2">
                <button type="button" class="set-head" onclick="toggleSetSec('r2')">Cloudflare R2 <span class="tag no" id="tagR2">未配置</span><span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field"><label>Account ID</label>
                        <input id="setR2AccountId" autocomplete="off" placeholder="如 0123456789abcdef...">
                        <span class="hint">Cloudflare 控制台 R2 页面右侧的账号 ID</span></div>
                    <div class="set-field"><label>Access Key ID</label>
                        <input id="setR2AkId" class="secret-input" name="setR2AkId_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置"></div>
                    <div class="set-field"><label>Secret Access Key</label>
                        <input id="setR2Secret" type="password" class="secret-input" name="setR2Secret_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置"></div>
                    <div class="set-field"><label>Bucket 名称</label>
                        <input id="setR2Bucket" autocomplete="off" placeholder="如 my-bucket"></div>
                    <div class="set-field full"><label>公开域名 public_url（可选，用于直链）</label>
                        <input id="setR2PublicUrl" autocomplete="off" placeholder="如 https://pub-xxxx.r2.dev 或自定义域名，留空则直链指向私有 endpoint"></div>
                </div>
                <div class="set-actions">
                    <button class="btn btn-o" id="testR2Btn" onclick="testConnection('r2')">测试 R2 连接</button>
                    <span class="test-status" id="testR2Status"></span>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="vercel">
                <button type="button" class="set-head" onclick="toggleSetSec('vercel')">Vercel Blob <span class="tag no" id="tagVercel">未配置</span><span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field full"><label>BLOB_READ_WRITE_TOKEN</label>
                        <input id="setVercelToken" type="password" class="secret-input" name="setVercelToken_nofill" autocomplete="off" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" placeholder="未设置">
                        <span class="hint">Token 本身已绑定某个 Blob Store；Vercel 控制台 Storage → Blob → .env.local 里获取</span></div>
                    <div class="set-field full"><label>Store ID（可选，用于直链）</label>
                        <input id="setVercelStoreId" autocomplete="off" placeholder="如 abcd123，留空则从文件列表自动识别">
                        <span class="hint">Blob Store 的短 ID，直链按 https://&lt;Store ID&gt;.public.blob.vercel-storage.com/文件 拼接</span></div>
                </div>
                <div class="set-actions">
                    <button class="btn btn-o" id="testVercelBtn" onclick="testConnection('vercel')">测试 Vercel 连接</button>
                    <span class="test-status" id="testVercelStatus"></span>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="app">
                <button type="button" class="set-head" onclick="toggleSetSec('app')">通用<span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field"><label>默认后端</label>
                        <select id="setDefaultBackend">
                            <option value="oss">阿里云 OSS</option>
                            <option value="cos">腾讯云 COS</option>
                            <option value="r2">Cloudflare R2</option>
                            <option value="vercel">Vercel Blob</option>
                        </select></div>
                    <div class="set-field"><label>会话超时（秒，60–604800）</label>
                        <input id="setTimeout" type="number" min="60" max="604800" step="60"></div>
                    <div class="set-field full"><label>目录限制 prefix（留空 = 整个桶）</label>
                        <input id="setPrefix" autocomplete="off" placeholder="如 docs/ 表示只能管理 docs/ 下的文件"></div>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="pwd">
                <button type="button" class="set-head" onclick="toggleSetSec('pwd')">修改账号与密码<span class="chev">▾</span></button>
                <div class="set-body">
                <div class="set-grid">
                    <div class="set-field"><label>登录账号</label>
                        <input id="setUsername" autocomplete="username" placeholder="管理员账号">
                        <span class="hint">改账号或改密码都需填当前密码</span></div>
                    <div class="set-field"><label>当前密码</label>
                        <input id="setCurPwd" type="password" autocomplete="current-password"></div>
                    <div class="set-field"><label>新密码（至少 8 位，留空不改）</label>
                        <input id="setNewPwd" type="password" autocomplete="new-password"></div>
                    <div class="set-field"><label>确认新密码</label>
                        <input id="setConfirmPwd" type="password" autocomplete="new-password">
                        <span class="hint">存为哈希，改完保持当前登录</span></div>
                </div>
                <div class="set-actions">
                    <button class="btn btn-o" id="changePwdBtn" onclick="changePassword()">保存账号与密码</button>
                    <span class="test-status" id="changePwdStatus"></span>
                </div>
                </div>
            </div>

            <div class="set-sec" data-sec="upgrade">
                <button type="button" class="set-head" onclick="toggleSetSec('upgrade')">在线升级<span class="chev">▾</span></button>
                <div class="set-body">
                <p class="sub">当前版本 <b id="upCurVer">v1.2.7</b>。点「检查更新」从仓库拉取最新版本信息，有新版时可一键升级：自动下载升级包、校验、备份旧文件到 data/backups/ 后覆盖 4 个 PHP 文件，不动 data/config.ini 和你的数据。</p>
                <div class="set-actions">
                    <button class="btn btn-o" id="upCheckBtn" onclick="checkUpgrade()">检查更新</button>
                    <button class="btn btn-p" id="upDoBtn" onclick="doUpgrade()" style="display:none;">立即升级</button>
                    <span class="test-status" id="upStatus"></span>
                </div>
                </div>
            </div>

            <div class="modal-foot">
                <button class="btn btn-o" onclick="closeSettings()">取消</button>
                <button class="btn btn-p" id="saveSettingsBtn" onclick="saveSettings()">保存设置</button>
            </div>
        </div>
    </div>

    <div id="toasts"></div>

    <script>
        // ============ 状态 ============
        let curFile = '';
        let curDir = ''; // 当前目录（''=根目录，否则以 / 结尾）
        let origin = '';
        let curEtag = '';
        let isNewFile = false;
        let csrfToken = '';
        let allFiles = [];
        let selected = new Set();
        let loadSeq = 0;
        let lastLineCount = -1;
        let baseUrl = '';
        const BACKEND_LABELS = { oss:'阿里云OSS', cos:'腾讯云COS', r2:'Cloudflare R2', vercel:'Vercel Blob' };
        let curBackend = localStorage.getItem('oss_backend') || 'oss';
        if (!BACKEND_LABELS[curBackend]) curBackend = 'oss';
        // 上次文件按后端隔离存储（oss_last_file_<backend>）；旧版全局键无法判断归属，初始化时清除
        try { localStorage.removeItem('oss_last_file'); } catch (e) {}

        const ed = document.getElementById('ed');
        const ln = document.getElementById('ln');
        const fp = document.getElementById('fp');
        const curn = document.getElementById('curn');
        const sdot = document.getElementById('sdot');
        const stxt = document.getElementById('stxt');

        // ============ API 助手（统一 fetch 封装 + CSRF token） ============
        // 所有接口先取 text 再尝试 JSON.parse：非 JSON 时抛出带 HTTP 状态码
        // 和返回内容前 120 字的具体错误，不再只报泛化的「网络错误」。
        function errMsg(e) {
            return (e && e.message) ? e.message : String(e || '未知错误');
        }
        async function apiFetch(url, options) {
            let resp;
            try {
                resp = await fetch(url, options);
            } catch (e) {
                throw new Error('无法连接服务器：' + errMsg(e));
            }
            const text = await resp.text();
            let data;
            try { data = JSON.parse(text); }
            catch (e) {
                const snippet = text.replace(/\s+/g, ' ').trim().slice(0, 120);
                throw new Error('服务器返回非 JSON 内容（HTTP ' + resp.status + '）'
                    + (snippet ? '：' + snippet : '：响应为空')
                    + '。请查看服务器 data/error.log');
            }
            return data;
        }
        async function postApi(fd) {
            fd.append('csrf', csrfToken);
            return await apiFetch('api.php', { method: 'POST', body: fd });
        }
        async function getApi(action, params) {
            const qs = new URLSearchParams(Object.assign({ action }, params || {}));
            return await apiFetch('api.php?' + qs.toString());
        }
        // 上次打开的文件按后端隔离，避免切平台后拿旧平台路径去读
        function lastFileKey(backend) { return 'oss_last_file_' + (backend || curBackend); }
        function rememberLastFile(name) {
            try { localStorage.setItem(lastFileKey(), name); } catch (e) {}
        }
        function forgetLastFile(name) {
            try {
                if (!name || localStorage.getItem(lastFileKey()) === name) {
                    localStorage.removeItem(lastFileKey());
                }
            } catch (e) {}
        }
        // textarea 读出的换行恒为 LF，原文可能是 CRLF/CR：
        // 脏检测一律先规范化换行再比较，避免没改内容也误报未保存
        function normalizeEol(t) { return String(t == null ? '' : t).replace(/\r\n?/g, '\n'); }
        function isDirty() { return !!curFile && normalizeEol(ed.value) !== normalizeEol(origin); }
        function confirmDiscard() {
            if (isDirty()) {
                return confirm('有未保存的修改，继续将丢弃，确定吗？');
            }
            return true;
        }
        function showWarnings(w) {
            (w || []).forEach(m => toast(m, 'r'));
        }

        // ============ 设置面板 ============
        let settingsLoaded = false;
        function secretPlaceholder(st) {
            return (st && st.set) ? `已设置（末4位 ${st.tail}），留空不修改` : '未设置，请填写';
        }
        function setTag(id, ok) {
            const el = document.getElementById(id);
            el.textContent = ok ? '已配置' : '未配置';
            el.className = 'tag ' + (ok ? 'ok' : 'no');
        }
        // 设置卡片折叠：状态记 localStorage；无记录时已配置折叠、未配置展开
        function setSecCollapsed(sec, collapsed) {
            const el = document.querySelector(`.set-sec[data-sec="${sec}"]`);
            if (el) el.classList.toggle('collapsed', !!collapsed);
        }
        function toggleSetSec(sec) {
            const el = document.querySelector(`.set-sec[data-sec="${sec}"]`);
            if (!el) return;
            el.classList.toggle('collapsed');
            let saved = {};
            try { saved = JSON.parse(localStorage.getItem('oss_set_collapsed') || '{}'); } catch (e) {}
            saved[sec] = el.classList.contains('collapsed');
            try { localStorage.setItem('oss_set_collapsed', JSON.stringify(saved)); } catch (e) {}
        }
        function applySetSecDefaults(configured) {
            let saved = null;
            try { saved = JSON.parse(localStorage.getItem('oss_set_collapsed') || 'null'); } catch (e) {}
            ['oss','cos','r2','vercel'].forEach(sec => {
                if (saved && sec in saved) setSecCollapsed(sec, saved[sec]);
                else setSecCollapsed(sec, !!(configured && configured[sec]));
            });
            ['app','pwd'].forEach(sec => {
                if (saved && sec in saved) setSecCollapsed(sec, saved[sec]);
                else setSecCollapsed(sec, true);
            });
        }
        function setTestStatus(backend, msg, cls) {
            const el = document.getElementById(
                { oss:'testOssStatus', cos:'testCosStatus', r2:'testR2Status', vercel:'testVercelStatus' }[backend]);
            if (el) { el.textContent = msg; el.className = 'test-status ' + (cls || ''); }
        }
        const SECRET_INPUT_IDS = ['setOssAkId','setOssAkSecret','setCosSecretId','setCosSecretKey',
            'setR2AkId','setR2Secret','setVercelToken'];
        function clearSecretInputs() {
            // 密钥框永不回填：清空浏览器自动填充的值并恢复 readonly 防再次填充
            SECRET_INPUT_IDS.forEach(id => {
                const el = document.getElementById(id);
                if (el && !el.dataset.userEdited) { el.value = ''; el.setAttribute('readonly', ''); }
            });
        }
        function sanitizeSecretInput(v) {
            v = (v || '').trim();
            if (/^[•●*·.…]+$/.test(v)) return '';
            if (v.startsWith('已设置') || v.startsWith('未设置') || v.includes('留空不修改')) return '';
            return v;
        }
        async function openSettings(firstSetup) {
            SECRET_INPUT_IDS.forEach(id => { const el = document.getElementById(id); if (el) delete el.dataset.userEdited; });
            clearSecretInputs();
            document.getElementById('settingsMask').classList.add('show');
            // 浏览器可能在弹窗显示后才自动填充，延迟再清一次（用户已手动输入的不清）
            setTimeout(clearSecretInputs, 300);
            setTimeout(clearSecretInputs, 900);
            if (firstSetup) {
                document.getElementById('settingsSub').textContent =
                    '还没配置对象存储：填好下面任意一个平台（OSS / COS / R2 / Vercel Blob）的密钥和 Bucket，点「测试连接」确认可用，再「保存设置」即可开始使用。密钥保存后不会回显，留空表示不修改。';
            }
            try {
                const fd = new FormData();
                fd.append('action', 'getSettings');
                const r = await postApi(fd);
                if (r.code !== 200) { toast(r.message, 'r'); return; }
                const d = r.data;
                document.getElementById('setOssAkId').placeholder = secretPlaceholder(d.oss.access_key_id);
                document.getElementById('setOssAkSecret').placeholder = secretPlaceholder(d.oss.access_key_secret);
                document.getElementById('setOssBucket').value = d.oss.bucket || '';
                document.getElementById('setOssEndpoint').value = d.oss.endpoint || '';
                document.getElementById('setCosSecretId').placeholder = secretPlaceholder(d.cos.secret_id);
                document.getElementById('setCosSecretKey').placeholder = secretPlaceholder(d.cos.secret_key);
                document.getElementById('setCosBucket').value = d.cos.bucket || '';
                document.getElementById('setCosRegion').value = d.cos.region || '';
                document.getElementById('setR2AccountId').value = (d.r2 && d.r2.account_id) || '';
                document.getElementById('setR2AkId').placeholder = secretPlaceholder(d.r2 && d.r2.access_key_id);
                document.getElementById('setR2Secret').placeholder = secretPlaceholder(d.r2 && d.r2.secret_access_key);
                document.getElementById('setR2Bucket').value = (d.r2 && d.r2.bucket) || '';
                document.getElementById('setR2PublicUrl').value = (d.r2 && d.r2.public_url) || '';
                document.getElementById('setVercelToken').placeholder = secretPlaceholder(d.vercel && d.vercel.token);
                document.getElementById('setVercelStoreId').value = (d.vercel && (d.vercel.store_id || ((d.vercel.store_url || '').replace(/^https?:\/\//, '').split('.')[0]))) || '';
                document.getElementById('setDefaultBackend').value = d.app.default_backend || 'oss';
                document.getElementById('setPrefix').value = d.app.prefix || '';
                document.getElementById('setTimeout').value = d.app.session_timeout || 3600;
                document.getElementById('setUsername').value = (d.app && d.app.username) || '';
                setTag('tagOss', !!(d.configured && d.configured.oss));
                setTag('tagCos', !!(d.configured && d.configured.cos));
                setTag('tagR2', !!(d.configured && d.configured.r2));
                setTag('tagVercel', !!(d.configured && d.configured.vercel));
                applySetSecDefaults(d.configured || {});
                ['oss','cos','r2','vercel'].forEach(b => setTestStatus(b, '', ''));
                clearSecretInputs();
                settingsLoaded = true;
            } catch (e) { toast('读取设置失败：' + errMsg(e), 'r'); }
        }
        function closeSettings() {
            document.getElementById('settingsMask').classList.remove('show');
            ['setOssAkId','setOssAkSecret','setCosSecretId','setCosSecretKey',
             'setR2AkId','setR2Secret','setVercelToken',
             'setCurPwd','setNewPwd','setConfirmPwd'].forEach(id => {
                document.getElementById(id).value = '';
            });
        }
        function collectSettingsForm(action) {
            const fd = new FormData();
            fd.append('action', action);
            fd.append('oss_access_key_id', sanitizeSecretInput(document.getElementById('setOssAkId').value));
            fd.append('oss_access_key_secret', sanitizeSecretInput(document.getElementById('setOssAkSecret').value));
            fd.append('oss_bucket', document.getElementById('setOssBucket').value.trim());
            fd.append('oss_endpoint', document.getElementById('setOssEndpoint').value.trim());
            fd.append('cos_secret_id', sanitizeSecretInput(document.getElementById('setCosSecretId').value));
            fd.append('cos_secret_key', sanitizeSecretInput(document.getElementById('setCosSecretKey').value));
            fd.append('cos_bucket', document.getElementById('setCosBucket').value.trim());
            fd.append('cos_region', document.getElementById('setCosRegion').value.trim());
            fd.append('r2_account_id', document.getElementById('setR2AccountId').value.trim());
            fd.append('r2_access_key_id', sanitizeSecretInput(document.getElementById('setR2AkId').value));
            fd.append('r2_secret_access_key', sanitizeSecretInput(document.getElementById('setR2Secret').value));
            fd.append('r2_bucket', document.getElementById('setR2Bucket').value.trim());
            fd.append('r2_public_url', document.getElementById('setR2PublicUrl').value.trim());
            fd.append('vercel_token', sanitizeSecretInput(document.getElementById('setVercelToken').value));
            fd.append('vercel_store_id', document.getElementById('setVercelStoreId').value.trim());
            fd.append('default_backend', document.getElementById('setDefaultBackend').value);
            fd.append('prefix', document.getElementById('setPrefix').value.trim());
            fd.append('session_timeout', document.getElementById('setTimeout').value || '3600');
            return fd;
        }
        async function testConnection(backend) {
            if (!settingsLoaded) { setTestStatus(backend, '设置还没加载成功，请关闭后重新打开设置', 'err'); return; }
            const btn = document.getElementById(
                { oss:'testOssBtn', cos:'testCosBtn', r2:'testR2Btn', vercel:'testVercelBtn' }[backend]);
            const label = btn.textContent;
            btn.disabled = true; btn.textContent = '测试中...';
            setTestStatus(backend, '正在连接…', 'ing');
            try {
                const fd = collectSettingsForm('testConnection');
                fd.append('backend', backend);
                const r = await postApi(fd);
                setTestStatus(backend, (r.code === 200 ? '✅ ' : '❌ ') + r.message,
                    r.code === 200 ? 'ok' : 'err');
            } catch (e) { setTestStatus(backend, '❌ ' + errMsg(e), 'err'); }
            btn.disabled = false;
            btn.textContent = label;
        }
        async function saveSettings() {
            if (!settingsLoaded) { toast('设置还没加载成功，请关闭后重新打开设置', 'r'); return; }
            const btn = document.getElementById('saveSettingsBtn');
            btn.disabled = true;
            try {
                const r = await postApi(collectSettingsForm('saveSettings'));
                if (r.code === 200) {
                    toast('设置已保存，正在重新加载列表', 'g');
                    if (r.data && r.data.backend) {
                        curBackend = r.data.backend;
                        localStorage.setItem('oss_backend', curBackend);
                        document.getElementById('backendSel').value = curBackend;
                    }
                    closeSettings();
                    resetWorkspace();
                    if (await refreshList()) await restoreLastFile();
                } else {
                    toast(r.message, 'r');
                }
            } catch (e) { toast(errMsg(e), 'r'); }
            btn.disabled = false;
        }
        async function changePassword() {
            const username = document.getElementById('setUsername').value.trim();
            const cur = document.getElementById('setCurPwd').value;
            const nw = document.getElementById('setNewPwd').value;
            const cf = document.getElementById('setConfirmPwd').value;
            const pwdStatus = (msg, cls) => {
                const el = document.getElementById('changePwdStatus');
                el.textContent = msg; el.className = 'test-status ' + (cls || '');
            };
            if (!username) { pwdStatus('请输入登录账号', 'err'); return; }
            if (!cur) { pwdStatus('请填当前密码', 'err'); return; }
            if (nw || cf) {
                if (nw.length < 8) { pwdStatus('新密码至少 8 位', 'err'); return; }
                if (nw !== cf) { pwdStatus('两次输入的新密码不一致', 'err'); return; }
            }
            const btn = document.getElementById('changePwdBtn');
            btn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('action', 'changePassword');
                fd.append('new_username', username);
                fd.append('current_password', cur);
                fd.append('new_password', nw);
                fd.append('confirm_password', cf);
                const r = await postApi(fd);
                if (r.code === 200) {
                    if (r.data && r.data.csrf) csrfToken = r.data.csrf;
                    if (r.data && r.data.username) document.getElementById('setUsername').value = r.data.username;
                    ['setCurPwd','setNewPwd','setConfirmPwd'].forEach(id => {
                        document.getElementById(id).value = '';
                    });
                    pwdStatus('✅ ' + r.message, 'ok');
                } else {
                    pwdStatus('❌ ' + r.message, 'err');
                }
            } catch (e) { pwdStatus('❌ ' + errMsg(e), 'err'); }
            btn.disabled = false;
        }

        // ============ 主题 ============
        function applyTheme(t) {
            document.documentElement.setAttribute('data-theme', t);
            document.getElementById('themebtn').textContent = (t === 'light') ? '☀️' : '🌙';
            localStorage.setItem('oss_theme', t);
        }
        function toggleTheme() {
            const cur = document.documentElement.getAttribute('data-theme');
            applyTheme(cur === 'light' ? 'dark' : 'light');
        }
        applyTheme(localStorage.getItem('oss_theme') || 'dark');

        // ============ 后端切换（OSS / COS / R2 / Vercel Blob） ============
        document.getElementById('backendSel').value = curBackend;
        async function syncBackend() {
            try {
                const fd = new FormData();
                fd.append('action', 'setBackend');
                fd.append('backend', curBackend);
                await postApi(fd);
            } catch (e) { /* 忽略，列表接口会回传真实 backend */ }
        }
        // 清空中间编辑/预览区回到初始提示状态（目录导航、切换后端共用）
        function clearEditorState() {
            loadSeq++; // 作废进行中的文件加载响应，避免清空后又被旧响应填回
            showEditView(); // 图片预览一并退出
            ed.value = ''; origin = ''; curFile = ''; curEtag = ''; isNewFile = false; fp.value = '';
            curn.textContent = '—'; lastLineCount = -1; updLn(); updStats();
            document.getElementById('chars').textContent = '字符: 0';
            document.getElementById('lines').textContent = '行: 0';
            document.getElementById('fsize').textContent = '大小: —';
            updateLink(); // curFile 为空时直链框自动隐藏
            setStatus('ok', '就绪');
        }
        function resetWorkspace() {
            curDir = '';
            document.getElementById('search').value = '';
            clearEditorState();
            selected.clear(); updBatchBtn();
        }
        async function switchBackend(b) {
            const sel = document.getElementById('backendSel');
            if (b === curBackend) return;
            if (!confirmDiscard()) { sel.value = curBackend; return; }
            try {
                const fd = new FormData();
                fd.append('action', 'setBackend');
                fd.append('backend', b);
                const r = await postApi(fd);
                if (r.code === 200) {
                    curBackend = b;
                    localStorage.setItem('oss_backend', b);
                    toast(`已切换到 ${BACKEND_LABELS[b] || b}`, 'g');
                    resetWorkspace();
                    if (await refreshList()) await restoreLastFile();
                } else {
                    toast(r.message, 'r');
                    sel.value = curBackend;
                }
            } catch (e) {
                toast(errMsg(e), 'r');
                sel.value = curBackend;
            }
        }

        // ============ 初始化（防跳转循环） ============
        // 跳转计数守卫：短时间内多次在 index/manager 间跳转则停下显示错误，
        // 不再无限刷新。成功进入管理页后清零。
        function redirectGuardAllow() {
            try {
                const now = Date.now();
                let g = JSON.parse(sessionStorage.getItem('oss_redirect_guard') || '{}');
                if (!g.ts || now - g.ts > 10000) g = { count: 0, ts: now };
                g.count++;
                sessionStorage.setItem('oss_redirect_guard', JSON.stringify(g));
                return g.count <= 3;
            } catch (e) { return true; }
        }
        function redirectGuardReset() {
            try { sessionStorage.removeItem('oss_redirect_guard'); } catch (e) {}
        }
        function showFatalBanner(msg) {
            let el = document.getElementById('fatalBanner');
            if (!el) {
                el = document.createElement('div');
                el.id = 'fatalBanner';
                el.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:2000;'
                    + 'background:#c92a2a;color:#fff;padding:14px 18px;font-size:14px;'
                    + 'line-height:1.6;text-align:center;box-shadow:0 4px 16px rgba(0,0,0,.35)';
                document.body.appendChild(el);
            }
            el.innerHTML = '';
            const span = document.createElement('span');
            span.textContent = msg;
            const btn = document.createElement('button');
            btn.textContent = '重试';
            btn.style.cssText = 'margin-left:12px;height:30px;padding:0 15px;background:#fffefa;color:#527f4b;border:1px solid #8CB782;border-radius:9px;cursor:pointer;font-size:13px;font-weight:600;box-sizing:border-box';
            btn.onclick = () => { redirectGuardReset(); location.reload(); };
            const btn2 = document.createElement('button');
            btn2.textContent = '去登录页';
            btn2.style.cssText = btn.style.cssText;
            btn2.onclick = () => { redirectGuardReset(); location.href = 'index.php?manual=1'; };
            el.append(span, btn, btn2);
        }
        function goLogin(reason) {
            if (!redirectGuardAllow()) {
                showFatalBanner('⚠️ 检测到页面反复跳转，已停止。原因：' + reason
                    + '。请点「重试」，或去登录页重新登录；若持续出现，请查看服务器 data/error.log。');
                return;
            }
            location.href = 'index.php?from=manager';
        }
        let needsSetup = false;
        async function init() {
            try {
                const ok = await checkLogin();
                if (!ok) return;
                redirectGuardReset(); // 成功进入管理页，清零跳转计数
                autoCheckUpgrade(); // 登录后自动检测一次更新，有新版提示（不阻塞）
                if (needsSetup) { await openSettings(true); return; }
                await syncBackend();
                if (await refreshList()) await restoreLastFile();
            } catch (e) {
                // 初始化异常留在本页提示，不再无条件跳登录页（防循环）
                showFatalBanner('⚠️ 页面初始化失败：' + (e && e.message ? e.message : e));
            }
        }

        async function checkLogin() {
            let r;
            try {
                const fd = new FormData();
                fd.append('action', 'check');
                r = await apiFetch('api.php', { method: 'POST', body: fd });
            } catch (e) {
                showFatalBanner('⚠️ 登录状态检查失败：' + errMsg(e));
                return false;
            }
            if (r.code === 401) { goLogin('登录已过期'); return false; }
            if (r.code !== 200) {
                // 只有明确未登录（401）才跳登录页；其他错误留在本页显示原因
                showFatalBanner('⚠️ 登录状态检查失败（' + r.code + '）：' + (r.message || '未知错误'));
                return false;
            }
            if (r.data) { csrfToken = r.data.csrf || ''; needsSetup = !!r.data.needs_setup; showWarnings(r.data.warnings); }
            return true;
        }

        // ============ 加载文件 ============
        async function loadFile(opts) {
            const restore = !!(opts && opts.restore); // 自动恢复上次文件：失败静默，不吓用户
            const name = fp.value.trim();
            if (!name) { if (!restore) toast('请输入文件名', 'r'); return false; }
            if (isImageFile(name)) { openPreview(name); return true; }
            if (!restore && name !== curFile && !confirmDiscard()) return false;
            const seq = ++loadSeq;
            setStatus('loading', '加载中...');
            try {
                const r = await getApi('read', { file: name });
                if (seq !== loadSeq) return false; // 已有更新的加载请求，丢弃旧响应防竞态
                if (r.code === 200) {
                    showEditView();
                    ed.value = r.data.content;
                    origin = normalizeEol(r.data.content);
                    curFile = r.data.file || name;
                    curEtag = r.data.etag || '';
                    isNewFile = false;
                    curn.textContent = curFile;
                    lastLineCount = -1; updLn(); updStats(); setStatus('ok', '已加载');
                    updateLink();
                    rememberLastFile(curFile);
                    highlight(curFile);
                    if (!restore) toast(`已加载: ${curFile}`, 'g');
                    // 草稿恢复
                    const draft = localStorage.getItem(draftKey(curFile));
                    if (draft !== null && normalizeEol(draft) === origin) {
                        // 草稿与原文仅换行差异（或已保存相同）：清掉，不误报
                        try { localStorage.removeItem(draftKey(curFile)); } catch (e) {}
                    } else if (!restore && draft !== null
                        && confirm('发现该文件有未保存的本地草稿，恢复草稿吗？')) {
                        ed.value = draft; lastLineCount = -1; updLn(); updStats();
                        setStatus('dirty', '草稿已恢复(未保存)');
                    }
                    return true;
                } else {
                    if (restore) {
                        // 上次文件已不存在/读不了：清掉记录，静默停在空编辑器
                        forgetLastFile(name);
                        setStatus('ok', '就绪');
                    } else {
                        setStatus('err', '加载失败：' + (r.message || '未知错误'));
                        toast(r.message, 'r');
                    }
                    return false;
                }
            } catch (e) {
                if (seq === loadSeq) {
                    if (restore) { forgetLastFile(name); setStatus('ok', '就绪'); }
                    else { setStatus('err', errMsg(e)); toast(errMsg(e), 'r'); }
                }
                return false;
            }
        }
        // 自动恢复当前后端的上次文件：先确认它在当前后端列表里存在，
        // 不存在（已删除/属于其他后端）就清记录静默跳过，绝不报网络错误。
        async function restoreLastFile() {
            let name = '';
            try { name = localStorage.getItem(lastFileKey()) || ''; } catch (e) {}
            if (!name) return;
            if (!allFiles.some(f => f.name === name)) { forgetLastFile(name); return; }
            fp.value = name;
            await loadFile({ restore: true });
        }
        function draftKey(name) { return 'oss_draft_' + curBackend + '_' + name; }

        // ============ 保存文件 ============
        // ===== UI 重构：形变提交 / 长按确认 / 卡片聚光灯 / 侧栏收起 =====
        function morphSave(st) {
            const b = document.getElementById('saveBtn'); if (!b) return;
            b.classList.remove('morph-loading','morph-ok','morph-err');
            if (st === 'loading') { b.classList.add('morph-loading'); b.innerHTML = '<span class="spin"></span>'; }
            else if (st === 'ok') { b.classList.add('morph-ok'); b.textContent = '✓ 已保存';
                setTimeout(() => { b.classList.remove('morph-ok'); b.textContent = '保存'; }, 1600); }
            else if (st === 'err') { b.classList.add('morph-err'); b.textContent = '✕ 失败';
                setTimeout(() => { b.classList.remove('morph-err'); b.textContent = '保存'; }, 1800); }
        }
        document.addEventListener('pointermove', e => {
            const it = e.target.closest && e.target.closest('.fitem'); if (!it) return;
            const r = it.getBoundingClientRect();
            it.style.setProperty('--mx', (e.clientX - r.left) + 'px');
            it.style.setProperty('--my', (e.clientY - r.top) + 'px');
        });
        // 长按确认：批量删除按住 1 秒执行，松手取消（替代二次确认弹窗）
        (function(){
            const btn = document.getElementById('batchDelBtn'); if (!btn) return;
            btn.removeAttribute('onclick');
            btn.title = '按住 1 秒确认批量删除，松手取消';
            let timer = null, raf = null, t0 = 0;
            const getFill = () => { let f = btn.querySelector('.hold-fill'); if (!f) { f = document.createElement('span'); f.className = 'hold-fill'; btn.appendChild(f); } return f; };
            const cancel = () => { clearTimeout(timer); cancelAnimationFrame(raf); const f = btn.querySelector('.hold-fill'); if (f) f.style.width = '0'; };
            btn.addEventListener('pointerdown', e => {
                e.preventDefault(); t0 = performance.now();
                const step = () => { const p = Math.min((performance.now()-t0)/1000, 1);
                    getFill().style.width = (p*100)+'%'; if (p < 1) raf = requestAnimationFrame(step); };
                step();
                timer = setTimeout(() => { cancel(); batchDelete(true); }, 1000);
            });
            ['pointerup','pointerleave','pointercancel'].forEach(ev => btn.addEventListener(ev, cancel));
        })();

        async function saveFile(force) {
            if (viewMode === 'image') { toast('图片预览中，不能保存为文本', 'r'); return; }
            if (!curFile) { toast('请先加载或新建文件', 'r'); return; }
            const content = ed.value;
            setStatus('loading', '保存中...');
            morphSave('loading');
            try {
                const fd = new FormData();
                fd.append('action', 'save');
                fd.append('file', curFile);
                fd.append('content', content);
                fd.append('etag', curEtag);
                if (isNewFile) fd.append('expect_new', '1');
                if (force) fd.append('force', '1');
                const r = await postApi(fd);
                if (r.code === 200) {
                    origin = normalizeEol(content);
                    curEtag = (r.data && r.data.etag) || curEtag;
                    isNewFile = false;
                    localStorage.removeItem(draftKey(curFile));
                    // 保存期间又有新改动则仍为未保存状态
                    if (normalizeEol(ed.value) !== origin) setStatus('dirty', '未保存');
                    else setStatus('ok', '已保存');
                    updStats(); updateLink();
                    morphSave('ok');
                    refreshList();
                } else if (r.code === 409) {
                    setStatus('err', '保存冲突');
                    if (confirm(r.message + '\n确定覆盖吗？')) saveFile(true);
                } else {
                    setStatus('err', '保存失败'); morphSave('err'); toast(r.message, 'r');
                }
            } catch (e) { setStatus('err', errMsg(e)); toast(errMsg(e), 'r'); }
        }

        // ============ 删除文件 ============
        async function deleteFileByName(name, isCurrent) {
            if (!name) return;
            if (!confirm(`确定删除文件「${name}」吗？\n此操作不可撤销！`)) return;
            try {
                const fd = new FormData();
                fd.append('action', 'delete');
                fd.append('file', name);
                const r = await postApi(fd);
                if (r.code === 200) {
                    localStorage.removeItem(draftKey(name)); forgetLastFile(name);
                    selected.delete(name); updBatchBtn();
                    if (isCurrent) {
                        showEditView();
                        ed.value = ''; origin = ''; curFile = ''; curEtag = ''; isNewFile = false; fp.value = '';
                        curn.textContent = '—'; lastLineCount = -1; updLn(); updStats(); updateLink();
                    }
                    toast(`已删除: ${name}`, 'g');
                    refreshList();
                } else { toast(r.message, 'r'); }
            } catch (e) { toast(errMsg(e), 'r'); }
        }

        // ============ 删除文件夹（递归） ============
        function folderStats(folder) {
            const objs = allFiles.filter(f => f.name.startsWith(folder));
            const files = objs.filter(f => !f.name.endsWith('/') && !f.name.endsWith('/.keep'));
            return { objects: objs.length, files: files.length };
        }
        // 删除后清理本地状态：勾选、草稿、上次文件；当前目录/文件在被删范围内则回上级并清空中间区
        function afterFolderDeleted(folder) {
            [...selected].forEach(n => { if (n.startsWith(folder)) selected.delete(n); });
            allFiles.forEach(f => {
                if (f.name.startsWith(folder)) {
                    localStorage.removeItem(draftKey(f.name)); forgetLastFile(f.name);
                }
            });
            updBatchBtn();
            if (curDir.startsWith(folder)) {
                const parent = folder.replace(/\/$/, '').split('/').slice(0, -1).join('/');
                curDir = parent ? parent + '/' : '';
                clearEditorState();
            } else if ((curFile && curFile.startsWith(folder))
                || (previewName && previewName.startsWith(folder))) {
                clearEditorState();
            }
        }
        async function deleteFolderByName(folder) {
            if (!folder || !folder.endsWith('/')) return;
            const st = folderStats(folder);
            if (!confirm(`确定删除文件夹「${folder}」吗？\n将递归删除其中全部 ${st.files} 个文件（共 ${st.objects} 个对象，含子文件夹），此操作不可撤销！`)) return;
            if ((curFile && curFile.startsWith(folder)) && !confirmDiscard()) return;
            setStatus('loading', '删除文件夹中...');
            try {
                const fd = new FormData();
                fd.append('action', 'deleteFolder');
                fd.append('folder', folder);
                const r = await postApi(fd);
                toast(r.message, r.code === 200 ? 'g' : 'r');
                if (r.code === 200) {
                    afterFolderDeleted(folder);
                    setStatus('ok', '就绪');
                    await refreshList();
                } else setStatus('err', r.message || '删除失败');
            } catch (e) { setStatus('err', errMsg(e)); toast(errMsg(e), 'r'); }
        }

        // ============ 重命名文件 ============
        async function doRename(oldName, force, presetNew) {
            const nw = presetNew || prompt('重命名为（例如: doc.txt、folder/readme.md）:', oldName);
            if (!nw || nw.trim() === oldName) return;
            setStatus('loading', '重命名中...');
            try {
                const fd = new FormData();
                fd.append('action', 'rename');
                fd.append('old', oldName);
                fd.append('new', nw.trim());
                if (force) fd.append('force', '1');
                const r = await postApi(fd);
                if (r.code === 200) {
                    const finalName = (r.data && r.data.new) || nw.trim();
                    if (curFile === oldName) {
                        curFile = finalName; fp.value = curFile; curn.textContent = curFile;
                        updateLink(); rememberLastFile(curFile);
                    }
                    toast(`已重命名: ${finalName}`, 'g');
                    await refreshList();
                    // 正在内嵌预览被重命名的图片时，同步刷新预览
                    if (viewMode === 'image' && previewName === oldName) {
                        if (isImageFile(finalName)) openPreview(finalName);
                        else showEditView();
                    }
                } else if (r.code === 409) {
                    setStatus('err', '重命名冲突');
                    if (confirm(r.message + '\n确定覆盖吗？')) doRename(oldName, true, nw.trim());
                } else {
                    setStatus('err', '重命名失败');
                    toast(r.message, 'r');
                }
            } catch (e) { setStatus('err', errMsg(e)); toast(errMsg(e), 'r'); }
        }

        // ============ 新建下拉菜单 ============
        function toggleNewMenu(e) {
            e.stopPropagation();
            document.getElementById('newMenu').classList.toggle('show');
        }
        function hideNewMenu() { document.getElementById('newMenu').classList.remove('show'); }
        function toggleUpMenu(e) {
            e.stopPropagation();
            hideNewMenu();
            document.getElementById('upMenu').classList.toggle('show');
        }
        function hideUpMenu() { document.getElementById('upMenu').classList.remove('show'); }

        // ============ 新建文件夹 ============
        async function newFolder() {
            if (!confirmDiscard()) return; // 创建后会进入新文件夹并清空编辑区
            const where = curDir ? `在「${curDir}」下` : '在根目录';
            const name = prompt(`请输入文件夹名（${where}新建）:`);
            if (!name || !name.trim()) return;
            const n = name.trim();
            if (n.includes('/') || n.includes('\\') || /[\x00-\x1F\x7F]/.test(n) || n === '.' || n === '..') {
                toast('文件夹名不能包含 /、\\ 或控制字符', 'r'); return;
            }
            const full = curDir + n + '/';
            if (allFiles.some(f => f.name === full || f.name.startsWith(full))) {
                toast(`文件夹「${n}」已存在`, 'r'); return;
            }
            try {
                const fd = new FormData();
                fd.append('action', 'createFolder');
                fd.append('parent', curDir);
                fd.append('name', n);
                const r = await postApi(fd);
                if (r.code === 200) {
                    toast(`已创建文件夹: ${full}`, 'g');
                    curDir = full; // 直接进入新文件夹，方便在里面新建文件
                    clearEditorState(); // 目录导航：未选文件时中间不保留旧内容
                    await refreshList();
                } else toast(r.message, 'r');
            } catch (e) { toast(errMsg(e), 'r'); }
        }
        // 目录导航（进入子文件夹/返回上级）：未选中文件时中间区清空回初始提示，
        // 不再显示之前打开文件的内容；有未保存修改先确认，取消则不切换。
        // 搜索/刷新列表不走这里，不会清空正在编辑的内容。
        function navigateDir(dir) {
            if (dir === curDir) return;
            if (!confirmDiscard()) return;
            curDir = dir;
            clearEditorState();
            renderList();
        }
        function enterFolder(name) { navigateDir(curDir + name + '/'); }
        function goUp() {
            if (!curDir) return;
            const parts = curDir.replace(/\/$/, '').split('/');
            parts.pop();
            navigateDir(parts.length ? parts.join('/') + '/' : '');
        }

        // ============ 新建文件 ============
        function newFile() {
            if (!confirmDiscard()) return;
            const name = prompt('请输入新文件名（例如: doc.txt、folder/readme.md）:', curDir);
            if (!name || !name.trim()) return;
            let n = name.trim();
            if (curDir && !n.includes('/')) n = curDir + n; // 只填文件名时建在当前目录
            if (allFiles.some(f => f.name === n)) {
                if (confirm(`文件「${n}」已存在，打开它吗？（取消则放弃新建，避免误覆盖）`)) {
                    fp.value = n; loadFile();
                }
                return;
            }
            fp.value = n;
            showEditView();
            ed.value = ''; origin = ''; curFile = n; curEtag = ''; isNewFile = true;
            curn.textContent = n; lastLineCount = -1; updLn(); updStats();
            setStatus('dirty', '新文件(未保存)');
            updateLink();
            rememberLastFile(n);
            toast('编辑后点击保存即可上传', 'b');
        }

        // ============ 刷新列表（自动读取存储桶） ============
        async function refreshList() {
            const el = document.getElementById('flist');
            el.innerHTML = '<div class="sb-empty">⏳ 加载中...</div>';
            try {
                const fd = new FormData();
                fd.append('action', 'list');
                const r = await postApi(fd);
                if (r.code === 200) {
                    baseUrl = r.data.base_url || '';
                    if (r.data.backend) {
                        curBackend = r.data.backend;
                        localStorage.setItem('oss_backend', curBackend);
                        document.getElementById('backendSel').value = curBackend;
                    }
                    allFiles = r.data.files || [];
                    if (r.data.truncated) toast('文件超过 10000 个，仅显示前 10000 个', 'r');
                    showWarnings(r.data.warnings);
                    renderList();
                    updateLink();
                    return true;
                } else {
                    el.innerHTML = `<div class="sb-empty">❌ ${attr(r.message)}</div>`;
                    setStatus('err', '列表加载失败：' + (r.message || '未知错误'));
                    return false;
                }
            } catch (e) {
                el.innerHTML = '<div class="sb-empty">❌ 加载失败: ' + attr(errMsg(e)) + '</div>';
                setStatus('err', errMsg(e));
                toast(errMsg(e), 'r');
                return false;
            }
        }
        function renderList() {
            const el = document.getElementById('flist');
            const q = (document.getElementById('search').value || '').trim().toLowerCase();
            // 面包屑
            const crumb = document.getElementById('crumb');
            crumb.style.display = curDir ? '' : 'none';
            document.getElementById('crumbPath').textContent = (curDir || '/');
            if (allFiles.length === 0) {
                el.innerHTML = '<div class="sb-empty">📭 存储桶为空，新建或上传文件后会显示在这里</div>';
                return;
            }
            let html = '';
            if (q) {
                // 搜索：全桶扁平匹配（不显示文件夹占位对象）
                const files = allFiles.filter(f => !f.name.endsWith('/') && f.name.toLowerCase().includes(q));
                if (files.length === 0) {
                    el.innerHTML = '<div class="sb-empty">🔍 没有匹配的文件</div>';
                    return;
                }
                html = files.map(fileRow).join('');
            } else {
                // 当前目录层级：文件夹 + 本层文件
                const folders = new Set();
                const files = [];
                allFiles.forEach(f => {
                    if (!f.name.startsWith(curDir)) return;
                    const rest = f.name.slice(curDir.length);
                    if (rest === '') return; // 当前目录自身的占位对象
                    const slash = rest.indexOf('/');
                    if (slash >= 0) folders.add(rest.slice(0, slash));
                    else files.push(f);
                });
                html = [...folders].sort().map(name => {
                    const full = curDir + name + '/';
                    const checked = selected.has(full) ? ' checked' : '';
                    return `<div class="fitem folder" data-folder="${attr(name)}" title="进入文件夹 ${attr(full)}">
                        <input type="checkbox" class="fcheck" data-name="${attr(full)}"${checked} title="勾选后可批量删除（含文件夹内全部文件）">
                        <span class="fi">${folderIcon()}</span>
                        <span class="fn">${attr(name)}/</span>
                    </div>`;
                }).join('')
                    + files.map(fileRow).join('');
                if (!html) html = '<div class="sb-empty">📭 此目录为空，新建文件/文件夹或上传后会显示在这里</div>';
            }
            el.innerHTML = html;
        }
        function fileRow(f) {
            const on = f.name === curFile ? ' on' : '';
            const checked = selected.has(f.name) ? ' checked' : '';
            const label = f.name.startsWith(curDir) && !document.getElementById('search').value.trim()
                ? f.name.slice(curDir.length) : f.name;
            return `<div class="fitem${on}" data-name="${attr(f.name)}" title="${attr(f.name)}">
                <input type="checkbox" class="fcheck" data-name="${attr(f.name)}"${checked} title="勾选后可批量删除">
                <span class="fi">${fileIcon(f.name)}</span>
                <span class="fn">${attr(label)}</span>
                <span class="fs">${fmtSize(f.size)}</span>
                <span class="fm">${fmtTime(f.last_modified)}</span>
            </div>`;
        }
        function updBatchBtn() {
            const b = document.getElementById('batchDelBtn');
            b.style.display = selected.size ? '' : 'none';
            b.innerHTML = `批量删除(${selected.size})<span class="hold-fill"></span>`;
        }
        async function batchDelete(holdConfirmed) {
            if (!selected.size) return;
            const folderItems = [...selected].filter(n => n.endsWith('/'));
            let extra = '';
            if (folderItems.length) {
                const cnt = folderItems.reduce((sum, f) => sum + folderStats(f).files, 0);
                extra = `\n其中 ${folderItems.length} 个文件夹将递归删除其内全部文件（约 ${cnt} 个文件）！`;
            }
            if (!holdConfirmed && !confirm(`确定删除选中的 ${selected.size} 项吗？文件夹将递归删除其中全部文件，此操作不可恢复！`)) return;
            if (curFile && folderItems.some(f => curFile.startsWith(f)) && !confirmDiscard()) return;
            try {
                const fd = new FormData();
                fd.append('action', 'batchDelete');
                fd.append('files', JSON.stringify([...selected]));
                const r = await postApi(fd);
                toast(r.message, r.code === 200 ? 'g' : 'r');
                if (r.code === 200) {
                    const deleted = r.data.deleted || [];
                    deleted.forEach(n => { selected.delete(n); localStorage.removeItem(draftKey(n)); forgetLastFile(n); });
                    // 被删文件夹：当前目录在其内回上级、中间区清空（复用 afterFolderDeleted）
                    deleted.filter(n => n.endsWith('/')).forEach(f => afterFolderDeleted(f));
                    if (curFile && deleted.includes(curFile)) {
                        clearEditorState();
                    }
                    updBatchBtn(); refreshList();
                }
            } catch (e) { toast(errMsg(e), 'r'); }
        }
        // ============ 在线升级 ============
        // 登录后自动检测一次：有新版时设置按钮亮「新版」徽标 + toast 提示
        async function autoCheckUpgrade() {
            try {
                const fd = new FormData(); fd.append('action', 'upgradeCheck');
                const r = await postApi(fd);
                if (r.code === 200 && r.data.hasUpdate) {
                    document.getElementById('upBadge').style.display = '';
                    document.getElementById('upCurVer').textContent = 'v' + r.data.current;
                    const st = document.getElementById('upStatus');
                    st.textContent = `发现新版本 v${r.data.latest}` + (r.data.notes ? '：' + r.data.notes : '');
                    st.className = 'test-status ok';
                    const doBtn = document.getElementById('upDoBtn');
                    doBtn.style.display = '';
                    doBtn.textContent = '立即升级到 v' + r.data.latest;
                    toast(`发现新版本 v${r.data.latest}，到「设置 → 在线升级」更新`, 'b');
                }
            } catch (e) { /* 自动检测失败静默，不打扰使用 */ }
        }
        async function checkUpgrade() {
            const st = document.getElementById('upStatus');
            const doBtn = document.getElementById('upDoBtn');
            st.textContent = '正在检查…'; st.className = 'test-status';
            try {
                const fd = new FormData(); fd.append('action', 'upgradeCheck');
                const r = await postApi(fd);
                if (r.code !== 200) { st.textContent = r.message; st.className = 'test-status err'; return; }
                document.getElementById('upCurVer').textContent = 'v' + r.data.current;
                if (r.data.hasUpdate) {
                    st.textContent = `发现新版本 v${r.data.latest}` + (r.data.notes ? '：' + r.data.notes : '');
                    st.className = 'test-status ok';
                    doBtn.style.display = '';
                    doBtn.textContent = '立即升级到 v' + r.data.latest;
                } else {
                    st.textContent = '已是最新版本 v' + r.data.current;
                    st.className = 'test-status ok';
                    doBtn.style.display = 'none';
                }
            } catch (e) { st.textContent = '检查失败：' + errMsg(e); st.className = 'test-status err'; }
        }
        async function doUpgrade() {
            if (!confirm('确定在线升级？升级前会自动备份旧文件，配置和数据不受影响。')) return;
            const st = document.getElementById('upStatus');
            const doBtn = document.getElementById('upDoBtn');
            doBtn.disabled = true;
            st.textContent = '正在下载并升级，请勿关闭页面…'; st.className = 'test-status';
            try {
                const fd = new FormData(); fd.append('action', 'upgradeDo');
                const r = await postApi(fd);
                if (r.code === 200) {
                    st.textContent = r.message + '，3 秒后刷新页面…';
                    st.className = 'test-status ok';
                    toast(r.message, 'g');
                    setTimeout(() => location.reload(), 3000);
                } else {
                    st.textContent = r.message; st.className = 'test-status err';
                    doBtn.disabled = false;
                }
            } catch (e) {
                st.textContent = '升级请求失败：' + errMsg(e) + '（如已升级成功，刷新页面即可）';
                st.className = 'test-status err';
                doBtn.disabled = false;
            }
        }
        // 批量上传：多文件/整个文件夹（保留相对路径），3 并发，进度面板，冲突集中确认
        async function uploadFiles(fileList) {
            const items = Array.from(fileList || []).map(f => ({
                file: f,
                rel: (f.webkitRelativePath || f._relPath || f.name).replace(/\\/g, '/')
            })).filter(x => x.rel && !x.rel.endsWith('/'));
            if (!items.length) return;
            const panel = document.getElementById('upPanel');
            const fill = document.getElementById('upFill');
            const info = document.getElementById('upInfo');
            panel.classList.add('show');
            let done = 0, ok = 0;
            const conflicts = [], failures = [];
            const showProg = cur => {
                fill.style.width = Math.round(done / items.length * 100) + '%';
                info.textContent = `${done}/${items.length} · 成功 ${ok}` + (cur ? ' · ' + cur : '');
            };
            showProg('');
            let idx = 0;
            async function worker() {
                while (idx < items.length) {
                    const it = items[idx++];
                    showProg(it.rel);
                    const r = await uploadOne(it, false);
                    if (r === 'ok') ok++;
                    else if (r === 'conflict') conflicts.push(it);
                    else failures.push(it.rel);
                    done++; showProg('');
                }
            }
            await Promise.all([worker(), worker(), worker()]);
            if (conflicts.length && confirm(`有 ${conflicts.length} 个文件已存在，确定全部覆盖吗？\n` +
                    conflicts.slice(0, 10).map(c => c.rel).join('\n') + (conflicts.length > 10 ? '\n…' : ''))) {
                for (const it of conflicts) {
                    if (await uploadOne(it, true) === 'ok') ok++;
                    else failures.push(it.rel);
                }
            }
            fill.style.width = '100%';
            info.textContent = `完成：成功 ${ok}/${items.length}` +
                (conflicts.length ? `，冲突跳过 ${conflicts.length}` : '') +
                (failures.length ? `，失败 ${failures.length}（${failures.slice(0, 3).join('、')}）` : '');
            toast(`上传完成：成功 ${ok}/${items.length}` + (failures.length ? `，失败 ${failures.length}` : ''),
                  failures.length ? 'r' : 'g');
            setTimeout(() => panel.classList.remove('show'), 4000);
            refreshList();
        }
        async function uploadOne(it, force) {
            try {
                const fd = new FormData();
                fd.append('action', 'upload');
                fd.append('file', it.file);
                fd.append('key', curDir + it.rel);
                if (force) fd.append('force', '1');
                const r = await postApi(fd);
                if (r.code === 200) return 'ok';
                if (r.code === 409) return 'conflict';
                return 'fail';
            } catch (e) { return 'fail'; }
        }
        // 拖放上传：文件和文件夹（递归读取目录）拖进窗口即上传到当前目录
        (function () {
            const mask = document.getElementById('dropMask');
            let depth = 0;
            addEventListener('dragenter', e => { e.preventDefault(); depth++; mask.classList.add('show'); });
            addEventListener('dragleave', e => { if (--depth <= 0) { depth = 0; mask.classList.remove('show'); } });
            addEventListener('dragover', e => e.preventDefault());
            addEventListener('drop', async e => {
                e.preventDefault(); depth = 0; mask.classList.remove('show');
                const entries = Array.from(e.dataTransfer.items || [])
                    .map(i => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
                if (!entries.length) { uploadFiles(e.dataTransfer.files); return; }
                const files = [];
                async function walk(entry, prefix) {
                    if (entry.isFile) {
                        const f = await new Promise(res => entry.file(res, () => res(null)));
                        if (f) { f._relPath = prefix + entry.name; files.push(f); }
                    } else if (entry.isDirectory) {
                        const reader = entry.createReader();
                        let batch;
                        do {
                            batch = await new Promise(res => reader.readEntries(res, () => res([])));
                            for (const en of batch) await walk(en, prefix + entry.name + '/');
                        } while (batch.length);
                    }
                }
                for (const en of entries) await walk(en, '');
                uploadFiles(files);
            });
        })();
        function downloadByName(name) {
            const a = document.createElement('a');
            a.href = 'api.php?action=download&file=' + encodeURIComponent(name);
            a.download = name.split('/').pop();
            document.body.appendChild(a); a.click(); a.remove();
        }

        // ============ 图片预览（内嵌编辑器区域） ============
        const IMAGE_EXTS = ['jpg','jpeg','png','gif','webp','svg','bmp','ico','avif'];
        let previewName = '';
        let previewList = [];
        let viewMode = 'edit'; // 'edit' 文本编辑 | 'image' 图片预览
        function isImageFile(name) {
            return IMAGE_EXTS.includes((name.split('.').pop() || '').toLowerCase());
        }
        function showEditView() {
            viewMode = 'edit';
            previewName = '';
            document.getElementById('imgView').hidden = true;
            document.getElementById('previewImg').removeAttribute('src');
            ln.style.display = '';
            ed.style.display = '';
        }
        function openPreview(name) {
            if (viewMode === 'image' && previewName === name) return;
            // 从文本切到图片同样走未保存确认
            if (name !== curFile && !confirmDiscard()) return;
            previewList = allFiles.filter(f => !f.name.endsWith('/') && isImageFile(f.name));
            if (!previewList.some(f => f.name === name)) {
                previewList = [{ name, size: 0, last_modified: '' }];
            }
            showPreview(name);
        }
        function showPreview(name) {
            viewMode = 'image';
            previewName = name;
            // 当前文件同步为图片；清空编辑器状态，避免误保存覆盖图片
            curFile = name; curEtag = ''; isNewFile = false;
            ed.value = ''; origin = ''; fp.value = name;
            curn.textContent = name;
            lastLineCount = -1; updLn();
            document.getElementById('chars').textContent = '字符: 0';
            document.getElementById('lines').textContent = '行: 0';
            const f = previewList.find(x => x.name === name) || { size: 0, last_modified: '' };
            document.getElementById('fsize').textContent = '大小: ' + fmtSize(f.size);
            setStatus('ok', '图片预览');
            updateLink();
            rememberLastFile(name);
            const idx = previewList.findIndex(x => x.name === name);
            const meta = document.getElementById('previewMeta');
            const baseMeta = `${name} · ${fmtSize(f.size)}${f.last_modified ? ' · ' + fmtTime(f.last_modified) : ''} · ${idx + 1}/${previewList.length}`;
            meta.textContent = baseMeta;
            const img = document.getElementById('previewImg');
            img.onload = () => {
                if (previewName === name && img.naturalWidth) {
                    meta.textContent = `${name} · ${img.naturalWidth}×${img.naturalHeight} · ${fmtSize(f.size)}${f.last_modified ? ' · ' + fmtTime(f.last_modified) : ''} · ${idx + 1}/${previewList.length}`;
                }
            };
            img.onerror = () => { meta.textContent = name + '（图片加载失败，可点下载查看）'; };
            // 经 api 中转 inline 输出：四后端/私有桶都可预览，不依赖直链是否公开
            img.src = 'api.php?action=preview&file=' + encodeURIComponent(name);
            ln.style.display = 'none';
            ed.style.display = 'none';
            document.getElementById('imgView').hidden = false;
            highlight(name);
        }
        function previewStep(d) {
            if (viewMode !== 'image' || !previewList.length) return;
            const idx = previewList.findIndex(x => x.name === previewName);
            const next = previewList[(idx + d + previewList.length) % previewList.length];
            showPreview(next.name);
        }
        async function copyPreviewLink() {
            if (!previewName) return;
            const v = baseUrl
                ? baseUrl + previewName
                : location.origin + location.pathname.replace(/[^/]*$/, '')
                    + 'api.php?action=download&file=' + encodeURIComponent(previewName);
            try { await navigator.clipboard.writeText(v); toast('直链已复制到剪贴板', 'g'); }
            catch (e) { toast('复制失败，请手动复制：' + v, 'r'); }
        }
        function ctxPreview() { const n = ctxTarget; hideCtx(); if (isImageFile(n)) openPreview(n); else toast('该文件不是图片', 'r'); }

        function toggleSidebar() {
            if (window.innerWidth > 768) { document.body.classList.toggle('sb-collapsed'); return; }
            const sb = document.getElementById('sb');
            const open = sb.classList.toggle('show');
            document.getElementById('sbBackdrop').classList.toggle('show', open);
        }
        function closeSidebar() {
            document.getElementById('sb').classList.remove('show');
            document.getElementById('sbBackdrop').classList.remove('show');
        }
        function openFromList(name) {
            closeSidebar();
            if (isImageFile(name)) { openPreview(name); return; }
            fp.value = name; loadFile();
        }

        function highlight(name) {
            document.querySelectorAll('.fitem').forEach(el => {
                el.classList.toggle('on', el.dataset.name === name);
            });
        }

        // ============ 直链 ============
        function updateLink() {
            const wrap = document.getElementById('linkwrap');
            if (curFile && baseUrl) {
                // 中文原样显示与复制，不转码
                document.getElementById('link').value = baseUrl + curFile;
                wrap.classList.remove('hidden');
            } else {
                document.getElementById('link').value = '';
                wrap.classList.add('hidden');
            }
        }
        async function signLink() {
            if (!curFile) { toast('请先选择文件', 'r'); return; }
            const mins = prompt('临时直链有效期（分钟，1-10080）:', '60');
            if (!mins) return;
            try {
                const fd = new FormData();
                fd.append('action', 'signUrl');
                fd.append('file', curFile);
                fd.append('minutes', mins);
                const r = await postApi(fd);
                if (r.code === 200) {
                    document.getElementById('link').value = r.data.url;
                    document.getElementById('linkwrap').classList.remove('hidden');
                    toast(r.data.minutes ? `临时直链已生成，有效 ${r.data.minutes} 分钟` : r.message, 'g');
                } else toast(r.message, 'r');
            } catch (e) { toast(errMsg(e), 'r'); }
        }
        async function copyLink() {
            const v = document.getElementById('link').value;
            if (!v) return;
            try {
                await navigator.clipboard.writeText(v);
                toast('直链已复制到剪贴板', 'g');
            } catch (e) {
                const i = document.getElementById('link');
                i.select();
                if (document.execCommand('copy')) toast('直链已复制到剪贴板', 'g');
                else toast('复制失败，请手动选中链接复制', 'r');
            }
        }

        // ============ 右键菜单 ============
        let ctxTarget = '';
        function showCtx(e, name, isFolder) {
            e.preventDefault();
            ctxTarget = name;
            document.getElementById('ctxPreviewItem').style.display = (!isFolder && isImageFile(name)) ? '' : 'none';
            document.getElementById('ctxRenameItem').style.display = isFolder ? 'none' : '';
            document.getElementById('ctxDownloadItem').style.display = isFolder ? 'none' : '';
            document.getElementById('ctxDeleteItem').style.display = isFolder ? 'none' : '';
            document.getElementById('ctxDeleteFolderItem').style.display = isFolder ? '' : 'none';
            const m = document.getElementById('ctxmenu');
            m.style.display = 'block';
            const x = Math.max(8, Math.min(e.clientX, window.innerWidth - m.offsetWidth - 8));
            const y = Math.max(8, Math.min(e.clientY, window.innerHeight - m.offsetHeight - 8));
            m.style.left = x + 'px';
            m.style.top = y + 'px';
        }
        function hideCtx() { document.getElementById('ctxmenu').style.display = 'none'; }
        function ctxRename() { const n = ctxTarget; hideCtx(); doRename(n); }
        function ctxDelete() { const n = ctxTarget; hideCtx(); deleteFileByName(n, n === curFile); }
        function ctxDeleteFolder() { const n = ctxTarget; hideCtx(); deleteFolderByName(n); }
        function ctxDownload() { const n = ctxTarget; hideCtx(); downloadByName(n); }

        // 列表事件委托
        let longPressFired = false;
        document.getElementById('flist').addEventListener('click', e => {
            // 长按松手后浏览器还会补发一次 click，吞掉它，免得菜单刚弹出就被关掉/误开文件
            if (longPressFired) {
                longPressFired = false;
                e.preventDefault(); e.stopPropagation();
                return;
            }
            const chk = e.target.closest('.fcheck');
            if (chk) {
                if (chk.checked) selected.add(chk.dataset.name);
                else selected.delete(chk.dataset.name);
                updBatchBtn();
                return;
            }
            const fo = e.target.closest('.fitem.folder');
            if (fo) { enterFolder(fo.dataset.folder); return; }
            const it = e.target.closest('.fitem'); if (it) openFromList(it.dataset.name);
        });
        let pressTimer = null;
        document.getElementById('flist').addEventListener('touchstart', e => {
            const it = e.target.closest('.fitem');
            if (!it || e.target.closest('.fcheck')) return;
            const t = e.touches[0];
            pressTimer = setTimeout(() => {
                longPressFired = true;
                const fo = e.target.closest('.fitem.folder');
                if (fo) showCtx({preventDefault(){}, clientX:t.clientX, clientY:t.clientY}, curDir + fo.dataset.folder + '/', true);
                else showCtx({preventDefault(){}, clientX:t.clientX, clientY:t.clientY}, it.dataset.name, false);
            }, 550);
        }, {passive:true});
        ['touchend','touchmove','touchcancel'].forEach(ev =>
            document.getElementById('flist').addEventListener(ev, () => {
                clearTimeout(pressTimer);
                // 有些浏览器长按后不补发 click，过期清掉标记，免得吞掉下一次正常点按
                if (longPressFired) setTimeout(() => { longPressFired = false; }, 800);
            }, {passive:true}));
        document.getElementById('flist').addEventListener('contextmenu', e => {
            const fo = e.target.closest('.fitem.folder');
            if (fo) { showCtx(e, curDir + fo.dataset.folder + '/', true); return; }
            const it = e.target.closest('.fitem:not(.folder)'); if (it) showCtx(e, it.dataset.name, false);
        });
        document.addEventListener('click', () => { hideCtx(); hideNewMenu(); hideUpMenu(); });
        document.addEventListener('contextmenu', e => { if (!e.target.closest('.fitem')) hideCtx(); });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') hideCtx();
            const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName || '');
            if (!typing && viewMode === 'image' && e.key === 'ArrowLeft') previewStep(-1);
            if (!typing && viewMode === 'image' && e.key === 'ArrowRight') previewStep(1);
        });
        window.addEventListener('scroll', hideCtx, true);

        // ============ 行号 / 统计 ============
        function updLn() {
            const count = ed.value.split('\n').length;
            if (count === lastLineCount) return; // 行数没变不重建，避免大文件卡顿
            lastLineCount = count;
            let html = '';
            for (let i = 1; i <= count; i++) html += `<span>${i}</span>`;
            ln.innerHTML = html;
        }
        function updStats() {
            if (viewMode === 'image') return; // 图片视图的统计由 showPreview 维护
            const t = ed.value;
            document.getElementById('chars').textContent = '字符: ' + t.length;
            document.getElementById('lines').textContent = '行: ' + t.split('\n').length;
            if (curFile) document.getElementById('fsize').textContent = '大小: ' + fmtSize(new Blob([t]).size);
        }
        function setStatus(s, t) { sdot.className = 'sd ' + s; stxt.textContent = t; }

        // ============ 退出 ============
        async function logout() {
            if (!confirmDiscard()) return;
            try {
                const fd = new FormData();
                fd.append('action', 'logout');
                await postApi(fd);
            } catch (e) { /* 忽略，直接跳登录页 */ }
            redirectGuardReset();
            location.href = 'index.php?manual=1';
        }

        // ============ Toast ============
        function toast(msg, type = 'b') {
            const c = document.getElementById('toasts');
            const d = document.createElement('div');
            d.className = 'toast ' + type;
            d.textContent = msg;
            c.appendChild(d);
            setTimeout(() => {
                d.style.opacity = '0'; d.style.transform = 'translateY(16px)';
                d.style.transition = 'all .3s';
                setTimeout(() => d.remove(), 300);
            }, 2800);
        }

        // ============ 工具函数 ============
        function fmtSize(b) {
            b = Number(b) || 0;
            if (b < 1024) return b + ' B';
            if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
            if (b < 1073741824) return (b / 1048576).toFixed(1) + ' MB';
            if (b < 1099511627776) return (b / 1073741824).toFixed(2) + ' GB';
            return (b / 1099511627776).toFixed(2) + ' TB';
        }
        function fmtTime(s) {
            if (!s) return '';
            const d = new Date(s);
            if (isNaN(d)) return s;
            const p = n => (n < 10 ? '0' + n : n);
            return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
        }
        // 宝塔面板式文件图标：黄色文件夹 / 白色文档+折角+底部类型色标
        function folderIcon() {
            return '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">'
                + '<path d="M2 5.5A1.5 1.5 0 0 1 3.5 4h5l2 2.5h10A1.5 1.5 0 0 1 22 8v.5H2z" fill="#f7c948"/>'
                + '<path d="M2 8.5h20l-1.6 9.2A2 2 0 0 1 18.4 19.5H5.6a2 2 0 0 1-2-1.8z" fill="#ffd95e"/>'
                + '<path d="M2 8.5h20l-.4 2.3H2.4z" fill="#f0b429" opacity=".55"/></svg>';
        }
        function fileIcon(n) {
            const e = (n.split('.').pop() || '').toLowerCase();
            const colors = {
                html:'#e9622c',htm:'#e9622c',css:'#2b7cd3',js:'#e8b400',ts:'#3178c6',
                php:'#777bb4',py:'#3a9e4f',java:'#c74634',go:'#00a7c7',rs:'#b65c2e',
                json:'#c98a00',xml:'#e67e22',yml:'#cb3837',yaml:'#cb3837',ini:'#7f8c8d',
                cfg:'#7f8c8d',conf:'#7f8c8d',md:'#2b7cd3',txt:'#95a5a6',log:'#95a5a6',
                sql:'#336791',sh:'#4eaa25',bat:'#4eaa25',csv:'#1e9e62',pdf:'#d32f2f',
                zip:'#b7791f',rar:'#b7791f',gz:'#b7791f','7z':'#b7791f',tar:'#b7791f',
                mp3:'#8e44ad',mp4:'#c0392b',mov:'#c0392b',apk:'#3ddc84',exe:'#5d6d7e'
            };
            const imgs = ['png','jpg','jpeg','gif','svg','webp','bmp','ico','avif'];
            const doc = '<path d="M6 2.5h7L18 7.5v13a1.5 1.5 0 0 1-1.5 1.5h-10A1.5 1.5 0 0 1 5 20.5v-16A1.5 1.5 0 0 1 6.5 3z" fill="#fff" stroke="#b9c6cd"/>'
                + '<path d="M13 2.5v5h5z" fill="#e8eef1"/>';
            if (imgs.includes(e)) {
                return '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">' + doc
                    + '<circle cx="9" cy="10" r="1.6" fill="#f7c948"/>'
                    + '<path d="M6 19l4.2-5 2.8 3.2L15.5 14 18 17.5V19z" fill="#527f4b"/></svg>';
            }
            const label = (e && e.length <= 4 && e !== n.toLowerCase()) ? e.toUpperCase() : '';
            const color = colors[e] || '#90a4ae';
            return '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">' + doc
                + (label
                    ? '<rect x="3.5" y="14.5" width="13" height="5.5" rx="1.2" fill="' + color + '"/>'
                      + '<text x="10" y="18.6" font-size="4.6" font-weight="700" fill="#fff" text-anchor="middle" font-family="Arial,sans-serif">' + label + '</text>'
                    : '<path d="M8 10h7M8 13h7M8 16h4.5" stroke="#b0bec5" stroke-width="1.4" stroke-linecap="round"/>')
                + '</svg>';
        }
        function attr(s) {
            return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                .replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/'/g, '&#39;');
        }

        // ============ 事件 ============
        let draftTimer = null;
        ed.addEventListener('input', () => {
            updLn(); updStats();
            if (isDirty()) {
                setStatus('dirty', '未保存');
                clearTimeout(draftTimer);
                const fileAtInput = curFile, valueAtInput = ed.value;
                draftTimer = setTimeout(() => {
                    // 触发时再核对：已切文件或已改回原文则不写草稿，防串文件/误报
                    if (curFile === fileAtInput && isDirty()) {
                        try { localStorage.setItem(draftKey(fileAtInput), valueAtInput); } catch (e) {}
                    }
                }, 600);
            } else if (curFile) {
                // 改回与原文一致（含仅换行差异）：清掉待写/已有草稿
                clearTimeout(draftTimer);
                try { localStorage.removeItem(draftKey(curFile)); } catch (e) {}
                setStatus('ok', '已保存');
            }
        });
        ed.addEventListener('scroll', () => { ln.scrollTop = ed.scrollTop; });
        fp.addEventListener('keydown', e => { if (e.key === 'Enter') loadFile(); });
        document.addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); saveFile(); }
            if (e.key === 'Tab' && document.activeElement === ed) {
                e.preventDefault();
                const s = ed.selectionStart, end = ed.selectionEnd;
                ed.value = ed.value.substring(0, s) + '\t' + ed.value.substring(end);
                ed.selectionStart = ed.selectionEnd = s + 1;
                ed.dispatchEvent(new Event('input'));
            }
        });
        window.addEventListener('beforeunload', e => {
            if (isDirty()) {
                e.preventDefault();
                e.returnValue = '有未保存的修改！';
                return e.returnValue;
            }
        });

        SECRET_INPUT_IDS.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.addEventListener('input', () => { el.dataset.userEdited = '1'; });
        });

        // ============ 启动 ============
        init();
    </script>
    <div id="upPanel"><div class="up-title">正在上传</div><div class="up-bar"><div class="up-fill" id="upFill"></div></div><div class="up-info" id="upInfo"></div></div>
    <div id="dropMask">松开鼠标，上传文件 / 文件夹到当前目录</div>
</body>
</html>
