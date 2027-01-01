<?php
/**
 * ============================================
 * 对象存储文档管理 - API后端（安全修复版）
 * 纯PHP实现，零SDK依赖
 * 支持：登录/退出、后端切换、读取/保存/删除/重命名/列出/上传/下载/
 *       批量删除/临时签名直链、登录后「⚙ 设置」界面填写 OSS/COS/R2/Vercel Blob 信息、
 *       测试连接、修改登录密码（无需手动改 config.ini）
 * 安全：CSRF、防爆破、TLS校验、配置防下载、会话超时、Key规范化
 * ============================================
 *
 * 【部署与安全说明】
 * 文件清单（5个核心文件 + data/ 文件夹）：index.php 登录页 / manager.php
 *   管理页 / api.php 接口 / logout.php 退出，配置放在 data/config.ini
 *   （模板见下；首次访问会自动在 data/ 生成模板，旧位置的 config.ini
 *   也会自动迁移进 data/）。旧版 debug.php、test_cos_step.php 无需登录
 *   即可读桶内容，务必不要部署、服务器上有就删除。
 * 部署：PHP 7.4+（curl、simplexml 扩展），data/ 目录需可写。
 * config.ini 放在网站目录下的 data/ 文件夹（data/config.ini，便于管理，
 *   程序优先读它；其次兼容上一级 ../config.ini，最后兼容根目录旧位置）。
 *   不要放网站根目录，否则可能被直接下载泄露密钥；若它在根目录或上一级
 *   且 data/ 可写，程序会自动把它迁移进 data/。
 * Nginx 不读 .htaccess，必须在站点配置手动加拒绝规则并重载：
 *     location ^~ /data/ { deny all; }
 *     location ~* \.ini$ { deny all; }
 *   加完实测访问 /data/config.ini、/config.ini 应返回 403/404。
 *   Apache/IIS 程序会自动在 data/ 生成 .htaccess/web.config 拒绝规则。
 * 首次部署流程：打开登录页创建管理员账号（设置账号+密码），创建后自动
 *   登录；再点右上角「设置」填写 OSS/COS/R2/Vercel Blob 密钥、测试连接即可，
 *   之后不用再手动改 config.ini。账号创建接口仅在未初始化时可用。
 * 兼容旧配置：已有真实 password 但无 username 时，首次登录输入想用的账号
 *   和现有密码，验证成功后自动保存 username，之后必须账号+密码登录。
 * 密钥建议用 RAM/子账号最小权限（只授权目标桶读写），不要用主账号 AK；
 *   可配合 [app] prefix = docs/ 限制只能管理该目录。
 * [app] 可选：session_timeout 会话超时秒（60~604800）；debug=1 接口返回
 *   上游错误详情（仅排障，生产务必 0，平时详情写 data/error.log）。
 *
 * 【config.ini 模板】
 * ; ============================================
 * ; 阿里云OSS / 腾讯云COS 文档管理器 配置文件（示例，不含真实密钥）
 * ;
 * ; config.ini 放在网站目录下的 data/ 文件夹（data/config.ini），程序优先读取它；
 * ; 其次兼容上一级 ../config.ini，最后兼容网站根目录 config.ini。
 * ; 不要把 config.ini 放在网站根目录，否则可能被直接下载泄露密钥！
 * ; Nginx 用户务必加拒绝规则：location ^~ /data/ { deny all; }
 * ; ============================================
 *
 * [oss]
 * ; 阿里云 AccessKey ID（必填，建议用 RAM 子账号，只授权目标桶读写）
 * access_key_id = your_oss_access_key_id
 *
 * ; 阿里云 AccessKey Secret（必填）
 * access_key_secret = your_oss_access_key_secret
 *
 * ; OSS Endpoint，例如: oss-cn-guangzhou.aliyuncs.com
 * endpoint = oss-cn-your-region.aliyuncs.com
 *
 * ; Bucket 名称，例如: my-bucket
 * bucket = your-oss-bucket
 *
 * [app]
 * ; 管理员账号（首次运行在登录页创建；旧配置留空时首次登录自动补设）
 * username =
 *
 * ; 登录密码（首次运行创建账号时自动写入哈希）。占位符 your_login_password 和默认值 admin123 表示尚未初始化。
 * ; 强烈建议填 password_hash 哈希而不是明文，生成方法（任选其一）：
 * ; php -r "echo password_hash('你的密码', PASSWORD_DEFAULT), PHP_EOL;"
 * ; 把输出的 $2y$... 整串填到下面。
 * ; 注意：密码若含; 或 # 字符，ini 解析会当注释截断，必须用双引号包起来，
 * ; 例如 password = "abc;123#xyz"（哈希不含这两个字符，无此问题）
 * password = your_login_password
 *
 * ; 会话超时时间（秒），默认 3600；最小 60，最大 604800（7天）
 * session_timeout = 3600
 *
 * ; 默认后端：oss / cos / r2 / vercel（设置界面可改，缺省 oss）
 * default_backend = oss
 *
 * ; 可选：限制只能操作某个目录前缀（留空 = 整个桶）
 * ; 例如 prefix = docs/ 表示只能管理 docs/ 下的文件
 * prefix =
 *
 * ; 调试模式：1 时接口错误会返回上游详情（仅排障时开启，生产环境务必 0）
 * debug = 0
 *
 * ; ============================================
 * ; 腾讯云 COS 配置（可选，与阿里云 OSS 切换使用）
 * ; 在网页右上角可切换使用哪一个存储后端
 * ; ============================================
 * [cos]
 * ; 腾讯云 SecretId（必填，建议用子账号最小权限）
 * secret_id = your_cos_secret_id
 *
 * ; 腾讯云 SecretKey（必填）
 * secret_key = your_cos_secret_key
 *
 * ; 地域，例如: ap-guangzhou
 * region = ap-guangzhou
 *
 * ; 存储桶名称，格式: bucket-appid，例如: mybucket-1250000000
 * bucket = your-cos-bucket-appid
 *
 * [r2]
 * ; Cloudflare R2（S3 兼容，可选）
 * account_id = your_r2_account_id
 * access_key_id = your_r2_access_key_id
 * secret_access_key = your_r2_secret_access_key
 * bucket = your-r2-bucket
 * ; 可选：公开访问域名（r2.dev 或自定义域名，带 https://），用于直链
 * public_url =
 *
 * [vercel]
 * ; Vercel Blob（可选）：BLOB_READ_WRITE_TOKEN，Token 本身已绑定某个 Blob Store
 * token = your_vercel_blob_token
 * ; 可选：Store ID（短ID，如 abcd123），用于拼直链 https://<store_id>.public.blob.vercel-storage.com/文件
 * store_id =
 * ; 兼容旧配置：store_url = https://<store_id>.public.blob.vercel-storage.com（设置界面保存时自动同步）
 * store_url =
 */

// ===== JSON 兜底（最先执行）：任何 Warning/Fatal 都不污染接口输出 =====
// 错误只记日志不显示；输出缓冲捕获意外输出；Fatal 时返回 JSON。
// 下载/预览是二进制响应，会设置 $GLOBALS['oss_binary_response']，
// 此时 shutdown 不再追加 JSON，避免污染文件内容。
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$GLOBALS['oss_binary_response'] = false;
set_error_handler(function ($severity, $message, $file, $line) {
    // Warning/Notice/Deprecated 只记日志，绝不输出到响应体
    error_log('PHP ' . $severity . ': ' . $message . ' in ' . $file . ':' . $line);
    return true;
});
ob_start();
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
    error_log('FATAL: ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']);
    if (!empty($GLOBALS['oss_binary_response'])) return; // 二进制响应已发出，不追加 JSON
    while (ob_get_level() > 0) { ob_end_clean(); }
    if (headers_sent()) return; // 头已发出无法改状态码，避免二次输出
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 500, 'message' => '服务器内部错误，详情见 data/error.log'],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
});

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
; 阿里云OSS / 腾讯云COS 文档管理器 配置文件（示例，不含真实密钥）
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

// 日志写 data/error.log（display_errors/输出缓冲/Fatal 兜底见文件顶部）
$dataDir = oss_ensure_data_protection();
ini_set('error_log', $dataDir . '/error.log');

oss_start_session();
date_default_timezone_set('Asia/Shanghai');

// 加载配置（优先 data/config.ini）
list($config, $configFile, $configWarnings) = oss_load_config();
if (!$config || empty($config['app']) || !is_array($config['app'])) {
    sendJson(500, '配置文件加载失败，请检查 config.ini（模板见本文件头部注释，首次访问会自动生成 data/config.ini）');
}

$ossCfg = (isset($config['oss']) && is_array($config['oss'])) ? $config['oss'] : [];
$cosCfg = (isset($config['cos']) && is_array($config['cos'])) ? $config['cos'] : [];
$r2Cfg = (isset($config['r2']) && is_array($config['r2'])) ? $config['r2'] : [];
$vercelCfg = (isset($config['vercel']) && is_array($config['vercel'])) ? $config['vercel'] : [];
define('ALL_BACKENDS', 'oss,cos,r2,vercel');
define('APP_VERSION', '1.2.7');
$appCfg = $config['app'];

// 后端选择：默认取配置 [app] default_backend（设置界面可改），页面切换存于会话
$backend = $_SESSION['backend'] ?? (string)($appCfg['default_backend'] ?? 'oss');
if (!in_array($backend, explode(',', ALL_BACKENDS), true)) {
    $backend = 'oss';
}

// 常量（统一转 string，避免 trim(null) 等 PHP 8.1 弃用问题；密码不 trim）
define('AK_ID', trim((string)($ossCfg['access_key_id'] ?? '')));
define('AK_SECRET', trim((string)($ossCfg['access_key_secret'] ?? '')));
define('ENDPOINT', trim((string)($ossCfg['endpoint'] ?? '')));
define('BUCKET', trim((string)($ossCfg['bucket'] ?? '')));
define('USERNAME', trim((string)($appCfg['username'] ?? '')));
define('PASSWORD', (string)($appCfg['password'] ?? ''));
define('TIMEOUT', oss_session_timeout($config));
define('DEBUG_MODE', !empty($appCfg['debug']) && (string)$appCfg['debug'] !== '0');
// 可选前缀限制：非空时只能操作该前缀下的对象（默认空 = 全桶）
$prefixCfg = trim((string)($appCfg['prefix'] ?? ''));
define('KEY_PREFIX', $prefixCfg === '' ? '' : rtrim(ltrim($prefixCfg, '/'), '/') . '/');

// 文本编辑允许的扩展名与大小上限
define('TEXT_EXTS', 'txt,md,markdown,json,jsonc,xml,csv,tsv,html,htm,css,scss,less,js,mjs,cjs,ts,tsx,jsx,vue,php,py,rb,go,java,c,cpp,h,hpp,cs,rs,swift,kt,sh,bash,zsh,bat,cmd,ps1,log,yml,yaml,toml,ini,cfg,conf,config,sql,svg,env,gitignore,dockerignore,m3u,m3u8,pls,srt,vtt,ass,lrc,properties,gradle,mk,cmake,lock,plist,reg,inf,url,desktop,service,timer,mount,txt2');
define('MAX_TEXT_BYTES', 5 * 1024 * 1024);
define('LIST_MAX', 10000);

// ========== 路由分发 ==========
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

// 写操作必须 POST + CSRF token
$writeActions = ['setupAccount', 'logout', 'setBackend', 'save', 'delete', 'rename', 'upload', 'batchDelete', 'deleteFolder', 'signUrl', 'createFolder', 'getSettings', 'saveSettings', 'testConnection', 'changePassword', 'upgradeCheck', 'upgradeDo'];
if (in_array($action, $writeActions, true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        sendJson(405, '该操作只允许 POST');
    }
    if (!oss_csrf_valid()) {
        sendJson(403, 'CSRF 校验失败，请刷新页面后重试');
    }
}

switch ($action) {
    case 'login':      doLogin();      break;
    case 'setupAccount': doSetupAccount(); break;
    case 'logout':     doLogout();     break;
    case 'check':      doCheckLogin(); break;
    case 'setBackend': doSetBackend(); break;
    case 'read':       doRead();       break;
    case 'save':       doSave();       break;
    case 'delete':     doDelete();     break;
    case 'list':       doList();       break;
    case 'rename':     doRename();     break;
    case 'upload':     doUpload();     break;
    case 'download':   doDownload();   break;
    case 'preview':    doPreview();    break;
    case 'batchDelete': doBatchDelete(); break;
    case 'deleteFolder': doDeleteFolder(); break;
    case 'signUrl':    doSignUrl();    break;
    case 'createFolder': doCreateFolder(); break;
    case 'getSettings': doGetSettings(); break;
    case 'saveSettings': doSaveSettings(); break;
    case 'testConnection': doTestConnection(); break;
    case 'changePassword': doChangePassword(); break;
    case 'upgradeCheck':   doUpgradeCheck();   break;
    case 'upgradeDo':      doUpgradeDo();      break;
    default:           sendJson(400, '未知操作');
}

// ========== 登录相关 ==========

/** 密码是否仍为占位符/已知默认值（此类密码拒绝登录） */
function passwordIsPlaceholder() {
    return PASSWORD === '' || PASSWORD === 'your_login_password' || PASSWORD === 'admin123';
}

