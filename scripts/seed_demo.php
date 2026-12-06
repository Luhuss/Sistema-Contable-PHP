<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Contabilidad/AsientoService.php';
require_once __DIR__ . '/../src/Tributario/LibroComprasVentasService.php';
require_once __DIR__ . '/../src/Tributario/CalculadoraHonorariosService.php';
require_once __DIR__ . '/../src/Tributario/LibroHonorariosService.php';
require_once __DIR__ . '/../src/ActivoFijo/ActivoFijoService.php';
require_once __DIR__ . '/../src/Contabilidad/ConciliacionBancariaService.php';

$pdo = Database::getConnection();
$auditoria = new AuditoriaService($pdo);
$asientoService = new AsientoService($pdo, $auditoria);
$rcvService = new LibroComprasVentasService($pdo, $asientoService, $auditoria);
$bheService = new LibroHonorariosService($pdo, $asientoService);
$activoService = new ActivoFijoService($pdo, $asientoService, $auditoria);

$empresaId = 22;
$periodoId = 12;
$usuarioId = 3;

echo "=== INICIANDO CARGA DEMO PARA EMPRESA {$empresaId} (ENERO 2026) ===\n";

// 1. Factura de Venta (DTE 33) - Genera Ingreso ($1.300.000) e IVA Débito Fiscal ($247.000)
try {
    $resVenta = $rcvService->registrarDocumento($empresaId, $periodoId, [
        'tipo_operacion'           => 'VENTA',
        'tipo_documento_sii'       => 33,
        'folio'                    => 101,
        'rut_contraparte'          => '76.123.456-0',
        'razon_social_contraparte' => 'SUPERMERCADOS DEL SUR SPA',
        'fecha_emision'            => '2026-01-12',
        'fecha_recepcion_sii'      => '2026-01-12',
        'modo_ingreso'             => 'NETO',
        'monto_ingresado'          => '1300000',
        'monto_exento'             => '0',
        'iva_no_recuperable'       => '0',
        'glosa'                    => 'Venta mayorista productos alimenticios según OC-450',
        'cuenta_contraparte_id'    => 197, // 1.1.04.001 Clientes Varios
        'cuenta_iva_id'            => 248, // 2.1.05.101 IVA Débito Fiscal 19%
        'cuenta_resultado_id'      => 295, // 4.1.01.001 Ventas
        'items'                    => [
            ['cuenta_id' => 295, 'monto' => '1300000', 'descripcion' => 'Lote productos alimenticios mayorista OC-450']
        ],
        'usuario_id'               => $usuarioId,
    ]);
    echo "[OK] Factura de Venta DTE 33 N° 101 registrada (Asiento #{$resVenta['asiento_id']}).\n";
} catch (Throwable $e) {
    echo "[INFO] DTE 33 Venta: " . $e->getMessage() . "\n";
}

// 2. Nota de Crédito de Venta (DTE 61) - Reverso parcial de Venta ($100.000) e IVA Débito ($19.000)
try {
    $resNc = $rcvService->registrarDocumento($empresaId, $periodoId, [
        'tipo_operacion'           => 'VENTA',
        'tipo_documento_sii'       => 61,
        'folio'                    => 12,
        'rut_contraparte'          => '76.123.456-0',
        'razon_social_contraparte' => 'SUPERMERCADOS DEL SUR SPA',
        'fecha_emision'            => '2026-01-15',
        'fecha_recepcion_sii'      => '2026-01-15',
        'modo_ingreso'             => 'NETO',
        'monto_ingresado'          => '100000',
        'monto_exento'             => '0',
        'iva_no_recuperable'       => '0',
        'glosa'                    => 'NC parcial por merma en despacho DTE 101',
        'cuenta_contraparte_id'    => 197, // Clientes Varios
        'cuenta_iva_id'            => 248, // IVA Débito Fiscal 19%
        'cuenta_resultado_id'      => 295, // Ventas
        'items'                    => [
            ['cuenta_id' => 295, 'monto' => '100000', 'descripcion' => 'Ajuste por merma en despacho DTE 101']
        ],
        'usuario_id'               => $usuarioId,
    ]);
    echo "[OK] Nota de Crédito Venta DTE 61 N° 12 registrada (Asiento #{$resNc['asiento_id']}).\n";
} catch (Throwable $e) {
    echo "[INFO] DTE 61 Venta: " . $e->getMessage() . "\n";
}

// 3. Boleta de Honorarios Electrónica (BHE) - Retención 2026 del 15,25%
try {
    $resBhe = $bheService->registrarBoleta($empresaId, $periodoId, [
        'numero_boleta'       => 88,
        'rut_profesional'     => '15.432.198-5',
        'razon_social'        => 'CAMILA FERNANDA ROJAS SOTO',
        'fecha_emision'       => '2026-01-18',
        'modo_calculo'        => 'BRUTO',
        'monto_ingresado'     => '500000',
        'glosa'               => 'Asesoría tributaria y control sanitario mensual',
        'cuenta_gasto_id'     => 271, // 3.1.03.002 Honorarios Profesionales
        'cuenta_retencion_id' => 250, // 2.1.05.201 Retención 2ª Categoría BHE (15,25%)
        'cuenta_por_pagar_id' => 253, // 2.1.06.002 Honorarios por Pagar
        'usuario_id'          => $usuarioId,
    ]);
    echo "[OK] Boleta Honorarios N° 88 registrada.\n";
} catch (Throwable $e) {
    echo "[INFO] BHE: " . $e->getMessage() . "\n";
}

// 4. Activo Fijo (SII)
try {
    $activoId = $activoService->registrarActivo($empresaId, [
        'codigo_interno'          => 'AF-2026-001',
        'nombre'                  => 'Envasadora al Vacío Industrial Inox 300',
        'categoria'               => 'Maquinarias y Equipos',
        'fecha_adquisicion'       => '2026-01-05',
        'fecha_puesta_marcha'     => '2026-01-05',
        'regimen_depreciacion'    => 'ACELERADA',
        'vida_util_normal_meses'  => 120,
        'valor_adquisicion'       => '2400000',
        'cuenta_activo_id'        => 231,
        'cuenta_dep_acumulada_id' => 230,
        'cuenta_gasto_dep_id'     => 291,
    ], $usuarioId);
    echo "[OK] Activo Fijo AF-2026-001 registrado (ID #{$activoId}).\n";
} catch (Throwable $e) {
    echo "[INFO] Activo Fijo: " . $e->getMessage() . "\n";
}

echo "=== CARGA DEMO COMPLETADA ===\n";
