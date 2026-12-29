-- ============================================================================
-- Avícola Diloch - Actualización segura e idempotente para Hostinger (phpMyAdmin)
-- Compatible con MySQL 8.x y MariaDB 10.x. No borra datos existentes.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Tablas nuevas (roles, productos, detalle de facturas SRI, contabilidad, auditoría)
CREATE TABLE IF NOT EXISTS `roles` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `permissions` LONGTEXT NOT NULL,
  `is_system` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sku` VARCHAR(32) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `unit_price_cents` BIGINT UNSIGNED NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku` (`sku`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `purchase_id` BIGINT UNSIGNED NOT NULL,
  `product_code` VARCHAR(48) NOT NULL DEFAULT '',
  `product_name` VARCHAR(160) NOT NULL,
  `quantity` DECIMAL(12,3) NOT NULL DEFAULT 1.000,
  `unit_price_cents` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `total_cents` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pitems_purchase` (`purchase_id`),
  KEY `idx_pitems_name` (`product_name`),
  CONSTRAINT `fk_pitems_purchase`
    FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounting_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(20) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `account_type` ENUM('ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE') NOT NULL,
  `normal_balance` ENUM('DEBIT', 'CREDIT') NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_acc_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `journal_entries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `entry_date` DATE NOT NULL,
  `entry_kind` ENUM('INCOME', 'EXPENSE', 'ADJUSTMENT') NOT NULL,
  `branch_id` BIGINT UNSIGNED NULL,
  `reference` VARCHAR(64) NOT NULL DEFAULT '',
  `description` VARCHAR(255) NOT NULL,
  `amount_cents` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('POSTED', 'VOIDED') NOT NULL DEFAULT 'POSTED',
  `created_by_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_journal_date_kind` (`entry_date`, `entry_kind`),
  KEY `idx_journal_branch_date` (`branch_id`, `entry_date`),
  CONSTRAINT `fk_journal_branch_id`
    FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_journal_created_by`
    FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `journal_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `journal_entry_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `debit_cents` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `credit_cents` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `memo` VARCHAR(160) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_jlines_entry` (`journal_entry_id`),
  KEY `idx_jlines_account` (`account_id`),
  CONSTRAINT `fk_jlines_entry`
    FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_jlines_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cash_closures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `closure_date` DATE NOT NULL,
  `branch_id` BIGINT UNSIGNED NOT NULL,
  `opening_balance_cents` BIGINT NOT NULL DEFAULT 0,
  `cash_income_cents` BIGINT NOT NULL DEFAULT 0,
  `cash_expense_cents` BIGINT NOT NULL DEFAULT 0,
  `expected_balance_cents` BIGINT NOT NULL DEFAULT 0,
  `counted_balance_cents` BIGINT NOT NULL DEFAULT 0,
  `difference_cents` BIGINT NOT NULL DEFAULT 0,
  `notes` VARCHAR(255) NOT NULL DEFAULT '',
  `closed_by_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_cash_closures_branch_date` (`branch_id`, `closure_date`),
  CONSTRAINT `fk_cash_closures_branch`
    FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cash_closures_user`
    FOREIGN KEY (`closed_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reconciliation_runs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `executed_by_user_id` BIGINT UNSIGNED NOT NULL,
  `total_wallets_checked` INT UNSIGNED NOT NULL,
  `mismatched_wallets` INT UNSIGNED NOT NULL,
  `total_discrepancy_amount` BIGINT NOT NULL DEFAULT 0,
  `status` ENUM('MATCHED', 'DISCREPANCY_FOUND') NOT NULL,
  `details` LONGTEXT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_reconciliation_created` (`created_at`),
  CONSTRAINT `fk_reconciliation_executed_by`
    FOREIGN KEY (`executed_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Columnas faltantes en tablas existentes (verificando INFORMATION_SCHEMA)
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'maps_url') = 0,
  'ALTER TABLE `branches` ADD COLUMN `maps_url` VARCHAR(255) NOT NULL DEFAULT "" AFTER `schedule`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'allowed_ips') = 0,
  'ALTER TABLE `branches` ADD COLUMN `allowed_ips` VARCHAR(255) NOT NULL DEFAULT "" AFTER `maps_url`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'tax_id') = 0,
  'ALTER TABLE `users` ADD COLUMN `tax_id` VARCHAR(20) NULL AFTER `phone`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'branch_id') = 0,
  'ALTER TABLE `users` ADD COLUMN `branch_id` BIGINT UNSIGNED NULL AFTER `role`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `users` MODIFY COLUMN `role` VARCHAR(48) NOT NULL DEFAULT 'CUSTOMER';

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'product_id') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `product_id` BIGINT UNSIGNED NULL AFTER `branch_id`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'product_name') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `product_name` VARCHAR(120) NOT NULL DEFAULT "Factura SRI" AFTER `product_id`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'quantity') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `quantity` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `product_name`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'source') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `source` ENUM("XML_SRI", "MANUAL") NOT NULL DEFAULT "XML_SRI" AFTER `note`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'sri_access_key') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `sri_access_key` VARCHAR(49) NULL AFTER `source`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'invoice_number') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `invoice_number` VARCHAR(32) NULL AFTER `sri_access_key`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'customer_tax_id') = 0,
  'ALTER TABLE `purchases` ADD COLUMN `customer_tax_id` VARCHAR(20) NULL AFTER `invoice_number`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_purchases_sri_access_key') = 0,
  'ALTER TABLE `purchases` ADD UNIQUE KEY `uq_purchases_sri_access_key` (`sri_access_key`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'event_category') = 0,
  'ALTER TABLE `audit_logs` ADD COLUMN `event_category` VARCHAR(32) NOT NULL DEFAULT "SYSTEM" AFTER `actor_user_id`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'branch_id') = 0,
  'ALTER TABLE `audit_logs` ADD COLUMN `branch_id` BIGINT UNSIGNED NULL AFTER `target_id`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'ip_authorized') = 0,
  'ALTER TABLE `audit_logs` ADD COLUMN `ip_authorized` TINYINT(1) NOT NULL DEFAULT 1 AFTER `ip_address`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'details_text') = 0,
  'ALTER TABLE `audit_logs` ADD COLUMN `details_text` VARCHAR(255) NOT NULL DEFAULT "" AFTER `user_agent`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) Actualizar las 3 sucursales oficiales y sembrar catálogos base