/** 密码是否为 password_hash 哈希 */
function passwordIsHash() {
    return strpos(PASSWORD, '$2y$') === 0 || strpos(PASSWORD, '$2a$') === 0
        || strpos(PASSWORD, '$argon2') === 0;
}

/** 账号状态：setup=尚未创建（密码占位符）；legacy=旧配置有密码无账号；ready=账号密码齐全 */
function accountState() {
    if (passwordIsPlaceholder()) return 'setup';
    if (USERNAME === '' || USERNAME === 'your_username') return 'legacy';
    return 'ready';
}

/** 校验管理员账号格式，返回错误信息（空串 = 正常） */
function validateUsername($username) {
    $username = trim((string)$username);
    if ($username === '') return '请输入账号';
    if (!preg_match('/^[\p{L}\p{N}_.\-@]{2,32}$/u', $username)) {
        return '账号需为 2-32 位字母、数字、中文或 _ . - @，不能含空格';
    }
    return '';
}

/** 建立登录会话（防会话固定、轮换 CSRF） */
function establishLoginSession($username) {
    session_regenerate_id(true);
    $_SESSION['oss_ok'] = true;
    $_SESSION['oss_user'] = $username;
    $_SESSION['oss_time'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** 登录成功统一响应 */
function sendLoginSuccess($username, $message, $extraWarnings = []) {
    global $configWarnings;
    $warnings = array_merge($configWarnings, $extraWarnings);
    sendJson(200, $message, ['csrf' => $_SESSION['csrf_token'], 'warnings' => $warnings,
        'username' => $username, 'account_state' => 'ready',
        'needs_setup' => configNeedsSetup(), 'configured' => configuredBackends()]);
}

/**
 * 首次运行创建管理员账号。仅当密码仍为占位符/空（尚未初始化）时可用，
 * 初始化后接口关闭防抢注；加文件锁并在锁内重读配置，防并发抢注。
 */
function doSetupAccount() {
    global $configFile;
    if (accountState() !== 'setup') {
        sendJson(409, '管理员账号已创建，初始化接口已关闭，请直接登录');
    }
    $username = trim((string)($_POST['username'] ?? ''));
    $pwd = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $err = validateUsername($username);
    if ($err !== '') sendJson(400, $err);
    if (strlen($pwd) < 8) sendJson(400, '密码至少 8 位');
    if ($pwd !== $confirm) sendJson(400, '两次输入的密码不一致');
    if ($pwd === 'your_login_password' || $pwd === 'admin123') {
        sendJson(400, '密码不能使用占位符/默认密码');
    }
    $dataDir = oss_ensure_data_protection();
    $lockFp = @fopen($dataDir . '/setup.lock', 'c+');
    if (!$lockFp) sendJson(500, 'data/ 目录不可写，无法创建账号，请检查目录权限');
    flock($lockFp, LOCK_EX);
    // 锁内重读实际配置：并发请求中先完成者已初始化时，后来者在此被挡下
    $fresh = ($configFile && is_file($configFile)) ? @parse_ini_file($configFile, true) : false;
    $freshPwd = is_array($fresh) ? (string)($fresh['app']['password'] ?? '') : '';
    if ($freshPwd !== '' && $freshPwd !== 'your_login_password' && $freshPwd !== 'admin123') {
        flock($lockFp, LOCK_UN); fclose($lockFp);
        sendJson(409, '管理员账号已创建，初始化接口已关闭，请直接登录');
    }
    $hash = password_hash($pwd, PASSWORD_DEFAULT);
    if ($hash === false) {
        flock($lockFp, LOCK_UN); fclose($lockFp);
        sendJson(500, '生成密码哈希失败');
    }
    $err = writeConfigUpdates(['app' => ['username' => $username, 'password' => $hash]]);
    flock($lockFp, LOCK_UN); fclose($lockFp);
    if ($err !== '') sendJson(500, $err);
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    loginRecordSuccess($ip);
    establishLoginSession($username);
    sendLoginSuccess($username, '管理员账号创建成功');
}

function doLogin() {
    $state = accountState();
    if ($state === 'setup') {
        sendJson(409, '尚未创建管理员账号，请先创建账号', ['account_state' => 'setup']);
    }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $lockLeft = loginLockRemaining($ip);
    if ($lockLeft > 0) {
        sendJson(429, '登录失败次数过多，请 ' . ceil($lockLeft / 60) . ' 分钟后再试');
    }
    $username = trim((string)($_POST['username'] ?? ''));
    $pwd = (string)($_POST['password'] ?? ''); // 不 trim，密码可含首尾空格
    $pwdOk = passwordIsHash() ? password_verify($pwd, PASSWORD) : hash_equals(PASSWORD, $pwd);
    $userOk = ($state === 'legacy') || hash_equals(USERNAME, $username);
    if (!$pwdOk || !$userOk) {
        loginRecordFailure($ip);
        sendJson(401, '账号或密码错误');
    }
    $warnings = [];
    if ($state === 'legacy') {
        // 旧配置兼容：现有密码验证通过后，把本次输入的账号保存为管理员账号
        $err = validateUsername($username);
        if ($err !== '') sendJson(400, '首次登录请补设账号：' . $err);
        $updates = ['username' => $username];
        if (!passwordIsHash()) {
            // 顺手把明文密码升级为哈希
            $hash = password_hash($pwd, PASSWORD_DEFAULT);
            if ($hash !== false) $updates['password'] = $hash;
        }
        $err = writeConfigUpdates(['app' => $updates]);
        if ($err !== '') sendJson(500, '账号保存失败：' . $err);
        $warnings[] = '管理员账号已保存，之后请使用该账号登录';
    } elseif (!passwordIsHash()) {
        $warnings[] = '提示：config.ini 中是明文密码，建议在设置里修改密码（自动存为哈希）';
    }
    loginRecordSuccess($ip);
    establishLoginSession($state === 'legacy' ? $username : USERNAME);
    sendLoginSuccess($_SESSION['oss_user'], '登录成功', $warnings);
}

function doLogout() {
    $_SESSION = [];
    session_destroy();
    sendJson(200, '已退出');
}

function backendLabel($b) {
    $map = ['oss' => '阿里云OSS', 'cos' => '腾讯云COS',
            'r2' => 'Cloudflare R2', 'vercel' => 'Vercel Blob'];
    return $map[$b] ?? $b;
}

/** 切换存储后端，选择存于会话 */
function doSetBackend() {
    checkLogin();
    $b = (string)($_POST['backend'] ?? '');
    if (!in_array($b, explode(',', ALL_BACKENDS), true)) {
        sendJson(400, '不支持的存储后端');
    }
    $err = validateBackendConfig($b);
    if ($err !== '') sendJson(500, $err);
    oss_start_session(); // checkLogin 已释放锁，写 session 前重开
    $_SESSION['backend'] = $b;
    sendJson(200, '已切换到' . backendLabel($b), ['backend' => $b]);
}

function doCheckLogin() {
    global $configWarnings;
    if (needLogin()) {
        sendJson(401, '未登录', ['account_state' => accountState()]);
    }
    sendJson(200, '已登录', ['csrf' => oss_csrf_token(), 'warnings' => $configWarnings,
        'username' => (string)($_SESSION['oss_user'] ?? USERNAME), 'account_state' => 'ready',
        'needs_setup' => configNeedsSetup(), 'configured' => configuredBackends()]);
}

function needLogin() {
    // 未创建账号、旧配置未补设账号、或会话账号与配置不一致时都必须重新登录
    if (accountState() !== 'ready'
        || empty($_SESSION['oss_ok'])
        || !hash_equals(USERNAME, (string)($_SESSION['oss_user'] ?? ''))) {
        if (!empty($_SESSION['oss_ok'])) { $_SESSION = []; session_destroy(); }
        return true;
    }
    $last = isset($_SESSION['oss_time']) ? intval($_SESSION['oss_time']) : 0;
    if ($last <= 0 || time() - $last > TIMEOUT) {
        $_SESSION = [];
        session_destroy();
        return true;
    }
    $_SESSION['oss_time'] = time();
    return false;
}

function checkLogin() {
    if (needLogin()) {
        sendJson(401, '请先登录');
    }
    // 登录校验通过后释放 session 独占锁：后面的对象存储请求可能要等几秒，
    // 不释放的话同浏览器其他请求（切目录/预览/查更新）全排队转圈。
    // 需要写 session 的处理函数（切换后端/保存设置/改密码）写之前会
    // 用 oss_start_session() 重新打开。
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

// ========== 登录防爆破（失败计数存 data/login_attempts.json） ==========

function loginAttemptsFile() {
    return __DIR__ . '/data/login_attempts.json';
}

/** 读-改-写计数文件（带文件锁），$fn 接收全部记录数组并返回 [新数组, 返回值] */
function loginAttemptsUpdate($fn) {
    $file = loginAttemptsFile();
    $fp = @fopen($file, 'c+');
    if (!$fp) { // data 不可写时降级为不计数，但记日志
        error_log('无法打开登录计数文件: ' . $file);
        $r = $fn([]);
        return $r[1];
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $all = $raw ? json_decode($raw, true) : [];
    if (!is_array($all)) $all = [];
    list($all, $ret) = $fn($all);
    // 清理过期记录，避免文件无限增长
    $now = time();
    foreach ($all as $k => $v) {
        if (!isset($v['until']) || $v['until'] < $now - 86400) unset($all[$k]);
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($all));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ret;
}

function loginLockRemaining($ip) {
    $key = hash('sha256', $ip);
    return loginAttemptsUpdate(function ($all) use ($key) {
        $left = 0;
        if (isset($all[$key]['until'])) {
            $left = max(0, intval($all[$key]['until']) - time());
        }
        return [$all, $left];
    });
}

function loginRecordFailure($ip) {
    $key = hash('sha256', $ip);
    loginAttemptsUpdate(function ($all) use ($key) {
        $now = time();
        $rec = $all[$key] ?? ['count' => 0, 'until' => 0, 'first' => $now];
        if ($now - intval($rec['first'] ?? $now) > 600) { // 10 分钟窗口外重新计数
            $rec = ['count' => 0, 'until' => 0, 'first' => $now];
        }
        $rec['count'] = intval($rec['count']) + 1;
        if ($rec['count'] >= 5) {
            $rec['until'] = $now + 600; // 锁定 10 分钟
            $rec['count'] = 0;
            $rec['first'] = $now;
        }
        $all[$key] = $rec;
        return [$all, null];
    });
}

function loginRecordSuccess($ip) {
    $key = hash('sha256', $ip);
    loginAttemptsUpdate(function ($all) use ($key) {
        unset($all[$key]);
        return [$all, null];
    });
}

// ========== 设置界面（登录后填写 OSS/COS 信息） ==========

/** 配置值是否为占位符/未填写 */
function isPlaceholderVal($v) {
    $v = trim((string)$v);
    return $v === '' || strpos($v, 'your_') === 0 || strpos($v, 'your-') === 0
        || strpos($v, 'oss-cn-your-region') !== false;
}

/** 密钥脱敏状态：只返回是否已设置和末 4 位，绝不返回明文 */
function secretStatus($v) {
    $v = trim((string)$v);
    if (isPlaceholderVal($v)) return ['set' => false, 'tail' => ''];
    return ['set' => true, 'tail' => strlen($v) > 4 ? substr($v, -4) : '****'];
}

/** 指定后端配置是否完整（非占位符） */
function backendConfigured($b) {
    return validateBackendConfig($b) === '';
}
function configuredBackends() {
    $out = [];
    foreach (explode(',', ALL_BACKENDS) as $b) $out[$b] = backendConfigured($b);
    return $out;
}
/** 任一平台配置完整即可使用；全都没配好时引导设置 */
function configNeedsSetup() {
    return !in_array(true, configuredBackends(), true);
}

/** 非密钥字段回显值（占位符显示为空） */
function plainVal($v) {
    return isPlaceholderVal($v) ? '' : trim((string)$v);
}

/** 从 Vercel Store 域名提取 store_id（子域名首段），如 https://abcd123.public.blob.vercel-storage.com -> abcd123 */
function vercelStoreIdFromUrl($url) {
    $url = trim((string)$url);
    if ($url === '' || isPlaceholderVal($url)) return '';
    $host = parse_url(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST);
    if (!$host) return '';
    $first = explode('.', strtolower($host))[0];
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9\-]*$/', $first) ? $first : '';
}

/** 解析 Vercel store_id：优先配置 store_id，兼容旧配置只有 store_url 时提取子域名首段 */
function vercelStoreIdResolved($cfg) {
    $id = plainVal($cfg['store_id'] ?? '');
    if ($id !== '') {
        // 用户误把完整域名填进 store_id 时自动提取首段
        if (strpos($id, '.') !== false || strpos($id, '/') !== false) {
            $id = vercelStoreIdFromUrl($id);
        }
        return $id;
    }
    return vercelStoreIdFromUrl($cfg['store_url'] ?? '');
}

/** 解析 Vercel Store 直链域名：优先 store_url，其次由 store_id 拼，都没有返回空串（调用方再从列表识别） */
function vercelStoreUrlResolved($cfg) {
    $url = rtrim(plainVal($cfg['store_url'] ?? ''), '/');
    if ($url !== '') {
        if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
        return $url;
    }
    $id = vercelStoreIdResolved($cfg);
    return $id !== '' ? 'https://' . $id . '.public.blob.vercel-storage.com' : '';
}

/** 规范化公开域名：补 https://、去尾斜杠（R2 public_url 已带 https:// 时原样保留） */
function normalizePublicUrl($v) {
    $v = rtrim(plainVal($v), '/');
    if ($v !== '' && !preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
    return $v;
}

/** 读取当前设置（密钥脱敏） */
function doGetSettings() {
    checkLogin();
    global $ossCfg, $cosCfg, $r2Cfg, $vercelCfg, $appCfg, $backend;
    sendJson(200, '成功', [
        'oss' => [
            'access_key_id'     => secretStatus($ossCfg['access_key_id'] ?? ''),
            'access_key_secret' => secretStatus($ossCfg['access_key_secret'] ?? ''),
            'bucket'            => plainVal($ossCfg['bucket'] ?? ''),
            'endpoint'          => plainVal($ossCfg['endpoint'] ?? ''),
        ],
        'cos' => [
            'secret_id'  => secretStatus($cosCfg['secret_id'] ?? ''),
            'secret_key' => secretStatus($cosCfg['secret_key'] ?? ''),
            'bucket'     => plainVal($cosCfg['bucket'] ?? ''),
            'region'     => plainVal($cosCfg['region'] ?? ''),
        ],
        'r2' => [
            'account_id'        => plainVal($r2Cfg['account_id'] ?? ''),
            'access_key_id'     => secretStatus($r2Cfg['access_key_id'] ?? ''),
            'secret_access_key' => secretStatus($r2Cfg['secret_access_key'] ?? ''),
            'bucket'            => plainVal($r2Cfg['bucket'] ?? ''),
            'public_url'        => normalizePublicUrl($r2Cfg['public_url'] ?? ''),
        ],
        'vercel' => [
            'token'     => secretStatus($vercelCfg['token'] ?? ''),
            'store_id'  => vercelStoreIdResolved($vercelCfg),
            'store_url' => vercelStoreUrlResolved($vercelCfg),
        ],
        'app' => [
            'default_backend' => in_array((string)($appCfg['default_backend'] ?? ''), explode(',', ALL_BACKENDS), true)
                ? (string)$appCfg['default_backend'] : 'oss',
            'prefix'          => plainVal($appCfg['prefix'] ?? ''),
            'session_timeout' => TIMEOUT,
            'username'        => USERNAME,
            'password_is_hash' => passwordIsHash(),
        ],
        'backend'     => $backend,
        'needs_setup' => configNeedsSetup(),
        'configured'  => configuredBackends(),
    ]);
}

/** ini 值转义：含 ; # 引号等特殊字符时用双引号包起并转义 */
function iniEscapeValue($v) {
    $v = (string)$v;
    if ($v === '') return '';
    // 一律双引号包起：避免 ; # 被当注释、yes/no/on/off/true/false/null 被
    // parse_ini_file 转成布尔/空、$ { } 被当变量插值、首尾空格被吞。
    // 双引号内转义反斜杠、双引号和 $，写后由 writeConfigUpdates 读回逐字节校验。
    return '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $v) . '"';
}

/**
 * 把更新写入 data/config.ini：先备份 config.ini.bak，再逐行替换对应键
 * （保留原注释和未知配置项），写完 chmod 0600。
 * $updates 形如 ['oss' => ['bucket' => 'x'], 'app' => [...]]
 * 返回错误信息字符串，空串 = 成功。
 */
function writeConfigUpdates($updates) {
    global $config;
    $dataDir = oss_ensure_data_protection();
    $target = $dataDir . '/config.ini';
    if (!is_dir($dataDir) || !is_writable($dataDir)) {
        return 'data/ 目录不可写，无法保存配置，请检查目录权限';
    }
    if (is_file($target)) {
        if (!@copy($target, $target . '.bak')) {
            return '备份 config.ini 失败，已取消保存';
        }
        @chmod($target . '.bak', 0600);
        $lines = file($target, FILE_IGNORE_NEW_LINES);
        if ($lines === false) return '读取现有 config.ini 失败';
    } else {
        $lines = ['; OSS/COS 文档管理器配置（由设置界面生成）'];
        foreach ((array)$config as $sec => $kv) {
            if (!is_array($kv)) continue;
            $lines[] = '';
            $lines[] = '[' . $sec . ']';
            foreach ($kv as $k => $v) {
                if (is_array($v)) continue;
                $lines[] = $k . ' = ' . iniEscapeValue((string)$v);
            }
        }
    }
    foreach ($updates as $sec => $kv) {
        foreach ($kv as $key => $val) {
            $newLine = $key . ' = ' . iniEscapeValue((string)$val);
            $curSec = '';
            $found = false;
            $secEnd = -1;
            foreach ($lines as $i => $line) {
                $t = trim($line);
                if (preg_match('/^\[([^\]]+)\]/', $t, $m)) {
                    $curSec = trim($m[1]);
                    if ($curSec === $sec) $secEnd = $i;
                    continue;
                }
                if ($curSec === $sec) {
                    $secEnd = $i;
                    if (preg_match('/^' . preg_quote($key, '/') . '\s*=/', $t)) {
                        if (!$found) {
                            $lines[$i] = $newLine;
                            $found = true;
                        } else {
                            // 同段重复键：parse_ini_file 以最后一行生效，删掉重复行防旧值覆盖
                            $lines[$i] = null;
                        }
                    }
                }
            }
            if (!$found) {
                if ($secEnd >= 0) {
                    array_splice($lines, $secEnd + 1, 0, [$newLine]);
                } else {
                    $lines[] = '';
                    $lines[] = '[' . $sec . ']';
                    $lines[] = $newLine;
                }
            }
        }
    }
    $lines = array_values(array_filter($lines, function ($l) { return $l !== null; }));
    $tmp = $target . '.tmp';
    if (@file_put_contents($tmp, implode("\n", $lines) . "\n", LOCK_EX) === false) {
        return '写入 config.ini 失败，请检查 data/ 目录权限';
    }
    @chmod($tmp, 0600);
    // 写后读回逐字节校验：parse_ini_file 解析结果必须与待写值一致，
    // 不一致（如特殊字符被截断/转换）则放弃保存、保留原配置，绝不写坏密钥
    $check = @parse_ini_file($tmp, true);
    if (!is_array($check)) {
        @unlink($tmp);
        return '保存已取消：新配置解析失败，原配置未改动';
    }
    foreach ($updates as $sec => $kv) {
        foreach ($kv as $key => $val) {
            $got = $check[$sec][$key] ?? null;
            if (!is_string($got) || $got !== (string)$val) {
                @unlink($tmp);
                return '保存已取消：配置值含特殊字符、写入后无法原样读回（' . $sec . '.' . $key . '），原配置未改动';
            }
        }
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return '保存 config.ini 失败（重命名临时文件失败）';
    }
    @chmod($target, 0600);
    return '';
}

/** 校验单个配置字段格式，返回错误信息（空串 = 正常）；$v 为空视为未填不校验 */
function validateSettingField($label, $v, $pattern, $hint) {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (preg_match('/[\x00-\x1F\x7F\s]/', $v)) return "{$label} 不能包含空格或控制字符";
    if ($pattern !== '' && !preg_match($pattern, $v)) return "{$label} 格式不对（{$hint}）";
    return '';
}

/** 提交的密钥字段是否为掩码/自动填充的登录密码（是则视为留空不修改） */
function isMaskedSecretInput($v) {
    $v = trim((string)$v);
    if ($v === '') return true;
    if (preg_match('/^[\x{2022}\x{25CF}*\x{00B7}.\x{2026}]+$/u', $v)) return true; // 圆点/星号掩码
    if (strpos($v, '已设置') === 0 || strpos($v, '未设置') === 0) return true;
    if (strpos($v, '留空不修改') !== false || strpos($v, '留空表示不修改') !== false) return true;
    // 浏览器把登录密码自动填进密钥框：与登录密码一致（明文或哈希校验）即忽略
    if (!passwordIsPlaceholder()) {
        if (passwordIsHash()) {
            if (password_verify($v, PASSWORD)) return true;
        } elseif (hash_equals(PASSWORD, $v)) {
            return true;
        }
    }
    return false;
}

/**
 * 从 POST 收集设置并与现有配置合并。
 * 密钥/ID 字段留空 = 保持原值；bucket/endpoint/region 留空 = 清空。
 * 返回 [合并后的 oss/cos/app 数组, 错误信息]
 */
function collectSettingsFromPost($onlyBackend = null) {
    global $ossCfg, $cosCfg, $r2Cfg, $vercelCfg;
    $get = function ($k) { return trim((string)($_POST[$k] ?? '')); };
    $keepSecret = function ($submitted, $old) {
        // 掩码/圆点/placeholder 文案一律视为留空；浏览器自动填充的登录密码
        // 也不是密钥（截图中 Secret 框出现圆点即自动填充），同样忽略，
        // 防止测试/保存时把登录密码当密钥覆盖真实密钥导致签名不匹配。
        if ($submitted === '' || isMaskedSecretInput($submitted)) {
            return trim((string)$old);
        }
        return $submitted;
    };
    $normUrl = function ($v) {
        $v = rtrim(trim($v), '/');
        if ($v !== '' && !preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
        return $v;
    };
    $endpoint = $get('oss_endpoint');
    $endpoint = preg_replace('#^https?://#i', '', $endpoint);
    $endpoint = rtrim($endpoint, '/');
    $oss = [
        'access_key_id'     => $keepSecret($get('oss_access_key_id'), $ossCfg['access_key_id'] ?? ''),
        'access_key_secret' => $keepSecret($get('oss_access_key_secret'), $ossCfg['access_key_secret'] ?? ''),
        'bucket'            => $get('oss_bucket'),
        'endpoint'          => $endpoint,
    ];
    $cos = [
        'secret_id'  => $keepSecret($get('cos_secret_id'), $cosCfg['secret_id'] ?? ''),
        'secret_key' => $keepSecret($get('cos_secret_key'), $cosCfg['secret_key'] ?? ''),
        'bucket'     => $get('cos_bucket'),
        'region'     => $get('cos_region'),
    ];
    $r2 = [
        'account_id'        => $get('r2_account_id'),
        'access_key_id'     => $keepSecret($get('r2_access_key_id'), $r2Cfg['access_key_id'] ?? ''),
        'secret_access_key' => $keepSecret($get('r2_secret_access_key'), $r2Cfg['secret_access_key'] ?? ''),
        'bucket'            => $get('r2_bucket'),
        'public_url'        => $normUrl($get('r2_public_url')),
    ];
    // Vercel：界面填 store_id（短ID）；兼容旧前端/旧配置的 store_url（提取子域名首段）
    $storeId = $get('vercel_store_id');
    if ($storeId === '' && $get('vercel_store_url') !== '') {
        $storeId = vercelStoreIdFromUrl($get('vercel_store_url'));
    } elseif (strpos($storeId, '.') !== false || strpos($storeId, '/') !== false) {
        $storeId = vercelStoreIdFromUrl($storeId);
    }
    $vercel = [
        'token'     => $keepSecret($get('vercel_token'), $vercelCfg['token'] ?? ''),
        'store_id'  => $storeId,
        // 保存时同步 store_url，与 store_id 保持一致（store_id 为空则清空）
        'store_url' => $storeId !== '' ? 'https://' . $storeId . '.public.blob.vercel-storage.com' : '',
    ];
    $defaultBackend = $get('default_backend');
    if (!in_array($defaultBackend, explode(',', ALL_BACKENDS), true)) $defaultBackend = 'oss';
    $prefix = ltrim($get('prefix'), '/');
    if ($prefix !== '' && substr($prefix, -1) !== '/') $prefix .= '/';
    $timeout = intval($_POST['session_timeout'] ?? TIMEOUT);
    if ($timeout < 60) $timeout = 60;
    if ($timeout > 604800) $timeout = 604800;
    $app = [
        'default_backend' => $defaultBackend,
        'prefix'          => $prefix,
        'session_timeout' => $timeout,
    ];
    // [所属后端, 标签, 值, 正则, 提示]
    $checks = [
        ['oss', '阿里云 AccessKey ID', $oss['access_key_id'], '/^[A-Za-z0-9_\-]+$/', '字母数字'],
        ['oss', '阿里云 Bucket', $oss['bucket'], '/^[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]$/', '小写字母/数字/连字符，3-63 位'],
        ['oss', '阿里云 Endpoint', $oss['endpoint'], '/^[A-Za-z0-9.\-]+(:\d+)?$/', '如 oss-cn-guangzhou.aliyuncs.com'],
        ['cos', '腾讯云 SecretId', $cos['secret_id'], '/^[A-Za-z0-9_\-]+$/', '字母数字'],
        ['cos', '腾讯云 Bucket', $cos['bucket'], '/^[a-z0-9][a-z0-9\-]*-\d+$/', '格式 bucket-appid，如 mybucket-1250000000'],
        ['cos', '腾讯云 Region', $cos['region'], '/^[a-z]{2}-[a-z]+(-\d+)?$/', '如 ap-guangzhou'],
        ['r2', 'R2 Account ID', $r2['account_id'], '/^[A-Za-z0-9]+$/', 'Cloudflare 账号 ID（十六进制串）'],
        ['r2', 'R2 Access Key ID', $r2['access_key_id'], '/^[A-Za-z0-9_\-]+$/', '字母数字'],
        ['r2', 'R2 Bucket', $r2['bucket'], '/^[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]$/', '小写字母/数字/连字符，3-63 位'],
        ['r2', 'R2 公开域名', $r2['public_url'], '#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[^\s]*)?$#', '如 https://pub-xxxx.r2.dev'],
        ['vercel', 'Vercel Store ID', $vercel['store_id'], '/^[A-Za-z0-9][A-Za-z0-9\-]*$/', '字母/数字/连字符，如 abcd123'],
        ['app', '目录限制 prefix', $prefix, '', ''],
    ];
    foreach ($checks as $c) {
        // 测试连接时只校验被测后端 + 通用项，其他后端填错不挡测试
        if ($onlyBackend !== null && $c[0] !== $onlyBackend && $c[0] !== 'app') continue;
        $err = validateSettingField($c[1], $c[2], $c[3], $c[4]);
        if ($err !== '') return [null, $err];
    }
    if (strpos($prefix, '..') !== false || strpos($prefix, '\\') !== false) {
        return [null, '目录限制 prefix 不能包含 .. 或反斜杠'];
    }
    foreach ([$oss['access_key_secret'], $cos['secret_key'],
              $r2['secret_access_key'], $vercel['token']] as $v) {
        if (preg_match('/[\x00-\x1F\x7F\s]/', $v)) return [null, '密钥/Token 不能包含空格或控制字符'];
    }
    return [['oss' => $oss, 'cos' => $cos, 'r2' => $r2, 'vercel' => $vercel, 'app' => $app], ''];
}

/** 合并后指定后端是否完整（用提交值判断，不依赖全局常量） */
function mergedBackendComplete($b, $merged) {
    $needs = [
        'oss'    => ['access_key_id', 'access_key_secret', 'bucket', 'endpoint'],
        'cos'    => ['secret_id', 'secret_key', 'bucket', 'region'],
        'r2'     => ['account_id', 'access_key_id', 'secret_access_key', 'bucket'],
        'vercel' => ['token'],
    ];
    $need = $needs[$b] ?? $needs['oss'];
    foreach ($need as $k) {
        if (isPlaceholderVal($merged[$b][$k] ?? '')) return false;
    }
    return true;
}

/** 保存设置到 data/config.ini */
function doSaveSettings() {
    checkLogin();
    list($merged, $err) = collectSettingsFromPost();
    if ($err !== '') sendJson(400, $err);
    $def = $merged['app']['default_backend'];
    if (!mergedBackendComplete($def, $merged)) {
        // 默认后端没配好但有其他平台配好了：自动切过去，省得用户再改下拉
        $alt = null;
        foreach (explode(',', ALL_BACKENDS) as $b) {
            if (mergedBackendComplete($b, $merged)) { $alt = $b; break; }
        }
        if ($alt === null) {
            sendJson(400, '默认后端（' . backendLabel($def) . '）信息不完整，请填全任意一个平台的密钥、Bucket 等字段后再保存');
        }
        $def = $alt;
        $merged['app']['default_backend'] = $def;
    }
    $err = writeConfigUpdates($merged);
    if ($err !== '') sendJson(500, $err);
    oss_start_session(); // checkLogin 已释放锁，写 session 前重开
    $_SESSION['backend'] = $def;
    sendJson(200, '设置已保存', [
        'backend' => $def,
        'configured' => array_combine(explode(',', ALL_BACKENDS),
            array_map(function ($b) use ($merged) { return mergedBackendComplete($b, $merged); },
                explode(',', ALL_BACKENDS))),
    ]);
}

/** 测试连接：用提交的（密钥留空则用已保存的）配置发一次列目录请求，不保存 */
function doTestConnection() {
    checkLogin();
    $b = (string)($_POST['backend'] ?? '');
    if (!in_array($b, explode(',', ALL_BACKENDS), true)) sendJson(400, '不支持的存储后端');
    list($merged, $err) = collectSettingsFromPost($b);
    if ($err !== '') sendJson(400, $err);
    if (!mergedBackendComplete($b, $merged)) {
        sendJson(400, '信息不完整，请填全密钥、Bucket 等字段后再测试');
    }
    $res = storageRequest('GET', '', null, ['max-keys' => 1], [], null, $merged[$b], $b);
    $code = intval($res['code']);
    if ($code === 200) {
        sendJson(200, '连接成功，密钥可用');
    }
    $detail = '';
    $xml = @simplexml_load_string((string)$res['body']);
    if ($xml !== false && isset($xml->Code)) {
        $detail = (string)$xml->Code;
        if (isset($xml->Message)) $detail .= '：' . (string)$xml->Message;
    } elseif (($j = json_decode((string)$res['body'], true)) && is_array($j)) {
        $detail = (string)($j['error']['message'] ?? $j['message'] ?? $j['error'] ?? '');
        if (is_array($detail)) $detail = '';
    }
    if ($detail === '' && $code === 0) {
        $detail = '无法连接存储服务（网络或 TLS 错误）';
    }
    error_log("测试连接失败 backend={$b} HTTP {$code}: " . substr((string)$res['body'], 0, 500));
    sendJson(502, '连接失败（HTTP ' . $code . '）' . ($detail !== '' ? '，' . $detail : '，请检查密钥/Bucket/地域'));
}

/** 修改登录密码（可同时改账号）：校验当前密码，存 password_hash 哈希；保持当前会话并轮换 CSRF */
function doChangePassword() {
    checkLogin();
    $cur = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $newUsername = trim((string)($_POST['new_username'] ?? ''));
    $ok = passwordIsHash() ? password_verify($cur, PASSWORD) : hash_equals(PASSWORD, $cur);
    if (!$ok) sendJson(401, '当前密码不正确');
    $updates = [];
    if ($newUsername !== '' && $newUsername !== USERNAME) {
        $err = validateUsername($newUsername);
        if ($err !== '') sendJson(400, $err);
        $updates['username'] = $newUsername;
    }
    if ($new !== '' || $confirm !== '') {
        if (strlen($new) < 8) sendJson(400, '新密码至少 8 位');
        if ($new !== $confirm) sendJson(400, '两次输入的新密码不一致');
        if ($new === 'your_login_password' || $new === 'admin123') {
            sendJson(400, '新密码不能使用占位符/默认密码');
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        if ($hash === false) sendJson(500, '生成密码哈希失败');
        $updates['password'] = $hash;
    }
    if (!$updates) sendJson(400, '没有要修改的内容：请填写新账号或新密码');
    $err = writeConfigUpdates(['app' => $updates]);
    if ($err !== '') sendJson(500, $err);
    $username = $updates['username'] ?? USERNAME;
    oss_start_session(); // checkLogin 已释放锁，换 session id 前重开
    session_regenerate_id(true);
    $_SESSION['oss_ok'] = true;
    $_SESSION['oss_user'] = $username;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['oss_time'] = time();
    $msg = isset($updates['password'])
        ? (isset($updates['username']) ? '账号和密码已修改（密码已存为哈希），当前会话保持登录'
                                       : '密码已修改（已存为哈希），当前会话保持登录')
        : '账号已修改，当前会话保持登录';
    sendJson(200, $msg, ['csrf' => $_SESSION['csrf_token'], 'username' => $username]);
}

// ========== 配置校验 / Key 规范化 ==========

/** 校验指定后端配置是否完整且非占位符，返回错误信息（空串 = 正常） */
function validateBackendConfig($b) {
    global $ossCfg, $cosCfg, $r2Cfg, $vercelCfg;
    $cfgs = ['oss' => $ossCfg, 'cos' => $cosCfg, 'r2' => $r2Cfg, 'vercel' => $vercelCfg];
    $needs = [
        'oss' => ['access_key_id' => 'AccessKey ID', 'access_key_secret' => 'AccessKey Secret',
                  'endpoint' => 'Endpoint', 'bucket' => 'Bucket'],
        'cos' => ['secret_id' => 'SecretId', 'secret_key' => 'SecretKey',
                  'bucket' => '存储桶', 'region' => '地域'],
        'r2' => ['account_id' => 'Account ID', 'access_key_id' => 'Access Key ID',
                 'secret_access_key' => 'Secret Access Key', 'bucket' => 'Bucket'],
        'vercel' => ['token' => 'BLOB_READ_WRITE_TOKEN'],
    ];
    $cfg = $cfgs[$b] ?? [];
    foreach (($needs[$b] ?? $needs['oss']) as $k => $label) {
        if (isPlaceholderVal($cfg[$k] ?? '')) {
            return backendLabel($b) . " 配置不完整：请在「⚙ 设置」里填写" . backendLabel($b) . " 的{$label}（{$k}）";
        }
    }
    return '';
}

/**
 * 规范化 Object Key：去前导斜杠、拒绝控制字符/换行（防请求头注入）、
 * 应用 prefix 限制（未带前缀时自动补上）。非法时直接返回 400。
 */
function normalizeKey($key) {
    $key = (string)$key;
    if (preg_match('/[\x00-\x1F\x7F]/', $key)) {
        sendJson(400, '文件名包含非法控制字符');
    }
    $key = ltrim(trim($key), '/');
    if ($key === '') sendJson(400, '请指定文件名');
    if (KEY_PREFIX !== '' && strpos($key, KEY_PREFIX) !== 0) {
        $key = KEY_PREFIX . $key;
    }
    return $key;
}

/** 上游错误统一处理：映射状态码，detail 默认不透传（debug=1 才返回） */
function upstreamFail($verb, $res) {
    $code = intval($res['code']);
    error_log("上游{$verb}失败 HTTP {$code}: " . substr((string)$res['body'], 0, 500));
    if ($code === 0) {
        $http = 502; $msg = "{$verb}失败：无法连接存储服务（网络或 TLS 错误）";
    } elseif ($code === 403) {
        $http = 403; $msg = "{$verb}失败：无权限（检查密钥权限/桶策略）";
    } elseif ($code === 404) {
        $http = 404; $msg = "{$verb}失败：文件不存在";
    } elseif ($code === 409) {
        $http = 409; $msg = "{$verb}失败：冲突（文件状态已变化）";
    } else {
        $http = 502; $msg = "{$verb}失败：存储服务返回 HTTP {$code}";
    }
    $data = DEBUG_MODE ? ['detail' => (string)$res['body']] : null;
    sendJson($http, $msg, $data);
}

/** 按扩展名推断 Content-Type */
function contentTypeFor($key) {
    $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
    $map = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
        'bmp' => 'image/bmp', 'avif' => 'image/avif',
        'pdf' => 'application/pdf', 'md' => 'text/markdown; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8',
    ];
    if (isset($map[$ext])) return $map[$ext];
    return isTextKey($key) ? 'text/plain; charset=utf-8' : 'application/octet-stream';
}

function isTextKey($key) {
    $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
    if ($ext === '') return true; // 无扩展名按文本尝试
    return in_array($ext, explode(',', TEXT_EXTS), true);
}

/** HEAD 探测对象是否存在，返回 [exists, etag, size] */
function headObject($key) {
    $res = storageRequest('HEAD', $key);
    if (intval($res['code']) === 200) {
        $etag = trim((string)($res['headers']['etag'] ?? ''), '"');
        $size = intval($res['headers']['content-length'] ?? 0);
        return [true, $etag, $size];
    }
    return [false, '', 0];
}

// ========== 文件操作 ==========

/** 读取文件内容（仅文本类，带 ETag 供保存并发检查） */
function doRead() {
    checkLogin();
    $key = normalizeKey($_GET['file'] ?? '');
    if (!isTextKey($key)) {
        sendJson(400, '该文件不是文本类型，无法在线编辑，可使用下载功能');
    }
    list($exists, $etag, $size) = headObject($key);
    if ($exists && $size > MAX_TEXT_BYTES) {
        sendJson(413, '文件过大（' . round($size / 1048576, 1) . ' MB），在线编辑上限 5 MB，请下载后处理');
    }
    $res = storageRequest('GET', $key);
    if (intval($res['code']) === 200) {
        $body = (string)$res['body'];
        if (strlen($body) > MAX_TEXT_BYTES) {
            sendJson(413, '文件过大，在线编辑上限 5 MB，请下载后处理');
        }
        if (strpos($body, "\0") !== false) {
            sendJson(400, '文件内容疑似二进制，无法在线编辑，可使用下载功能');
        }
        $etag = trim((string)($res['headers']['etag'] ?? $etag), '"');
        sendJson(200, '读取成功', ['content' => $body, 'file' => $key, 'etag' => $etag]);
    }
    upstreamFail('读取', $res);
}

/**
 * 保存/创建文件。
 * 并发/覆盖保护：带 etag 时与当前对象比对（软检查），不一致返回 409；
 * expect_new=1 且目标已存在时返回 409；前端确认后带 force=1 覆盖。
 */
function doSave() {
    checkLogin();
    $key = normalizeKey($_POST['file'] ?? '');
    $content = (string)($_POST['content'] ?? '');
    $force = !empty($_POST['force']);
    $clientEtag = trim((string)($_POST['etag'] ?? ''), '"');
    $expectNew = !empty($_POST['expect_new']);

    list($exists, $curEtag) = headObject($key);
    if ($exists && !$force) {
        if ($expectNew) {
            sendJson(409, "文件「{$key}」已存在，保存将覆盖原内容", ['conflict' => 'exists', 'file' => $key]);
        }
        if ($clientEtag !== '' && $curEtag !== '' && $clientEtag !== $curEtag) {
            sendJson(409, '文件已被其他人/其他窗口修改，继续保存将覆盖最新内容', ['conflict' => 'etag', 'file' => $key]);
        }
    }

    $res = storageRequest('PUT', $key, $content, [], [], contentTypeFor($key));
    if (in_array(intval($res['code']), [200, 201], true)) {
        $newEtag = trim((string)($res['headers']['etag'] ?? ''), '"');
        sendJson(200, '保存成功', ['file' => $key, 'etag' => $newEtag]);
    }
    upstreamFail('保存', $res);
}

/** 删除文件 */
function doDelete() {
    checkLogin();
    $key = normalizeKey($_POST['file'] ?? '');
    $res = storageRequest('DELETE', $key);
    if (in_array(intval($res['code']), [200, 204], true)) {
        sendJson(200, '删除成功', ['file' => $key]);
    }
    upstreamFail('删除', $res);
}

/**
 * 文件夹路径校验与规范化：拒绝空路径（防误删根目录）、. / .. 段、
 * 空段（//）、反斜杠与控制字符；经 normalizeKey 应用 prefix 限制，
 * 且不允许删除 prefix 本身（允许范围的根）。
 */
function normalizeFolderKey($raw) {
    $raw = trim((string)$raw);
    if (preg_match('/[\x00-\x1F\x7F]/', $raw) || strpos($raw, '\\') !== false) {
        sendJson(400, '文件夹路径包含非法字符');
    }
    $raw = ltrim($raw, '/');
    $trimmed = rtrim($raw, '/');
    if ($trimmed === '' || $trimmed === '.') {
        sendJson(400, '不能删除根目录，请指定要删除的文件夹');
    }
    foreach (explode('/', $trimmed) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') {
            sendJson(400, '文件夹路径不合法');
        }
    }
    $key = normalizeKey($trimmed . '/');
    if (KEY_PREFIX !== '' && $key === KEY_PREFIX) {
        sendJson(400, '不能删除配置的根目录（prefix 本身）');
    }
    return $key;
}

/**
 * 递归删除文件夹：分页列出前缀下全部对象（含 name/ 占位与 .keep），
 * 逐个删除。四后端共用 storageRequest 的 list/delete，分页方式与 doList 一致
 * （R2/Vercel continuation token/cursor，OSS/COS marker）。
 * 返回 ['deleted'=>数量, 'failed'=>[key...]]；对象过多时返回 ['error'=>提示] 且不删任何东西。
 */
function deleteFolderRecursive($folderKey) {
    $keys = [];
    $marker = '';
    while (true) {
        $params = ['prefix' => $folderKey, 'max-keys' => 1000];
        if ($marker !== '') $params['marker'] = $marker;
        $res = storageRequest('GET', '', null, $params);
        if (intval($res['code']) !== 200) {
            error_log('删除文件夹列目录失败 HTTP ' . intval($res['code']) . ': ' . substr((string)$res['body'], 0, 500));
            return ['error' => '列出文件夹内容失败（HTTP ' . intval($res['code']) . '），未删除任何文件'];
        }
        $xml = @simplexml_load_string((string)$res['body']);
        if ($xml === false) {
            return ['error' => '解析存储服务返回失败，未删除任何文件'];
        }
        $lastKey = '';
        if (isset($xml->Contents)) {
            foreach ($xml->Contents as $c) {
                $k = (string)$c->Key;
                $lastKey = $k;
                // 安全兜底：只删目标前缀内的对象
                if (strpos($k, $folderKey) === 0) $keys[] = $k;
            }
        }
        if (count($keys) > 50000) {
            return ['error' => '文件夹内对象超过 50000 个，数量过大，请分批删除子文件夹'];
        }
        $isTrunc = isset($xml->IsTruncated)
            && strtolower((string)$xml->IsTruncated) === 'true';
        if (!$isTrunc) break;
        $next = isset($xml->NextContinuationToken) ? (string)$xml->NextContinuationToken : '';
        $marker = $next !== '' ? $next : $lastKey;
        if ($marker === '') break;
    }
    // 占位对象（name/ 本身）最后删，避免中途失败时文件夹先消失不好重试
    usort($keys, function ($a, $b) {
        return (substr($a, -1) === '/' ? 1 : 0) <=> (substr($b, -1) === '/' ? 1 : 0);
    });
    $deleted = 0; $failed = [];
    foreach ($keys as $k) {
        $res = storageRequest('DELETE', $k);
        if (in_array(intval($res['code']), [200, 204, 404], true)) $deleted++;
        else $failed[] = $k;
    }
    return ['deleted' => $deleted, 'failed' => $failed, 'total' => count($keys)];
}

/** 删除文件夹（递归删除前缀下全部对象） */
function doDeleteFolder() {
    checkLogin();
    global $backend;
    $err = validateBackendConfig($backend);
    if ($err !== '') sendJson(500, $err);
    $folder = normalizeFolderKey($_POST['folder'] ?? '');
    $r = deleteFolderRecursive($folder);
    if (isset($r['error'])) sendJson(502, $r['error']);
    if (count($r['failed']) > 0) {
        sendJson(200, '文件夹「' . $folder . '」部分删除：成功 ' . $r['deleted']
            . ' 个对象，失败 ' . count($r['failed']) . ' 个，可重试',
            ['folder' => $folder, 'deleted_count' => $r['deleted'], 'failed' => $r['failed']]);
    }
    sendJson(200, '已删除文件夹「' . $folder . '」，共 ' . $r['deleted'] . ' 个对象',
        ['folder' => $folder, 'deleted_count' => $r['deleted'], 'failed' => []]);
}

/** 批量删除（files 为 JSON 数组；以 / 结尾的条目按文件夹递归删除） */
function doBatchDelete() {
    checkLogin();
    $files = json_decode((string)($_POST['files'] ?? ''), true);
    if (!is_array($files) || count($files) === 0) sendJson(400, '请选择要删除的文件');
    if (count($files) > 200) sendJson(400, '单次批量删除最多 200 项');
    $ok = []; $fail = []; $deletedCount = 0;
    foreach ($files as $f) {
        $f = (string)$f;
        if (substr($f, -1) === '/') {
            $folder = normalizeFolderKey($f);
            $r = deleteFolderRecursive($folder);
            if (isset($r['error'])) { $fail[] = $folder; continue; }
            $deletedCount += $r['deleted'];
            if (count($r['failed']) === 0) $ok[] = $folder;
            else { $fail[] = $folder; }
            continue;
        }
        $key = normalizeKey($f);
        $res = storageRequest('DELETE', $key);
        if (in_array(intval($res['code']), [200, 204], true)) { $ok[] = $key; $deletedCount++; }
        else $fail[] = $key;
    }
    sendJson(200, '批量删除完成：成功 ' . count($ok) . ' 项（共 ' . $deletedCount
        . ' 个对象），失败 ' . count($fail) . ' 项',
        ['deleted' => $ok, 'failed' => $fail, 'deleted_count' => $deletedCount]);
}

/** 重命名文件（CopyObject + Delete；目标已存在需 force 确认；回滚按当前后端） */
function doRename() {
    checkLogin();
    $old = normalizeKey($_POST['old'] ?? '');
    $new = normalizeKey($_POST['new'] ?? '');
    if ($old === $new) sendJson(400, '新文件名与旧文件名相同');
    $force = !empty($_POST['force']);

    list($targetExists) = headObject($new);
    if ($targetExists && !$force) {
        sendJson(409, "目标文件「{$new}」已存在，重命名将覆盖它", ['conflict' => 'exists', 'file' => $new]);
    }

    global $backend, $cosCfg, $r2Cfg;
    if ($backend === 'cos') {
        $srcHost = trim((string)$cosCfg['bucket']) . '.cos.' . trim((string)$cosCfg['region']) . '.myqcloud.com';
        $copySource = $srcHost . '/' . cosUriEncodeKey($old);
        $res = storageRequest('PUT', $new, null, [], ['x-cos-copy-source' => $copySource]);
    } elseif ($backend === 'r2') {
        $copySource = '/' . trim((string)$r2Cfg['bucket']) . '/' . ossEncodeKey($old);
        $res = storageRequest('PUT', $new, null, [], ['x-amz-copy-source' => $copySource]);
    } elseif ($backend === 'vercel') {
        // vercelRequest 内部：copy API，失败自动下载内容再 put 兜底
        $res = storageRequest('PUT', $new, null, [], ['x-vercel-copy-from' => $old]);
    } else {
        $copySource = '/' . BUCKET . '/' . ossEncodeKey($old);
        $res = storageRequest('PUT', $new, null, [], ['x-oss-copy-source' => $copySource]);
    }
    if (!in_array(intval($res['code']), [200, 201], true)) {
        upstreamFail('重命名(复制)', $res);
    }

    $res2 = storageRequest('DELETE', $old);
    if (!in_array(intval($res2['code']), [200, 204], true)) {
        storageRequest('DELETE', $new); // 回滚：按当前后端删除已复制的新文件
        upstreamFail('重命名(删除原文件，已回滚)', $res2);
    }

    sendJson(200, '重命名成功', ['old' => $old, 'new' => $new]);
}

/** 上传文件（multipart，字段 file；可选 key 指定对象名，默认用原文件名） */
function doUpload() {
    checkLogin();
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'] ?? '')) {
        sendJson(400, '请选择要上传的文件');
    }
    if (intval($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sendJson(400, '上传失败（错误码 ' . intval($_FILES['file']['error']) . '，可能是文件超过服务器限制）');
    }
    $name = (string)($_POST['key'] ?? '');
    if (trim($name) === '') $name = basename((string)$_FILES['file']['name']);
    // 文件夹上传的相对路径：拒绝 .. / . 路径段，防止越目录写
    foreach (explode('/', str_replace('\\', '/', $name)) as $seg) {
        if ($seg === '..' || $seg === '.') sendJson(400, '上传路径不合法');
    }
    $key = normalizeKey($name);
    $force = !empty($_POST['force']);
    list($exists) = headObject($key);
    if ($exists && !$force) {
        sendJson(409, "文件「{$key}」已存在，上传将覆盖它", ['conflict' => 'exists', 'file' => $key]);
    }
    $body = file_get_contents($_FILES['file']['tmp_name']);
    if ($body === false) sendJson(500, '读取上传文件失败');
    $res = storageRequest('PUT', $key, $body, [], [], contentTypeFor($key));
    if (in_array(intval($res['code']), [200, 201], true)) {
        sendJson(200, '上传成功', ['file' => $key, 'size' => strlen($body)]);
    }
    upstreamFail('上传', $res);
}

/** 下载文件（经服务器中转，私有桶也能下；大文件请用临时签名直链） */
function doDownload() {
    checkLogin();
    $key = normalizeKey($_GET['file'] ?? '');
    $res = storageRequest('GET', $key);
    if (intval($res['code']) !== 200) {
        upstreamFail('下载', $res);
    }
    $GLOBALS['oss_binary_response'] = true;
    while (ob_get_level() > 0) { ob_end_clean(); }
    $base = basename($key);
    header('Content-Type: ' . contentTypeFor($key));
    header('Content-Length: ' . strlen((string)$res['body']));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $base)
        . '"; filename*=UTF-8\'\'' . rawurlencode($base));
    echo $res['body'];
    exit;
}

/** 图片预览（经服务器中转 inline 输出，四后端/私有桶都可用；仅图片扩展名） */
function doPreview() {
    checkLogin();
    $key = normalizeKey($_GET['file'] ?? '');
    $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','gif','webp','svg','bmp','ico','avif'], true)) {
        sendJson(400, '该文件不是可预览的图片类型');
    }
    $res = storageRequest('GET', $key);
    if (intval($res['code']) !== 200) {
        upstreamFail('预览', $res);
    }
    $GLOBALS['oss_binary_response'] = true;
    while (ob_get_level() > 0) { ob_end_clean(); }
    $base = basename($key);
    header('Content-Type: ' . contentTypeFor($key));
    header('Content-Length: ' . strlen((string)$res['body']));
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $base)
        . '"; filename*=UTF-8\'\'' . rawurlencode($base));
    header('Cache-Control: private, max-age=300');
    // SVG 可能含脚本：沙箱化，禁止在本站源下执行
    if ($ext === 'svg') header("Content-Security-Policy: sandbox");
    echo $res['body'];
    exit;
}

