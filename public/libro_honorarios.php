<?php

declare(strict_types=1);

$tituloPagina = 'Honorarios (BHE 15,25%)';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Cuentas/PlanCuentasService.php';
require_once __DIR__ . '/../src/Contabilidad/AsientoService.php';

$rutaCalcBhe = __DIR__ . '/../src/Tributario/CalculadoraHonorariosService.php';
if (file_exists($rutaCalcBhe)) {
    require_once $rutaCalcBhe;
}

require_once __DIR__ . '/../src/Tributario/LibroHonorariosService.php';
require_once __DIR__ . '/../src/Tributario/ServicioAnulacionHonorariosService.php';

/** @var PDO $pdo */
/** @var array<string, mixed> $usuarioActual */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

$empresaId = $empresaActiva !== null ? (int)$empresaActiva['id'] : 0;
$periodoId = $periodoActivo !== null ? (int)$periodoActivo['id'] : 0;
$usuarioId = (int)$usuarioActual['id'];

$auditoriaService       = new AuditoriaService($pdo);
$planCuentasService     = new PlanCuentasService($pdo, $auditoriaService);
$asientoService         = new AsientoService($pdo);
$honorariosService      = new LibroHonorariosService($pdo, $asientoService);
$anulacionHonorariosSrv = new ServicioAnulacionHonorariosService($pdo, $asientoService);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $empresaId > 0 && $periodoId > 0) {
    try {
        validarCsrf($_POST['csrf_token'] ?? null);
        $rolUsuario = strtoupper(trim((string)($usuarioActual['rol'] ?? 'AUDITOR')));
        if (!in_array($rolUsuario, ['ADMIN', 'CONTADOR'], true)) {
            throw new RuntimeException('Acceso denegado: el rol ' . $rolUsuario . ' solo tiene permisos de lectura en el Libro de Honorarios (BHE).');
        }
        $accion = (string)($_POST['accion'] ?? '');

        if ($accion === 'registrar_bhe') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden registrar boletas de honorarios en un período fiscal CERRADO.');
            }

            $datosBhe = [
                'numero_boleta'       => (int)($_POST['numero_boleta'] ?? 0),
                'rut_profesional'     => trim((string)($_POST['rut_profesional'] ?? '')),
                'razon_social'        => trim((string)($_POST['razon_social'] ?? '')),
                'fecha_emision'       => trim((string)($_POST['fecha_emision'] ?? '')),
                'modo_calculo'        => strtoupper(trim((string)($_POST['modo_calculo'] ?? 'BRUTO'))),
                'monto_ingresado'     => trim((string)($_POST['monto_ingresado'] ?? '0')),
                'glosa'               => trim((string)($_POST['glosa'] ?? '')),
                'cuenta_gasto_id'     => (int)($_POST['cuenta_gasto_id'] ?? 0),
                'cuenta_retencion_id' => (int)($_POST['cuenta_retencion_id'] ?? 0),
                'cuenta_por_pagar_id' => (int)($_POST['cuenta_por_pagar_id'] ?? 0),
                'usuario_id'          => $usuarioId,
            ];

            $resultado = $honorariosService->registrarBoleta($empresaId, $periodoId, $datosBhe);

            $_SESSION['flash_exito'] = sprintf(
                'Boleta de Honorarios N° %d contabilizada correctamente (BHE #%d / Asiento #%d).',
                $datosBhe['numero_boleta'],
                $resultado['boleta_id'],
                $resultado['asiento_id']
            );
            redirigir('libro_honorarios.php');
        }

        if ($accion === 'guardar_correccion_monetaria') {
            $anioCm = (int)($_POST['anio_cm'] ?? ($periodoActivo['anio'] ?? date('Y')));
            $porcentajes = is_array($_POST['porcentaje'] ?? null) ? $_POST['porcentaje'] : [];
            $honorariosService->guardarPorcentajesCorreccionMonetaria($anioCm, $porcentajes);

            $_SESSION['flash_exito'] = "Tabla de Corrección Monetaria SII {$anioCm} actualizada (valores negativos normalizados a 0,00%).";
            redirigir("libro_honorarios.php?anio_dj={$anioCm}");
        }

        if ($accion === 'anular_bhe') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden anular boletas en un período fiscal CERRADO.');
            }

            $boletaId = (int)($_POST['boleta_id'] ?? 0);
            $motivo   = trim((string)($_POST['motivo'] ?? ''));

            $anulacionHonorariosSrv->anularBoleta($empresaId, $boletaId, $usuarioId, $motivo);
            $_SESSION['flash_exito'] = "Boleta de Honorarios #{$boletaId} anulada mediante contra-asiento contable.";

            redirigir('libro_honorarios.php');
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
        redirigir('libro_honorarios.php');
    }
}

