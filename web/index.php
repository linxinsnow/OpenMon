<?php
require_once __DIR__ . '/config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OpenMon</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
</head>
<body>
    <div class="app">
        <aside class="sidebar">
            <div class="sidebar-header">
                <h1 onclick="showDashboard()">OpenMon</h1>
                <div class="user-info">
                    <span id="username"><?= htmlspecialchars($_SESSION['username']) ?></span>
                    <a href="logout.php" class="btn-logout">Logout</a>
                </div>
            </div>
            
            <div class="sidebar-content">
                <div class="sidebar-section">
                    <div class="section-header" data-section="tasks" onclick="toggleSection(this)">
                        <div class="section-title">
                            <span class="section-arrow">▼</span>
                            <span>Tasks</span>
                        </div>
                        <button class="btn-add-small" onclick="event.stopPropagation(); showAddTaskModal()">+</button>
                    </div>
                    <div class="task-list" id="taskList">
                        <div class="loading">Loading tasks...</div>
                    </div>
                </div>
                
                <div class="sidebar-section">
                    <div class="section-header" data-section="alerts" onclick="toggleSection(this)">
                        <div class="section-title">
                            <span class="section-arrow">▼</span>
                            <span>Alerts</span>
                        </div>
                        <button class="btn-add-small" onclick="event.stopPropagation(); showAddAlertPage()">+</button>
                    </div>
                    <div class="task-list" id="alertList">
                        <div class="loading">Loading alerts...</div>
                    </div>
                </div>
            </div>
        </aside>
        
        <main class="main-content" id="mainContentArea">
            <div id="mainContent">
                <div id="defaultContent">
                    <div class="content-header">
                        <h2 id="pageTitle">Dashboard</h2>
                    </div>
                    
                    <div class="dashboard">
                        <div class="stat-card monitor-card" id="monitorCard">
                            <div class="monitor-status">
                                <span class="status-indicator"></span>
                                <span class="status-text">Monitor</span>
                            </div>
                            <div class="monitor-actions">
                                <button class="btn-toggle" id="monitorToggle">START</button>
                            </div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value" id="totalTasks">0</div>
                            <div class="stat-label">Total Tasks</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value" id="runningTasks">0</div>
                            <div class="stat-label">Running</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value" id="stoppedTasks">0</div>
                            <div class="stat-label">Stopped</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value" id="totalAlerts">0</div>
                            <div class="stat-label">Total Alerts</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value" id="activeAlerts">0</div>
                            <div class="stat-label">Active Alerts</div>
                        </div>
                    </div>
                    
                    <div class="empty-state" id="emptyState">
                        <div class="empty-icon">📊</div>
                        <h3>No tasks yet</h3>
                        <p>Click "Add Task" to create your first monitoring task.</p>
                    </div>
                </div>
            </div>
        </main>
    </div>
    
    <div class="modal" id="addTaskModal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>Add Task</h3>
                <button class="btn-close" onclick="closeModal()">&times;</button>
            </div>
            
            <form id="addTaskForm">
                <div class="form-group">
                    <label for="taskName">Task Name</label>
                    <input type="text" id="taskName" name="name" required placeholder="My GPU Monitor">
                </div>
                
                <div class="form-group">
                    <label for="taskType">Type</label>
                    <select id="taskType" name="type" required onchange="onTypeChange()">
                        <option value="">Select type...</option>
                    </select>
                </div>
                
                <div class="form-group" id="deviceSelectGroup" style="display: none;">
                    <label for="taskDevice">Device</label>
                    <select id="taskDevice" name="device">
                        <option value="">All devices</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="taskInterval">Interval (seconds)</label>
                    <input type="number" id="taskInterval" name="interval" value="5" min="1" max="3600">
                </div>
                
                <div class="form-actions">
                    <button type="button" class="btn-secondary" onclick="closeModal()">Cancel</button>
                    <button type="submit" class="btn-primary">Create</button>
                </div>
            </form>
        </div>
    </div>
    
    <div class="modal" id="editTaskModal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>Edit Task</h3>
                <button class="btn-close" onclick="closeEditModal()">&times;</button>
            </div>
            
            <form id="editTaskForm">
                <input type="hidden" id="editTaskId" name="id">
                
                <div class="form-group">
                    <label for="editTaskName">Task Name</label>
                    <input type="text" id="editTaskName" name="name" required>
                </div>
                
                <div class="form-group">
                    <label for="editTaskInterval">Interval (seconds)</label>
                    <input type="number" id="editTaskInterval" name="interval" min="1" max="3600">
                </div>
                
                <div class="form-group" id="editDeviceSelectGroup" style="display: none;">
                    <label for="editTaskDevice">Device</label>
                    <select id="editTaskDevice" name="device">
                        <option value="">All devices</option>
                    </select>
                </div>
                
                <div class="form-actions">
                    <button type="button" class="btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <script src="js/app.js"></script>
    <script>
        let currentTab = 'tasks';
        let defaultContentHtml = '';
        
        function initPageState() {
            defaultContentHtml = document.getElementById('defaultContent').innerHTML;
            
            const currentTaskId = localStorage.getItem('openmon_currentTaskId');
            const viewingAlertLogs = localStorage.getItem('openmon_viewingAlertLogs');
            const currentAlertId = localStorage.getItem('openmon_currentAlertId');
            const isCreatingAlert = localStorage.getItem('openmon_creatingAlert');
            
            if (currentTaskId) {
                showTaskFrame(currentTaskId);
            } else if (viewingAlertLogs) {
                viewAlertLogs(viewingAlertLogs);
            } else if (currentAlertId) {
                viewAlert(currentAlertId);
            } else if (isCreatingAlert === 'true') {
                showAddAlertPage();
            } else {
                showDashboard(false);
            }
            
            setTimeout(loadCollapsedSections, 100);
        }
        
        function loadCollapsedSections() {
            const collapsed = JSON.parse(localStorage.getItem('openmon_collapsedSections') || '[]');
            collapsed.forEach(function(section) {
                const header = document.querySelector(`.sidebar-section .section-header[data-section="${section}"]`);
                if (header) {
                    const list = header.parentElement.querySelector('.task-list');
                    const arrow = header.querySelector('.section-arrow');
                    list.style.display = 'none';
                    arrow.classList.add('collapsed');
                }
            });
        }
        
        function toggleSection(header) {
            const section = header.parentElement;
            const list = section.querySelector('.task-list');
            const arrow = header.querySelector('.section-arrow');
            const sectionName = header.getAttribute('data-section');
            
            if (list.style.display === 'none') {
                list.style.display = 'block';
                arrow.classList.remove('collapsed');
                const collapsed = JSON.parse(localStorage.getItem('openmon_collapsedSections') || '[]');
                localStorage.setItem('openmon_collapsedSections', JSON.stringify(collapsed.filter(s => s !== sectionName)));
            } else {
                list.style.display = 'none';
                arrow.classList.add('collapsed');
                const collapsed = JSON.parse(localStorage.getItem('openmon_collapsedSections') || '[]');
                if (!collapsed.includes(sectionName)) {
                    collapsed.push(sectionName);
                }
                localStorage.setItem('openmon_collapsedSections', JSON.stringify(collapsed));
            }
        }
        
        function showTaskFrame(taskId) {
            localStorage.setItem('openmon_currentTaskId', taskId);
            localStorage.removeItem('openmon_currentAlertId');
            localStorage.removeItem('openmon_creatingAlert');
            const mainArea = document.getElementById('mainContentArea');
            mainArea.classList.add('task-page');
            mainArea.innerHTML = '<iframe src="view.php?id=' + taskId + '" frameborder="0" style="width: 100%; height: calc(100vh - 60px);"></iframe>';
            loadTasksForSidebar();
            loadAlertsForSidebar();
        }
        
        function showDashboard(clearState = true) {
            if (clearState) {
                localStorage.removeItem('openmon_currentTaskId');
                localStorage.removeItem('openmon_currentAlertId');
                localStorage.removeItem('openmon_creatingAlert');
                localStorage.removeItem('openmon_viewingAlertLogs');
            }
            if (window.alertLogsRefreshInterval) {
                clearInterval(window.alertLogsRefreshInterval);
                window.alertLogsRefreshInterval = null;
            }
            window.currentAlertLogsId = null;
            const mainArea = document.getElementById('mainContentArea');
            mainArea.classList.remove('task-page');
            mainArea.innerHTML = defaultContentHtml;
            loadTasksForSidebar();
            updateStats();
            loadCollectorCounts();
            loadAlertStats();
            loadAlertsForSidebar();
            loadCollapsedSections();
            if (window.fetchMonitorStatus) window.fetchMonitorStatus();
        }
        
        function showAddAlertPage() {
            if (window.alertLogsRefreshInterval) {
                clearInterval(window.alertLogsRefreshInterval);
                window.alertLogsRefreshInterval = null;
            }
            window.currentAlertLogsId = null;
            localStorage.setItem('openmon_creatingAlert', 'true');
            localStorage.removeItem('openmon_currentTaskId');
            localStorage.removeItem('openmon_currentAlertId');
            const mainArea = document.getElementById('mainContentArea');
            mainArea.classList.remove('task-page');
            mainArea.innerHTML = '<iframe src="alert.php" frameborder="0" style="width: 100%; height: calc(100vh - 60px);"></iframe>';
            loadAlertsForSidebar();
        }
        
        function viewAlert(alertId) {
            if (window.alertLogsRefreshInterval) {
                clearInterval(window.alertLogsRefreshInterval);
                window.alertLogsRefreshInterval = null;
            }
            window.currentAlertLogsId = null;
            localStorage.setItem('openmon_currentAlertId', alertId);
            localStorage.removeItem('openmon_currentTaskId');
            localStorage.removeItem('openmon_creatingAlert');
            localStorage.removeItem('openmon_viewingAlertLogs');
            const mainArea = document.getElementById('mainContentArea');
            mainArea.classList.remove('task-page');
            mainArea.innerHTML = '<iframe src="alert.php?id=' + alertId + '" frameborder="0" style="width: 100%; height: calc(100vh - 60px);"></iframe>';
            loadAlertsForSidebar();
        }
        
        initPageState();
    </script>
</body>
</html>