/** 生成临时签名直链（私有桶可用，默认 60 分钟，最长 7 天） */
function doSignUrl() {
    checkLogin();
    $key = normalizeKey($_POST['file'] ?? '');
    $minutes = intval($_POST['minutes'] ?? 60);
    if ($minutes < 1) $minutes = 1;
    if ($minutes > 10080) $minutes = 10080;
    $expires = time() + $minutes * 60;

    global $backend, $cosCfg, $r2Cfg, $vercelCfg;
    if ($backend === 'vercel') {
        // Vercel Blob 无过期签名直链：返回 Blob 直链并明确提示
        $blob = vercelFindBlob($key, $vercelCfg);
        if ($blob === null) sendJson(404, '文件不存在，无法生成直链');
        sendJson(200, 'Vercel Blob 不支持过期签名直链，已返回 Blob 直链（长期有效）',
            ['url' => (string)($blob['url'] ?? ''), 'expires' => 0, 'minutes' => 0,
             'note' => 'vercel_no_expiry']);
    } elseif ($backend === 'r2') {
        $url = r2PresignedUrl($key, $minutes * 60, $r2Cfg);
    } elseif ($backend === 'cos') {
        $secretId = trim((string)$cosCfg['secret_id']);
        $secretKey = trim((string)$cosCfg['secret_key']);
        $host = trim((string)$cosCfg['bucket']) . '.cos.' . trim((string)$cosCfg['region']) . '.myqcloud.com';
        $signTime = time() . ';' . $expires;
        $httpString = "get\n/" . $key . "\n\nhost=" . cosUriEncode($host) . "\n";
        $stringToSign = "sha1\n" . $signTime . "\n" . sha1($httpString) . "\n";
        $signKey = hash_hmac('sha1', $signTime, $secretKey);
        $signature = hash_hmac('sha1', $stringToSign, $signKey);
        $url = 'https://' . $host . '/' . cosUriEncodeKey($key)
            . '?q-sign-algorithm=sha1&q-ak=' . rawurlencode($secretId)
            . '&q-sign-time=' . $signTime . '&q-key-time=' . $signTime
            . '&q-header-list=host&q-url-param-list=&q-signature=' . $signature;
    } else {
        $stringToSign = "GET\n\n\n" . $expires . "\n/" . BUCKET . "/" . $key;
        $sig = base64_encode(hash_hmac('sha1', $stringToSign, AK_SECRET, true));
        $url = 'https://' . BUCKET . '.' . ENDPOINT . '/' . ossEncodeKey($key)
            . '?Expires=' . $expires
            . '&OSSAccessKeyId=' . rawurlencode(AK_ID)
            . '&Signature=' . rawurlencode($sig);
    }
    sendJson(200, '已生成临时直链', ['url' => $url, 'expires' => $expires, 'minutes' => $minutes]);
}

