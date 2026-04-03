const API_BASE = 'api';

let tasks = [];
let currentTaskId = null;
let dataRefreshInterval = null;
let chartLoaded = false;
let charts = {};
const chartColors = ['#4caf50', '#2196f3', '#ff9800', '#f44336', '#9c27b0'];

window.isTaskPage = window.isTaskPage || false;

$(document).ready(function() {
    if (isTaskPage) {
        initTaskPage();
    } else {
        initDashboard();
    }
    
    initCollectorStatus();
    
    $('#editTaskForm').on('submit', function(e) {
        e.preventDefault();
        updateTask();
    });
});

function initCollectorStatus() {
    function fetchStatus() {
        $.get(`${API_BASE}/tasks.php?action=monitorStatus`, function(res) {
            if (res.success) {
                const statusEl = $('#monitorCard .monitor-status');
                const toggleBtn = $('#monitorToggle');
                
                statusEl.removeClass('running stopped');
                
                if (res.status === 'running') {
                    statusEl.addClass('running');
                    toggleBtn.html('STOP');
                    toggleBtn.addClass('running');
                } else {
                    statusEl.addClass('stopped');
                    toggleBtn.html('START');
                    toggleBtn.removeClass('running');
                }
            }
        }).fail(function() {
            const statusEl = $('#monitorCard .monitor-status');
            statusEl.find('.status-text').text('Error');
        });
    }
    
    fetchStatus();
    setInterval(fetchStatus, 5000);
    setInterval(loadTasksForSidebar, 5000);
    
    window.fetchMonitorStatus = fetchStatus;
    
    $('#monitorToggle').on('click', function() {
        const btn = $(this);
        if (btn.hasClass('countdown')) return;
        
        const isRunning = btn.hasClass('running');
        const action = isRunning ? 'stopMonitor' : 'startMonitor';
        
        let countdown = 5;
        btn.addClass('countdown').text(countdown);
        
        const countdownInterval = setInterval(() => {
            countdown--;
            if (countdown > 0) {
                btn.text(countdown);
            } else {
                clearInterval(countdownInterval);
                btn.removeClass('countdown');
                fetchStatus();
            }
        }, 1000);
        
        $.get(`${API_BASE}/tasks.php?action=${action}`, function(res) {
            if (!res.success) {
                clearInterval(countdownInterval);
                btn.removeClass('countdown');
                fetchStatus();
                alert(res.error || 'Failed to ' + (isRunning ? 'stop' : 'start') + ' monitor');
            }
        }).fail(function() {
            clearInterval(countdownInterval);
            btn.removeClass('countdown');
            fetchStatus();
            alert('Failed to communicate with server');
        });
    });
}

function initDashboard() {
    loadTasks();
    loadCollectorCounts();
    loadAlertStats();
    loadAlertsForSidebar();
    
    $('#addTaskForm').on('submit', function(e) {
        e.preventDefault();
        createTask();
    });
}

function loadCollectorCounts() {
    $.get(`${API_BASE}/tasks.php?action=types`, function(res) {
        if (res.success && res.types) {
            const systemCount = res.types.system ? Object.keys(res.types.system).length : 0;
            const appCount = res.types.app ? Object.keys(res.types.app).length : 0;
            
            $('#systemCollectors').text(systemCount);
            $('#appCollectors').text(appCount);
        }
    });
}

function loadAlertStats() {
    $.getJSON(`${API_BASE}/alerts.php?action=stats`, function(res) {
        if (res.success) {
            $('#totalAlerts').text(res.total);
            $('#activeAlerts').text(res.enabled);
        }
    });
}

function loadAlertsForSidebar() {
    $.getJSON(`${API_BASE}/alerts.php?action=list`, function(response) {
        if (response.success) {
            renderSidebarAlerts(response.alerts);
        }
    }).fail(function() {
        $('#alertList').html('<div class="no-tasks">Failed to load alerts</div>');
    });
}

