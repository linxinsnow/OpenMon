<?php
require_once __DIR__ . '/BaseCollector.php';

class EmbyCollector extends BaseCollector {
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'emby';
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
            'process_cpu' => 'REAL',
            'process_memory' => 'INTEGER',
            'uptime' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $output = shell_exec('ps aux | grep emby | grep -v grep | grep -v wp');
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
            'process_cpu' => 0,
            'process_memory' => 0,
            'uptime' => 0
        ];
        
        $output = shell_exec('ps aux | grep -i emby | grep -v grep | grep -v wp');
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = preg_split('/\s+/', $line);
                if (count($parts) >= 11) {
                    $data['process_count']++;
                    $data['total_cpu'] += floatval($parts[2]);
                    $data['total_memory'] += intval($parts[5]);
                    
                    if (stripos($line, 'EmbyServer') !== false || stripos($line, 'embyserver') !== false) {
                        $data['process_cpu'] = floatval($parts[2]);
                        $data['process_memory'] = intval($parts[5]);
                        
                        $pid = intval($parts[1]);
                        $data['uptime'] = $this->getProcessUptime($pid);
                    }
                }
            }
        }
        
        return $data;
    }
    
    private function getProcessUptime(int $pid): int {
        if ($pid <= 0) return 0;
        
        $stat = file_exists("/proc/$pid/stat") ? file_get_contents("/proc/$pid/stat") : null;
        if (!$stat) return 0;
        
        $parts = explode(' ', $stat);
        if (count($parts) < 22) return 0;
        
        $starttime = intval($parts[21]);
        $uptime = file_exists('/proc/uptime') ? floatval(explode(' ', file_get_contents('/proc/uptime'))[0]) : 0;
        
        if ($uptime > 0 && $starttime > 0) {
            $clkTck = defined('CLK_TCK') ? CLK_TCK : 100;
            $seconds = $uptime - ($starttime / $clkTck);
            return max(0, intval($seconds));
        }
        
        return 0;
    }
}
