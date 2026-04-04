# OpenMon

A modular system monitoring application with support for GPU, CPU, Memory, Disk, Network, and various application monitoring. Features a centralized alert system with configurable conditions, actions, and fatigue control.

> **Built with [OpenCode](https://opencode.ai)** — This entire project was developed using AI assistance through OpenCode. From architecture design to implementation, every line of code was written interactively with natural language prompts.

## Features

- **Multi-type Monitoring**: Support for System (GPU, CPU, Memory, Disk, Network) and App (PHP-FPM, Nginx, Emby, Llama.cpp, MariaDB, Docker) monitoring
- **Auto-discovery**: New collectors are automatically discovered by adding template files
- **Task Management**: Create, edit, start, and stop monitoring tasks via web interface
- **Process-based Collection**: Each monitoring task runs as an independent background process
- **Alert System**: Configurable alerts with absolute, YoY, and MoM conditions
- **Alert Actions**: Email, HTTP Webhook, or Log Only notifications
- **Fatigue Control**: Window-based or cooldown-based alert suppression with aggregated logging
- **User Authentication**: Multi-user system with role-based access control
- **Data Visualization**: Real-time charts and statistics with Chart.js
- **Configurable Intervals**: Adjust collection interval per task (1-3600 seconds)
- **Device Selection**: Some collectors support device selection (GPU, CPU, Disk, Network), others don't (Memory, PHP-FPM, Nginx, etc.)

## Requirements

- PHP 7.4+ with MySQL extension and `pcntl` extension
- jQuery 3.6+
- Chart.js 3.9+
- For GPU monitoring: `rocm-smi` command
- For CPU temperature: `lm-sensors` (`sensors` command)

## Installation
<img width="685" height="421" alt="image" src="https://github.com/user-attachments/assets/1e1c36f7-cc9a-4d25-93d3-cff31784c277" />
<img width="572" height="577" alt="image" src="https://github.com/user-attachments/assets/d7fbd9a7-0a9f-4579-b49f-da8a4654bbee" />

### CLI Installation

1. Navigate to the web directory:
   ```bash
   cd /path/to/OpenMon/web
   ```

2. Run the installer:
   ```bash
   php install.php
   ```
   
   The installer will prompt for:
   - MySQL Host (default: localhost)
   - MySQL Port (default: 3306)
   - MySQL Username
   - MySQL Password
   - Database Name (default: openmon)
   - Admin Username (default: admin)
   - Admin Password (min 6 characters)

3. Start the background monitor service:
   ```bash
   nohup php monitor.php > /dev/null 2>&1 &
   ```

4. Configure your web server to point to the `web` directory

### Uninstallation

To remove all data and stop all processes:

```bash
php install.php --uninstall
```

This will:
- Stop the monitor process and all collector processes
- Drop all data tables (including per-task data tables)
- Remove the database configuration file
- Keep collector templates intact

## Usage

### Web Interface
<img width="2559" height="1048" alt="image" src="https://github.com/user-attachments/assets/0cb5709b-27a5-40a9-a1c8-24528cedefc1" />
<img width="2559" height="859" alt="image" src="https://github.com/user-attachments/assets/a1ac824c-737c-44f1-ad04-9bcb57293ef3" />
<img width="2559" height="1278" alt="image" src="https://github.com/user-attachments/assets/a264118a-cbf0-4478-9455-966f3e628b66" />

1. Open the web interface in your browser
2. Login with your admin credentials
3. The dashboard shows task statistics, alert statistics, and monitor status
4. Click "Add Task" to create a monitoring task
5. Select the task type and configure interval/device settings
6. Click the toggle switch to start/stop collecting
7. Click a task name to view its data and charts

### Alert Management
<img width="2559" height="1230" alt="image" src="https://github.com/user-attachments/assets/587e35b3-75ce-4025-b9a5-4d46fd5843cc" />
<img width="1451" height="378" alt="image" src="https://github.com/user-attachments/assets/df76227e-0cb5-457c-817e-b506a0c81fc9" />

1. Click the "+" button in the Alerts sidebar to create an alert
2. Select the monitored task
3. Add conditions:
   - **Absolute**: Trigger when a field exceeds a threshold value
   - **YoY** (Year-over-Year): Trigger when deviation from same period exceeds a percentage
   - **MoM** (Month-over-Month): Trigger when deviation from previous period exceeds a percentage
4. Configure actions:
   - **Log Only**: Record the trigger without notification (default)
   - **Email**: Send email via SMTP
   - **HTTP Webhook**: POST/PUT/GET to a URL
5. Set fatigue control:
   - **Window mode**: Suppress after N triggers within a time window
   - **Cooldown mode**: Suppress for a duration after the first trigger

### Alert Logs
<img width="2559" height="630" alt="image" src="https://github.com/user-attachments/assets/10e3c48d-8399-4342-8f0d-c4f9e4570137" />

Click an alert name in the sidebar to view its trigger history. Logs auto-refresh every 10 seconds. Suppressed alerts show an aggregated count (e.g., "Suppressed (5 times)").

### Admin CLI Commands

Run from the `web` directory:

```bash
# Create user
php admin.php create-user <username> <password> [--admin]

# List users
php admin.php list-users

# Delete user
php admin.php delete-user <user_id>

# Reset password
php admin.php reset-password <user_id> <new_password>
```

## Project Structure

```
OpenMon/
├── README.md                 # This file
└── web/                      # Web interface
    ├── admin.php             # Admin CLI tool
    ├── alert.php             # Alert create/edit page
    ├── collector.php         # Collection process entry point
    ├── config.php            # Configuration & auto-install check
    ├── db_config.php         # Database configuration (auto-generated)
    ├── index.php             # Main page (sidebar + dashboard)
    ├── install.php           # CLI installer
    ├── login.php             # Login page
    ├── logout.php            # Logout
    ├── monitor.php           # Background service manager + alert evaluator
    ├── view.php              # Task detail page (iframe)
    ├── AlertAction.php       # Alert notification executor
    ├── css/style.css         # Styles
    ├── js/app.js             # Frontend logic
    ├── api/                  # API endpoints
    │   ├── alerts.php        # Alert CRUD + schema + current data + logs
    │   ├── auth.php          # Authentication
    │   ├── data.php          # Data queries
    │   └── tasks.php         # Task management
    ├── templates/            # Collector templates (auto-discovered)
    │   ├── AlertEngine.php   # Alert evaluation engine
    │   ├── BaseCollector.php # Base collector class
    │   ├── CpuCollector.php
    │   ├── DiskCollector.php
    │   ├── DockerCollector.php
    │   ├── EmbyCollector.php
    │   ├── GpuCollector.php
    │   ├── LlamaCppCollector.php
    │   ├── MariaDbCollector.php
    │   ├── MemoryCollector.php
    │   ├── NetworkCollector.php
    │   ├── NginxCollector.php
    │   └── PhpFpmCollector.php
    └── logs/                 # Log files (auto-created)
        ├── monitor.log
        └── task_{id}.log
```

## Architecture

### Monitor Service

The `monitor.php` process is the central orchestrator:

1. **Task Sync**: Checks every 5 seconds if collectors should be started/stopped based on desired status
2. **Alert Evaluation**: Reads latest data from each task's table and passes it to `AlertEngine` for condition evaluation
3. **Process Management**: Starts collector processes via `nohup`, tracks PIDs in the database

### Data Flow

```
Collector Process ──→ Task Data Table (task_data_{id})
                              │
Monitor (every 5s) ───────────┘
         │
    AlertEngine ──→ Evaluate conditions
         │
    AlertAction ──→ Log / Email / Webhook
```

## Adding New Collectors

### Using OpenCode (AI-Assisted)

The easiest way to create a new collector is to use [OpenCode](https://opencode.ai) with a simple prompt. OpenCode understands the project structure and will generate a complete, working collector.

**Example prompts:**

```
请根据templates里面基础模板的内容，增加一个system模板，内容是监控风扇转速
```

```
Add a new collector template for monitoring PostgreSQL database connections and query performance
```

```
Create a Redis collector that monitors memory usage, hit rate, connected clients, and commands per second
```

OpenCode will:
1. Read `BaseCollector.php` and existing collectors for reference
2. Create a new `YourCollector.php` in `templates/` with all required methods
3. Add metadata entries in `view.php` and `api/alerts.php` for proper display names and units
4. Follow the existing code conventions and patterns

### Manual Creation

Create a new file in `templates/` directory:

1. Create `YourCollector.php` extending `BaseCollector`
2. Implement required methods:
   - `getType()` - Returns collector type identifier
   - `getSchema()` - Returns data table schema
   - `detectDevices()` - Returns available devices (or empty array)
   - `collect()` - Returns collected data

3. Optionally configure:
   - `getDefaultInterval()` - Override default interval (default: 5s for system, 10s for app)
   - `getHasDevice()` - Override to return false if collector has no device concept

Example:
```php
<?php
require_once __DIR__ . '/BaseCollector.php';

class MyCollector extends BaseCollector {
    
    public function getType(): string {
        return 'mycollector';
    }
    
    public static function getDefaultInterval(): int {
        return 10;
    }
    
    public static function getHasDevice(): bool {
        return false;
    }
    
    public function getSchema(): array {
        return [
            'metric1' => 'REAL',
            'metric2' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        return [];
    }
    
    protected function collect(): ?array {
        return [
            'metric1' => 100,
            'metric2' => 0.5
        ];
    }
}
```

The collector will be automatically discovered and available in the web interface.

## Monitored Metrics

### System Collectors

#### GPU
- Fan Speed (RPM)
- Temperature (°C)
- Power (W)
- Load (%)
- Memory Usage (%)

#### CPU
- User (%)
- System (%)
- Idle (%)
- I/O Wait (%)
- Steal (%)
- Temperature Tctl (°C) - AMD control temperature
- Temperature Tdie (°C) - AMD actual die temperature
- Load Average (1m, 5m, 15m)

#### Memory
- Total (MB)
- Used (MB)
- Free (MB)
- Available (MB)
- Usage (%)
- Swap Total/Used/Free (MB)

#### Disk
- Read Speed (MB/s)
- Write Speed (MB/s)
- Read IOPS
- Write IOPS
- Utilization (%)

#### Network
- RX Speed (MB/s)
- TX Speed (MB/s)
- RX Packets (/s)
- TX Packets (/s)
- RX/TX Errors

### App Collectors

#### PHP-FPM
- Process Count
- Total CPU (%)
- Total Memory (KB)
- Idle Processes
- Active Processes
- Max Children Reached

#### Nginx
- Process Count
- Total CPU (%)
- Total Memory (KB)
- Total Threads
- QPS (/s)
- Connections Accepted
- Connections Handled
- Total Requests
- Reading/Writing/Waiting

#### Emby
- Process Count
- Total CPU (%)
- Total Memory (KB)
- Emby CPU (%)
- Emby Memory (KB)
- Uptime (seconds)

#### Llama.cpp
- Process Count
- Total CPU (%)
- Total Memory (KB)
- Model Loaded
- Tokens Predicted
- Tokens Eval
- Prompt Eval
- Eval Duration (s)
- Queue Size

#### MariaDB
- Process Count
- Total CPU (%)
- Total Memory (KB)
- Threads Connected
- Threads Running
- Threads Cached
- Queries/sec
- Total Connections
- Max Used Connections
- Key Cache Hit Ratio (%)
- RX/sec (KB/s)
- TX/sec (KB/s)

#### Docker
- Total Containers
- Running Containers
- Paused Containers
- Stopped Containers
- Total CPU (%)
- Total Memory (MB)
- Memory Limit (MB)
- Memory Usage (%)
- Networks
- Volumes

## Data Storage

Each task stores data in a separate MySQL table:
```
task_data_{task_id}
```

Alert data is stored in:
- `alerts` - Alert definitions
- `alert_conditions` - Conditions per alert
- `alert_actions` - Actions per alert
- `alert_logs` - Trigger history (including suppressed entries)
- `alert_data_cache` - Cached data for historical comparisons

## Web Server Configuration

### Apache

```apache
Alias /OpenMon /path/to/OpenMon/web
<Directory /path/to/OpenMon/web>
    Require all granted
    DirectoryIndex index.php
</Directory>
```

### Nginx

```nginx
location /OpenMon/ {
    alias /path/to/OpenMon/web/;
    index index.php;
    try_files $uri $uri/ /index.php?$query_string;
}
```

## Troubleshooting

### Not Installed Error

If you see "OpenMon Not Installed" in the browser:
```bash
php install.php
```

### GPU Not Detected

1. Verify `rocm-smi` is installed and accessible
2. Run `rocm-smi --listactivegpus` to check GPU status
3. Ensure proper permissions to execute rocm-smi

### CPU Temperature Not Showing

1. Install `lm-sensors`: `sensors-detect` then `sensors`
2. Ensure the web server user can execute `sensors`
3. Check collector logs: `web/logs/task_{id}.log`

### Collection Not Starting

1. Check if PHP has permission to execute shell commands
2. Verify the logs directory exists and is writable: `web/logs/`
3. Check the collector log file: `web/logs/task_{id}.log`
4. Ensure the monitor service is running: `ps aux | grep monitor.php`

### Alert Not Triggering

1. Verify the alert is enabled (toggle switch ON)
2. Check that the task is running and producing data
3. Review alert logs for suppressed entries
4. Check monitor.log for evaluation errors

## Security

- All passwords are hashed using PHP's `password_hash()`
- Sessions are properly managed
- SQL queries use prepared statements
- Input is sanitized before use
- CLI-only installer prevents web-based installation attacks

## License

MIT License