UPDATE `branches`
SET `code` = CONCAT('TMP_BRANCH_', `id`)
WHERE `id` IN (1, 2, 3);

INSERT IGNORE INTO `branches` (`id`, `code`, `name`, `address`, `schedule`, `maps_url`, `allowed_ips`) VALUES
  (1, 'MATRIZ', 'Matriz', 'Colón entre la 13 y 14, Guayaquil', 'Lun a Sáb 7:00 a.m. – 2:00 p.m.', 'https://maps.app.goo.gl/sPQay8PzMKW88b4fA?g_st=ic', ''),
  (2, 'SUCURSAL_15_NOV', 'Sucursal 15 y 4 de Noviembre', '15 y 4 de Noviembre, Guayaquil', 'Lun a Vie 7:00 a.m. – 6:30 p.m. · Sáb 7:00 a.m. – 6:00 p.m.', 'https://maps.app.goo.gl/DoMBQBB9xFkog9nV7', ''),
  (3, 'VERGELES', 'Sucursal Vergeles', 'Vergeles Mz. 97, Solar 26, diagonal al gimnasio Samuray', 'Lun a Sáb 7:00 a.m. – 6:30 p.m.', 'https://maps.app.goo.gl/Yevgx4d8ZEEpVhzc9?g_st=ic', '');

UPDATE `branches`
SET `code` = 'MATRIZ',
    `name` = 'Matriz',
    `address` = 'Colón entre la 13 y 14, Guayaquil',
    `schedule` = 'Lun a Sáb 7:00 a.m. – 2:00 p.m.',
    `maps_url` = 'https://maps.app.goo.gl/sPQay8PzMKW88b4fA?g_st=ic',
    `allowed_ips` = IF(`allowed_ips` = '127.0.0.1,::1', '', `allowed_ips`)
WHERE `id` = 1;

UPDATE `branches`
SET `code` = 'SUCURSAL_15_NOV',
    `name` = 'Sucursal 15 y 4 de Noviembre',
    `address` = '15 y 4 de Noviembre, Guayaquil',
    `schedule` = 'Lun a Vie 7:00 a.m. – 6:30 p.m. · Sáb 7:00 a.m. – 6:00 p.m.',
    `maps_url` = 'https://maps.app.goo.gl/DoMBQBB9xFkog9nV7',
    `allowed_ips` = IF(`allowed_ips` = '127.0.0.1,::1', '', `allowed_ips`)
WHERE `id` = 2;

UPDATE `branches`
SET `code` = 'VERGELES',
    `name` = 'Sucursal Vergeles',
    `address` = 'Vergeles Mz. 97, Solar 26, diagonal al gimnasio Samuray',
    `schedule` = 'Lun a Sáb 7:00 a.m. – 6:30 p.m.',
    `maps_url` = 'https://maps.app.goo.gl/Yevgx4d8ZEEpVhzc9?g_st=ic',
    `allowed_ips` = IF(`allowed_ips` = '127.0.0.1,::1', '', `allowed_ips`)
WHERE `id` = 3;

INSERT IGNORE INTO `roles` (`code`, `name`, `description`, `permissions`, `is_system`) VALUES
  ('ADMIN', 'Administrador', 'Control total del sistema, roles, contabilidad, caja y auditoría', '["resumen.ver","caja.operar","clientes.ver","clientes.editar","compras.anular","premios.entregar","premios.configurar","sitio.gestionar","contabilidad.ver","contabilidad.registrar","auditoria.ver","roles.gestionar","usuarios.gestionar","reconciliar.ejecutar"]', 1),
  ('OPERATOR', 'Cajero / Operador', 'Registra ventas en caja, consulta clientes y entrega premios', '["resumen.ver","caja.operar","clientes.ver","premios.entregar"]', 1),
  ('AUDITOR', 'Auditor', 'Acceso de solo lectura a auditoría forense, IPs, conciliación y reportes', '["resumen.ver","clientes.ver","contabilidad.ver","auditoria.ver"]', 1),
  ('CONTADOR', 'Contador', 'Gestiona ingresos, egresos, libro diario, balance general y cuadro de caja', '["resumen.ver","contabilidad.ver","contabilidad.registrar"]', 0),
  ('CUSTOMER', 'Cliente', 'Acceso a su tarjeta Diloch, QR personal e historial de compras', '["wallet.own"]', 1);

