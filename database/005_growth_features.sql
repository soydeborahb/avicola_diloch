-- ============================================================================
-- Migración incremental 005: Preguntas Frecuentes (FAQ), Cumpleaños y Referidos
-- Compatible con MySQL 8.x / MariaDB 10.6+ (100% idempotente, sin DROP/TRUNCATE).
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `faqs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `question` VARCHAR(200) NOT NULL,
  `answer` TEXT NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_faqs_active_sort` (`is_active`, `sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `referrals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `referrer_user_id` BIGINT UNSIGNED NOT NULL,
  `referred_user_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('PENDING', 'REWARDED') NOT NULL DEFAULT 'PENDING',
  `reward_ledger_entry_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `rewarded_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_referrals_referred` (`referred_user_id`),
  KEY `idx_referrals_referrer_status` (`referrer_user_id`, `status`),
  CONSTRAINT `fk_referrals_referrer`
    FOREIGN KEY (`referrer_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_referrals_referred`
    FOREIGN KEY (`referred_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `faqs` (`question`, `answer`, `sort_order`, `is_active`)
SELECT '¿Cómo gano puntos?', 'Con cada compra de $10 o más sumas 1 punto. Muestra tu QR en caja o da tu Cédula/RUC en tu factura electrónica.', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `faqs`);

INSERT INTO `faqs` (`question`, `answer`, `sort_order`, `is_active`)
SELECT '¿Qué pasa al llegar a 10 puntos?', 'Tu tarjeta queda completa y puedes elegir y canjear tu premio gratis en cualquiera de nuestros locales.', 2, 1
WHERE (SELECT COUNT(*) FROM `faqs`) = 1;

INSERT INTO `faqs` (`question`, `answer`, `sort_order`, `is_active`)
SELECT 'No me sumaron un punto', 'Escríbenos por WhatsApp o correo con la fecha y el local de tu compra y lo revisamos al instante.', 3, 1
WHERE (SELECT COUNT(*) FROM `faqs`) = 2;
