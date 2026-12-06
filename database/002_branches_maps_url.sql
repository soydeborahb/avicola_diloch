-- Migración incremental si ya habías importado database/schema.sql anteriormente
ALTER TABLE `branches`
  ADD COLUMN IF NOT EXISTS `maps_url` VARCHAR(255) NOT NULL DEFAULT '' AFTER `schedule`;

UPDATE `branches`
SET `code` = 'MATRIZ',
    `name` = 'Matriz',
    `address` = 'Colón entre la 13 y 14, Guayaquil',
    `maps_url` = 'https://maps.app.goo.gl/sPQay8PzMKW88b4fA?g_st=ic'
WHERE `id` = 1;

UPDATE `branches`
SET `code` = 'SUCURSAL_15_NOV',
    `name` = 'Sucursal 15 y 4 de Noviembre',
    `address` = '15 y 4 de Noviembre, Guayaquil',
    `maps_url` = 'https://maps.app.goo.gl/DoMBQBB9xFkog9nV7'
WHERE `id` = 2;

UPDATE `branches`
SET `code` = 'VERGELES',
    `name` = 'Sucursal Vergeles',
    `address` = 'Vergeles Mz. 97, Solar 26, diagonal al gimnasio Samuray',
    `maps_url` = 'https://maps.app.goo.gl/Yevgx4d8ZEEpVhzc9?g_st=ic'
WHERE `id` = 3;
