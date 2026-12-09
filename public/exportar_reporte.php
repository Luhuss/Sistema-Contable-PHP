<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Reportes/ReportesServices.php';
require_once __DIR__ . '/../src/Reportes/ExportadorReportesService.php';

/** @var PDO $pdo */
/** @var array<string, mixed> $usuarioActual */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

if ($empresaActiva === null || $periodoActivo === null) {
    $_SESSION['flash_error'] = 'Debe seleccionar una empresa y un período fiscal antes de exportar reportes.';
    header('Location: dashboard.php');
    exit;
}

$tipo    = strtolower(trim((string)($_GET['reporte'] ?? '')));
$formato = strtolower(trim((string)($_GET['formato'] ?? 'xls')));
if (!in_array($formato, ['xls', 'csv'], true)) {
    $formato = 'xls';
}

try {
    $reportesService   = new ReportesService($pdo);
    $exportadorService = new ExportadorReportesService($pdo, $reportesService);
    $auditoriaService  = new AuditoriaService($pdo);

    $anioDj   = isset($_GET['anio']) && (int)$_GET['anio'] > 2000 ? (int)$_GET['anio'] : (int)$periodoActivo['anio'];
    $cuentaId = isset($_GET['cuenta_id']) && (int)$_GET['cuenta_id'] > 0 ? (int)$_GET['cuenta_id'] : null;

    $archivo = match ($tipo) {
        'balance_8_columnas' => $exportadorService->exportarBalance8Columnas($empresaActiva, $periodoActivo, $formato),
        'estado_resultados'  => $exportadorService->exportarEstadoResultados($empresaActiva, $periodoActivo, $formato),
        'libro_diario'       => $exportadorService->exportarLibroDiario($empresaActiva, $periodoActivo, $formato),
        'borrador_f29'       => $exportadorService->exportarBorradorF29($empresaActiva, $periodoActivo, $formato),
        'dj_1879'            => $exportadorService->exportarDj1879($empresaActiva, $periodoActivo, $anioDj, $formato),
        'libro_mayor'        => $exportadorService->exportarLibroMayor($empresaActiva, $periodoActivo, $cuentaId, $formato),
        default => throw new InvalidArgumentException('Tipo de reporte solicitado no válido.'),
    };

    $auditoriaService->registrarEvento(
        (int)$empresaActiva['id'],
        'EXPORTAR_REPORTE',
        'periodos_fiscales',
        (int)$periodoActivo['id'],
        [
            'usuario_id'     => (int)$usuarioActual['id'],
            'usuario_nombre' => (string)$usuarioActual['nombre_completo'],
            'usuario_rol'    => (string)$usuarioActual['rol'],
            'reporte'        => $tipo,
            'formato'        => $formato,
            'archivo'        => $archivo['filename'],
            'anio_dj'        => $tipo === 'dj_1879' ? $anioDj : null,
            'cuenta_id'      => $tipo === 'libro_mayor' ? $cuentaId : null,
        ]
    );

    header('Content-Type: ' . $archivo['mime']);
    header('Content-Disposition: attachment; filename="' . $archivo['filename'] . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Content-Length: ' . strlen($archivo['content']));

    echo $archivo['content'];
    exit;
} catch (Throwable $e) {
    $_SESSION['flash_error'] = 'No se pudo exportar el reporte: ' . $e->getMessage();
    header('Location: dashboard.php');
    exit;
}