function renderSidebarAlerts(alertList) {
    const alertListEl = $('#alertList');
    
    if (alertList.length === 0) {
        alertListEl.html('<div class="no-tasks">No alerts</div>');
        return;
    }
    
    let html = '';
    alertList.forEach(function(alert) {
        const alertId = String(alert.id);
        html += `
            <div class="task-item" data-id="${alertId}">
                <div class="task-info" onclick="viewAlertLogs('${alertId}')">
                    <span class="task-icon">🔔</span>
                    <div class="task-details">
                        <span class="task-name">${escapeHtml(alert.name)}</span>
                        <span class="task-type">${escapeHtml(alert.task_name)}</span>
                        <span class="task-actual-status ${alert.enabled ? 'running' : 'stopped'}">${alert.enabled ? 'Enabled' : 'Disabled'}</span>
                    </div>
                </div>
                <div class="task-actions">
                    <label class="toggle-switch" title="${alert.enabled ? 'Disable' : 'Enable'}" onclick="event.stopPropagation();">
                        <input type="checkbox" ${alert.enabled ? 'checked' : ''} onchange="toggleAlert('${alertId}', this.checked)">
                        <span class="toggle-slider">
                            <span class="toggle-on">ON</span>
                            <span class="toggle-off">OFF</span>
                        </span>
                    </label>
                    <button class="btn-edit" onclick="event.stopPropagation(); editAlert('${alertId}')" title="Edit">✏️</button>
                    <button class="btn-delete" onclick="event.stopPropagation(); deleteAlert('${alertId}')" title="Delete">🗑️</button>
                </div>
            </div>
        `;
    });
    
    alertListEl.html(html);
}

function editAlert(alertId) {
    parent.viewAlert(alertId);
}

let alertLogsRefreshInterval = null;
let currentAlertLogsId = null;
let currentAlertLogsDays = 1;

function viewAlertLogs(alertId) {
    if (alertLogsRefreshInterval) {
        clearInterval(alertLogsRefreshInterval);
    }
    
    localStorage.setItem('openmon_viewingAlertLogs', alertId);
    localStorage.removeItem('openmon_currentAlertId');
    localStorage.removeItem('openmon_currentTaskId');
    localStorage.removeItem('openmon_creatingAlert');
    
    currentAlertLogsId = alertId;
    currentAlertLogsDays = 1;
    
    const mainArea = document.getElementById('mainContentArea');
    mainArea.classList.remove('task-page');
    mainArea.innerHTML = `
        <div class="content-header">
            <h2>Alert Logs</h2>
        </div>
        <div class="alert-logs-container">
            <div class="logs-filter">
                <button class="log-period-btn active" onclick="loadAlertLogs('${alertId}', 1, this)">1 Day</button>
                <button class="log-period-btn" onclick="loadAlertLogs('${alertId}', 7, this)">7 Days</button>
                <button class="log-period-btn" onclick="loadAlertLogs('${alertId}', 14, this)">14 Days</button>
            </div>
            <div id="alertLogsContent"></div>
        </div>
    `;
    loadAlertLogs(alertId, 1);
    
    alertLogsRefreshInterval = setInterval(function() {
        if (currentAlertLogsId) {
            loadAlertLogs(currentAlertLogsId, currentAlertLogsDays);
        }
    }, 10000);
}

