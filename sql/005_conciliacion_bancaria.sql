-- ============================================================================
-- MÓDULO: CONCILIACIÓN BANCARIA MULTI-TENANT (CHILE 2026)
-- Archivo: sql/005_conciliacion_bancaria.sql
-- ============================================================================

CREATE TABLE IF NOT EXISTS `conciliacion_movimientos_cartola` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `empresa_id` INT UNSIGNED NOT NULL,
    `periodo_id` INT UNSIGNED NOT NULL,
    `cuenta_banco_id` INT UNSIGNED NOT NULL COMMENT 'Cuenta contable en plan_cuentas (ej. 1.1.01.002 Bancos)',
    `fecha_movimiento` DATE NOT NULL,
    `numero_documento` VARCHAR(60) DEFAULT NULL,
    `descripcion_banco` VARCHAR(255) NOT NULL,
    `cargo` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 COMMENT 'Salida de dinero en cartola bancaria',
    `abono` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 COMMENT 'Entrada de dinero en cartola bancaria',
    `estado` ENUM('PENDIENTE', 'CONCILIADO', 'AJUSTADO', 'IGNORADO') NOT NULL DEFAULT 'PENDIENTE',
    `detalle_asiento_id` INT UNSIGNED DEFAULT NULL COMMENT 'Línea de detalle_asientos conciliada',
    `asiento_ajuste_id` INT UNSIGNED DEFAULT NULL COMMENT 'Asiento generado por comisión/interés bancario',
    `conciliado_por` INT UNSIGNED DEFAULT NULL,
    `conciliado_en` DATETIME DEFAULT NULL,
    `creado_en` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_concil_empresa_periodo_cuenta` (`empresa_id`, `periodo_id`, `cuenta_banco_id`, `estado`),
    KEY `idx_concil_detalle_asiento` (`detalle_asiento_id`),
    CONSTRAINT `fk_concil_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_concil_periodo` FOREIGN KEY (`periodo_id`) REFERENCES `periodos_fiscales` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_concil_cuenta` FOREIGN KEY (`cuenta_banco_id`) REFERENCES `plan_cuentas` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_concil_detalle` FOREIGN KEY (`detalle_asiento_id`) REFERENCES `detalle_asientos` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_concil_asiento_ajuste` FOREIGN KEY (`asiento_ajuste_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_concil_usuario` FOREIGN KEY (`conciliado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;