/** 新建文件夹：对象存储无真实文件夹，创建「路径/」占位对象（Vercel 拒绝时用 .keep 兜底） */
function doCreateFolder() {
    checkLogin();
    $name = trim((string)($_POST['name'] ?? ''));
    $parent = trim((string)($_POST['parent'] ?? ''));
    if ($name === '' || strpos($name, '/') !== false || strpos($name, '\\') !== false
        || $name === '.' || $name === '..'
        || preg_match('/[\x00-\x1F\x7F]/', $name)) {
        sendJson(400, '文件夹名不合法：不能为空，不能包含 /、\\ 或控制字符');
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $parent)) {
        sendJson(400, '父目录路径包含非法控制字符');
    }
    $parent = ltrim($parent, '/');
    if ($parent !== '' && substr($parent, -1) !== '/') $parent .= '/';
    if (strpos($parent, '//') !== false || strpos($parent, '../') !== false) {
        sendJson(400, '父目录路径不合法');
    }
    // normalizeKey 应用 prefix 限制并规范化（尾部斜杠保留）
    $key = normalizeKey($parent . $name . '/');

    // 已存在检查：占位对象本身，或该前缀下已有任何对象
    list($exists) = headObject($key);
    if ($exists) {
        sendJson(409, "文件夹「{$name}」已存在", ['conflict' => 'exists', 'folder' => $key]);
    }
    $res = storageRequest('GET', '', null, ['prefix' => $key, 'max-keys' => 1]);
    if (intval($res['code']) === 200) {
        $xml = @simplexml_load_string((string)$res['body']);
        if ($xml !== false && isset($xml->Contents)) {
            sendJson(409, "文件夹「{$name}」已存在", ['conflict' => 'exists', 'folder' => $key]);
        }
    }

    $res = storageRequest('PUT', $key, '', [], [], 'application/x-directory');
    if (intval($res['code']) !== 200) {
        // Vercel Blob 可能拒绝以 / 结尾的 pathname，退而用 .keep 占位
        global $backend;
        if ($backend === 'vercel') {
            $res = storageRequest('PUT', $key . '.keep', '', [], [], 'application/octet-stream');
        }
    }
    if (in_array(intval($res['code']), [200, 201], true)) {
        sendJson(200, '文件夹创建成功', ['folder' => $key]);
    }
    upstreamFail('新建文件夹', $res);
}