function loadAlertLogs(alertId, days, btn) {
    if (btn) {
        document.querySelectorAll('.log-period-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
    }
    
    currentAlertLogsId = alertId;
    currentAlertLogsDays = days;
    
    const content = document.getElementById('alertLogsContent');
    content.innerHTML = '<div class="loading">Loading logs...</div>';
    
    const since = Math.floor(Date.now() / 1000) - (days * 86400);
    
    $.getJSON(`${API_BASE}/alerts.php?action=logs&id=${alertId}&since=${since}&limit=100`, function(res) {
        if (res.success) {
            if (res.logs.length === 0) {
                content.innerHTML = '<div class="empty-state"><p>No alert logs found in the selected period</p></div>';
                return;
            }
            
            let html = '<div class="logs-list">';
            res.logs.forEach(log => {
                const time = new Date(log.triggered_at * 1000).toLocaleString();
                const condition = log.condition_matched ? JSON.parse(log.condition_matched) : null;
                const actionResult = log.action_result ? JSON.parse(log.action_result) : null;
                const isSuppressed = log.suppressed == 1;
                
                html += `
                    <div class="log-item ${isSuppressed ? 'suppressed' : ''}">
                        <div class="log-time">${time}</div>
                        <div class="log-details">
                            ${condition ? `<span class="log-field">${escapeHtml(condition.field)}</span>` : ''}
                            ${condition ? `<span class="log-value">${condition.current_value}</span>` : ''}
                            ${condition ? `<span class="log-type">${escapeHtml(condition.type)}</span>` : ''}
                            ${isSuppressed ? `<span class="log-suppressed">⏸ Suppressed (${log.suppress_count} times)</span>` : ''}
                        </div>
                        <div class="log-action-status">
                            ${isSuppressed ? '⏸ Suppressed' : (actionResult ? (actionResult.sent ? '✅ Sent' : '❌ Failed') : '📝 Logged')}
                        </div>
                    </div>
                `;
            });
            html += '</div>';
            content.innerHTML = html;
        } else {
            content.innerHTML = '<div class="error">Failed to load logs</div>';
        }
    }).fail(function() {
        content.innerHTML = '<div class="error">Failed to load logs</div>';
    });
}

function deleteAlert(alertId) {
    if (!confirm('Are you sure you want to delete this alert?')) return;
    $.ajax({
        url: `${API_BASE}/alerts.php?id=${alertId}`,
        method: 'DELETE',
        success: function(res) {
            if (res.success) {
                loadAlertsForSidebar();
                loadAlertStats();
            } else {
                alert(res.error || 'Failed to delete alert');
            }
        }
    });
}

function toggleAlert(alertId, enabled) {
    $.ajax({
        url: `${API_BASE}/alerts.php?action=toggle&id=${alertId}&enabled=${enabled ? 1 : 0}`,
        method: 'PUT',
        success: function(res) {
            if (res.success) {
                loadAlertsForSidebar();
                loadAlertStats();
            }
        }
    });
}

function initTaskPage() {
    loadTasksForSidebar();
    
    $('#addTaskForm').on('submit', function(e) {
        e.preventDefault();
        createTask();
    });
    
    const savedDateRange = localStorage.getItem('openmon_dateRange');
    if (savedDateRange) {
        $('#dateSelect').val(savedDateRange);
    }
    
    loadData();
    
    const chartJsTimeout = setTimeout(function() {
        if (!chartLoaded) {
            console.warn('Chart.js load timeout, loading data without charts');
            loadData();
        }
    }, 5000);
    
    $.getScript('https://cdn.staticfile.net/Chart.js/3.9.1/chart.min.js')
        .done(function() {
            clearTimeout(chartJsTimeout);
            console.log('Chart.js loaded');
            chartLoaded = true;
            loadData();
        })
        .fail(function() {
            clearTimeout(chartJsTimeout);
            console.warn('Chart.js failed to load, data will display without charts');
        });
    
    dataRefreshInterval = setInterval(function() {
        loadData();
    }, 10000);
    
    if (typeof CURRENT_TASK_TYPE !== 'undefined' && CURRENT_TASK_TYPE === 'phpfpm') {
        loadPhpFpmErrors();
        setInterval(loadPhpFpmErrors, 30000);
    }
}

function loadPhpFpmErrors() {
    const errorList = $('#errorLogList');
    if (!errorList.length) return;
    
    $.get(`${API_BASE}/phpfpm_errors.php?limit=20`, function(res) {
        if (res.success && res.errors && res.errors.length > 0) {
            let html = '';
            res.errors.forEach(function(err) {
                const time = new Date(err.timestamp * 1000).toLocaleString();
                html += `
                    <div class="error-log-item">
                        <div class="error-time">${time}</div>
                        <span class="error-level ${err.level}">${err.level}</span>
                        <span class="error-message">${escapeHtml(err.message)}</span>
                    </div>
                `;
            });
            errorList.html(html);
        } else if (res.success && res.errors && res.errors.length === 0) {
            errorList.html('<div class="error-log-empty">No errors found</div>');
        } else {
            errorList.html('<div class="error-log-empty">Unable to load errors</div>');
        }
    }).fail(function() {
        errorList.html('<div class="error-log-empty">Unable to load errors</div>');
    });
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function loadTasks() {
    $.getJSON(`${API_BASE}/tasks.php`, function(response) {
        if (response.success) {
            tasks = response.tasks;
            renderTasks();
            updateStats();
        }
    }).fail(function() {
        showError('Failed to load tasks');
    });
}

function loadTasksForSidebar() {
    $.getJSON(`${API_BASE}/tasks.php`, function(response) {
        if (response.success) {
            tasks = response.tasks;
            renderSidebarTasks(response.tasks);
            updateStats();
        }
    }).fail(function() {
        console.error('Failed to load tasks');
    });
}

function renderSidebarTasks(taskList) {
    const taskListEl = $('#taskList');
    
    if (taskList.length === 0) {
        taskListEl.html('<div class="no-tasks">No tasks</div>');
        $('#emptyState').show();
        return;
    }
    
    $('#emptyState').hide();
    
    const typeIcons = {
        gpu: '🎮',
        cpu: '💻',
        memory: '🧠',
        disk: '💾',
        network: '🌐'
    };
    
    let html = '';
    taskList.forEach(task => {
        const taskId = String(task.id);
        const currentIdStr = typeof CURRENT_TASK_ID !== 'undefined' ? String(CURRENT_TASK_ID) : '';
        const isActive = isTaskPage && taskId === currentIdStr;
        const isDesiredRunning = task.status === 'running' || task.status == 0;
        const isActuallyRunning = task.is_running === true || task.actual_status === 'running';
        
        html += `
            <div class="task-item ${isActive ? 'active' : ''}" data-id="${taskId}">
                <div class="task-info" onclick="viewTask('${taskId}')">
                    <span class="task-icon">${typeIcons[task.type] || '📊'}</span>
                    <div class="task-details">
                        <span class="task-name">${escapeHtml(task.name)}</span>
                        <span class="task-type">${task.type.toUpperCase()} • ${task.interval}s</span>
                        <span class="task-actual-status ${isActuallyRunning ? 'running' : 'stopped'}">${isActuallyRunning ? 'Running' : 'Stopped'}</span>
                    </div>
                </div>
                <div class="task-actions">
                    <label class="toggle-switch" title="${isDesiredRunning ? 'Stop' : 'Start'}">
                        <input type="checkbox" ${isDesiredRunning ? 'checked' : ''} onchange="toggleTask('${taskId}')">
                        <span class="toggle-slider">
                            <span class="toggle-on">ON</span>
                            <span class="toggle-off">OFF</span>
                        </span>
                    </label>
                    <button class="btn-edit" onclick="event.stopPropagation(); editTask('${taskId}')" title="Edit">✏️</button>
                    <button class="btn-delete" onclick="event.stopPropagation(); deleteTask('${taskId}')" title="Delete">🗑️</button>
                </div>
            </div>
        `;
    });
    
    taskListEl.html(html);
}

function renderTasks() {
    const taskList = $('#taskList');
    
    if (tasks.length === 0) {
        taskList.html('<div class="no-tasks">No tasks</div>');
        return;
    }
    
    const typeIcons = {
        gpu: '🎮',
        cpu: '💻',
        memory: '🧠',
        disk: '💾',
        network: '🌐'
    };
    
    let html = '';
    tasks.forEach(task => {
        const taskId = String(task.id);
        const isDesiredRunning = task.status === 'running' || task.status == 0;
        const isActuallyRunning = task.is_running === true || task.actual_status === 'running';
        const isActive = taskId === String(currentTaskId);
        
        html += `
            <div class="task-item ${isActive ? 'active' : ''}" data-id="${taskId}">
                <div class="task-info" onclick="viewTask('${taskId}')">
                    <span class="task-icon">${typeIcons[task.type] || '📊'}</span>
                    <div class="task-details">
                        <span class="task-name">${escapeHtml(task.name)}</span>
                        <span class="task-type">${task.type.toUpperCase()} • ${task.interval}s</span>
                        <span class="task-actual-status ${isActuallyRunning ? 'running' : 'stopped'}">${isActuallyRunning ? 'Running' : 'Stopped'}</span>
                    </div>
                </div>
                <div class="task-actions">
                    <label class="toggle-switch" title="${isDesiredRunning ? 'Stop' : 'Start'}">
                        <input type="checkbox" ${isDesiredRunning ? 'checked' : ''} onchange="toggleTask('${taskId}')">
                        <span class="toggle-slider">
                            <span class="toggle-on">ON</span>
                            <span class="toggle-off">OFF</span>
                        </span>
                    </label>
                    <button class="btn-edit" onclick="event.stopPropagation(); editTask('${taskId}')" title="Edit">✏️</button>
                    <button class="btn-delete" onclick="event.stopPropagation(); deleteTask('${taskId}')" title="Delete">🗑️</button>
                </div>
            </div>
        `;
    });
    
    taskList.html(html);
    
    if (tasks.length === 0) {
        $('#emptyState').show();
    } else {
        $('#emptyState').hide();
    }
}

function updateStats() {
    const total = tasks.length;
    const running = tasks.filter(t => t.actual_status === 'running' || t.is_running === true).length;
    const stopped = total - running;
    
    $('#totalTasks').text(total);
    $('#runningTasks').text(running);
    $('#stoppedTasks').text(stopped);
}

function viewTask(taskId) {
    localStorage.setItem('openmon_currentTaskId', taskId);
    showTaskFrame(taskId);
}

let dataLoading = false;
let currentDataRequest = null;

function loadData() {
    if (!isTaskPage) return;
    if (dataLoading) return;
    
    dataLoading = true;
    
    const dateRange = $('#dateSelect').val();
    
    let aggregate = '';
    if (dateRange === 'today' || dateRange === 'yesterday') {
        aggregate = 'hourly';
    } else if (dateRange === '7d' || dateRange === '14d') {
        aggregate = 'daily';
    }
    
    let params = `task_id=${CURRENT_TASK_ID}&date=${dateRange}`;
    if (aggregate) params += `&aggregate=${aggregate}`;
    
    console.log('Loading data with params:', params);
    $('#loadingData').show();
    
    if (currentDataRequest) {
        currentDataRequest.abort();
    }
    
    currentDataRequest = $.ajax({
        url: `${API_BASE}/data.php?${params}`,
        dataType: 'json',
        timeout: 30000,
        success: function(response) {
            console.log('Data response:', response);
            $('#loadingData').hide();
            
            if (response.success) {
                updateStatsDisplay(response.stats);
                updateCharts(response.data, dateRange);
            } else {
                console.error('Failed to load data:', response.error);
                $('#mainContent').html(`
                    <div class="error-message">
                        <p>Error: ${response.error || 'Failed to load data'}</p>
                    </div>
                `);
            }
        },
        error: function(xhr, status, error) {
            $('#loadingData').hide();
            if (status === 'abort') return;
            console.error('Failed to load data:', status, error);
            $('#mainContent').html(`
                <div class="error-message">
                    <p>Failed to load data. Check console for details.</p>
                </div>
            `);
        },
        complete: function() {
            dataLoading = false;
            currentDataRequest = null;
        }
    });
}

function onDateRangeChange() {
    const dateRange = $('#dateSelect').val();
    localStorage.setItem('openmon_dateRange', dateRange);
    loadData();
}

function updateStatsDisplay(stats) {
    const statsGrid = $('#statsGrid');
    statsGrid.empty();
    
    if (!stats || Object.keys(stats).length === 0) {
        statsGrid.html('<div class="no-data">No data available</div>');
        return;
    }
    
    const fields = Object.keys(CURRENT_TASK_SCHEMA);
    
    fields.forEach(field => {
        const fieldInfo = CURRENT_TASK_SCHEMA[field];
        const value = stats[field] || {};
        
        statsGrid.append(`
            <div class="stat-card">
                <div class="stat-label">${fieldInfo.name || field} (${fieldInfo.unit || ''})</div>
                <div class="stat-values">
                    <div class="stat-value">
                        <div class="stat-value-label">Avg</div>
                        <div class="stat-value-number" id="avg_${field}">${value.avg !== null ? value.avg : '-'}</div>
                    </div>
                    <div class="stat-value">
                        <div class="stat-value-label">Min</div>
                        <div class="stat-value-number" id="min_${field}">${value.min !== null ? value.min : '-'}</div>
                    </div>
                    <div class="stat-value">
                        <div class="stat-value-label">Max</div>
                        <div class="stat-value-number" id="max_${field}">${value.max !== null ? value.max : '-'}</div>
                    </div>
                </div>
            </div>
        `);
    });
}

function updateCharts(data, dateRange) {
    const chartsGrid = $('#chartsGrid');
    
    if (!data || Object.keys(data).length === 0) {
        chartsGrid.html('<div class="no-data">No chart data available</div>');
        
        Object.values(charts).forEach(chart => {
            if (chart && typeof chart.destroy === 'function') {
                chart.destroy();
            }
        });
        charts = {};
        return;
    }
    
    if (Object.keys(charts).length === 0) {
        chartsGrid.empty();
        
        Object.keys(data).forEach((key, index) => {
            if (key === 'device') return;
            const fieldInfo = CURRENT_TASK_SCHEMA[key];
            chartsGrid.append(`
                <div class="chart-container">
                    <h4>${fieldInfo?.name || key} ${fieldInfo?.unit ? '(' + fieldInfo.unit + ')' : ''}</h4>
                    <canvas id="chart_${key}"></canvas>
                </div>
            `);
        });
    }
    
    Object.entries(data).forEach(([key, dataset], index) => {
        const canvasId = `chart_${key}`;
        const canvas = document.getElementById(canvasId);
        if (!canvas) return;
        
        if (!chartLoaded || typeof Chart === 'undefined') {
            console.warn('Chart.js not loaded, skipping chart render');
            return;
        }
        
        const values = dataset.values.map(v => v === null ? 0 : v);
        const labels = dataset.labels.map(ts => formatTime(ts, dateRange));
        
        if (charts[canvasId]) {
            charts[canvasId].data.labels = labels;
            charts[canvasId].data.datasets[0].data = values;
            charts[canvasId].update();
        } else {
            const ctx = canvas.getContext('2d');
            charts[canvasId] = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: key,
                        data: values,
                        borderColor: chartColors[index % chartColors.length],
                        backgroundColor: chartColors[index % chartColors.length] + '40',
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: true,
                    plugins: {
                        legend: { display: false }
                    },
                    scales: {
                        x: {
                            ticks: { maxTicksLimit: 10, maxRotation: 0 }
                        },
                        y: {
                            beginAtZero: true
                        }
                    }
                }
            });
        }
    });
}

