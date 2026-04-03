<?php
/**
 * Configuration File
 * All paths are absolute paths
 */

define('APP_ROOT', __DIR__);
define('LOG_DIR', APP_ROOT . '/logs');
define('TEMPLATE_DIR', APP_ROOT . '/templates');
define('DB_CONFIG_FILE', APP_ROOT . '/db_config.php');

function isInstalled(): bool {
    return file_exists(DB_CONFIG_FILE);
}

function dieNotInstalled(): void {
    http_response_code(503);
    die("<!DOCTYPE html><html><head><title>OpenMon - Not Installed</title><style>body{font-family:-apple-system,BlinkMacSystemFont,sans-serif;background:#1a1a2e;color:#eee;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#16213e;padding:40px;border-radius:10px;text-align:center;max-width:500px}h1{color:#e9456f;margin-bottom:10px}code{background:#0f3460;padding:4px 8px;border-radius:4px;color:#53d769}</style></head><body><div class='box'><h1>⚠ OpenMon Not Installed</h1><p>Please run the CLI installer:</p><code>php install.php</code><p style='margin-top:20px;color:#888;font-size:13px'>To reinstall: <code>php install.php --uninstall</code></p></div></body></html>");
}

function requireInstalled(): void {
    if (!isInstalled()) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "OpenMon is not installed. Run: php install.php\n");
            exit(1);
        }
        dieNotInstalled();
    }
}

// Auto-check: block web access if not installed
if (PHP_SAPI !== 'cli') {
    requireInstalled();
}

function getDbConfig(): array {
    if (!isInstalled()) {
        return [];
    }
    return require DB_CONFIG_FILE;
}

function getCookiePath(): string {
    $path = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
    return $path === '/' ? '/' : $path . '/';
}

function getSmtpConfig(): array {
    $configFile = APP_ROOT . '/smtp_config.php';
    if (file_exists($configFile)) {
        return require $configFile;
    }
    
    return [
        'host' => '',
        'port' => 587,
        'username' => '',
        'password' => '',
        'encryption' => 'tls',
        'from' => '',
        'from_name' => 'OpenMon Alert'
    ];
}

function isSmtpConfigured(): bool {
    $config = getSmtpConfig();
    return !empty($config['host']) && !empty($config['username']);
}
