-- ============================================================================
-- Esquema Maestro Limpio (DDL) - Sistema Contable SaaS Multi-Tenant (Chile)
-- Generado desde backup_demo_lunes.sql sin datos de prueba ni AUTO_INCREMENT
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `activo_fijo_movimientos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `empresa_id` int NOT NULL,
  `activo_id` int NOT NULL,
  `periodo_id` int NOT NULL,
  `asiento_id` int DEFAULT NULL,
  `tipo_movimiento` enum('DEPRECIACION','BAJA') COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_movimiento` date NOT NULL,
  `variacion_ipc_pct` decimal(8,4) NOT NULL DEFAULT '0.0000',
  `monto_reajuste_cm` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `meses_consumidos` int NOT NULL DEFAULT '0',
  `monto_depreciacion` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `valor_libro_resultante` decimal(18,4) NOT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_af_mov_periodo` (`activo_id`,`periodo_id`,`tipo_movimiento`),
  KEY `idx_af_mov_empresa_periodo` (`empresa_id`,`periodo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `activos_fijos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `empresa_id` int NOT NULL,
  `codigo_interno` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(180) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_adquisicion` date NOT NULL,
  `fecha_puesta_marcha` date NOT NULL,
  `regimen_depreciacion` enum('NORMAL','ACELERADA','INSTANTANEA_14D') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'NORMAL',
  `vida_util_normal_meses` int NOT NULL,
  `vida_util_aplicada_meses` int NOT NULL,
  `meses_depreciados` int NOT NULL DEFAULT '0',
  `valor_adquisicion` decimal(18,4) NOT NULL,
  `correccion_monetaria_acum` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `depreciacion_acumulada` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `valor_residual` decimal(18,4) NOT NULL DEFAULT '1.0000',
  `cuenta_activo_id` int NOT NULL,
  `cuenta_dep_acumulada_id` int NOT NULL,
  `cuenta_gasto_dep_id` int NOT NULL,
  `estado` enum('ACTIVO','DEPRECIADO_TOTAL','DADO_DE_BAJA','VENDIDO') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ACTIVO',
  `fecha_baja` date DEFAULT NULL,
  `motivo_baja` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `creado_por` int NOT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_af_empresa_codigo` (`empresa_id`,`codigo_interno`),
  KEY `idx_af_empresa_estado` (`empresa_id`,`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asientos` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `periodo_id` int unsigned NOT NULL,
  `numero_asiento` int unsigned NOT NULL COMMENT 'Correlativo único por empresa y período',
  `fecha` date NOT NULL,
  `glosa` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_asiento` enum('NORMAL','APERTURA','CIERRE','CONTRAASIENTO') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'NORMAL',
  `asiento_referencia_id` int unsigned DEFAULT NULL COMMENT 'ID asiento anulado si es CONTRAASIENTO',
  `total_debe` decimal(15,4) NOT NULL,
  `total_haber` decimal(15,4) NOT NULL,
  `creado_por` int unsigned DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_asientos_empresa_periodo_num` (`empresa_id`,`periodo_id`,`numero_asiento`),
  KEY `idx_asientos_empresa_fecha` (`empresa_id`,`fecha`),
  KEY `idx_asientos_periodo` (`empresa_id`,`periodo_id`),
  KEY `fk_asientos_periodo` (`periodo_id`),
  KEY `fk_asientos_ref` (`asiento_referencia_id`),
  KEY `fk_asientos_usuario` (`creado_por`),
  CONSTRAINT `fk_asientos_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_asientos_periodo` FOREIGN KEY (`periodo_id`) REFERENCES `periodos_fiscales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_asientos_ref` FOREIGN KEY (`asiento_referencia_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_asientos_usuario` FOREIGN KEY (`creado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_asientos_cuadratura` CHECK (((`total_debe` = `total_haber`) and (`total_debe` > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `bitacora_auditoria` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `usuario_id` int unsigned DEFAULT NULL,
  `accion` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'INSERT, UPDATE_ANULACION, CIERRE_PERIODO, LOGIN, etc.',
  `tabla_afectada` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `registro_id` bigint unsigned NOT NULL,
  `detalles` json NOT NULL,
  `ip_origen` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auditoria_empresa_fecha` (`empresa_id`,`creado_en`),
  KEY `idx_auditoria_tabla_reg` (`empresa_id`,`tabla_afectada`,`registro_id`),
  KEY `fk_auditoria_usuario` (`usuario_id`),
  CONSTRAINT `fk_auditoria_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_auditoria_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `conciliacion_movimientos_cartola` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `periodo_id` int unsigned NOT NULL,
  `cuenta_banco_id` int unsigned NOT NULL COMMENT 'Cuenta contable en plan_cuentas (ej. 1.1.01.002 Bancos)',
  `fecha_movimiento` date NOT NULL,
  `numero_documento` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descripcion_banco` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cargo` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Salida de dinero en cartola bancaria',
  `abono` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Entrada de dinero en cartola bancaria',
  `estado` enum('PENDIENTE','CONCILIADO','AJUSTADO','IGNORADO') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PENDIENTE',
  `detalle_asiento_id` int unsigned DEFAULT NULL COMMENT 'Línea de detalle_asientos conciliada',
  `asiento_ajuste_id` int unsigned DEFAULT NULL COMMENT 'Asiento generado por comisión/interés bancario',
  `conciliado_por` int unsigned DEFAULT NULL,
  `conciliado_en` datetime DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_concil_empresa_periodo_cuenta` (`empresa_id`,`periodo_id`,`cuenta_banco_id`,`estado`),
  KEY `idx_concil_detalle_asiento` (`detalle_asiento_id`),
  KEY `fk_concil_periodo` (`periodo_id`),
  KEY `fk_concil_cuenta` (`cuenta_banco_id`),
  KEY `fk_concil_asiento_ajuste` (`asiento_ajuste_id`),
  KEY `fk_concil_usuario` (`conciliado_por`),
  CONSTRAINT `fk_concil_asiento_ajuste` FOREIGN KEY (`asiento_ajuste_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_concil_cuenta` FOREIGN KEY (`cuenta_banco_id`) REFERENCES `plan_cuentas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_concil_detalle` FOREIGN KEY (`detalle_asiento_id`) REFERENCES `detalle_asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_concil_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_concil_periodo` FOREIGN KEY (`periodo_id`) REFERENCES `periodos_fiscales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_concil_usuario` FOREIGN KEY (`conciliado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `correccion_monetaria_anual` (
  `anio` smallint NOT NULL,
  `mes` tinyint NOT NULL COMMENT '0 = Capital Inicial, 1..12 = Mes de origen',
  `porcentaje` decimal(6,2) NOT NULL DEFAULT '0.00' COMMENT 'Porcentaje SII (ej: 4.50 para 4,5%)',
  `actualizado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`anio`,`mes`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `detalle_asientos` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `asiento_id` int unsigned NOT NULL,
  `cuenta_id` int unsigned NOT NULL,
  `debe` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `haber` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `glosa_linea` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_detalle_asiento` (`asiento_id`),
  KEY `idx_detalle_cuenta` (`cuenta_id`),
  CONSTRAINT `fk_detalle_asiento` FOREIGN KEY (`asiento_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_detalle_cuenta` FOREIGN KEY (`cuenta_id`) REFERENCES `plan_cuentas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_detalle_unidireccional` CHECK ((((`debe` > 0.0000) and (`haber` = 0.0000)) or ((`haber` > 0.0000) and (`debe` = 0.0000))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `empresas` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Formato limpio: 76123456-K',
  `razon_social` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_fantasia` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `giro` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `direccion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comuna` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `regimen_tributario` enum('PRO_PYME_GENERAL','PRO_PYME_TRANSPARENTE','GENERAL_14A','RENTA_PRESUNTA') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PRO_PYME_GENERAL',
  `tasa_ppm` decimal(6,4) NOT NULL DEFAULT '0.0025' COMMENT 'Tasa PPM vigente (ej. 0.0025 = 0.25%)',
  `activa` tinyint(1) NOT NULL DEFAULT '1',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_empresas_rut` (`rut`),
  KEY `idx_empresas_activa` (`activa`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `libro_compras_ventas` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `periodo_id` int unsigned NOT NULL,
  `tipo_operacion` enum('COMPRA','VENTA') COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_documento_sii` smallint unsigned NOT NULL COMMENT '33=Factura Afecta, 34=Exenta, 56=Nota Débito, 61=Nota Crédito',
  `folio` bigint unsigned NOT NULL,
  `rut_contraparte` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `razon_social_contraparte` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_emision` date NOT NULL,
  `fecha_recepcion_sii` date DEFAULT NULL,
  `monto_exento` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `monto_neto` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `tasa_iva` decimal(6,4) NOT NULL DEFAULT '0.1900',
  `monto_iva` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `iva_no_recuperable` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `codigo_impuesto_adicional` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Códigos SII: ILA, Combustibles, etc.',
  `monto_impuesto_adicional` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `monto_total` decimal(15,4) NOT NULL,
  `glosa` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` enum('VIGENTE','ANULADO') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'VIGENTE',
  `asiento_id` int unsigned DEFAULT NULL,
  `creado_por` int unsigned NOT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL,
  `vigencia_unica` tinyint GENERATED ALWAYS AS (if((`estado` = _utf8mb4'VIGENTE'),1,NULL)) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rcv_empresa_op_doc_rut_folio` (`empresa_id`,`tipo_operacion`,`tipo_documento_sii`,`rut_contraparte`,`folio`,`vigencia_unica`),
  KEY `idx_rcv_empresa_periodo_op` (`empresa_id`,`periodo_id`,`tipo_operacion`,`estado`),
  KEY `idx_rcv_asiento` (`asiento_id`),
  KEY `fk_rcv_periodo` (`periodo_id`),
  KEY `fk_rcv_usuario` (`creado_por`),
  CONSTRAINT `fk_rcv_asiento` FOREIGN KEY (`asiento_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcv_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcv_periodo` FOREIGN KEY (`periodo_id`) REFERENCES `periodos_fiscales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcv_usuario` FOREIGN KEY (`creado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_rcv_total` CHECK ((`monto_total` = ((((`monto_exento` + `monto_neto`) + `monto_iva`) + `iva_no_recuperable`) + `monto_impuesto_adicional`)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `libro_honorarios` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `periodo_id` int unsigned NOT NULL,
  `numero_boleta` bigint unsigned NOT NULL,
  `rut_profesional` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `razon_social` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_emision` date NOT NULL,
  `monto_bruto` decimal(15,4) NOT NULL,
  `monto_retencion` decimal(15,4) NOT NULL,
  `monto_liquido` decimal(15,4) NOT NULL,
  `tasa_retencion` decimal(6,4) NOT NULL DEFAULT '0.1425' COMMENT 'Ley 21.133 año 2026: 14.25%',
  `modo_calculo` enum('BRUTO','LIQUIDO') COLLATE utf8mb4_unicode_ci NOT NULL,
  `glosa` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` enum('VIGENTE','ANULADA') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'VIGENTE',
  `asiento_id` int unsigned DEFAULT NULL,
  `creado_por` int unsigned NOT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_bhe_empresa_rut_numero` (`empresa_id`,`rut_profesional`,`numero_boleta`),
  KEY `idx_bhe_empresa_periodo` (`empresa_id`,`periodo_id`,`estado`),
  KEY `idx_bhe_asiento` (`asiento_id`),
  KEY `fk_bhe_periodo` (`periodo_id`),
  KEY `fk_bhe_usuario` (`creado_por`),
  CONSTRAINT `fk_bhe_asiento` FOREIGN KEY (`asiento_id`) REFERENCES `asientos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_bhe_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_bhe_periodo` FOREIGN KEY (`periodo_id`) REFERENCES `periodos_fiscales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_bhe_usuario` FOREIGN KEY (`creado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_bhe_cuadratura` CHECK ((`monto_bruto` = (`monto_retencion` + `monto_liquido`)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `periodos_fiscales` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `anio` smallint unsigned NOT NULL,
  `mes` tinyint unsigned NOT NULL COMMENT '1..12',
  `estado` enum('ABIERTO','CERRADO') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ABIERTO',
  `cerrado_por` int unsigned DEFAULT NULL,
  `cerrado_en` datetime DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_periodo_empresa_anio_mes` (`empresa_id`,`anio`,`mes`),
  KEY `idx_periodo_empresa_estado` (`empresa_id`,`estado`),
  KEY `fk_periodo_cerrado_por` (`cerrado_por`),
  CONSTRAINT `fk_periodo_cerrado_por` FOREIGN KEY (`cerrado_por`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_periodo_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_periodo_mes` CHECK ((`mes` between 1 and 12))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `plan_cuentas` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int unsigned NOT NULL,
  `cuenta_padre_id` int unsigned DEFAULT NULL,
  `codigo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Ej: 1.1.01.001',
  `nombre` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` enum('ACTIVO','PASIVO','PATRIMONIO','INGRESO','GASTO','COSTO') COLLATE utf8mb4_unicode_ci NOT NULL,
  `naturaleza` enum('DEUDORA','ACREEDORA') COLLATE utf8mb4_unicode_ci NOT NULL,
  `nivel` tinyint unsigned NOT NULL DEFAULT '4' COMMENT '1=Grupo, 2=Subgrupo, 3=Cuenta, 4=Imputable',
  `es_imputable` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=Recibe asientos, 0=Cuenta agrupadora',
  `codigo_sii` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Homologación Diccionario SII / F22',
  `activa` tinyint(1) NOT NULL DEFAULT '1',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_plan_empresa_codigo` (`empresa_id`,`codigo`),
  KEY `idx_plan_empresa_tipo` (`empresa_id`,`tipo`,`activa`),
  KEY `idx_plan_padre` (`cuenta_padre_id`),
  CONSTRAINT `fk_plan_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plan_padre` FOREIGN KEY (`cuenta_padre_id`) REFERENCES `plan_cuentas` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuario_empresa` (
  `usuario_id` int unsigned NOT NULL,
  `empresa_id` int unsigned NOT NULL,
  `permiso` enum('LECTURA','ESCRITURA','ADMIN') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ESCRITURA',
  `asignado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`usuario_id`,`empresa_id`),
  KEY `fk_ue_empresa` (`empresa_id`),
  CONSTRAINT `fk_ue_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ue_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuarios` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_completo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rol` enum('ADMIN','CONTADOR','AUDITOR') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'CONTADOR',
  `plan_comercial` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'CONTADOR',
  `max_empresas` int unsigned NOT NULL DEFAULT '5',
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `ultimo_acceso` datetime DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_usuarios_rut` (`rut`),
  UNIQUE KEY `uk_usuarios_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;