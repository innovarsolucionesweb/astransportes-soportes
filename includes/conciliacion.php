<?php
/**
 * conciliacion.php — Motor de cuadre de bancos.
 *
 * Lee un extracto bancario en PDF (texto), separa ingresos de egresos,
 * y clasifica cada ingreso por semáforo según los valores de afiliación.
 *
 * No decide ni aplica nada: solo lee y clasifica. La aplicación a facturas
 * se hace luego con el motor de cartera (cartera.php), confirmando a mano.
 *
 * Requiere smalot/pdfparser (composer).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/db.php';

/** Valores estándar de afiliación (parametrizables). */
function conc_valores_afiliacion(): array
{
    return [193000, 239000, 294000];
}

/** Tolerancia para "valor cercano" (faltante o sobrante de hasta este monto). */
const CONC_TOLERANCIA = 2000;

/**
 * Extrae el texto de un PDF.
 * @throws RuntimeException si no se puede leer.
 */
function conc_pdf_a_texto(string $rutaPdf): string
{
    if (!is_file($rutaPdf)) {
        throw new RuntimeException('El archivo PDF no existe.');
    }
    try {
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($rutaPdf);
        return $pdf->getText();
    } catch (Throwable $e) {
        error_log('conc_pdf_a_texto: ' . $e->getMessage());
        throw new RuntimeException('No se pudo leer el PDF. ¿Es un extracto válido?');
    }
}

/** Convierte "193,000.00" o "-1,442.10" a float. */
function conc_parse_valor(string $s): ?float
{
    $s = str_replace([',', '$', ' '], '', trim($s));
    return is_numeric($s) ? (float) $s : null;
}

/**
 * Clasifica un valor de ingreso por semáforo.
 * @return array [nivel => verde|amarillo|rojo, motivo => string]
 */
function conc_clasificar(float $valor): array
{
    foreach (conc_valores_afiliacion() as $base) {
        if (abs($valor - $base) < 1) {
            return ['nivel' => 'verde', 'motivo' => 'Afiliación $' . number_format($base, 0, ',', '.')];
        }
    }
    foreach (conc_valores_afiliacion() as $base) {
        // Múltiplo exacto (2x, 3x...)
        if ($valor > $base && fmod($valor, $base) < 1) {
            $mult = (int) round($valor / $base);
            return ['nivel' => 'amarillo', 'motivo' => $mult . '× afiliación $' . number_format($base, 0, ',', '.')];
        }
    }
    foreach (conc_valores_afiliacion() as $base) {
        // Cercano (faltante/sobrante dentro de la tolerancia)
        if (abs($valor - $base) <= CONC_TOLERANCIA) {
            $dif = $valor - $base;
            $signo = $dif > 0 ? '+' : '';
            return ['nivel' => 'amarillo',
                    'motivo' => 'Cercano a $' . number_format($base, 0, ',', '.')
                              . ' (dif ' . $signo . number_format($dif, 0, ',', '.') . ')'];
        }
    }
    return ['nivel' => 'rojo', 'motivo' => 'Otro ingreso — revisar'];
}

/**
 * Parsea el texto de un extracto Bancolombia y devuelve los movimientos.
 * @return array{
 *   cuenta:?string, nit:?string, fecha:?string, saldo:?string,
 *   ingresos: list<array>, egresos: list<array>, resumen: array
 * }
 */