function formatTime(timestamp, dateRange) {
    const date = new Date(timestamp * 1000);
    
    if (dateRange === '7d' || dateRange === '14d') {
        return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }
    
    return date.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
}

function showAddTaskModal() {
    $('#taskName').val('');
    $('#taskType').val('');
    $('#taskDevice').val('');
    $('#taskInterval').val(5);
    $('#deviceSelectGroup').hide();
    $('#taskDevice').closest('.form-group').hide();
    
    const typeSelect = $('#taskType');
    typeSelect.empty();
    typeSelect.append('<option value="">Select type...</option>');
    
    $.get(`${API_BASE}/tasks.php?action=types`, function(res) {
        if (res.success && res.types) {
            if (res.types.system) {
                const systemGroup = $('<optgroup label="System"></optgroup>');
                Object.entries(res.types.system).forEach(([value, label]) => {
                    systemGroup.append(`<option value="${value}">${label}</option>`);
                });
                typeSelect.append(systemGroup);
            }
            if (res.types.app) {
                const appGroup = $('<optgroup label="App"></optgroup>');
                Object.entries(res.types.app).forEach(([value, label]) => {
                    appGroup.append(`<option value="${value}">${label}</option>`);
                });
                typeSelect.append(appGroup);
            }
        }
    });
    
    $('#addTaskModal').show();
}

