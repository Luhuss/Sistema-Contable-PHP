<?php

declare(strict_types=1);

/**
 * Servicio de Cierre de Ejercicio Comercial y Apertura del Ejercicio Siguiente (Chile - SII).
 *
 * Genera de forma atómica (ACID):
 * 1. Asiento de CIERRE (31/12/YYYY): Salda cuentas de Resultado (INGRESO, COSTO, GASTO)
 *    traspasando la utilidad o pérdida neta a Resultado del Ejercicio (2.3.02.201).
 * 2. Cierre de períodos fiscales abiertos del año comercial cerrado (opcional/recomendado).
 * 3. Asiento de APERTURA (01/01/YYYY+1): Traslada saldos de Activo, Pasivo y Patrimonio
 *    (reclasificando Resultado del Ejercicio a Resultado Ejercicios Anteriores 2.3.02.101).
 */
class CierreAnualService
{
    private PDO $pdo;
    private AsientoService $asientoService;
    private AuditoriaService $auditoriaService;

    public function __construct(
        PDO $pdo,
        AsientoService $asientoService,
        AuditoriaService $auditoriaService
    ) {
        $this->pdo              = $pdo;
        $this->asientoService   = $asientoService;
        $this->auditoriaService = $auditoriaService;
    }

    /**
     * Calcula la previsualización completa del Cierre Anual y Apertura para un año comercial.
     *
     * @return array<string, mixed>
     */
    public function simularCierreAnual(int $empresaId, int $anio): array
    {
        if ($empresaId <= 0 || $anio < 2000 || $anio > 2100) {
            throw new InvalidArgumentException('Parámetros de empresa o año comercial inválidos.');
        }

        // Verificar si existe un asiento de CIERRE vigente (no revertido por CONTRAASIENTO)
        $stmtYaCerrado = $this->pdo->prepare("
            SELECT a.id, a.periodo_id, a.numero_asiento, a.fecha, a.glosa
            FROM asientos a
            INNER JOIN periodos_fiscales pf ON pf.id = a.periodo_id
            WHERE a.empresa_id = :empresa_id
              AND pf.anio = :anio
              AND a.tipo_asiento = 'CIERRE'
              AND NOT EXISTS (
                  SELECT 1 FROM asientos rev
                  WHERE rev.empresa_id = a.empresa_id
                    AND rev.asiento_referencia_id = a.id
                    AND rev.tipo_asiento = 'CONTRAASIENTO'
              )
            ORDER BY a.id DESC
            LIMIT 1
        ");
        $stmtYaCerrado->execute([
            ':empresa_id' => $empresaId,
            ':anio'       => $anio,
        ]);
        $asientoCierreExistente = $stmtYaCerrado->fetch(PDO::FETCH_ASSOC) ?: null;

        // Verificar si existe un asiento de APERTURA vigente (no revertido por CONTRAASIENTO)
        $anioSiguiente = $anio + 1;
        $stmtYaApertura = $this->pdo->prepare("
            SELECT a.id, a.periodo_id, a.numero_asiento, a.fecha, a.glosa
            FROM asientos a
            INNER JOIN periodos_fiscales pf ON pf.id = a.periodo_id
            WHERE a.empresa_id = :empresa_id
              AND pf.anio = :anio_sig
              AND a.tipo_asiento = 'APERTURA'
              AND NOT EXISTS (
                  SELECT 1 FROM asientos rev
                  WHERE rev.empresa_id = a.empresa_id
                    AND rev.asiento_referencia_id = a.id
                    AND rev.tipo_asiento = 'CONTRAASIENTO'
              )
            ORDER BY a.id DESC
            LIMIT 1
        ");
        $stmtYaApertura->execute([
            ':empresa_id' => $empresaId,
            ':anio_sig'   => $anioSiguiente,
        ]);
        $asientoAperturaExistente = $stmtYaApertura->fetch(PDO::FETCH_ASSOC) ?: null;

        // Cuentas patrimoniales de destino (Resultado del Ejercicio y Ejercicios Anteriores)
        $ctaResultadoEjercicio  = $this->buscarCuentaPorCodigo($empresaId, '2.3.02.201');
        $ctaResultadoAnteriores = $this->buscarCuentaPorCodigo($empresaId, '2.3.02.101');

        if ($ctaResultadoEjercicio === null) {
            throw new RuntimeException("No existe la cuenta patrimonial '2.3.02.201 - Resultado del Ejercicio' en el Plan de Cuentas.");
        }
        if ($ctaResultadoAnteriores === null) {
            throw new RuntimeException("No existe la cuenta patrimonial '2.3.02.101 - Resultado Ej. Anteriores' en el Plan de Cuentas.");
        }

        // Obtener saldos acumulados de todo el año comercial (excluyendo asientos de CIERRE previos si los hubiera)
        $sqlSaldos = "
            SELECT pc.id AS cuenta_id,
                   pc.codigo,
                   pc.nombre,
                   pc.tipo,
                   pc.naturaleza,
                   COALESCE(SUM(da.debe), 0) AS suma_debe,
                   COALESCE(SUM(da.haber), 0) AS suma_haber
            FROM plan_cuentas pc
            INNER JOIN detalle_asientos da ON da.cuenta_id = pc.id
            INNER JOIN asientos a ON a.id = da.asiento_id
            INNER JOIN periodos_fiscales pf ON pf.id = a.periodo_id
            WHERE pc.empresa_id = :empresa_id
              AND pf.anio = :anio
              AND a.tipo_asiento <> 'CIERRE'
              AND NOT (
                  a.tipo_asiento = 'CONTRAASIENTO'
                  AND a.asiento_referencia_id IN (
                      SELECT c.id FROM asientos c WHERE c.empresa_id = :empresa_id_ref AND c.tipo_asiento = 'CIERRE'
                  )
              )
            GROUP BY pc.id, pc.codigo, pc.nombre, pc.tipo, pc.naturaleza
            ORDER BY pc.codigo ASC
        ";
        $stmtSaldos = $this->pdo->prepare($sqlSaldos);
        $stmtSaldos->execute([
            ':empresa_id'     => $empresaId,
            ':empresa_id_ref' => $empresaId,
            ':anio'           => $anio,
        ]);
        $rows = $stmtSaldos->fetchAll(PDO::FETCH_ASSOC);

        $lineasCierre       = [];
        $lineasApertura     = [];
        $totalIngresos      = '0.0000';
        $totalCostosGastos  = '0.0000';
        $totalActivos       = '0.0000';
        $totalPasivosPat    = '0.0000';
        $saldoPrevioEjAnt   = '0.0000'; // Saldo acreedor neto acumulado en 2.3.02.101
        $saldoPrevioResEj   = '0.0000'; // Saldo acreedor neto que pudiera traer 2.3.02.201

        foreach ($rows as $r) {
            $tipo      = (string)$r['tipo'];
            $codigo    = (string)$r['codigo'];
            $nombre    = (string)$r['nombre'];
            $cuentaId  = (int)$r['cuenta_id'];
            $sumaDebe  = bcadd((string)$r['suma_debe'], '0', 4);
            $sumaHaber = bcadd((string)$r['suma_haber'], '0', 4);
            $diff      = bcsub($sumaDebe, $sumaHaber, 4); // >0 saldo deudor, <0 saldo acreedor

            if (bccomp($diff, '0.0000', 4) === 0) {
                continue;
            }

            if (in_array($tipo, ['INGRESO', 'COSTO', 'GASTO'], true)) {
                if (bccomp($diff, '0.0000', 4) > 0) {
                    // Saldo Deudor -> se cierra abonando al HABER
                    $monto = $diff;
                    $lineasCierre[] = [
                        'cuenta_id'     => $cuentaId,
                        'cuenta_codigo' => $codigo,
                        'cuenta_nombre' => $nombre,
                        'tipo_cuenta'   => $tipo,
                        'debe'          => '0.0000',
                        'haber'         => $monto,
                        'glosa_linea'   => "Cierre ejercicio {$anio}: {$codigo} {$nombre}",
                    ];
                    if ($tipo === 'INGRESO') {
                        $totalIngresos = bcsub($totalIngresos, $monto, 4);
                    } else {
                        $totalCostosGastos = bcadd($totalCostosGastos, $monto, 4);
                    }
                } else {
                    // Saldo Acreedor -> se cierra cargando al DEBE
                    $monto = ltrim($diff, '-');
                    $lineasCierre[] = [
                        'cuenta_id'     => $cuentaId,
                        'cuenta_codigo' => $codigo,
                        'cuenta_nombre' => $nombre,
                        'tipo_cuenta'   => $tipo,
                        'debe'          => $monto,
                        'haber'         => '0.0000',
                        'glosa_linea'   => "Cierre ejercicio {$anio}: {$codigo} {$nombre}",
                    ];
                    if ($tipo === 'INGRESO') {
                        $totalIngresos = bcadd($totalIngresos, $monto, 4);
                    } else {
                        $totalCostosGastos = bcsub($totalCostosGastos, $monto, 4);
                    }
                }
            } elseif (in_array($tipo, ['ACTIVO', 'PASIVO', 'PATRIMONIO'], true)) {
                // Reclasificación automática en apertura:
                // Resultado del Ejercicio (2.3.02.201) se fusiona con Resultado Ej. Anteriores (2.3.02.101)
                if ($codigo === '2.3.02.201') {
                    // diff = debe - haber; en patrimonio saldo acreedor es < 0
                    $saldoPrevioResEj = bcsub($saldoPrevioResEj, $diff, 4);
                    continue;
                }
                if ($codigo === '2.3.02.101') {
                    $saldoPrevioEjAnt = bcsub($saldoPrevioEjAnt, $diff, 4);
                    continue;
                }

                if (bccomp($diff, '0.0000', 4) > 0) {
                    // Saldo Deudor -> abre en el DEBE
                    $monto = $diff;
                    $lineasApertura[] = [
                        'cuenta_id'     => $cuentaId,
                        'cuenta_codigo' => $codigo,
                        'cuenta_nombre' => $nombre,
                        'tipo_cuenta'   => $tipo,
                        'debe'          => $monto,
                        'haber'         => '0.0000',
                        'glosa_linea'   => "Apertura {$anioSiguiente}: saldo inicial {$codigo}",
                    ];
                    if ($tipo === 'ACTIVO') {
                        $totalActivos = bcadd($totalActivos, $monto, 4);
                    } else {
                        $totalPasivosPat = bcsub($totalPasivosPat, $monto, 4);
                    }
                } else {
                    // Saldo Acreedor -> abre en el HABER
                    $monto = ltrim($diff, '-');
                    $lineasApertura[] = [
                        'cuenta_id'     => $cuentaId,
                        'cuenta_codigo' => $codigo,
                        'cuenta_nombre' => $nombre,
                        'tipo_cuenta'   => $tipo,
                        'debe'          => '0.0000',
                        'haber'         => $monto,
                        'glosa_linea'   => "Apertura {$anioSiguiente}: saldo inicial {$codigo}",
                    ];
                    if ($tipo === 'ACTIVO') {
                        $totalActivos = bcsub($totalActivos, $monto, 4);
                    } else {
                        $totalPasivosPat = bcadd($totalPasivosPat, $monto, 4);
                    }
                }
            }
        }

        // Resultado neto del ejercicio: Ingresos - Costos/Gastos (>0 Utilidad, <0 Pérdida)
        $resultadoEjercicio = bcsub($totalIngresos, $totalCostosGastos, 4);

        // Línea de cuadratura del asiento de CIERRE hacia 2.3.02.201 Resultado del Ejercicio
        if (bccomp($resultadoEjercicio, '0.0000', 4) > 0) {
            // Utilidad del ejercicio -> Abono al HABER de Resultado del Ejercicio
            $lineasCierre[] = [
                'cuenta_id'     => (int)$ctaResultadoEjercicio['id'],
                'cuenta_codigo' => (string)$ctaResultadoEjercicio['codigo'],
                'cuenta_nombre' => (string)$ctaResultadoEjercicio['nombre'],
                'tipo_cuenta'   => 'PATRIMONIO',
                'debe'          => '0.0000',
                'haber'         => $resultadoEjercicio,
                'glosa_linea'   => "Utilidad neta ejercicio comercial {$anio}",
            ];
        } elseif (bccomp($resultadoEjercicio, '0.0000', 4) < 0) {
            // Pérdida del ejercicio -> Cargo al DEBE de Resultado del Ejercicio
            $lineasCierre[] = [
                'cuenta_id'     => (int)$ctaResultadoEjercicio['id'],
                'cuenta_codigo' => (string)$ctaResultadoEjercicio['codigo'],
                'cuenta_nombre' => (string)$ctaResultadoEjercicio['nombre'],
                'tipo_cuenta'   => 'PATRIMONIO',
                'debe'          => ltrim($resultadoEjercicio, '-'),
                'haber'         => '0.0000',
                'glosa_linea'   => "Pérdida neta ejercicio comercial {$anio}",
            ];
        }

        // En el asiento de APERTURA del año siguiente, el Resultado del Ejercicio pasa a Resultado Ejercicios Anteriores
        $totalAcumuladoEjAnt = bcadd(bcadd($saldoPrevioEjAnt, $saldoPrevioResEj, 4), $resultadoEjercicio, 4);
        if (bccomp($totalAcumuladoEjAnt, '0.0000', 4) > 0) {
            $lineasApertura[] = [
                'cuenta_id'     => (int)$ctaResultadoAnteriores['id'],
                'cuenta_codigo' => (string)$ctaResultadoAnteriores['codigo'],
                'cuenta_nombre' => (string)$ctaResultadoAnteriores['nombre'],
                'tipo_cuenta'   => 'PATRIMONIO',
                'debe'          => '0.0000',
                'haber'         => $totalAcumuladoEjAnt,
                'glosa_linea'   => "Traspaso resultados acumulados al cierre {$anio}",
            ];
            $totalPasivosPat = bcadd($totalPasivosPat, $totalAcumuladoEjAnt, 4);
        } elseif (bccomp($totalAcumuladoEjAnt, '0.0000', 4) < 0) {
            $perdidaAcum = ltrim($totalAcumuladoEjAnt, '-');
            $lineasApertura[] = [
                'cuenta_id'     => (int)$ctaResultadoAnteriores['id'],
                'cuenta_codigo' => (string)$ctaResultadoAnteriores['codigo'],
                'cuenta_nombre' => (string)$ctaResultadoAnteriores['nombre'],
                'tipo_cuenta'   => 'PATRIMONIO',
                'debe'          => $perdidaAcum,
                'haber'         => '0.0000',
                'glosa_linea'   => "Traspaso pérdidas acumuladas al cierre {$anio}",
            ];
            $totalPasivosPat = bcsub($totalPasivosPat, $perdidaAcum, 4);
        }

        // Totales de cuadratura
        $cierreDebe  = '0.0000';
        $cierreHaber = '0.0000';
        foreach ($lineasCierre as $lc) {
            $cierreDebe  = bcadd($cierreDebe, $lc['debe'], 4);
            $cierreHaber = bcadd($cierreHaber, $lc['haber'], 4);
        }

        $aperturaDebe  = '0.0000';
        $aperturaHaber = '0.0000';
        foreach ($lineasApertura as $la) {
            $aperturaDebe  = bcadd($aperturaDebe, $la['debe'], 4);
            $aperturaHaber = bcadd($aperturaHaber, $la['haber'], 4);
        }

        // Períodos del año comercial
        $stmtPer = $this->pdo->prepare("
            SELECT id, anio, mes, estado
            FROM periodos_fiscales
            WHERE empresa_id = :empresa_id AND anio = :anio
            ORDER BY mes ASC
        ");
        $stmtPer->execute([
            ':empresa_id' => $empresaId,
            ':anio'       => $anio,
        ]);
        $periodosAnio = $stmtPer->fetchAll(PDO::FETCH_ASSOC);

        return [
            'anio_cierre'                => $anio,
            'anio_apertura'              => $anioSiguiente,
            'ya_cerrado'                 => $asientoCierreExistente !== null,
            'asiento_cierre_existente'   => $asientoCierreExistente,
            'ya_aperturado'              => $asientoAperturaExistente !== null,
            'asiento_apertura_existente' => $asientoAperturaExistente,
            'periodos_anio'              => $periodosAnio,
            'total_ingresos'             => $this->bcround($totalIngresos, 0),
            'total_costos_gastos'        => $this->bcround($totalCostosGastos, 0),
            'resultado_ejercicio'        => $this->bcround($resultadoEjercicio, 0),
            'es_utilidad'                => bccomp($resultadoEjercicio, '0.0000', 4) >= 0,
            'total_activos'              => $this->bcround($totalActivos, 0),
            'total_pasivos_pat'          => $this->bcround($totalPasivosPat, 0),
            'lineas_cierre'              => $lineasCierre,
            'cierre_total_debe'          => $this->bcround($cierreDebe, 0),
            'cierre_total_haber'         => $this->bcround($cierreHaber, 0),
            'cierre_cuadrado'            => bccomp($cierreDebe, $cierreHaber, 4) === 0,
            'lineas_apertura'            => $lineasApertura,
            'apertura_total_debe'        => $this->bcround($aperturaDebe, 0),
            'apertura_total_haber'       => $this->bcround($aperturaHaber, 0),
            'apertura_cuadrada'          => bccomp($aperturaDebe, $aperturaHaber, 4) === 0,
        ];
    }

    /**
     * Ejecuta el Cierre de Ejercicio Anual y genera el Asiento de Apertura del ejercicio siguiente.
     *
     * @return array{
     *     asiento_cierre_id: int|null,
     *     asiento_apertura_id: int|null,
     *     periodo_apertura_id: int|null,
     *     resultado_ejercicio: string
     * }
     */
    public function ejecutarCierreAnual(
        int $empresaId,
        int $anio,
        int $usuarioId,
        bool $generarApertura = true,
        bool $cerrarPeriodosAnio = true
    ): array {
        $sim = $this->simularCierreAnual($empresaId, $anio);

        if ($sim['ya_cerrado']) {
            throw new RuntimeException("El año comercial {$anio} ya cuenta con un asiento de CIERRE registrado.");
        }

        if (empty($sim['periodos_anio'])) {
            throw new RuntimeException("No existen períodos fiscales registrados para el año comercial {$anio}.");
        }

        if (empty($sim['lineas_cierre']) && empty($sim['lineas_apertura'])) {
            throw new RuntimeException("No existen movimientos contables en el año comercial {$anio} para cerrar.");
        }

        if (!$sim['cierre_cuadrado']) {
            throw new RuntimeException("El asiento de cierre no cuadra en partida doble.");
        }

        if ($generarApertura && !$sim['apertura_cuadrada']) {
            throw new RuntimeException("El asiento de apertura del año {$sim['anio_apertura']} no cuadra en partida doble.");
        }

        $transaccionPropia = !$this->pdo->inTransaction();
        if ($transaccionPropia) {
            $this->pdo->beginTransaction();
        }

        try {
            // 1. Asegurar o abrir el período Diciembre del año a cerrar para alojar el asiento de cierre al 31/12/YYYY
            $periodoCierreId = $this->obtenerOAbrirPeriodo($empresaId, $anio, 12, true);

            $asientoCierreId = null;
            if (count($sim['lineas_cierre']) >= 2) {
                $fechaCierre = sprintf('%04d-12-31', $anio);
                $glosaCierre = "Asiento de Cierre de Cuentas de Resultado — Ejercicio Comercial {$anio}";
                $asientoCierreId = $this->asientoService->registrarAsiento(
                    $empresaId,
                    $periodoCierreId,
                    $fechaCierre,
                    $glosaCierre,
                    $sim['lineas_cierre'],
                    'CIERRE'
                );
            }

            // 2. Cerrar todos los períodos mensuales del año comercial cerrado si se solicitó
            if ($cerrarPeriodosAnio) {
                $stmtCerrarPers = $this->pdo->prepare("
                    UPDATE periodos_fiscales
                    SET estado = 'CERRADO',
                        cerrado_por = :usuario_id,
                        cerrado_en = NOW()
                    WHERE empresa_id = :empresa_id
                      AND anio = :anio
                      AND estado = 'ABIERTO'
                ");
                $stmtCerrarPers->execute([
                    ':usuario_id' => $usuarioId,
                    ':empresa_id' => $empresaId,
                    ':anio'       => $anio,
                ]);
            }

            // 3. Generar Asiento de Apertura en Enero del año comercial siguiente (01/01/YYYY+1)
            $asientoAperturaId = null;
            $periodoAperturaId = null;

            if ($generarApertura && count($sim['lineas_apertura']) >= 2) {
                if ($sim['ya_aperturado']) {
                    throw new RuntimeException("El año comercial {$sim['anio_apertura']} ya tiene un asiento de APERTURA.");
                }

                $anioSig           = (int)$sim['anio_apertura'];
                $periodoAperturaId = $this->obtenerOAbrirPeriodo($empresaId, $anioSig, 1, true);
                $fechaApertura     = sprintf('%04d-01-01', $anioSig);
                $glosaApertura     = "Asiento de Apertura Ejercicio Comercial {$anioSig} (Saldos al 31/12/{$anio})";

                $asientoAperturaId = $this->asientoService->registrarAsiento(
                    $empresaId,
                    $periodoAperturaId,
                    $fechaApertura,
                    $glosaApertura,
                    $sim['lineas_apertura'],
                    'APERTURA'
                );
            }

            $this->auditoriaService->registrarEvento(
                $empresaId,
                'CIERRE_ANUAL',
                'periodos_fiscales',
                $periodoCierreId,
                [
                    'usuario_id'          => $usuarioId,
                    'anio_cerrado'        => $anio,
                    'asiento_cierre_id'   => $asientoCierreId,
                    'asiento_apertura_id' => $asientoAperturaId,
                    'resultado_ejercicio' => $sim['resultado_ejercicio'],
                    'periodos_cerrados'   => $cerrarPeriodosAnio,
                ]
            );

            if ($transaccionPropia) {
                $this->pdo->commit();
            }

            return [
                'asiento_cierre_id'   => $asientoCierreId,
                'asiento_apertura_id' => $asientoAperturaId,
                'periodo_apertura_id' => $periodoAperturaId,
                'resultado_ejercicio' => (string)$sim['resultado_ejercicio'],
            ];
        } catch (Throwable $e) {
            if ($transaccionPropia && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Revierte de forma auditada un Cierre de Ejercicio Anual (y su Asiento de Apertura asociado)
     * mediante contraasientos inversos inmutables (ADR-002), reabriendo Diciembre del año cerrado
     * para permitir contabilizar ajustes u omisiones antes de volver a cerrar.
     *
     * @return array{
     *     contraasiento_cierre_id: int,
     *     contraasiento_apertura_id: int|null,
     *     periodo_reabierto_id: int
     * }
     */
    public function revertirCierreAnual(
        int $empresaId,
        int $anio,
        int $usuarioId,
        string $motivo
    ): array {
        $motivoLimpio = trim($motivo);
        if (mb_strlen($motivoLimpio) < 5) {
            throw new InvalidArgumentException('Debe indicar un motivo válido de reversión (mínimo 5 caracteres).');
        }

        $sim = $this->simularCierreAnual($empresaId, $anio);
        if (!$sim['ya_cerrado'] || $sim['asiento_cierre_existente'] === null) {
            throw new RuntimeException("El año comercial {$anio} no tiene un cierre vigente para revertir.");
        }

        $asientoCierre   = $sim['asiento_cierre_existente'];
        $asientoApertura = $sim['asiento_apertura_existente'];

        $transaccionPropia = !$this->pdo->inTransaction();
        if ($transaccionPropia) {
            $this->pdo->beginTransaction();
        }

        try {
            $contraAperturaId = null;

            // 1. Si existe Asiento de Apertura vigente en YYYY+1, emitir primero su contraasiento
            if ($asientoApertura !== null) {
                $anioSig           = (int)$sim['anio_apertura'];
                $periodoAperturaId = $this->obtenerOAbrirPeriodo($empresaId, $anioSig, 1, true);
                $lineasInvApertura = $this->construirLineasContraasiento((int)$asientoApertura['id'], $motivoLimpio);

                $glosaRevApertura = sprintf(
                    'Contraasiento Apertura %d (Reversa Cierre %d): %s',
                    $anioSig,
                    $anio,
                    $motivoLimpio
                );

                $contraAperturaId = $this->asientoService->registrarAsiento(
                    $empresaId,
                    $periodoAperturaId,
                    (string)$asientoApertura['fecha'],
                    $glosaRevApertura,
                    $lineasInvApertura,
                    'CONTRAASIENTO',
                    (int)$asientoApertura['id']
                );
            }

            // 2. Reabrir período Diciembre YYYY y emitir contraasiento del Cierre Anual al 31/12/YYYY
            $periodoCierreId = $this->obtenerOAbrirPeriodo($empresaId, $anio, 12, true);
            $lineasInvCierre = $this->construirLineasContraasiento((int)$asientoCierre['id'], $motivoLimpio);

            $glosaRevCierre = sprintf(
                'Contraasiento Cierre Anual %d: %s',
                $anio,
                $motivoLimpio
            );

            $contraCierreId = $this->asientoService->registrarAsiento(
                $empresaId,
                $periodoCierreId,
                (string)$asientoCierre['fecha'],
                $glosaRevCierre,
                $lineasInvCierre,
                'CONTRAASIENTO',
                (int)$asientoCierre['id']
            );

            $this->auditoriaService->registrarEvento(
                $empresaId,
                'REVERSA_CIERRE_ANUAL',
                'asientos',
                $contraCierreId,
                [
                    'usuario_id'                => $usuarioId,
                    'anio_revertido'            => $anio,
                    'asiento_cierre_original'   => (int)$asientoCierre['id'],
                    'contraasiento_cierre_id'   => $contraCierreId,
                    'asiento_apertura_original' => $asientoApertura !== null ? (int)$asientoApertura['id'] : null,
                    'contraasiento_apertura_id' => $contraAperturaId,
                    'motivo'                    => $motivoLimpio,
                ]
            );

            if ($transaccionPropia) {
                $this->pdo->commit();
            }

            return [
                'contraasiento_cierre_id'   => $contraCierreId,
                'contraasiento_apertura_id' => $contraAperturaId,
                'periodo_reabierto_id'      => $periodoCierreId,
            ];
        } catch (Throwable $e) {
            if ($transaccionPropia && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lee las líneas de un asiento original e invierte Debe <-> Haber para generar un contraasiento exacto.
     *
     * @return array<int, array<string, mixed>>
     */
    private function construirLineasContraasiento(int $asientoOriginalId, string $motivo): array
    {
        $stmt = $this->pdo->prepare("
            SELECT cuenta_id, debe, haber
            FROM detalle_asientos
            WHERE asiento_id = :asiento_id
            ORDER BY id ASC
        ");
        $stmt->execute([':asiento_id' => $asientoOriginalId]);
        $detalles = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($detalles) < 2) {
            throw new RuntimeException("El asiento original #{$asientoOriginalId} no contiene líneas válidas para revertir.");
        }

        $invertidas = [];
        foreach ($detalles as $d) {
            $invertidas[] = [
                'cuenta_id'   => (int)$d['cuenta_id'],
                'debe'        => bcadd((string)$d['haber'], '0', 4),
                'haber'       => bcadd((string)$d['debe'], '0', 4),
                'glosa_linea' => mb_substr("Reversa asiento #{$asientoOriginalId}: {$motivo}", 0, 200),
            ];
        }

        return $invertidas;
    }

    private function obtenerOAbrirPeriodo(int $empresaId, int $anio, int $mes, bool $dejarAbierto): int
    {
        $stmt = $this->pdo->prepare("
            SELECT id, estado
            FROM periodos_fiscales
            WHERE empresa_id = :empresa_id AND anio = :anio AND mes = :mes
            LIMIT 1
        ");
        $stmt->execute([
            ':empresa_id' => $empresaId,
            ':anio'       => $anio,
            ':mes'        => $mes,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $id = (int)$row['id'];
            if ($dejarAbierto && $row['estado'] !== 'ABIERTO') {
                $upd = $this->pdo->prepare("
                    UPDATE periodos_fiscales
                    SET estado = 'ABIERTO', cerrado_por = NULL, cerrado_en = NULL
                    WHERE id = :id
                ");
                $upd->execute([':id' => $id]);
            }
            return $id;
        }

        $ins = $this->pdo->prepare("
            INSERT INTO periodos_fiscales (empresa_id, anio, mes, estado)
            VALUES (:empresa_id, :anio, :mes, 'ABIERTO')
        ");
        $ins->execute([
            ':empresa_id' => $empresaId,
            ':anio'       => $anio,
            ':mes'        => $mes,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buscarCuentaPorCodigo(int $empresaId, string $codigo): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, codigo, nombre, tipo, naturaleza
            FROM plan_cuentas
            WHERE empresa_id = :empresa_id AND codigo = :codigo AND activa = 1 AND es_imputable = 1
            LIMIT 1
        ");
        $stmt->execute([
            ':empresa_id' => $empresaId,
            ':codigo'     => $codigo,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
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
