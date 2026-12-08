<?php

declare(strict_types=1);

require_once __DIR__ . '/CalculadoraHonorariosService.php';

class LibroHonorariosService
{
    private PDO $pdo;
    private AsientoService $asientoService;

    public function __construct(PDO $pdo, AsientoService $asientoService)
    {
        $this->pdo = $pdo;
        $this->asientoService = $asientoService;
    }

    /**
     * Registra una Boleta de Honorarios Electrónica (BHE), despacha su asiento contable
     * inmutable y registra la auditoría correspondiente dentro de un bloque ACID.
     *
     * @param int   $empresaId ID de la empresa (Multi-tenancy)
     * @param int   $periodoId ID del período fiscal activo
     * @param array $datos
     * @return array{boleta_id: int, asiento_id: int, desglose: array<string, string>}
     * @throws Exception
     */
    public function registrarBoleta(int $empresaId, int $periodoId, array $datos): array
    {
        $this->validarEntrada($datos);

        $rutProfesional = $this->sanitizarYValidarRut((string)$datos['rut_profesional']);
        $numeroBoleta   = (int)$datos['numero_boleta'];
        $modoCalculo    = strtoupper(trim((string)$datos['modo_calculo']));
        $montoIngresado = trim((string)$datos['monto_ingresado']);

        if ($this->existeBoletaDuplicada($empresaId, $rutProfesional, $numeroBoleta)) {
            throw new Exception("La Boleta de Honorarios N° {$numeroBoleta} para el RUT {$rutProfesional} ya existe vigente en esta empresa.");
        }

        if ($modoCalculo === 'BRUTO') {
            $desglose = CalculadoraHonorariosService::calcularDesdeBruto($montoIngresado);
        } elseif ($modoCalculo === 'LIQUIDO') {
            $desglose = CalculadoraHonorariosService::calcularDesdeLiquido($montoIngresado);
        } else {
            throw new Exception("El modo de cálculo debe ser 'BRUTO' o 'LIQUIDO'.");
        }

        $brutoDecim     = bcadd($desglose['bruto'], '0', 4);
        $retencionDecim = bcadd($desglose['retencion'], '0', 4);
        $liquidoDecim   = bcadd($desglose['liquido'], '0', 4);

        $this->pdo->beginTransaction();

        try {
            $sqlBoleta = "INSERT INTO libro_honorarios (
                            empresa_id, periodo_id, numero_boleta, rut_profesional, razon_social,
                            fecha_emision, monto_bruto, monto_retencion, monto_liquido,
                            tasa_retencion, modo_calculo, glosa, estado, creado_por, creado_en
                        ) VALUES (
                            :empresa_id, :periodo_id, :numero_boleta, :rut_profesional, :razon_social,
                            :fecha_emision, :monto_bruto, :monto_retencion, :monto_liquido,
                            '0.1525', :modo_calculo, :glosa, 'VIGENTE', :creado_por, NOW()
                        )";
            $stmtBoleta = $this->pdo->prepare($sqlBoleta);
            $stmtBoleta->execute([
                ':empresa_id'      => $empresaId,
                ':periodo_id'      => $periodoId,
                ':numero_boleta'   => $numeroBoleta,
                ':rut_profesional' => $rutProfesional,
                ':razon_social'    => trim((string)$datos['razon_social']),
                ':fecha_emision'   => $datos['fecha_emision'],
                ':monto_bruto'     => $brutoDecim,
                ':monto_retencion' => $retencionDecim,
                ':monto_liquido'   => $liquidoDecim,
                ':modo_calculo'    => $modoCalculo,
                ':glosa'           => trim((string)$datos['glosa']),
                ':creado_por'      => (int)$datos['usuario_id'],
            ]);

            $boletaId = (int)$this->pdo->lastInsertId();

            $lineasAsiento = [
                [
                    'cuenta_id' => (int)$datos['cuenta_gasto_id'],
                    'debe'      => $brutoDecim,
                    'haber'     => '0.0000',
                ],
                [
                    'cuenta_id' => (int)$datos['cuenta_retencion_id'],
                    'debe'      => '0.0000',
                    'haber'     => $retencionDecim,
                ],
                [
                    'cuenta_id' => (int)$datos['cuenta_por_pagar_id'],
                    'debe'      => '0.0000',
                    'haber'     => $liquidoDecim,
                ],
            ];

            $glosaAsiento = "BHE N° {$numeroBoleta} - " . trim((string)$datos['razon_social']);

            $asientoId = $this->asientoService->registrarAsiento(
                $empresaId,
                $periodoId,
                (string)$datos['fecha_emision'],
                $glosaAsiento,
                $lineasAsiento
            );

            $stmtUpdate = $this->pdo->prepare("UPDATE libro_honorarios SET asiento_id = :asiento_id WHERE id = :id");
            $stmtUpdate->execute([
                ':asiento_id' => $asientoId,
                ':id'         => $boletaId,
            ]);

            $stmtAuditoria = $this->pdo->prepare("
                INSERT INTO bitacora_auditoria (
                    empresa_id, accion, tabla_afectada, registro_id, detalles, ip_origen
                ) VALUES (
                    :empresa_id, 'INSERT', 'libro_honorarios', :registro_id, :detalles, :ip
                )
            ");
            $stmtAuditoria->execute([
                ':empresa_id'  => $empresaId,
                ':registro_id' => $boletaId,
                ':detalles'    => json_encode([
                    'numero_boleta'   => $numeroBoleta,
                    'rut_profesional' => $rutProfesional,
                    'monto_bruto'     => $desglose['bruto'],
                    'asiento_id'      => $asientoId,
                ], JSON_UNESCAPED_UNICODE),
                ':ip'          => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);

            $this->pdo->commit();

            return [
                'boleta_id'  => $boletaId,
                'asiento_id' => $asientoId,
                'desglose'   => $desglose,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new Exception("Error al procesar la Boleta de Honorarios: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Genera el consolidado anual de la Declaración Jurada 1879 (SII Chile)
     * agrupado por RUT de prestador de servicios profesionales (Art. 42 N° 2 LIR).
     *
     * @param int                $empresaId
     * @param int                $anioComercial      Año comercial de emisión/pago (ej: 2026)
     * @param array<int, string> $factoresIpcMensual Mapa opcional [mes (1..12) => factor_correccion] (default '1.000')
     * @return array{
     *     anio_comercial: int,
     *     anio_tributario: int,
     *     prestadores: array<int, array<string, mixed>>,
     *     totales: array{
     *         cantidad_prestadores: int,
     *         cantidad_boletas: int,
     *         bruto_historico: string,
     *         bruto_actualizado: string,
     *         retencion_historica: string,
     *         retencion_actualizada: string,
     *         liquido_pagado: string
     *     }
     * }
     */
    public function obtenerConsolidadoDj1879(
        int $empresaId,
        int $anioComercial,
        array $factoresIpcMensual = []
    ): array {
        if ($empresaId <= 0 || $anioComercial < 2000 || $anioComercial > 2100) {
            throw new InvalidArgumentException('Parámetros de empresa o año comercial inválidos para DJ 1879.');
        }

        if (empty($factoresIpcMensual)) {
            $porcentajes = $this->obtenerPorcentajesCorreccionMonetaria($anioComercial);
            for ($m = 1; $m <= 12; $m++) {
                $pct = (string)($porcentajes[$m] ?? '0.00');
                if (bccomp($pct, '0', 4) < 0) {
                    $pct = '0.00';
                }
                $factoresIpcMensual[$m] = bcadd('1', bcdiv($pct, '100', 6), 6);
            }
        }

        $sql = "SELECT rut_profesional,
                       MAX(razon_social) AS razon_social,
                       MONTH(fecha_emision) AS mes,
                       COUNT(*) AS cantidad_boletas,
                       COALESCE(SUM(monto_bruto), 0) AS sum_bruto,
                       COALESCE(SUM(monto_retencion), 0) AS sum_retencion,
                       COALESCE(SUM(monto_liquido), 0) AS sum_liquido
                FROM libro_honorarios
                WHERE empresa_id = :empresa_id
                  AND estado = 'VIGENTE'
                  AND YEAR(fecha_emision) = :anio
                GROUP BY rut_profesional, MONTH(fecha_emision)
                ORDER BY rut_profesional ASC, mes ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':empresa_id' => $empresaId,
            ':anio'       => $anioComercial,
        ]);

        $prestadoresMap = [];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rut = (string)$row['rut_profesional'];
            $mes = (int)$row['mes'];

            $factorRaw = $factoresIpcMensual[$mes] ?? '1.000';
            $factor    = (is_numeric($factorRaw) && bccomp((string)$factorRaw, '0', 4) > 0)
                ? bcadd((string)$factorRaw, '0', 4)
                : '1.0000';

            $brutoHistDec = bcadd((string)$row['sum_bruto'], '0', 4);
            $retHistDec   = bcadd((string)$row['sum_retencion'], '0', 4);
            $liqDec       = bcadd((string)$row['sum_liquido'], '0', 4);

            $brutoActDec = bcmul($brutoHistDec, $factor, 4);
            $retActDec   = bcmul($retHistDec, $factor, 4);

            if (!isset($prestadoresMap[$rut])) {
                $prestadoresMap[$rut] = [
                    'rut_profesional'       => $rut,
                    'razon_social'          => (string)$row['razon_social'],
                    'cantidad_boletas'      => 0,
                    'bruto_historico_dec'   => '0.0000',
                    'bruto_actualizado_dec' => '0.0000',
                    'retencion_hist_dec'    => '0.0000',
                    'retencion_act_dec'     => '0.0000',
                    'liquido_pagado_dec'    => '0.0000',
                    'meses_activos'         => [],
                ];
            }

            $prestadoresMap[$rut]['razon_social']          = (string)$row['razon_social'];
            $prestadoresMap[$rut]['cantidad_boletas']     += (int)$row['cantidad_boletas'];
            $prestadoresMap[$rut]['bruto_historico_dec']   = bcadd($prestadoresMap[$rut]['bruto_historico_dec'], $brutoHistDec, 4);
            $prestadoresMap[$rut]['bruto_actualizado_dec'] = bcadd($prestadoresMap[$rut]['bruto_actualizado_dec'], $brutoActDec, 4);
            $prestadoresMap[$rut]['retencion_hist_dec']    = bcadd($prestadoresMap[$rut]['retencion_hist_dec'], $retHistDec, 4);
            $prestadoresMap[$rut]['retencion_act_dec']     = bcadd($prestadoresMap[$rut]['retencion_act_dec'], $retActDec, 4);
            $prestadoresMap[$rut]['liquido_pagado_dec']    = bcadd($prestadoresMap[$rut]['liquido_pagado_dec'], $liqDec, 4);
            $prestadoresMap[$rut]['meses_activos'][]       = $mes;
        }

        $prestadores = [];
        $totBoletas  = 0;
        $totBrutoH   = '0';
        $totBrutoA   = '0';
        $totRetH     = '0';
        $totRetA     = '0';
        $totLiquido  = '0';

        foreach ($prestadoresMap as $p) {
            $brutoH = $this->bcround($p['bruto_historico_dec'], 0);
            $brutoA = $this->bcround($p['bruto_actualizado_dec'], 0);
            $retH   = $this->bcround($p['retencion_hist_dec'], 0);
            $retA   = $this->bcround($p['retencion_act_dec'], 0);
            $liq    = $this->bcround($p['liquido_pagado_dec'], 0);

            $totBoletas += $p['cantidad_boletas'];
            $totBrutoH   = bcadd($totBrutoH, $brutoH, 0);
            $totBrutoA   = bcadd($totBrutoA, $brutoA, 0);
            $totRetH     = bcadd($totRetH, $retH, 0);
            $totRetA     = bcadd($totRetA, $retA, 0);
            $totLiquido  = bcadd($totLiquido, $liq, 0);

            $factorEfectivo = bccomp($p['bruto_historico_dec'], '0', 4) > 0
                ? bcdiv($p['bruto_actualizado_dec'], $p['bruto_historico_dec'], 4)
                : '1.0000';
            $tasaPorcentaje = bcmul(bcsub($factorEfectivo, '1', 4), '100', 2);

            $prestadores[] = [
                'rut_profesional'       => $p['rut_profesional'],
                'razon_social'          => $p['razon_social'],
                'cantidad_boletas'      => $p['cantidad_boletas'],
                'bruto_historico'       => $brutoH,
                'bruto_actualizado'     => $brutoA,
                'retencion_historica'   => $retH,
                'retencion_actualizada' => $retA,
                'liquido_pagado'        => $liq,
                'factor_ipc'            => $factorEfectivo,
                'tasa_ipc_porcentaje'   => $tasaPorcentaje,
                'meses_activos'         => array_values(array_unique($p['meses_activos'])),
            ];
        }

        return [
            'anio_comercial'  => $anioComercial,
            'anio_tributario' => $anioComercial + 1,
            'prestadores'     => $prestadores,
            'totales'         => [
                'cantidad_prestadores'  => count($prestadores),
                'cantidad_boletas'      => $totBoletas,
                'bruto_historico'       => $totBrutoH,
                'bruto_actualizado'     => $totBrutoA,
                'retencion_historica'   => $totRetH,
                'retencion_actualizada' => $totRetA,
                'liquido_pagado'        => $totLiquido,
            ],
        ];
    }

    private function existeBoletaDuplicada(int $empresaId, string $rut, int $numero): bool
    {
        $sql = "SELECT COUNT(*) FROM libro_honorarios
                WHERE empresa_id = :empresa_id
                  AND rut_profesional = :rut
                  AND numero_boleta = :numero
                  AND estado = 'VIGENTE'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':empresa_id' => $empresaId,
            ':rut'        => $rut,
            ':numero'     => $numero,
        ]);
        return ((int)$stmt->fetchColumn()) > 0;
    }