function closeModal() {
    $('#addTaskModal').hide();
}

function onTypeChange() {
    const type = $('#taskType').val();
    
    if (type) {
        $.getJSON(`${API_BASE}/tasks.php?action=devices&type=${type}`, function(response) {
            if (response.success) {
                const deviceSelect = $('#taskDevice');
                deviceSelect.empty();
                deviceSelect.append('<option value="">All devices</option>');
                
                Object.entries(response.devices).forEach(([id, name]) => {
                    deviceSelect.append(`<option value="${id}">${name}</option>`);
                });
                
                $('#deviceSelectGroup').show();
            }
        });
        
        $.getJSON(`${API_BASE}/tasks.php?action=defaultInterval&type=${type}`, function(response) {
            if (response.success) {
                $('#taskInterval').val(response.interval);
            }
        });
        
        $.getJSON(`${API_BASE}/tasks.php?action=hasDevice&type=${type}`, function(response) {
            if (response.success && response.hasDevice) {
                $('#taskDevice').closest('.form-group').show();
            } else {
                $('#taskDevice').closest('.form-group').hide();
            }
        });
    } else {
        $('#deviceSelectGroup').hide();
    }
}

function createTask() {
    const name = $('#taskName').val();
    const type = $('#taskType').val();
    const interval = parseInt($('#taskInterval').val());
    const device = $('#taskDevice').val();
    
    if (!name || !type) {
        showError('Name and type are required');
        return;
    }
    
    const config = {};
    if (device) {
        if (type === 'gpu') config.gpu_id = parseInt(device);
        else if (type === 'cpu') config.cpu_id = device;
        else if (type === 'disk') config.device = device;
        else if (type === 'network') config.interface = device;
    }
    
    $.ajax({
        url: `${API_BASE}/tasks.php`,
        method: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ name, type, interval, config }),
        success: function(response) {
            if (response.success) {
                closeModal();
                loadTasks();
            } else {
                showError(response.error || 'Failed to create task');
            }
        },
        error: function() {
            showError('Failed to create task');
        }
    });
}

