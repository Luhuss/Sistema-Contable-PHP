<?php

declare(strict_types=1);

$tituloPagina = 'Compras y Ventas (RCV)';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Cuentas/PlanCuentasService.php';
require_once __DIR__ . '/../src/Contabilidad/AsientoService.php';
require_once __DIR__ . '/../src/Tributario/LibroComprasVentasService.php';
require_once __DIR__ . '/../src/Tributario/ImportadorRcvSiiService.php';

/** @var PDO $pdo */
/** @var array<string, mixed> $usuarioActual */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

$empresaId = $empresaActiva !== null ? (int)$empresaActiva['id'] : 0;
$periodoId = $periodoActivo !== null ? (int)$periodoActivo['id'] : 0;
$usuarioId = (int)$usuarioActual['id'];

$auditoriaService   = new AuditoriaService($pdo);
$planCuentasService = new PlanCuentasService($pdo, $auditoriaService);
$asientoService     = new AsientoService($pdo);
$rcvService         = new LibroComprasVentasService($pdo, $asientoService, $auditoriaService);
$importadorSii      = new ImportadorRcvSiiService($pdo, $rcvService);

$filtroOperacion = strtoupper(trim((string)($_GET['tipo'] ?? 'TODOS')));
if (!in_array($filtroOperacion, ['TODOS', 'COMPRA', 'VENTA'], true)) {
    $filtroOperacion = 'TODOS';
}

$editarId = isset($_GET['editar']) ? (int)$_GET['editar'] : 0;

