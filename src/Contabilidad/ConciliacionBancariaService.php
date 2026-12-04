<?php

declare(strict_types=1);

require_once __DIR__ . '/AsientoService.php';
require_once __DIR__ . '/../Auditoria/AuditoriaService.php';

/**
 * Servicio de Conciliación Bancaria Multi-Tenant.
 *
 * Cruza movimientos de cartola bancaria (CSV) contra los registros contables
 * del Libro Mayor de una cuenta Banco (Activo - Naturaleza Deudora), aplicando
 * aritmética exacta BCMath y trazabilidad inmutable en AuditoriaService.
 */
final class ConciliacionBancariaService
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
     * Importa una cartola bancaria CSV para una cuenta Banco y período,
     * ejecutando automáticamente el cruce (auto-matching) con asientos contables.
     *
     * @param int    $empresaId
     * @param int    $periodoId
     * @param int    $cuentaBancoId
     * @param string $rutaArchivo
     * @param int    $usuarioId
     * @return array{importados: int, auto_conciliados: int, pendientes: int}
     * @throws RuntimeException
     */
    public function importarCartolaCsv(
        int $empresaId,
        int $periodoId,
        int $cuentaBancoId,
        string $rutaArchivo,
        int $usuarioId
    ): array {
        $this->validarCuentaBancoEmpresa($empresaId, $cuentaBancoId);
        $periodo = $this->obtenerPeriodo($empresaId, $periodoId);

        $lineas = $this->leerLineasNormalizadas($rutaArchivo);
        if (count($lineas) < 2) {
            throw new RuntimeException('La cartola CSV está vacía o no contiene movimientos.');
        }

        $separador = substr_count($lineas[0], ';') >= substr_count($lineas[0], ',') ? ';' : ',';
        $headers   = str_getcsv($lineas[0], $separador);
        $mapa      = $this->mapearEncabezadosCartola($headers);

        $movimientos = [];
        for ($i = 1, $n = count($lineas); $i < $n; $i++) {
            $linea = trim($lineas[$i]);
            if ($linea === '') {
                continue;
            }
            $cols = str_getcsv($linea, $separador);
            $parsed = $this->parsearFilaCartola($cols, $mapa, (int)$periodo['anio'], (int)$periodo['mes']);
            if ($parsed !== null) {
                $movimientos[] = $parsed;
            }
        }

        if (empty($movimientos)) {
            throw new RuntimeException('No se encontraron movimientos válidos dentro del período activo en el CSV.');
        }

        $transaccionPropia = !$this->pdo->inTransaction();
        if ($transaccionPropia) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmtIns = $this->pdo->prepare("
                INSERT INTO conciliacion_movimientos_cartola (
                    empresa_id, periodo_id, cuenta_banco_id, fecha_movimiento,
                    numero_documento, descripcion_banco, cargo, abono, estado
                ) VALUES (
                    :empresa_id, :periodo_id, :cuenta_banco_id, :fecha_movimiento,
                    :numero_documento, :descripcion_banco, :cargo, :abono, 'PENDIENTE'
                )
            ");

            $importados = 0;
            foreach ($movimientos as $mov) {
                $stmtIns->execute([
                    ':empresa_id'        => $empresaId,
                    ':periodo_id'        => $periodoId,
                    ':cuenta_banco_id'   => $cuentaBancoId,
                    ':fecha_movimiento'  => $mov['fecha'],
                    ':numero_documento'  => $mov['documento'],
                    ':descripcion_banco' => $mov['descripcion'],
                    ':cargo'             => $mov['cargo'],
                    ':abono'             => $mov['abono'],
                ]);
                $importados++;
            }

            $autoConciliados = $this->ejecutarAutoConciliacion($empresaId, $periodoId, $cuentaBancoId, $usuarioId);

            $this->auditoriaService->registrarEvento(
                $empresaId,
                'INSERT',
                'conciliacion_movimientos_cartola',
                $cuentaBancoId,
                [
                    'periodo_id'       => $periodoId,
                    'cuenta_banco_id'  => $cuentaBancoId,
                    'importados'       => $importados,
                    'auto_conciliados' => $autoConciliados,
                    'usuario_id'       => $usuarioId,
                ]
            );

            if ($transaccionPropia) {
                $this->pdo->commit();
            }

            return [
                'importados'       => $importados,
                'auto_conciliados' => $autoConciliados,
                'pendientes'       => max(0, $importados - $autoConciliados),
            ];
        } catch (Throwable $e) {
            if ($transaccionPropia && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new RuntimeException('Error al importar cartola bancaria: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Cruza automáticamente movimientos PENDIENTES de cartola contra líneas contables
     * no conciliadas de la cuenta Banco (Abono cartola == DEBE contable; Cargo cartola == HABER contable).
     *
     * @return int Cantidad de movimientos conciliados automáticamente
     */
    public function ejecutarAutoConciliacion(
        int $empresaId,
        int $periodoId,
        int $cuentaBancoId,
        int $usuarioId
    ): int {
        $pendientesCartola = $this->listarMovimientosCartola($empresaId, $periodoId, $cuentaBancoId, 'PENDIENTE');
        if (empty($pendientesCartola)) {
            return 0;
        }

        $pendientesLibros = $this->listarMovimientosLibrosNoConciliados($empresaId, $periodoId, $cuentaBancoId);
        if (empty($pendientesLibros)) {
            return 0;
        }

        $usadosLibros = [];
        $conciliados  = 0;

        $stmtUpd = $this->pdo->prepare("
            UPDATE conciliacion_movimientos_cartola
            SET estado = 'CONCILIADO',
                detalle_asiento_id = :detalle_id,
                conciliado_por = :usuario_id,
                conciliado_en = NOW()
            WHERE id = :id AND empresa_id = :empresa_id AND estado = 'PENDIENTE'
        ");

        foreach ($pendientesCartola as $cart) {
            $abonoCart = bcadd((string)$cart['abono'], '0', 4);
            $cargoCart = bcadd((string)$cart['cargo'], '0', 4);
            $fechaCart = strtotime((string)$cart['fecha_movimiento']);

            $mejorLibroId = null;
            $menorDiffDias = 999;

            foreach ($pendientesLibros as $lib) {
                $detalleId = (int)$lib['detalle_id'];
                if (isset($usadosLibros[$detalleId])) {
                    continue;
                }

                $debeLib  = bcadd((string)$lib['debe'], '0', 4);
                $haberLib = bcadd((string)$lib['haber'], '0', 4);

                // Abono en banco = Entrada en Activo (DEBE); Cargo en banco = Salida en Activo (HABER)
                $coincideMonto = (bccomp($abonoCart, '0.0000', 4) > 0 && bccomp($abonoCart, $debeLib, 4) === 0)
                    || (bccomp($cargoCart, '0.0000', 4) > 0 && bccomp($cargoCart, $haberLib, 4) === 0);

                if (!$coincideMonto) {
                    continue;
                }

                $fechaLib = strtotime((string)$lib['fecha']);
                $diffDias = (int)round(abs($fechaCart - $fechaLib) / 86400);

                if ($diffDias <= 5 && $diffDias < $menorDiffDias) {
                    $menorDiffDias = $diffDias;
                    $mejorLibroId  = $detalleId;
                    if ($diffDias === 0) {
                        break;
                    }
                }
            }

            if ($mejorLibroId !== null) {
                $stmtUpd->execute([
                    ':detalle_id' => $mejorLibroId,
                    ':usuario_id' => $usuarioId,
                    ':id'         => (int)$cart['id'],
                    ':empresa_id' => $empresaId,
                ]);
                if ($stmtUpd->rowCount() > 0) {
                    $usadosLibros[$mejorLibroId] = true;
                    $conciliados++;
                }
            }
        }

        return $conciliados;
    }

    /**
     * Empareja manualmente una línea de cartola pendiente con una línea del Libro Mayor.
     */
    public function conciliarManual(
        int $empresaId,
        int $movimientoCartolaId,
        int $detalleAsientoId,
        int $usuarioId
    ): void {
        $stmtCart = $this->pdo->prepare("
            SELECT id, cuenta_banco_id, cargo, abono, estado
            FROM conciliacion_movimientos_cartola
            WHERE id = :id AND empresa_id = :empresa_id
            LIMIT 1
        ");
        $stmtCart->execute([':id' => $movimientoCartolaId, ':empresa_id' => $empresaId]);
        $cart = $stmtCart->fetch(PDO::FETCH_ASSOC);

        if (!$cart) {
            throw new RuntimeException('El movimiento de cartola no existe o no pertenece a la empresa.');
        }
        if ($cart['estado'] !== 'PENDIENTE') {
            throw new RuntimeException('El movimiento de cartola ya fue procesado.');
        }

        $stmtDet = $this->pdo->prepare("
            SELECT da.id, da.cuenta_id, da.debe, da.haber
            FROM detalle_asientos da
            INNER JOIN asientos a ON a.id = da.asiento_id
            WHERE da.id = :detalle_id AND a.empresa_id = :empresa_id AND a.estado = 'CONTABILIZADO'
            LIMIT 1
        ");
        $stmtDet->execute([':detalle_id' => $detalleAsientoId, ':empresa_id' => $empresaId]);
        $det = $stmtDet->fetch(PDO::FETCH_ASSOC);

        if (!$det || (int)$det['cuenta_id'] !== (int)$cart['cuenta_banco_id']) {
            throw new RuntimeException('La línea contable seleccionada no corresponde a la misma cuenta bancaria.');
        }

        // Validar que no esté ya conciliado con otra línea de cartola
        $stmtEnUso = $this->pdo->prepare("
            SELECT 1 FROM conciliacion_movimientos_cartola
            WHERE empresa_id = :empresa_id AND detalle_asiento_id = :detalle_id AND estado IN ('CONCILIADO', 'AJUSTADO')
            LIMIT 1
        ");
        $stmtEnUso->execute([':empresa_id' => $empresaId, ':detalle_id' => $detalleAsientoId]);
        if ($stmtEnUso->fetchColumn()) {
            throw new RuntimeException('Ese movimiento contable ya se encuentra conciliado.');
        }

        // Validar cuadratura exacta
        $abonoCart = bcadd((string)$cart['abono'], '0', 4);
        $cargoCart = bcadd((string)$cart['cargo'], '0', 4);
        $debeLib   = bcadd((string)$det['debe'], '0', 4);
        $haberLib  = bcadd((string)$det['haber'], '0', 4);

        $cuadra = (bccomp($abonoCart, '0.0000', 4) > 0 && bccomp($abonoCart, $debeLib, 4) === 0)
            || (bccomp($cargoCart, '0.0000', 4) > 0 && bccomp($cargoCart, $haberLib, 4) === 0);

        if (!$cuadra) {
            throw new RuntimeException('Los montos entre la cartola bancaria y el asiento contable no coinciden exactamente.');
        }

        $stmtUpd = $this->pdo->prepare("
            UPDATE conciliacion_movimientos_cartola
            SET estado = 'CONCILIADO',
                detalle_asiento_id = :detalle_id,
                conciliado_por = :usuario_id,
                conciliado_en = NOW()
            WHERE id = :id AND empresa_id = :empresa_id
        ");
        $stmtUpd->execute([
            ':detalle_id' => $detalleAsientoId,
            ':usuario_id' => $usuarioId,
            ':id'         => $movimientoCartolaId,
            ':empresa_id' => $empresaId,
        ]);

        $this->auditoriaService->registrarEvento(
            $empresaId,
            'UPDATE_CONCILIACION',
            'conciliacion_movimientos_cartola',
            $movimientoCartolaId,
            [
                'accion'             => 'CONCILIACION_MANUAL',
                'detalle_asiento_id' => $detalleAsientoId,
                'usuario_id'         => $usuarioId,
            ]
        );
    }

    /**
     * Genera un asiento contable para una partida bancaria no registrada en libros
     * (ej. comisiones bancarias, gastos de mantención, intereses ganados) y la marca AJUSTADO.
     */
    public function contabilizarAjusteBancario(
        int $empresaId,
        int $periodoId,
        int $movimientoCartolaId,
        int $cuentaContrapartidaId,
        string $glosaPersonalizada,
        int $usuarioId
    ): int {
        $stmtCart = $this->pdo->prepare("
            SELECT id, cuenta_banco_id, fecha_movimiento, descripcion_banco, cargo, abono, estado
            FROM conciliacion_movimientos_cartola
            WHERE id = :id AND empresa_id = :empresa_id AND periodo_id = :periodo_id
            LIMIT 1
        ");
        $stmtCart->execute([
            ':id'         => $movimientoCartolaId,
            ':empresa_id' => $empresaId,
            ':periodo_id' => $periodoId,
        ]);
        $cart = $stmtCart->fetch(PDO::FETCH_ASSOC);

        if (!$cart) {
            throw new RuntimeException('Movimiento de cartola no encontrado.');
        }
        if ($cart['estado'] !== 'PENDIENTE') {
            throw new RuntimeException('Solo se pueden ajustar movimientos en estado PENDIENTE.');
        }

        $cuentaBancoId = (int)$cart['cuenta_banco_id'];
        $cargo = bcadd((string)$cart['cargo'], '0', 4);
        $abono = bcadd((string)$cart['abono'], '0', 4);

        if (bccomp($cargo, '0.0000', 4) > 0) {
            // Cargo en cartola = salida de banco (HABER Banco / DEBE Gasto o Contrapartida)
            $lineas = [
                ['cuenta_id' => $cuentaContrapartidaId, 'debe' => $cargo, 'haber' => '0.0000'],
                ['cuenta_id' => $cuentaBancoId, 'debe' => '0.0000', 'haber' => $cargo],
            ];
        } elseif (bccomp($abono, '0.0000', 4) > 0) {
            // Abono en cartola = entrada a banco (DEBE Banco / HABER Ingreso o Contrapartida)
            $lineas = [
                ['cuenta_id' => $cuentaBancoId, 'debe' => $abono, 'haber' => '0.0000'],
                ['cuenta_id' => $cuentaContrapartidaId, 'debe' => '0.0000', 'haber' => $abono],
            ];
        } else {
            throw new RuntimeException('El movimiento de cartola tiene monto cero.');
        }

        $glosa = trim($glosaPersonalizada) !== ''
            ? trim($glosaPersonalizada)
            : 'Ajuste Conciliación Bancaria: ' . $cart['descripcion_banco'];

        $transaccionPropia = !$this->pdo->inTransaction();
        if ($transaccionPropia) {
            $this->pdo->beginTransaction();
        }

        try {
            $asientoId = $this->asientoService->registrarAsiento(
                $empresaId,
                $periodoId,
                (string)$cart['fecha_movimiento'],
                mb_substr($glosa, 0, 255),
                $lineas
            );

            // Recuperar la línea del asiento recién creado que afecta a la cuenta Banco
            $stmtDet = $this->pdo->prepare("
                SELECT id FROM detalle_asientos
                WHERE asiento_id = :asiento_id AND cuenta_id = :cuenta_id
                LIMIT 1
            ");
            $stmtDet->execute([':asiento_id' => $asientoId, ':cuenta_id' => $cuentaBancoId]);
            $detalleId = (int)$stmtDet->fetchColumn();

            $stmtUpd = $this->pdo->prepare("
                UPDATE conciliacion_movimientos_cartola
                SET estado = 'AJUSTADO',
                    detalle_asiento_id = :detalle_id,
                    asiento_ajuste_id = :asiento_id,
                    conciliado_por = :usuario_id,
                    conciliado_en = NOW()
                WHERE id = :id AND empresa_id = :empresa_id
            ");
            $stmtUpd->execute([
                ':detalle_id' => $detalleId > 0 ? $detalleId : null,
                ':asiento_id' => $asientoId,
                ':usuario_id' => $usuarioId,
                ':id'         => $movimientoCartolaId,
                ':empresa_id' => $empresaId,
            ]);

            $this->auditoriaService->registrarEvento(
                $empresaId,
                'UPDATE_CONCILIACION',
                'conciliacion_movimientos_cartola',
                $movimientoCartolaId,
                [
                    'accion'     => 'AJUSTE_BANCARIO',
                    'asiento_id' => $asientoId,
                    'usuario_id' => $usuarioId,
                ]
            );

            if ($transaccionPropia) {
                $this->pdo->commit();
            }

            return $asientoId;
        } catch (Throwable $e) {
            if ($transaccionPropia && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new RuntimeException('Error al contabilizar ajuste bancario: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Desvincula un movimiento conciliado (no ajustado) volviéndolo a PENDIENTE.
     */
    public function desconciliar(int $empresaId, int $movimientoCartolaId, int $usuarioId): void
    {
        $stmt = $this->pdo->prepare("
            SELECT estado FROM conciliacion_movimientos_cartola
            WHERE id = :id AND empresa_id = :empresa_id
            LIMIT 1
        ");
        $stmt->execute([':id' => $movimientoCartolaId, ':empresa_id' => $empresaId]);
        $estado = $stmt->fetchColumn();

        if ($estado === false) {
            throw new RuntimeException('Movimiento de cartola no encontrado.');
        }
        if ($estado === 'AJUSTADO') {
            throw new RuntimeException('Los movimientos con asiento de ajuste generado deben reversarse mediante contra-asiento.');
        }

        $stmtUpd = $this->pdo->prepare("
            UPDATE conciliacion_movimientos_cartola
            SET estado = 'PENDIENTE',
                detalle_asiento_id = NULL,
                conciliado_por = NULL,
                conciliado_en = NULL
            WHERE id = :id AND empresa_id = :empresa_id
        ");
        $stmtUpd->execute([':id' => $movimientoCartolaId, ':empresa_id' => $empresaId]);

        $this->auditoriaService->registrarEvento(
            $empresaId,
            'UPDATE_CONCILIACION',
            'conciliacion_movimientos_cartola',
            $movimientoCartolaId,
            ['accion' => 'DESCONCILIAR', 'usuario_id' => $usuarioId]
        );
    }

    /**
     * Lista los movimientos de cartola importados para la cuenta y período.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listarMovimientosCartola(
        int $empresaId,
        int $periodoId,
        int $cuentaBancoId,
        ?string $estado = null
    ): array {
        $sql = "
            SELECT c.id, c.fecha_movimiento, c.numero_documento, c.descripcion_banco,
                   c.cargo, c.abono, c.estado, c.detalle_asiento_id, c.asiento_ajuste_id,
                   a.numero_asiento, a.glosa AS glosa_asiento
            FROM conciliacion_movimientos_cartola c
            LEFT JOIN detalle_asientos da ON da.id = c.detalle_asiento_id
            LEFT JOIN asientos a ON a.id = da.asiento_id
            WHERE c.empresa_id = :empresa_id
              AND c.periodo_id = :periodo_id
              AND c.cuenta_banco_id = :cuenta_banco_id
        ";
        $params = [
            ':empresa_id'      => $empresaId,
            ':periodo_id'      => $periodoId,
            ':cuenta_banco_id' => $cuentaBancoId,
        ];

        if ($estado !== null) {
            $sql .= " AND c.estado = :estado";
            $params[':estado'] = $estado;
        }

        $sql .= " ORDER BY c.fecha_movimiento ASC, c.id ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Lista las líneas de asientos contabilizados en la cuenta Banco que aún no
     * han sido conciliadas con la cartola en el período.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listarMovimientosLibrosNoConciliados(
        int $empresaId,
        int $periodoId,
        int $cuentaBancoId
    ): array {
        $stmt = $this->pdo->prepare("
            SELECT da.id AS detalle_id, a.id AS asiento_id, a.numero_asiento,
                   a.fecha, a.glosa, da.debe, da.haber
            FROM detalle_asientos da
            INNER JOIN asientos a ON a.id = da.asiento_id
            LEFT JOIN conciliacion_movimientos_cartola c
                ON c.detalle_asiento_id = da.id
               AND c.empresa_id = a.empresa_id
               AND c.estado IN ('CONCILIADO', 'AJUSTADO')
            WHERE a.empresa_id = :empresa_id
              AND a.periodo_id = :periodo_id
              AND a.estado = 'CONTABILIZADO'
              AND da.cuenta_id = :cuenta_banco_id
              AND c.id IS NULL
            ORDER BY a.fecha ASC, a.numero_asiento ASC, da.id ASC
        ");
        $stmt->execute([
            ':empresa_id'      => $empresaId,
            ':periodo_id'      => $periodoId,
            ':cuenta_banco_id' => $cuentaBancoId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Calcula el resumen comparativo entre Saldo Contable (Libros) y Saldo Cartola Bancaria.
     *
     * @return array<string, string|int>
     */
    public function obtenerResumenConciliacion(
        int $empresaId,
        int $periodoId,
        int $cuentaBancoId
    ): array {
        // 1. Saldo contable acumulado hasta el período en Libro Mayor
        $stmtLib = $this->pdo->prepare("
            SELECT COALESCE(SUM(da.debe), 0) AS total_debe,
                   COALESCE(SUM(da.haber), 0) AS total_haber
            FROM detalle_asientos da
            INNER JOIN asientos a ON a.id = da.asiento_id
            WHERE a.empresa_id = :empresa_id
              AND a.periodo_id = :periodo_id
              AND a.estado = 'CONTABILIZADO'
              AND da.cuenta_id = :cuenta_banco_id
        ");
        $stmtLib->execute([
            ':empresa_id'      => $empresaId,
            ':periodo_id'      => $periodoId,
            ':cuenta_banco_id' => $cuentaBancoId,
        ]);
        $rowLib = $stmtLib->fetch(PDO::FETCH_ASSOC) ?: ['total_debe' => '0', 'total_haber' => '0'];
        $saldoLibrosPeriodo = bcsub(
            bcadd((string)$rowLib['total_debe'], '0', 0),
            bcadd((string)$rowLib['total_haber'], '0', 0),
            0
        );

        // 2. Movimiento neto cartola en el período (Abonos - Cargos)
        $stmtCart = $this->pdo->prepare("
            SELECT COALESCE(SUM(abono), 0) AS total_abonos,
                   COALESCE(SUM(cargo), 0) AS total_cargos,
                   SUM(CASE WHEN estado = 'PENDIENTE' THEN 1 ELSE 0 END) AS cant_pendientes,
                   SUM(CASE WHEN estado IN ('CONCILIADO', 'AJUSTADO') THEN 1 ELSE 0 END) AS cant_conciliados
            FROM conciliacion_movimientos_cartola
            WHERE empresa_id = :empresa_id
              AND periodo_id = :periodo_id
              AND cuenta_banco_id = :cuenta_banco_id
        ");
        $stmtCart->execute([
            ':empresa_id'      => $empresaId,
            ':periodo_id'      => $periodoId,
            ':cuenta_banco_id' => $cuentaBancoId,
        ]);
        $rowCart = $stmtCart->fetch(PDO::FETCH_ASSOC) ?: [];
        $saldoCartolaPeriodo = bcsub(
            bcadd((string)($rowCart['total_abonos'] ?? '0'), '0', 0),
            bcadd((string)($rowCart['total_cargos'] ?? '0'), '0', 0),
            0
        );

        $diferencia = bcsub($saldoCartolaPeriodo, $saldoLibrosPeriodo, 0);

        return [
            'saldo_libros_periodo'  => $saldoLibrosPeriodo,
            'saldo_cartola_periodo' => $saldoCartolaPeriodo,
            'diferencia'            => $diferencia,
            'cant_pendientes'       => (int)($rowCart['cant_pendientes'] ?? 0),
            'cant_conciliados'      => (int)($rowCart['cant_conciliados'] ?? 0),
        ];
    }

    private function validarCuentaBancoEmpresa(int $empresaId, int $cuentaBancoId): void
    {
        $stmt = $this->pdo->prepare("
            SELECT id FROM plan_cuentas
            WHERE id = :id AND empresa_id = :empresa_id AND tipo = 'ACTIVO' AND es_imputable = 1 AND activa = 1
            LIMIT 1
        ");
        $stmt->execute([':id' => $cuentaBancoId, ':empresa_id' => $empresaId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('La cuenta bancaria seleccionada no es una cuenta de Activo imputable válida.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function obtenerPeriodo(int $empresaId, int $periodoId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, anio, mes, estado
            FROM periodos_fiscales
            WHERE id = :id AND empresa_id = :empresa_id
            LIMIT 1
        ");
        $stmt->execute([':id' => $periodoId, ':empresa_id' => $empresaId]);
        $per = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$per) {
            throw new RuntimeException('Período fiscal no encontrado.');
        }
        return $per;
    }

    /**
     * @return array<int, string>
     */
    private function leerLineasNormalizadas(string $rutaArchivo): array
    {
        if (!is_file($rutaArchivo) || !is_readable($rutaArchivo)) {
            throw new RuntimeException('No se pudo leer el archivo CSV de cartola.');
        }
        $contenido = file_get_contents($rutaArchivo);
        if ($contenido === false || trim($contenido) === '') {
            throw new RuntimeException('El archivo de cartola está vacío.');
        }
        if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
            $contenido = substr($contenido, 3);
        }
        if (!mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $contenido));
    }

    /**
     * @param array<int, string|null> $headers
     * @return array<string, int>
     */
    private function mapearEncabezadosCartola(array $headers): array
    {
        $mapa = [];
        foreach ($headers as $idx => $h) {
            $norm = mb_strtolower(trim((string)$h));
            $norm = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ñ', '.'], ['a', 'e', 'i', 'o', 'u', 'n', ''], $norm);

            if (in_array($norm, ['fecha', 'fecha movimiento', 'fecha transaccion', 'fecha contable'], true)) {
                $mapa['fecha'] = $idx;
            } elseif (in_array($norm, ['descripcion', 'glosa', 'detalle', 'movimiento'], true)) {
                $mapa['descripcion'] = $idx;
            } elseif (in_array($norm, ['documento', 'n documento', 'nro documento', 'operacion', 'referencia'], true)) {
                $mapa['documento'] = $idx;
            } elseif (in_array($norm, ['cargo', 'cargos', 'giros', 'debito', 'salida'], true)) {
                $mapa['cargo'] = $idx;
            } elseif (in_array($norm, ['abono', 'abonos', 'depositos', 'credito', 'entrada'], true)) {
                $mapa['abono'] = $idx;
            } elseif (in_array($norm, ['monto', 'importe', 'valor'], true)) {
                $mapa['monto'] = $idx;
            }
        }

        if (!isset($mapa['fecha']) || !isset($mapa['descripcion']) || (!isset($mapa['cargo']) && !isset($mapa['abono']) && !isset($mapa['monto']))) {
            throw new RuntimeException('El CSV de cartola debe contener al menos columnas: Fecha, Descripción y Cargo/Abono (o Monto).');
        }

        return $mapa;
    }

    /**
     * @return array{fecha: string, documento: ?string, descripcion: string, cargo: string, abono: string}|null
     */
    private function parsearFilaCartola(array $cols, array $mapa, int $anioPeriodo, int $mesPeriodo): ?array
    {
        $fechaRaw = trim(explode(' ', (string)($cols[$mapa['fecha']] ?? ''))[0]);
        $desc     = trim((string)($cols[$mapa['descripcion']] ?? ''));
        $doc      = isset($mapa['documento']) ? trim((string)($cols[$mapa['documento']] ?? '')) : null;

        if ($fechaRaw === '' || $desc === '') {
            return null;
        }

        $fechaIso = null;
        if (preg_match('/^(\d{2})[\/\-](\d{2})[\/\-](\d{4})$/', $fechaRaw, $m)) {
            if (checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
                $fechaIso = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
            }
        } elseif (preg_match('/^(\d{4})[\/\-](\d{2})[\/\-](\d{2})$/', $fechaRaw, $m)) {
            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                $fechaIso = sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
            }
        }

        if ($fechaIso === null) {
            return null;
        }

        [$anioDoc, $mesDoc] = explode('-', $fechaIso);
        if ((int)$anioDoc !== $anioPeriodo || (int)$mesDoc !== $mesPeriodo) {
            return null;
        }

        $cargo = '0.0000';
        $abono = '0.0000';

        if (isset($mapa['cargo']) || isset($mapa['abono'])) {
            $cargo = $this->parsearMontoCartola((string)($cols[$mapa['cargo'] ?? -1] ?? '0'), true);
            $abono = $this->parsearMontoCartola((string)($cols[$mapa['abono'] ?? -1] ?? '0'), true);
        } elseif (isset($mapa['monto'])) {
            $montoFirmado = $this->parsearMontoCartola((string)($cols[$mapa['monto']] ?? '0'), false);
            if (bccomp($montoFirmado, '0.0000', 4) < 0) {
                $cargo = ltrim($montoFirmado, '-');
            } else {
                $abono = $montoFirmado;
            }
        }

        if (bccomp($cargo, '0.0000', 4) === 0 && bccomp($abono, '0.0000', 4) === 0) {
            return null;
        }

        return [
            'fecha'       => $fechaIso,
            'documento'   => ($doc !== null && $doc !== '') ? mb_substr($doc, 0, 60) : null,
            'descripcion' => mb_substr($desc, 0, 255),
            'cargo'       => $cargo,
            'abono'       => $abono,
        ];
    }

    private function parsearMontoCartola(string $raw, bool $absoluto): string
    {
        $limpio = str_replace(['$', ' ', '.'], '', trim($raw));
        $limpio = str_replace(',', '.', $limpio);
        if ($limpio === '' || $limpio === '-' || !is_numeric($limpio)) {
            return '0.0000';
        }
        $val = bcadd($limpio, '0', 4);
        if ($absoluto && bccomp($val, '0.0000', 4) < 0) {
            $val = ltrim($val, '-');
        }
        return $val;
    }
}