<?php
require_once __DIR__ . '/BaseCollector.php';

class DiskCollector extends BaseCollector {
    private ?string $targetDevice = null;
    private array $prevStats = [];
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
        $this->targetDevice = $config['device'] ?? null;
    }
    
    public function getType(): string {
        return 'disk';
    }
    
    public function getSchema(): array {
        return [
            'device' => 'TEXT',
            'used' => 'INTEGER',
            'percent' => 'REAL',
            'read_bytes_per_sec' => 'REAL',
            'write_bytes_per_sec' => 'REAL',
            'read_iops' => 'REAL',
            'write_iops' => 'REAL',
            'utilization' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        $devices = [];
        
        $diskStats = file_get_contents('/proc/diskstats');
        if ($diskStats) {
            $lines = explode("\n", $diskStats);
            foreach ($lines as $line) {
                $fields = preg_split('/\s+/', trim($line));
                if (count($fields) >= 3) {
                    $deviceName = $fields[2];
                    if (preg_match('/^(sd[a-z]|nvme\d+n\d+|vd[a-z])/', $deviceName)) {
                        $devices[$deviceName] = $deviceName;
                    }
                }
            }
        }
        
        return $devices;
    }
    
    protected function collect(): ?array {
        $currentStats = $this->getDiskStats();
        if ($currentStats === null) {
            return null;
        }
        
        $collectionTime = microtime(true);
        
        if (!empty($this->prevStats) && isset($this->prevStats['time'])) {
            $timeDiff = $collectionTime - $this->prevStats['time'];
            if ($timeDiff > 0) {
                $result = [];
                
                foreach ($currentStats as $device => $stats) {
                    if ($this->targetDevice !== null && $device !== $this->targetDevice) {
                        continue;
                    }
                    
                    $prev = $this->prevStats['devices'][$device] ?? null;
                    if ($prev === null) continue;
                    
                    $sectorsReadDiff = $stats['sectors_read'] - $prev['sectors_read'];
                    $sectorsWriteDiff = $stats['sectors_written'] - $prev['sectors_written'];
                    $readOpsDiff = $stats['read_ops'] - $prev['read_ops'];
                    $writeOpsDiff = $stats['write_ops'] - $prev['write_ops'];
                    
                    $sectorSize = 512;
                    $readBytesPerSec = ($sectorsReadDiff * $sectorSize) / $timeDiff;
                    $writeBytesPerSec = ($sectorsWriteDiff * $sectorSize) / $timeDiff;
                    $readIops = $readOpsDiff / $timeDiff;
                    $writeIops = $writeOpsDiff / $timeDiff;
                    
                    $ioTimeDiff = $stats['io_time'] - $prev['io_time'];
                    $utilization = min(100, ($ioTimeDiff / ($timeDiff * 1000)) * 100);
                    
                    $capacity = $this->getDiskCapacity($device);
                    
                    $result = [
                        'device' => $device,
                        'used' => isset($capacity['used']) ? round($capacity['used'] / 1024 / 1024 / 1024, 2) : 0,
                        'percent' => $capacity['percent'] ?? 0,
                        'read_bytes_per_sec' => round($readBytesPerSec / 1024 / 1024, 2),
                        'write_bytes_per_sec' => round($writeBytesPerSec / 1024 / 1024, 2),
                        'read_iops' => round($readIops, 1),
                        'write_iops' => round($writeIops, 1),
                        'utilization' => round($utilization, 1)
                    ];
                }
                
                $this->prevStats = [
                    'time' => $collectionTime,
                    'devices' => $currentStats
                ];
                
                return $result ?: null;
            }
        }
        
        $this->prevStats = [
            'time' => $collectionTime,
            'devices' => $currentStats
        ];
        
        return null;
    }
    
    private function getDiskStats(): ?array {
        $content = file_get_contents('/proc/diskstats');
        if (!$content) return null;
        
        $devices = [];
        $lines = explode("\n", $content);
        
        foreach ($lines as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (count($fields) < 14) continue;
            
            $deviceName = $fields[2];
            if (preg_match('/^(sd[a-z]|nvme\d+n\d+|vd[a-z])/', $deviceName)) {
                $devices[$deviceName] = [
                    'sectors_read' => intval($fields[5] ?? 0),
                    'sectors_written' => intval($fields[9] ?? 0),
                    'read_ops' => intval($fields[3] ?? 0),
                    'write_ops' => intval($fields[7] ?? 0),
                    'io_time' => intval($fields[12] ?? 0)
                ];
            }
        }
        
        return $devices;
    }
    
    private function getDiskCapacity(string $device): ?array {
        $mountPoints = $this->getMountPointsForDevice($device);
        
        if (empty($mountPoints)) {
            return null;
        }
        
        $total = 0;
        $free = 0;
        
        foreach ($mountPoints as $mountPoint) {
            $output = [];
            exec("df -B1 " . escapeshellarg($mountPoint) . " 2>/dev/null", $output);
            
            if (count($output) >= 2) {
                $fields = preg_split('/\s+/', trim($output[1]));
                if (count($fields) >= 4) {
                    $total += intval($fields[1]);
                    $free += intval($fields[3]);
                }
            }
        }
        
        if ($total === 0) {
            return null;
        }
        
        $used = $total - $free;
        $percent = round(($used / $total) * 100, 1);
        
        return [
            'used' => $used,
            'percent' => $percent
        ];
    }
    
    private function getMountPointsForDevice(string $device): array {
        $mountPoints = [];
        
        $content = file_get_contents('/proc/mounts');
        if (!$content) return $mountPoints;
        
        $lines = explode("\n", $content);
        $deviceShort = preg_replace('/\d+$/', '', $device);
        
        foreach ($lines as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (count($fields) >= 2) {
                $mountPoint = $fields[1];
                $fsDevice = $fields[0];
                
                if (strpos($fsDevice, '/dev/' . $device) === 0 || 
                    strpos($fsDevice, '/dev/' . $deviceShort) === 0) {
                    if (!in_array($mountPoint, $mountPoints)) {
                        $mountPoints[] = $mountPoint;
                    }
                }
            }
        }
        
        return $mountPoints;
    }
}
