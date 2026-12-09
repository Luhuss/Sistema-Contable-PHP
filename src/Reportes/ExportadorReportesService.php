<?php

declare(strict_types=1);

require_once __DIR__ . '/ReportesServices.php';

/**
 * Servicio de Exportación Oficial de Estados Financieros (Excel .xlsx nativo y CSV UTF-8 BOM).
 *
 * Genera archivos OpenXML (.xlsx) reales sin dependencias externas, eliminando
 * alertas de formato en Microsoft Excel (macOS / Windows) y preservando
 * aritmética exacta en pesos chilenos (CLP).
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
     * @param string               $formato 'xls' (genera .xlsx nativo) o 'csv'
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

        $filasXlsx = $this->encabezadoFilasXlsx('Balance Tributario de 8 Columnas (SII Chile)', $empresa, $periodo);
        $filasXlsx[] = ['style' => 'header', 'cells' => [
            'Código', 'Cuenta Contable', 'Sumas: Débitos', 'Sumas: Créditos',
            'Saldos: Deudor', 'Saldos: Acreedor', 'Inventario: Activo', 'Inventario: Pasivo',
            'Resultado: Pérdida', 'Resultado: Ganancia',
        ]];

        foreach ($filas as $f) {
            $filasXlsx[] = ['style' => 'normal', 'cells' => [
                (string)$f['codigo'],
                (string)$f['nombre'],
                (int)$f['debitos'],
                (int)$f['creditos'],
                (int)$f['saldo_deudor'],
                (int)$f['saldo_acreedor'],
                (int)$f['activo'],
                (int)$f['pasivo'],
                (int)$f['perdida'],
                (int)$f['ganancia'],
            ]];
        }

        $filasXlsx[] = ['style' => 'subtotal', 'cells' => [
            '', 'Sumas',
            (int)$subtotales['debitos'], (int)$subtotales['creditos'],
            (int)$subtotales['saldo_deudor'], (int)$subtotales['saldo_acreedor'],
            (int)$subtotales['activo'], (int)$subtotales['pasivo'],
            (int)$subtotales['perdida'], (int)$subtotales['ganancia'],
        ]];

        $filasXlsx[] = ['style' => 'subtotal', 'cells' => [
            '', $etiquetaRes,
            0, 0, 0, 0,
            $esPerdida ? (int)$montoRes : 0,
            $esUtilidad ? (int)$montoRes : 0,
            $esUtilidad ? (int)$montoRes : 0,
            $esPerdida ? (int)$montoRes : 0,
        ]];

        $filasXlsx[] = ['style' => 'total', 'cells' => [
            '', 'Totales Iguales',
            (int)$totalesIguales['debitos'], (int)$totalesIguales['creditos'],
            (int)$totalesIguales['saldo_deudor'], (int)$totalesIguales['saldo_acreedor'],
            (int)$totalesIguales['activo'], (int)$totalesIguales['pasivo'],
            (int)$totalesIguales['perdida'], (int)$totalesIguales['ganancia'],
        ]];

        return [
            'filename' => "Balance_8_Columnas_{$slugEmpresa}_{$tagPeriodo}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo('Balance 8 Columnas', $filasXlsx, [14, 34, 16, 16, 16, 16, 16, 16, 16, 16]),
        ];
    }

    /**
     * Genera la exportación del Estado de Resultados clasificado.
     *
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @param string               $formato 'xls' (genera .xlsx nativo) o 'csv'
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

        $filasXlsx = $this->encabezadoFilasXlsx('Estado de Resultados (Pérdidas y Ganancias)', $empresa, $periodo);
        $filasXlsx[] = ['style' => 'header', 'cells' => ['Código', 'Concepto / Cuenta de Resultado', 'Monto ($)']];

        $filasXlsx[] = ['style' => 'section', 'cells' => ['', '1. INGRESOS DE EXPLOTACIÓN', '']];
        foreach ($ingresos as $item) {
            $filasXlsx[] = ['style' => 'normal', 'cells' => [(string)$item['codigo'], (string)$item['nombre'], (int)$item['monto']]];
        }
        $filasXlsx[] = ['style' => 'subtotal', 'cells' => ['', 'Total Ingresos de Explotación', (int)$resumen['total_ingresos']]];

        $filasXlsx[] = ['style' => 'section', 'cells' => ['', '2. COSTOS DE EXPLOTACIÓN / VENTAS', '']];
        foreach ($costos as $item) {
            $filasXlsx[] = ['style' => 'normal', 'cells' => [(string)$item['codigo'], (string)$item['nombre'], (int)$item['monto']]];
        }
        $filasXlsx[] = ['style' => 'subtotal', 'cells' => ['', 'Total Costos de Explotación', (int)$resumen['total_costos']]];
        $filasXlsx[] = ['style' => 'subtotal', 'cells' => ['', 'MARGEN BRUTO (Ingresos - Costos)', (int)$resumen['margen_bruto']]];

        $filasXlsx[] = ['style' => 'section', 'cells' => ['', '3. GASTOS DE ADMINISTRACIÓN Y VENTAS', '']];
        foreach ($gastos as $item) {
            $filasXlsx[] = ['style' => 'normal', 'cells' => [(string)$item['codigo'], (string)$item['nombre'], (int)$item['monto']]];
        }
        $filasXlsx[] = ['style' => 'subtotal', 'cells' => ['', 'Total Gastos de Administración y Ventas', (int)$resumen['total_gastos']]];
        $filasXlsx[] = ['style' => 'total', 'cells' => ['', 'RESULTADO NETO DEL EJERCICIO (' . $resumen['estado'] . ')', (int)$resumen['resultado_neto']]];

        return [
            'filename' => "Estado_Resultados_{$slugEmpresa}_{$tagPeriodo}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo('Estado de Resultados', $filasXlsx, [16, 46, 18]),
        ];
    }

    /**
     * Genera la exportación del Libro Mayor analítico.
     *
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @param int|null             $cuentaFiltroId
     * @param string               $formato 'xls' (genera .xlsx nativo) o 'csv'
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
                ['Código Cuenta', 'Nombre Cuenta', 'Fecha', 'N° Asiento', 'Tipo', 'Glosa', 'Debe', 'Haber', 'Saldo Acumulado'],
            ];

            foreach ($mayores as $m) {
                $cta = $m['cuenta'];
                foreach ($m['movimientos'] as $mov) {
                    $rowsCsv[] = [
                        (string)$cta['codigo'],
                        (string)$cta['nombre'],
                        (string)$mov['fecha'],
                        (string)$mov['numero_asiento'],
                        (string)($mov['tipo_asiento'] ?? 'NORMAL'),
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

        $filasXlsx = $this->encabezadoFilasXlsx('Libro Mayor Analítico (SII Chile)', $empresa, $periodo);

        foreach ($mayores as $m) {
            $cta = $m['cuenta'];
            $filasXlsx[] = ['style' => 'section', 'cells' => [
                (string)$cta['codigo'],
                (string)$cta['nombre'] . ' (' . $cta['tipo'] . ' / ' . $cta['naturaleza'] . ')',
                '', '', '', '', '',
            ]];
            $filasXlsx[] = ['style' => 'header', 'cells' => ['Fecha', 'Asiento', 'Tipo', 'Glosa / Detalle', 'Debe', 'Haber', 'Saldo']];

            foreach ($m['movimientos'] as $mov) {
                $filasXlsx[] = ['style' => 'normal', 'cells' => [
                    (string)$mov['fecha'],
                    '#' . (int)$mov['numero_asiento'],
                    (string)($mov['tipo_asiento'] ?? 'NORMAL'),
                    (string)$mov['glosa'],
                    (int)$mov['debe'],
                    (int)$mov['haber'],
                    (int)$mov['saldo_acumulado'],
                ]];
            }

            $filasXlsx[] = ['style' => 'subtotal', 'cells' => [
                '',
                'Totales ' . $cta['codigo'],
                '',
                'Saldo ' . $m['totales']['tipo_saldo'],
                (int)$m['totales']['debe'],
                (int)$m['totales']['haber'],
                (int)$m['totales']['saldo_final'],
            ]];
            $filasXlsx[] = ['style' => 'meta', 'cells' => ['']];
        }

        return [
            'filename' => "Libro_Mayor_{$slugEmpresa}_{$tagPeriodo}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo('Libro Mayor', $filasXlsx, [14, 14, 15, 40, 16, 16, 16]),
        ];
    }

    /**
     * @param array<string, mixed> $empresa
     * @param array<string, mixed> $periodo
     * @return array<int, array{style: string, cells: array<int, string|int>}>
     */
    private function encabezadoFilasXlsx(string $titulo, array $empresa, array $periodo): array
    {
        $perTxt = sprintf('%02d/%04d', (int)$periodo['mes'], (int)$periodo['anio']);
        return [
            ['style' => 'title', 'cells' => [$titulo]],
            ['style' => 'meta', 'cells' => ['Empresa:', (string)$empresa['razon_social'], 'RUT:', (string)$empresa['rut']]],
            ['style' => 'meta', 'cells' => ['Régimen:', (string)($empresa['regimen_tributario'] ?? ''), 'Período:', $perTxt]],
            ['style' => 'meta', 'cells' => ['']],
        ];
    }

    /**
     * Construye un libro .xlsx OpenXML nativo usando ZipArchive sin dependencias externas.
     *
     * @param string                                                         $nombreHoja
     * @param array<int, array{style: string, cells: array<int, string|int>}> $filas
     * @param array<int, int>                                                $anchosColumnas
     */
    private function construirXlsxNativo(string $nombreHoja, array $filas, array $anchosColumnas = []): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('La extensión PHP ZipArchive es requerida para exportar en formato .xlsx.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('No se pudo crear archivo temporal para exportación Excel.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('No se pudo inicializar paquete OpenXML (.xlsx).');
        }

        $colsXml = '';
        if (!empty($anchosColumnas)) {
            $colsXml .= '<cols>';
            foreach ($anchosColumnas as $idx => $ancho) {
                $colNum = $idx + 1;
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $ancho . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $sheetRowsXml = '';
        foreach ($filas as $rIdx => $fila) {
            $rowNum = $rIdx + 1;
            $estilo = $fila['style'] ?? 'normal';
            $sheetRowsXml .= '<row r="' . $rowNum . '">';

            foreach ($fila['cells'] as $cIdx => $valor) {
                $colLetra = $this->indiceAColumnaExcel($cIdx);
                $ref      = $colLetra . $rowNum;

                if (is_int($valor)) {
                    $styleId = match ($estilo) {
                        'subtotal' => 4,
                        'total'    => 6,
                        default    => 2,
                    };
                    $sheetRowsXml .= '<c r="' . $ref . '" s="' . $styleId . '"><v>' . $valor . '</v></c>';
                } else {
                    $styleId = match ($estilo) {
                        'title'    => 7,
                        'header'   => 1,
                        'section'  => 8,
                        'subtotal' => 3,
                        'total'    => 5,
                        default    => 0,
                    };
                    $textoEsc = htmlspecialchars((string)$valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $styleId . '"><is><t>' . $textoEsc . '</t></is></c>';
                }
            }
            $sheetRowsXml .= '</row>';
        }

        $hojaEsc = htmlspecialchars(substr($nombreHoja, 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $hojaEsc . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
            . '<fonts count="4">'
            . '<font><sz val="10"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="13"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="5">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border/>'
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="9">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="2" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="1" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '</cellXfs>'
            . '</styleSheet>';

        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . '</worksheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->close();

        $contenido = (string)file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $contenido;
    }


    /**
     * Genera la exportación del Libro Diario Foliado (Art. 25 Código de Comercio).
     */
    public function exportarLibroDiario(array $empresa, array $periodo, string $formato = 'xls'): array
    {
        $empresaId   = (int)$empresa['id'];
        $periodoId   = (int)$periodo['id'];
        $libroDiario = $this->reportesService->obtenerLibroDiario($empresaId, $periodoId);

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $tagPeriodo  = sprintf('%04d-%02d', (int)$periodo['anio'], (int)$periodo['mes']);

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ['LIBRO DIARIO OFICIAL FOLIADO - SII CHILE'],
                ['Razón Social', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Período Fiscal', $tagPeriodo, 'Asientos', (string)$libroDiario['totales']['cantidad_asientos']],
                [],
                ['Folio', 'Fecha', 'Tipo', 'Código Cuenta', 'Cuenta Contable', 'Glosa / Detalle', 'Debe', 'Haber'],
            ];

            foreach ($libroDiario['asientos'] as $a) {
                foreach ($a['lineas'] as $idx => $l) {
                    $glosa = $l['glosa_linea'] !== '' ? $l['glosa_linea'] : $a['glosa'];
                    $rowsCsv[] = [
                        $idx === 0 ? (string)$a['numero_asiento'] : '',
                        $idx === 0 ? (string)$a['fecha'] : '',
                        $idx === 0 ? (string)$a['tipo_asiento'] : '',
                        (string)$l['cuenta_codigo'],
                        (string)$l['cuenta_nombre'],
                        (string)$glosa,
                        (string)$l['debe'],
                        (string)$l['haber'],
                    ];
                }
            }

            $rowsCsv[] = [
                '', '', '', '', 'TOTALES LIBRO DIARIO', '',
                $libroDiario['totales']['debe'],
                $libroDiario['totales']['haber'],
            ];

            return [
                'filename' => "Libro_Diario_{$slugEmpresa}_{$tagPeriodo}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        $filasXlsx = $this->encabezadoFilasXlsx('Libro Diario Oficial Foliado (SII Chile)', $empresa, $periodo);
        $filasXlsx[] = ['style' => 'header', 'cells' => [
            'Folio', 'Fecha', 'Tipo', 'Código', 'Cuenta Contable', 'Glosa / Detalle', 'Debe', 'Haber',
        ]];

        foreach ($libroDiario['asientos'] as $a) {
            foreach ($a['lineas'] as $idx => $l) {
                $glosa = $l['glosa_linea'] !== '' ? $l['glosa_linea'] : $a['glosa'];
                $filasXlsx[] = ['style' => 'normal', 'cells' => [
                    $idx === 0 ? (string)$a['numero_asiento'] : '',
                    $idx === 0 ? (string)$a['fecha'] : '',
                    $idx === 0 ? (string)$a['tipo_asiento'] : '',
                    (string)$l['cuenta_codigo'],
                    (string)$l['cuenta_nombre'],
                    (string)$glosa,
                    (int)$l['debe'],
                    (int)$l['haber'],
                ]];
            }
        }

        $filasXlsx[] = ['style' => 'total', 'cells' => [
            '', '', '', '', 'TOTALES LIBRO DIARIO', '',
            (int)$libroDiario['totales']['debe'],
            (int)$libroDiario['totales']['haber'],
        ]];

        return [
            'filename' => "Libro_Diario_{$slugEmpresa}_{$tagPeriodo}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo('Libro Diario', $filasXlsx, [10, 14, 14, 14, 30, 38, 16, 16]),
        ];
    }

    /**
     * Genera la exportación del Borrador Tributario Formulario 29 (SII Chile).
     */
    public function exportarBorradorF29(array $empresa, array $periodo, string $formato = 'xls'): array
    {
        $empresaId = (int)$empresa['id'];
        $periodoId = (int)$periodo['id'];
        $f29       = $this->reportesService->obtenerBorradorF29($empresaId, $periodoId);

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $tagPeriodo  = sprintf('%04d-%02d', (int)$periodo['anio'], (int)$periodo['mes']);

        $lineas = [
            ['DÉBITO FISCAL (VENTAS)', '', '', ''],
            ['503 / 502', 'Facturas y DTE de Venta Emitidos', (string)$f29['debito_fiscal']['cantidad_docs'], $f29['debito_fiscal']['debito_dte_502']],
            ['509 / 510', 'Notas de Crédito Emitidas (Rebaja Débito)', (string)$f29['debito_fiscal']['cantidad_nc'], '-' . $f29['debito_fiscal']['nc_debito_510']],
            ['586', 'Ventas y Servicios Exentos o No Gravados', '', $f29['debito_fiscal']['ventas_exentas_586']],
            ['538', 'TOTAL DÉBITO FISCAL DEL PERÍODO', '', $f29['debito_fiscal']['total_debito_538']],
            ['CRÉDITO FISCAL (COMPRAS)', '', '', ''],
            ['519 / 520', 'Facturas y DTE de Compra Recibidos (Con Derecho a Crédito)', (string)$f29['credito_fiscal']['cantidad_docs'], $f29['credito_fiscal']['credito_dte_520']],
            ['527 / 528', 'Notas de Crédito Recibidas (Rebaja Crédito)', (string)$f29['credito_fiscal']['cantidad_nc'], '-' . $f29['credito_fiscal']['nc_credito_528']],
            ['562', 'Compras Internas Exentas o No Gravadas', '', $f29['credito_fiscal']['compras_exentas_562']],
            ['---', 'TOTAL CRÉDITO FISCAL NETO DEL PERÍODO', '', $f29['credito_fiscal']['total_credito']],
            ['DETERMINACIÓN DE IVA Y RETENCIONES', '', '', ''],
            ['89', 'IVA Determinado a Pagar', '', $f29['determinacion_iva']['iva_pagar_89']],
            ['77', 'Remanente de Crédito Fiscal para Período Siguiente', '', $f29['determinacion_iva']['remanente_77']],
            ['151', 'Retención Impuesto 2ª Categoría BHE (Tasa 2026: 15,25%)', (string)$f29['retenciones_y_ppm']['cantidad_bhe'], $f29['retenciones_y_ppm']['retencion_bhe_151']],
            ['563', 'Base Imponible PPM Obligatorio (Ingresos Netos)', '', $f29['retenciones_y_ppm']['base_imponible_ppm_563']],
            ['TOTAL', 'TOTAL IMPUESTOS DETERMINADOS F29 (ANTES DE PPM)', '', $f29['total_f29_sin_ppm']],
        ];

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ['BORRADOR FORMULARIO 29 - DECLARACIÓN MENSUAL SII CHILE'],
                ['Razón Social', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Período Tributario', $tagPeriodo, 'Régimen', (string)$empresa['regimen_tributario']],
                [],
                ['Código SII', 'Concepto Tributario', 'Cant. Docs', 'Monto (CLP)'],
            ];
            foreach ($lineas as $l) {
                $rowsCsv[] = $l;
            }
            return [
                'filename' => "Borrador_F29_{$slugEmpresa}_{$tagPeriodo}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        $filasXlsx = $this->encabezadoFilasXlsx('Borrador Formulario 29 (Declaración Mensual SII)', $empresa, $periodo);
        $filasXlsx[] = ['style' => 'header', 'cells' => ['Código SII', 'Concepto Tributario', 'Cant. Docs', 'Monto (CLP)']];

        foreach ($lineas as $l) {
            $esSeccion = $l[3] === '';
            $esTotal   = in_array($l[0], ['538', '---', 'TOTAL'], true);
            $style     = $esSeccion ? 'section' : ($esTotal ? 'total' : 'normal');
            $montoCell = $esSeccion ? '' : (int)$l[3];
            $filasXlsx[] = ['style' => $style, 'cells' => [$l[0], $l[1], $l[2], $montoCell]];
        }

        return [
            'filename' => "Borrador_F29_{$slugEmpresa}_{$tagPeriodo}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo('Borrador F29', $filasXlsx, [14, 52, 14, 18]),
        ];
    }


    /**
     * Genera la exportación de la Declaración Jurada Anual 1879 (Honorarios SII Chile).
     */
    public function exportarDj1879(array $empresa, array $periodo, int $anioComercial, string $formato = 'xls'): array
    {
        require_once __DIR__ . '/../Contabilidad/AsientoService.php';
        require_once __DIR__ . '/../Tributario/LibroHonorariosService.php';

        $empresaId = (int)$empresa['id'];
        $honSvc    = new LibroHonorariosService($this->pdo, new AsientoService($this->pdo));
        $dj        = $honSvc->obtenerConsolidadoDj1879($empresaId, $anioComercial);

        $slugEmpresa = $this->slugArchivo((string)$empresa['rut']);
        $at          = $dj['anio_tributario'];
        $tot         = $dj['totales'];

        if (strtolower($formato) === 'csv') {
            $rowsCsv = [
                ["DECLARACION JURADA ANUAL 1879 - SII CHILE (AT {$at} / AC {$anioComercial})"],
                ['Razon Social Agente Retenedor', (string)$empresa['razon_social'], 'RUT', (string)$empresa['rut']],
                ['Prestadores Informados', (string)$tot['cantidad_prestadores'], 'Total BHE', (string)$tot['cantidad_boletas']],
                [],
                [
                    'RUT Prestador',
                    'Nombre o Razon Social',
                    'Cant. BHE',
                    'Tasa IPC (%)',
                    'Factor IPC',
                    'Honorario Bruto Historico (CLP)',
                    'Honorario Bruto Actualizado (CLP)',
                    'Retencion 15.25% Historica (CLP)',
                    'Retencion 15.25% Actualizada (CLP)',
                    'Monto Liquido Pagado (CLP)',
                ],
            ];

            foreach ($dj['prestadores'] as $p) {
                $rowsCsv[] = [
                    (string)$p['rut_profesional'],
                    (string)$p['razon_social'],
                    (string)$p['cantidad_boletas'],
                    (string)($p['tasa_ipc_porcentaje'] ?? '0.00'),
                    (string)($p['factor_ipc'] ?? '1.0000'),
                    (string)$p['bruto_historico'],
                    (string)$p['bruto_actualizado'],
                    (string)$p['retencion_historica'],
                    (string)$p['retencion_actualizada'],
                    (string)$p['liquido_pagado'],
                ];
            }

            $rowsCsv[] = [
                'TOTALES DJ 1879',
                '',
                (string)$tot['cantidad_boletas'],
                '',
                '',
                (string)$tot['bruto_historico'],
                (string)$tot['bruto_actualizado'],
                (string)$tot['retencion_historica'],
                (string)$tot['retencion_actualizada'],
                (string)$tot['liquido_pagado'],
            ];

            return [
                'filename' => "DJ_1879_AT{$at}_{$slugEmpresa}.csv",
                'mime'     => 'text/csv; charset=UTF-8',
                'content'  => $this->construirCsvUtf8Bom($rowsCsv),
            ];
        }

        $filasXlsx = $this->encabezadoFilasXlsx("Declaración Jurada Anual 1879 - SII Chile (AT {$at} / AC {$anioComercial})", $empresa, $periodo);
        $filasXlsx[] = ['style' => 'header', 'cells' => [
            'RUT Prestador',
            'Nombre o Razón Social',
            'Cant. BHE',
            'Tasa / Factor IPC',
            'Bruto Histórico',
            'Bruto Actualizado',
            'Retención Histórica',
            'Retención Actualizada',
            'Líquido Pagado',
        ]];

        foreach ($dj['prestadores'] as $p) {
            $tasaLabel = '+' . number_format((float)($p['tasa_ipc_porcentaje'] ?? 0), 2, ',', '.') . '% (×' . number_format((float)($p['factor_ipc'] ?? 1), 4, ',', '.') . ')';
            $filasXlsx[] = ['style' => 'normal', 'cells' => [
                (string)$p['rut_profesional'],
                (string)$p['razon_social'],
                (int)$p['cantidad_boletas'],
                $tasaLabel,
                (int)$p['bruto_historico'],
                (int)$p['bruto_actualizado'],
                (int)$p['retencion_historica'],
                (int)$p['retencion_actualizada'],
                (int)$p['liquido_pagado'],
            ]];
        }

        $filasXlsx[] = ['style' => 'total', 'cells' => [
            'TOTALES DJ 1879',
            (int)$tot['cantidad_prestadores'] . ' prestador(es)',
            (int)$tot['cantidad_boletas'],
            '—',
            (int)$tot['bruto_historico'],
            (int)$tot['bruto_actualizado'],
            (int)$tot['retencion_historica'],
            (int)$tot['retencion_actualizada'],
            (int)$tot['liquido_pagado'],
        ]];

        return [
            'filename' => "DJ_1879_AT{$at}_{$slugEmpresa}.xlsx",
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'content'  => $this->construirXlsxNativo("DJ 1879 AT {$at}", $filasXlsx, [16, 36, 12, 22, 18, 18, 18, 18, 18]),
        ];
    }

    private function indiceAColumnaExcel(int $indice): string
    {
        $letra = '';
        $n = $indice + 1;
        while ($n > 0) {
            $resto = ($n - 1) % 26;
            $letra = chr(65 + $resto) . $letra;
            $n = intdiv($n - 1, 26);
        }
        return $letra;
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

        fwrite($fp, "\xEF\xBB\xBF");

        foreach ($filas as $fila) {
            fputcsv($fp, $fila, ';');
        }

        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }

    private function slugArchivo(string $rut): string
    {
        return (string)preg_replace('/[^0-9kK]/', '', $rut);
    }
}