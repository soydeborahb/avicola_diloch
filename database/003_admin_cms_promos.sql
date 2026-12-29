-- ============================================================================
-- Migración incremental 003: Gestión del Sitio, Banner, WhatsApp y Promociones
-- Compatible con MySQL 8.x / MariaDB 10.6+ en Hostinger (100% idempotente).
-- Haz backup en hPanel antes de ejecutar en phpMyAdmin.
-- ============================================================================

SET NAMES utf8mb4;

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
