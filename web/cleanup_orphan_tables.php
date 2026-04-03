#!/usr/bin/env php
<?php
/**
 * cleanup_orphan_tables.php - Cleanup Script
 * Deletes orphaned task_data_X tables that were not cleaned up properly
 * 
 * Usage: php cleanup_orphan_tables.php
 */

require_once __DIR__ . '/config.php';

if (!isInstalled()) {
    echo "Error: Database not configured. Please run install.php\n";
    exit(1);
}

require_once __DIR__ . '/db.php';

echo "=== Cleaning up orphaned task data tables ===\n\n";

try {
    $db = getDb();
    
    // Get all existing task_data_* tables
    $result = $db->query("SHOW TABLES LIKE 'task_data_%'");
    $existingTables = [];
    while ($row = $result->fetch_row()) {
        $existingTables[] = $row[0];
    }
    
    echo "Found " . count($existingTables) . " task data tables:\n";
    foreach ($existingTables as $table) {
        echo "  - $table\n";
    }
    echo "\n";
    
    // Get all valid task IDs and their table names from tasks table
    $result = $db->query("SELECT id, table_name FROM tasks");
    $validTables = [];
    while ($row = $result->fetch_assoc()) {
        if ($row['table_name']) {
            $validTables[$row['table_name']] = $row['id'];
        }
    }
    
    echo "Found " . count($validTables) . " valid task(s) with data tables\n\n";
    
    // Find orphaned tables
    $orphanedTables = [];
    foreach ($existingTables as $table) {
        if (!isset($validTables[$table])) {
            $orphanedTables[] = $table;
        }
    }
    
    if (empty($orphanedTables)) {
        echo "✓ No orphaned tables found. Everything is clean!\n";
        exit(0);
    }
    
    echo "Found " . count($orphanedTables) . " orphaned table(s):\n";
    foreach ($orphanedTables as $table) {
        // Try to extract task ID from table name
        if (preg_match('/^task_data_(\d+)$/', $table, $matches)) {
            echo "  - $table (was task_id: {$matches[1]})\n";
        } else {
            echo "  - $table\n";
        }
    }
    echo "\n";
    
    // Ask for confirmation
    echo "This action cannot be undone. Delete orphaned tables? (y/N): ";
    $handle = fopen("php://stdin", "r");
    $response = trim(fgets($handle, 256));
    fclose($handle);
    
    if (strtolower($response) !== 'y' && strtolower($response) !== 'yes') {
        echo "Cancelled.\n";
        exit(0);
    }
    
    // Delete orphaned tables
    echo "\nDeleting orphaned tables...\n";
    $deletedCount = 0;
    $failedCount = 0;
    
    foreach ($orphanedTables as $table) {
        $sql = "DROP TABLE IF EXISTS `$table`";
        try {
            $db->query($sql);
            echo "  ✓ Deleted: $table\n";
            $deletedCount++;
        } catch (Exception $e) {
            echo "  ✗ Failed to delete: $table - " . $e->getMessage() . "\n";
            $failedCount++;
        }
    }
    
    echo "\n";
    echo "=== Cleanup Complete ===\n";
    echo "Deleted: $deletedCount table(s)\n";
    if ($failedCount > 0) {
        echo "Failed: $failedCount table(s)\n";
    }
    
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
