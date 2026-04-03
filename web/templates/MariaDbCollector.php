<?php
require_once __DIR__ . '/BaseCollector.php';

class MariaDbCollector extends BaseCollector {
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'mariadbd';
    }
    
    public static function getDefaultInterval(): int {
        return 10;
    }
    
    public static function getHasDevice(): bool {
        return false;
    }
    
    public function getSchema(): array {
        return [
            'process_count' => 'INTEGER',
            'total_cpu' => 'REAL',
            'total_memory' => 'INTEGER',
            'threads_connected' => 'INTEGER',
            'threads_running' => 'INTEGER',
            'threads_cached' => 'INTEGER',
            'queries_per_sec' => 'REAL',
            'connections' => 'INTEGER',
            'max_used_connections' => 'INTEGER',
            'key_cache_hit_ratio' => 'REAL',
            'innodb_buffer_pool_usage' => 'REAL',
            'table_scan_per_sec' => 'REAL',
            'bytes_received_per_sec' => 'REAL',
            'bytes_sent_per_sec' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        $output = shell_exec('ps aux | grep mariadbd | grep -v grep');
        if (empty($output)) {
            $output = shell_exec('ps aux | grep mysqld | grep -v grep');
        }
        if (empty($output)) {
            return [];
        }
        
        $devices = ['default' => 'Default'];
        
        return $devices;
    }
    
    protected function collect(): ?array {
        $data = [
            'process_count' => 0,
            'total_cpu' => 0,
            'total_memory' => 0,
            'threads_connected' => 0,
            'threads_running' => 0,
            'threads_cached' => 0,
            'queries_per_sec' => 0,
            'connections' => 0,
            'max_used_connections' => 0,
            'key_cache_hit_ratio' => 0,
            'innodb_buffer_pool_usage' => 0,
            'table_scan_per_sec' => 0,
            'bytes_received_per_sec' => 0,
            'bytes_sent_per_sec' => 0
        ];
        
        $output = shell_exec('ps aux | grep -i maria | grep -v grep');
        if (empty($output)) {
            $output = shell_exec('ps aux | grep -i mysql | grep -v grep');
        }
        
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = preg_split('/\s+/', $line);
                if (count($parts) >= 11) {
                    $data['process_count']++;
                    $data['total_cpu'] += floatval($parts[2]);
                    $data['total_memory'] += intval($parts[5]);
                }
            }
        }
        
        $mysqlData = $this->getMysqlStatus();
        if ($mysqlData) {
            $data = array_merge($data, $mysqlData);
        }
        
        return $data;
    }
    
    private function getMysqlStatus(): array {
        $result = [
            'threads_connected' => 0,
            'threads_running' => 0,
            'threads_cached' => 0,
            'queries_per_sec' => 0,
            'connections' => 0,
            'max_used_connections' => 0,
            'key_cache_hit_ratio' => 0,
            'innodb_buffer_pool_usage' => 0,
            'table_scan_per_sec' => 0,
            'bytes_received_per_sec' => 0,
            'bytes_sent_per_sec' => 0
        ];
        
        $socket = $this->findMysqlSocket();
        if (!$socket) {
            return $result;
        }
        
        $cmd = sprintf(
            'mysql -S %s -u gpumon -pgpumon -e "SHOW GLOBAL STATUS;" 2>/dev/null',
            escapeshellarg($socket)
        );
        
        $output = shell_exec($cmd);
        if (empty($output)) {
            $cmd = sprintf(
                'mysql -h 127.0.0.1 -P 3306 -u gpumon -pgpumon -e "SHOW GLOBAL STATUS;" 2>/dev/null',
                escapeshellarg($socket)
            );
            $output = shell_exec($cmd);
        }
        
        if (!$output) {
            return $result;
        }
        
        $status = [];
        $lines = explode("\n", trim($output));
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', $line, 2);
            if (count($parts) === 2) {
                $status[$parts[0]] = $parts[1];
            }
        }
        
        $result['threads_connected'] = intval($status['Threads_connected'] ?? 0);
        $result['threads_running'] = intval($status['Threads_running'] ?? 0);
        $result['threads_cached'] = intval($status['Threads_cached'] ?? 0);
        $result['queries_per_sec'] = floatval($status['Questions'] ?? 0);
        $result['connections'] = intval($status['Connections'] ?? 0);
        $result['max_used_connections'] = intval($status['Max_used_connections'] ?? 0);
        $result['bytes_received_per_sec'] = floatval($status['Bytes_received'] ?? 0) / 1024;
        $result['bytes_sent_per_sec'] = floatval($status['Bytes_sent'] ?? 0) / 1024;
        
        $keyReads = intval($status['Key_reads'] ?? 0);
        $keyReadsReq = intval($status['Key_read_requests'] ?? 0);
        if ($keyReadsReq > 0) {
            $result['key_cache_hit_ratio'] = round((1 - $keyReads / $keyReadsReq) * 100, 2);
        }
        
        $innodbBufPoolTotal = intval($status['Innodb_buffer_pool_bytes_data'] ?? 0);
        $innodbBufPoolTotal2 = intval($status['Innodb_buffer_pool_bytes_data'] ?? 0);
        if ($innodbBufPoolTotal2 > 0) {
            $result['innodb_buffer_pool_usage'] = round(($innodbBufPoolTotal / $innodbBufPoolTotal2) * 100, 2);
        }
        
        $fullScans = intval($status['Select_full_scan'] ?? 0);
        $result['table_scan_per_sec'] = floatval($fullScans);
        
        return $result;
    }
    
    private function findMysqlSocket(): ?string {
        $sockets = [
            '/var/lib/mysql/mysql.sock',
            '/var/run/mysqld/mysqld.sock',
            '/tmp/mysql.sock',
            '/var/lib/mysql/mariadb.sock',
            '/var/run/mariadb/mariadb.sock'
        ];
        
        foreach ($sockets as $socket) {
            if (file_exists($socket)) {
                return $socket;
            }
        }
        
        return null;
    }
}
