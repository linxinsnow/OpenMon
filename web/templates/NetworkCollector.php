<?php
require_once __DIR__ . '/BaseCollector.php';

class NetworkCollector extends BaseCollector {
    private ?string $targetInterface = null;
    private array $prevStats = [];
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
        $this->targetInterface = $config['interface'] ?? null;
    }
    
    public function getType(): string {
        return 'network';
    }
    
    public function getSchema(): array {
        return [
            'interface' => 'TEXT',
            'rx_bytes_per_sec' => 'REAL',
            'tx_bytes_per_sec' => 'REAL',
            'rx_packets_per_sec' => 'REAL',
            'tx_packets_per_sec' => 'REAL',
            'rx_errors' => 'INTEGER',
            'tx_errors' => 'INTEGER',
            'rx_dropped' => 'INTEGER',
            'tx_dropped' => 'INTEGER',
            'tcp_established' => 'INTEGER',
            'tcp_timewait' => 'INTEGER',
            'tcp_closewait' => 'INTEGER',
            'tcp_synsent' => 'INTEGER',
            'tcp_synrecv' => 'INTEGER',
            'tcp_finwait1' => 'INTEGER',
            'tcp_finwait2' => 'INTEGER',
            'tcp_closing' => 'INTEGER',
            'tcp_lastack' => 'INTEGER',
            'tcp_listen' => 'INTEGER',
            'tcp_closed' => 'INTEGER',
            'tcp_connections' => 'INTEGER',
            'tcp_in_segs' => 'INTEGER',
            'tcp_out_segs' => 'INTEGER',
            'tcp_retrans' => 'INTEGER',
            'tcp_in_errs' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $interfaces = [];
        
        $content = file_get_contents('/proc/net/dev');
        if ($content) {
            $lines = explode("\n", $content);
            foreach ($lines as $line) {
                if (strpos($line, ':') === false) continue;
                
                $parts = explode(':', $line, 2);
                $interface = trim($parts[0]);
                
                if (!in_array($interface, ['lo', 'docker0', 'veth', 'br-']) && 
                    !preg_match('/^(docker|br-|veth|virbr)/', $interface)) {
                    $interfaces[$interface] = $interface;
                }
            }
        }
        
        return $interfaces;
    }
    
    protected function collect(): ?array {
        $currentStats = $this->getInterfaceStats();
        if ($currentStats === null) {
            return null;
        }
        
        $tcpStats = $this->getTcpStats();
        
        $collectionTime = microtime(true);
        
        if (!empty($this->prevStats) && isset($this->prevStats['time'])) {
            $timeDiff = $collectionTime - $this->prevStats['time'];
            if ($timeDiff > 0) {
                $result = [];
                
                foreach ($currentStats as $interface => $stats) {
                    if ($this->targetInterface !== null && $interface !== $this->targetInterface) {
                        continue;
                    }
                    
                    $prev = $this->prevStats['interfaces'][$interface] ?? null;
                    if ($prev === null) continue;
                    
                    $rxBytesDiff = $stats['rx_bytes'] - $prev['rx_bytes'];
                    $txBytesDiff = $stats['tx_bytes'] - $prev['tx_bytes'];
                    $rxPacketsDiff = $stats['rx_packets'] - $prev['rx_packets'];
                    $txPacketsDiff = $stats['tx_packets'] - $prev['tx_packets'];
                    
                    $result = [
                        'interface' => $interface,
                        'rx_bytes_per_sec' => round($rxBytesDiff / $timeDiff / 1024 / 1024, 2),
                        'tx_bytes_per_sec' => round($txBytesDiff / $timeDiff / 1024 / 1024, 2),
                        'rx_packets_per_sec' => round($rxPacketsDiff / $timeDiff, 1),
                        'tx_packets_per_sec' => round($txPacketsDiff / $timeDiff, 1),
                        'rx_errors' => intval($stats['rx_errors'] - $prev['rx_errors']),
                        'tx_errors' => intval($stats['tx_errors'] - $prev['tx_errors']),
                        'rx_dropped' => intval($stats['rx_dropped'] - $prev['rx_dropped']),
                        'tx_dropped' => intval($stats['tx_dropped'] - $prev['tx_dropped']),
                        'tcp_established' => $tcpStats['established'] ?? 0,
                        'tcp_timewait' => $tcpStats['timewait'] ?? 0,
                        'tcp_closewait' => $tcpStats['closewait'] ?? 0,
                        'tcp_synsent' => $tcpStats['synsent'] ?? 0,
                        'tcp_synrecv' => $tcpStats['synrecv'] ?? 0,
                        'tcp_finwait1' => $tcpStats['finwait1'] ?? 0,
                        'tcp_finwait2' => $tcpStats['finwait2'] ?? 0,
                        'tcp_closing' => $tcpStats['closing'] ?? 0,
                        'tcp_lastack' => $tcpStats['lastack'] ?? 0,
                        'tcp_listen' => $tcpStats['listen'] ?? 0,
                        'tcp_closed' => $tcpStats['closed'] ?? 0,
                        'tcp_connections' => $tcpStats['connections'] ?? 0,
                        'tcp_in_segs' => $tcpStats['in_segs'] ?? 0,
                        'tcp_out_segs' => $tcpStats['out_segs'] ?? 0,
                        'tcp_retrans' => $tcpStats['retrans_segs'] ?? 0,
                        'tcp_in_errs' => $tcpStats['in_errs'] ?? 0
                    ];
                }
                
                $this->prevStats = [
                    'time' => $collectionTime,
                    'interfaces' => $currentStats
                ];
                
                return $result ?: null;
            }
        }
        
        $this->prevStats = [
            'time' => $collectionTime,
            'interfaces' => $currentStats
        ];
        
        return null;
    }
    
    private function getTcpStats(): array {
        $stats = [
            'established' => 0,
            'timewait' => 0,
            'closewait' => 0,
            'synsent' => 0,
            'synrecv' => 0,
            'finwait1' => 0,
            'finwait2' => 0,
            'closing' => 0,
            'lastack' => 0,
            'listen' => 0,
            'closed' => 0,
            'connections' => 0,
            'in_segs' => 0,
            'out_segs' => 0,
            'retrans_segs' => 0,
            'in_errs' => 0
        ];
        
        $ssCmd = trim(shell_exec('which ss') ?? '');
        $netstatCmd = trim(shell_exec('which netstat') ?? '');
        
        if ($ssCmd) {
            $connOutput = shell_exec('ss -tan state established 2>/dev/null | wc -l');
            if ($connOutput) {
                $stats['established'] = intval(trim($connOutput)) - 1;
                if ($stats['established'] < 0) $stats['established'] = 0;
            }
            
            $states = [
                'time-wait' => 'timewait',
                'close-wait' => 'closewait',
                'syn-sent' => 'synsent',
                'syn-recv' => 'synrecv',
                'fin-wait-1' => 'finwait1',
                'fin-wait-2' => 'finwait2',
                'closing' => 'closing',
                'last-ack' => 'lastack',
                'listen' => 'listen',
                'closed' => 'closed'
            ];
            
            foreach ($states as $state => $key) {
                $output = shell_exec("ss -tan state $state 2>/dev/null | wc -l");
                if ($output) {
                    $count = intval(trim($output)) - 1;
                    if ($count > 0) {
                        $stats[$key] = $count;
                    }
                }
            }
        } elseif ($netstatCmd) {
            $connOutput = shell_exec('netstat -tan 2>/dev/null | grep ESTABLISHED | wc -l');
            if ($connOutput) {
                $stats['established'] = intval(trim($connOutput));
            }
            
            $states = ['TIME-WAIT' => 'timewait', 'CLOSE-WAIT' => 'closewait', 'LISTEN' => 'listen'];
            foreach ($states as $state => $key) {
                $output = shell_exec("netstat -tan 2>/dev/null | grep '$state' | wc -l");
                if ($output) {
                    $stats[$key] = intval(trim($output));
                }
            }
        } else {
            $tcpOutput = file_exists('/proc/net/tcp') ? file_get_contents('/proc/net/tcp') : '';
            if ($tcpOutput) {
                $lines = explode("\n", $tcpOutput);
                foreach ($lines as $line) {
                    if (preg_match('/^\s*\d+:\s+[0-9A-F]+:[0-9A-F]+\s+[0-9A-F]+:[0-9A-F]+/', $line)) {
                        $parts = preg_split('/\s+/', $line);
                        if (count($parts) >= 4) {
                            $state = hexdec($parts[3]);
                            if ($state === 1) $stats['established']++;
                            elseif ($state === 6) $stats['timewait']++;
                            elseif ($state === 8) $stats['closewait']++;
                            elseif ($state === 7) $stats['listen']++;
                        }
                    }
                }
            }
            
            $tcp6Output = file_exists('/proc/net/tcp6') ? file_get_contents('/proc/net/tcp6') : '';
            if ($tcp6Output) {
                $lines = explode("\n", $tcp6Output);
                foreach ($lines as $line) {
                    if (preg_match('/^\s*\d+:\s+[0-9A-F]+:[0-9A-F]+\s+[0-9A-F]+:[0-9A-F]+/', $line)) {
                        $parts = preg_split('/\s+/', $line);
                        if (count($parts) >= 4) {
                            $state = hexdec($parts[3]);
                            if ($state === 1) $stats['established']++;
                            elseif ($state === 6) $stats['timewait']++;
                            elseif ($state === 8) $stats['closewait']++;
                            elseif ($state === 7) $stats['listen']++;
                        }
                    }
                }
            }
        }
        
        $stats['connections'] = $stats['established'] + $stats['timewait'] + $stats['closewait'] + 
                                  $stats['synsent'] + $stats['synrecv'] + $stats['finwait1'] + 
                                  $stats['finwait2'] + $stats['closing'] + $stats['lastack'] + $stats['listen'];
        
        $snmpOutput = file_get_contents('/proc/net/snmp');
        if ($snmpOutput) {
            $lines = explode("\n", $snmpOutput);
            foreach ($lines as $line) {
                if (strpos($line, 'Tcp:') === 0 && strlen($line) > 50) {
                    $parts = preg_split('/\s+/', $line);
                    if (count($parts) >= 15) {
                        $stats['in_segs'] = intval($parts[10] ?? 0);
                        $stats['out_segs'] = intval($parts[11] ?? 0);
                        $stats['retrans_segs'] = intval($parts[12] ?? 0);
                        $stats['in_errs'] = intval($parts[13] ?? 0);
                    }
                }
            }
        }
        
        return $stats;
    }
    
    private function getInterfaceStats(): ?array {
        $content = file_get_contents('/proc/net/dev');
        if (!$content) return null;
        
        $interfaces = [];
        $lines = explode("\n", $content);
        
        foreach ($lines as $line) {
            if (strpos($line, ':') === false) continue;
            
            $parts = explode(':', $line, 2);
            $interface = trim($parts[0]);
            
            $fields = preg_split('/\s+/', trim($parts[1]));
            
            $interfaces[$interface] = [
                'rx_bytes' => intval($fields[0] ?? 0),
                'rx_packets' => intval($fields[1] ?? 0),
                'rx_errors' => intval($fields[2] ?? 0),
                'rx_dropped' => intval($fields[3] ?? 0),
                'tx_bytes' => intval($fields[8] ?? 0),
                'tx_packets' => intval($fields[9] ?? 0),
                'tx_errors' => intval($fields[10] ?? 0),
                'tx_dropped' => intval($fields[11] ?? 0)
            ];
        }
        
        return $interfaces;
    }
}
