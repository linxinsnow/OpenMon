<?php
require_once __DIR__ . '/BaseCollector.php';

class DockerCollector extends BaseCollector {
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'docker';
    }
    
    public static function getDefaultInterval(): int {
        return 10;
    }
    
    public static function getHasDevice(): bool {
        return false;
    }
    
    public function getSchema(): array {
        return [
            'total_containers' => 'INTEGER',
            'running_containers' => 'INTEGER',
            'paused_containers' => 'INTEGER',
            'stopped_containers' => 'INTEGER',
            'total_cpu' => 'REAL',
            'total_memory' => 'INTEGER',
            'total_memory_limit' => 'INTEGER',
            'memory_usage_percent' => 'REAL',
            'total_networks' => 'INTEGER',
            'total_volumes' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $output = shell_exec('docker info 2>/dev/null');
        if (empty($output)) {
            return [];
        }
        
        $devices = ['default' => 'Default'];
        
        return $devices;
    }
    
    protected function collect(): ?array {
        $data = [
            'total_containers' => 0,
            'running_containers' => 0,
            'paused_containers' => 0,
            'stopped_containers' => 0,
            'total_cpu' => 0,
            'total_memory' => 0,
            'total_memory_limit' => 0,
            'memory_usage_percent' => 0,
            'total_networks' => 0,
            'total_volumes' => 0
        ];
        
        $infoOutput = shell_exec('docker info --format "{{.Containers}}|{{.ContainersRunning}}|{{.ContainersPaused}}|{{.ContainersStopped}}" 2>/dev/null');
        if ($infoOutput) {
            $parts = explode('|', trim($infoOutput));
            if (count($parts) >= 4) {
                $data['total_containers'] = intval($parts[0]);
                $data['running_containers'] = intval($parts[1]);
                $data['paused_containers'] = intval($parts[2]);
                $data['stopped_containers'] = intval($parts[3]);
            }
        }
        
        $networksOutput = shell_exec('docker network ls -q 2>/dev/null | wc -l');
        if ($networksOutput) {
            $data['total_networks'] = intval(trim($networksOutput));
        }
        
        $volumesOutput = shell_exec('docker volume ls -q 2>/dev/null | wc -l');
        if ($volumesOutput) {
            $data['total_volumes'] = intval(trim($volumesOutput));
        }
        
        $statsOutput = shell_exec('docker stats --no-stream --format "{{.CPUPerc}}|{{.MemUsage}}" 2>/dev/null');
        if ($statsOutput) {
            $lines = explode("\n", trim($statsOutput));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = explode('|', $line);
                if (count($parts) >= 2) {
                    $cpu = trim($parts[0]);
                    $mem = trim($parts[1]);
                    
                    if (preg_match('/([\d.]+)%/', $cpu, $matches)) {
                        $data['total_cpu'] += floatval($matches[1]);
                    }
                    
                    if (preg_match('/([\d.]+)\s*([KMGT]i?B)\s*\/\s*([\d.]+)\s*([KMGT]i?B)/', $mem, $matches)) {
                        $memUsed = $this->parseMemory($matches[1], $matches[2]);
                        $memLimit = $this->parseMemory($matches[3], $matches[4]);
                        $data['total_memory'] += $memUsed;
                        $data['total_memory_limit'] += $memLimit;
                    }
                }
            }
        }
        
        if ($data['total_memory_limit'] > 0) {
            $data['memory_usage_percent'] = round(($data['total_memory'] / $data['total_memory_limit']) * 100, 2);
        }
        
        return $data;
    }
    
    private function parseMemory(float $value, string $unit): int {
        $unit = strtoupper($unit);
        $multipliers = [
            'B' => 1,
            'K' => 1024,
            'KB' => 1024,
            'KIB' => 1024,
            'M' => 1024 * 1024,
            'MB' => 1024 * 1024,
            'MIB' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            'GB' => 1024 * 1024 * 1024,
            'GIB' => 1024 * 1024 * 1024,
            'T' => 1024 * 1024 * 1024 * 1024,
            'TB' => 1024 * 1024 * 1024 * 1024,
            'TIB' => 1024 * 1024 * 1024 * 1024
        ];
        
        $unit = rtrim($unit, 'I');
        
        return intval($value * ($multipliers[$unit] ?? 1) / 1024);
    }
}