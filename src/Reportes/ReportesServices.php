<?php

declare(strict_types=1);

/**
 * Servicio de Reportes Contables y Estados Financieros (Chile - Normativa SII).
 *
 * Genera Libro Diario foliado, Libro Mayor con saldo móvil, Balance Tributario
 * de 8 Columnas (Sumas, Saldos, Inventario y Resultado), Estado de Resultados
 * clasificado, Borrador Formulario 29 (SII) y métricas ejecutivas mediante BCMath.
 */
class ReportesService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Genera el Libro Diario Oficial Foliado (Art. 25 Código de Comercio),
     * listando los asientos cronológicos con el detalle completo de cargos y abonos.
     *
     * @param int         $empresaId
     * @param int|null    $periodoId
     * @param string|null $fechaDesde
     * @param string|null $fechaHasta
     * @return array{
     *     asientos: array<int, array<string, mixed>>,
     *     totales: array{cantidad_asientos: int, debe: string, haber: string, cuadrado: bool}
     * }
     */
    public function obtenerLibroDiario(
        int $empresaId,
        ?int $periodoId = null,
        ?string $fechaDesde = null,
        ?string $fechaHasta = null
    ): array {
        if ($empresaId <= 0) {
            throw new InvalidArgumentException('El ID de empresa es obligatorio.');
        }

        $condiciones = ['a.empresa_id = :empresa_id'];
        $parametros  = [':empresa_id' => $empresaId];

        if ($periodoId !== null && $periodoId > 0) {
            $condiciones[] = 'a.periodo_id = :periodo_id';
            $parametros[':periodo_id'] = $periodoId;
        }

        if ($fechaDesde !== null && $this->esFechaValida($fechaDesde)) {
            $condiciones[] = 'a.fecha >= :fecha_desde';
            $parametros[':fecha_desde'] = $fechaDesde;
        }

        if ($fechaHasta !== null && $this->esFechaValida($fechaHasta)) {
            $condiciones[] = 'a.fecha <= :fecha_hasta';
            $parametros[':fecha_hasta'] = $fechaHasta;
        }

        $whereSql = implode(' AND ', $condiciones);

        $sql = "SELECT a.id AS asiento_id,
                        a.numero_asiento,
                        a.fecha,
                        a.tipo_asiento,
                        a.glosa AS glosa_asiento,
                        a.total_debe AS cabecera_debe,
                        a.total_haber AS cabecera_haber,
                        da.id AS linea_id,
                        da.debe,
                        da.haber,
                        da.glosa_linea,
                        pc.codigo AS cuenta_codigo,
                        pc.nombre AS cuenta_nombre
                FROM asientos a
                INNER JOIN detalle_asientos da ON da.asiento_id = a.id
                INNER JOIN plan_cuentas pc ON pc.id = da.cuenta_id AND pc.empresa_id = a.empresa_id
                WHERE {$whereSql}
                ORDER BY a.fecha ASC, a.numero_asiento ASC, da.id ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametros);

        $asientosMap = [];
        $totalDebeDec = '0.0000';
        $totalHaberDec = '0.0000';

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $aid = (int)$row['asiento_id'];
            if (!isset($asientosMap[$aid])) {
                $asientosMap[$aid] = [
                    'asiento_id'     => $aid,
                    'numero_asiento' => (int)$row['numero_asiento'],
                    'fecha'          => (string)$row['fecha'],
                    'tipo_asiento'   => (string)$row['tipo_asiento'],
                    'glosa'          => (string)$row['glosa_asiento'],
                    'total_debe'     => $this->bcround((string)$row['cabecera_debe'], 0),
                    'total_haber'    => $this->bcround((string)$row['cabecera_haber'], 0),
                    'lineas'         => [],
                ];
            }

            $debeDec  = bcadd((string)$row['debe'], '0', 4);
            $haberDec = bcadd((string)$row['haber'], '0', 4);

            $totalDebeDec  = bcadd($totalDebeDec, $debeDec, 4);
            $totalHaberDec = bcadd($totalHaberDec, $haberDec, 4);

            $asientosMap[$aid]['lineas'][] = [
                'linea_id'      => (int)$row['linea_id'],
                'cuenta_codigo' => (string)$row['cuenta_codigo'],
                'cuenta_nombre' => (string)$row['cuenta_nombre'],
                'glosa_linea'   => (string)($row['glosa_linea'] ?? ''),
                'debe'          => $this->bcround($debeDec, 0),
                'haber'         => $this->bcround($haberDec, 0),
            ];
        }

        $totalDebeClp  = $this->bcround($totalDebeDec, 0);
        $totalHaberClp = $this->bcround($totalHaberDec, 0);

        return [
            'asientos' => array_values($asientosMap),
            'totales'  => [
                'cantidad_asientos' => count($asientosMap),
                'debe'              => $totalDebeClp,
                'haber'             => $totalHaberClp,
                'cuadrado'          => bccomp($totalDebeClp, $totalHaberClp, 0) === 0,
            ],
        ];
    }

    /**
     * Genera el Libro Mayor detallado de una cuenta contable de la empresa,
     * calculando saldo anterior (si se filtra por fechaDesde) y saldo móvil.
     */
    public function obtenerLibroMayor(
        int $empresaId,
        int $cuentaId,
        ?int $periodoId = null,
        ?string $fechaDesde = null,
        ?string $fechaHasta = null
    ): array {
        if ($empresaId <= 0 || $cuentaId <= 0) {
            throw new InvalidArgumentException('Los parámetros empresa_id y cuenta_id son obligatorios.');
        }

        $stmtCuenta = $this->pdo->prepare("
            SELECT id, codigo, nombre, tipo, naturaleza, nivel, es_imputable, codigo_sii
            FROM plan_cuentas
            WHERE id = :id AND empresa_id = :empresa_id
            LIMIT 1
        ");
        $stmtCuenta->execute([
            ':id'         => $cuentaId,
            ':empresa_id' => $empresaId,
        ]);
        $cuenta = $stmtCuenta->fetch(PDO::FETCH_ASSOC);

        if (!$cuenta) {
            throw new RuntimeException('La cuenta contable solicitada no existe o no pertenece a la empresa.');
        }

        $esDeudora     = ($cuenta['naturaleza'] === 'DEUDORA');
        $saldoAnterior = '0.0000';

        if ($fechaDesde !== null && $this->esFechaValida($fechaDesde)) {
            $prevCondiciones = [
                'a.empresa_id = :empresa_id',
                'da.cuenta_id = :cuenta_id',
                'a.fecha < :fecha_desde',
            ];
            $prevParams = [
                ':empresa_id'  => $empresaId,
                ':cuenta_id'   => $cuentaId,
                ':fecha_desde' => $fechaDesde,
            ];

            if ($periodoId !== null && $periodoId > 0) {
                $prevCondiciones[] = 'a.periodo_id = :periodo_id';
                $prevParams[':periodo_id'] = $periodoId;
            }

            $stmtPrev = $this->pdo->prepare("
                SELECT COALESCE(SUM(da.debe), 0) AS total_debe,
                        COALESCE(SUM(da.haber), 0) AS total_haber
                FROM detalle_asientos da
                INNER JOIN asientos a ON a.id = da.asiento_id
                WHERE " . implode(' AND ', $prevCondiciones)
            );
            $stmtPrev->execute($prevParams);
            $prev = $stmtPrev->fetch(PDO::FETCH_ASSOC);

            $prevDebe  = bcadd((string)($prev['total_debe'] ?? '0'), '0', 4);
            $prevHaber = bcadd((string)($prev['total_haber'] ?? '0'), '0', 4);

            $saldoAnterior = $esDeudora
                ? bcsub($prevDebe, $prevHaber, 4)
                : bcsub($prevHaber, $prevDebe, 4);
        }

        $condiciones = [
            'a.empresa_id = :empresa_id',
            'da.cuenta_id = :cuenta_id',
        ];
        $parametros = [
            ':empresa_id' => $empresaId,
            ':cuenta_id'  => $cuentaId,
        ];

        if ($periodoId !== null && $periodoId > 0) {
            $condiciones[] = 'a.periodo_id = :periodo_id';
            $parametros[':periodo_id'] = $periodoId;
        }

        if ($fechaDesde !== null && $this->esFechaValida($fechaDesde)) {
            $condiciones[] = 'a.fecha >= :fecha_desde';
            $parametros[':fecha_desde'] = $fechaDesde;
        }

        if ($fechaHasta !== null && $this->esFechaValida($fechaHasta)) {
            $condiciones[] = 'a.fecha <= :fecha_hasta';
            $parametros[':fecha_hasta'] = $fechaHasta;
        }

        $whereSql = implode(' AND ', $condiciones);

        $sql = "SELECT a.id AS asiento_id,
                        a.numero_asiento,
                        a.fecha,
                        a.tipo_asiento,
                        a.glosa AS glosa_asiento,
                        da.glosa_linea,
                        da.debe,
                        da.haber
                FROM detalle_asientos da
                INNER JOIN asientos a ON a.id = da.asiento_id
                WHERE {$whereSql}
                ORDER BY a.fecha ASC, a.numero_asiento ASC, da.id ASC";

        $stmtMov = $this->pdo->prepare($sql);
        $stmtMov->execute($parametros);

        $saldoCorriente = $saldoAnterior;
        $sumaDebe       = '0.0000';
        $sumaHaber      = '0.0000';
        $movimientos    = [];

        while ($fila = $stmtMov->fetch(PDO::FETCH_ASSOC)) {
            $debe  = bcadd((string)$fila['debe'], '0', 4);
            $haber = bcadd((string)$fila['haber'], '0', 4);

            $sumaDebe  = bcadd($sumaDebe, $debe, 4);
            $sumaHaber = bcadd($sumaHaber, $haber, 4);

            if ($esDeudora) {
                $saldoCorriente = bcsub(bcadd($saldoCorriente, $debe, 4), $haber, 4);
            } else {
                $saldoCorriente = bcsub(bcadd($saldoCorriente, $haber, 4), $debe, 4);
            }

            $movimientos[] = [
                'asiento_id'      => (int)$fila['asiento_id'],
                'numero_asiento'  => (int)$fila['numero_asiento'],
                'fecha'           => $fila['fecha'],
                'tipo_asiento'    => $fila['tipo_asiento'],
                'glosa'           => $fila['glosa_linea'] ?: $fila['glosa_asiento'],
                'debe'            => $this->bcround($debe, 0),
                'haber'           => $this->bcround($haber, 0),
                'saldo_acumulado' => $this->bcround($saldoCorriente, 0),
            ];
        }

        $tipoSaldo = 'SALDADA';
        if (bccomp($saldoCorriente, '0.0000', 4) > 0) {
            $tipoSaldo = $esDeudora ? 'DEUDOR' : 'ACREEDOR';
        } elseif (bccomp($saldoCorriente, '0.0000', 4) < 0) {
            $tipoSaldo = $esDeudora ? 'ACREEDOR' : 'DEUDOR';
        }

        return [
            'cuenta'         => $cuenta,
            'saldo_anterior' => $this->bcround($saldoAnterior, 0),
            'movimientos'    => $movimientos,
            'totales'        => [
                'debe'        => $this->bcround($sumaDebe, 0),
                'haber'       => $this->bcround($sumaHaber, 0),
                'saldo_final' => $this->bcround($saldoCorriente, 0),
                'tipo_saldo'  => $tipoSaldo,
            ],
        ];
    }

    /**
     * Genera el Balance Tributario de 8 Columnas (Sumas, Saldos, Inventario y Resultado)
     * conforme al estándar contable y tributario del SII en Chile.
     */
    public function obtenerBalanceTributario(
        int $empresaId,
        ?int $periodoId = null,
        ?string $fechaHasta = null
    ): array {
        if ($empresaId <= 0) {
            throw new InvalidArgumentException('El ID de empresa es obligatorio.');
        }

        $condiciones = [
            'pc.empresa_id = :empresa_id_plan',
            'pc.es_imputable = 1',
            'a.empresa_id = :empresa_id_asiento',
            "a.tipo_asiento <> 'CIERRE'",
            "NOT (a.tipo_asiento = 'CONTRAASIENTO' AND a.asiento_referencia_id IN (SELECT c.id FROM asientos c WHERE c.empresa_id = a.empresa_id AND c.tipo_asiento = 'CIERRE'))",
        ];
        $parametros = [
            ':empresa_id_plan'    => $empresaId,
            ':empresa_id_asiento' => $empresaId,
        ];

        if ($periodoId !== null && $periodoId > 0) {
            $condiciones[] = 'a.periodo_id = :periodo_id';
            $parametros[':periodo_id'] = $periodoId;
        }

        if ($fechaHasta !== null && $this->esFechaValida($fechaHasta)) {
            $condiciones[] = 'a.fecha <= :fecha_hasta';
            $parametros[':fecha_hasta'] = $fechaHasta;
        }

        $whereSql = implode(' AND ', $condiciones);

        $sql = "SELECT pc.id,
                        pc.codigo,
                        pc.nombre,
                        pc.tipo,
                        pc.naturaleza,
                        pc.codigo_sii,
                        COALESCE(SUM(da.debe), 0) AS sum_debe,
                        COALESCE(SUM(da.haber), 0) AS sum_haber
                FROM plan_cuentas pc
                INNER JOIN detalle_asientos da ON da.cuenta_id = pc.id
                INNER JOIN asientos a ON a.id = da.asiento_id
                WHERE {$whereSql}
                GROUP BY pc.id, pc.codigo, pc.nombre, pc.tipo, pc.naturaleza, pc.codigo_sii
                HAVING COALESCE(SUM(da.debe), 0) > 0 OR COALESCE(SUM(da.haber), 0) > 0
                ORDER BY pc.codigo ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametros);

        $subtotales = [
            'debitos'        => '0',
            'creditos'       => '0',
            'saldo_deudor'   => '0',
            'saldo_acreedor' => '0',
            'activo'         => '0',
            'pasivo'         => '0',
            'perdida'        => '0',
            'ganancia'       => '0',
        ];

        $filas = [];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            // Aritmética exacta a 4 decimales antes de redondear a pesos chilenos
            $debitoDec  = bcadd((string)$row['sum_debe'], '0', 4);
            $creditoDec = bcadd((string)$row['sum_haber'], '0', 4);

            $saldoDeudorDec   = '0.0000';
            $saldoAcreedorDec = '0.0000';

            $comparacion = bccomp($debitoDec, $creditoDec, 4);
            if ($comparacion > 0) {
                $saldoDeudorDec = bcsub($debitoDec, $creditoDec, 4);
            } elseif ($comparacion < 0) {
                $saldoAcreedorDec = bcsub($creditoDec, $debitoDec, 4);
            }

            $debito        = $this->bcround($debitoDec, 0);
            $credito       = $this->bcround($creditoDec, 0);
            $saldoDeudor   = $this->bcround($saldoDeudorDec, 0);
            $saldoAcreedor = $this->bcround($saldoAcreedorDec, 0);

            $activo   = '0';
            $pasivo   = '0';
            $perdida  = '0';
            $ganancia = '0';

            $esCuentaInventario = in_array($row['tipo'], ['ACTIVO', 'PASIVO', 'PATRIMONIO'], true);

            if ($esCuentaInventario) {
                $activo = $saldoDeudor;
                $pasivo = $saldoAcreedor;
            } else {
                $perdida  = $saldoDeudor;
                $ganancia = $saldoAcreedor;
            }

            $subtotales['debitos']        = bcadd($subtotales['debitos'], $debito, 0);
            $subtotales['creditos']       = bcadd($subtotales['creditos'], $credito, 0);
            $subtotales['saldo_deudor']   = bcadd($subtotales['saldo_deudor'], $saldoDeudor, 0);
            $subtotales['saldo_acreedor'] = bcadd($subtotales['saldo_acreedor'], $saldoAcreedor, 0);
            $subtotales['activo']         = bcadd($subtotales['activo'], $activo, 0);
            $subtotales['pasivo']         = bcadd($subtotales['pasivo'], $pasivo, 0);
            $subtotales['perdida']        = bcadd($subtotales['perdida'], $perdida, 0);
            $subtotales['ganancia']       = bcadd($subtotales['ganancia'], $ganancia, 0);

            $filas[] = [
                'cuenta_id'      => (int)$row['id'],
                'codigo'         => $row['codigo'],
                'nombre'         => $row['nombre'],
                'tipo'           => $row['tipo'],
                'codigo_sii'     => $row['codigo_sii'],
                'debitos'        => $debito,
                'creditos'       => $credito,
                'saldo_deudor'   => $saldoDeudor,
                'saldo_acreedor' => $saldoAcreedor,
                'activo'         => $activo,
                'pasivo'         => $pasivo,
                'perdida'        => $perdida,
                'ganancia'       => $ganancia,
            ];
        }

        $diferenciaResultado = bcsub($subtotales['ganancia'], $subtotales['perdida'], 0);
        $compResultado       = bccomp($diferenciaResultado, '0', 0);

        $totalesIguales = $subtotales;

        if ($compResultado > 0) {
            $montoResultado            = $diferenciaResultado;
            $tipoResultado             = 'UTILIDAD';
            $totalesIguales['perdida'] = bcadd($totalesIguales['perdida'], $montoResultado, 0);
            $totalesIguales['pasivo']  = bcadd($totalesIguales['pasivo'], $montoResultado, 0);
        } elseif ($compResultado < 0) {
            $montoResultado             = bcsub('0', $diferenciaResultado, 0);
            $tipoResultado              = 'PERDIDA';
            $totalesIguales['ganancia'] = bcadd($totalesIguales['ganancia'], $montoResultado, 0);
            $totalesIguales['activo']   = bcadd($totalesIguales['activo'], $montoResultado, 0);
        } else {
            $montoResultado = '0';
            $tipoResultado  = 'EQUILIBRIO';
        }

        $cuadrado = (
            bccomp($totalesIguales['debitos'], $totalesIguales['creditos'], 0) === 0 &&
            bccomp($totalesIguales['saldo_deudor'], $totalesIguales['saldo_acreedor'], 0) === 0 &&
            bccomp($totalesIguales['activo'], $totalesIguales['pasivo'], 0) === 0 &&
            bccomp($totalesIguales['perdida'], $totalesIguales['ganancia'], 0) === 0
        );

        return [
            'filas'               => $filas,
            'subtotales'          => $subtotales,
            'resultado_ejercicio' => [
                'monto' => $montoResultado,
                'tipo'  => $tipoResultado,
            ],
            'totales_iguales'     => $totalesIguales,
            'cuadrado'            => $cuadrado,
        ];
    }

    /**
     * Genera el Estado de Resultados clasificado (Ingresos, Costos, Margen Bruto,
     * Gastos Operacionales y Resultado Neto) para una empresa y rango de fechas/período.
     */
    public function obtenerEstadoResultados(
        int $empresaId,
        ?int $periodoId = null,
        ?string $fechaDesde = null,
        ?string $fechaHasta = null
    ): array {
        if ($empresaId <= 0) {
            throw new InvalidArgumentException('El ID de empresa es obligatorio.');
        }

        $condiciones = [
            'pc.empresa_id = :empresa_id',
            'pc.es_imputable = 1',
            "pc.tipo IN ('INGRESO', 'COSTO', 'GASTO')",
            'a.empresa_id = :empresa_id_asiento',
            "a.tipo_asiento <> 'CIERRE'",
            "NOT (a.tipo_asiento = 'CONTRAASIENTO' AND a.asiento_referencia_id IN (SELECT c.id FROM asientos c WHERE c.empresa_id = a.empresa_id AND c.tipo_asiento = 'CIERRE'))",
        ];
        $parametros = [
            ':empresa_id'         => $empresaId,
            ':empresa_id_asiento' => $empresaId,
        ];

        if ($periodoId !== null && $periodoId > 0) {
            $condiciones[] = 'a.periodo_id = :periodo_id';
            $parametros[':periodo_id'] = $periodoId;
        }

        if ($fechaDesde !== null && $this->esFechaValida($fechaDesde)) {
            $condiciones[] = 'a.fecha >= :fecha_desde';
            $parametros[':fecha_desde'] = $fechaDesde;
        }

        if ($fechaHasta !== null && $this->esFechaValida($fechaHasta)) {
            $condiciones[] = 'a.fecha <= :fecha_hasta';
            $parametros[':fecha_hasta'] = $fechaHasta;
        }

        $whereSql = implode(' AND ', $condiciones);

        $sql = "SELECT pc.id,
                        pc.codigo,
                        pc.nombre,
                        pc.tipo,
                        pc.codigo_sii,
                        COALESCE(SUM(da.debe), 0) AS total_debe,
                        COALESCE(SUM(da.haber), 0) AS total_haber
                FROM plan_cuentas pc
                INNER JOIN detalle_asientos da ON da.cuenta_id = pc.id
                INNER JOIN asientos a ON a.id = da.asiento_id
                WHERE {$whereSql}
                GROUP BY pc.id, pc.codigo, pc.nombre, pc.tipo, pc.codigo_sii
                ORDER BY pc.codigo ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametros);

        $ingresos = [];
        $costos   = [];
        $gastos   = [];

        $totalIngresos = '0';
        $totalCostos   = '0';
        $totalGastos   = '0';

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $debeDec  = bcadd((string)$row['total_debe'], '0', 4);
            $haberDec = bcadd((string)$row['total_haber'], '0', 4);

            if ($row['tipo'] === 'INGRESO') {
                $saldo = $this->bcround(bcsub($haberDec, $debeDec, 4), 0);
                if (bccomp($saldo, '0', 0) === 0) {
                    continue;
                }
                $totalIngresos = bcadd($totalIngresos, $saldo, 0);
                $ingresos[] = [
                    'cuenta_id'  => (int)$row['id'],
                    'codigo'     => $row['codigo'],
                    'nombre'     => $row['nombre'],
                    'codigo_sii' => $row['codigo_sii'],
                    'monto'      => $saldo,
                ];
            } elseif ($row['tipo'] === 'COSTO') {
                $saldo = $this->bcround(bcsub($debeDec, $haberDec, 4), 0);
                if (bccomp($saldo, '0', 0) === 0) {
                    continue;
                }
                $totalCostos = bcadd($totalCostos, $saldo, 0);
                $costos[] = [
                    'cuenta_id'  => (int)$row['id'],
                    'codigo'     => $row['codigo'],
                    'nombre'     => $row['nombre'],
                    'codigo_sii' => $row['codigo_sii'],
                    'monto'      => $saldo,
                ];
            } else {
                $saldo = $this->bcround(bcsub($debeDec, $haberDec, 4), 0);
                if (bccomp($saldo, '0', 0) === 0) {
                    continue;
                }
                $totalGastos = bcadd($totalGastos, $saldo, 0);
                $gastos[] = [
                    'cuenta_id'  => (int)$row['id'],
                    'codigo'     => $row['codigo'],
                    'nombre'     => $row['nombre'],
                    'codigo_sii' => $row['codigo_sii'],
                    'monto'      => $saldo,
                ];
            }
        }

        $margenBruto   = bcsub($totalIngresos, $totalCostos, 0);
        $resultadoNeto = bcsub($margenBruto, $totalGastos, 0);

        $compNeto = bccomp($resultadoNeto, '0', 0);
        $estado   = $compNeto > 0 ? 'UTILIDAD' : ($compNeto < 0 ? 'PERDIDA' : 'EQUILIBRIO');

        return [
            'ingresos' => $ingresos,
            'costos'   => $costos,
            'gastos'   => $gastos,
            'resumen'  => [
                'total_ingresos' => $totalIngresos,
                'total_costos'   => $totalCostos,
                'margen_bruto'   => $margenBruto,
                'total_gastos'   => $totalGastos,
                'resultado_neto' => $resultadoNeto,
                'estado'         => $estado,
            ],
        ];
    }

    /**
     * Genera el Borrador Tributario Mensual del Formulario 29 (SII Chile)
     * consolidando Débito Fiscal, Crédito Fiscal, Remanente/IVA Determinado,
     * Retención BHE 15,25% (Cód. 151) y Base Imponible PPM (Cód. 563).
     *
     * @param int $empresaId
     * @param int $periodoId
     * @return array<string, mixed>
     */
    public function obtenerBorradorF29(int $empresaId, int $periodoId): array
    {
        if ($empresaId <= 0 || $periodoId <= 0) {
            throw new InvalidArgumentException('Los parámetros empresa_id y periodo_id son obligatorios.');
        }

        $stmtRcv = $this->pdo->prepare("
            SELECT tipo_operacion,
                   tipo_documento_sii,
                   COUNT(*) AS cantidad_docs,
                   COALESCE(SUM(monto_exento), 0) AS sum_exento,
                   COALESCE(SUM(monto_neto), 0) AS sum_neto,
                   COALESCE(SUM(monto_iva), 0) AS sum_iva,
                   COALESCE(SUM(iva_no_recuperable), 0) AS sum_iva_no_recup,
                   COALESCE(SUM(monto_impuesto_adicional), 0) AS sum_imp_adic
            FROM libro_compras_ventas
            WHERE empresa_id = :empresa_id
              AND periodo_id = :periodo_id
              AND estado = 'VIGENTE'
            GROUP BY tipo_operacion, tipo_documento_sii
        ");
        $stmtRcv->execute([
            ':empresa_id' => $empresaId,
            ':periodo_id' => $periodoId,
        ]);

        // Débito Fiscal (Ventas)
        $ventasDocsCant     = 0;
        $ventasNeto         = '0';
        $ventasExento       = '0';
        $debitoFacturas     = '0'; // Cód. 502
        $ncVentasCant       = 0;
        $ncVentasNeto       = '0';
        $ncVentasIva        = '0'; // Cód. 510

        // Crédito Fiscal (Compras)
        $comprasDocsCant    = 0;
        $comprasNeto        = '0';
        $comprasExento      = '0';
        $creditoFacturas    = '0'; // Cód. 520
        $ivaNoRecuperable   = '0';
        $ncComprasCant      = 0;
        $ncComprasNeto      = '0';
        $ncComprasIva       = '0'; // Cód. 528

        while ($r = $stmtRcv->fetch(PDO::FETCH_ASSOC)) {
            $op     = (string)$r['tipo_operacion'];
            $dte    = (int)$r['tipo_documento_sii'];
            $cant   = (int)$r['cantidad_docs'];
            $exento = $this->bcround((string)$r['sum_exento'], 0);
            $neto   = $this->bcround((string)$r['sum_neto'], 0);
            $iva    = $this->bcround((string)$r['sum_iva'], 0);
            $noRec  = $this->bcround((string)$r['sum_iva_no_recup'], 0);

            if ($op === 'VENTA') {
                if ($dte === 61) {
                    $ncVentasCant += $cant;
                    $ncVentasNeto  = bcadd($ncVentasNeto, $neto, 0);
                    $ncVentasIva   = bcadd($ncVentasIva, $iva, 0);
                } else {
                    $ventasDocsCant += $cant;
                    $ventasNeto      = bcadd($ventasNeto, $neto, 0);
                    $ventasExento    = bcadd($ventasExento, $exento, 0);
                    $debitoFacturas  = bcadd($debitoFacturas, $iva, 0);
                }
            } elseif ($op === 'COMPRA') {
                if ($dte === 61) {
                    $ncComprasCant += $cant;
                    $ncComprasNeto  = bcadd($ncComprasNeto, $neto, 0);
                    $ncComprasIva   = bcadd($ncComprasIva, $iva, 0);
                } else {
                    $comprasDocsCant  += $cant;
                    $comprasNeto       = bcadd($comprasNeto, $neto, 0);
                    $comprasExento     = bcadd($comprasExento, $exento, 0);
                    $creditoFacturas   = bcadd($creditoFacturas, $iva, 0);
                    $ivaNoRecuperable  = bcadd($ivaNoRecuperable, $noRec, 0);
                }
            }
        }

        // Totales Débito y Crédito Fiscal
        $totalDebitoFiscal  = bcsub($debitoFacturas, $ncVentasIva, 0);   // Cód. 538
        $totalCreditoFiscal = bcsub($creditoFacturas, $ncComprasIva, 0); // Crédito Fiscal neto

        // Determinación IVA: Cód. 89 (A pagar) vs Cód. 77 (Remanente)
        $diferenciaIva = bcsub($totalDebitoFiscal, $totalCreditoFiscal, 0);
        if (bccomp($diferenciaIva, '0', 0) > 0) {
            $ivaDeterminadoPagar = $diferenciaIva;
            $remanenteCredito    = '0';
        } elseif (bccomp($diferenciaIva, '0', 0) < 0) {
            $ivaDeterminadoPagar = '0';
            $remanenteCredito    = bcsub('0', $diferenciaIva, 0);
        } else {
            $ivaDeterminadoPagar = '0';
            $remanenteCredito    = '0';
        }

        // Honorarios BHE 2026 (15,25% - Código 151)
        $stmtBhe = $this->pdo->prepare("
            SELECT COUNT(*) AS cantidad_bhe,
                   COALESCE(SUM(monto_bruto), 0) AS total_bruto,
                   COALESCE(SUM(monto_retencion), 0) AS total_retencion
            FROM libro_honorarios
            WHERE empresa_id = :empresa_id
              AND periodo_id = :periodo_id
              AND estado = 'VIGENTE'
        ");
        $stmtBhe->execute([
            ':empresa_id' => $empresaId,
            ':periodo_id' => $periodoId,
        ]);
        $bhe = $stmtBhe->fetch(PDO::FETCH_ASSOC);

        $cantidadBhe     = (int)($bhe['cantidad_bhe'] ?? 0);
        $honorariosBruto = $this->bcround((string)($bhe['total_bruto'] ?? '0'), 0);
        $retencionBhe151 = $this->bcround((string)($bhe['total_retencion'] ?? '0'), 0);

        // Base Imponible PPM (Código 563): Ventas Netas - NC Ventas Netas + Ventas Exentas
        $baseImponiblePpm = bcadd(bcsub($ventasNeto, $ncVentasNeto, 0), $ventasExento, 0);
        if (bccomp($baseImponiblePpm, '0', 0) < 0) {
            $baseImponiblePpm = '0';
        }

        // Total Impuestos Determinados antes de PPM (Cód. 89 + Cód. 151)
        $totalImpuestosSinPpm = bcadd($ivaDeterminadoPagar, $retencionBhe151, 0);

        return [
            'debito_fiscal' => [
                'cantidad_docs'      => $ventasDocsCant,
                'ventas_netas'       => $ventasNeto,
                'ventas_exentas_586' => $ventasExento,
                'debito_dte_502'     => $debitoFacturas,
                'cantidad_nc'        => $ncVentasCant,
                'nc_neto'            => $ncVentasNeto,
                'nc_debito_510'      => $ncVentasIva,
                'total_debito_538'   => $totalDebitoFiscal,
            ],
            'credito_fiscal' => [
                'cantidad_docs'      => $comprasDocsCant,
                'compras_netas'      => $comprasNeto,
                'compras_exentas_562'=> $comprasExento,
                'credito_dte_520'    => $creditoFacturas,
                'iva_no_recuperable' => $ivaNoRecuperable,
                'cantidad_nc'        => $ncComprasCant,
                'nc_neto'            => $ncComprasNeto,
                'nc_credito_528'     => $ncComprasIva,
                'total_credito'      => $totalCreditoFiscal,
            ],
            'determinacion_iva' => [
                'iva_pagar_89' => $ivaDeterminadoPagar,
                'remanente_77' => $remanenteCredito,
            ],
            'retenciones_y_ppm' => [
                'cantidad_bhe'          => $cantidadBhe,
                'honorarios_bruto'      => $honorariosBruto,
                'retencion_bhe_151'     => $retencionBhe151,
                'base_imponible_ppm_563'=> $baseImponiblePpm,
            ],
            'total_f29_sin_ppm' => $totalImpuestosSinPpm,
        ];
    }

    /**
     * Obtiene indicadores consolidados para el Dashboard ejecutivo del Contador
     * sobre la empresa cliente y período fiscal activos.
     */
    public function obtenerResumenDashboard(int $empresaId, int $periodoId): array
    {
        if ($empresaId <= 0 || $periodoId <= 0) {
            throw new InvalidArgumentException('Los parámetros empresa_id y periodo_id son obligatorios.');
        }

        $balance    = $this->obtenerBalanceTributario($empresaId, $periodoId);
        $resultados = $this->obtenerEstadoResultados($empresaId, $periodoId);
        $f29        = $this->obtenerBorradorF29($empresaId, $periodoId);

        $stmtAsientos = $this->pdo->prepare("
            SELECT COUNT(*) FROM asientos
            WHERE empresa_id = :empresa_id AND periodo_id = :periodo_id
        ");
        $stmtAsientos->execute([
            ':empresa_id' => $empresaId,
            ':periodo_id' => $periodoId,
        ]);
        $totalAsientos = (int)$stmtAsientos->fetchColumn();

        return [
            'total_activo'         => $balance['subtotales']['activo'],
            'total_pasivo'         => $balance['subtotales']['pasivo'],
            'balance_cuadrado'     => $balance['cuadrado'],
            'total_ingresos'       => $resultados['resumen']['total_ingresos'],
            'total_costos'         => $resultados['resumen']['total_costos'],
            'total_gastos'         => $resultados['resumen']['total_gastos'],
            'resultado_neto'       => $resultados['resumen']['resultado_neto'],
            'estado_resultado'     => $resultados['resumen']['estado'],
            'total_asientos'       => $totalAsientos,
            'honorarios_bruto'     => $f29['retenciones_y_ppm']['honorarios_bruto'],
            'retencion_bhe_f29'    => $f29['retenciones_y_ppm']['retencion_bhe_151'],
            'iva_debito_538'       => $f29['debito_fiscal']['total_debito_538'],
            'iva_credito_total'    => $f29['credito_fiscal']['total_credito'],
            'iva_pagar_89'         => $f29['determinacion_iva']['iva_pagar_89'],
            'remanente_iva_77'     => $f29['determinacion_iva']['remanente_77'],
        ];
    }

    private function esFechaValida(string $fecha): bool
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $fecha);
        return $dt !== false && $dt->format('Y-m-d') === $fecha;
    }

    private function bcround(string $number, int $scale = 0): string
    {
        if (strpos($number, '.') === false) {
            return bcadd($number, '0', $scale);
        }

        $offset = '0.' . str_repeat('0', $scale) . '5';

        if (bccomp($number, '0', 4) >= 0) {
            return bcadd($number, $offset, $scale);
        }

        return bcsub($number, $offset, $scale);
    }
}