/** 列出文件（循环分页拉全部，上限 LIST_MAX 并明确提示截断） */
function doList() {
    checkLogin();
    global $backend, $cosCfg, $configWarnings;
    $err = validateBackendConfig($backend);
    if ($err !== '') sendJson(500, $err);

    $prefix = KEY_PREFIX;
    $reqPrefix = trim((string)($_GET['prefix'] ?? ''), '/');
    if ($reqPrefix !== '') {
        $reqPrefix = normalizeKey($reqPrefix);
        $prefix = $reqPrefix;
    }

    $files = [];
    $marker = '';
    $truncated = false;
    $listBaseUrl = '';
    while (true) {
        $params = ['max-keys' => 1000];
        if ($prefix !== '') $params['prefix'] = $prefix;
        if ($marker !== '') $params['marker'] = $marker;
        $res = storageRequest('GET', '', null, $params);
        if (intval($res['code']) !== 200) {
            upstreamFail('列目录', $res);
        }
        $xml = @simplexml_load_string((string)$res['body']);
        if ($xml === false) {
            error_log('列目录返回非 XML: ' . substr((string)$res['body'], 0, 500));
            sendJson(502, '解析存储服务返回失败，详情见 data/error.log');
        }
        if (isset($xml->BaseUrl) && (string)$xml->BaseUrl !== '') {
            $listBaseUrl = (string)$xml->BaseUrl;
        }
        $lastKey = '';
        if (isset($xml->Contents)) {
            foreach ($xml->Contents as $c) {
                $lastKey = (string)$c->Key;
                $files[] = [
                    'name'          => $lastKey,
                    'size'          => (int)$c->Size,
                    'last_modified' => (string)$c->LastModified,
                    'etag'          => trim((string)($c->ETag ?? ''), '"'),
                ];
            }
        }
        $isTrunc = isset($xml->IsTruncated)
            && strtolower((string)$xml->IsTruncated) === 'true';
        if (!$isTrunc) break;
        if (count($files) >= LIST_MAX) { $truncated = true; break; }
        // R2/Vercel 用 continuation token/cursor，OSS/COS 用 lastKey 作 marker
        $next = isset($xml->NextContinuationToken) ? (string)$xml->NextContinuationToken : '';
        $marker = $next !== '' ? $next : $lastKey;
        if ($marker === '') break;
    }

    usort($files, function ($a, $b) { return strcmp($a['name'], $b['name']); });

    global $r2Cfg, $vercelCfg;
    if ($backend === 'cos') {
        $bucket   = trim((string)$cosCfg['bucket']);
        $endpoint = 'cos.' . trim((string)$cosCfg['region']) . '.myqcloud.com';
        $baseUrl  = 'https://' . $bucket . '.' . $endpoint . '/';
    } elseif ($backend === 'r2') {
        $bucket   = trim((string)$r2Cfg['bucket']);
        $endpoint = trim((string)$r2Cfg['account_id']) . '.r2.cloudflarestorage.com';
        $pub = normalizePublicUrl($r2Cfg['public_url'] ?? '');
        // 未填公开域名时直链指向 S3 endpoint（私有桶会 403，可用临时直链）
        $baseUrl  = $pub !== '' ? $pub . '/' : 'https://' . $endpoint . '/' . $bucket . '/';
    } elseif ($backend === 'vercel') {
        $bucket   = 'Vercel Blob';
        $endpoint = 'blob.vercel-storage.com';
        $store = vercelStoreUrlResolved($vercelCfg);
        $baseUrl  = $store !== '' ? $store . '/' : $listBaseUrl;
    } else {
        $bucket   = BUCKET;
        $endpoint = ENDPOINT;
        $baseUrl  = 'https://' . BUCKET . '.' . ENDPOINT . '/';
    }

    sendJson(200, '成功', [
        'files'     => $files,
        'bucket'    => $bucket,
        'endpoint'  => $endpoint,
        'base_url'  => $baseUrl,
        'backend'   => $backend,
        'truncated' => $truncated,
        'warnings'  => $configWarnings,
    ]);
}