$previewCsv = null;
if (
    isset($_SESSION['rcv_csv_preview'])
    && is_array($_SESSION['rcv_csv_preview'])
    && (int)($_SESSION['rcv_csv_preview']['empresa_id'] ?? 0) === $empresaId
    && (int)($_SESSION['rcv_csv_preview']['periodo_id'] ?? 0) === $periodoId
) {
    $previewCsv = $_SESSION['rcv_csv_preview'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $empresaId > 0 && $periodoId > 0) {
    try {
        validarCsrf($_POST['csrf_token'] ?? null);
        $rolUsuario = strtoupper(trim((string)($usuarioActual['rol'] ?? 'AUDITOR')));
        if (!in_array($rolUsuario, ['ADMIN', 'CONTADOR'], true)) {
            throw new RuntimeException('Acceso denegado: el rol ' . $rolUsuario . ' solo tiene permisos de lectura en el Libro de Compras y Ventas (RCV).');
        }
        $accion = (string)($_POST['accion'] ?? '');

        if ($accion === 'previsualizar_csv') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden importar documentos en un período fiscal CERRADO.');
            }

            if (!isset($_FILES['archivo_csv']) || (int)($_FILES['archivo_csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Debe seleccionar un archivo CSV válido descargado desde el portal del SII.');
            }

            $tipoOpCsv = strtoupper(trim((string)($_POST['csv_tipo_operacion'] ?? 'COMPRA')));
            $rutaTmp   = (string)$_FILES['archivo_csv']['tmp_name'];
            $nombreCsv = (string)($_FILES['archivo_csv']['name'] ?? 'rcv_sii.csv');

            $resultadoPreview = $importadorSii->previsualizarCsv(
                $rutaTmp,
                $empresaId,
                $tipoOpCsv,
                (int)$periodoActivo['anio'],
                (int)$periodoActivo['mes']
            );

            $_SESSION['rcv_csv_preview'] = [
                'empresa_id'                   => $empresaId,
                'periodo_id'                   => $periodoId,
                'nombre_archivo'               => $nombreCsv,
                'tipo_operacion'               => $tipoOpCsv,
                'cuenta_contraparte_id'        => (int)($_POST['csv_cuenta_contraparte_id'] ?? 0),
                'cuenta_resultado_id'          => (int)($_POST['csv_cuenta_resultado_id'] ?? 0),
                'cuenta_iva_id'                => !empty($_POST['csv_cuenta_iva_id']) ? (int)$_POST['csv_cuenta_iva_id'] : null,
                'cuenta_impuesto_adicional_id' => !empty($_POST['csv_cuenta_impuesto_adicional_id']) ? (int)$_POST['csv_cuenta_impuesto_adicional_id'] : null,
                'prefijo_glosa'                => trim((string)($_POST['csv_prefijo_glosa'] ?? 'Centralización RCV SII')),
                'filas'                        => $resultadoPreview['filas'],
                'resumen'                      => $resultadoPreview['resumen'],
            ];

            redirigir('libro_compras.php?tipo=' . urlencode($tipoOpCsv));
        }

        if ($accion === 'confirmar_csv') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden importar documentos en un período fiscal CERRADO.');
            }

            if ($previewCsv === null) {
                throw new RuntimeException('La sesión de previsualización expiró. Vuelva a cargar el archivo CSV.');
            }

            $indicesSel  = [];
            $cuentasFila = [];

            // Prioridad 1: payload único en JSON (inmune al límite max_input_vars de PHP)
            if (!empty($_POST['filas_payload']) && is_string($_POST['filas_payload'])) {
                $payload = json_decode($_POST['filas_payload'], true);
                if (is_array($payload)) {
                    $indicesSel = isset($payload['indices']) && is_array($payload['indices'])
                        ? array_map('intval', $payload['indices'])
                        : [];
                    if (isset($payload['cuentas']) && is_array($payload['cuentas'])) {
                        foreach ($payload['cuentas'] as $k => $v) {
                            $cuentasFila[(int)$k] = (int)$v;
                        }
                    }
                }
            } else {
                // Respaldo compatible si algún envío no ejecuta JavaScript
                $indicesSel = isset($_POST['filas_seleccionadas']) && is_array($_POST['filas_seleccionadas'])
                    ? array_map('intval', $_POST['filas_seleccionadas'])
                    : [];
                if (isset($_POST['cuenta_fila']) && is_array($_POST['cuenta_fila'])) {
                    foreach ($_POST['cuenta_fila'] as $k => $v) {
                        $cuentasFila[(int)$k] = (int)$v;
                    }
                }
            }

            $resLote = $importadorSii->importarLoteValidado(
                $empresaId,
                $periodoId,
                $previewCsv['filas'],
                [
                    'cuenta_contraparte_id'        => $previewCsv['cuenta_contraparte_id'],
                    'cuenta_resultado_id'          => $previewCsv['cuenta_resultado_id'],
                    'cuenta_iva_id'                => $previewCsv['cuenta_iva_id'],
                    'cuenta_impuesto_adicional_id' => $previewCsv['cuenta_impuesto_adicional_id'],
                    'prefijo_glosa'                => $previewCsv['prefijo_glosa'],
                ],
                $usuarioId,
                $indicesSel,
                $cuentasFila
            );

            $tipoRedir = (string)$previewCsv['tipo_operacion'];
            unset($_SESSION['rcv_csv_preview']);

            $_SESSION['flash_exito'] = sprintf(
                'Importación RCV SII completada: %d documentos contabilizados (%d duplicados omitidos, %d con error omitidos).',
                $resLote['importados'],
                $resLote['omitidos_duplicados'],
                $resLote['omitidos_error']
            );

            redirigir('libro_compras.php?tipo=' . urlencode($tipoRedir));
        }

        if ($accion === 'cancelar_csv') {
            unset($_SESSION['rcv_csv_preview']);
            redirigir('libro_compras.php?tipo=' . urlencode($filtroOperacion));
        }

        if ($accion === 'registrar_dte' || $accion === 'editar_dte') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden modificar documentos en un período fiscal CERRADO.');
            }

            $modoIngreso = strtoupper(trim((string)($_POST['modo_ingreso'] ?? 'BRUTO')));
            if ($modoIngreso === 'TOTAL') {
                $modoIngreso = 'BRUTO';
            }

            $cuentasItems = $_POST['item_cuenta_id'] ?? [];
            $montosItems  = $_POST['item_monto'] ?? [];
            $lineasImputacion = [];

            if (is_array($cuentasItems) && is_array($montosItems)) {
                $max = max(count($cuentasItems), count($montosItems));
                for ($i = 0; $i < $max; $i++) {
                    $ctaId = (int)($cuentasItems[$i] ?? 0);
                    $monto = trim((string)($montosItems[$i] ?? '0'));
                    if ($ctaId > 0 || (is_numeric($monto) && (float)$monto > 0)) {
                        $lineasImputacion[] = [
                            'cuenta_id' => $ctaId,
                            'monto'     => $monto === '' ? '0' : $monto,
                        ];
                    }
                }
            }

            if (empty($lineasImputacion)) {
                throw new RuntimeException('Debe ingresar al menos una línea de imputación contable con cuenta y monto mayor a cero.');
            }

            $datosDte = [
                'tipo_operacion'                => trim((string)($_POST['tipo_operacion'] ?? 'COMPRA')),
                'tipo_documento_sii'            => (int)($_POST['tipo_documento_sii'] ?? 33),
                'folio'                         => (int)($_POST['folio'] ?? 0),
                'rut_contraparte'               => trim((string)($_POST['rut_contraparte'] ?? '')),
                'razon_social_contraparte'      => trim((string)($_POST['razon_social_contraparte'] ?? '')),
                'fecha_emision'                 => trim((string)($_POST['fecha_emision'] ?? '')),
                'fecha_recepcion_sii'           => trim((string)($_POST['fecha_recepcion_sii'] ?? '')) ?: null,
                'modo_ingreso'                  => $modoIngreso,
                'monto_ingresado'               => trim((string)($_POST['monto_total'] ?? '0')),
                'monto_total'                   => trim((string)($_POST['monto_total'] ?? '0')),
                'monto_exento'                  => trim((string)($_POST['monto_exento'] ?? '0')) ?: '0',
                'monto_neto'                    => $modoIngreso === 'DESGLOSADO' ? trim((string)($_POST['monto_neto'] ?? '0')) : null,
                'monto_iva'                     => ($modoIngreso === 'DESGLOSADO' && trim((string)($_POST['monto_iva'] ?? '')) !== '')
                    ? trim((string)$_POST['monto_iva'])
                    : null,
                'iva_no_recuperable'            => trim((string)($_POST['iva_no_recuperable'] ?? '0')) ?: '0',
                'codigo_impuesto_adicional'     => trim((string)($_POST['codigo_impuesto_adicional'] ?? '')) ?: null,
                'monto_impuesto_adicional'      => trim((string)($_POST['monto_impuesto_adicional'] ?? '0')) ?: '0',
                'glosa'                         => trim((string)($_POST['glosa'] ?? '')),
                'cuenta_contraparte_id'         => (int)($_POST['cuenta_contraparte_id'] ?? 0),
                'cuenta_resultado_id'           => (int)($lineasImputacion[0]['cuenta_id'] ?? 0),
                'lineas_imputacion'             => $lineasImputacion,
                'cuenta_iva_id'                 => !empty($_POST['cuenta_iva_id']) ? (int)$_POST['cuenta_iva_id'] : null,
                'cuenta_impuesto_adicional_id'  => !empty($_POST['cuenta_impuesto_adicional_id']) ? (int)$_POST['cuenta_impuesto_adicional_id'] : null,
                'usuario_id'                    => $usuarioId,
            ];

            if ($accion === 'editar_dte') {
                $docEditId = (int)($_POST['documento_id'] ?? 0);
                $resultado = $rcvService->editarDocumento($empresaId, $periodoId, $docEditId, $datosDte);
                unset($_SESSION['old_dte']);

                $_SESSION['flash_exito'] = sprintf(
                    'DTE Tipo %d Folio N° %d actualizado correctamente (Reverso emitido + Nuevo Asiento #%d).',
                    $datosDte['tipo_documento_sii'],
                    $datosDte['folio'],
                    $resultado['asiento_id']
                );
            } else {
                $resultado = $rcvService->registrarDocumento($empresaId, $periodoId, $datosDte);
                unset($_SESSION['old_dte']);

                $_SESSION['flash_exito'] = sprintf(
                    'DTE Tipo %d Folio N° %d contabilizado correctamente (%d línea(s) / Asiento #%d).',
                    $datosDte['tipo_documento_sii'],
                    $datosDte['folio'],
                    count($lineasImputacion),
                    $resultado['asiento_id']
                );
            }

            redirigir('libro_compras.php?tipo=' . urlencode($datosDte['tipo_operacion']));
        }

        if ($accion === 'anular_dte') {
            $documentoId = (int)($_POST['documento_id'] ?? 0);
            $motivo      = trim((string)($_POST['motivo'] ?? ''));

            $rcvService->anularDocumento($empresaId, $documentoId, $usuarioId, $motivo);
            $_SESSION['flash_exito'] = "Documento tributario #{$documentoId} anulado mediante contra-asiento contable.";

            redirigir('libro_compras.php?tipo=' . urlencode($filtroOperacion));
        }
    } catch (Throwable $e) {
        $accionErr = (string)($_POST['accion'] ?? '');
        if ($accionErr === 'registrar_dte' || $accionErr === 'editar_dte') {
            $_SESSION['old_dte'] = $_POST;
        }
        $_SESSION['flash_error'] = $e->getMessage();
        $urlRedir = 'libro_compras.php?tipo=' . urlencode($filtroOperacion);
        if ($accionErr === 'editar_dte' && !empty($_POST['documento_id'])) {
            $urlRedir .= '&editar=' . (int)$_POST['documento_id'];
        }
        redirigir($urlRedir);
    }
}

