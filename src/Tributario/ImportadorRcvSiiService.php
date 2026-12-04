<?php

declare(strict_types=1);

require_once __DIR__ . '/LibroComprasVentasService.php';

/**
 * Servicio de Importación Masiva del Registro de Compras y Ventas (RCV) CSV del SII Chile.
 *
 * Parsea archivos descargados desde el portal SII (codificación UTF-8/ISO-8859-1,
 * separador ';' o ','), valida cada documento y los centraliza en lote generando
 * sus registros tributarios y asientos contables mediante LibroComprasVentasService.
 */
final class ImportadorRcvSiiService
{
    private const DTE_SOPORTADOS = [33, 34, 39, 41, 46, 56, 61];

    private PDO $pdo;
    private LibroComprasVentasService $rcvService;

    public function __construct(PDO $pdo, LibroComprasVentasService $rcvService)
    {
        $this->pdo        = $pdo;
        $this->rcvService = $rcvService;
    }

    /**
     * Analiza un archivo CSV del RCV SII sin escribir en la base de datos,
     * retornando la vista previa fila por fila con su estado de validación.
     *
     * @param string $rutaArchivo   Ruta temporal o definitiva del CSV
     * @param int    $empresaId     ID de la empresa activa
     * @param string $tipoOperacion 'COMPRA' o 'VENTA'
     * @param int    $anioPeriodo   Año del período fiscal activo
     * @param int    $mesPeriodo    Mes del período fiscal activo (1..12)
     * @return array{
     *   filas: array<int, array<string, mixed>>,
     *   resumen: array{total: int, validas: int, duplicadas: int, errores: int, neto_valido: string, iva_valido: string, total_valido: string}
     * }
     * @throws RuntimeException
     */
    public function previsualizarCsv(
        string $rutaArchivo,
        int $empresaId,
        string $tipoOperacion,
        int $anioPeriodo,
        int $mesPeriodo
    ): array {
        $tipoOp = strtoupper(trim($tipoOperacion));
        if (!in_array($tipoOp, ['COMPRA', 'VENTA'], true)) {
            throw new RuntimeException("Tipo de operación inválido: '{$tipoOperacion}'.");
        }

        $lineasCrudas = $this->leerLineasNormalizadas($rutaArchivo);
        if (count($lineasCrudas) < 2) {
            throw new RuntimeException('El archivo CSV está vacío o no contiene filas de documentos.');
        }

        $separador = $this->detectarSeparador($lineasCrudas[0]);
        $headersRaw = str_getcsv($lineasCrudas[0], $separador);
        $mapaColumnas = $this->mapearEncabezadosSii($headersRaw);

        $filas = [];
        $resumen = [
            'total'        => 0,
            'validas'      => 0,
            'duplicadas'   => 0,
            'errores'      => 0,
            'neto_valido'  => '0',
            'iva_valido'   => '0',
            'total_valido' => '0',
        ];

        $duplicadosEnArchivo = [];

        for ($i = 1, $n = count($lineasCrudas); $i < $n; $i++) {
            $linea = trim($lineasCrudas[$i]);
            if ($linea === '') {
                continue;
            }

            $cols = str_getcsv($linea, $separador);
            if ($this->esFilaTotalesOVacia($cols, $mapaColumnas)) {
                continue;
            }

            $resumen['total']++;
            $filaParsed = $this->parsearFilaDocumento(
                $cols,
                $mapaColumnas,
                $empresaId,
                $tipoOp,
                $anioPeriodo,
                $mesPeriodo,
                $i + 1,
                $duplicadosEnArchivo
            );

            $filas[] = $filaParsed;

            if ($filaParsed['estado_validacion'] === 'VALIDO') {
                $resumen['validas']++;
                $resumen['neto_valido']  = bcadd($resumen['neto_valido'], $filaParsed['monto_neto'], 0);
                $resumen['iva_valido']   = bcadd($resumen['iva_valido'], $filaParsed['monto_iva'], 0);
                $resumen['total_valido'] = bcadd($resumen['total_valido'], $filaParsed['monto_total'], 0);
            } elseif ($filaParsed['estado_validacion'] === 'DUPLICADO') {
                $resumen['duplicadas']++;
            } else {
                $resumen['errores']++;
            }
        }

        if ($resumen['total'] === 0) {
            throw new RuntimeException('No se encontraron documentos válidos para procesar en el CSV.');
        }

        return [
            'filas'   => $filas,
            'resumen' => $resumen,
        ];
    }

