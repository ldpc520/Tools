<?php
/**
 * 退出登录（必须 POST + CSRF token，防止跨站强制退出）
 */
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
oss_start_session();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!oss_csrf_valid()) {
        http_response_code(403);
        exit('CSRF 校验失败，请返回管理页重试');
    }
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}
$token = oss_csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head><meta charset="UTF-8"><title>退出登录</title></head>
<body style="font-family:'Microsoft YaHei',sans-serif;text-align:center;padding-top:15vh;">
    <p>确定要退出登录吗？</p>
    <form method="post" action="logout.php">
        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" style="padding:8px 28px;cursor:pointer;">确认退出</button>
        <a href="manager.php" style="margin-left:12px;">取消</a>
    </form>
</body>
</html>
