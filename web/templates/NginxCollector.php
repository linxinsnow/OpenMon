<?php
require_once __DIR__ . '/BaseCollector.php';

class NginxCollector extends BaseCollector {
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'nginx';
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
            'total_threads' => 'INTEGER',
            'connections_accepted' => 'INTEGER',
            'connections_handled' => 'INTEGER',
            'requests_total' => 'INTEGER',
            'qps' => 'REAL',
            'reading' => 'INTEGER',
            'writing' => 'INTEGER',
            'waiting' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $output = shell_exec('ps aux | grep nginx | grep master | grep -v grep');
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
            'total_threads' => 0,
            'connections_accepted' => 0,
            'connections_handled' => 0,
            'requests_total' => 0,
            'qps' => 0,
            'reading' => 0,
            'writing' => 0,
            'waiting' => 0
        ];
        
        $output = shell_exec('ps aux | grep nginx | grep -v grep');
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = preg_split('/\s+/', $line);
                if (count($parts) >= 11) {
                    $data['process_count']++;
                    $data['total_cpu'] += floatval($parts[2]);
                    $data['total_memory'] += intval($parts[5]);
                    
                    if (isset($parts[12]) && strpos($parts[12], 'nginx:') !== false) {
                        $data['total_threads'] += (int)shell_exec('pgrep -P ' . intval($parts[1]) . ' 2>/dev/null | wc -l');
                    }
                }
            }
        }
        
        $statusOutput = $this->getNginxStatus();
        if ($statusOutput) {
            $this->parseNginxStatus($statusOutput, $data);
        }
        
        return $data;
    }
    
    private function getNginxStatus(): ?string {
        $urls = [
            'http://127.0.0.1/nginx_status',
            'http://localhost/nginx_status',
            'http://127.0.0.1/status'
        ];
        
        foreach ($urls as $url) {
            $output = shell_exec('curl -s ' . escapeshellarg($url) . ' 2>/dev/null');
            if ($output && strpos($output, 'Active connections') !== false) {
                return $output;
            }
        }
        
        return null;
    }
    
    private function parseNginxStatus(string $status, array &$data): void {
        $lines = explode("\n", trim($status));
        
        foreach ($lines as $line) {
            if (preg_match('/Active connections:\s*(\d+)/', $line, $matches)) {
                $data['connections_accepted'] = intval($matches[1]);
            }
            
            if (preg_match('/server accepts handled requests/\s*(\d+)\s*(\d+)\s*(\d+)/', $line, $matches)) {
                $data['connections_accepted'] = intval($matches[1]);
                $data['connections_handled'] = intval($matches[2]);
                $data['requests_total'] = intval($matches[3]);
            }
            
            if (preg_match('/Reading:\s*(\d+)\s*Writing:\s*(\d+)\s*Waiting:\s*(\d+)/', $line, $matches)) {
                $data['reading'] = intval($matches[1]);
                $data['writing'] = intval($matches[2]);
                $data['waiting'] = intval($matches[3]);
            }
        }
        
        $data['qps'] = $this->calculateQPS($data['requests_total']);
    }
    
    private function calculateQPS(int $requestsTotal): float {
        static $lastRequests = 0;
        static $lastTime = null;
        
        $now = microtime(true);
        
        if ($lastTime === null) {
            $lastTime = $now;
            $lastRequests = $requestsTotal;
            return 0;
        }
        
        $timeDiff = $now - $lastTime;
        
        if ($timeDiff > 0) {
            $qps = ($requestsTotal - $lastRequests) / $timeDiff;
            $qps = max(0, $qps);
        } else {
            $qps = 0;
        }
        
        $lastTime = $now;
        $lastRequests = $requestsTotal;
        
        return round($qps, 2);
    }
}