    /**
     * Centraliza en bloque todas las filas marcadas como 'VALIDO' dentro de una
     * única transacción ACID.
     *
     * @param int   $empresaId
     * @param int   $periodoId
     * @param array $filasPrevisualizadas Resultado['filas'] de previsualizarCsv()
     * @param array $configCuentas ['cuenta_contraparte_id', 'cuenta_resultado_id', 'cuenta_iva_id', 'cuenta_impuesto_adicional_id', 'prefijo_glosa']
     * @param int   $usuarioId
     * @return array{importados: int, omitidos_duplicados: int, omitidos_error: int}
     * @throws Throwable
     */
    public function importarLoteValidado(
        int $empresaId,
        int $periodoId,
        array $filasPrevisualizadas,
        array $configCuentas,
        int $usuarioId
    ): array {
        $cuentaContraparteId = (int)($configCuentas['cuenta_contraparte_id'] ?? 0);
        $cuentaResultadoId   = (int)($configCuentas['cuenta_resultado_id'] ?? 0);
        $cuentaIvaId         = !empty($configCuentas['cuenta_iva_id']) ? (int)$configCuentas['cuenta_iva_id'] : null;
        $cuentaImpAdicId     = !empty($configCuentas['cuenta_impuesto_adicional_id']) ? (int)$configCuentas['cuenta_impuesto_adicional_id'] : null;
        $prefijoGlosa        = trim((string)($configCuentas['prefijo_glosa'] ?? 'Centralización RCV SII'));

        if ($cuentaContraparteId <= 0 || $cuentaResultadoId <= 0) {
            throw new RuntimeException('Debe seleccionar las cuentas contables de Contraparte y Resultado para importar el lote.');
        }

        $importados = 0;
        $duplicados = 0;
        $errores    = 0;

        $transaccionPropia = !$this->pdo->inTransaction();
        if ($transaccionPropia) {
            $this->pdo->beginTransaction();
        }

        try {
            foreach ($filasPrevisualizadas as $fila) {
                $estado = (string)($fila['estado_validacion'] ?? 'ERROR');

                if ($estado === 'DUPLICADO') {
                    $duplicados++;
                    continue;
                }
                if ($estado !== 'VALIDO') {
                    $errores++;
                    continue;
                }

                $glosa = sprintf(
                    '%s - DTE %d N° %d (%s)',
                    $prefijoGlosa,
                    (int)$fila['tipo_documento_sii'],
                    (int)$fila['folio'],
                    (string)$fila['razon_social_contraparte']
                );

                $datosDte = [
                    'tipo_operacion'               => (string)$fila['tipo_operacion'],
                    'tipo_documento_sii'           => (int)$fila['tipo_documento_sii'],
                    'folio'                        => (int)$fila['folio'],
                    'rut_contraparte'              => (string)$fila['rut_contraparte'],
                    'razon_social_contraparte'     => (string)$fila['razon_social_contraparte'],
                    'fecha_emision'                => (string)$fila['fecha_emision'],
                    'fecha_recepcion_sii'          => $fila['fecha_recepcion_sii'] ?? null,
                    'modo_ingreso'                 => 'DESGLOSADO',
                    'monto_exento'                 => (string)$fila['monto_exento'],
                    'monto_neto'                   => (string)$fila['monto_neto'],
                    'monto_iva'                    => (string)$fila['monto_iva'],
                    'iva_no_recuperable'           => (string)$fila['iva_no_recuperable'],
                    'monto_impuesto_adicional'     => (string)$fila['monto_impuesto_adicional'],
                    'glosa'                        => mb_substr($glosa, 0, 255),
                    'cuenta_contraparte_id'        => $cuentaContraparteId,
                    'cuenta_resultado_id'          => $cuentaResultadoId,
                    'cuenta_iva_id'                => $cuentaIvaId,
                    'cuenta_impuesto_adicional_id' => $cuentaImpAdicId,
                    'usuario_id'                   => $usuarioId,
                ];

                $this->rcvService->registrarDocumento($empresaId, $periodoId, $datosDte);
                $importados++;
            }

            if ($importados === 0) {
                throw new RuntimeException('No había documentos válidos nuevos para importar en el archivo.');
            }

            if ($transaccionPropia) {
                $this->pdo->commit();
            }

            return [
                'importados'          => $importados,
                'omitidos_duplicados' => $duplicados,
                'omitidos_error'      => $errores,
            ];
        } catch (Throwable $e) {
            if ($transaccionPropia && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lee el archivo, elimina BOM UTF-8, convierte ISO-8859-1/Windows-1252 a UTF-8
     * si corresponde, y separa en líneas limpias.
     *
     * @param string $rutaArchivo
     * @return array<int, string>
     */
    private function leerLineasNormalizadas(string $rutaArchivo): array
    {
        if (!is_file($rutaArchivo) || !is_readable($rutaArchivo)) {
            throw new RuntimeException('No se pudo leer el archivo CSV cargado.');
        }

        $contenido = file_get_contents($rutaArchivo);
        if ($contenido === false || trim($contenido) === '') {
            throw new RuntimeException('El archivo CSV está vacío.');
        }

        // Quitar BOM UTF-8 si existe
        if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
            $contenido = substr($contenido, 3);
        }

        // Convertir desde Windows-1252 / ISO-8859-1 si no es UTF-8 válido
        if (!mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }

        $contenido = str_replace(["\r\n", "\r"], "\n", $contenido);
        return explode("\n", $contenido);
    }

    private function detectarSeparador(string $lineaEncabezado): string
    {
        $puntoYComa = substr_count($lineaEncabezado, ';');
        $coma       = substr_count($lineaEncabezado, ',');
        return $puntoYComa >= $coma ? ';' : ',';
    }

    /**
     * Mapea los encabezados estándar del RCV del SII Chile a índices de columna.
     *
     * @param array<int, string|null> $headersRaw
     * @return array<string, int>
     */
    private function mapearEncabezadosSii(array $headersRaw): array
    {
        $mapa = [];

        foreach ($headersRaw as $idx => $col) {
            $norm = $this->normalizarTextoEncabezado((string)$col);

            if ($norm === 'tipo doc' || $norm === 'tipo documento' || $norm === 'tipo dte') {
                $mapa['tipo_doc'] = $idx;
            } elseif ($norm === 'folio') {
                $mapa['folio'] = $idx;
            } elseif (in_array($norm, ['rut proveedor', 'rut cliente', 'rut emisor', 'rut receptor', 'rut contraparte'], true)) {
                $mapa['rut'] = $idx;
            } elseif (in_array($norm, ['razon social', 'nombre o razon social', 'razon social contraparte'], true)) {
                $mapa['razon_social'] = $idx;
            } elseif (in_array($norm, ['fecha docto', 'fecha documento', 'fecha emision'], true)) {
                $mapa['fecha_docto'] = $idx;
            } elseif (in_array($norm, ['fecha recepcion', 'fecha recepcion sii'], true)) {
                $mapa['fecha_recepcion'] = $idx;
            } elseif ($norm === 'monto exento') {
                $mapa['monto_exento'] = $idx;
            } elseif ($norm === 'monto neto') {
                $mapa['monto_neto'] = $idx;
            } elseif (in_array($norm, ['monto iva recuperable', 'monto iva'], true)) {
                $mapa['monto_iva'] = $idx;
            } elseif ($norm === 'monto iva no recuperable') {
                $mapa['iva_no_recuperable'] = $idx;
            } elseif (in_array($norm, ['valor otro impuesto', 'monto impuesto adicional', 'otros impuestos'], true)) {
                $mapa['impuesto_adicional'] = $idx;
            } elseif ($norm === 'monto total') {
                $mapa['monto_total'] = $idx;
            }
        }

        $requeridos = ['tipo_doc', 'folio', 'rut', 'fecha_docto', 'monto_total'];
        $faltantes = array_diff($requeridos, array_keys($mapa));

        if (!empty($faltantes)) {
            throw new RuntimeException(
                'El archivo CSV no tiene la estructura estándar del RCV del SII. Columnas faltantes: ' . implode(', ', $faltantes)
            );
        }

        return $mapa;
    }

    private function normalizarTextoEncabezado(string $texto): string
    {
        $limpio = mb_strtolower(trim($texto));
        $limpio = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ñ', '.'],
            ['a', 'e', 'i', 'o', 'u', 'n', ''],
            $limpio
        );
        return (string)preg_replace('/\s+/', ' ', $limpio);
    }

    private function esFilaTotalesOVacia(array $cols, array $mapa): bool
    {
        $tipoDoc = trim((string)($cols[$mapa['tipo_doc']] ?? ''));
        $rut     = trim((string)($cols[$mapa['rut']] ?? ''));
        $folio   = trim((string)($cols[$mapa['folio']] ?? ''));

        if ($tipoDoc === '' && $rut === '' && $folio === '') {
            return true;
        }

        // El SII suele agregar una fila resumen al final con "Total" o sin RUT/Folio
        if ($rut === '' && $folio === '') {
            return true;
        }

        return false;
    }

    /**
     * @param array<int, string|null> $cols
     * @param array<string, int>      $mapa
     * @param array<string, bool>     $duplicadosEnArchivo
     * @return array<string, mixed>
     */
    private function parsearFilaDocumento(
        array $cols,
        array $mapa,
        int $empresaId,
        string $tipoOperacion,
        int $anioPeriodo,
        int $mesPeriodo,
        int $numeroLinea,
        array &$duplicadosEnArchivo
    ): array {
        $tipoDocRaw   = trim((string)($cols[$mapa['tipo_doc']] ?? ''));
        $folioRaw     = trim((string)($cols[$mapa['folio']] ?? ''));
        $rutRaw       = trim((string)($cols[$mapa['rut']] ?? ''));
        $razonRaw     = isset($mapa['razon_social']) ? trim((string)($cols[$mapa['razon_social']] ?? '')) : '';
        $fechaRaw     = trim((string)($cols[$mapa['fecha_docto']] ?? ''));
        $fechaRecRaw  = isset($mapa['fecha_recepcion']) ? trim((string)($cols[$mapa['fecha_recepcion']] ?? '')) : '';

        $montoExento = $this->parsearMontoSii((string)($cols[$mapa['monto_exento'] ?? -1] ?? '0'));
        $montoNeto   = $this->parsearMontoSii((string)($cols[$mapa['monto_neto'] ?? -1] ?? '0'));
        $montoIva    = $this->parsearMontoSii((string)($cols[$mapa['monto_iva'] ?? -1] ?? '0'));
        $ivaNoRecup  = $this->parsearMontoSii((string)($cols[$mapa['iva_no_recuperable'] ?? -1] ?? '0'));
        $impAdic     = $this->parsearMontoSii((string)($cols[$mapa['impuesto_adicional'] ?? -1] ?? '0'));
        $montoTotal  = $this->parsearMontoSii((string)($cols[$mapa['monto_total']] ?? '0'));

        $tipoDte = (int)preg_replace('/[^0-9]/', '', $tipoDocRaw);
        $folio   = (int)preg_replace('/[^0-9]/', '', $folioRaw);

        $fila = [
            'linea'                    => $numeroLinea,
            'tipo_operacion'           => $tipoOperacion,
            'tipo_documento_sii'       => $tipoDte,
            'folio'                    => $folio,
            'rut_contraparte'          => $rutRaw,
            'razon_social_contraparte' => $razonRaw !== '' ? mb_substr($razonRaw, 0, 200) : 'SIN RAZÓN SOCIAL SII',
            'fecha_emision'            => $fechaRaw,
            'fecha_recepcion_sii'      => null,
            'monto_exento'             => $montoExento,
            'monto_neto'               => $montoNeto,
            'monto_iva'                => $montoIva,
            'iva_no_recuperable'       => $ivaNoRecup,
            'monto_impuesto_adicional' => $impAdic,
            'monto_total'              => $montoTotal,
            'estado_validacion'        => 'VALIDO',
            'mensaje_validacion'       => 'Listo para importar',
        ];

        if (!in_array($tipoDte, self::DTE_SOPORTADOS, true)) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = "Tipo DTE {$tipoDte} no soportado.";
            return $fila;
        }

        if ($folio <= 0) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = 'Folio inválido.';
            return $fila;
        }