function conc_parsear_extracto(string $texto): array
{
    $lineas = preg_split('/\r\n|\r|\n/', $texto);

    $cuenta = $nit = $fecha = $saldo = null;
    foreach ($lineas as $ln) {
        if ($cuenta === null && preg_match('/Cuenta:\s*(\d+)/i', $ln, $m)) { $cuenta = $m[1]; }
        if ($nit === null && preg_match('/NIT:\s*(\d+)/i', $ln, $m)) { $nit = $m[1]; }
        if ($saldo === null && preg_match('/Saldo Total Actual:\s*\$?([\d.,]+)/i', $ln, $m)) { $saldo = $m[1]; }
        if ($fecha === null && preg_match('/Fecha y Hora Actual:\s*([\d\-: ]+)/i', $ln, $m)) { $fecha = trim($m[1]); }
    }

    // --- Coser filas multi-renglón ---
    // Algunas filas del extracto vienen partidas en 2-3 líneas (Nequi con nombre,
    // pagos con varias referencias): la fecha abre la fila y el VALOR la cierra.
    // Acumulamos renglones desde una línea que empieza con fecha hasta la que
    // termina en un valor monetario.
    $cosidas = [];
    $buffer  = '';
    foreach ($lineas as $lnRaw) {
        $ln = trim($lnRaw);
        if ($ln === '') { continue; }

        if (preg_match('#^\d{4}/\d{2}/\d{2}\s#', $ln)) {
            // Empieza fila nueva: descartar buffer incompleto previo (si lo hubiera)
            $buffer = $ln;
        } elseif ($buffer !== '') {
            // Continuación de la fila abierta
            $buffer .= ' ' . $ln;
            if (mb_strlen($buffer) > 400) { $buffer = ''; continue; } // tope de seguridad
        } else {
            continue; // línea de encabezado/pie, no es movimiento
        }

        // ¿La fila ya cierra con un valor monetario?
        if (preg_match('#-?[\d,]+\.\d{2}$#', $buffer)) {
            $cosidas[] = $buffer;
            $buffer = '';
        }
    }

    $movs = [];
    foreach ($cosidas as $ln) {
        // fecha YYYY/MM/DD  ...descripción...  valor (puede ser negativo)
        if (!preg_match('#^(\d{4}/\d{2}/\d{2})\s+(.+?)\s+(-?[\d,]+\.\d{2})$#', $ln, $m)) {
            continue;
        }
        [, $fmov, $descFull, $valorS] = $m;
        $valor = conc_parse_valor($valorS);
        if ($valor === null) { continue; }

        // El extracto Bancolombia (vía smalot) entrega el CANAL pegado al INICIO:
        //   "ESTADIOTRANSFERENCIA CTA SUC VIRTUAL 61736050195 61736050195"
        //   "CNB REDESCONSIGNACION CORRESPONSAL CB"
        // También cubrimos el formato con canal al final (otras versiones del extracto).
        $canal  = '';
        $cuerpo = $descFull;
        if (preg_match('/^(CNB REDES|ESTADIO)\s*/u', $cuerpo, $mc)) {
            $canal  = $mc[1];
            $cuerpo = trim(substr($cuerpo, strlen($mc[0])));
        } elseif (preg_match('/\s+(CNB REDES|ESTADIO)\s*$/u', $cuerpo, $mc)) {
            $canal  = trim($mc[1]);
            $cuerpo = trim(preg_replace('/\s+(CNB REDES|ESTADIO)\s*$/u', '', $cuerpo));
        } elseif (preg_match('/\s+(CNB REDES|ESTADIO)\s+/u', $cuerpo, $mc)) {
            $canal  = trim($mc[1]);
            $cuerpo = trim(str_replace($mc[0], ' ', $cuerpo));
        }

        // Separar DESCRIPCIÓN de REFERENCIAS/NOMBRE:
        // 1) por prefijos conocidos de Bancolombia (lo que sigue es referencia o nombre)
        $prefijos = [
            'TRANSFERENCIA DESDE NEQUI',
            'TRANSFERENCIA CTA SUC VIRTUAL',
            'CONSIGNACION CORRESPONSAL CB',
            'PAGO DE PROV OPERACIONES GEN',
            'ABONO INTERESES AHORROS',
            'PAGO INTERBANC',
            'CONSIGNACION',
        ];
        $desc  = $cuerpo;
        $extra = '';
        foreach ($prefijos as $pf) {
            if (stripos($cuerpo, $pf) === 0) {
                $desc  = $pf;
                $extra = trim(substr($cuerpo, strlen($pf)));
                break;
            }
        }
        // 2) fallback genérico: cortar en el primer token que tenga dígitos
        if ($desc === $cuerpo && $extra === '') {
            $tokens  = preg_split('/\s+/', $cuerpo);
            $dParte  = [];
            $eParte  = [];
            $enExtra = false;
            foreach ($tokens as $tk) {
                if (!$enExtra && preg_match('/\d/', $tk)) { $enExtra = true; }
                if ($enExtra) { $eParte[] = $tk; } else { $dParte[] = $tk; }
            }
            if ($dParte && $eParte) {
                $desc  = implode(' ', $dParte);
                $extra = implode(' ', $eParte);
            }
        }
        // Limpiar referencias duplicadas consecutivas (REF1 == REF2 en el extracto)
        if ($extra !== '') {
            $tks = preg_split('/\s+/', $extra);
            $out = [];
            foreach ($tks as $tk) {
                if (!$out || end($out) !== $tk) { $out[] = $tk; }
            }
            $extra = implode(' ', $out);
        }

        $movs[] = [
            'fecha' => $fmov,
            'desc'  => trim($desc),
            'extra' => $extra,      // referencias o nombre (ej. "DIEGO GIRALDO", "61736050195")
            'canal' => $canal,
            'valor' => $valor,
        ];
    }

    $ingresos = [];
    $egresos  = [];
    foreach ($movs as $mv) {
        if ($mv['valor'] > 0) {
            $cl = conc_clasificar($mv['valor']);
            $mv['nivel']  = $cl['nivel'];
            $mv['motivo'] = $cl['motivo'];
            $ingresos[] = $mv;
        } else {
            $egresos[] = $mv;
        }
    }

    $resumen = ['verde' => 0, 'amarillo' => 0, 'rojo' => 0, 'egresos' => count($egresos)];
    foreach ($ingresos as $in) { $resumen[$in['nivel']]++; }

    return [
        'cuenta'   => $cuenta,
        'nit'      => $nit,
        'fecha'    => $fecha,
        'saldo'    => $saldo,
        'ingresos' => $ingresos,
        'egresos'  => $egresos,
        'resumen'  => $resumen,
    ];
}

