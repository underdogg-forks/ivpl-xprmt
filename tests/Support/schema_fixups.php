<?php

/**
 * Apply schema fixups to the test database.
 * This runs once during bootstrap to add columns that are created by
 * Mdl_setup's upgrade_*() methods rather than SQL migrations.
 */

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/bootstrap/kernel.php';

$active_group = null;
$db           = [];
require $basePath . '/application/config/database.php';

$group  = $active_group ?? 'default';
$cfg    = $db[$group] ?? [];
$driver = (string) ($cfg['dbdriver'] ?? 'mysqli');

if ( ! in_array($driver, ['mysqli', 'mysql', 'pdo'], true)) {
    return; // Only apply to MySQL/MariaDB test databases
}

$host = (string) ($cfg['hostname'] ?? '127.0.0.1');
$port = (int) ($cfg['port'] ?? 3306);
$user = (string) ($cfg['username'] ?? '');
$pass = (string) ($cfg['password'] ?? '');
$name = (string) ($cfg['database'] ?? '');

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', $host, $port, $name),
        $user,
        $pass,
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    return; // If we can't connect, skip fixups
}

// Helper to check if column exists
function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

// Apply schema fixups
$fixups = [
    // Custom fields tables (recreate to row-based format)
    'DROP TABLE IF EXISTS `ip_client_custom`',
    'CREATE TABLE `ip_client_custom` (
        `client_custom_id`         INT NOT NULL PRIMARY KEY AUTO_INCREMENT,
        `client_id`                INT NOT NULL,
        `client_custom_fieldid`    INT NOT NULL,
        `client_custom_fieldvalue` TEXT NULL,
        UNIQUE (`client_id`, `client_custom_fieldid`)
    )',
    'DROP TABLE IF EXISTS `ip_invoice_custom`',
    'CREATE TABLE `ip_invoice_custom` (
        `invoice_custom_id`         INT NOT NULL PRIMARY KEY AUTO_INCREMENT,
        `invoice_id`                INT NOT NULL,
        `invoice_custom_fieldid`    INT NOT NULL,
        `invoice_custom_fieldvalue` TEXT NULL,
        UNIQUE (`invoice_id`, `invoice_custom_fieldid`)
    )',
    'DROP TABLE IF EXISTS `ip_quote_custom`',
    'CREATE TABLE `ip_quote_custom` (
        `quote_custom_id`         INT NOT NULL PRIMARY KEY AUTO_INCREMENT,
        `quote_id`                INT NOT NULL,
        `quote_custom_fieldid`    INT NOT NULL,
        `quote_custom_fieldvalue` TEXT NULL,
        UNIQUE (`quote_id`, `quote_custom_fieldid`)
    )',
    'DROP TABLE IF EXISTS `ip_payment_custom`',
    'CREATE TABLE `ip_payment_custom` (
        `payment_custom_id`         INT NOT NULL PRIMARY KEY AUTO_INCREMENT,
        `payment_id`                INT NOT NULL,
        `payment_custom_fieldid`    INT NOT NULL,
        `payment_custom_fieldvalue` TEXT NULL,
        UNIQUE (`payment_id`, `payment_custom_fieldid`)
    )',
    'DROP TABLE IF EXISTS `ip_user_custom`',
    'CREATE TABLE `ip_user_custom` (
        `user_custom_id`         INT NOT NULL PRIMARY KEY AUTO_INCREMENT,
        `user_id`                INT NOT NULL,
        `user_custom_fieldid`    INT NOT NULL,
        `user_custom_fieldvalue` TEXT NULL,
        UNIQUE (`user_id`, `user_custom_fieldid`)
    )',
    // Drop custom_field_column if it exists
    'ALTER TABLE `ip_custom_fields` DROP COLUMN IF EXISTS `custom_field_column`',
    // Add user_all_clients if not exists
    'ALTER TABLE `ip_users` ADD COLUMN IF NOT EXISTS `user_all_clients` INT(1) NOT NULL DEFAULT 0',
    // E-invoicing columns
    'ALTER TABLE `ip_clients` ADD COLUMN IF NOT EXISTS `client_einvoicing_active` TINYINT(1) NOT NULL DEFAULT 0',
    'ALTER TABLE `ip_clients` ADD COLUMN IF NOT EXISTS `client_einvoicing_version` VARCHAR(25) DEFAULT NULL',
    // User tax code columns
    'ALTER TABLE `ip_invoices` ADD COLUMN IF NOT EXISTS `user_tax_code` VARCHAR(100) NOT NULL DEFAULT \'\'',
    'ALTER TABLE `ip_invoices` ADD COLUMN IF NOT EXISTS `user_company` VARCHAR(100) NOT NULL DEFAULT \'\'',
    'ALTER TABLE `ip_invoices` ADD COLUMN IF NOT EXISTS `user_vat_id` VARCHAR(100) NOT NULL DEFAULT \'\'',
];

foreach ($fixups as $statement) {
    try {
        $pdo->exec($statement);
    } catch (PDOException $e) {
        // Ignore errors for columns that already exist or don't exist
        $msg = $e->getMessage();
        if (str_contains($msg, 'Duplicate column name') 
            || str_contains($msg, 'Unknown column')
            || str_contains($msg, "Can't DROP COLUMN")
            || str_contains($msg, 'already exists')) {
            continue;
        }
        // Re-throw other errors
        throw $e;
    }
}
