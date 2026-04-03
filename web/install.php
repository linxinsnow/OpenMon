#!/usr/bin/env php
<?php
/**
 * CLI Installer for OpenMon
 * 
 * Usage:
 *   php install.php              Install OpenMon
 *   php install.php --uninstall  Uninstall (drop all data tables, keep templates)
 */

require_once __DIR__ . '/config.php';

// ============================================================
// Helpers
// ============================================================

function logInfo(string $msg): void {
    echo "\033[32m[INFO]\033[0m $msg\n";
}

function logError(string $msg): void {
    echo "\033[31m[ERROR]\033[0m $msg\n";
}

function logWarn(string $msg): void {
    echo "\033[33m[WARN]\033[0m $msg\n";
}

function prompt(string $question, string $default = ''): string {
    $suffix = $default !== '' ? " [$default]" : '';
    echo "\033[1m$question$suffix\033[0m ";
    $line = trim(fgets(STDIN));
    return $line !== '' ? $line : $default;
}

function promptHidden(string $question): string {
    echo "\033[1m$question\033[0m ";
    system('stty -echo');
    $line = trim(fgets(STDIN));
    system('stty echo');
    echo "\n";
    return $line;
}

function isProcessRunning(?int $pid): bool {
    if ($pid === null || $pid <= 0) return false;
    $result = shell_exec("ps -p $pid -o pid=");
    return trim($result ?? '') == (string)$pid;
}

function killProcess(?int $pid): bool {
    if ($pid === null || $pid <= 0) return false;
    shell_exec("kill -15 $pid 2>/dev/null");
    usleep(500000);
    if (isProcessRunning($pid)) {
        shell_exec("kill -9 $pid 2>/dev/null");
    }
    return !isProcessRunning($pid);
}

// ============================================================
// Uninstall
// ============================================================

function doUninstall(): void {
    if (!isInstalled()) {
        logWarn("OpenMon is not installed. Nothing to do.");
        return;
    }

    echo "\n\033[1;31m⚠  UNINSTALL WARNING\033[0m\n";
    echo "This will stop all running processes, drop ALL data tables and remove the database configuration.\n";
    echo "Collector templates will NOT be affected.\n\n";

    $confirm = prompt("Type 'YES' to confirm");
    if ($confirm !== 'YES') {
        logInfo("Uninstall cancelled.");
        return;
    }

    $dbConfig = getDbConfig();
    try {
        $mysqli = @new mysqli($dbConfig['host'], $dbConfig['username'], $dbConfig['password'], $dbConfig['database'], $dbConfig['port']);
        if ($mysqli->connect_error) {
            logError("Cannot connect to MySQL: " . $mysqli->connect_error);
            exit(1);
        }

        // --- Stop monitor process ---
        $result = $mysqli->query("SELECT value FROM settings WHERE `key` = 'monitor_pid'");
        if ($result && $row = $result->fetch_assoc()) {
            $monitorPid = intval($row['value']);
            if ($monitorPid > 0 && isProcessRunning($monitorPid)) {
                logInfo("Stopping monitor process (PID: $monitorPid)...");
                killProcess($monitorPid);
            }
        }

        // --- Stop all collector processes ---
        $result = $mysqli->query("SELECT id, pid FROM tasks WHERE pid IS NOT NULL");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $pid = intval($row['pid']);
                if ($pid > 0 && isProcessRunning($pid)) {
                    logInfo("Stopping collector for task {$row['id']} (PID: $pid)...");
                    killProcess($pid);
                }
            }
        }

        // Remove lock file
        $lockFile = LOG_DIR . '/.monitor.lock';
        if (file_exists($lockFile)) {
            unlink($lockFile);
        }

        // Drop alert tables
        $alertTables = ['alert_logs', 'alert_actions', 'alert_conditions', 'alerts', 'alert_data_cache'];
        foreach ($alertTables as $t) {
            $mysqli->query("DROP TABLE IF EXISTS `$t`");
        }

        // Drop all task data tables (dynamically created)
        $result = $mysqli->query("SHOW TABLES LIKE 'task\\_%'");
        if ($result) {
            while ($row = $result->fetch_row()) {
                $tableName = $row[0];
                $mysqli->query("DROP TABLE IF EXISTS `$tableName`");
            }
        }

        // Drop main tables
        $mainTables = ['users', 'tasks', 'settings'];
        foreach ($mainTables as $t) {
            $mysqli->query("DROP TABLE IF EXISTS `$t`");
        }

        $mysqli->close();

        // Remove config
        if (file_exists(DB_CONFIG_FILE)) {
            unlink(DB_CONFIG_FILE);
        }

        // Clear log files
        if (is_dir(LOG_DIR)) {
            $files = glob(LOG_DIR . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        logInfo("All processes stopped. All data tables dropped. Configuration removed. Logs cleared.");
        logInfo("Uninstall complete.");
    } catch (Exception $e) {
        logError($e->getMessage());
        exit(1);
    }
}

// ============================================================
// Install
// ============================================================