// ========== 统一存储请求分发 ==========
function storageRequest($method, $key, $body = null, $params = [], $extraHeaders = [], $contentType = null, $cfgOverride = null, $backendOverride = null) {
    global $backend;
    $b = $backendOverride !== null ? $backendOverride : $backend;
    if ($b === 'cos') {
        return cosRequest($method, $key, $body, $params, $extraHeaders, $contentType, $cfgOverride);
    }
    if ($b === 'r2') {
        return r2Request($method, $key, $body, $params, $extraHeaders, $contentType, $cfgOverride);
    }
    if ($b === 'vercel') {
        return vercelRequest($method, $key, $body, $params, $extraHeaders, $contentType, $cfgOverride);
    }
    return ossRequest($method, $key, $body, $params, $extraHeaders, $contentType, $cfgOverride);
}

/** 解析 cURL 原始响应头为小写键数组 */
function parseHeaders($raw) {
    $headers = [];
    foreach (preg_split('/\r\n|\n/', (string)$raw) as $line) {
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
    }
    return $headers;
}

/** 统一 cURL 执行：TLS 校验开启、不跟随重定向（防签名头外泄） */
function curlExec($url, $method, $headers, $body, $timeout = 60) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $err = curl_error($ch);
    if ($err || $raw === false) {
        return ['code' => 0, 'body' => "cURL Error: $err", 'headers' => []];
    }
    return [
        'code'    => $httpCode,
        'headers' => parseHeaders(substr($raw, 0, $headerSize)),
        'body'    => $method === 'HEAD' ? '' : substr($raw, $headerSize),
    ];
}

// ========== OSS 请求核心（V1 签名） ==========
function ossRequest($method, $key, $body = null, $params = [], $extraHeaders = [], $contentType = null, $cfgOverride = null) {
    $akId = $cfgOverride !== null ? trim((string)$cfgOverride['access_key_id']) : AK_ID;
    $akSecret = $cfgOverride !== null ? trim((string)$cfgOverride['access_key_secret']) : AK_SECRET;
    $bucket = $cfgOverride !== null ? trim((string)$cfgOverride['bucket']) : BUCKET;
    $endpoint = $cfgOverride !== null ? trim((string)$cfgOverride['endpoint']) : ENDPOINT;
    $host = $bucket . '.' . $endpoint;

    ksort($params);
    $qs = http_build_query($params);
    $path = '/' . ltrim(ossEncodeKey($key), '/');
    $url = 'https://' . $host . $path;
    if ($qs !== '') $url .= '?' . $qs;

    if ($contentType === null) {
        $contentType = ($body !== null) ? 'text/plain; charset=utf-8' : 'application/xml';
    }

    // CanonicalizedResource 只包含子资源参数，不含 max-keys/prefix/marker 等
    $subResources = [
        'acl','uploadId','partNumber','comp','lifecycle','location','logging',
        'notification','policy','requestPayment','response-cache-control',
        'response-content-disposition','response-content-encoding',
        'response-content-language','response-content-type','response-expires',
        'versioning','versionId','versions','website','cors','tagging',
        'objectMeta','restore','stat','encrypt','qos','live','status','vod',
        'startTime','endTime','symlink','x-oss-process','position',
        'security-token','callback','continuityToken',
    ];
    $subResMap = array_flip($subResources);
    $canonQs = [];
    foreach ($params as $k => $v) {
        if (isset($subResMap[$k])) $canonQs[$k] = $v;
    }
    ksort($canonQs);
    $canonQsStr = http_build_query($canonQs);

    $canonRes = '/' . $bucket;
    $canonRes .= ($key !== '') ? '/' . $key : '/';
    if ($canonQsStr !== '') $canonRes .= '?' . $canonQsStr;

    $ossHdrs = [];
    foreach ($extraHeaders as $hk => $hv) {
        $lk = strtolower($hk);
        if (strpos($lk, 'x-oss-') === 0) $ossHdrs[$lk] = trim((string)$hv);
    }
    ksort($ossHdrs);
    $canonOssHdrs = '';
    foreach ($ossHdrs as $hk => $hv) $canonOssHdrs .= $hk . ':' . $hv . "\n";

    $ossDate = getOssServerTime($host);

    $stringToSign = $method . "\n\n" . $contentType . "\n" . $ossDate . "\n"
                  . $canonOssHdrs . $canonRes;
    $sig = base64_encode(hash_hmac('sha1', $stringToSign, $akSecret, true));

    $headers = [
        "Date: $ossDate",
        "Authorization: OSS " . $akId . ":$sig",
        "Host: $host",
        "Content-Type: $contentType",
    ];
    foreach ($extraHeaders as $hk => $hv) $headers[] = "$hk: $hv";
    if ($body !== null) {
        $headers[] = 'Content-Length: ' . strlen($body);
    } elseif ($method !== 'GET' && $method !== 'HEAD' && $method !== 'DELETE') {
        $headers[] = 'Content-Length: 0';
    }

    return curlExec($url, $method, $headers, $body, $cfgOverride !== null ? 15 : 60);
}