$todasLasCuentas   = $empresaId > 0 ? $planCuentasService->listarPlanCuentas($empresaId, true) : [];
$cuentasImputables = array_values(array_filter(
    $todasLasCuentas,
    static fn(array $c): bool => (int)$c['es_imputable'] === 1
));

$resumenF29 = ($empresaId > 0 && $periodoId > 0)
    ? $rcvService->obtenerResumenF29Periodo($empresaId, $periodoId)
    : null;

$documentosRcv = ($empresaId > 0 && $periodoId > 0)
    ? $rcvService->listarDocumentosPeriodo($empresaId, $periodoId, $filtroOperacion === 'TODOS' ? null : $filtroOperacion)
    : [];

$fechaPorDefecto = date('Y-m-d');
if ($periodoActivo !== null) {
    $anioPer = (int)$periodoActivo['anio'];
    $mesPer  = (int)$periodoActivo['mes'];
    if ((int)date('Y') !== $anioPer || (int)date('n') !== $mesPer) {
        $fechaPorDefecto = sprintf('%04d-%02d-01', $anioPer, $mesPer);
    }
}

$oldDte = [];
if (isset($_SESSION['old_dte']) && is_array($_SESSION['old_dte'])) {
    $oldDte = $_SESSION['old_dte'];
    unset($_SESSION['old_dte']);
}

$docEnEdicion = null;
if ($editarId > 0 && $empresaId > 0) {
    $docEnEdicion = $rcvService->obtenerDocumentoConDetalle($empresaId, $editarId);
    if ($docEnEdicion === null || ($docEnEdicion['estado'] ?? '') !== 'VIGENTE') {
        $docEnEdicion = null;
    }
}

$nombresDte = [
    33 => '33 - Factura Electrónica',
    34 => '34 - Factura Exenta Electrónica',
    39 => '39 - Boleta Electrónica',
    41 => '41 - Boleta Exenta Electrónica',
    46 => '46 - Factura de Compra Electrónica',
    56 => '56 - Nota de Débito Electrónica',
    61 => '61 - Nota de Crédito Electrónica',
];
?>

<div class="page-header">
    <div>
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <h1 style="margin: 0;">Registro de Compras y Ventas (RCV SII)</h1>
            <?php if ($filtroOperacion === 'COMPRA'): ?>
                <span style="background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700;">VISTA: LIBRO DE COMPRAS</span>
            <?php elseif ($filtroOperacion === 'VENTA'): ?>
                <span style="background: #d1fae5; color: #065f46; border: 1px solid #6ee7b7; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700;">VISTA: LIBRO DE VENTAS</span>
            <?php else: ?>
                <span style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700;">VISTA CONSOLIDADA (COMPRAS + VENTAS)</span>
            <?php endif; ?>
        </div>
        <?php if ($empresaActiva !== null && $periodoActivo !== null): ?>
            <p>
                <?= e($empresaActiva['razon_social']) ?> &bull;
                Período: <strong><?= e(nombreMesChile((int)$periodoActivo['mes'])) ?> <?= (int)$periodoActivo['anio'] ?></strong>
            </p>
        <?php endif; ?>
    </div>
    <div style="display: flex; gap: 6px;" class="no-print">
        <a href="libro_compras.php?tipo=TODOS" class="btn <?= $filtroOperacion === 'TODOS' ? 'btn-primario' : 'btn-secundario' ?> btn-sm">Todos</a>
        <a href="libro_compras.php?tipo=COMPRA" class="btn <?= $filtroOperacion === 'COMPRA' ? 'btn-primario' : 'btn-secundario' ?> btn-sm">Libro Compras</a>
        <a href="libro_compras.php?tipo=VENTA" class="btn <?= $filtroOperacion === 'VENTA' ? 'btn-primario' : 'btn-secundario' ?> btn-sm">Libro Ventas</a>
        <button type="button" onclick="window.print()" class="btn btn-secundario btn-sm">Imprimir / PDF</button>
    </div>
</div>

<?php if ($periodoActivo === null): ?>
    <div class="card">
        <p style="color: var(--text-muted);">Abra un período fiscal en <a href="empresas.php">Cartera de Empresas</a> para registrar DTEs.</p>
    </div>