$todasLasCuentas   = $empresaId > 0 ? $planCuentasService->listarPlanCuentas($empresaId, true) : [];
$cuentasImputables = array_values(array_filter(
    $todasLasCuentas,
    static fn(array $c): bool => (int)$c['es_imputable'] === 1
));

// Listar boletas del período y calcular totales vigentes con BCMath
$boletasPeriodo = [];
$totalBruto     = '0';
$totalRetencion = '0';
$totalLiquido   = '0';

if ($empresaId > 0 && $periodoId > 0) {
    $stmtBhe = $pdo->prepare("
        SELECT id, numero_boleta, rut_profesional, razon_social, fecha_emision,
                monto_bruto, monto_retencion, monto_liquido, tasa_retencion,
                modo_calculo, glosa, estado
        FROM libro_honorarios
        WHERE empresa_id = :empresa_id
            AND periodo_id = :periodo_id
        ORDER BY fecha_emision DESC, numero_boleta DESC
    ");
    $stmtBhe->execute([
        ':empresa_id' => $empresaId,
        ':periodo_id' => $periodoId,
    ]);
    $boletasPeriodo = $stmtBhe->fetchAll(PDO::FETCH_ASSOC);

    foreach ($boletasPeriodo as $bhe) {
        if (($bhe['estado'] ?? 'VIGENTE') !== 'ANULADO') {
            $totalBruto     = bcadd($totalBruto, bcadd((string)$bhe['monto_bruto'], '0', 0), 0);
            $totalRetencion = bcadd($totalRetencion, bcadd((string)$bhe['monto_retencion'], '0', 0), 0);
            $totalLiquido   = bcadd($totalLiquido, bcadd((string)$bhe['monto_liquido'], '0', 0), 0);
        }
    }
}

$fechaPorDefecto = date('Y-m-d');
if ($periodoActivo !== null) {
    $anioPer = (int)$periodoActivo['anio'];
    $mesPer  = (int)$periodoActivo['mes'];
    if ((int)date('Y') !== $anioPer || (int)date('n') !== $mesPer) {
        $fechaPorDefecto = sprintf('%04d-%02d-01', $anioPer, $mesPer);
    }
}
?>

<div class="page-header">
    <div>
        <h1>Libro de Honorarios Electrónicos (BHE SII 2026)</h1>
        <?php if ($empresaActiva !== null && $periodoActivo !== null): ?>
            <p>
                <?= e($empresaActiva['razon_social']) ?> &bull;
                Período: <strong><?= e(nombreMesChile((int)$periodoActivo['mes'])) ?> <?= (int)$periodoActivo['anio'] ?></strong>
                &bull; Tasa Retención Vigente: <strong>15,25%</strong>
            </p>
        <?php endif; ?>
    </div>
    <button type="button" class="btn btn-secundario no-print" onclick="window.print()">Imprimir Libro BHE</button>
</div>

<?php if ($periodoActivo === null): ?>
    <div class="card">
        <p style="color: var(--text-muted);">Abra un período fiscal en <a href="empresas.php">Cartera de Empresas</a> para registrar Boletas de Honorarios.</p>
    </div>
<?php else: ?>
    <!-- Resumen Mensual BHE / F29 Código 151 -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Total Honorarios Brutos</div>
            <div class="kpi-valor" style="font-size: 19px;"><?= e(formatoClp($totalBruto)) ?></div>
            <small style="color: var(--text-muted);">Gasto tributario del período</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Retención 15,25% (F29 Cód. 151)</div>
            <div class="kpi-valor" style="font-size: 19px; color: #1d4ed8;"><?= e(formatoClp($totalRetencion)) ?></div>
            <small style="color: var(--text-muted);">Impuesto único segunda categoría a declarar</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Total Líquido a Pagar</div>
            <div class="kpi-valor" style="font-size: 19px;"><?= e(formatoClp($totalLiquido)) ?></div>
            <small style="color: var(--text-muted);">Monto neto transferible a prestadores</small>
        </div>
    </div>

    <!-- Formulario Registro BHE -->
    <?php if ($periodoActivo['estado'] === 'ABIERTO'): ?>
        <div class="card no-print">
            <h2 class="card-titulo">Registrar Boleta de Honorarios Electrónica (BHE)</h2>

            <form method="POST" action="libro_honorarios.php">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="registrar_bhe">

                <div class="form-grid">
                    <div class="campo">
                        <label for="numero_boleta">N° Boleta Honorarios *</label>
                        <input type="number" id="numero_boleta" name="numero_boleta" min="1" placeholder="Ej: 154" required>
                    </div>

                    <div class="campo">
                        <label for="fecha_emision">Fecha Emisión *</label>
                        <input type="date" id="fecha_emision" name="fecha_emision" value="<?= e($fechaPorDefecto) ?>" required>
                    </div>

                    <div class="campo">
                        <label for="rut_profesional">RUT Prestador / Profesional *</label>
                        <input type="text" id="rut_profesional" name="rut_profesional" placeholder="12.345.678-5" required>
                    </div>

                    <div class="campo">
                        <label for="razon_social">Nombre / Razón Social Prestador *</label>
                        <input type="text" id="razon_social" name="razon_social" placeholder="Nombre completo del profesional" required>
                    </div>

                    <div class="campo">
                        <label for="modo_calculo">Base de Cálculo *</label>
                        <select id="modo_calculo" name="modo_calculo" onchange="recalcularBhePreview()">
                            <option value="BRUTO">Desde Monto Bruto (Descuenta 15,25%)</option>
                            <option value="LIQUIDO">Desde Monto Líquido Pactado (Agrega retención)</option>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="monto_ingresado">Monto Base ($) *</label>
                        <input type="number" id="monto_ingresado" name="monto_ingresado" min="1" step="1" value="0"
                                oninput="recalcularBhePreview()" required>
                    </div>

                    <div class="campo">
                        <label for="cuenta_gasto_id">Cuenta Gasto Honorarios (Debe) *</label>
                        <select id="cuenta_gasto_id" name="cuenta_gasto_id" required>
                            <option value="">-- Seleccione Cuenta Gasto --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="cuenta_retencion_id">Cuenta Retención 15,25% F29 (Haber) *</label>
                        <select id="cuenta_retencion_id" name="cuenta_retencion_id" required>
                            <option value="">-- Seleccione Pasivo Retención --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo">
                        <label for="cuenta_por_pagar_id">Cuenta Honorarios por Pagar / Banco (Haber) *</label>
                        <select id="cuenta_por_pagar_id" name="cuenta_por_pagar_id" required>
                            <option value="">-- Seleccione Cuenta Pago --</option>
                            <?php foreach ($cuentasImputables as $cta): ?>
                                <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="campo" style="grid-column: span 2;">
                        <label for="glosa">Glosa / Descripción del Servicio Profesional *</label>
                        <input type="text" id="glosa" name="glosa" placeholder="Ej: Asesoría contable y tributaria mensual" required>
                    </div>
                </div>

                <!-- Vista previa de desglose tributario 15,25% -->
                <div style="margin-top: 14px; padding: 12px 16px; background: #f8fafc; border: 1px solid var(--border-color); border-radius: 6px; display: flex; flex-wrap: wrap; gap: 24px; font-size: 13px;">
                    <div>Bruto: <strong id="prev-bhe-bruto">$0</strong></div>
                    <div>Retención (15,25%): <strong id="prev-bhe-ret" style="color: #1d4ed8;">$0</strong></div>
                    <div>Líquido a Pagar: <strong id="prev-bhe-liq" style="color: #166534;">$0</strong></div>
                </div>

                <div style="margin-top: 16px;">
                    <button type="submit" class="btn btn-primario">Registrar BHE y Generar Asiento</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- Tabla de Boletas Registradas -->
    <div class="card">
        <h2 class="card-titulo">Boletas de Honorarios del Período (<?= count($boletasPeriodo) ?>)</h2>

        <?php if (empty($boletasPeriodo)): ?>
            <p style="color: var(--text-muted);">No hay boletas de honorarios registradas en este período fiscal.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>N° BHE</th>
                            <th>Fecha</th>
                            <th>RUT / Prestador</th>
                            <th>Glosa</th>
                            <th class="num">Bruto</th>
                            <th class="num">Ret. 15,25%</th>
                            <th class="num">Líquido</th>
                            <th>Estado</th>
                            <th class="no-print">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($boletasPeriodo as $bhe): ?>
                            <?php $estaAnulada = (($bhe['estado'] ?? 'VIGENTE') === 'ANULADO'); ?>
                            <tr style="<?= $estaAnulada ? 'opacity: 0.65;' : '' ?>">
                                <td><strong>#<?= (int)$bhe['numero_boleta'] ?></strong></td>
                                <td><?= e($bhe['fecha_emision']) ?></td>
                                <td>
                                    <strong><?= e($bhe['rut_profesional']) ?></strong><br>
                                    <small style="color: var(--text-muted);"><?= e($bhe['razon_social']) ?></small>
                                </td>
                                <td><?= e($bhe['glosa']) ?></td>
                                <td class="num"><?= e(formatoClp(bcadd((string)$bhe['monto_bruto'], '0', 0))) ?></td>
                                <td class="num"><?= e(formatoClp(bcadd((string)$bhe['monto_retencion'], '0', 0))) ?></td>
                                <td class="num"><strong><?= e(formatoClp(bcadd((string)$bhe['monto_liquido'], '0', 0))) ?></strong></td>
                                <td>
                                    <span class="badge <?= $estaAnulada ? 'badge-anulado' : 'badge-vigente' ?>">
                                        <?= e($bhe['estado']) ?>
                                    </span>
                                </td>
                                <td class="no-print">
                                    <?php if (!$estaAnulada && $periodoActivo['estado'] === 'ABIERTO'): ?>
                                        <form method="POST" action="libro_honorarios.php"
                                                onsubmit="const m = prompt('Ingrese el motivo de anulación de la BHE:'); if(!m || m.trim().length < 5){ alert('Debe ingresar un motivo válido (mín. 5 caracteres).'); return false; } this.motivo.value = m.trim(); return true;">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="accion" value="anular_bhe">
                                            <input type="hidden" name="boleta_id" value="<?= (int)$bhe['id'] ?>">
                                            <input type="hidden" name="motivo" value="">
                                            <button type="submit" class="btn btn-peligro btn-sm">Anular</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color: var(--text-muted); font-size: 12px;">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <!-- Consolidado Anual Declaración Jurada 1879 (SII) -->
    <?php
    $anioDj = isset($_GET['anio_dj']) && (int)$_GET['anio_dj'] >= 2000
        ? (int)$_GET['anio_dj']
        : (int)$periodoActivo['anio'];
    $porcentajesCm = $honorariosService->obtenerPorcentajesCorreccionMonetaria($anioDj);
    $dj1879        = $honorariosService->obtenerConsolidadoDj1879($empresaId, $anioDj);
    $totDj         = $dj1879['totales'];
    ?>
    <div class="card" style="margin-top: 20px; border-left: 4px solid #0f172a;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px;">
            <div>
                <h2 class="card-titulo" style="margin-bottom: 4px;">
                    Declaración Jurada Anual 1879 (SII) &mdash; Año Comercial <?= (int)$dj1879['anio_comercial'] ?> (AT <?= (int)$dj1879['anio_tributario'] ?>)
                </h2>
                <p style="font-size: 13px; color: var(--text-muted); margin: 0;">
                    Consolidación anual por RUT de prestador (Art. 42 N° 2 LIR): <strong><?= (int)$totDj['cantidad_prestadores'] ?></strong> prestador(es) &bull;
                    <strong><?= (int)$totDj['cantidad_boletas'] ?></strong> BHE vigentes &bull;
                    Retención acumulada: <strong style="color: #1d4ed8;"><?= e(formatoClp($totDj['retencion_actualizada'])) ?></strong>
                </p>
            </div>
            <div class="no-print" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                <form method="GET" action="libro_honorarios.php" style="display: flex; gap: 6px; align-items: center;">
                    <label for="anio_dj" style="font-size: 12px; color: var(--text-muted); margin: 0;">Año Comercial:</label>
                    <select id="anio_dj" name="anio_dj" onchange="this.form.submit()" style="padding: 5px 8px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 13px;">
                        <?php for ($y = (int)$periodoActivo['anio'] + 1; $y >= (int)$periodoActivo['anio'] - 3; $y--): ?>
                            <option value="<?= $y ?>" <?= $y === $anioDj ? 'selected' : '' ?>><?= $y ?> (AT <?= $y + 1 ?>)</option>
                        <?php endfor; ?>
                    </select>
                </form>
                <a href="exportar_reporte.php?reporte=dj_1879&anio=<?= $anioDj ?>&formato=xls" class="btn btn-primario btn-sm">Exportar DJ 1879 Excel (.xlsx)</a>
                <a href="exportar_reporte.php?reporte=dj_1879&anio=<?= $anioDj ?>&formato=csv" class="btn btn-secundario btn-sm">Exportar CSV SII</a>
            </div>
        </div>

        <details class="no-print" style="margin-bottom: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px;">
            <summary style="cursor: pointer; font-weight: 600; font-size: 13px; color: #0f172a;">
                Tabla Oficial Corrección Monetaria SII (<?= (int)$anioDj ?>) &mdash; Factores IPC aplicados a DJ 1879
            </summary>
            <form method="POST" action="libro_honorarios.php" style="margin-top: 12px;">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="guardar_correccion_monetaria">
                <input type="hidden" name="anio_cm" value="<?= (int)$anioDj ?>">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(105px, 1fr)); gap: 8px;">
                    <?php
                    $nombresMesesCm = [
                        0 => 'Cap. Inicial', 1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo',
                        4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio',
                        8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'
                    ];
                    foreach ($nombresMesesCm as $mIdx => $mLabel):
                        $pctVal    = (string)($porcentajesCm[$mIdx] ?? '0.00');
                        $pctNorm   = bccomp($pctVal, '0', 2) < 0 ? '0.00' : $pctVal;
                        $factorVal = bcadd('1', bcdiv($pctNorm, '100', 4), 4);
                    ?>
                        <div style="background: #fff; border: 1px solid #cbd5e1; border-radius: 6px; padding: 6px 8px;">
                            <label for="cm_<?= $mIdx ?>" style="display: block; font-size: 11px; color: #475569; margin-bottom: 3px; font-weight: 600;">
                                <?= e($mLabel) ?> (%)
                            </label>
                            <input
                                type="number"
                                step="0.01"
                                id="cm_<?= $mIdx ?>"
                                name="porcentaje[<?= $mIdx ?>]"
                                value="<?= e($pctVal) ?>"
                                oninput="actualizarFactorCm(<?= $mIdx ?>, this.value)"
                                style="width: 100%; padding: 4px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 13px; text-align: right;"
                            >
                            <small id="cm_factor_<?= $mIdx ?>" style="display: block; margin-top: 3px; font-size: 10.5px; color: #1d4ed8; text-align: right; font-variant-numeric: tabular-nums;">
                                Factor: &times;<?= e(number_format((float)$factorVal, 4, ',', '.')) ?>
                            </small>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 10px;">
                    <small style="color: #64748b;">
                        Regla Ley de la Renta: porcentajes negativos se igualan automáticamente a 0,00%. Impacta cálculo en pantalla y exportaciones Excel/CSV.
                    </small>
                    <button type="submit" class="btn btn-primario btn-sm">Guardar Factores SII <?= (int)$anioDj ?></button>
                </div>
            </form>
        </details>

        <?php if (empty($dj1879['prestadores'])): ?>
            <p style="color: var(--text-muted); margin: 0;">No existen boletas de honorarios vigentes registradas en el año comercial <?= $anioDj ?>.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>RUT Prestador</th>
                            <th>Nombre o Razón Social</th>
                            <th style="text-align: center;">Cant. BHE</th>
                            <th class="num">Tasa / Factor IPC</th>
                            <th class="num">Bruto Histórico</th>
                            <th class="num">Bruto Actualizado</th>
                            <th class="num">Ret. 15,25% Histórica</th>
                            <th class="num">Ret. 15,25% Actualizada</th>
                            <th class="num">Líquido Pagado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dj1879['prestadores'] as $p): ?>
                            <?php
                            $tasaStr   = number_format((float)($p['tasa_ipc_porcentaje'] ?? 0), 2, ',', '.');
                            $factorStr = number_format((float)($p['factor_ipc'] ?? 1), 4, ',', '.');
                            ?>
                            <tr>
                                <td><strong><?= e((string)$p['rut_profesional']) ?></strong></td>
                                <td><?= e((string)$p['razon_social']) ?></td>
                                <td style="text-align: center;"><?= (int)$p['cantidad_boletas'] ?></td>
                                <td class="num" style="white-space: nowrap;">
                                    <span style="font-weight: 600; color: #0f172a;">+<?= e($tasaStr) ?>%</span><br>
                                    <small style="color: #64748b;">(&times;<?= e($factorStr) ?>)</small>
                                </td>
                                <td class="num"><?= e(formatoClp((string)$p['bruto_historico'])) ?></td>
                                <td class="num"><?= e(formatoClp((string)$p['bruto_actualizado'])) ?></td>
                                <td class="num"><?= e(formatoClp((string)$p['retencion_historica'])) ?></td>
                                <td class="num"><strong style="color: #1d4ed8;"><?= e(formatoClp((string)$p['retencion_actualizada'])) ?></strong></td>
                                <td class="num"><?= e(formatoClp((string)$p['liquido_pagado'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fila-total">
                            <td colspan="2">TOTALES DECLARACIÓN JURADA 1879 (AT <?= (int)$dj1879['anio_tributario'] ?>)</td>
                            <td style="text-align: center;"><?= (int)$totDj['cantidad_boletas'] ?></td>
                            <td class="num">&mdash;</td>
                            <td class="num"><?= e(formatoClp((string)$totDj['bruto_historico'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$totDj['bruto_actualizado'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$totDj['retencion_historica'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$totDj['retencion_actualizada'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$totDj['liquido_pagado'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
<script>
function formatearClpJs(valor) {
    return '$' + Math.round(valor).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function recalcularBhePreview() {
    const modo = document.getElementById('modo_calculo').value;
    const monto = parseInt(document.getElementById('monto_ingresado').value || '0', 10) || 0;

    let bruto = 0;
    let retencion = 0;
    let liquido = 0;

    if (monto > 0) {
        if (modo === 'BRUTO') {
            bruto = monto;
            retencion = Math.round(bruto * 0.1525);
            liquido = bruto - retencion;
        } else {
            liquido = monto;
            bruto = Math.round(liquido / 0.8475);
            retencion = bruto - liquido;
        }
    }

    document.getElementById('prev-bhe-bruto').textContent = formatearClpJs(bruto);
    document.getElementById('prev-bhe-ret').textContent   = formatearClpJs(retencion);
    document.getElementById('prev-bhe-liq').textContent   = formatearClpJs(liquido);
}
function actualizarFactorCm(idx, valor) {
    const el = document.getElementById('cm_factor_' + idx);
    if (!el) return;
    const num = parseFloat(String(valor).replace(',', '.'));
    const pct = (!isNaN(num) && num > 0) ? num : 0;
    const factor = 1 + (pct / 100);
    el.textContent = 'Factor: ×' + factor.toFixed(4).replace('.', ',');
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>