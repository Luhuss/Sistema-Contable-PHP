<?php

declare(strict_types=1);

$tituloPagina = 'Cierre de Ejercicio Anual';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Contabilidad/AsientoService.php';
require_once __DIR__ . '/../src/Contabilidad/CierreAnualService.php';

/** @var PDO $pdo */
/** @var array<string, mixed> $usuarioActual */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

$empresaId = $empresaActiva !== null ? (int)$empresaActiva['id'] : 0;
$usuarioId = (int)$usuarioActual['id'];
$rolUsuario = strtoupper(trim((string)($usuarioActual['rol'] ?? 'AUDITOR')));
$puedeGestionarCierre = in_array($rolUsuario, ['ADMIN', 'CONTADOR'], true);

$auditoriaService   = new AuditoriaService($pdo);
$asientoService     = new AsientoService($pdo);
$cierreAnualService = new CierreAnualService($pdo, $asientoService, $auditoriaService);

$anioSeleccionado = isset($_GET['anio'])
    ? (int)$_GET['anio']
    : ($periodoActivo !== null ? (int)$periodoActivo['anio'] : (int)date('Y'));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $empresaId > 0) {
    try {
        validarCsrf($_POST['csrf_token'] ?? null);
        if (!$puedeGestionarCierre) {
            throw new RuntimeException('Acceso denegado: el rol ' . $rolUsuario . ' solo tiene permisos de lectura y simulación.');
        }
        $accion = (string)($_POST['accion'] ?? '');

        if ($accion === 'ejecutar_cierre_anual') {
            $anioCerrar         = (int)($_POST['anio_cierre'] ?? 0);
            $generarApertura    = isset($_POST['generar_apertura']) && $_POST['generar_apertura'] === '1';
            $cerrarPeriodosAnio = isset($_POST['cerrar_periodos_anio']) && $_POST['cerrar_periodos_anio'] === '1';

            $res = $cierreAnualService->ejecutarCierreAnual(
                $empresaId,
                $anioCerrar,
                $usuarioId,
                $generarApertura,
                $cerrarPeriodosAnio
            );

            if ($res['periodo_apertura_id'] !== null) {
                $_SESSION['periodo_activo_id'] = (int)$res['periodo_apertura_id'];
            }

            $msg = "Cierre anual {$anioCerrar} ejecutado correctamente.";
            if ($res['asiento_cierre_id'] !== null) {
                $msg .= " Asiento de Cierre #{$res['asiento_cierre_id']}.";
            }
            if ($res['asiento_apertura_id'] !== null) {
                $msg .= " Asiento de Apertura " . ($anioCerrar + 1) . " #{$res['asiento_apertura_id']}.";
            }

            $_SESSION['flash_exito'] = $msg;
            redirigir('cierre_anual.php?anio=' . $anioCerrar);
        }

        if ($accion === 'revertir_cierre_anual') {
            $anioRevertir = (int)($_POST['anio_cierre'] ?? 0);
            $motivoRev    = trim((string)($_POST['motivo_reversa'] ?? ''));

            $resRev = $cierreAnualService->revertirCierreAnual(
                $empresaId,
                $anioRevertir,
                $usuarioId,
                $motivoRev
            );

            $_SESSION['periodo_activo_id'] = (int)$resRev['periodo_reabierto_id'];

            $msgRev = "Cierre anual {$anioRevertir} revertido mediante Contraasiento #{$resRev['contraasiento_cierre_id']}.";
            if ($resRev['contraasiento_apertura_id'] !== null) {
                $msgRev .= " Contraasiento de Apertura #{$resRev['contraasiento_apertura_id']}.";
            }
            $msgRev .= " El período Diciembre {$anioRevertir} quedó ABIERTO para ingresar ajustes.";

            $_SESSION['flash_exito'] = $msgRev;
            redirigir('cierre_anual.php?anio=' . $anioRevertir);
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
        redirigir('cierre_anual.php?anio=' . $anioSeleccionado);
    }
}

$simulacion = null;
$errorSim   = null;
if ($empresaId > 0) {
    try {
        $simulacion = $cierreAnualService->simularCierreAnual($empresaId, $anioSeleccionado);
    } catch (Throwable $e) {
        $errorSim = $e->getMessage();
    }
}
?>

<div class="page-header">
    <div>
        <h1>Cierre de Ejercicio Anual y Apertura (SII Chile)</h1>
        <?php if ($empresaActiva !== null): ?>
            <p>
                <?= e($empresaActiva['razon_social']) ?> &bull; RUT <?= e($empresaActiva['rut']) ?> &bull;
                Traspaso de cuentas de resultado y apertura de inventario patrimonial
            </p>
        <?php endif; ?>
    </div>

    <div class="no-print" style="display: flex; gap: 8px; align-items: center;">
        <form method="GET" action="cierre_anual.php" style="display: flex; gap: 6px; align-items: center;">
            <label for="anio" style="font-size: 13px; color: var(--text-muted); margin: 0;">Año Comercial:</label>
            <select id="anio" name="anio" onchange="this.form.submit()" style="padding: 6px 10px; border: 1px solid var(--border-color); border-radius: 6px;">
                <?php $baseAnio = $periodoActivo !== null ? (int)$periodoActivo['anio'] : (int)date('Y'); ?>
                <?php for ($y = $baseAnio + 1; $y >= $baseAnio - 3; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === $anioSeleccionado ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </form>
        <button type="button" class="btn btn-secundario" onclick="window.print()">Imprimir Borrador</button>
    </div>
</div>

<?php if ($errorSim !== null): ?>
    <div class="alerta alerta-error"><?= e($errorSim) ?></div>
<?php elseif ($simulacion !== null): ?>

    <?php if ($simulacion['ya_cerrado']): ?>
        <div class="alerta alerta-exito">
            <strong>Ejercicio Comercial <?= (int)$simulacion['anio_cierre'] ?> Cerrado:</strong>
            Ya existe el Asiento de Cierre #<?= (int)$simulacion['asiento_cierre_existente']['numero_asiento'] ?>
            (<?= e($simulacion['asiento_cierre_existente']['fecha']) ?>)
            <?php if ($simulacion['ya_aperturado']): ?>
                y el Asiento de Apertura <?= (int)$simulacion['anio_apertura'] ?> #<?= (int)$simulacion['asiento_apertura_existente']['numero_asiento'] ?>
                (<?= e($simulacion['asiento_apertura_existente']['fecha']) ?>).
            <?php endif; ?>
        </div>

        <?php if ($puedeGestionarCierre): ?>
        <div class="card no-print" style="border-left: 4px solid #b91c1c;">
            <h2 class="card-titulo" style="color: #991b1b;">Reversión Auditada de Cierre Anual (Ajustes / Omisiones Pre-F22)</h2>
            <p style="font-size: 13.5px; color: var(--text-muted); margin-bottom: 12px;">
                Si detectó un asiento omitido o una corrección monetaria pendiente en <strong><?= (int)$anioSeleccionado ?></strong>, puede revertir el cierre de forma inmutable. El sistema emitirá los <strong>contraasientos inversos</strong> (del cierre y de la apertura <?= (int)$simulacion['anio_apertura'] ?>) y reabrirá <strong>Diciembre <?= (int)$anioSeleccionado ?></strong>.
            </p>
            <form method="POST" action="cierre_anual.php?anio=<?= (int)$anioSeleccionado ?>" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="revertir_cierre_anual">
                <input type="hidden" name="anio_cierre" value="<?= (int)$anioSeleccionado ?>">

                <div class="campo" style="flex: 1; min-width: 280px;">
                    <label for="motivo_reversa">Motivo de Reversión (Obligatorio para Bitácora SII) *</label>
                    <input type="text" id="motivo_reversa" name="motivo_reversa" minlength="5" maxlength="160"
                           placeholder="Ej: Omisión de corrección monetaria activo fijo Art. 41 LIR" required>
                </div>

                <button type="submit" class="btn btn-peligro"
                        onclick="return confirm('¿Confirma revertir el Cierre Anual <?= (int)$anioSeleccionado ?> y la Apertura <?= (int)$simulacion['anio_apertura'] ?> mediante contraasientos auditados?');">
                    Revertir Cierre Anual <?= (int)$anioSeleccionado ?>
                </button>
            </form>
        </div>
        <?php else: ?>
        <div class="alerta alerta-info no-print">
            Modo <strong>Solo Lectura (<?= e($rolUsuario) ?>)</strong>: puede auditar los borradores de cierre y apertura, pero requiere rol <code>CONTADOR</code> o <code>ADMIN</code> para contabilizar o revertir el cierre anual.
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- KPIs del Cierre Anual -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Ingresos Acumulados <?= (int)$anioSeleccionado ?></div>
            <div class="kpi-valor" style="font-size: 19px; color: #166534;"><?= e(formatoClp((string)$simulacion['total_ingresos'])) ?></div>
            <small style="color: var(--text-muted);">Cuentas grupo 4 (Ingresos)</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Costos y Gastos <?= (int)$anioSeleccionado ?></div>
            <div class="kpi-valor" style="font-size: 19px; color: #991b1b;"><?= e(formatoClp((string)$simulacion['total_costos_gastos'])) ?></div>
            <small style="color: var(--text-muted);">Cuentas grupo 3 (Costos y Gastos)</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">
                <?= $simulacion['es_utilidad'] ? 'Utilidad Neta del Ejercicio' : 'Pérdida Neta del Ejercicio' ?>
            </div>
            <div class="kpi-valor" style="font-size: 19px; color: <?= $simulacion['es_utilidad'] ? '#1d4ed8' : '#991b1b' ?>;">
                <?= e(formatoClp(ltrim((string)$simulacion['resultado_ejercicio'], '-'))) ?>
            </div>
            <small style="color: var(--text-muted);">Destino: 2.3.02.201 Resultado del Ejercicio</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Inventario Activos Apertura <?= (int)$simulacion['anio_apertura'] ?></div>
            <div class="kpi-valor" style="font-size: 19px;"><?= e(formatoClp((string)$simulacion['total_activos'])) ?></div>
            <small style="color: var(--text-muted);">Pasivo + Patrimonio: <?= e(formatoClp((string)$simulacion['total_pasivos_pat'])) ?></small>
        </div>
    </div>

    <!-- Panel de Ejecución del Cierre -->
    <?php if (!$simulacion['ya_cerrado']): ?>
        <?php if ($puedeGestionarCierre): ?>
        <div class="card no-print" style="border-left: 4px solid #0f172a;">
            <h2 class="card-titulo">Ejecutar Cierre Contable Año Comercial <?= (int)$anioSeleccionado ?></h2>
            <form method="POST" action="cierre_anual.php?anio=<?= (int)$anioSeleccionado ?>">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="ejecutar_cierre_anual">
                <input type="hidden" name="anio_cierre" value="<?= (int)$anioSeleccionado ?>">

                <div style="display: flex; flex-wrap: wrap; gap: 18px; margin-bottom: 14px;">
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13.5px; cursor: pointer;">
                        <input type="checkbox" name="cerrar_periodos_anio" value="1" checked>
                        <span>Cerrar todos los períodos mensuales abiertos de <strong><?= (int)$anioSeleccionado ?></strong> tras contabilizar el cierre</span>
                    </label>

                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13.5px; cursor: pointer;">
                        <input type="checkbox" name="generar_apertura" value="1" checked>
                        <span>Generar automáticamente Asiento de Apertura en <strong>Enero <?= (int)$simulacion['anio_apertura'] ?></strong> (01/01/<?= (int)$simulacion['anio_apertura'] ?>)</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primario"
                        onclick="return confirm('¿Confirma ejecutar el Cierre Contable del año comercial <?= (int)$anioSeleccionado ?> y la apertura del ejercicio <?= (int)$simulacion['anio_apertura'] ?>? Esta operación quedará registrada en la bitácora de auditoría.');">
                    Contabilizar Cierre Anual <?= (int)$anioSeleccionado ?> y Apertura <?= (int)$simulacion['anio_apertura'] ?>
                </button>
            </form>
        </div>
        <?php else: ?>
        <div class="alerta alerta-info no-print">
            Modo <strong>Solo Lectura (<?= e($rolUsuario) ?>)</strong>: puede auditar los borradores de cierre y apertura, pero requiere rol <code>CONTADOR</code> o <code>ADMIN</code> para contabilizar o revertir el cierre anual.
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Vista Previa 1: Asiento de Cierre de Cuentas de Resultado -->
    <div class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <h2 class="card-titulo" style="margin: 0;">
                1. Borrador Asiento de Cierre de Resultado (31/12/<?= (int)$anioSeleccionado ?>)
            </h2>
            <span class="badge <?= $simulacion['cierre_cuadrado'] ? 'badge-abierto' : 'badge-cerrado' ?>">
                <?= $simulacion['cierre_cuadrado'] ? 'Partida Doble Cuadrada' : 'Descuadrado' ?>
            </span>
        </div>

        <?php if (empty($simulacion['lineas_cierre'])): ?>
            <p style="color: var(--text-muted); margin: 0;">No existen saldos pendientes en cuentas de Ingreso, Costo o Gasto para cerrar en <?= (int)$anioSeleccionado ?>.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>Código</th>
                            <th>Cuenta Contable</th>
                            <th>Clasificación</th>
                            <th>Glosa Línea</th>
                            <th class="num">Debe (Cargo)</th>
                            <th class="num">Haber (Abono)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($simulacion['lineas_cierre'] as $lc): ?>
                            <tr>
                                <td><code><?= e($lc['cuenta_codigo']) ?></code></td>
                                <td><strong><?= e($lc['cuenta_nombre']) ?></strong></td>
                                <td><span class="badge badge-regimen"><?= e($lc['tipo_cuenta']) ?></span></td>
                                <td style="font-size: 12.5px; color: var(--text-muted);"><?= e($lc['glosa_linea']) ?></td>
                                <td class="num"><?= bccomp($lc['debe'], '0', 0) > 0 ? e(formatoClp($lc['debe'])) : '&mdash;' ?></td>
                                <td class="num"><?= bccomp($lc['haber'], '0', 0) > 0 ? e(formatoClp($lc['haber'])) : '&mdash;' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fila-total">
                            <td colspan="4">TOTAL ASIENTO DE CIERRE EJERCICIO <?= (int)$anioSeleccionado ?></td>
                            <td class="num"><?= e(formatoClp((string)$simulacion['cierre_total_debe'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$simulacion['cierre_total_haber'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Vista Previa 2: Asiento de Apertura Ejercicio Siguiente -->
    <div class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <h2 class="card-titulo" style="margin: 0;">
                2. Borrador Asiento de Apertura Ejercicio <?= (int)$simulacion['anio_apertura'] ?> (01/01/<?= (int)$simulacion['anio_apertura'] ?>)
            </h2>
            <span class="badge <?= $simulacion['apertura_cuadrada'] ? 'badge-abierto' : 'badge-cerrado' ?>">
                <?= $simulacion['apertura_cuadrada'] ? 'Inventario Cuadrado' : 'Revisar Inventario' ?>
            </span>
        </div>

        <?php if (empty($simulacion['lineas_apertura'])): ?>
            <p style="color: var(--text-muted); margin: 0;">No existen saldos de Activo, Pasivo o Patrimonio para trasladar al ejercicio <?= (int)$simulacion['anio_apertura'] ?>.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>Código</th>
                            <th>Cuenta Contable</th>
                            <th>Clasificación</th>
                            <th>Glosa Línea</th>
                            <th class="num">Debe (Saldo Deudor)</th>
                            <th class="num">Haber (Saldo Acreedor)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($simulacion['lineas_apertura'] as $la): ?>
                            <tr>
                                <td><code><?= e($la['cuenta_codigo']) ?></code></td>
                                <td><strong><?= e($la['cuenta_nombre']) ?></strong></td>
                                <td><span class="badge badge-regimen"><?= e($la['tipo_cuenta']) ?></span></td>
                                <td style="font-size: 12.5px; color: var(--text-muted);"><?= e($la['glosa_linea']) ?></td>
                                <td class="num"><?= bccomp($la['debe'], '0', 0) > 0 ? e(formatoClp($la['debe'])) : '&mdash;' ?></td>
                                <td class="num"><?= bccomp($la['haber'], '0', 0) > 0 ? e(formatoClp($la['haber'])) : '&mdash;' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fila-total">
                            <td colspan="4">TOTAL ASIENTO DE APERTURA EJERCICIO <?= (int)$simulacion['anio_apertura'] ?></td>
                            <td class="num"><?= e(formatoClp((string)$simulacion['apertura_total_debe'])) ?></td>
                            <td class="num"><?= e(formatoClp((string)$simulacion['apertura_total_haber'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