<?php else: ?>
    <!-- Resumen Tributario IVA del Período -->
    <?php if ($resumenF29 !== null): ?>
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Ventas Netas</div>
                <div class="kpi-valor" style="font-size: 18px;"><?= e(formatoClp($resumenF29['ventas_netas'])) ?></div>
                <small style="color: var(--text-muted);">IVA Débito: <?= e(formatoClp($resumenF29['iva_debito_fiscal'])) ?></small>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Compras Netas</div>
                <div class="kpi-valor" style="font-size: 18px;"><?= e(formatoClp($resumenF29['compras_netas'])) ?></div>
                <small style="color: var(--text-muted);">IVA Crédito: <?= e(formatoClp($resumenF29['iva_credito_fiscal'])) ?></small>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">IVA No Recuperable</div>
                <div class="kpi-valor" style="font-size: 18px;"><?= e(formatoClp($resumenF29['iva_no_recuperable'])) ?></div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">
                    <?= bccomp($resumenF29['iva_determinado_f29'], '0', 0) >= 0 ? 'IVA a Pagar F29' : 'Remanente Crédito' ?>
                </div>
                <div class="kpi-valor" style="font-size: 18px; color: #1d4ed8;">
                    <?= e(formatoClp(ltrim($resumenF29['iva_determinado_f29'], '-'))) ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Vista Previa de Importación CSV SII Pendiente de Confirmación -->
    <?php if ($previewCsv !== null && $periodoActivo['estado'] === 'ABIERTO'): ?>
        <?php $resPrev = $previewCsv['resumen']; ?>
        <div class="card no-print" style="border-left: 4px solid #1d4ed8;">
            <form method="POST" action="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" id="formConfirmarCsv">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="confirmar_csv">
                <input type="hidden" name="filas_payload" id="filas_payload" value="">

                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px;">
                    <div>
                        <h2 class="card-titulo" style="margin-bottom: 4px;">
                            Previsualización RCV SII: <?= e($previewCsv['nombre_archivo']) ?> (<?= e($previewCsv['tipo_operacion']) ?>)
                        </h2>
                        <p style="font-size: 13px; color: var(--text-muted); margin: 0;">
                            Total filas: <strong><?= (int)$resPrev['total'] ?></strong> &bull;
                            Válidas nuevas: <strong style="color: #15803d;"><?= (int)$resPrev['validas'] ?></strong> &bull;
                            Duplicadas: <strong><?= (int)$resPrev['duplicadas'] ?></strong> &bull;
                            Con error: <strong style="color: #b91c1c;"><?= (int)$resPrev['errores'] ?></strong> &bull;
                            Total válido: <strong><?= e(formatoClp($resPrev['total_valido'])) ?></strong>
                        </p>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button type="submit" formaction="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" name="accion" value="cancelar_csv" class="btn btn-secundario">
                            Descartar
                        </button>
                        <?php if ((int)$resPrev['validas'] > 0): ?>
                            <button type="submit" class="btn btn-primario">
                                Confirmar e Importar Seleccionados
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="tabla-responsive" style="max-height: 400px; overflow-y: auto;">
                    <table class="tabla-contable">
                        <thead>
                            <tr>
                                <th style="width: 36px; text-align: center;">Inc.</th>
                                <th>Línea</th>
                                <th>DTE / Folio</th>
                                <th>Fecha</th>
                                <th>RUT / Contraparte</th>
                                <th>Cuenta Imputación (Sugerida / Editable)</th>
                                <th class="num">Exento</th>
                                <th class="num">Neto</th>
                                <th class="num">IVA</th>
                                <th class="num">Total</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($previewCsv['filas'] as $idxFila => $f): ?>
                                <?php
                                $est = (string)$f['estado_validacion'];
                                $esValido = ($est === 'VALIDO');
                                $badgeClass = match ($est) {
                                    'VALIDO'    => 'badge-vigente',
                                    'DUPLICADO' => 'badge-regimen',
                                    default     => 'badge-anulado',
                                };
                                $cuentaSelFila = !empty($f['cuenta_sugerida_id'])
                                    ? (int)$f['cuenta_sugerida_id']
                                    : (int)$previewCsv['cuenta_resultado_id'];
                                ?>
                                <tr>
                                    <td style="text-align: center;">
                                        <?php if ($esValido): ?>
                                            <input type="checkbox" name="filas_seleccionadas[]" value="<?= (int)$idxFila ?>" checked>
                                        <?php else: ?>
                                            &mdash;
                                        <?php endif; ?>
                                    </td>
                                    <td>#<?= (int)$f['linea'] ?></td>
                                    <td>DTE <?= (int)$f['tipo_documento_sii'] ?> #<?= (int)$f['folio'] ?></td>
                                    <td><?= e((string)$f['fecha_emision']) ?></td>
                                    <td>
                                        <strong><?= e((string)$f['rut_contraparte']) ?></strong><br>
                                        <small style="color: var(--text-muted);"><?= e((string)$f['razon_social_contraparte']) ?></small>
                                    </td>
                                    <td>
                                        <?php if ($esValido): ?>
                                            <select name="cuenta_fila[<?= (int)$idxFila ?>]" class="form-control" style="font-size: 12px; padding: 4px 6px; min-width: 190px;">
                                                <?php foreach ($cuentasImputables as $ctaOpt): ?>
                                                    <option value="<?= (int)$ctaOpt['id'] ?>" <?= (int)$ctaOpt['id'] === $cuentaSelFila ? 'selected' : '' ?>>
                                                        <?= e($ctaOpt['codigo'] . ' - ' . $ctaOpt['nombre']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if (!empty($f['cuenta_sugerida_id'])): ?>
                                                <small style="color: #15803d; font-size: 11px;">Sugerida por historial RUT</small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color: var(--text-muted); font-size: 12px;">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= e(formatoClp((string)$f['monto_exento'])) ?></td>
                                    <td class="num"><?= e(formatoClp((string)$f['monto_neto'])) ?></td>
                                    <td class="num"><?= e(formatoClp((string)$f['monto_iva'])) ?></td>
                                    <td class="num"><strong><?= e(formatoClp((string)$f['monto_total'])) ?></strong></td>
                                    <td>
                                        <span class="badge <?= $badgeClass ?>"><?= e($est) ?></span>
                                        <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">
                                            <?= e((string)$f['mensaje_validacion']) ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- Importación Masiva CSV SII (oculta mientras se edita un DTE individual) -->
    <?php if ($periodoActivo['estado'] === 'ABIERTO' && $docEnEdicion === null): ?>
        <div class="card no-print">
            <h2 class="card-titulo">Importar Registro Masivo CSV desde SII (RCV)</h2>

            <form method="POST" action="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" enctype="multipart/form-data">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="previsualizar_csv">

                <div class="form-grid" style="align-items: end;">
                    <div class="campo">
                        <label for="csv_tipo_operacion">Libro del Archivo CSV *</label>
                        <select id="csv_tipo_operacion" name="csv_tipo_operacion" required>
                            <option value="COMPRA" <?= $filtroOperacion === 'COMPRA' ? 'selected' : '' ?>>Registro de Compras SII</option>
                            <option value="VENTA" <?= $filtroOperacion === 'VENTA' ? 'selected' : '' ?>>Registro de Ventas SII</option>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="archivo_csv">Archivo CSV SII (.csv) *</label>
                        <input type="file" id="archivo_csv" name="archivo_csv" accept=".csv,text/csv" required>
                    </div>

                    <div class="campo">
                        <label for="csv_cuenta_contraparte_id">Cuenta Contraparte por Defecto *</label>
                        <select id="csv_cuenta_contraparte_id" name="csv_cuenta_contraparte_id" required>
                            <option value="">-- Proveedores / Clientes --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="csv_cuenta_resultado_id">Cuenta Resultado / Activo por Defecto *</label>
                        <select id="csv_cuenta_resultado_id" name="csv_cuenta_resultado_id" required>
                            <option value="">-- Gasto / Costo / Ingreso --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="csv_cuenta_iva_id">Cuenta IVA (Crédito / Débito Fiscal)</label>
                        <select id="csv_cuenta_iva_id" name="csv_cuenta_iva_id">
                            <option value="">-- Seleccione Cuenta IVA --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="csv_prefijo_glosa">Prefijo Glosa Contable</label>
                        <input type="text" id="csv_prefijo_glosa" name="csv_prefijo_glosa" value="Centralización RCV SII">
                    </div>
                </div>

                <div style="margin-top: 14px;">
                    <button type="submit" class="btn btn-primario">Analizar y Previsualizar CSV</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- Formulario Registro / Edición DTE Individual Multi-Ítem -->
    <?php if ($periodoActivo['estado'] === 'ABIERTO'): ?>
        <?php
        $esEdicion = ($docEnEdicion !== null);
        $fuente = !empty($oldDte) ? $oldDte : ($esEdicion ? [
            'tipo_operacion'           => $docEnEdicion['tipo_operacion'],
            'tipo_documento_sii'       => $docEnEdicion['tipo_documento_sii'],
            'folio'                    => $docEnEdicion['folio'],
            'fecha_emision'            => $docEnEdicion['fecha_emision'],
            'rut_contraparte'          => $docEnEdicion['rut_contraparte'],
            'razon_social_contraparte' => $docEnEdicion['razon_social_contraparte'],
            'modo_ingreso'             => 'DESGLOSADO',
            'monto_total'              => bcadd((string)$docEnEdicion['monto_total'], '0', 0),
            'monto_neto'               => bcadd((string)$docEnEdicion['monto_neto'], '0', 0),
            'monto_exento'             => bcadd((string)$docEnEdicion['monto_exento'], '0', 0),
            'monto_iva'                => bcadd((string)$docEnEdicion['monto_iva'], '0', 0),
            'iva_no_recuperable'       => bcadd((string)$docEnEdicion['iva_no_recuperable'], '0', 0),
            'cuenta_contraparte_id'    => $docEnEdicion['cuenta_contraparte_id'],
            'cuenta_iva_id'            => $docEnEdicion['cuenta_iva_id'],
            'glosa'                    => $docEnEdicion['glosa'],
        ] : []);

        $valOp   = strtoupper((string)($fuente['tipo_operacion'] ?? ($filtroOperacion === 'VENTA' ? 'VENTA' : 'COMPRA')));
        $valTipo = (int)($fuente['tipo_documento_sii'] ?? 33);
        $valModo = strtoupper((string)($fuente['modo_ingreso'] ?? 'BRUTO'));
        $valCtaP = (int)($fuente['cuenta_contraparte_id'] ?? 0);
        $valCtaI = (int)($fuente['cuenta_iva_id'] ?? 0);

        $itemsFormulario = [];
        if (!empty($oldDte['item_cuenta_id']) && is_array($oldDte['item_cuenta_id'])) {
            foreach ($oldDte['item_cuenta_id'] as $idx => $ctaId) {
                $itemsFormulario[] = [
                    'cuenta_id' => (int)$ctaId,
                    'monto'     => (string)($oldDte['item_monto'][$idx] ?? '0'),
                ];
            }
        } elseif ($esEdicion && !empty($docEnEdicion['lineas_imputacion'])) {
            $itemsFormulario = $docEnEdicion['lineas_imputacion'];
        } else {
            $itemsFormulario = [['cuenta_id' => 0, 'monto' => '0']];
        }
        ?>

        <div class="card no-print" id="form-dte-card" style="border-left: 4px solid <?= $esEdicion ? '#d97706' : ($valOp === 'VENTA' ? '#059669' : '#2563eb') ?>;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h2 class="card-titulo" style="margin: 0;">
                    <?php if ($esEdicion): ?>
                        Editando DTE <?= (int)$docEnEdicion['tipo_documento_sii'] ?> Folio N° <?= (int)$docEnEdicion['folio'] ?>
                    <?php else: ?>
                        Registrar Documento Tributario Electrónico (DTE Individual)
                    <?php endif; ?>
                </h2>
                <?php if ($esEdicion): ?>
                    <a href="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" class="btn btn-secundario btn-sm">Cancelar Edición</a>
                <?php endif; ?>
            </div>

            <form method="POST" action="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" id="form-dte">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="<?= $esEdicion ? 'editar_dte' : 'registrar_dte' ?>">
                <?php if ($esEdicion): ?>
                    <input type="hidden" name="documento_id" value="<?= (int)$docEnEdicion['id'] ?>">
                <?php endif; ?>

                <div class="form-grid" style="align-items: end;">
                    <div class="campo">
                        <label for="tipo_operacion">Libro / Operación *</label>
                        <select id="tipo_operacion" name="tipo_operacion" onchange="recalcularItemsDte()" required>
                            <option value="COMPRA" <?= $valOp === 'COMPRA' ? 'selected' : '' ?>>COMPRA (Proveedor)</option>
                            <option value="VENTA" <?= $valOp === 'VENTA' ? 'selected' : '' ?>>VENTA (Cliente)</option>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="tipo_documento_sii">Tipo Documento SII *</label>
                        <select id="tipo_documento_sii" name="tipo_documento_sii" onchange="recalcularItemsDte()" required>
                            <?php foreach ($nombresDte as $cod => $desc): ?>
                                <option value="<?= $cod ?>" <?= $valTipo === $cod ? 'selected' : '' ?>><?= e($desc) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="folio">Folio DTE *</label>
                        <input type="number" id="folio" name="folio" min="1" placeholder="Ej: 1045" value="<?= e((string)($fuente['folio'] ?? '')) ?>" required>
                    </div>

                    <div class="campo">
                        <label for="fecha_emision">Fecha Emisión *</label>
                        <input type="date" id="fecha_emision" name="fecha_emision" value="<?= e((string)($fuente['fecha_emision'] ?? $fechaPorDefecto)) ?>" required>
                    </div>

                    <div class="campo">
                        <label for="rut_contraparte">RUT Emisor / Receptor *</label>
                        <input type="text" id="rut_contraparte" name="rut_contraparte" placeholder="76.543.210-K" value="<?= e((string)($fuente['rut_contraparte'] ?? '')) ?>" required>
                    </div>

                    <div class="campo">
                        <label for="razon_social_contraparte">Razón Social Contraparte *</label>
                        <input type="text" id="razon_social_contraparte" name="razon_social_contraparte" placeholder="Proveedor / Cliente SpA" value="<?= e((string)($fuente['razon_social_contraparte'] ?? '')) ?>" required>
                    </div>

                    <div class="campo">
                        <label for="modo_ingreso">Modo de Cálculo *</label>
                        <select id="modo_ingreso" name="modo_ingreso" onchange="toggleModoDte()">
                            <option value="BRUTO" <?= $valModo === 'BRUTO' ? 'selected' : '' ?>>Desde Monto Total (Calcula Neto + IVA 19%)</option>
                            <option value="DESGLOSADO" <?= $valModo === 'DESGLOSADO' ? 'selected' : '' ?>>Desglosado Manual (Neto / Exento / IVA)</option>
                        </select>
                    </div>

                    <div class="campo" id="grupo-monto-total">
                        <label for="monto_total">Monto Total Bruto ($) *</label>
                        <input type="number" id="monto_total" name="monto_total" min="0" step="1" value="<?= e((string)($fuente['monto_total'] ?? '0')) ?>" oninput="recalcularItemsDte(true)">
                    </div>

                    <div class="campo" id="grupo-monto-neto" style="display: none;">
                        <label for="monto_neto">Monto Neto Afecto ($)</label>
                        <input type="number" id="monto_neto" name="monto_neto" min="0" step="1" value="<?= e((string)($fuente['monto_neto'] ?? '0')) ?>" oninput="recalcularItemsDte(true)">
                    </div>

                    <div class="campo">
                        <label for="monto_exento">Monto Exento ($)</label>
                        <input type="number" id="monto_exento" name="monto_exento" min="0" step="1" value="<?= e((string)($fuente['monto_exento'] ?? '0')) ?>" oninput="recalcularItemsDte(true)">
                    </div>

                    <div class="campo" id="grupo-monto-iva" style="display: none;">
                        <label for="monto_iva">Monto IVA 19% ($)</label>
                        <input type="number" id="monto_iva" name="monto_iva" min="0" step="1" placeholder="Auto 19% si vacío" value="<?= e((string)($fuente['monto_iva'] ?? '')) ?>" oninput="recalcularItemsDte(true)">
                    </div>

                    <div class="campo">
                        <label for="iva_no_recuperable">IVA No Recuperable ($)</label>
                        <input type="number" id="iva_no_recuperable" name="iva_no_recuperable" min="0" step="1" value="<?= e((string)($fuente['iva_no_recuperable'] ?? '0')) ?>" oninput="recalcularItemsDte(true)">
                    </div>

                    <div class="campo">
                        <label for="cuenta_contraparte_id">Cuenta Contraparte (Proveedores/Clientes) *</label>
                        <select id="cuenta_contraparte_id" name="cuenta_contraparte_id" required>
                            <option value="">-- Seleccione Cuenta --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>" <?= $valCtaP === (int)$cta['id'] ? 'selected' : '' ?>><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="cuenta_iva_id">Cuenta IVA (Crédito / Débito Fiscal)</label>
                        <select id="cuenta_iva_id" name="cuenta_iva_id">
                            <option value="">-- Sin IVA / Exento --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>" <?= $valCtaI === (int)$cta['id'] ? 'selected' : '' ?>><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo" style="grid-column: span 3;">
                        <label for="glosa">Glosa Contable *</label>
                        <input type="text" id="glosa" name="glosa" placeholder="Ej: Compra insumos computacionales / Venta servicios consultoría" value="<?= e((string)($fuente['glosa'] ?? '')) ?>" required>
                    </div>
                </div>

                <!-- Líneas de Imputación Contable (Multi-ítem por factura) -->
                <div style="margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--border);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                        <div>
                            <strong style="font-size: 13px;">Distribución Contable por Ítems / Cuentas (Neto + Exento) *</strong>
                            <span id="estado-cuadratura-items" style="margin-left: 10px; font-size: 12px; font-weight: 600;"></span>
                        </div>
                        <button type="button" class="btn btn-secundario btn-sm" onclick="agregarFilaItemDte()">+ Agregar Ítem / Cuenta</button>
                    </div>

                    <div class="tabla-responsive">
                        <table class="tabla-contable" id="tabla-items-dte">
                            <thead>
                                <tr>
                                    <th style="width: 60%;">Cuenta Resultado / Activo (Gasto, Costo, Activo o Ingreso) *</th>
                                    <th style="width: 28%;" class="num">Monto Neto / Exento ($) *</th>
                                    <th style="width: 12%; text-align: center;">Quitar</th>
                                </tr>
                            </thead>
                            <tbody id="tbody-items-dte">
                                <?php foreach ($itemsFormulario as $it): ?>
                                    <tr class="fila-item-dte">
                                        <td>
                                            <select name="item_cuenta_id[]" required style="width: 100%;">
                                                <option value="">-- Seleccione Cuenta Contable --</option>
                                                <?php foreach ($cuentasImputables as $cta): ?>
                                                    <option value="<?= (int)$cta['id'] ?>" <?= (int)$it['cuenta_id'] === (int)$cta['id'] ? 'selected' : '' ?>>
                                                        <?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="num">
                                            <input type="number" name="item_monto[]" min="0" step="1" class="input-monto-item" value="<?= e((string)$it['monto']) ?>" oninput="recalcularItemsDte(false)" required style="width: 100%; text-align: right;">
                                        </td>
                                        <td style="text-align: center;">
                                            <button type="button" class="btn btn-peligro btn-sm" onclick="eliminarFilaItemDte(this)" title="Eliminar línea">&times;</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div style="margin-top: 16px; display: flex; gap: 10px; align-items: center;">
                    <button type="submit" class="btn btn-primario">
                        <?= $esEdicion ? 'Guardar Cambios y Regenerar Asiento' : 'Registrar DTE y Generar Asiento' ?>
                    </button>
                    <?php if ($esEdicion): ?>
                        <a href="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" class="btn btn-secundario">Cancelar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- Tabla de Documentos Registrados -->
    <div class="card">
        <h2 class="card-titulo">Documentos Tributarios del Período (<?= count($documentosRcv) ?>)</h2>

        <?php if (empty($documentosRcv)): ?>
            <p style="color: var(--text-muted);">No hay documentos registrados bajo el filtro actual.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>Operación</th>
                            <th>Tipo / Folio</th>
                            <th>Fecha</th>
                            <th>RUT / Contraparte</th>
                            <th class="num">Exento</th>
                            <th class="num">Neto</th>
                            <th class="num">IVA</th>
                            <th class="num">Total</th>
                            <th>Estado</th>
                            <th class="no-print">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documentosRcv as $doc): ?>
                            <?php $estaAnulado = (($doc['estado'] ?? 'VIGENTE') === 'ANULADO'); ?>
                            <tr style="<?= $estaAnulado ? 'opacity: 0.65;' : '' ?>">
                                <td>
                                    <?php if ($doc['tipo_operacion'] === 'VENTA'): ?>
                                        <span class="badge" style="background: #d1fae5; color: #065f46; border: 1px solid #6ee7b7;">VENTA</span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd;">COMPRA</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong>DTE <?= (int)$doc['tipo_documento_sii'] ?></strong> #<?= (int)$doc['folio'] ?></td>
                                <td><?= e($doc['fecha_emision']) ?></td>
                                <td>
                                    <strong><?= e($doc['rut_contraparte']) ?></strong><br>
                                    <small style="color: var(--text-muted);"><?= e($doc['razon_social_contraparte']) ?></small>
                                </td>
                                <td class="num"><?= e(formatoClp(bcadd((string)$doc['monto_exento'], '0', 0))) ?></td>
                                <td class="num"><?= e(formatoClp(bcadd((string)$doc['monto_neto'], '0', 0))) ?></td>
                                <td class="num"><?= e(formatoClp(bcadd((string)$doc['monto_iva'], '0', 0))) ?></td>
                                <td class="num"><strong><?= e(formatoClp(bcadd((string)$doc['monto_total'], '0', 0))) ?></strong></td>
                                <td>
                                    <span class="badge <?= $estaAnulado ? 'badge-anulado' : 'badge-vigente' ?>">
                                        <?= e($doc['estado']) ?>
                                    </span>
                                </td>
                                <td class="no-print">
                                    <?php if (!$estaAnulado && $periodoActivo['estado'] === 'ABIERTO'): ?>
                                        <div style="display: flex; gap: 6px; align-items: center;">
                                            <a href="libro_compras.php?tipo=<?= e($filtroOperacion) ?>&editar=<?= (int)$doc['id'] ?>#form-dte-card" class="btn btn-secundario btn-sm">Editar</a>
                                            <form method="POST" action="libro_compras.php?tipo=<?= e($filtroOperacion) ?>" style="display: inline;"
                                                    onsubmit="const m = prompt('Ingrese el motivo de anulación del DTE:'); if(!m || m.trim().length < 5){ alert('Debe ingresar un motivo válido (mín. 5 caracteres).'); return false; } this.motivo.value = m.trim(); return true;">
                                                <?= campoCsrf() ?>
                                                <input type="hidden" name="accion" value="anular_dte">
                                                <input type="hidden" name="documento_id" value="<?= (int)$doc['id'] ?>">
                                                <input type="hidden" name="motivo" value="">
                                                <button type="submit" class="btn btn-peligro btn-sm">Anular</button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted); font-size: 12px;">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <?php
                        $totExento = '0'; $totNeto = '0'; $totIva = '0'; $totTotal = '0';
                        foreach ($documentosRcv as $d) {
                            if (($d['estado'] ?? 'VIGENTE') !== 'VIGENTE') continue;
                            $op = ((int)$d['tipo_documento_sii'] === 61) ? 'bcsub' : 'bcadd';
                            $totExento = $op($totExento, bcadd((string)$d['monto_exento'], '0', 0), 0);
                            $totNeto   = $op($totNeto, bcadd((string)$d['monto_neto'], '0', 0), 0);
                            $totIva    = $op($totIva, bcadd((string)$d['monto_iva'], '0', 0), 0);
                            $totTotal  = $op($totTotal, bcadd((string)$d['monto_total'], '0', 0), 0);
                        }
                        ?>
                        <tr style="font-weight: 700; background: #f8fafc; border-top: 2px solid var(--border);">
                            <td colspan="4">Totales Documentos Vigentes (<?= e($filtroOperacion) ?>)</td>
                            <td class="num"><?= e(formatoClp($totExento)) ?></td>
                            <td class="num"><?= e(formatoClp($totNeto)) ?></td>
                            <td class="num"><?= e(formatoClp($totIva)) ?></td>
                            <td class="num"><?= e(formatoClp($totTotal)) ?></td>
                            <td>&mdash;</td>
                            <td class="no-print">&mdash;</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<template id="tpl-item-dte">
    <tr class="fila-item-dte">
        <td>
            <select name="item_cuenta_id[]" required style="width: 100%;">
                <option value="">-- Seleccione Cuenta Contable --</option>
                <?php foreach ($cuentasImputables as $cta): ?>
                    <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td class="num">
            <input type="number" name="item_monto[]" min="0" step="1" class="input-monto-item" value="0" oninput="recalcularItemsDte(false)" required style="width: 100%; text-align: right;">
        </td>
        <td style="text-align: center;">
            <button type="button" class="btn btn-peligro btn-sm" onclick="eliminarFilaItemDte(this)" title="Eliminar línea">&times;</button>
        </td>
    </tr>
