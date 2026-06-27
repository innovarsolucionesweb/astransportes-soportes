<?php
/**
 * cartera.php — Motor de cruce entre soportes y facturas por cobrar.
 *
 * Lee la BD de facturación (wwwastra_admin_fac) en SOLO LECTURA para buscar,
 * y al aplicar un pago replica EXACTAMENTE el patrón que ya usa el sistema
 * de facturación con Wompi: UPDATE ...por_cobrar SET ESTADO='PAGADO'
 * + INSERT en ...pagadas con el JSON en `data`.
 *
 * No modifica ningún archivo del sistema de facturación; solo usa sus tablas.
 *
 * Configuración: añade en config.php (return array) una clave 'cartera_db'
 * con host/name/user/pass/charset apuntando a wwwastra_admin_fac.
 */

require_once __DIR__ . '/db.php';

/* Mapa de las tres tablas de cartera (por cobrar -> pagada) */
function cartera_tablas(): array
{
    return [
        'escolar' => [
            'etiqueta'   => 'Escolar',
            'por_cobrar' => 'facturas_por_cobrar',
            'pagada'     => 'facturas_pagadas',
            'col_fact'   => 'FACTURA/NOTA',
            'col_estado' => 'ESTADO',
            'col_valor'  => 'VALOR_FACTURADO',
            'col_nombre' => 'NOMBRE_CLIENTE',
            'col_nit'    => 'NIT_CLIENTE',
            'col_placa'  => null,
            'col_fecha'  => 'FECHA',
            'col_venc'   => null,
        ],
        'afiliado' => [
            'etiqueta'   => 'Afiliado',
            'por_cobrar' => 'facturas_por_cobrar_afiliado',
            'pagada'     => 'facturas_pagadas_afiliado',
            'col_fact'   => 'FACTURA',
            'col_estado' => 'estado',
            'col_valor'  => 'VALOR',
            'col_nombre' => 'NOMBRE_TRANSPORTADOR',
            'col_nit'    => 'NIT_CEDULA',
            'col_placa'  => 'PLACA',
            'col_fecha'  => 'fecha',
            'col_venc'   => 'FECHA_VENC',
        ],
        'clientes' => [
            'etiqueta'   => 'Clientes',
            'por_cobrar' => 'facturas_por_cobrar_clientes',
            'pagada'     => 'facturas_pagadas_clientes',
            'col_fact'   => 'FACTURA_NOTA',
            'col_estado' => 'estado',
            'col_valor'  => 'VALOR_FACTURADO',
            'col_nombre' => 'NOMBRE_CLIENTE',
            'col_nit'    => 'NIT_CLIENTE',
            'col_placa'  => null,
            'col_fecha'  => 'fecha',
            'col_venc'   => null,
        ],
    ];
}

