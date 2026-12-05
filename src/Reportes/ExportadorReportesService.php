<?php

declare(strict_types=1);

require_once __DIR__ . '/ReportesServices.php';

/**
 * Servicio de Exportación Oficial de Estados Financieros (Excel .xls y CSV UTF-8 BOM).
 *
 * Genera archivos listos para entrega a clientes, bancos o fiscalización SII,
 * preservando aritmética exacta en pesos chilenos (CLP) y contexto multi-tenant.
 */
final class ExportadorReportesService
{
    private PDO $pdo;
    private ReportesService $reportesService;

    public function __construct(PDO $pdo, ReportesService $reportesService)
    {
        $this->pdo             = $pdo;
        $this->reportesService = $reportesService;
    }

    /**
     * Genera la exportación del Balance Tributario de 8 Columnas.
     *
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @param string               $formato 'xls' o 'csv'
     * @return array{filename: string, mime: string, content: string}
     */
    public function exportarBalance8Columnas(array $empresa, array $periodo, string $formato = 'xls'): array
    {
        $empresaId = (int)$empresa['id'];
        $periodoId = (int)$periodo['id'];
        $balance   = $this->reportesService->obtenerBalanceTributario($empresaId, $periodoId);

        $filas          = $balance['filas'];
        $subtotales     = $balance['subtotales'];
        $resultado      = $balance['resultado_ejercicio'];
        $totalesIguales = $balance['totales_iguales'];

        $esUtilidad  = ($resultado['tipo'] === 'UTILIDAD');
        $esPerdida   = ($resultado['tipo'] === 'PERDIDA');
        $montoRes    = $resultado['monto'];
        $etiquetaRes = $esUtilidad ? 'Utilidad del Ejercicio' : ($esPerdida ? 'Pérdida del Ejercicio' : 'Resultado en Equilibrio');

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $tagPeriodo  = sprintf('%04d-%02d', (int)$periodo['anio'], (int)$periodo['mes']);

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ['BALANCE TRIBUTARIO DE 8 COLUMNAS - SII CHILE'],
                ['Razón Social', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Período Fiscal', $tagPeriodo, 'Régimen', (string)$empresa['regimen_tributario']],
                [],
                ['Código', 'Cuenta Contable', 'Débitos', 'Créditos', 'Saldo Deudor', 'Saldo Acreedor', 'Activo', 'Pasivo', 'Pérdida', 'Ganancia'],
            ];

            foreach ($filas as $f) {
                $rowsCsv[] = [
                    (string)$f['codigo'],
                    (string)$f['nombre'],
                    (string)$f['debitos'],
                    (string)$f['creditos'],
                    (string)$f['saldo_deudor'],
                    (string)$f['saldo_acreedor'],
                    (string)$f['activo'],
                    (string)$f['pasivo'],
                    (string)$f['perdida'],
                    (string)$f['ganancia'],
                ];
            }

            $rowsCsv[] = [
                '',
                'SUBTOTALES',
                $subtotales['debitos'],
                $subtotales['creditos'],
                $subtotales['saldo_deudor'],
                $subtotales['saldo_acreedor'],
                $subtotales['activo'],
                $subtotales['pasivo'],
                $subtotales['perdida'],
                $subtotales['ganancia'],
            ];

            $rowsCsv[] = [
                '',
                $etiquetaRes,
                '0',
                '0',
                '0',
                '0',
                $esPerdida ? $montoRes : '0',
                $esUtilidad ? $montoRes : '0',
                $esUtilidad ? $montoRes : '0',
                $esPerdida ? $montoRes : '0',
            ];

            $rowsCsv[] = [
                '',
                'TOTALES IGUALES',
                $totalesIguales['debitos'],
                $totalesIguales['creditos'],
                $totalesIguales['saldo_deudor'],
                $totalesIguales['saldo_acreedor'],
                $totalesIguales['activo'],
                $totalesIguales['pasivo'],
                $totalesIguales['perdida'],
                $totalesIguales['ganancia'],
            ];

            return [
                'filename' => "Balance_8_Columnas_{$slugEmpresa}_{$tagPeriodo}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        // Formato Excel (.xls HTML estructurado)
        ob_start();
        echo $this->encabezadoHtmlExcel('Balance Tributario de 8 Columnas', $empresa, $periodo, 10);
        ?>
        <table border="1" cellspacing="0" cellpadding="4">
            <thead>
                <tr class="th-group">
                    <th rowspan="2">Código</th>
                    <th rowspan="2">Cuenta Contable</th>
                    <th colspan="2">Sumas</th>
                    <th colspan="2">Saldos</th>
                    <th colspan="2">Inventario</th>
                    <th colspan="2">Resultado</th>
                </tr>
                <tr class="th-sub">
                    <th>Débitos</th>
                    <th>Créditos</th>
                    <th>Deudor</th>
                    <th>Acreedor</th>
                    <th>Activo</th>
                    <th>Pasivo</th>
                    <th>Pérdida</th>
                    <th>Ganancia</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filas as $f): ?>
                    <tr>
                        <td class="txt"><?= htmlspecialchars((string)$f['codigo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)$f['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="num"><?= (int)$f['debitos'] ?></td>
                        <td class="num"><?= (int)$f['creditos'] ?></td>
                        <td class="num"><?= (int)$f['saldo_deudor'] ?></td>
                        <td class="num"><?= (int)$f['saldo_acreedor'] ?></td>
                        <td class="num"><?= (int)$f['activo'] ?></td>
                        <td class="num"><?= (int)$f['pasivo'] ?></td>
                        <td class="num"><?= (int)$f['perdida'] ?></td>
                        <td class="num"><?= (int)$f['ganancia'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="subtotal">
                    <td colspan="2">Sumas</td>
                    <td class="num"><?= (int)$subtotales['debitos'] ?></td>
                    <td class="num"><?= (int)$subtotales['creditos'] ?></td>
                    <td class="num"><?= (int)$subtotales['saldo_deudor'] ?></td>
                    <td class="num"><?= (int)$subtotales['saldo_acreedor'] ?></td>
                    <td class="num"><?= (int)$subtotales['activo'] ?></td>
                    <td class="num"><?= (int)$subtotales['pasivo'] ?></td>
                    <td class="num"><?= (int)$subtotales['perdida'] ?></td>
                    <td class="num"><?= (int)$subtotales['ganancia'] ?></td>
                </tr>
                <tr class="resultado">
                    <td colspan="2"><?= htmlspecialchars($etiquetaRes, ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="num">0</td>
                    <td class="num">0</td>
                    <td class="num">0</td>
                    <td class="num">0</td>
                    <td class="num"><?= $esPerdida ? (int)$montoRes : 0 ?></td>
                    <td class="num"><?= $esUtilidad ? (int)$montoRes : 0 ?></td>
                    <td class="num"><?= $esUtilidad ? (int)$montoRes : 0 ?></td>
                    <td class="num"><?= $esPerdida ? (int)$montoRes : 0 ?></td>
                </tr>
                <tr class="total">
                    <td colspan="2">Totales Iguales</td>
                    <td class="num"><?= (int)$totalesIguales['debitos'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['creditos'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['saldo_deudor'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['saldo_acreedor'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['activo'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['pasivo'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['perdida'] ?></td>
                    <td class="num"><?= (int)$totalesIguales['ganancia'] ?></td>
                </tr>
            </tfoot>
        </table>
        </body></html>
        <?php
        $html = (string)ob_get_clean();

        return [
            'filename' => "Balance_8_Columnas_{$slugEmpresa}_{$tagPeriodo}.xls",
            'mime'     => 'application/vnd.ms-excel; charset=UTF-8',
            'content'  => $html,
        ];
    }

    /**
     * Genera la exportación del Estado de Resultados clasificado.
     *
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @param string               $formato 'xls' o 'csv'
     * @return array{filename: string, mime: string, content: string}
     */
    public function exportarEstadoResultados(array $empresa, array $periodo, string $formato = 'xls'): array
    {
        $empresaId = (int)$empresa['id'];
        $periodoId = (int)$periodo['id'];
        $er        = $this->reportesService->obtenerEstadoResultados($empresaId, $periodoId);

        $ingresos = $er['ingresos'];
        $costos   = $er['costos'];
        $gastos   = $er['gastos'];
        $resumen  = $er['resumen'];

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $tagPeriodo  = sprintf('%04d-%02d', (int)$periodo['anio'], (int)$periodo['mes']);

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ['ESTADO DE RESULTADOS (PÉRDIDAS Y GANANCIAS)'],
                ['Razón Social', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Período Fiscal', $tagPeriodo, 'Régimen', (string)$empresa['regimen_tributario']],
                [],
                ['Sección', 'Código', 'Cuenta Contable', 'Monto CLP'],
            ];

            foreach ($ingresos as $item) {
                $rowsCsv[] = ['INGRESOS', (string)$item['codigo'], (string)$item['nombre'], (string)$item['monto']];
            }
            $rowsCsv[] = ['SUBTOTAL', '', 'Total Ingresos de Explotación', $resumen['total_ingresos']];

            foreach ($costos as $item) {
                $rowsCsv[] = ['COSTOS', (string)$item['codigo'], (string)$item['nombre'], (string)$item['monto']];
            }
            $rowsCsv[] = ['SUBTOTAL', '', 'Total Costos de Explotación', $resumen['total_costos']];
            $rowsCsv[] = ['RESULTADO', '', 'MARGEN BRUTO (Ingresos - Costos)', $resumen['margen_bruto']];

            foreach ($gastos as $item) {
                $rowsCsv[] = ['GASTOS', (string)$item['codigo'], (string)$item['nombre'], (string)$item['monto']];
            }
            $rowsCsv[] = ['SUBTOTAL', '', 'Total Gastos de Administración y Ventas', $resumen['total_gastos']];
            $rowsCsv[] = ['RESULTADO FINAL', '', 'RESULTADO NETO DEL EJERCICIO (' . $resumen['estado'] . ')', $resumen['resultado_neto']];

            return [
                'filename' => "Estado_Resultados_{$slugEmpresa}_{$tagPeriodo}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        ob_start();
        echo $this->encabezadoHtmlExcel('Estado de Resultados (Pérdidas y Ganancias)', $empresa, $periodo, 3);
        ?>
        <table border="1" cellspacing="0" cellpadding="4">
            <thead>
                <tr class="th-group">
                    <th>Código</th>
                    <th>Concepto / Cuenta de Resultado</th>
                    <th>Monto ($)</th>
                </tr>
            </thead>
            <tbody>
                <tr class="seccion"><td colspan="3">1. INGRESOS DE EXPLOTACIÓN</td></tr>
                <?php foreach ($ingresos as $item): ?>
                    <tr>
                        <td class="txt"><?= htmlspecialchars((string)$item['codigo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)$item['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="num"><?= (int)$item['monto'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="subtotal">
                    <td colspan="2">Total Ingresos de Explotación</td>
                    <td class="num"><?= (int)$resumen['total_ingresos'] ?></td>
                </tr>

                <tr class="seccion"><td colspan="3">2. COSTOS DE EXPLOTACIÓN / VENTAS</td></tr>
                <?php foreach ($costos as $item): ?>
                    <tr>
                        <td class="txt"><?= htmlspecialchars((string)$item['codigo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)$item['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="num"><?= (int)$item['monto'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="subtotal">
                    <td colspan="2">Total Costos de Explotación</td>
                    <td class="num"><?= (int)$resumen['total_costos'] ?></td>
                </tr>

                <tr class="resultado">
                    <td colspan="2">MARGEN BRUTO (Ingresos - Costos)</td>
                    <td class="num"><?= (int)$resumen['margen_bruto'] ?></td>
                </tr>

                <tr class="seccion"><td colspan="3">3. GASTOS DE ADMINISTRACIÓN Y VENTAS</td></tr>
                <?php foreach ($gastos as $item): ?>
                    <tr>
                        <td class="txt"><?= htmlspecialchars((string)$item['codigo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string)$item['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="num"><?= (int)$item['monto'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="subtotal">
                    <td colspan="2">Total Gastos de Administración y Ventas</td>
                    <td class="num"><?= (int)$resumen['total_gastos'] ?></td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="total">
                    <td colspan="2">RESULTADO NETO DEL EJERCICIO (<?= htmlspecialchars($resumen['estado'], ENT_QUOTES, 'UTF-8') ?>)</td>
                    <td class="num"><?= (int)$resumen['resultado_neto'] ?></td>
                </tr>
            </tfoot>
        </table>
        </body></html>
        <?php
        $html = (string)ob_get_clean();

        return [
            'filename' => "Estado_Resultados_{$slugEmpresa}_{$tagPeriodo}.xls",
            'mime'     => 'application/vnd.ms-excel; charset=UTF-8',
            'content'  => $html,
        ];
    }

    /**
     * Genera la exportación del Libro Mayor analítico (todas las cuentas con movimiento
     * o una cuenta específica).
     *
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @param int|null             $cuentaFiltroId
     * @param string               $formato 'xls' o 'csv'
     * @return array{filename: string, mime: string, content: string}
     */
    public function exportarLibroMayor(
        array $empresa,
        array $periodo,
        ?int $cuentaFiltroId = null,
        string $formato = 'xls'
    ): array {
        $empresaId = (int)$empresa['id'];
        $periodoId = (int)$periodo['id'];

        $cuentasIds = [];
        if ($cuentaFiltroId !== null && $cuentaFiltroId > 0) {
            $cuentasIds = [$cuentaFiltroId];
        } else {
            $stmt = $this->pdo->prepare("
                SELECT DISTINCT da.cuenta_id
                FROM detalle_asientos da
                INNER JOIN asientos a ON a.id = da.asiento_id
                INNER JOIN plan_cuentas pc ON pc.id = da.cuenta_id
                WHERE a.empresa_id = :empresa_id
                  AND a.periodo_id = :periodo_id
                ORDER BY pc.codigo ASC
            ");
            $stmt->execute([':empresa_id' => $empresaId, ':periodo_id' => $periodoId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $cuentasIds[] = (int)$cid;
            }
        }

        $mayores = [];
        foreach ($cuentasIds as $cid) {
            $mayores[] = $this->reportesService->obtenerLibroMayor($empresaId, $cid, $periodoId);
        }

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $tagPeriodo  = sprintf('%04d-%02d', (int)$periodo['anio'], (int)$periodo['mes']);

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ['LIBRO MAYOR ANALÍTICO - SII CHILE'],
                ['Razón Social', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Período Fiscal', $tagPeriodo, 'Régimen', (string)$empresa['regimen_tributario']],
                [],
                ['Código Cuenta', 'Nombre Cuenta', 'Fecha', 'N° Asiento', 'Glosa', 'Debe', 'Haber', 'Saldo Acumulado'],
            ];

            foreach ($mayores as $m) {
                $cta = $m['cuenta'];
                foreach ($m['movimientos'] as $mov) {
                    $rowsCsv[] = [
                        (string)$cta['codigo'],
                        (string)$cta['nombre'],
                        (string)$mov['fecha'],
                        (string)$mov['numero_asiento'],
                        (string)$mov['glosa'],
                        (string)$mov['debe'],
                        (string)$mov['haber'],
                        (string)$mov['saldo_acumulado'],
                    ];
                }
                $rowsCsv[] = [
                    (string)$cta['codigo'],
                    'TOTAL CUENTA ' . $cta['nombre'],
                    '',
                    '',
                    'Saldo ' . $m['totales']['tipo_saldo'],
                    (string)$m['totales']['debe'],
                    (string)$m['totales']['haber'],
                    (string)$m['totales']['saldo_final'],
                ];
            }

            return [
                'filename' => "Libro_Mayor_{$slugEmpresa}_{$tagPeriodo}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        ob_start();
        echo $this->encabezadoHtmlExcel('Libro Mayor Analítico', $empresa, $periodo, 6);
        foreach ($mayores as $m) {
            $cta = $m['cuenta'];
            ?>
            <table border="1" cellspacing="0" cellpadding="4" style="margin-bottom: 16px;">
                <thead>
                    <tr class="seccion">
                        <td colspan="6">
                            CUENTA: <?= htmlspecialchars((string)$cta['codigo'] . ' - ' . (string)$cta['nombre'], ENT_QUOTES, 'UTF-8') ?>
                            (<?= htmlspecialchars((string)$cta['tipo'] . ' / ' . (string)$cta['naturaleza'], ENT_QUOTES, 'UTF-8') ?>)
                        </td>
                    </tr>
                    <tr class="th-sub">
                        <th>Fecha</th>
                        <th>Asiento</th>
                        <th>Glosa / Detalle</th>
                        <th>Debe</th>
                        <th>Haber</th>
                        <th>Saldo</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($m['movimientos'] as $mov): ?>
                        <tr>
                            <td><?= htmlspecialchars((string)$mov['fecha'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>#<?= (int)$mov['numero_asiento'] ?></td>
                            <td><?= htmlspecialchars((string)$mov['glosa'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="num"><?= (int)$mov['debe'] ?></td>
                            <td class="num"><?= (int)$mov['haber'] ?></td>
                            <td class="num"><?= (int)$mov['saldo_acumulado'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="subtotal">
                        <td colspan="3">Totales Cuenta <?= htmlspecialchars((string)$cta['codigo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="num"><?= (int)$m['totales']['debe'] ?></td>
                        <td class="num"><?= (int)$m['totales']['haber'] ?></td>
                        <td class="num"><?= (int)$m['totales']['saldo_final'] ?></td>
                    </tr>
                </tfoot>
            </table>
            <?php
        }
        echo '</body></html>';
        $html = (string)ob_get_clean();

        return [
            'filename' => "Libro_Mayor_{$slugEmpresa}_{$tagPeriodo}.xls",
            'mime'     => 'application/vnd.ms-excel; charset=UTF-8',
            'content'  => $html,
        ];
    }

    /**
     * @param array<int, array<int, string>> $filas
     */
    private function construirCsvUtf8Bom(array $filas): string
    {
        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new RuntimeException('No se pudo inicializar buffer CSV.');
        }

        // BOM UTF-8 para compatibilidad nativa con Microsoft Excel en español
        fwrite($fp, "\xEF\xBB\xBF");

        foreach ($filas as $fila) {
            fputcsv($fp, $fila, ';');
        }

        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }

    /**
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     */
    private function encabezadoHtmlExcel(string $tituloReporte, array $empresa, array $periodo, int $colspan): string
    {
        $razon   = htmlspecialchars((string)$empresa['razon_social'], ENT_QUOTES, 'UTF-8');
        $rut     = htmlspecialchars((string)$empresa['rut'], ENT_QUOTES, 'UTF-8');
        $giro    = htmlspecialchars((string)($empresa['giro'] ?? ''), ENT_QUOTES, 'UTF-8');
        $regimen = htmlspecialchars((string)($empresa['regimen_tributario'] ?? ''), ENT_QUOTES, 'UTF-8');
        $perTxt  = sprintf('%02d/%04d', (int)$periodo['mes'], (int)$periodo['anio']);
        $titulo  = htmlspecialchars($tituloReporte, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="es-CL">
<head>
<meta charset="UTF-8">
<style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; }
    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #cbd5e1; padding: 5px 7px; }
    .th-group th { background-color: #1e293b; color: #ffffff; font-weight: bold; text-align: center; }
    .th-sub th { background-color: #334155; color: #ffffff; font-weight: bold; text-align: center; }
    .seccion td { background-color: #e2e8f0; font-weight: bold; }
    .subtotal td { background-color: #f1f5f9; font-weight: bold; }
    .resultado td { background-color: #dbeafe; font-weight: bold; }
    .total td { background-color: #1e293b; color: #ffffff; font-weight: bold; }
    .num { text-align: right; mso-number-format:"\#\,\#\#0"; }
    .txt { mso-number-format:"\@"; }
</style>
</head>
<body>
<table border="0" cellspacing="0" cellpadding="3" style="margin-bottom: 10px;">
    <tr><td colspan="{$colspan}" style="font-size: 14px; font-weight: bold; border: none;">{$titulo}</td></tr>
    <tr><td colspan="{$colspan}" style="border: none;"><strong>Empresa:</strong> {$razon} &nbsp;|&nbsp; <strong>RUT:</strong> {$rut}</td></tr>
    <tr><td colspan="{$colspan}" style="border: none;"><strong>Giro:</strong> {$giro} &nbsp;|&nbsp; <strong>Régimen:</strong> {$regimen} &nbsp;|&nbsp; <strong>Período:</strong> {$perTxt}</td></tr>
</table>
HTML;
    }

    private function slugArchivo(string $rut): string
    {
        return (string)preg_replace('/[^0-9kK]/', '', $rut);
    }
}