<?php

declare(strict_types=1);

$tituloPagina = 'Conciliación Bancaria';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../src/Auditoria/AuditoriaService.php';
require_once __DIR__ . '/../src/Cuentas/PlanCuentasService.php';
require_once __DIR__ . '/../src/Contabilidad/AsientoService.php';
require_once __DIR__ . '/../src/Contabilidad/ConciliacionBancariaService.php';

/** @var PDO $pdo */
/** @var array<string, mixed> $usuarioActual */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

$empresaId = $empresaActiva !== null ? (int)$empresaActiva['id'] : 0;
$periodoId = $periodoActivo !== null ? (int)$periodoActivo['id'] : 0;
$usuarioId = (int)$usuarioActual['id'];

$auditoriaService    = new AuditoriaService($pdo);
$planCuentasService  = new PlanCuentasService($pdo, $auditoriaService);
$asientoService      = new AsientoService($pdo);
$conciliacionService = new ConciliacionBancariaService($pdo, $asientoService, $auditoriaService);

$todasLasCuentas   = $empresaId > 0 ? $planCuentasService->listarPlanCuentas($empresaId, true) : [];
$cuentasImputables = array_values(array_filter(
    $todasLasCuentas,
    static fn(array $c): bool => (int)$c['es_imputable'] === 1
));

// Filtrar cuentas de Activo disponibles para operar como cuenta bancaria/caja
$cuentasBanco = array_values(array_filter(
    $cuentasImputables,
    static fn(array $c): bool => $c['tipo'] === 'ACTIVO'
));