    private function validarEntrada(array $datos): void
    {
        $requeridos = [
            'numero_boleta', 'rut_profesional', 'razon_social', 'fecha_emision',
            'modo_calculo', 'monto_ingresado', 'glosa',
            'cuenta_gasto_id', 'cuenta_retencion_id', 'cuenta_por_pagar_id', 'usuario_id',
        ];

        foreach ($requeridos as $campo) {
            if (!isset($datos[$campo]) || trim((string)$datos[$campo]) === '') {
                throw new Exception("El parámetro '{$campo}' es obligatorio para el registro de la BHE.");
            }
        }
    }

    private function sanitizarYValidarRut(string $rut): string
    {
        $rutLimpio = preg_replace('/[^0-9kK]/', '', trim($rut));

        if (strlen($rutLimpio) < 7) {
            throw new Exception("El RUT ingresado ('{$rut}') no es válido.");
        }

        $cuerpo = substr($rutLimpio, 0, -1);
        $dv     = strtoupper(substr($rutLimpio, -1));

        if (!ctype_digit($cuerpo)) {
            throw new Exception("El cuerpo del RUT '{$rut}' contiene caracteres no numéricos no válidos.");
        }

        $suma = 0;
        $multiplicador = 2;

        for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
            $suma += (int)$cuerpo[$i] * $multiplicador;
            $multiplicador = ($multiplicador === 7) ? 2 : $multiplicador + 1;
        }