        $rutNormalizado = $this->normalizarYValidarRut($rutRaw);
        if ($rutNormalizado === null) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = "RUT inválido ({$rutRaw}).";
            return $fila;
        }
        $fila['rut_contraparte'] = $rutNormalizado;

        $fechaIso = $this->normalizarFechaSii($fechaRaw);
        if ($fechaIso === null) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = "Fecha inválida ({$fechaRaw}).";
            return $fila;
        }
        $fila['fecha_emision'] = $fechaIso;

        if ($fechaRecRaw !== '') {
            $fechaRecIso = $this->normalizarFechaSii($fechaRecRaw);
            if ($fechaRecIso !== null) {
                $fila['fecha_recepcion_sii'] = $fechaRecIso;
            }
        }

        // Validar que el documento pertenezca al período activo
        [$anioDoc, $mesDoc] = explode('-', $fechaIso);
        if ((int)$anioDoc !== $anioPeriodo || (int)$mesDoc !== $mesPeriodo) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = "Fecha ({$fechaIso}) fuera del período activo ({$mesPeriodo}/{$anioPeriodo}).";
            return $fila;
        }

        // Si el CSV solo trae Monto Total (sin columna Neto) en un DTE afecto, desglosar
        if (!in_array($tipoDte, [34, 41], true) && bccomp($montoNeto, '0', 0) === 0 && bccomp($montoExento, '0', 0) === 0 && bccomp($montoTotal, '0', 0) > 0) {
            $desglose = CalculadoraImpuestosService::desglosarBruto($montoTotal);
            $fila['monto_neto'] = $desglose['neto'];
            $fila['monto_iva']  = $desglose['iva'];
        }

        // Ajustar diferencia de redondeo de $1 peso si neto + exento + iva + no_recup + imp_adic != total
        $sumaComponentes = bcadd($fila['monto_exento'], $fila['monto_neto'], 0);
        $sumaComponentes = bcadd($sumaComponentes, $fila['monto_iva'], 0);
        $sumaComponentes = bcadd($sumaComponentes, $fila['iva_no_recuperable'], 0);
        $sumaComponentes = bcadd($sumaComponentes, $fila['monto_impuesto_adicional'], 0);

        $diff = bcsub($fila['monto_total'], $sumaComponentes, 0);
        if (bccomp($diff, '0', 0) !== 0) {
            if (abs((int)$diff) <= 5 && bccomp($fila['monto_neto'], '0', 0) > 0) {
                $fila['monto_neto'] = bcadd($fila['monto_neto'], $diff, 0);
            } else {
                $fila['estado_validacion']  = 'ERROR';
                $fila['mensaje_validacion'] = "Descuadre entre componentes (\${$sumaComponentes}) y Total (\${$fila['monto_total']}).";
                return $fila;
            }
        }

        if (bccomp($fila['monto_total'], '0', 0) <= 0) {
            $fila['estado_validacion']  = 'ERROR';
            $fila['mensaje_validacion'] = 'Monto total debe ser mayor a cero.';
            return $fila;
        }

        // Verificar duplicado dentro del mismo CSV
        $llave = "{$tipoOperacion}|{$tipoDte}|{$rutNormalizado}|{$folio}";
        if (isset($duplicadosEnArchivo[$llave])) {
            $fila['estado_validacion']  = 'DUPLICADO';
            $fila['mensaje_validacion'] = 'Repetido dentro del mismo CSV.';
            return $fila;
        }
        $duplicadosEnArchivo[$llave] = true;

        // Verificar duplicado en base de datos
        if ($this->existeEnBaseDatos($empresaId, $tipoOperacion, $tipoDte, $rutNormalizado, $folio)) {
            $fila['estado_validacion']  = 'DUPLICADO';
            $fila['mensaje_validacion'] = 'Ya registrado en el RCV de la empresa.';
            return $fila;
        }

        return $fila;
    }

    private function parsearMontoSii(string $raw): string
    {
        $limpio = trim($raw);
        if ($limpio === '' || $limpio === '-') {
            return '0';
        }
        // El SII exporta enteros con puntos de miles o sin separador; quitar puntos y espacios
        $limpio = str_replace(['$', ' ', '.'], '', $limpio);
        $limpio = str_replace(',', '.', $limpio);

        if (!is_numeric($limpio)) {
            return '0';
        }

        // En Notas de Crédito algunos exportadores ponen signo negativo; el sistema almacena positivo
        if (bccomp($limpio, '0', 0) < 0) {
            $limpio = ltrim($limpio, '-');
        }

        return bcadd($limpio, '0', 0);
    }

    private function normalizarFechaSii(string $fechaRaw): ?string
    {
        $f = trim(explode(' ', $fechaRaw)[0]);
        if ($f === '') {
            return null;
        }

        // Formato DD/MM/YYYY o DD-MM-YYYY
        if (preg_match('/^(\d{2})[\/\-](\d{2})[\/\-](\d{4})$/', $f, $m)) {
            $dia  = (int)$m[1];
            $mes  = (int)$m[2];
            $anio = (int)$m[3];
            return checkdate($mes, $dia, $anio) ? sprintf('%04d-%02d-%02d', $anio, $mes, $dia) : null;
        }

        // Formato YYYY-MM-DD
        if (preg_match('/^(\d{4})[\/\-](\d{2})[\/\-](\d{2})$/', $f, $m)) {
            $anio = (int)$m[1];
            $mes  = (int)$m[2];
            $dia  = (int)$m[3];
            return checkdate($mes, $dia, $anio) ? sprintf('%04d-%02d-%02d', $anio, $mes, $dia) : null;
        }

        return null;
    }

    private function normalizarYValidarRut(string $rut): ?string
    {
        $rutLimpio = preg_replace('/[^0-9kK]/', '', trim($rut));
        if (strlen($rutLimpio) < 7 || strlen($rutLimpio) > 9) {
            return null;
        }

        $cuerpo = substr($rutLimpio, 0, -1);
        $dv     = strtoupper(substr($rutLimpio, -1));

        if (!ctype_digit($cuerpo) || (int)$cuerpo <= 0) {
            return null;
        }

        $suma = 0;
        $mult = 2;
        for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
            $suma += (int)$cuerpo[$i] * $mult;
            $mult = ($mult === 7) ? 2 : $mult + 1;
        }

        $resto = $suma % 11;
        $esperado = 11 - $resto;
        $dvCalc = match ($esperado) {
            11      => '0',
            10      => 'K',
            default => (string)$esperado,
        };

        return ($dv === $dvCalc) ? ($cuerpo . '-' . $dv) : null;
    }

    private function existeEnBaseDatos(
        int $empresaId,
        string $tipoOperacion,
        int $tipoDte,
        string $rutContraparte,
        int $folio
    ): bool {
        $stmt = $this->pdo->prepare("
            SELECT 1
            FROM libro_compras_ventas
            WHERE empresa_id = :empresa_id
                AND tipo_operacion = :tipo_operacion
                AND tipo_documento_sii = :tipo_documento_sii
                AND rut_contraparte = :rut_contraparte
                AND folio = :folio
            LIMIT 1
        ");
        $stmt->execute([
            ':empresa_id'         => $empresaId,
            ':tipo_operacion'     => $tipoOperacion,
            ':tipo_documento_sii' => $tipoDte,
            ':rut_contraparte'    => $rutContraparte,
            ':folio'              => $folio,
        ]);

        return (bool)$stmt->fetchColumn();
    }
}