/** Atajo: de la ruta del PDF directo a la estructura parseada. */
function conc_procesar_pdf(string $rutaPdf): array
{
    return conc_parsear_extracto(conc_pdf_a_texto($rutaPdf));
}


/* ===================== Persistencia del cuadre ===================== */

/** Hash SHA-256 del archivo (anti-duplicado de extractos). */
function conc_hash_archivo(string $ruta): string
{
    return hash_file('sha256', $ruta);
}

/** ¿Ya se subió este extracto? Devuelve la fila o null. */
function conc_extracto_por_hash(string $hash): ?array
{
    $st = db()->prepare('SELECT * FROM extractos WHERE archivo_hash = :h LIMIT 1');
    $st->execute([':h' => $hash]);
    $r = $st->fetch();
    return $r ?: null;
}

/** Guarda el extracto parseado y todos sus movimientos. Devuelve el id. */
function conc_guardar_extracto(array $res, string $hash, string $nombreArchivo, string $usuario): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO extractos
                (archivo_nombre, archivo_hash, cuenta, nit, saldo, fecha_consulta,
                 n_verde, n_amarillo, n_rojo, n_egresos, subido_por)
             VALUES (:an, :ah, :c, :n, :s, :f, :v, :a, :r, :e, :u)'
        )->execute([
            ':an' => mb_substr($nombreArchivo, 0, 255),
            ':ah' => $hash,
            ':c'  => $res['cuenta'],
            ':n'  => $res['nit'],
            ':s'  => $res['saldo'],
            ':f'  => $res['fecha'],
            ':v'  => $res['resumen']['verde'],
            ':a'  => $res['resumen']['amarillo'],
            ':r'  => $res['resumen']['rojo'],
            ':e'  => $res['resumen']['egresos'],
            ':u'  => $usuario,
        ]);
        $extId = (int) $pdo->lastInsertId();

        $stM = $pdo->prepare(
            'INSERT INTO extracto_movs
                (extracto_id, fecha_mov, descripcion, canal, referencia, valor,
                 es_ingreso, nivel, motivo, estado_gestion)
             VALUES (:e, :f, :d, :c, :r, :v, :i, :n, :m, :eg)'
        );
        foreach ($res['ingresos'] as $in) {
            $stM->execute([
                ':e' => $extId,
                ':f' => str_replace('/', '-', $in['fecha']),
                ':d' => mb_substr($in['desc'], 0, 255),
                ':c' => $in['canal'],
                ':r' => mb_substr($in['extra'], 0, 255),
                ':v' => $in['valor'],
                ':i' => 1,
                ':n' => $in['nivel'],
                ':m' => mb_substr($in['motivo'], 0, 120),
                ':eg' => 'pendiente',
            ]);
        }
        foreach ($res['egresos'] as $eg) {
            $stM->execute([
                ':e' => $extId,
                ':f' => str_replace('/', '-', $eg['fecha']),
                ':d' => mb_substr($eg['desc'], 0, 255),
                ':c' => $eg['canal'],
                ':r' => mb_substr($eg['extra'], 0, 255),
                ':v' => $eg['valor'],
                ':i' => 0,
                ':n' => null,
                ':m' => null,
                ':eg' => 'no_aplica',
            ]);
        }
        $pdo->commit();
        return $extId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('conc_guardar_extracto: ' . $e->getMessage());
        throw new RuntimeException('No se pudo guardar el extracto.');
    }
}

