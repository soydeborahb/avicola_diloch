-- ============================================================================
-- Avícola Diloch - Esquema MySQL 8.x / MariaDB 10.6+
-- Incluye: Fidelización/Billetera Interna, Roles Dinámicos, Contabilidad
-- (Ingresos, Egresos, Libro Diario, Balance General, Cuadro de Caja) y
-- Auditoría Forense (clics, transacciones, hora exacta e IP autorizada).
-- ============================================================================

SET NAMES utf8mb4;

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

CREATE TABLE IF NOT EXISTS `branches` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `address` VARCHAR(200) NOT NULL,
  `schedule` VARCHAR(120) NOT NULL,
  `maps_url` VARCHAR(255) NOT NULL DEFAULT '',
  `allowed_ips` VARCHAR(255) NOT NULL DEFAULT '127.0.0.1,::1',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_branches_code` (`code`)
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

CREATE TABLE IF NOT EXISTS `reward_options` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(160) NOT NULL,
  `points_required` INT UNSIGNED NOT NULL DEFAULT 10,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_reward_options_active_sort` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(190) NOT NULL,
  `full_name` VARCHAR(140) NOT NULL,
  `phone` VARCHAR(30) NULL,
  `tax_id` VARCHAR(20) NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `has_password` TINYINT(1) NOT NULL DEFAULT 1,
  `role` VARCHAR(48) NOT NULL DEFAULT 'CUSTOMER',
  `branch_id` BIGINT UNSIGNED NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `email_verified_at` DATETIME(3) NULL,
  `notify_points` TINYINT(1) NOT NULL DEFAULT 1,
  `notify_promos` TINYINT(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_tax_id` (`tax_id`),
  KEY `idx_users_role_active` (`role`, `is_active`),
  CONSTRAINT `fk_users_branch_id`
    FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `ip_address` VARCHAR(45) NULL,
  `user_agent` VARCHAR(255) NULL,
  `expires_at` DATETIME(3) NOT NULL,
  `revoked_at` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_sessions_token_hash` (`token_hash`),
  KEY `idx_user_sessions_user_expires` (`user_id`, `expires_at`),
  CONSTRAINT `fk_user_sessions_user_id`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME(3) NOT NULL,
  `used_at` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_password_reset_token_hash` (`token_hash`),
  KEY `idx_password_reset_user` (`user_id`, `expires_at`),
  CONSTRAINT `fk_password_reset_user_id`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `wallet_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `account_code` VARCHAR(32) NOT NULL,
  `unit_label` VARCHAR(10) NOT NULL DEFAULT 'PTS',
  `unit_scale` INT UNSIGNED NOT NULL DEFAULT 1,
  `current_balance` BIGINT NOT NULL DEFAULT 0,
  `version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('ACTIVE', 'FROZEN', 'CLOSED') NOT NULL DEFAULT 'ACTIVE',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wallet_accounts_user_id` (`user_id`),
  UNIQUE KEY `uq_wallet_accounts_code` (`account_code`),
  CONSTRAINT `chk_wallet_non_negative` CHECK (`current_balance` >= 0),
  CONSTRAINT `fk_wallet_accounts_user_id`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ledger_entries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wallet_id` BIGINT UNSIGNED NOT NULL,
  `direction` ENUM('CREDIT', 'DEBIT') NOT NULL,
  `entry_type` ENUM(
    'LOYALTY_EARN',
    'PROMO_BONUS',
    'REDEMPTION',
    'REDEMPTION_REVERSAL',
    'ADJUSTMENT_CREDIT',
    'ADJUSTMENT_DEBIT',
    'EXPIRATION'
  ) NOT NULL,
  `amount` BIGINT UNSIGNED NOT NULL,
  `balance_before` BIGINT NOT NULL,
  `balance_after` BIGINT NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `reference_type` VARCHAR(48) NOT NULL,
  `reference_id` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `related_entry_id` BIGINT UNSIGNED NULL,
  `metadata` LONGTEXT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ledger_idempotency_key` (`idempotency_key`),
  KEY `idx_ledger_wallet_id_id` (`wallet_id`, `id`),
  KEY `idx_ledger_wallet_created` (`wallet_id`, `created_at`),
  KEY `idx_ledger_reference` (`reference_type`, `reference_id`),
  KEY `idx_ledger_actor_created` (`actor_user_id`, `created_at`),
  CONSTRAINT `chk_ledger_amount_positive` CHECK (`amount` > 0),
  CONSTRAINT `chk_ledger_balance_before_nn` CHECK (`balance_before` >= 0),
  CONSTRAINT `chk_ledger_balance_after_nn` CHECK (`balance_after` >= 0),
  CONSTRAINT `fk_ledger_entries_wallet_id`
    FOREIGN KEY (`wallet_id`) REFERENCES `wallet_accounts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ledger_entries_actor_user_id`
    FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wallet_id` BIGINT UNSIGNED NOT NULL,
  `branch_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NULL,
  `product_name` VARCHAR(120) NOT NULL DEFAULT 'Factura SRI',
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `amount_cents` BIGINT UNSIGNED NOT NULL,
  `points_awarded` INT UNSIGNED NOT NULL DEFAULT 0,
  `note` VARCHAR(160) NOT NULL DEFAULT '',
  `source` ENUM('XML_SRI', 'MANUAL') NOT NULL DEFAULT 'XML_SRI',
  `sri_access_key` VARCHAR(49) NULL,
  `invoice_number` VARCHAR(32) NULL,
  `customer_tax_id` VARCHAR(20) NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `ledger_entry_id` BIGINT UNSIGNED NULL,
  `processed_by_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_purchases_idempotency_key` (`idempotency_key`),
  UNIQUE KEY `uq_purchases_sri_access_key` (`sri_access_key`),
  KEY `idx_purchases_wallet_created` (`wallet_id`, `created_at`),
  KEY `idx_purchases_branch_created` (`branch_id`, `created_at`),
  KEY `idx_purchases_product_name` (`product_name`),
  CONSTRAINT `chk_purchases_amount_positive` CHECK (`amount_cents` > 0),
  CONSTRAINT `fk_purchases_wallet_id`
    FOREIGN KEY (`wallet_id`) REFERENCES `wallet_accounts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_purchases_branch_id`
    FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_purchases_product_id`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_purchases_ledger_entry_id`
    FOREIGN KEY (`ledger_entry_id`) REFERENCES `ledger_entries` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_purchases_processed_by`
    FOREIGN KEY (`processed_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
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

CREATE TABLE IF NOT EXISTS `redemptions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wallet_id` BIGINT UNSIGNED NOT NULL,
  `branch_id` BIGINT UNSIGNED NULL,
  `ledger_entry_id` BIGINT UNSIGNED NULL,
  `voucher_code` VARCHAR(32) NOT NULL,
  `reward_title` VARCHAR(160) NOT NULL,
  `amount` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('PENDING_PICKUP', 'COMPLETED', 'REVERSED') NOT NULL DEFAULT 'PENDING_PICKUP',
  `processed_by_user_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `delivered_at` DATETIME(3) NULL,
  `reversed_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_redemptions_ledger_entry` (`ledger_entry_id`),
  UNIQUE KEY `uq_redemptions_voucher_code` (`voucher_code`),
  KEY `idx_redemptions_wallet_status` (`wallet_id`, `status`),
  KEY `idx_redemptions_wallet_created` (`wallet_id`, `created_at`),
  CONSTRAINT `fk_redemptions_wallet_id`
    FOREIGN KEY (`wallet_id`) REFERENCES `wallet_accounts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_redemptions_branch_id`
    FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_redemptions_ledger_entry_id`
    FOREIGN KEY (`ledger_entry_id`) REFERENCES `ledger_entries` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_redemptions_processed_by`
    FOREIGN KEY (`processed_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- MÓDULO CONTABILIDAD: Plan de cuentas, Libro Diario (Ingresos/Egresos/Asientos),
-- y Cuadro / Arqueo de Caja
-- ============================================================================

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
  CONSTRAINT `chk_journal_amount_positive` CHECK (`amount_cents` > 0),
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

-- ============================================================================
-- AUDITORÍA FORENSE: usuario, rol, clic/evento, fecha/hora exacta e IP local
-- ============================================================================

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_user_id` BIGINT UNSIGNED NULL,
  `event_category` VARCHAR(32) NOT NULL DEFAULT 'SYSTEM',
  `action` VARCHAR(80) NOT NULL,
  `target_type` VARCHAR(48) NOT NULL,
  `target_id` VARCHAR(64) NOT NULL,
  `branch_id` BIGINT UNSIGNED NULL,
  `ip_address` VARCHAR(45) NULL,
  `ip_authorized` TINYINT(1) NOT NULL DEFAULT 1,
  `user_agent` VARCHAR(255) NULL,
  `details_text` VARCHAR(255) NOT NULL DEFAULT '',
  `metadata` LONGTEXT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_audit_actor_created` (`actor_user_id`, `created_at`),
  KEY `idx_audit_category_created` (`event_category`, `created_at`),
  KEY `idx_audit_ip_auth_created` (`ip_authorized`, `created_at`),
  KEY `idx_audit_action_created` (`action`, `created_at`),
  CONSTRAINT `fk_audit_logs_actor_user_id`
    FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- GESTIÓN DEL SITIO: Banner promocional, WhatsApp, Soporte y Promociones
-- ============================================================================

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

-- Seeds idempotentes: roles base, sucursales, productos, premios, ajustes y plan de cuentas
INSERT IGNORE INTO `roles` (`code`, `name`, `description`, `permissions`, `is_system`) VALUES
  ('ADMIN', 'Administrador', 'Control total del sistema, roles, contabilidad, caja y auditoría', '["resumen.ver","caja.operar","clientes.ver","clientes.editar","compras.anular","premios.entregar","premios.configurar","sitio.gestionar","contabilidad.ver","contabilidad.registrar","auditoria.ver","roles.gestionar","usuarios.gestionar","reconciliar.ejecutar"]', 1),
  ('OPERATOR', 'Cajero / Operador', 'Registra ventas en caja, consulta clientes y entrega premios', '["resumen.ver","caja.operar","clientes.ver","premios.entregar"]', 1),
  ('AUDITOR', 'Auditor', 'Acceso de solo lectura a auditoría forense, IPs, conciliación y reportes', '["resumen.ver","clientes.ver","contabilidad.ver","auditoria.ver"]', 1),
  ('CONTADOR', 'Contador', 'Gestiona ingresos, egresos, libro diario, balance general y cuadro de caja', '["resumen.ver","contabilidad.ver","contabilidad.registrar"]', 0),
  ('CUSTOMER', 'Cliente', 'Acceso a su tarjeta Diloch, QR personal e historial de compras', '["wallet.own"]', 1);

INSERT IGNORE INTO `branches` (`id`, `code`, `name`, `address`, `schedule`, `maps_url`, `allowed_ips`) VALUES
  (1, 'MATRIZ', 'Matriz', 'Colón entre la 13 y 14, Guayaquil', 'Lun a Sáb 7:00 a.m. – 2:00 p.m.', 'https://maps.app.goo.gl/sPQay8PzMKW88b4fA?g_st=ic', '127.0.0.1,::1'),
  (2, 'SUCURSAL_15_NOV', 'Sucursal 15 y 4 de Noviembre', '15 y 4 de Noviembre, Guayaquil', 'Lun a Vie 7:00 a.m. – 6:30 p.m. · Sáb 7:00 a.m. – 6:00 p.m.', 'https://maps.app.goo.gl/DoMBQBB9xFkog9nV7', '127.0.0.1,::1'),
  (3, 'VERGELES', 'Sucursal Vergeles', 'Vergeles Mz. 97, Solar 26, diagonal al gimnasio Samuray', 'Lun a Sáb 7:00 a.m. – 6:30 p.m.', 'https://maps.app.goo.gl/Yevgx4d8ZEEpVhzc9?g_st=ic', '127.0.0.1,::1');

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

INSERT IGNORE INTO `site_settings` (`setting_key`, `setting_value`) VALUES
  ('promo_banner_enabled', '0'),
  ('promo_banner_text', ''),
  ('whatsapp_number', ''),
  ('whatsapp_message', 'Hola Avícola Diloch, quiero hacer un pedido.'),
  ('support_email', 'soporte@avicoladiloch.com');