        $resto = $suma % 11;
        $dvEsperado = 11 - $resto;

        if ($dvEsperado === 11) {
            $dvCalculado = '0';
        } elseif ($dvEsperado === 10) {
            $dvCalculado = 'K';
        } else {
            $dvCalculado = (string)$dvEsperado;
        }

        if ($dv !== $dvCalculado) {
            throw new Exception("El RUT '{$rut}' es inválido según el algoritmo Módulo 11 del SII.");
        }

        return $cuerpo . '-' . $dv;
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

    /**
     * Obtiene los porcentajes oficiales de Corrección Monetaria SII para un año comercial.
     * Índice 0 = Capital Inicial, 1..12 = Enero..Diciembre.
     *
     * @return array<int, string>
     */
    public function obtenerPorcentajesCorreccionMonetaria(int $anio): array
    {
        $resultado = [];
        for ($m = 0; $m <= 12; $m++) {
            $resultado[$m] = '0.00';
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT mes, porcentaje FROM correccion_monetaria_anual WHERE anio = :anio ORDER BY mes ASC"
            );
            $stmt->execute([':anio' => $anio]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $mes = (int)$row['mes'];
                if ($mes >= 0 && $mes <= 12) {
                    $pct = bcadd((string)$row['porcentaje'], '0', 2);
                    $resultado[$mes] = bccomp($pct, '0', 2) < 0 ? '0.00' : $pct;
                }
            }
        } catch (Throwable $e) {
            // Fallback seguro a 0.00% si la tabla aún no existe
        }