INSERT IGNORE INTO `products` (`sku`, `name`, `unit_price_cents`) VALUES
  ('POLLO-ENT', 'Pollo entero fresco', 1250),
  ('PECHUGA', 'Pechuga de pollo (lb)', 450),
  ('ALITAS', 'Bandeja de alitas', 650),
  ('PRESAS', 'Mix de presas familiares', 1050),
  ('HUEVOS-30', 'Cubeta de 30 huevos', 425),
  ('COMBO-DILOCH', 'Combo Familiar Diloch', 1800);

INSERT IGNORE INTO `reward_options` (`id`, `title`, `points_required`, `sort_order`) VALUES
  (1, 'Pollo entero', 10, 1),
  (2, 'Bandeja de alitas', 10, 2),
  (3, 'Descuento de $5 en tu próxima compra', 10, 3);

INSERT IGNORE INTO `accounting_accounts` (`code`, `name`, `account_type`, `normal_balance`) VALUES
  ('101', 'Caja General (Efectivo)', 'ASSET', 'DEBIT'),
  ('102', 'Bancos', 'ASSET', 'DEBIT'),
  ('103', 'Inventario de Mercadería Avícola', 'ASSET', 'DEBIT'),
  ('201', 'Proveedores por Pagar', 'LIABILITY', 'CREDIT'),
  ('301', 'Capital Social', 'EQUITY', 'CREDIT'),
  ('401', 'Ingresos por Ventas Avícolas', 'REVENUE', 'CREDIT'),
  ('402', 'Otros Ingresos', 'REVENUE', 'CREDIT'),
  ('501', 'Costo de Mercadería / Compra de Pollo', 'EXPENSE', 'DEBIT'),
  ('502', 'Gastos Operativos (Local, Luz, Agua, Sueldos)', 'EXPENSE', 'DEBIT');

-- 4) Gestión del sitio: Banner promocional, WhatsApp, Soporte y Promociones
CREATE TABLE IF NOT EXISTS `site_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `updated_by_user_id` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`setting_key`),
  CONSTRAINT `fk_site_settings_updated_by`
    FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `promotions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(140) NOT NULL,
  `description` VARCHAR(400) NOT NULL DEFAULT '',
  `price_cents` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `original_price_cents` BIGINT UNSIGNED NULL,
  `badge_text` VARCHAR(40) NOT NULL DEFAULT 'PROMO',
  `image_url` VARCHAR(255) NOT NULL DEFAULT '',
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by_user_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_promotions_active_sort` (`is_active`, `sort_order`, `id`),
  CONSTRAINT `fk_promotions_created_by`
    FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `site_settings` (`setting_key`, `setting_value`) VALUES
  ('promo_banner_enabled', '0'),
  ('promo_banner_text', ''),
  ('whatsapp_number', ''),
  ('whatsapp_message', 'Hola Avícola Diloch, quiero hacer un pedido.'),
  ('support_email', 'soporte@avicoladiloch.com');

UPDATE `roles`
SET `permissions` = '["resumen.ver","caja.operar","clientes.ver","clientes.editar","compras.anular","premios.entregar","premios.configurar","sitio.gestionar","contabilidad.ver","contabilidad.registrar","auditoria.ver","roles.gestionar","usuarios.gestionar","reconciliar.ejecutar"]'
WHERE `code` = 'ADMIN';

-- 5) Registro rápido (Cédula + Correo) y verificación de correo en 1 clic
SET @has_ev := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_verified_at'
);
SET @sql := IF(@has_ev = 0,
  'ALTER TABLE `users` ADD COLUMN `email_verified_at` DATETIME(3) NULL AFTER `is_active`',
  'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @has_pw := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'has_password'
);
SET @sql := IF(@has_pw = 0,
  'ALTER TABLE `users` ADD COLUMN `has_password` TINYINT(1) NOT NULL DEFAULT 1 AFTER `password_hash`',
  'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

UPDATE `users`
SET `email_verified_at` = COALESCE(`email_verified_at`, `created_at`, UTC_TIMESTAMP(3))
WHERE `email_verified_at` IS NULL;

CREATE TABLE IF NOT EXISTS `email_auth_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `purpose` ENUM('VERIFY_EMAIL', 'MAGIC_LOGIN') NOT NULL DEFAULT 'VERIFY_EMAIL',
  `token_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME(3) NOT NULL,
  `used_at` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email_auth_token_hash` (`token_hash`),
  KEY `idx_email_auth_user_purpose` (`user_id`, `purpose`, `expires_at`),
  CONSTRAINT `fk_email_auth_user_id`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