function toggleTask(taskId) {
    const task = tasks.find(t => String(t.id) === String(taskId));
    if (!task) {
        loadTasksForSidebar();
        setTimeout(() => toggleTask(taskId), 100);
        return;
    }
    
    const isRunning = task.status === 'running' || task.status == 0;
    const action = isRunning ? 'stop' : 'start';
    const oldStatus = task.status;
    
    task.status = action === 'start' ? 'running' : 'stopped';
    
    const toggleInput = document.querySelector(`.task-item[data-id="${taskId}"] .toggle-switch input`);
    if (toggleInput) {
        toggleInput.disabled = true;
    }
    
    $.ajax({
        url: `${API_BASE}/tasks.php?action=${action}&id=${taskId}`,
        method: 'GET',
        success: function(response) {
            if (!response.success) {
                task.status = oldStatus;
                loadTasksForSidebar();
                showError(response.error || `Failed to ${action} task`);
            }
        },
        error: function(xhr, status, error) {
            task.status = oldStatus;
            loadTasksForSidebar();
            showError(`Failed to ${action} task: ${error}`);
        }
    });
}

function editTask(taskId) {
    $.getJSON(`${API_BASE}/tasks.php`, function(response) {
        if (response.success) {
            const task = response.tasks.find(t => String(t.id) === String(taskId));
            if (!task) return;
            
            $('#editTaskId').val(task.id);
            $('#editTaskName').val(task.name);
            $('#editTaskInterval').val(task.interval);
            
            const config = task.config || {};
            
            $.getJSON(`${API_BASE}/tasks.php?action=devices&type=${task.type}`, function(devResponse) {
                if (devResponse.success) {
                    const deviceSelect = $('#editTaskDevice');
                    deviceSelect.empty();
                    deviceSelect.append('<option value="">All devices</option>');
                    
                    Object.entries(devResponse.devices).forEach(([id, name]) => {
                        deviceSelect.append(`<option value="${id}">${name}</option>`);
                    });
                    
                    let deviceValue = '';
                    if (task.type === 'gpu') deviceValue = config.gpu_id;
                    else if (task.type === 'cpu') deviceValue = config.cpu_id;
                    else if (task.type === 'disk') deviceValue = config.device;
                    else if (task.type === 'network') deviceValue = config.interface;
                    
                    if (deviceValue !== undefined && deviceValue !== null) {
                        deviceSelect.val(String(deviceValue));
                        $('#editDeviceSelectGroup').show();
                    } else {
                        $('#editDeviceSelectGroup').hide();
                    }
                }
            });
            
            $('#editTaskModal').show();
        }
    });
}

