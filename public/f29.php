<?php

declare(strict_types=1);

$tituloPagina = 'Borrador Formulario 29 (SII)';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../src/Reportes/ReportesServices.php';

/** @var PDO $pdo */
/** @var array<string, mixed>|null $empresaActiva */
/** @var array<string, mixed>|null $periodoActivo */

$empresaId = $empresaActiva !== null ? (int)$empresaActiva['id'] : 0;
$periodoId = $periodoActivo !== null ? (int)$periodoActivo['id'] : 0;

$reportesService = new ReportesService($pdo);
$f29 = ($empresaId > 0 && $periodoId > 0)
    ? $reportesService->obtenerBorradorF29($empresaId, $periodoId)
    : null;
?>

<style>
@media print {
    .sidebar, .topbar, .no-print { display: none !important; }
    .main-content { margin-left: 0 !important; padding: 0 !important; }
    .card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
}
</style>

<div class="d-flex justify-content-between align-items-center mb-4 no-print" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem; margin-bottom:1.25rem;">
    <div>
        <h2 style="margin:0; font-size:1.35rem; color:#0f172a;">Borrador Formulario 29 (Declaración Mensual SII)</h2>
        <p style="margin:0.25rem 0 0; color:#64748b; font-size:0.9rem;">
            Consolidación automática de Débito Fiscal, Crédito Fiscal y Retención BHE (15,25% vigente 2026).
        </p>
    </div>
    <?php if ($f29 !== null): ?>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="exportar_reporte.php?reporte=borrador_f29&formato=xls" class="btn btn-primary">Exportar Excel (.xlsx)</a>
            <a href="exportar_reporte.php?reporte=borrador_f29&formato=csv" class="btn btn-secondary">Exportar CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-secondary">Imprimir / PDF</button>
        </div>
    <?php endif; ?>
</div>

<?php if ($f29 === null): ?>
    <div class="card">
        <p style="color:#64748b; margin:0;">Seleccione una empresa y un período fiscal activo para generar el Borrador F29.</p>
    </div>