function doInstall(): void {
    if (isInstalled()) {
        logError("OpenMon is already installed.");
        logInfo("To reinstall, run: php install.php --uninstall");
        exit(1);
    }

    echo "\n";
    echo "╔══════════════════════════════════════╗\n";
    echo "║       OpenMon CLI Installer          ║\n";
    echo "╚══════════════════════════════════════╝\n";

    // --- Database ---
    echo "\n\033[1m--- Database Configuration ---\033[0m\n";

    $dbHost   = prompt("MySQL Host", "localhost");
    $dbPort   = (int) prompt("MySQL Port", "3306");
    $dbUser   = prompt("MySQL Username", "root");
    $dbPass   = promptHidden("MySQL Password");
    $dbName   = prompt("Database Name", "openmon");

    // --- Admin ---
    echo "\n\033[1m--- Admin Account ---\033[0m\n";

    $adminUser = prompt("Admin Username", "admin");
    while (true) {
        $adminPass = promptHidden("Admin Password (min 6 chars)");
        if (strlen($adminPass) < 6) {
            logError("Password must be at least 6 characters.");
            continue;
        }
        $adminPassConfirm = promptHidden("Confirm Password");
        if ($adminPass !== $adminPassConfirm) {
            logError("Passwords do not match.");
            continue;
        }
        break;
    }

    // --- Connect & Create ---
    echo "\nInstalling...\n";

    try {
        $mysqli = @new mysqli($dbHost, $dbUser, $dbPass, '', $dbPort);
        if ($mysqli->connect_error) {
            throw new Exception("Cannot connect to MySQL: " . $mysqli->connect_error);
        }

        // Create database
        $escapedDb = $mysqli->real_escape_string($dbName);
        if (!$mysqli->query("CREATE DATABASE IF NOT EXISTS `$escapedDb`")) {
            throw new Exception("Failed to create database: " . $mysqli->error);
        }
        $mysqli->select_db($dbName);

        // --- users ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `users` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(50) UNIQUE NOT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `role` VARCHAR(20) DEFAULT 'user',
            `created_at` INT,
            `last_login` INT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- tasks ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `tasks` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `type` VARCHAR(20) NOT NULL,
            `config` TEXT,
            `interval` INT DEFAULT 5,
            `status` VARCHAR(20) DEFAULT 'stopped',
            `actual_status` VARCHAR(20) DEFAULT 'stopped',
            `pid` INT,
            `table_name` VARCHAR(100),
            `created_by` INT,
            `created_at` INT,
            `updated_at` INT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- settings ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `settings` (
            `key` VARCHAR(50) PRIMARY KEY,
            `value` TEXT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- alerts ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `alerts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `task_id` INT NOT NULL,
            `enabled` TINYINT DEFAULT 1,
            `fatigue_mode` ENUM('window','cooldown') DEFAULT 'window',
            `fatigue_window` INT DEFAULT 300,
            `fatigue_max` INT DEFAULT 5,
            `created_by` INT NOT NULL,
            `created_at` INT NOT NULL,
            `updated_at` INT NOT NULL,
            INDEX `idx_task_id` (`task_id`),
            INDEX `idx_enabled` (`enabled`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- alert_conditions ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `alert_conditions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `alert_id` INT NOT NULL,
            `field` VARCHAR(50) NOT NULL,
            `condition_type` ENUM('absolute','yoy','mom') NOT NULL,
            `operator` VARCHAR(10) NOT NULL DEFAULT '>',
            `threshold` DOUBLE DEFAULT 0,
            `pct_threshold` DOUBLE DEFAULT 0,
            `period` VARCHAR(20) DEFAULT 'hour',
            INDEX `idx_alert_id` (`alert_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- alert_actions ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `alert_actions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `alert_id` INT NOT NULL,
            `action_type` ENUM('log_only','email','webhook') NOT NULL,
            `config` TEXT NOT NULL,
            INDEX `idx_alert_id` (`alert_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- alert_logs ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `alert_logs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `alert_id` INT NOT NULL,
            `triggered_at` INT NOT NULL,
            `data_snapshot` TEXT,
            `condition_matched` TEXT,
            `action_result` TEXT,
            `suppressed` TINYINT(1) DEFAULT 0,
            `suppress_count` INT DEFAULT 0,
            INDEX `idx_alert_id` (`alert_id`),
            INDEX `idx_triggered_at` (`triggered_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- alert_data_cache ---
        $mysqli->query("CREATE TABLE IF NOT EXISTS `alert_data_cache` (
            `alert_id` INT NOT NULL,
            `field` VARCHAR(50) NOT NULL,
            `value` DOUBLE NOT NULL,
            `ts` INT NOT NULL,
            PRIMARY KEY (`alert_id`, `field`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // --- Create admin user ---
        $hash = password_hash($adminPass, PASSWORD_DEFAULT);
        $now  = time();
        $stmt = $mysqli->prepare("INSERT INTO `users` (username, password_hash, role, created_at) VALUES (?, ?, 'admin', ?)");
        $stmt->bind_param('ssi', $adminUser, $hash, $now);
        if (!$stmt->execute()) {
            throw new Exception("Failed to create admin user: " . $stmt->error);
        }
        $stmt->close();
        $mysqli->close();

        // --- Write db_config.php ---
        $configContent = "<?php\n";
        $configContent .= "return [\n";
        $configContent .= "    'host' => '" . addslashes($dbHost) . "',\n";
        $configContent .= "    'port' => " . intval($dbPort) . ",\n";
        $configContent .= "    'username' => '" . addslashes($dbUser) . "',\n";
        $configContent .= "    'password' => '" . addslashes($dbPass) . "',\n";
        $configContent .= "    'database' => '" . addslashes($dbName) . "'\n";
        $configContent .= "];\n";

        file_put_contents(DB_CONFIG_FILE, $configContent);

        echo "\n";
        logInfo("Database tables created successfully.");
        logInfo("Admin user '$adminUser' created.");
        logInfo("Configuration written to db_config.php");
        echo "\n\033[1;32m✓ Installation complete!\033[0m\n";
        echo "  You can now login at: login.php\n\n";

    } catch (Exception $e) {
        logError($e->getMessage());
        exit(1);
    }
}

// ============================================================
// Entry point
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("CLI only. Run: php install.php\n");
}

$args = $_SERVER['argv'] ?? [];

if (in_array('--uninstall', $args) || in_array('-uninstall', $args)) {
    doUninstall();
} else {
    doInstall();
}