/**
 * 获取 OSS 服务器时间：缓存时间偏移量到 data/time_offset.json，
 * 每小时最多校准一次，避免每个请求多发一次 HEAD。
 */
function getOssServerTime($host) {
    static $offset = null;
    if ($offset === null) {
        $cacheFile = __DIR__ . '/data/time_offset.json';
        $offset = 0;
        $cached = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && isset($cached['offset'], $cached['at'])
            && time() - intval($cached['at']) < 3600) {
            $offset = intval($cached['offset']);
        } else {
            $ch = curl_init('https://' . $host . '/');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => 'HEAD',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_HEADER         => true,
                CURLOPT_NOBODY         => true,
                CURLOPT_HTTPHEADER     => ["Host: $host"],
            ]);
            $resp = curl_exec($ch);
            if (is_string($resp) && preg_match('/^Date:\s*(.+)$/im', $resp, $m)) {
                $serverTs = strtotime(trim($m[1]));
                if ($serverTs !== false) {
                    $offset = $serverTs - time();
                    @file_put_contents($cacheFile, json_encode(['offset' => $offset, 'at' => time()]));
                }
            }
        }
    }
    return gmdate('D, d M Y H:i:s', time() + $offset) . ' GMT';
}

/** OSS Object Key 编码 */
function ossEncodeKey($key) {
    $parts = explode('/', (string)$key);
    foreach ($parts as &$p) $p = rawurlencode($p);
    return implode('/', $parts);
}

// ========== 腾讯云 COS 请求核心（签名 v5） ==========
function cosRequest($method, $key, $body = null, $params = [], $extraHeaders = [], $contentType = null, $cfgOverride = null) {
    global $cosCfg;
    $isTest = $cfgOverride !== null;
    if ($cfgOverride === null) {
        $err = validateBackendConfig('cos');
        if ($err !== '') return ['code' => 500, 'body' => $err, 'headers' => []];
        $cfgOverride = $cosCfg;
    }
    $secretId  = trim((string)$cfgOverride['secret_id']);
    $secretKey = trim((string)$cfgOverride['secret_key']);
    $bucket    = trim((string)$cfgOverride['bucket']);
    $region    = trim((string)$cfgOverride['region']);
    $host      = $bucket . '.cos.' . $region . '.myqcloud.com';

    $pathRaw = '/' . ltrim((string)$key, '/');
    $pathEnc = '/' . cosUriEncodeKey($key);
    $url = 'https://' . $host . $pathEnc;

    ksort($params);
    $qsParts = [];
    foreach ($params as $k => $v) $qsParts[] = cosUriEncode($k) . '=' . cosUriEncode((string)$v);
    $qs = implode('&', $qsParts);
    if ($qs !== '') $url .= '?' . $qs;

    if ($contentType === null) {
        $contentType = ($body !== null) ? 'text/plain; charset=utf-8' : 'application/xml';
    }

    $now = time();
    $signTime = $now . ';' . ($now + 3600);

    $signHeaders = ['host' => $host, 'content-type' => $contentType];
    foreach ($extraHeaders as $hk => $hv) $signHeaders[strtolower($hk)] = (string)$hv;
    ksort($signHeaders);
    $headerList   = implode(';', array_keys($signHeaders));
    $urlParamList = implode(';', array_map('strtolower', array_keys($params)));

    $httpParams = [];
    foreach ($params as $k => $v) $httpParams[] = cosUriEncode($k) . '=' . cosUriEncode((string)$v);
    $httpHeaders = [];
    foreach ($signHeaders as $k => $v) $httpHeaders[] = cosUriEncode($k) . '=' . cosUriEncode($v);

    $httpString = strtolower($method) . "\n" . $pathRaw . "\n"
                . implode('&', $httpParams) . "\n" . implode('&', $httpHeaders) . "\n";
    $stringToSign = "sha1\n" . $signTime . "\n" . sha1($httpString) . "\n";
    $signKey   = hash_hmac('sha1', $signTime, $secretKey);
    $signature = hash_hmac('sha1', $stringToSign, $signKey);

    $authorization = "q-sign-algorithm=sha1&q-ak=" . $secretId
                   . "&q-sign-time=" . $signTime
                   . "&q-key-time=" . $signTime
                   . "&q-header-list=" . $headerList
                   . "&q-url-param-list=" . $urlParamList
                   . "&q-signature=" . $signature;

    $headers = [
        "Host: $host",
        "Authorization: $authorization",
        "Content-Type: $contentType",
    ];
    foreach ($extraHeaders as $hk => $hv) $headers[] = "$hk: $hv";
    if ($body !== null) {
        $headers[] = 'Content-Length: ' . strlen($body);
    } elseif ($method !== 'GET' && $method !== 'HEAD' && $method !== 'DELETE') {
        $headers[] = 'Content-Length: 0';
    }

    return curlExec($url, $method, $headers, $body, $isTest ? 15 : 60);
}

function cosUriEncode($str) {
    return rawurlencode((string)$str);
}
function cosUriEncodeKey($key) {
    $parts = explode('/', (string)$key);
    foreach ($parts as &$p) $p = rawurlencode($p);
    return implode('/', $parts);
}

// ========== Cloudflare R2 请求核心（S3 兼容 SigV4，region=auto，路径风格） ==========

/**
 * AWS SigV4 签名（通用实现）。
 * $headersToSign 为小写键 => 值；返回 [Authorization 头值, SignedHeaders 串]。
 * 已用 AWS 官方示例向量自检（见交付报告）。
 */
function sigv4Authorization($method, $canonicalUri, $queryParams, $headersToSign,
                           $payloadHash, $accessKey, $secretKey, $region, $service, $amzDate) {
    ksort($queryParams);
    $qsParts = [];
    foreach ($queryParams as $k => $v) {
        $qsParts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
    }
    $canonicalQs = implode('&', $qsParts);
    ksort($headersToSign);
    $canonicalHeaders = '';
    foreach ($headersToSign as $k => $v) {
        $canonicalHeaders .= $k . ':' . preg_replace('/\s+/', ' ', trim((string)$v)) . "\n";
    }
    $signedHeaders = implode(';', array_keys($headersToSign));
    $canonicalRequest = $method . "\n" . $canonicalUri . "\n" . $canonicalQs . "\n"
        . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
    $dateStamp = substr($amzDate, 0, 8);
    $scope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n"
        . hash('sha256', $canonicalRequest);
    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', $service, $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);
    $auth = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
        . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    return [$auth, $signedHeaders, $signature, $scope];
}

function r2CfgResolved($cfgOverride) {
    global $r2Cfg;
    $cfg = $cfgOverride !== null ? $cfgOverride : $r2Cfg;
    return [
        'account_id'        => trim((string)($cfg['account_id'] ?? '')),
        'access_key_id'     => trim((string)($cfg['access_key_id'] ?? '')),
        'secret_access_key' => trim((string)($cfg['secret_access_key'] ?? '')),
        'bucket'            => trim((string)($cfg['bucket'] ?? '')),
        'public_url'        => normalizePublicUrl($cfg['public_url'] ?? ''),
    ];
}

function r2Request($method, $key, $body = null, $params = [], $extraHeaders = [], $contentType = null, $cfgOverride = null) {
    $isTest = $cfgOverride !== null;
    $cfg = r2CfgResolved($cfgOverride);
    if ($cfgOverride === null) {
        $err = validateBackendConfig('r2');
        if ($err !== '') return ['code' => 500, 'body' => $err, 'headers' => []];
    }
    $host = $cfg['account_id'] . '.r2.cloudflarestorage.com';
    // 路径风格：https://<account>.r2.cloudflarestorage.com/<bucket>/<key>
    $canonicalUri = '/' . rawurlencode($cfg['bucket']);
    if ((string)$key !== '') $canonicalUri .= '/' . ossEncodeKey($key);

    // 列表参数翻译为 ListObjectsV2
    $query = [];
    if ((string)$key === '' && $method === 'GET') {
        $query['list-type'] = '2';
        if (isset($params['max-keys'])) $query['max-keys'] = (string)$params['max-keys'];
        if (!empty($params['prefix'])) $query['prefix'] = (string)$params['prefix'];
        if (!empty($params['marker'])) $query['continuation-token'] = (string)$params['marker'];
    } else {
        foreach ($params as $k => $v) $query[$k] = (string)$v;
    }

    if ($contentType === null) {
        $contentType = ($body !== null) ? 'text/plain; charset=utf-8' : 'application/xml';
    }
    $payloadHash = hash('sha256', (string)$body);
    $amzDate = gmdate('Ymd\THis\Z');
    $signHeaders = [
        'content-type'         => $contentType,
        'host'                 => $host,
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date'           => $amzDate,
    ];
    foreach ($extraHeaders as $hk => $hv) {
        $signHeaders[strtolower($hk)] = (string)$hv;
    }
    list($auth) = sigv4Authorization($method, $canonicalUri, $query, $signHeaders,
        $payloadHash, $cfg['access_key_id'], $cfg['secret_access_key'], 'auto', 's3', $amzDate);

    $url = 'https://' . $host . $canonicalUri;
    if ($query) {
        $qsParts = [];
        $sorted = $query; ksort($sorted);
        foreach ($sorted as $k => $v) $qsParts[] = rawurlencode($k) . '=' . rawurlencode($v);
        $url .= '?' . implode('&', $qsParts);
    }
    $headers = [
        'Host: ' . $host,
        'Content-Type: ' . $contentType,
        'x-amz-content-sha256: ' . $payloadHash,
        'x-amz-date: ' . $amzDate,
        'Authorization: ' . $auth,
    ];
    foreach ($extraHeaders as $hk => $hv) $headers[] = "$hk: $hv";
    if ($body !== null) {
        $headers[] = 'Content-Length: ' . strlen($body);
    } elseif ($method !== 'GET' && $method !== 'HEAD' && $method !== 'DELETE') {
        $headers[] = 'Content-Length: 0';
    }
    return curlExec($url, $method, $headers, $body, $isTest ? 15 : 60);
}

/** R2 临时直链：SigV4 预签名 GET（query string 签名） */
function r2PresignedUrl($key, $expiresSec, $cfgOverride = null) {
    $cfg = r2CfgResolved($cfgOverride);
    $host = $cfg['account_id'] . '.r2.cloudflarestorage.com';
    $canonicalUri = '/' . rawurlencode($cfg['bucket']) . '/' . ossEncodeKey($key);
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = substr($amzDate, 0, 8);
    $scope = $dateStamp . '/auto/s3/aws4_request';
    $query = [
        'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
        'X-Amz-Credential'    => $cfg['access_key_id'] . '/' . $scope,
        'X-Amz-Date'          => $amzDate,
        'X-Amz-Expires'       => (string)$expiresSec,
        'X-Amz-SignedHeaders' => 'host',
    ];
    list(, , $signature) = sigv4Authorization('GET', $canonicalUri, $query,
        ['host' => $host], 'UNSIGNED-PAYLOAD',
        $cfg['access_key_id'], $cfg['secret_access_key'], 'auto', 's3', $amzDate);
    $query['X-Amz-Signature'] = $signature;
    $qsParts = [];
    foreach ($query as $k => $v) $qsParts[] = rawurlencode($k) . '=' . rawurlencode($v);
    return 'https://' . $host . $canonicalUri . '?' . implode('&', $qsParts);
}

// ========== Vercel Blob 请求核心（REST API，Bearer Token） ==========

function vercelCfgResolved($cfgOverride) {
    global $vercelCfg;
    $cfg = $cfgOverride !== null ? $cfgOverride : $vercelCfg;
    return [
        'token'     => trim((string)($cfg['token'] ?? '')),
        'store_id'  => vercelStoreIdResolved($cfg),
        'store_url' => vercelStoreUrlResolved($cfg),
    ];
}

function vercelApiHeaders($cfg, $extra = []) {
    $h = [
        'Authorization: Bearer ' . $cfg['token'],
        'x-api-version: 7',
    ];
    foreach ($extra as $line) $h[] = $line;
    return $h;
}

/** 原始 Vercel Blob API 调用，返回 curlExec 形态 */
function vercelApi($method, $pathAndQuery, $cfg, $body = null, $extraHeaders = [], $timeout = 60) {
    $url = 'https://blob.vercel-storage.com' . $pathAndQuery;
    return curlExec($url, $method, vercelApiHeaders($cfg, $extraHeaders), $body, $timeout);
}

/** 按 pathname 精确查找 Blob（list prefix + 精确匹配），找不到返回 null */
function vercelFindBlob($key, $cfgOverride = null) {
    $cfg = vercelCfgResolved($cfgOverride);
    $cursor = '';
    for ($page = 0; $page < 20; $page++) {
        $q = '/?prefix=' . rawurlencode($key) . '&limit=1000';
        if ($cursor !== '') $q .= '&cursor=' . rawurlencode($cursor);
        $res = vercelApi('GET', $q, $cfg);
        if (intval($res['code']) !== 200) return null;
        $j = json_decode((string)$res['body'], true);
        if (!is_array($j) || !isset($j['blobs']) || !is_array($j['blobs'])) return null;
        foreach ($j['blobs'] as $b) {
            if (($b['pathname'] ?? '') === $key) return $b;
        }
        if (empty($j['hasMore']) || empty($j['cursor'])) return null;
        $cursor = (string)$j['cursor'];
    }
    return null;
}