</template>

<script>
function toggleModoDte() {
    const modo = document.getElementById('modo_ingreso').value;
    const grpTotal = document.getElementById('grupo-monto-total');
    const grpNeto  = document.getElementById('grupo-monto-neto');
    const grpIva   = document.getElementById('grupo-monto-iva');

    if (modo === 'DESGLOSADO') {
        grpTotal.style.display = 'none';
        grpNeto.style.display  = 'flex';
        grpIva.style.display   = 'flex';
    } else {
        grpTotal.style.display = 'flex';
        grpNeto.style.display  = 'none';
        grpIva.style.display   = 'none';
    }
    recalcularItemsDte(false);
}

function obtenerBaseEsperadaDte() {
    const tipoOp = document.getElementById('tipo_operacion').value;
    const tipoDte = parseInt(document.getElementById('tipo_documento_sii').value || '33', 10);
    const modo = document.getElementById('modo_ingreso').value;
    const exento = Math.max(0, parseInt(document.getElementById('monto_exento').value || '0', 10) || 0);
    const ivaNoRec = Math.max(0, parseInt(document.getElementById('iva_no_recuperable').value || '0', 10) || 0);

    if (tipoDte === 34 || tipoDte === 41) {
        const bruto = Math.max(0, parseInt(document.getElementById('monto_total').value || '0', 10) || 0);
        return exento > 0 ? exento : bruto;
    }

    let base = 0;
    if (modo === 'BRUTO') {
        const bruto = Math.max(0, parseInt(document.getElementById('monto_total').value || '0', 10) || 0);
        const neto = Math.round(bruto / 1.19);
        base = neto + exento;
    } else {
        const neto = Math.max(0, parseInt(document.getElementById('monto_neto').value || '0', 10) || 0);
        base = neto + exento;
    }

    if (tipoOp === 'COMPRA') {
        base += ivaNoRec;
    }
    return base;
}

