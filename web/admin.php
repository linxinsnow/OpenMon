#!/usr/bin/env php
<?php
/**
 * admin.php - Admin CLI Tool
 * Usage: php admin.php <command> [options]
 * 
 * Commands:
 *   create-user      Create a new user
 *   list-users       List all users
 *   delete-user      Delete a user
 *   reset-password   Reset a user's password
 */

require_once __DIR__ . '/config.php';

if (!isInstalled()) {
    echo "Error: Database not configured. Please run install.php first.\n";
    exit(1);
}

require_once __DIR__ . '/db.php';

function createUser(string $username, string $password, bool $isAdmin = false): void {
    $db = getDb();
    
    $stmt = $db->prepare("SELECT id FROM users WHERE username = ?");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->fetch_assoc()) {
        echo "Error: User '$username' already exists.\n";
        exit(1);
    }
    
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $role = $isAdmin ? 'admin' : 'user';
    $createdAt = time();
    
    $stmt = $db->prepare("INSERT INTO users (username, password_hash, role, created_at) VALUES (?, ?, ?, ?)");
    $stmt->bind_param('sssi', $username, $passwordHash, $role, $createdAt);
    $stmt->execute();
    
    echo "User '$username' created successfully. (Role: $role)\n";
}

function listUsers(): void {
    $db = getDb();
    $result = $db->query("SELECT id, username, role, created_at, last_login FROM users ORDER BY id");
    
    echo str_repeat("=", 80) . "\n";
    echo sprintf("%-5s %-20s %-10s %-20s %-20s\n", "ID", "Username", "Role", "Created", "Last Login");
    echo str_repeat("-", 80) . "\n";
    
    while ($row = $result->fetch_assoc()) {
        $created = date('Y-m-d H:i:s', $row['created_at']);
        $lastLogin = $row['last_login'] ? date('Y-m-d H:i:s', $row['last_login']) : 'Never';
        echo sprintf("%-5s %-20s %-10s %-20s %-20s\n", 
            $row['id'], $row['username'], $row['role'], $created, $lastLogin);
    }
    
    echo str_repeat("=", 80) . "\n";
}

function deleteUser(int $userId): void {
    $db = getDb();
    
    $stmt = $db->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    
    if (!$row) {
        echo "Error: User with ID $userId not found.\n";
        exit(1);
    }
    
    $username = $row['username'];
    
    $stmt = $db->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    
    echo "User '$username' (ID: $userId) deleted successfully.\n";
}

function resetPassword(int $userId, string $newPassword): void {
    $db = getDb();
    
    $stmt = $db->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    
    if (!$row) {
        echo "Error: User with ID $userId not found.\n";
        exit(1);
    }
    
    $username = $row['username'];
    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    
    $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->bind_param('si', $passwordHash, $userId);
    $stmt->execute();
    
    echo "Password for user '$username' reset successfully.\n";
}

function showHelp(): void {
    echo <<<HELP
Admin CLI Tool for OpenMon

Usage: php admin.php <command> [options]

Commands:
    create-user <username> <password> [--admin]
        Create a new user.
        Example: php admin.php create-user admin mypassword --admin
        Example: php admin.php create-user user1 password123

    list-users
        List all users in the system.
        Example: php admin.php list-users

    delete-user <user_id>
        Delete a user by ID.
        Example: php admin.php delete-user 1

    reset-password <user_id> <new_password>
        Reset a user's password.
        Example: php admin.php reset-password 1 newpassword123

Options:
    --admin    Create user as admin role (only for create-user command)

HELP;
}

if ($argc < 2) {
    showHelp();
    exit(1);
}

$command = $argv[1];

switch ($command) {
    case 'create-user':
        if ($argc < 4) {
            echo "Error: Missing arguments.\n";
            echo "Usage: php admin.php create-user <username> <password> [--admin]\n";
            exit(1);
        }
        $username = $argv[2];
        $password = $argv[3];
        $isAdmin = in_array('--admin', $argv);
        createUser($username, $password, $isAdmin);
        break;
        
    case 'list-users':
        listUsers();
        break;
        
    case 'delete-user':
        if ($argc < 3) {
            echo "Error: Missing user ID.\n";
            echo "Usage: php admin.php delete-user <user_id>\n";
            exit(1);
        }
        $userId = intval($argv[2]);
        deleteUser($userId);
        break;
        
    case 'reset-password':
        if ($argc < 4) {
            echo "Error: Missing arguments.\n";
            echo "Usage: php admin.php reset-password <user_id> <new_password>\n";
            exit(1);
        }
        $userId = intval($argv[2]);
        $newPassword = $argv[3];
        resetPassword($userId, $newPassword);
        break;
        
    case 'help':
        showHelp();
        break;
        
    default:
        echo "Unknown command: $command\n";
        echo "Run 'php admin.php help' for usage information.\n";
        exit(1);
}