        return $resultado;
    }

    /**
     * Guarda o actualiza los porcentajes de Corrección Monetaria SII del año.
     * Aplica la regla legal SII: porcentajes negativos se igualan automáticamente a 0,00%.
     *
     * @param array<int|string, mixed> $porcentajesPorMes
     */
    public function guardarPorcentajesCorreccionMonetaria(int $anio, array $porcentajesPorMes): void
    {
        if ($anio < 2000 || $anio > 2100) {
            throw new InvalidArgumentException('Año comercial inválido para Corrección Monetaria.');
        }

        $sql = "INSERT INTO correccion_monetaria_anual (anio, mes, porcentaje)
                VALUES (:anio, :mes, :porcentaje)
                ON DUPLICATE KEY UPDATE porcentaje = VALUES(porcentaje)";
        $stmt = $this->pdo->prepare($sql);

        for ($m = 0; $m <= 12; $m++) {
            $raw = str_replace(',', '.', trim((string)($porcentajesPorMes[$m] ?? '0')));
            if (!is_numeric($raw)) {
                $raw = '0';
            }
            $pct = bcadd($raw, '0', 2);
            if (bccomp($pct, '0', 2) < 0) {
                $pct = '0.00';
            }

            $stmt->execute([
                ':anio'       => $anio,
                ':mes'        => $m,
                ':porcentaje' => $pct,
            ]);
        }
    }
}