function recalcularItemsDte(autoActualizarUnico = false) {
    const card = document.getElementById('form-dte-card');
    const esEdicion = document.querySelector('input[name="accion"]')?.value === 'editar_dte';
    if (card && !esEdicion) {
        const op = document.getElementById('tipo_operacion')?.value || 'COMPRA';
        card.style.borderLeftColor = (op === 'VENTA') ? '#059669' : '#2563eb';
    }
    const baseEsperada = obtenerBaseEsperadaDte();
    const inputs = document.querySelectorAll('#tbody-items-dte .input-monto-item');

    if (autoActualizarUnico && inputs.length === 1) {
        inputs[0].value = baseEsperada;
    }

    let sumaItems = 0;
    inputs.forEach(inp => {
        sumaItems += Math.max(0, parseInt(inp.value || '0', 10) || 0);
    });

    const badge = document.getElementById('estado-cuadratura-items');
    if (!badge) return;

    const diff = baseEsperada - sumaItems;
    const fmt = n => '$' + n.toLocaleString('es-CL');

    if (baseEsperada === 0 && sumaItems === 0) {
        badge.textContent = '';
    } else if (diff === 0) {
        badge.style.color = '#15803d';
        badge.textContent = `✓ Cuadrado (${fmt(sumaItems)})`;
    } else {
        badge.style.color = '#b91c1c';
        badge.textContent = `Base DTE: ${fmt(baseEsperada)} | Ítems: ${fmt(sumaItems)} (Diferencia: ${fmt(diff)})`;
    }
}

