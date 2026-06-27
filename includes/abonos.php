<?php
/**
 * abonos.php - Motor de abonos parciales para soportes.
 *
 * Permite registrar pagos parciales (cuando el cliente paga menos del valor
 * total de la factura) sin tocar el VALOR original de Libra.
 *
 * - Los abonos se guardan en la tabla `abonos` de wwwastra_pagos.
 * - Cuando el saldo llega a $0, se llama a cartera_aplicar() para descargar
 *   la factura de Libra (mover por_cobrar -> pagada).
 * - Cada abono deja una nota en OBSERVACION_1 de Libra para trazabilidad.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/cartera.php';

/**
 * Calcula el saldo restante de una factura.
 *
 * Saldo = VALOR original de Libra - SUM(valor_abonado de abonos previos)
 *
 * @return array ['valor_original' => int, 'total_abonado' => int, 'saldo' => int, 'num_abonos' => int]
 *               o null si la factura no existe en Libra.
 */
function abono_saldo_factura(string $tipo, int $facturaId): ?array
{
    $tablas = cartera_tablas();
    if (!isset($tablas[$tipo])) { return null; }
    $t = $tablas[$tipo];

    // Traer VALOR original de Libra
    $pdo = cartera_db();
    if (!$pdo) { return null; }
    try {
        $st = $pdo->prepare("SELECT `{$t['col_valor']}` AS valor FROM `{$t['por_cobrar']}` WHERE id = :id LIMIT 1");
        $st->execute([':id' => $facturaId]);
        $fila = $st->fetch();
    } catch (PDOException $e) {
        error_log('abono_saldo_factura libra: ' . $e->getMessage());
        return null;
    }
    if (!$fila) { return null; }
    $valorOrig = (int) $fila['valor'];

    // Sumar abonos previos en NUESTRA BD
    try {
        $st = db()->prepare('SELECT COALESCE(SUM(valor_abonado), 0) AS total, COUNT(*) AS n
                             FROM abonos
                             WHERE factura_tabla = :ft AND factura_id = :fi');
        $st->execute([':ft' => $t['por_cobrar'], ':fi' => $facturaId]);
        $row = $st->fetch();
    } catch (PDOException $e) {
        error_log('abono_saldo_factura abonos: ' . $e->getMessage());
        return null;
    }

    $totalAbonado = (int) ($row['total'] ?? 0);
    $numAbonos    = (int) ($row['n'] ?? 0);
    $saldo        = $valorOrig - $totalAbonado;

    return [
        'valor_original' => $valorOrig,
        'total_abonado'  => $totalAbonado,
        'saldo'          => max(0, $saldo),
        'num_abonos'     => $numAbonos,
    ];
}

/**
 * Lista los abonos previos de una factura, ordenados por fecha.
 * Para mostrar el historial en la pantalla del soporte.
 */
function abono_lista_factura(string $tipo, int $facturaId): array
{
    $tablas = cartera_tablas();
    if (!isset($tablas[$tipo])) { return []; }
    $t = $tablas[$tipo];

    try {
        $st = db()->prepare('SELECT id, soporte_id, valor_abonado, saldo_anterior, saldo_restante,
                                    cerro_factura, fecha_abono, aplicado_por, created_at
                             FROM abonos
                             WHERE factura_tabla = :ft AND factura_id = :fi
                             ORDER BY created_at ASC');
        $st->execute([':ft' => $t['por_cobrar'], ':fi' => $facturaId]);
        return $st->fetchAll();
    } catch (PDOException $e) {
        error_log('abono_lista_factura: ' . $e->getMessage());
        return [];
    }
}

/**
 * Aplica un abono parcial al soporte indicado contra la factura indicada.
 *
 * Flujo:
 *  1. Valida que valor_abonado <= saldo restante (no se puede abonar de mas)
 *  2. INSERT en tabla abonos
 *  3. UPDATE OBSERVACION_1 en Libra con nota del abono
 *  4. Si saldo_restante == 0 -> llama a cartera_aplicar() para descargar la factura
 *  5. Devuelve resultado con estado completo
 *
 * @return array ['ok' => bool, 'mensaje' => string, 'saldo_restante' => int, 'cerro' => bool, 'abono_id' => int]
 */
function abono_aplicar(array $soporte, string $tipo, int $facturaId, int $valorAbonado, string $usuario): array
{
    $tablas = cartera_tablas();
    if (!isset($tablas[$tipo])) {
        return ['ok' => false, 'mensaje' => 'Tipo de cartera no valido.'];
    }
    $t = $tablas[$tipo];

    if ($valorAbonado <= 0) {
        return ['ok' => false, 'mensaje' => 'El valor a abonar debe ser mayor a cero.'];
    }

    // 1) Calcular saldo actual
    $saldoInfo = abono_saldo_factura($tipo, $facturaId);
    if ($saldoInfo === null) {
        return ['ok' => false, 'mensaje' => 'No se pudo leer la factura en Libra.'];
    }
    $saldoAnterior = $saldoInfo['saldo'];

    if ($saldoAnterior <= 0) {
        return ['ok' => false, 'mensaje' => 'Esta factura ya esta saldada.'];
    }

    if ($valorAbonado > $saldoAnterior) {
        return ['ok' => false, 'mensaje' => "El valor abonado (\$$valorAbonado) supera el saldo restante (\$$saldoAnterior)."];
    }

    $saldoRestante = $saldoAnterior - $valorAbonado;
    $cerroFactura  = ($saldoRestante === 0);

    // 2) Traer datos snapshot de la factura en Libra
    $pdoLibra = cartera_db();
    if (!$pdoLibra) {
        return ['ok' => false, 'mensaje' => 'No hay conexion con Libra.'];
    }
    try {
        $colNit    = $t['col_nit'];
        $colNombre = $t['col_nombre'];
        $colFact   = $t['col_fact'];
        $sqlSnap = "SELECT `$colFact` AS factura_num, `$colNit` AS nit, `$colNombre` AS nombre, OBSERVACION_1
                    FROM `{$t['por_cobrar']}` WHERE id = :id LIMIT 1";
        $st = $pdoLibra->prepare($sqlSnap);
        $st->execute([':id' => $facturaId]);
        $snap = $st->fetch();
    } catch (PDOException $e) {
        error_log('abono_aplicar snapshot: ' . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'Error leyendo la factura.'];
    }
    if (!$snap) {
        return ['ok' => false, 'mensaje' => 'La factura ya no existe en cartera.'];
    }

    // 3) INSERT en tabla abonos (en NUESTRA BD)
    try {
        $st = db()->prepare('INSERT INTO abonos
            (soporte_id, factura_tabla, factura_id, factura_num, factura_nit, factura_nombre,
             valor_abonado, valor_factura_original, saldo_anterior, saldo_restante, cerro_factura,
             fecha_abono, aplicado_por)
            VALUES
            (:soporte_id, :factura_tabla, :factura_id, :factura_num, :factura_nit, :factura_nombre,
             :valor_abonado, :valor_factura_original, :saldo_anterior, :saldo_restante, :cerro_factura,
             :fecha_abono, :aplicado_por)');
        $st->execute([
            ':soporte_id'             => (int) $soporte['id'],
            ':factura_tabla'          => $t['por_cobrar'],
            ':factura_id'             => $facturaId,
            ':factura_num'            => $snap['factura_num'] ?: null,
            ':factura_nit'            => $snap['nit'] ?: null,
            ':factura_nombre'         => $snap['nombre'] ?: null,
            ':valor_abonado'          => $valorAbonado,
            ':valor_factura_original' => $saldoInfo['valor_original'],
            ':saldo_anterior'         => $saldoAnterior,
            ':saldo_restante'         => $saldoRestante,
            ':cerro_factura'          => $cerroFactura ? 1 : 0,
            ':fecha_abono'            => $soporte['fecha_pago'] ?? null,
            ':aplicado_por'           => $usuario,
        ]);
        $abonoId = (int) db()->lastInsertId();
    } catch (PDOException $e) {
        error_log('abono_aplicar insert: ' . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo registrar el abono.'];
    }

    // 4) Construir nota para Libra y actualizar OBSERVACION_1
    $fechaPagoTxt = $soporte['fecha_pago']
        ? date('d/m/Y', strtotime((string) $soporte['fecha_pago']))
        : date('d/m/Y');
    $notaTxt = 'Abono parcial $' . number_format($valorAbonado, 0, ',', '.')
             . ' - ' . $fechaPagoTxt
             . ' - soporte #' . (int) $soporte['id']
             . ' - saldo $' . number_format($saldoRestante, 0, ',', '.');
    if ($cerroFactura) {
        $notaTxt .= ' [CERRADA]';
    }

    // Respetar OBSERVACION_1 anterior si tiene texto real (no vacia, no "0")
    $obsAnterior = trim((string) ($snap['OBSERVACION_1'] ?? ''));
    if ($obsAnterior === '' || $obsAnterior === '0') {
        $obsFinal = $notaTxt;
    } else {
        $obsFinal = $obsAnterior . ' | ' . $notaTxt;
    }

    try {
        $st = $pdoLibra->prepare("UPDATE `{$t['por_cobrar']}` SET OBSERVACION_1 = :obs WHERE id = :id");
        $st->execute([':obs' => $obsFinal, ':id' => $facturaId]);
    } catch (PDOException $e) {
        error_log('abono_aplicar update obs: ' . $e->getMessage());
        // No abortar - el abono ya esta registrado, solo falla la nota
    }

    // 5) Si cerro la factura, llamar a cartera_aplicar para descargar
    if ($cerroFactura) {
        $r = cartera_aplicar($soporte, $tipo, $facturaId, $usuario);
        if (!$r['ok']) {
            // El abono quedo registrado pero no se pudo descargar la factura
            // Esto es un escenario raro - logueamos para revisar
            error_log('abono_aplicar: factura saldada pero cartera_aplicar fallo: ' . $r['mensaje']);
            return [
                'ok'             => true,
                'mensaje'        => 'Abono registrado, pero la descarga de Libra fallo: ' . $r['mensaje'],
                'saldo_restante' => 0,
                'cerro'          => true,
                'abono_id'       => $abonoId,
                'warning'        => true,
            ];
        }
    }

    return [
        'ok'             => true,
        'mensaje'        => $cerroFactura
            ? 'Abono aplicado y factura cerrada en Libra.'
            : "Abono registrado. Saldo restante: \$" . number_format($saldoRestante, 0, ',', '.') . ".",
        'saldo_restante' => $saldoRestante,
        'cerro'          => $cerroFactura,
        'abono_id'       => $abonoId,
    ];
}
