-- ============================================================================
-- Migración incremental 004: Registro rápido (Cédula + Correo), Verificación
-- de correo en 1 clic y acceso con enlace al correo o contraseña.
-- Compatible con MySQL 8.x / MariaDB 10.6+ en Hostinger (100% idempotente).
-- Haz backup en hPanel antes de ejecutar en phpMyAdmin.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Agregar columnas email_verified_at y has_password a users (si no existen)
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

-- Marcar todos los usuarios ya existentes como verificados para no afectar cuentas actuales
UPDATE `users`
SET `email_verified_at` = COALESCE(`email_verified_at`, `created_at`, UTC_TIMESTAMP(3))
WHERE `email_verified_at` IS NULL;

-- 2) Tabla de tokens de verificación de correo y acceso 1-clic (Magic Link)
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