function agregarFilaItemDte() {
    const tpl = document.getElementById('tpl-item-dte');
    const tbody = document.getElementById('tbody-items-dte');
    if (!tpl || !tbody) return;
    const clone = tpl.content.cloneNode(true);
    tbody.appendChild(clone);
    recalcularItemsDte(false);
}

function eliminarFilaItemDte(btn) {
    const tbody = document.getElementById('tbody-items-dte');
    if (!tbody) return;
    if (tbody.querySelectorAll('.fila-item-dte').length <= 1) {
        alert('El documento debe tener al menos una línea de imputación contable.');
        return;
    }
    btn.closest('tr').remove();
    recalcularItemsDte(false);
}

document.addEventListener('DOMContentLoaded', () => {
    toggleModoDte();
    recalcularItemsDte(false);
});
</script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const formConfirmar = document.getElementById('formConfirmarCsv');
    if (!formConfirmar) return;

    formConfirmar.addEventListener('submit', () => {
        const campoPayload = document.getElementById('filas_payload');
        if (!campoPayload) return;

        const indices = [];
        const cuentas = {};

        // Recolecta filas seleccionadas y deshabilita los checkboxes para no saturar POST
        formConfirmar.querySelectorAll('input[name="filas_seleccionadas[]"]').forEach(chk => {
            if (chk.checked) {
                indices.push(parseInt(chk.value, 10));
            }
            chk.disabled = true;
        });

        // Recolecta cuentas asignadas por fila y deshabilita los selects para no saturar POST
        formConfirmar.querySelectorAll('select[name^="cuenta_fila["]').forEach(sel => {
            const match = sel.name.match(/\[(\d+)\]/);
            if (match) {
                cuentas[match[1]] = parseInt(sel.value, 10) || 0;
            }
            sel.disabled = true;
        });

        // Empaqueta todo en 1 sola variable POST en formato JSON
        campoPayload.value = JSON.stringify({ indices, cuentas });
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
