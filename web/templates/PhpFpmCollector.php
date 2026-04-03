<?php
require_once __DIR__ . '/BaseCollector.php';

class PhpFpmCollector extends BaseCollector {
    private ?string $pool = null;
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
        $this->pool = $config['pool'] ?? null;
    }
    
    public function getType(): string {
        return 'phpfpm';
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
            'idle_processes' => 'INTEGER',
            'active_processes' => 'INTEGER',
            'max_children_reached' => 'INTEGER',
            'slow_requests' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $pools = [];
        
        $output = shell_exec('ps aux | grep php-fpm | grep -v grep | awk \'{print $NF}\' | sort -u');
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (preg_match('/php-fpm: pool (\w+)/', $line, $matches)) {
                    $pools[$matches[1]] = $matches[1];
                }
            }
        }
        
        if (empty($pools)) {
            $pools['www'] = 'www';
        }
        
        return $pools;
    }
    
    protected function collect(): ?array {
        $data = [
            'process_count' => 0,
            'total_cpu' => 0,
            'total_memory' => 0,
            'idle_processes' => 0,
            'active_processes' => 0,
            'max_children_reached' => 0,
            'slow_requests' => 0
        ];
        
        $output = shell_exec('ps aux | grep "php-fpm" | grep -v grep');
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = preg_split('/\s+/', $line);
                if (count($parts) >= 11) {
                    $data['process_count']++;
                    $data['total_cpu'] += floatval($parts[2]);
                    $data['total_memory'] += intval($parts[5]);
                    
                    if (strpos($line, 'idle') !== false) {
                        $data['idle_processes']++;
                    }
                    
                    if (preg_match('/(\d+)\s*idle/', $line, $matches)) {
                        $data['idle_processes'] = intval($matches[1]);
                    }
                }
            }
        }
        
        $data['active_processes'] = max(0, $data['process_count'] - $data['idle_processes']);
        
        $statusOutput = shell_exec('curl -s http://127.0.0.1/status?full 2>/dev/null || echo ""');
        if ($statusOutput && strpos($statusOutput, 'max children reached') !== false) {
            preg_match('/(\d+)\s+max children reached/', $statusOutput, $matches);
            if ($matches) {
                $data['max_children_reached'] = intval($matches[1]);
            }
        }
        
        return $data;
    }
    
    private function average(array $values): float {
        $values = array_filter($values, fn($v) => $v !== null);
        return empty($values) ? 0 : array_sum($values) / count($values);
    }
}