<?php else: ?>
    <?php
        $debito  = $f29['debito_fiscal'];
        $credito = $f29['credito_fiscal'];
        $ivaDet  = $f29['determinacion_iva'];
        $retPpm  = $f29['retenciones_y_ppm'];
    ?>

    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:1rem; margin-bottom:1.25rem;">
        <div class="card" style="border-left:4px solid #16a34a; margin:0;">
            <div style="font-size:0.78rem; color:#64748b; text-transform:uppercase; font-weight:600;">Débito Fiscal (Cód. 538)</div>
            <div style="font-size:1.4rem; font-weight:700; color:#0f172a; margin-top:0.25rem;"><?= e(formatoClp($debito['total_debito_538'])) ?></div>
            <div style="font-size:0.8rem; color:#64748b; margin-top:0.2rem;"><?= (int)$debito['cantidad_docs'] ?> doc(s) venta · <?= (int)$debito['cantidad_nc'] ?> NC</div>
        </div>
        <div class="card" style="border-left:4px solid #2563eb; margin:0;">
            <div style="font-size:0.78rem; color:#64748b; text-transform:uppercase; font-weight:600;">Crédito Fiscal Neto</div>
            <div style="font-size:1.4rem; font-weight:700; color:#0f172a; margin-top:0.25rem;"><?= e(formatoClp($credito['total_credito'])) ?></div>
            <div style="font-size:0.8rem; color:#64748b; margin-top:0.2rem;"><?= (int)$credito['cantidad_docs'] ?> doc(s) compra · <?= (int)$credito['cantidad_nc'] ?> NC</div>
        </div>
        <div class="card" style="border-left:4px solid #d97706; margin:0;">
            <div style="font-size:0.78rem; color:#64748b; text-transform:uppercase; font-weight:600;">Retención BHE 15,25% (Cód. 151)</div>
            <div style="font-size:1.4rem; font-weight:700; color:#0f172a; margin-top:0.25rem;"><?= e(formatoClp($retPpm['retencion_bhe_151'])) ?></div>
            <div style="font-size:0.8rem; color:#64748b; margin-top:0.2rem;"><?= (int)$retPpm['cantidad_bhe'] ?> boleta(s) vigente(s)</div>
        </div>
        <div class="card" style="border-left:4px solid #0f172a; background:#f8fafc; margin:0;">
            <div style="font-size:0.78rem; color:#64748b; text-transform:uppercase; font-weight:600;">Total Impuestos F29 (sin PPM)</div>
            <div style="font-size:1.4rem; font-weight:700; color:#0f172a; margin-top:0.25rem;"><?= e(formatoClp($f29['total_f29_sin_ppm'])) ?></div>
            <div style="font-size:0.8rem; color:#64748b; margin-top:0.2rem;">
                <?= bccomp($ivaDet['remanente_77'], '0', 0) > 0 ? 'Remanente Cód. 77: ' . e(formatoClp($ivaDet['remanente_77'])) : 'IVA Cód. 89: ' . e(formatoClp($ivaDet['iva_pagar_89'])) ?>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:120px;">Código SII</th>
                        <th>Línea / Concepto Tributario</th>
                        <th style="width:120px; text-align:center;">Docs</th>
                        <th class="num" style="width:180px;">Base Neta (CLP)</th>
                        <th class="num" style="width:180px;">Impuesto / Monto (CLP)</th>
                    </tr>
                </thead>
                <tbody>
                    <tr style="background:#f0fdf4;">
                        <td colspan="5"><strong style="color:#166534;">1. DÉBITO FISCAL (LIBRO DE VENTAS)</strong></td>
                    </tr>
                    <tr>
                        <td><code>503 / 502</code></td>
                        <td>Facturas y Documentos de Venta Emitidos</td>
                        <td style="text-align:center;"><?= (int)$debito['cantidad_docs'] ?></td>
                        <td class="num"><?= e(formatoClp($debito['ventas_netas'])) ?></td>
                        <td class="num"><?= e(formatoClp($debito['debito_dte_502'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>509 / 510</code></td>
                        <td>Notas de Crédito Emitidas (Rebaja de Débito Fiscal)</td>
                        <td style="text-align:center;"><?= (int)$debito['cantidad_nc'] ?></td>
                        <td class="num">-<?= e(formatoClp($debito['nc_neto'])) ?></td>
                        <td class="num">-<?= e(formatoClp($debito['nc_debito_510'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>586</code></td>
                        <td>Ventas y/o Servicios Exentos o No Gravados</td>
                        <td style="text-align:center;">&mdash;</td>
                        <td class="num"><?= e(formatoClp($debito['ventas_exentas_586'])) ?></td>
                        <td class="num">$0</td>
                    </tr>
                    <tr class="fila-subtotal">
                        <td><code>538</code></td>
                        <td colspan="3"><strong>TOTAL DÉBITO FISCAL DETERMINADO</strong></td>
                        <td class="num"><strong><?= e(formatoClp($debito['total_debito_538'])) ?></strong></td>
                    </tr>

                    <tr style="background:#eff6ff;">
                        <td colspan="5"><strong style="color:#1e40af;">2. CRÉDITO FISCAL (LIBRO DE COMPRAS)</strong></td>
                    </tr>
                    <tr>
                        <td><code>519 / 520</code></td>
                        <td>Facturas y Documentos de Compra Recibidos (Con Derecho a Crédito)</td>
                        <td style="text-align:center;"><?= (int)$credito['cantidad_docs'] ?></td>
                        <td class="num"><?= e(formatoClp($credito['compras_netas'])) ?></td>
                        <td class="num"><?= e(formatoClp($credito['credito_dte_520'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>527 / 528</code></td>
                        <td>Notas de Crédito Recibidas (Rebaja de Crédito Fiscal)</td>
                        <td style="text-align:center;"><?= (int)$credito['cantidad_nc'] ?></td>
                        <td class="num">-<?= e(formatoClp($credito['nc_neto'])) ?></td>
                        <td class="num">-<?= e(formatoClp($credito['nc_credito_528'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>562</code></td>
                        <td>Compras Internas Exentas o No Gravadas</td>
                        <td style="text-align:center;">&mdash;</td>
                        <td class="num"><?= e(formatoClp($credito['compras_exentas_562'])) ?></td>
                        <td class="num">$0</td>
                    </tr>
                    <?php if (bccomp($credito['iva_no_recuperable'], '0', 0) > 0): ?>
                        <tr>
                            <td><code>S/C</code></td>
                            <td>IVA No Recuperable (Informativo - No rebaja Débito Fiscal)</td>
                            <td style="text-align:center;">&mdash;</td>
                            <td class="num">&mdash;</td>
                            <td class="num"><?= e(formatoClp($credito['iva_no_recuperable'])) ?></td>
                        </tr>
                    <?php endif; ?>
                    <tr class="fila-subtotal">
                        <td><code>CRÉDITO</code></td>
                        <td colspan="3"><strong>TOTAL CRÉDITO FISCAL NETO DEL PERÍODO</strong></td>
                        <td class="num"><strong><?= e(formatoClp($credito['total_credito'])) ?></strong></td>
                    </tr>

                    <tr style="background:#f8fafc;">
                        <td colspan="5"><strong>3. DETERMINACIÓN DE IVA, RETENCIONES 2ª CATEGORÍA Y PPM</strong></td>
                    </tr>
                    <tr>
                        <td><code>89</code></td>
                        <td>IVA Determinado a Pagar (Débito Cód. 538 &gt; Crédito Fiscal)</td>
                        <td style="text-align:center;">&mdash;</td>
                        <td class="num">&mdash;</td>
                        <td class="num"><?= e(formatoClp($ivaDet['iva_pagar_89'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>77</code></td>
                        <td>Remanente de Crédito Fiscal para el Período Siguiente</td>
                        <td style="text-align:center;">&mdash;</td>
                        <td class="num">&mdash;</td>
                        <td class="num"><?= e(formatoClp($ivaDet['remanente_77'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>151</code></td>
                        <td>Retención Impuesto Único 2ª Categoría BHE (Tasa 2026: 15,25%)</td>
                        <td style="text-align:center;"><?= (int)$retPpm['cantidad_bhe'] ?></td>
                        <td class="num"><?= e(formatoClp($retPpm['honorarios_bruto'])) ?></td>
                        <td class="num"><?= e(formatoClp($retPpm['retencion_bhe_151'])) ?></td>
                    </tr>
                    <tr>
                        <td><code>563</code></td>
                        <td>Base Imponible PPM Obligatorio (Ingresos Netos del Mes)</td>
                        <td style="text-align:center;">&mdash;</td>
                        <td class="num"><?= e(formatoClp($retPpm['base_imponible_ppm_563'])) ?></td>
                        <td class="num" style="color:#64748b;">Aplicar tasa PPM vigente</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="fila-total">
                        <td><code>TOTAL</code></td>
                        <td colspan="3">TOTAL IMPUESTOS DETERMINADOS F29 (CÓD. 89 + CÓD. 151)</td>
                        <td class="num"><?= e(formatoClp($f29['total_f29_sin_ppm'])) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