function closeEditModal() {
    $('#editTaskModal').hide();
}

function updateTask() {
    const taskId = $('#editTaskId').val();
    const name = $('#editTaskName').val();
    const interval = parseInt($('#editTaskInterval').val());
    const device = $('#editTaskDevice').val();
    
    if (!name) {
        showError('Name is required');
        return;
    }
    
    const taskType = isTaskPage ? CURRENT_TASK_TYPE : tasks.find(t => String(t.id) === String(taskId))?.type;
    
    const config = {};
    if (device) {
        if (taskType === 'gpu') config.gpu_id = parseInt(device);
        else if (taskType === 'cpu') config.cpu_id = device;
        else if (taskType === 'disk') config.device = device;
        else if (taskType === 'network') config.interface = device;
    }
    
    $.ajax({
        url: `${API_BASE}/tasks.php?id=${taskId}`,
        method: 'PUT',
        contentType: 'application/json',
        data: JSON.stringify({ name, interval, config }),
        success: function(response) {
            if (response.success) {
                closeEditModal();
                if (isTaskPage) {
                    location.reload();
                } else {
                    loadTasks();
                }
            } else {
                showError(response.error || 'Failed to update task');
            }
        },
        error: function() {
            showError('Failed to update task');
        }
    });
}

function deleteTask(taskId) {
    if (!confirm('Are you sure you want to delete this task?')) {
        return;
    }
    
    $.ajax({
        url: `${API_BASE}/tasks.php?id=${taskId}`,
        method: 'DELETE',
        success: function(response) {
            if (response.success) {
                if (isTaskPage && String(currentTaskId) === String(taskId)) {
                    window.location.href = 'index.php';
                }
                loadTasks();
            } else {
                showError(response.error || 'Failed to delete task');
            }
        },
        error: function() {
            showError('Failed to delete task');
        }
    });
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function showError(message) {
    alert(message);
}