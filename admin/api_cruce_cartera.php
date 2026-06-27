<?php
/**
 * api_cruce_cartera.php
 *
 * Endpoint JSON para buscar facturas candidatas en cartera segun NIT y/o placa
 * (con valor opcional para detectar coincidencias exactas).
 *
 * Uso (GET):
 *   ?nit=900587143&placa=NWR857&valor=193000
 *
 * Devuelve:
 *   { ok: true, candidatos: [...], total: N }
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/cartera.php';
require_once __DIR__ . '/../includes/abonos.php';

header('Content-Type: application/json; charset=utf-8');

// Solo POST/GET autenticados (auth.php ya valida sesion)
$nit   = trim((string) ($_GET['nit'] ?? ''));
$placa = strtoupper(trim((string) ($_GET['placa'] ?? '')));
$valor = (float) ($_GET['valor'] ?? 0);

// Limpiar NIT (solo digitos, max 20)
$nit = preg_replace('/[^0-9]/', '', $nit);
$nit = substr($nit, 0, 20);

// Placa: alfanumerico, max 10
$placa = preg_replace('/[^A-Z0-9]/', '', $placa);
$placa = substr($placa, 0, 10);

if ($nit === '' && $placa === '') {
    echo json_encode(['ok' => false, 'mensaje' => 'Falta NIT o placa', 'candidatos' => [], 'total' => 0]);
    exit;
}

$pdo = cartera_db();
if (!$pdo) {
    echo json_encode(['ok' => false, 'mensaje' => 'Sin conexion a cartera', 'candidatos' => [], 'total' => 0]);
    exit;
}

$tablas = cartera_tablas();
$candidatos = [];

/**
 * Helper que arma una fila de respuesta normalizada
 */
function armar_candidato(array $fila, string $tipo, array $tx, float $valorMov): array
{
    $facturaId   = (int) $fila['id'];
    $valorOrig   = (int) ($fila[$tx['col_valor']] ?? 0);
    $factNum     = (string) ($fila[$tx['col_fact']] ?? '');
    $nitFila     = (string) ($fila[$tx['col_nit']] ?? '');
    $nombreFila  = (string) ($fila[$tx['col_nombre']] ?? '');
    $placaFila   = $tx['col_placa'] ? (string) ($fila[$tx['col_placa']] ?? '') : '';
    $fechaEmi    = $tx['col_fecha'] ? (string) ($fila[$tx['col_fecha']] ?? '') : '';
    $fechaVenc   = $tx['col_venc']  ? (string) ($fila[$tx['col_venc']]  ?? '') : '';

    // Saldo real (descontando abonos previos)
    $saldoInfo = abono_saldo_factura($tipo, $facturaId);
    $saldo = $saldoInfo ? $saldoInfo['saldo'] : $valorOrig;
    $abonosPrev = $saldoInfo ? $saldoInfo['num_abonos'] : 0;

    // Coincide en valor?
    $coincideValor = $valorMov > 0 && abs($valorMov - $saldo) < 1;

    // Dias vencido (si hay fecha_venc)
    $diasVencida = null;
    if ($fechaVenc && $fechaVenc !== '0000-00-00') {
        $hoy = new DateTime();
        $fv  = new DateTime($fechaVenc);
        $diff = (int) $hoy->diff($fv)->format('%r%a');
        $diasVencida = -$diff; // positivo si esta vencida
    }

    return [
        'tipo'           => $tipo,
        'tipo_etiqueta'  => $tx['etiqueta'],
        'factura_id'     => $facturaId,
        'factura_num'    => $factNum,
        'nit'            => $nitFila,
        'nombre'         => $nombreFila,
        'placa'          => $placaFila,
        'valor_original' => $valorOrig,
        'saldo'          => (int) $saldo,
        'abonos_previos' => $abonosPrev,
        'fecha'          => $fechaEmi,
        'fecha_venc'     => $fechaVenc,
        'dias_vencida'   => $diasVencida,
        'coincide_valor' => $coincideValor,
    ];
}

// Buscar por NIT en las 3 tablas (segun aplique)
if ($nit !== '') {
    foreach ($tablas as $tipo => $tx) {
        try {
            $sql = "SELECT * FROM `{$tx['por_cobrar']}`
                    WHERE `{$tx['col_nit']}` = :nit
                      AND COALESCE(ANULADA, '') NOT IN ('SI', 'S', '1')
                    LIMIT 50";
            // Si la tabla no tiene ANULADA (clientes), simplificar
            if ($tipo === 'clientes') {
                $sql = "SELECT * FROM `{$tx['por_cobrar']}`
                        WHERE `{$tx['col_nit']}` = :nit
                        LIMIT 50";
            }
            $st = $pdo->prepare($sql);
            $st->execute([':nit' => $nit]);
            foreach ($st->fetchAll() as $fila) {
                // Excluir las que ya estan pagadas
                if (cartera_esta_pagada($fila[$tx['col_estado']] ?? '')) {
                    continue;
                }
                $candidatos[] = armar_candidato($fila, $tipo, $tx, $valor);
            }
        } catch (PDOException $e) {
            error_log("api_cruce_cartera NIT $tipo: " . $e->getMessage());
        }
    }
}

// Buscar por PLACA (solo en afiliado, es el unico que tiene col_placa)
if ($placa !== '') {
    foreach ($tablas as $tipo => $tx) {
        if (!$tx['col_placa']) { continue; }
        try {
            $sql = "SELECT * FROM `{$tx['por_cobrar']}`
                    WHERE UPPER(`{$tx['col_placa']}`) = :placa
                      AND COALESCE(ANULADA, '') NOT IN ('SI', 'S', '1')
                    LIMIT 50";
            $st = $pdo->prepare($sql);
            $st->execute([':placa' => $placa]);
            foreach ($st->fetchAll() as $fila) {
                if (cartera_esta_pagada($fila[$tx['col_estado']] ?? '')) {
                    continue;
                }
                // Evitar duplicados (si ya entro por NIT)
                $facturaId = (int) $fila['id'];
                $yaEsta = false;
                foreach ($candidatos as $c) {
                    if ($c['tipo'] === $tipo && $c['factura_id'] === $facturaId) {
                        $yaEsta = true;
                        break;
                    }
                }
                if (!$yaEsta) {
                    $candidatos[] = armar_candidato($fila, $tipo, $tx, $valor);
                }
            }
        } catch (PDOException $e) {
            error_log("api_cruce_cartera PLACA $tipo: " . $e->getMessage());
        }
    }
}

// Ordenar: primero los que coinciden en valor, luego por fecha mas antigua
usort($candidatos, function($a, $b) {
    if ($a['coincide_valor'] !== $b['coincide_valor']) {
        return $b['coincide_valor'] <=> $a['coincide_valor']; // true primero
    }
    // Misma prioridad de valor, comparar por fecha mas antigua
    $fa = $a['fecha_venc'] ?: $a['fecha'] ?: '';
    $fb = $b['fecha_venc'] ?: $b['fecha'] ?: '';
    return strcmp($fa, $fb); // ascendente: mas viejo primero
});

echo json_encode([
    'ok'              => true,
    'movimiento_valor' => $valor,
    'consulta'        => ['nit' => $nit, 'placa' => $placa],
    'candidatos'      => $candidatos,
    'total'           => count($candidatos),
]);
