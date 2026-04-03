<?php
require_once __DIR__ . '/../config.php';

session_start([
    'cookie_path' => getCookiePath()
]);
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

if (!isInstalled()) {
    echo json_encode(['success' => false, 'error' => 'Database not configured']);
    exit;
}

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 20;
if ($limit < 1) $limit = 1;
if ($limit > 100) $limit = 100;

$logFiles = [
    '/var/log/php-fpm/www-error.log',
    '/var/log/php-fpm/error.log'
];

$errors = [];
$seen = [];

foreach ($logFiles as $logFile) {
    if (!file_exists($logFile) || !is_readable($logFile)) {
        continue;
    }

    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        continue;
    }

    $lines = array_reverse($lines);

    foreach ($lines as $line) {
        if (count($errors) >= $limit) {
            break 2;
        }

        $hash = md5($line);
        if (isset($seen[$hash])) {
            continue;
        }
        $seen[$hash] = true;

        if (empty(trim($line))) {
            continue;
        }

        $parsed = parseLogLine($line);
        if ($parsed) {
            $errors[] = $parsed;
        }
    }
}

usort($errors, function($a, $b) {
    return $b['timestamp'] - $a['timestamp'];
});

$errors = array_slice($errors, 0, $limit);

echo json_encode([
    'success' => true,
    'errors' => $errors,
    'count' => count($errors)
]);

function parseLogLine(string $line): ?array {
    $patterns = [
        '/^\[(.*?)\]\s*(.*?):\s*(.*)$/',
        '/^(.*?)\s+(.*?):\s*(.*)$/',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $line, $matches)) {
            $timestamp = null;
            $message = $line;

            if (preg_match('/^\[([^\]]+)\]/', $line, $tsMatch)) {
                $tsStr = $tsMatch[1];
                $timestamp = strtotime($tsStr);
                if ($timestamp === false) {
                    $timestamp = null;
                }
                $message = substr($line, strlen($tsMatch[0]) + 1);
            }

            $level = 'ERROR';
            if (stripos($line, 'warning') !== false) {
                $level = 'WARNING';
            } elseif (stripos($line, 'notice') !== false) {
                $level = 'NOTICE';
            } elseif (stripos($line, 'fatal') !== false) {
                $level = 'FATAL';
            } elseif (stripos($line, 'parse') !== false) {
                $level = 'PARSE';
            }

            return [
                'timestamp' => $timestamp ?? time(),
                'level' => $level,
                'message' => trim($message)
            ];
        }
    }

    return [
        'timestamp' => time(),
        'level' => 'ERROR',
        'message' => trim($line)
    ];
}