/** 把 Vercel list JSON 转成与 OSS/COS 一致的 S3 风格 XML，供 doList 统一解析 */
function vercelListToXml($j) {
    $esc = function ($v) { return htmlspecialchars((string)$v, ENT_XML1, 'UTF-8'); };
    $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult>';
    $baseUrl = '';
    foreach (($j['blobs'] ?? []) as $b) {
        $url = (string)($b['url'] ?? '');
        $pathname = (string)($b['pathname'] ?? '');
        if ($baseUrl === '' && $url !== '' && $pathname !== ''
            && substr($url, -strlen($pathname)) === $pathname) {
            $baseUrl = substr($url, 0, strlen($url) - strlen($pathname));
        } elseif ($baseUrl === '' && $url !== '') {
            $parts = parse_url($url);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $baseUrl = $parts['scheme'] . '://' . $parts['host'] . '/';
            }
        }
        $xml .= '<Contents><Key>' . $esc($pathname) . '</Key>'
            . '<Size>' . intval($b['size'] ?? 0) . '</Size>'
            . '<LastModified>' . $esc($b['uploadedAt'] ?? '') . '</LastModified>'
            . '<ETag>"' . $esc($b['etag'] ?? '') . '"</ETag></Contents>';
    }
    $hasMore = !empty($j['hasMore']);
    $xml .= '<IsTruncated>' . ($hasMore ? 'true' : 'false') . '</IsTruncated>';
    if ($hasMore && !empty($j['cursor'])) {
        $xml .= '<NextContinuationToken>' . $esc($j['cursor']) . '</NextContinuationToken>';
    }
    if ($baseUrl !== '') $xml .= '<BaseUrl>' . $esc($baseUrl) . '</BaseUrl>';
    $xml .= '</ListBucketResult>';
    return $xml;
}

function vercelRequest($method, $key, $body = null, $params = [], $extraHeaders = [], $contentType = null, $cfgOverride = null) {
    $isTest = $cfgOverride !== null;
    $cfg = vercelCfgResolved($cfgOverride);
    if ($cfgOverride === null) {
        $err = validateBackendConfig('vercel');
        if ($err !== '') return ['code' => 500, 'body' => $err, 'headers' => []];
    }
    $timeout = $isTest ? 15 : 60;
    $key = (string)$key;

    // 列表：GET /?prefix=&limit=&cursor=
    if ($method === 'GET' && $key === '') {
        $q = '/?limit=' . intval($params['max-keys'] ?? 1000);
        if (!empty($params['prefix'])) $q .= '&prefix=' . rawurlencode((string)$params['prefix']);
        if (!empty($params['marker'])) $q .= '&cursor=' . rawurlencode((string)$params['marker']);
        $res = vercelApi('GET', $q, $cfg, null, [], $timeout);
        if (intval($res['code']) === 200) {
            $j = json_decode((string)$res['body'], true);
            if (is_array($j)) $res['body'] = vercelListToXml($j);
        }
        return $res;
    }

    // HEAD：按 pathname 查元数据
    if ($method === 'HEAD') {
        $blob = vercelFindBlob($key, $cfg);
        if ($blob === null) return ['code' => 404, 'body' => '', 'headers' => []];
        $etag = (string)($blob['etag'] ?? '');
        if ($etag === '') $etag = md5($key . '|' . ($blob['uploadedAt'] ?? '') . '|' . ($blob['size'] ?? ''));
        return ['code' => 200, 'body' => '', 'headers' => [
            'etag' => '"' . $etag . '"',
            'content-length' => (string)intval($blob['size'] ?? 0),
            'content-type' => (string)($blob['contentType'] ?? 'application/octet-stream'),
        ]];
    }

    // 读取内容：查到 Blob URL 后抓取（带 Token，兼容私有 Store）
    if ($method === 'GET') {
        $blob = vercelFindBlob($key, $cfg);
        if ($blob === null) return ['code' => 404, 'body' => 'Blob not found', 'headers' => []];
        $url = (string)($blob['downloadUrl'] ?? $blob['url'] ?? '');
        if ($url === '') return ['code' => 502, 'body' => 'Blob URL missing', 'headers' => []];
        $host = (string)(parse_url($url, PHP_URL_HOST) ?? '');
        $headers = [];
        if (substr($host, -24) === '.blob.vercel-storage.com') {
            $headers[] = 'Authorization: Bearer ' . $cfg['token'];
        }
        $res = curlExec($url, 'GET', $headers, null, $timeout);
        if (intval($res['code']) === 200 && empty($res['headers']['etag'])) {
            $res['headers']['etag'] = '"' . (string)($blob['etag'] ?? '') . '"';
        }
        return $res;
    }

    // 删除：POST /delete {urls:[...]}
    if ($method === 'DELETE') {
        $blob = vercelFindBlob($key, $cfg);
        if ($blob === null) return ['code' => 404, 'body' => 'Blob not found', 'headers' => []];
        $payload = json_encode(['urls' => [(string)($blob['url'] ?? '')]]);
        $res = vercelApi('POST', '/delete', $cfg, $payload,
            ['Content-Type: application/json', 'Content-Length: ' . strlen($payload)], $timeout);
        if (in_array(intval($res['code']), [200, 204], true)) {
            $res['code'] = 204;
        }
        return $res;
    }

    // 写入 / 复制：PUT /?pathname=
    if ($method === 'PUT') {
        $copyFrom = $extraHeaders['x-vercel-copy-from'] ?? null;
        if ($copyFrom !== null) {
            $src = vercelFindBlob((string)$copyFrom, $cfg);
            if ($src === null) return ['code' => 404, 'body' => 'Source blob not found', 'headers' => []];
            $q = '/?pathname=' . rawurlencode($key)
                . '&fromUrl=' . rawurlencode((string)($src['url'] ?? ''));
            $res = vercelApi('PUT', $q, $cfg, null, [
                'x-add-random-suffix: 0',
                'x-allow-overwrite: 1',
                'x-vercel-blob-access: public',
                'Content-Length: 0',
            ], $timeout);
            if (in_array(intval($res['code']), [200, 201], true)) return $res;
            // copy API 不可用时兜底：下载内容再 put
            error_log('Vercel copy 失败 HTTP ' . intval($res['code']) . '，改用下载再上传兜底');
            $got = vercelRequest('GET', (string)$copyFrom, null, [], [], null, $cfg);
            if (intval($got['code']) !== 200) return $got;
            $body = (string)$got['body'];
            $contentType = contentTypeFor($key);
        }
        if ($contentType === null) $contentType = contentTypeFor($key);
        $q = '/?pathname=' . rawurlencode($key);
        $res = vercelApi('PUT', $q, $cfg, (string)$body, [
            'Content-Type: ' . $contentType,
            'x-content-type: ' . $contentType,
            'x-add-random-suffix: 0',
            'x-allow-overwrite: 1',
            'x-vercel-blob-access: public',
            'Content-Length: ' . strlen((string)$body),
        ], $timeout);
        if (in_array(intval($res['code']), [200, 201], true)) {
            $j = json_decode((string)$res['body'], true);
            $etag = is_array($j) ? (string)($j['etag'] ?? '') : '';
            if ($etag === '') $etag = md5((string)$body);
            $res['headers']['etag'] = '"' . $etag . '"';
            $res['code'] = 200;
        }
        return $res;
    }

    return ['code' => 400, 'body' => 'Unsupported method for Vercel Blob', 'headers' => []];
}

/** 统一 JSON 响应 */
function sendJson($code, $msg, $data = null) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
    }
    $r = ['code' => $code, 'message' => $msg];
    if ($data !== null) $r['data'] = $data;
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// ========== 在线升级 ==========
// 清单地址写死不显示：R2 第一优先，Gitee / jsDelivr / GitHub 兜底
function upgradeManifestUrls() {
    return [
        'https://img.sdjy.eu.org/Online-Update/oss/version.json',
        'https://gitee.com/ldtv/tools/raw/main/oss/version.json',
        'https://cdn.jsdelivr.net/gh/ldpc520/Tools@main/oss/version.json',
        'https://raw.githubusercontent.com/ldpc520/Tools/main/oss/version.json',
    ];
}
function upgradeHttpGet($url, $maxBytes) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => 'OSS-Editor-Updater',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $code = intval(curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
        curl_close($ch);
        if ($body !== false && $code >= 200 && $code < 400 && strlen($body) <= $maxBytes) return $body;
        return null;
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 25, 'follow_location' => 1, 'max_redirects' => 5,
        'header' => "User-Agent: OSS-Editor-Updater\r\n",
        'ignore_errors' => true,
    ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
    if ($body === false || strlen($body) > $maxBytes) return null;
    return $body;
}
function upgradeFetchManifest() {
    foreach (upgradeManifestUrls() as $url) {
        $body = upgradeHttpGet($url . '?t=' . time(), 65536);
        if ($body === null) continue;
        $m = json_decode($body, true);
        if (is_array($m) && !empty($m['version'])) return $m;
    }
    return null;
}
function doUpgradeCheck() {
    checkLogin();
    $m = upgradeFetchManifest();
    if ($m === null) sendJson(502, '更新清单拉取不到，请检查服务器外网或稍后再试');
    $latest = (string)$m['version'];
    sendJson(200, '检查完成', [
        'current' => APP_VERSION,
        'latest' => $latest,
        'hasUpdate' => version_compare($latest, APP_VERSION, '>'),
        'notes' => (string)($m['notes'] ?? ''),
    ]);
}
function doUpgradeDo() {
    checkLogin();
    if (!class_exists('ZipArchive')) sendJson(500, '服务器 PHP 未开启 zip 扩展，无法在线升级');
    $m = upgradeFetchManifest();
    if ($m === null) sendJson(502, '更新清单拉取不到，请稍后再试');
    $latest = (string)$m['version'];
    if (!version_compare($latest, APP_VERSION, '>')) {
        sendJson(200, '已是最新版本 v' . APP_VERSION);
    }
    $want = ['api.php', 'index.php', 'manager.php', 'logout.php'];
    $found = [];
    // R2 第一优先走 zip 多源：清单 url（R2）→ R2 版本包 → gh-proxy → GitHub
    if (true) {
        $sources = array_filter(array_unique([
            (string)($m['url'] ?? ''),
            'https://img.sdjy.eu.org/Online-Update/oss/oss-v' . $latest . '.zip',
            'https://gh-proxy.com/https://github.com/ldpc520/Tools/archive/refs/heads/main.zip',
            'https://github.com/ldpc520/Tools/archive/refs/heads/main.zip',
        ]));
        $zipBody = null;
        foreach ($sources as $url) {
            $body = upgradeHttpGet($url, 30 * 1024 * 1024);
            if ($body !== null && substr($body, 0, 2) === 'PK') { $zipBody = $body; break; }
        }
        if ($zipBody === null) {
            // zip 各源不可用时兜底 Gitee raw 逐个拉原文件
            foreach ($want as $w) {
                $body = upgradeHttpGet('https://gitee.com/ldtv/tools/raw/main/oss/' . $w . '?t=' . time(), 5 * 1024 * 1024);
                if ($body !== null && strpos($body, '<?php') !== false) $found[$w] = $body;
            }
            if (count($found) !== count($want)) sendJson(502, '升级包下载失败（各源均不可用），请稍后再试');
        } else {
        $tmpZip = tempnam(sys_get_temp_dir(), 'ossup');
        file_put_contents($tmpZip, $zipBody);
        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) { @unlink($tmpZip); sendJson(500, '升级包不是有效的 zip'); }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
            foreach ($want as $w) {
                if ($name === $w || $name === 'oss/' . $w || substr($name, -strlen('/oss/' . $w)) === '/oss/' . $w) {
                    $found[$w] = $zip->getFromIndex($i);
                }
            }
        }
        $zip->close();
        @unlink($tmpZip);
        }
    }
    foreach ($want as $w) {
        if (empty($found[$w]) || strpos($found[$w], '<?php') === false) {
            sendJson(500, "升级包缺少或损坏：{$w}，已取消升级");
        }
    }
    if (strpos($found['api.php'], "APP_VERSION', '" . $latest . "'") === false) {
        sendJson(500, '升级包版本与清单不一致，已取消升级');
    }
    // 升级前备份旧文件到 data/backups/
    $dir = __DIR__;
    $bakDir = $dir . '/data/backups';
    if (!is_dir($bakDir)) @mkdir($bakDir, 0755, true);
    $bak = new ZipArchive();
    $bakFile = $bakDir . '/before-upgrade-' . date('Ymd-His') . '.zip';
    if ($bak->open($bakFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        foreach ($want as $w) {
            if (is_file($dir . '/' . $w)) $bak->addFile($dir . '/' . $w, $w);
        }
        $bak->close();
    }
    // 覆盖 4 个 PHP（api.php 最后写，避免中途不一致）；不动 data/ 与配置
    $order = ['index.php', 'manager.php', 'logout.php', 'api.php'];
    foreach ($order as $w) {
        $tmp = $dir . '/.' . $w . '.tmp';
        if (file_put_contents($tmp, $found[$w]) === false || !rename($tmp, $dir . '/' . $w)) {
            @unlink($tmp);
            sendJson(500, "写入 {$w} 失败，请检查目录写权限（旧文件已备份到 data/backups/）");
        }
    }
    sendJson(200, '已升级到 v' . $latest);
}
