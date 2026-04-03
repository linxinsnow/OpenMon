-- Alert System Database Schema
-- Run this after the main database is initialized

-- Alerts table
CREATE TABLE IF NOT EXISTS `alerts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `task_id` INT NOT NULL,
    `enabled` TINYINT DEFAULT 1,
    `fatigue_mode` ENUM('window','cooldown') DEFAULT 'window',
    `fatigue_window` INT DEFAULT 300,
    `fatigue_max` INT DEFAULT 5,
    `created_by` INT NOT NULL,
    `created_at` INT NOT NULL,
    `updated_at` INT NOT NULL,
    INDEX `idx_task_id` (`task_id`),
    INDEX `idx_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alert conditions table
CREATE TABLE IF NOT EXISTS `alert_conditions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `alert_id` INT NOT NULL,
    `field` VARCHAR(50) NOT NULL,
    `condition_type` ENUM('absolute','yoy','mom') NOT NULL,
    `operator` VARCHAR(10) NOT NULL DEFAULT '>',
    `threshold` DOUBLE DEFAULT 0,
    `pct_threshold` DOUBLE DEFAULT 0,
    `period` VARCHAR(20) DEFAULT 'hour',
    INDEX `idx_alert_id` (`alert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alert actions table
CREATE TABLE IF NOT EXISTS `alert_actions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `alert_id` INT NOT NULL,
    `action_type` ENUM('log_only','email','webhook') NOT NULL,
    `config` TEXT NOT NULL,
    INDEX `idx_alert_id` (`alert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alert logs table
CREATE TABLE IF NOT EXISTS `alert_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `alert_id` INT NOT NULL,
    `triggered_at` INT NOT NULL,
    `data_snapshot` TEXT,
    `condition_matched` TEXT,
    `action_result` TEXT,
    `suppressed` TINYINT(1) DEFAULT 0,
    `suppress_count` INT DEFAULT 0,
    INDEX `idx_alert_id` (`alert_id`),
    INDEX `idx_triggered_at` (`triggered_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alert data cache table (for ratio/同比 calculations)
CREATE TABLE IF NOT EXISTS `alert_data_cache` (
    `alert_id` INT NOT NULL,
    `field` VARCHAR(50) NOT NULL,
    `value` DOUBLE NOT NULL,
    `ts` INT NOT NULL,
    PRIMARY KEY (`alert_id`, `field`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