/** Carga la cabecera del extracto. */
function conc_cargar_extracto(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM extractos WHERE id = :id LIMIT 1');
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    return $r ?: null;
}

/** Carga los movimientos del extracto (ingresos primero, luego egresos). */
function conc_cargar_movs(int $extractoId): array
{
    $st = db()->prepare(
        'SELECT * FROM extracto_movs
         WHERE extracto_id = :id
         ORDER BY es_ingreso DESC, id ASC'
    );
    $st->execute([':id' => $extractoId]);
    return $st->fetchAll();
}

/** Últimos extractos subidos con su avance de gestión. */
function conc_listar_extractos(int $limite = 15): array
{
    $sql = 'SELECT e.*,
                (SELECT COUNT(*) FROM extracto_movs m
                  WHERE m.extracto_id = e.id AND m.es_ingreso = 1) AS total_ingresos,
                (SELECT COUNT(*) FROM extracto_movs m
                  WHERE m.extracto_id = e.id AND m.es_ingreso = 1
                    AND (m.estado_gestion <> "pendiente"
                         OR m.nit_nombre IS NOT NULL
                         OR m.rc IS NOT NULL
                         OR m.observacion IS NOT NULL)) AS gestionados
            FROM extractos e
            ORDER BY e.created_at DESC
            LIMIT ' . (int) $limite;
    return db()->query($sql)->fetchAll();
}


/* ============== Cruce extracto <-> soportes subidos ============== */

/**
 * Candidatos de soporte para un movimiento del extracto.
 * Match por: (a) referencia del extracto presente en el soporte (fuerte),
 *            (b) valor exacto + fecha de pago a ±3 días (normal).
 *
 * @param array $mov   fila de extracto_movs (valor, fecha_mov, referencia)
 * @param array $pool  soportes con el mismo valor (precargados)
 */
function conc_candidatos_soporte(array $mov, array $pool): array
{
    $out = [];
    $refExt = trim((string) ($mov['referencia'] ?? ''));
    $fMov   = strtotime((string) $mov['fecha_mov']);

    foreach ($pool as $sp) {
        $match = '';

        // (a) referencia del extracto aparece en el soporte
        if ($refExt !== '') {
            foreach (preg_split('/\s+/', $refExt) as $tk) {
                if (mb_strlen($tk) < 5) { continue; }   // tokens cortos no identifican
                if (stripos((string) $sp['referencia'], $tk) !== false
                 || stripos((string) $sp['numero_factura'], $tk) !== false
                 || stripos((string) $sp['ocr_json'], $tk) !== false) {
                    $match = 'referencia';
                    break;
                }
            }
        }

        // (b) valor exacto (el pool ya viene por valor) + fecha cercana
        if ($match === '' && !empty($sp['fecha_pago'])) {
            $dif = abs($fMov - strtotime($sp['fecha_pago']));
            if ($dif <= 3 * 86400) { $match = 'valor_fecha'; }
        }

        if ($match !== '') {
            $sp['match'] = $match;
            $sp['etiq']  = trim((string) ($sp['nombre_estudiante'] ?: $sp['numero_factura'] ?: $sp['tipo']));
            $out[] = $sp;
        }
    }

    // Referencia primero (match más fuerte), máximo 3 candidatos
    usort($out, fn($a, $b) => strcmp($b['match'], $a['match']));
    return array_slice($out, 0, 3);
}