/** Conexión PDO a la base de cartera (wwwastra_admin_fac). */
function cartera_db(): ?PDO
{
    static $pdo = null;
    static $intentado = false;
    if ($intentado) { return $pdo; }
    $intentado = true;

    $d = config('cartera_db');
    if (!$d || empty($d['name'])) { return null; }

    $dsn = "mysql:host={$d['host']};dbname={$d['name']};charset=" . ($d['charset'] ?? 'utf8mb4');
    try {
        $pdo = new PDO($dsn, $d['user'], $d['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        error_log('cartera_db: ' . $e->getMessage());
        $pdo = null;
    }
    return $pdo;
}

function cartera_disponible(): bool
{
    return cartera_db() !== null;
}

/**
 * Busca una factura en las tres tablas de cartera.
 * Estrategia: 1) por numero de factura exacto;  2) por NIT/cedula + valor.
 * Devuelve lista de coincidencias (cada una con tipo, datos y estado).
 */
function cartera_buscar(string $numFactura, ?string $nit = null, ?float $valor = null): array
{
    $pdo = cartera_db();
    if (!$pdo) { return []; }

    $res = [];
    $numFactura = trim($numFactura);
    $nit = $nit !== null ? trim($nit) : '';

    foreach (cartera_tablas() as $tipo => $t) {
        $cf = '`' . $t['col_fact'] . '`';

        // 1) Por numero de factura exacto
        if ($numFactura !== '') {
            $sql = "SELECT id, $cf AS factura, `{$t['col_valor']}` AS valor,
                           `{$t['col_nombre']}` AS nombre, `{$t['col_nit']}` AS nit,
                           `{$t['col_estado']}` AS estado"
                 . ($t['col_placa'] ? ", `{$t['col_placa']}` AS placa" : ", NULL AS placa")
                 . ($t['col_fecha'] ? ", `{$t['col_fecha']}` AS fecha" : ", NULL AS fecha")
                 . ($t['col_venc']  ? ", `{$t['col_venc']}`  AS fecha_venc" : ", NULL AS fecha_venc")
                 . " FROM `{$t['por_cobrar']}` WHERE $cf = :f LIMIT 5";
            try {
                $st = $pdo->prepare($sql);
                $st->execute([':f' => $numFactura]);
                foreach ($st->fetchAll() as $row) {
                    $row['_tipo']     = $tipo;
                    $row['_etiqueta'] = $t['etiqueta'];
                    $row['_match']    = 'factura';
                    $res[] = $row;
                }
            } catch (PDOException $e) { error_log('cartera_buscar f: ' . $e->getMessage()); }
        }
    }

    // 2) Si no hubo match por factura y tenemos NIT + valor, segundo barrido
    if (!$res && $nit !== '' && $valor !== null && $valor > 0) {
        foreach (cartera_tablas() as $tipo => $t) {
            $cf = '`' . $t['col_fact'] . '`';
            $sql = "SELECT id, $cf AS factura, `{$t['col_valor']}` AS valor,
                           `{$t['col_nombre']}` AS nombre, `{$t['col_nit']}` AS nit,
                           `{$t['col_estado']}` AS estado"
                 . ($t['col_placa'] ? ", `{$t['col_placa']}` AS placa" : ", NULL AS placa")
                 . ($t['col_fecha'] ? ", `{$t['col_fecha']}` AS fecha" : ", NULL AS fecha")
                 . ($t['col_venc']  ? ", `{$t['col_venc']}`  AS fecha_venc" : ", NULL AS fecha_venc")
                 . " FROM `{$t['por_cobrar']}`
                     WHERE `{$t['col_nit']}` = :nit AND `{$t['col_valor']}` = :val LIMIT 10";
            try {
                $st = $pdo->prepare($sql);
                $st->execute([':nit' => $nit, ':val' => (int) round($valor)]);
                foreach ($st->fetchAll() as $row) {
                    $row['_tipo']     = $tipo;
                    $row['_etiqueta'] = $t['etiqueta'];
                    $row['_match']    = 'nit_valor';
                    $res[] = $row;
                }
            } catch (PDOException $e) { error_log('cartera_buscar nv: ' . $e->getMessage()); }
        }
    }

    return $res;
}

/** ¿La factura ya está pagada? (ESTADO contiene PAGAD) */
function cartera_esta_pagada(?string $estado): bool
{
    return $estado !== null && stripos($estado, 'pagad') !== false;
}

/**
 * Aplica el pago a una factura de cartera, replicando el patrón Wompi:
 *   UPDATE ...por_cobrar SET ESTADO='PAGADO', data=:json WHERE id=:id
 *   INSERT INTO ...pagada (copiando la fila + data del soporte)
 *
 * @param array $soporte  fila de la tabla `pagos`
 * @param string $tipo    escolar|afiliado|clientes
 * @param int    $facturaId  id en la tabla por_cobrar
 * @param string $verificadoPor
 * @return array  [ok=>bool, mensaje=>string, ref=>string]
 */
function cartera_aplicar(array $soporte, string $tipo, int $facturaId, string $verificadoPor): array
{
    $tablas = cartera_tablas();
    if (!isset($tablas[$tipo])) {
        return ['ok' => false, 'mensaje' => 'Tipo de cartera no válido.', 'ref' => ''];
    }
    $t   = $tablas[$tipo];
    $pdo = cartera_db();
    if (!$pdo) {
        return ['ok' => false, 'mensaje' => 'No hay conexión con la base de cartera.', 'ref' => ''];
    }

    // Traer la fila por cobrar completa
    try {
        $st = $pdo->prepare("SELECT * FROM `{$t['por_cobrar']}` WHERE id = :id LIMIT 1");
        $st->execute([':id' => $facturaId]);
        $fila = $st->fetch();
    } catch (PDOException $e) {
        error_log('cartera_aplicar select: ' . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo leer la factura.', 'ref' => ''];
    }
    if (!$fila) {
        return ['ok' => false, 'mensaje' => 'La factura ya no existe en cartera.', 'ref' => ''];
    }

    $refFactura = (string) ($fila[$t['col_fact']] ?? '');

    if (cartera_esta_pagada($fila[$t['col_estado']] ?? '')) {
        return ['ok' => false, 'mensaje' => 'Esta factura ya figura como PAGADA en cartera.', 'ref' => $refFactura];
    }

    // JSON propio: identifica el origen como soporte manual (no Wompi)
    $payload = [
        'origen'         => 'soporte_manual',
        'soporte_id'     => (int) $soporte['id'],
        'banco'          => $soporte['banco'] ?? null,
        'referencia'     => $soporte['referencia'] ?? null,
        'fecha_pago'     => $soporte['fecha_pago'] ?? null,
        'valor_pago'     => $soporte['valor_pago'] ?? null,
        'archivo'        => $soporte['archivo_original'] ?? null,
        'verificado_por' => $verificadoPor,
        'aplicado_at'    => date('Y-m-d H:i:s'),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    try {
        $pdo->beginTransaction();

        // 1) Marcar la por cobrar como PAGADA (mismo patron Wompi)
        $up = $pdo->prepare("UPDATE `{$t['por_cobrar']}`
                             SET `{$t['col_estado']}` = 'PAGADO', `data` = :d
                             WHERE id = :id");
        $up->execute([':d' => $json, ':id' => $facturaId]);

        // 2) Insertar en la tabla de pagadas copiando columnas comunes
        //    (se omiten id/auto_increment; se fuerza estado pagado y data)
        $colsP = $pdo->query("SHOW COLUMNS FROM `{$t['pagada']}`")->fetchAll();
        $nombresPagada = array_column($colsP, 'Field');

        $insCols = [];
        $insVals = [];
        $insPar  = [];
        $i = 0;
        foreach ($nombresPagada as $col) {
            if (strtolower($col) === 'id') { continue; }
            if ($col === 'data') {
                $insCols[] = "`data`"; $insVals[] = ":data"; $insPar[':data'] = $json; continue;
            }
            if ($col === $t['col_estado']) {
                $insCols[] = "`$col`"; $insVals[] = ":estado"; $insPar[':estado'] = 'PAGADO'; continue;
            }
            // Copiar el valor de la fila por cobrar si la columna existe alli
            if (array_key_exists($col, $fila)) {
                $ph = ':c' . $i++;
                $insCols[] = "`$col`"; $insVals[] = $ph; $insPar[$ph] = $fila[$col];
            }
        }
        $sqlIns = "INSERT INTO `{$t['pagada']}` (" . implode(',', $insCols) . ")
                   VALUES (" . implode(',', $insVals) . ")";
        $pdo->prepare($sqlIns)->execute($insPar);

        // 3) Eliminar la fila de por cobrar — igual que el flujo original:
        //    pago_exitoso_afiliados.php (INSERT linea 82 -> DELETE linea 109) y
        //    listar_facturas_afiliados.php (UPDATE 63 -> INSERT 71 -> DELETE 122).
        //    Asi la factura desaparece de "por cobrar" y solo vive en "pagadas".
        $pdo->prepare("DELETE FROM `{$t['por_cobrar']}` WHERE id = :id")
            ->execute([':id' => $facturaId]);

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('cartera_aplicar tx: ' . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo aplicar el pago en cartera.', 'ref' => $refFactura];
    }

    return ['ok' => true, 'mensaje' => 'Pago aplicado a la factura ' . $refFactura . '.', 'ref' => $refFactura];
}

/**
 * Busca facturas POR COBRAR de afiliados por PLACA del vehículo.
 * La placa se normaliza (mayúsculas, sin espacios ni guiones) en ambos lados.
 * Clave del formulario único: el afiliado que solo conoce su placa cruza igual.
 */
function cartera_buscar_placa(string $placa): array
{
    $pdo = cartera_db();
    $placa = strtoupper(str_replace([' ', '-'], '', trim($placa)));
    if (!$pdo || $placa === '') { return []; }

    $res = [];
    foreach (cartera_tablas() as $tipo => $t) {
        if (empty($t['col_placa'])) { continue; }   // solo afiliados tiene placa
        $cf = '`' . $t['col_fact'] . '`';
        $sql = "SELECT id, $cf AS factura, `{$t['col_valor']}` AS valor,
                       `{$t['col_nombre']}` AS nombre, `{$t['col_nit']}` AS nit,
                       `{$t['col_estado']}` AS estado, `{$t['col_placa']}` AS placa,
                       `{$t['col_fecha']}` AS fecha,
                       `{$t['col_venc']}` AS fecha_venc
                FROM `{$t['por_cobrar']}`
                WHERE UPPER(REPLACE(REPLACE(`{$t['col_placa']}`, ' ', ''), '-', '')) = :p
                LIMIT 10";
        try {
            $st = $pdo->prepare($sql);
            $st->execute([':p' => $placa]);
            foreach ($st->fetchAll() as $row) {
                $row['_tipo']     = $tipo;
                $row['_etiqueta'] = $t['etiqueta'];
                $row['_match']    = 'placa';
                $res[] = $row;
            }
        } catch (PDOException $e) { error_log('cartera_buscar_placa: ' . $e->getMessage()); }
    }
    return $res;
}

/**
 * Busca una factura en las tablas de PAGADAS (las tres).
 * Como el flujo real elimina la fila de por_cobrar al pagar, el control de
 * duplicados debe mirar aquí: si aparece, el pago ya fue aplicado antes.
 */
function cartera_buscar_pagadas(string $numFactura): array
{
    $pdo = cartera_db();
    $numFactura = trim($numFactura);
    if (!$pdo || $numFactura === '') { return []; }

    $res = [];
    foreach (cartera_tablas() as $tipo => $t) {
        $cf = '`' . $t['col_fact'] . '`';
        $sql = "SELECT id, $cf AS factura, `{$t['col_valor']}` AS valor,
                       `{$t['col_nombre']}` AS nombre
                FROM `{$t['pagada']}` WHERE $cf = :f LIMIT 3";
        try {
            $st = $pdo->prepare($sql);
            $st->execute([':f' => $numFactura]);
            foreach ($st->fetchAll() as $row) {
                $row['_tipo']     = $tipo;
                $row['_etiqueta'] = $t['etiqueta'];
                $res[] = $row;
            }
        } catch (PDOException $e) { error_log('cartera_buscar_pagadas: ' . $e->getMessage()); }
    }
    return $res;
}