$cuentaBancoId = (int)($_GET['cuenta_id'] ?? $_POST['cuenta_banco_id'] ?? 0);
if ($cuentaBancoId <= 0 && !empty($cuentasBanco)) {
    foreach ($cuentasBanco as $cb) {
        if (str_starts_with((string)$cb['codigo'], '1.1.01.002') || stripos((string)$cb['nombre'], 'banco') !== false) {
            $cuentaBancoId = (int)$cb['id'];
            break;
        }
    }
    if ($cuentaBancoId <= 0) {
        $cuentaBancoId = (int)$cuentasBanco[0]['id'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $empresaId > 0 && $periodoId > 0) {
    try {
        validarCsrf($_POST['csrf_token'] ?? null);
        $rolUsuario = strtoupper(trim((string)($usuarioActual['rol'] ?? 'AUDITOR')));
        if (!in_array($rolUsuario, ['ADMIN', 'CONTADOR'], true)) {
            throw new RuntimeException('Acceso denegado: el rol ' . $rolUsuario . ' solo tiene permisos de lectura en la Conciliación Bancaria.');
        }
        $accion = (string)($_POST['accion'] ?? '');

        if ($accion === 'importar_cartola') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se puede importar cartola en un período fiscal CERRADO.');
            }
            if (!isset($_FILES['archivo_cartola']) || (int)($_FILES['archivo_cartola']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Debe seleccionar un archivo CSV de cartola bancaria válido.');
            }

            $res = $conciliacionService->importarCartolaCsv(
                $empresaId,
                $periodoId,
                $cuentaBancoId,
                (string)$_FILES['archivo_cartola']['tmp_name'],
                $usuarioId
            );

            $_SESSION['flash_exito'] = sprintf(
                'Cartola importada: %d movimientos cargados (%d conciliados automáticamente, %d pendientes).',
                $res['importados'],
                $res['auto_conciliados'],
                $res['pendientes']
            );
            redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
        }

        if ($accion === 'auto_conciliar') {
            $cant = $conciliacionService->ejecutarAutoConciliacion($empresaId, $periodoId, $cuentaBancoId, $usuarioId);
            $_SESSION['flash_exito'] = "Proceso automático finalizado: {$cant} movimientos conciliados.";
            redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
        }

        if ($accion === 'conciliar_manual') {
            $movId = (int)($_POST['movimiento_id'] ?? 0);
            $detId = (int)($_POST['detalle_asiento_id'] ?? 0);
            if ($detId <= 0) {
                throw new RuntimeException('Debe seleccionar un movimiento del Libro Mayor para emparejar.');
            }

            $conciliacionService->conciliarManual($empresaId, $movId, $detId, $usuarioId);
            $_SESSION['flash_exito'] = 'Movimiento conciliado correctamente con el Libro Mayor.';
            redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
        }

        if ($accion === 'ajustar_bancario') {
            if (($periodoActivo['estado'] ?? '') !== 'ABIERTO') {
                throw new RuntimeException('No se pueden contabilizar ajustes en un período fiscal CERRADO.');
            }
            $movId       = (int)($_POST['movimiento_id'] ?? 0);
            $cuentaContra = (int)($_POST['cuenta_contrapartida_id'] ?? 0);
            $glosa       = trim((string)($_POST['glosa_ajuste'] ?? ''));

            if ($cuentaContra <= 0) {
                throw new RuntimeException('Debe seleccionar la cuenta de gasto/ingreso financiero para el ajuste.');
            }

            $asientoId = $conciliacionService->contabilizarAjusteBancario(
                $empresaId,
                $periodoId,
                $movId,
                $cuentaContra,
                $glosa,
                $usuarioId
            );

            $_SESSION['flash_exito'] = "Ajuste bancario contabilizado (Asiento #{$asientoId}) y conciliado.";
            redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
        }

        if ($accion === 'desconciliar') {
            $movId = (int)($_POST['movimiento_id'] ?? 0);
            $conciliacionService->desconciliar($empresaId, $movId, $usuarioId);
            $_SESSION['flash_exito'] = 'Movimiento desvinculado y devuelto a estado PENDIENTE.';
            redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
        redirigir('conciliacion.php?cuenta_id=' . $cuentaBancoId);
    }
}

$resumen = ($empresaId > 0 && $periodoId > 0 && $cuentaBancoId > 0)
    ? $conciliacionService->obtenerResumenConciliacion($empresaId, $periodoId, $cuentaBancoId)
    : null;

$movimientosCartola = ($empresaId > 0 && $periodoId > 0 && $cuentaBancoId > 0)
    ? $conciliacionService->listarMovimientosCartola($empresaId, $periodoId, $cuentaBancoId)
    : [];

$librosPendientes = ($empresaId > 0 && $periodoId > 0 && $cuentaBancoId > 0)
    ? $conciliacionService->listarMovimientosLibrosNoConciliados($empresaId, $periodoId, $cuentaBancoId)
    : [];
?>

<div class="page-header">
    <div>
        <h1>Conciliación Bancaria</h1>
        <?php if ($empresaActiva !== null && $periodoActivo !== null): ?>
            <p>
                <?= e($empresaActiva['razon_social']) ?> &bull;
                Período: <strong><?= e(nombreMesChile((int)$periodoActivo['mes'])) ?> <?= (int)$periodoActivo['anio'] ?></strong>
            </p>
        <?php endif; ?>
    </div>
    <?php if (!empty($cuentasBanco)): ?>
        <form method="GET" action="conciliacion.php" style="display: flex; gap: 8px; align-items: center;" class="no-print">
            <label for="cuenta_id" style="font-size: 13px; font-weight: 600;">Cuenta Bancaria:</label>
            <select id="cuenta_id" name="cuenta_id" onchange="this.form.submit()">
                <?php foreach ($cuentasBanco as $cb): ?>
                    <option value="<?= (int)$cb['id'] ?>" <?= (int)$cb['id'] === $cuentaBancoId ? 'selected' : '' ?>>
                        <?= e($cb['codigo']) ?> - <?= e($cb['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>
</div>

<?php if ($periodoActivo === null || $cuentaBancoId <= 0): ?>
    <div class="card">
        <p style="color: var(--text-muted);">Seleccione una empresa con período fiscal abierto y una cuenta bancaria imputable para conciliar.</p>
    </div>
<?php else: ?>
    <!-- KPIs Comparativos Cartola vs Libros -->
    <?php if ($resumen !== null): ?>
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Flujo Neto Libros (Período)</div>
                <div class="kpi-valor" style="font-size: 18px;"><?= e(formatoClp((string)$resumen['saldo_libros_periodo'])) ?></div>
                <small style="color: var(--text-muted);">Según Libro Mayor</small>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Flujo Neto Cartola (Período)</div>
                <div class="kpi-valor" style="font-size: 18px;"><?= e(formatoClp((string)$resumen['saldo_cartola_periodo'])) ?></div>
                <small style="color: var(--text-muted);">Abonos menos Cargos</small>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Diferencia por Conciliar</div>
                <div class="kpi-valor" style="font-size: 18px; color: <?= bccomp((string)$resumen['diferencia'], '0', 0) === 0 ? '#15803d' : '#b91c1c' ?>;">
                    <?= e(formatoClp((string)$resumen['diferencia'])) ?>
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Avance Partidas Cartola</div>
                <div class="kpi-valor" style="font-size: 18px;">
                    <?= (int)$resumen['cant_conciliados'] ?> / <?= (int)$resumen['cant_conciliados'] + (int)$resumen['cant_pendientes'] ?>
                </div>
                <small style="color: var(--text-muted);"><?= (int)$resumen['cant_pendientes'] ?> pendientes</small>
            </div>
        </div>
    <?php endif; ?>

    <!-- Carga de Cartola CSV y Re-ejecución de Auto-Matching -->
    <?php if ($periodoActivo['estado'] === 'ABIERTO'): ?>
        <div class="card no-print">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px;">
                <h2 class="card-titulo" style="margin: 0;">Cargar Cartola Bancaria (CSV)</h2>
                <form method="POST" action="conciliacion.php?cuenta_id=<?= $cuentaBancoId ?>" style="display: inline;">
                    <?= campoCsrf() ?>
                    <input type="hidden" name="accion" value="auto_conciliar">
                    <input type="hidden" name="cuenta_banco_id" value="<?= $cuentaBancoId ?>">
                    <button type="submit" class="btn btn-secundario btn-sm">Ejecutar Auto-Conciliación</button>
                </form>
            </div>

            <form method="POST" action="conciliacion.php?cuenta_id=<?= $cuentaBancoId ?>" enctype="multipart/form-data" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
                <?= campoCsrf() ?>
                <input type="hidden" name="accion" value="importar_cartola">
                <input type="hidden" name="cuenta_banco_id" value="<?= $cuentaBancoId ?>">

                <div class="campo" style="flex: 1; min-width: 260px;">
                    <label for="archivo_cartola">Archivo Cartola CSV (Columnas: Fecha, Descripción, Cargo, Abono o Monto) *</label>
                    <input type="file" id="archivo_cartola" name="archivo_cartola" accept=".csv,text/csv" required>
                </div>

                <button type="submit" class="btn btn-primario">Importar y Conciliar Cartola</button>
            </form>
        </div>
    <?php endif; ?>

    <!-- Movimientos de Cartola Bancaria -->
    <div class="card">
        <h2 class="card-titulo">Movimientos de Cartola Bancaria (<?= count($movimientosCartola) ?>)</h2>

        <?php if (empty($movimientosCartola)): ?>
            <p style="color: var(--text-muted);">Aún no se han importado movimientos de cartola bancaria para esta cuenta y período.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Doc.</th>
                            <th>Descripción Banco</th>
                            <th class="num">Cargo (-)</th>
                            <th class="num">Abono (+)</th>
                            <th>Estado / Asiento Vinculado</th>
                            <th class="no-print">Gestión</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($movimientosCartola as $mov): ?>
                            <?php
                            $est = (string)$mov['estado'];
                            $cargoInt = bcadd((string)$mov['cargo'], '0', 0);
                            $abonoInt = bcadd((string)$mov['abono'], '0', 0);
                            $badgeClass = match ($est) {
                                'CONCILIADO' => 'badge-vigente',
                                'AJUSTADO'   => 'badge-abierto',
                                default      => 'badge-anulado',
                            };
                            ?>
                            <tr>
                                <td><?= e((string)$mov['fecha_movimiento']) ?></td>
                                <td><?= e((string)($mov['numero_documento'] ?? '-')) ?></td>
                                <td><?= e((string)$mov['descripcion_banco']) ?></td>
                                <td class="num" style="color: #b91c1c;">
                                    <?= bccomp($cargoInt, '0', 0) > 0 ? e(formatoClp($cargoInt)) : '-' ?>
                                </td>
                                <td class="num" style="color: #15803d;">
                                    <?= bccomp($abonoInt, '0', 0) > 0 ? e(formatoClp($abonoInt)) : '-' ?>
                                </td>
                                <td>
                                    <span class="badge <?= $badgeClass ?>"><?= e($est) ?></span>
                                    <?php if (!empty($mov['numero_asiento'])): ?>
                                        <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">
                                            Asiento #<?= (int)$mov['numero_asiento'] ?>: <?= e(mb_substr((string)$mov['glosa_asiento'], 0, 45)) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="no-print">
                                    <?php if ($est === 'PENDIENTE' && $periodoActivo['estado'] === 'ABIERTO'): ?>
                                        <!-- Emparejar con asiento existente -->
                                        <form method="POST" action="conciliacion.php?cuenta_id=<?= $cuentaBancoId ?>" style="display: flex; gap: 4px; margin-bottom: 4px;">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="accion" value="conciliar_manual">
                                            <input type="hidden" name="cuenta_banco_id" value="<?= $cuentaBancoId ?>">
                                            <input type="hidden" name="movimiento_id" value="<?= (int)$mov['id'] ?>">
                                            <select name="detalle_asiento_id" style="max-width: 190px; font-size: 12px;" required>
                                                <option value="">-- Cruzar con Libro --</option>
                                                <?php foreach ($librosPendientes as $lp): ?>
                                                    <?php
                                                    $montoLp = bccomp((string)$lp['debe'], '0', 0) > 0
                                                        ? 'DEBE ' . formatoClp(bcadd((string)$lp['debe'], '0', 0))
                                                        : 'HABER ' . formatoClp(bcadd((string)$lp['haber'], '0', 0));
                                                    ?>
                                                    <option value="<?= (int)$lp['detalle_id'] ?>">
                                                        #<?= (int)$lp['numero_asiento'] ?> (<?= e($lp['fecha']) ?>) <?= e($montoLp) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-primario btn-sm">Cruzar</button>
                                        </form>

                                        <!-- Contabilizar ajuste bancario (Comisión/Interés) -->
                                        <form method="POST" action="conciliacion.php?cuenta_id=<?= $cuentaBancoId ?>" style="display: flex; gap: 4px;">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="accion" value="ajustar_bancario">
                                            <input type="hidden" name="cuenta_banco_id" value="<?= $cuentaBancoId ?>">
                                            <input type="hidden" name="movimiento_id" value="<?= (int)$mov['id'] ?>">
                                            <select name="cuenta_contrapartida_id" style="max-width: 190px; font-size: 12px;" required>
                                                <option value="">-- Ajuste Gasto/Ing. --</option>
                                                <?php foreach ($cuentasImputables as $cta): ?>
                                                    <?php if ((int)$cta['id'] !== $cuentaBancoId): ?>
                                                        <option value="<?= (int)$cta['id'] ?>"><?= e($cta['codigo']) ?> - <?= e($cta['nombre']) ?></option>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-secundario btn-sm">Ajustar</button>
                                        </form>
                                    <?php elseif ($est === 'CONCILIADO' && $periodoActivo['estado'] === 'ABIERTO'): ?>
                                        <form method="POST" action="conciliacion.php?cuenta_id=<?= $cuentaBancoId ?>" style="display: inline;">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="accion" value="desconciliar">
                                            <input type="hidden" name="cuenta_banco_id" value="<?= $cuentaBancoId ?>">
                                            <input type="hidden" name="movimiento_id" value="<?= (int)$mov['id'] ?>">
                                            <button type="submit" class="btn btn-secundario btn-sm">Desvincular</button>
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

    <!-- Movimientos en Libros Pendientes de Aparecer en Cartola -->
    <div class="card">
        <h2 class="card-titulo">Partidas en Libros No Conciliadas en Cartola (<?= count($librosPendientes) ?>)</h2>

        <?php if (empty($librosPendientes)): ?>
            <p style="color: var(--text-muted);">Todos los movimientos contables de esta cuenta en el período están conciliados.</p>
        <?php else: ?>
            <div class="tabla-responsive">
                <table class="tabla-contable">
                    <thead>
                        <tr>
                            <th>Asiento</th>
                            <th>Fecha</th>
                            <th>Glosa Contable</th>
                            <th class="num">Debe (Entrada)</th>
                            <th class="num">Haber (Salida)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($librosPendientes as $lp): ?>
                            <tr>
                                <td><strong>#<?= (int)$lp['numero_asiento'] ?></strong></td>
                                <td><?= e((string)$lp['fecha']) ?></td>
                                <td><?= e((string)$lp['glosa']) ?></td>
                                <td class="num"><?= bccomp((string)$lp['debe'], '0', 0) > 0 ? e(formatoClp(bcadd((string)$lp['debe'], '0', 0))) : '-' ?></td>
                                <td class="num"><?= bccomp((string)$lp['haber'], '0', 0) > 0 ? e(formatoClp(bcadd((string)$lp['haber'], '0', 0))) : '-' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>