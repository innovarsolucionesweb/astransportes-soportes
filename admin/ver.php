<?php
require_once __DIR__ . '/auth.php';

$id = (int) ($_GET['id'] ?? 0);
$st = db()->prepare('SELECT * FROM pagos WHERE id = :id LIMIT 1');
$st->execute([':id' => $id]);
$f = $st->fetch();
if (!$f) {
    http_response_code(404);
    exit('Soporte no encontrado.');
}

require_once __DIR__ . '/../includes/cartera.php';
require_once __DIR__ . '/../includes/abonos.php';
require_once __DIR__ . '/../includes/notificaciones.php';

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!puede_gestionar()) {
        redir('ver.php?id=' . $id);
    }
    if (!verificar_csrf()) {
        $msg = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $accion = $_POST['accion'] ?? '';
        $u      = usuario_actual();


        // --- Enlazar / desvincular un ingreso del banco con ESTE soporte ---
        if ($accion === 'enlazar_banco') {
            $movId = (int) ($_POST['mov_id'] ?? 0);
            $rcVal = limpiar((string) ($_POST['rc'] ?? ''), 60);
            if ($movId > 0) {
                $chk = db()->prepare('SELECT soporte_id FROM extracto_movs WHERE id = :m LIMIT 1');
                $chk->execute([':m' => $movId]);
                $sopAct = $chk->fetchColumn();
                if ($sopAct === false) { redir('ver.php?id=' . $id); }
                if ($sopAct !== null && (int) $sopAct !== $id) {
                    redir('ver.php?id=' . $id . '&e=movusado');
                }
                $nomSop = trim((string) (($f['nombre_estudiante'] ?? '') ?: ($f['numero_factura'] ?? '')));
                db()->prepare(
                    'UPDATE extracto_movs
                        SET soporte_id = :s,
                            rc = :rc,
                            nit_nombre = COALESCE(nit_nombre, :nn),
                            estado_gestion = IF(estado_gestion = "pendiente", "realizado", estado_gestion),
                            gestionado_por = :gp,
                            gestionado_at = :ga
                      WHERE id = :m AND es_ingreso = 1'
                )->execute([
                    ':s'  => $id,
                    ':rc' => $rcVal !== '' ? $rcVal : null,
                    ':nn' => $nomSop !== '' ? $nomSop : null,
                    ':gp' => $u['nombre'],
                    ':ga' => date('Y-m-d H:i:s'),
                    ':m'  => $movId,
                ]);

                // Sincronizar el RC con la factura del soporte (fuente central).
                // Si la factura ya tenia OTRO RC, rc_set_factura() genera notificacion.
                $facSop = trim((string) ($f['factura_aplicada_ref'] ?? ($f['numero_factura'] ?? '')));
                if ($rcVal !== '' && $facSop !== '' && function_exists('rc_set_factura')) {
                    $tipoSop = (string) ($f['factura_aplicada_tabla'] ?? '');
                    rc_set_factura($facSop, $rcVal, $tipoSop !== '' ? $tipoSop : null, $u['nombre'] ?? null);
                }
            }
            redir('ver.php?id=' . $id . '&ok=enlazado');
        }
        if ($accion === 'desvincular_banco') {
            $movId = (int) ($_POST['mov_id'] ?? 0);
            if ($movId > 0) {
                db()->prepare('UPDATE extracto_movs SET soporte_id = NULL WHERE id = :m AND soporte_id = :s')
                    ->execute([':m' => $movId, ':s' => $id]);
            }
            redir('ver.php?id=' . $id . '&ok=desvinc');
        }

        // Campos de pago (manuales o ajustados tras la IA)
        $valorRaw = trim((string) ($_POST['valor_pago'] ?? ''));
        $valor    = $valorRaw !== '' ? (float) preg_replace('/[^\d]/', '', $valorRaw) : null;
        $banco = limpiar($_POST['banco'] ?? '', 120);
        $fecha = ($_POST['fecha_pago'] ?? '') !== '' ? $_POST['fecha_pago'] : null;
        $ref   = limpiar($_POST['referencia'] ?? '', 120);
        $notas = limpiar($_POST['notas'] ?? '', 2000);
        $rcPanel = limpiar($_POST['rc'] ?? '', 60); // RC capturado en el panel

        $estado     = $f['estado'];
        $verAt      = $f['verificado_at'];
        $verPor     = $f['verificado_por'];
        if ($accion === 'verificar' || $accion === 'verificar_abono') {
            $estado = 'verificado'; $verAt = date('Y-m-d H:i:s'); $verPor = $u['nombre'];
        }
        if ($accion === 'rechazar')  { $estado = 'rechazado';  $verAt = date('Y-m-d H:i:s'); $verPor = $u['nombre']; }

        // --- Cruce con cartera: aplicar a la factura elegida (si la hay) ---
        $aplicarSel = trim((string) ($_POST['aplicar_factura'] ?? '')); // formato: tipo:id
        $factAplTabla = $f['factura_aplicada_tabla'];
        $factAplId    = $f['factura_aplicada_id'];
        $factAplRef   = $f['factura_aplicada_ref'];
        $factAplAt    = $f['factura_aplicada_at'];
        $factAplPor   = $f['factura_aplicada_por'];
        $avisoCartera = '';

        if (($accion === 'verificar' || $accion === 'verificar_abono')
            && $aplicarSel !== '' && empty($f['factura_aplicada_id'])) {
            [$cTipo, $cId] = array_pad(explode(':', $aplicarSel, 2), 2, '');
            $cId = (int) $cId;
            if ($cTipo !== '' && $cId > 0) {
                $soporteActual = array_merge($f, [
                    'valor_pago' => $valor, 'banco' => $banco ?: null,
                    'fecha_pago' => $fecha, 'referencia' => $ref ?: null,
                ]);

                if ($accion === 'verificar_abono') {
                    // Aplicar como ABONO PARCIAL
                    $r = abono_aplicar($soporteActual, $cTipo, $cId, (int) $valor, $u['nombre']);
                    if ($r['ok']) {
                        // Si cerro la factura, ya quedo descargada por dentro de abono_aplicar
                        // Marcamos el soporte como aplicado a esa factura
                        $tablas = cartera_tablas();
                        $factAplTabla = $cTipo;
                        $factAplId    = $cId;
                        // Buscar el numero de factura
                        $pdoL = cartera_db();
                        if ($pdoL) {
                            $tx = $tablas[$cTipo] ?? null;
                            if ($tx) {
                                $cf = $tx['col_fact'];
                                $stN = $pdoL->prepare("SELECT `$cf` AS f FROM `{$tx['por_cobrar']}` WHERE id = :i LIMIT 1");
                                $stN->execute([':i' => $cId]);
                                $rowN = $stN->fetch();
                                $factAplRef = $rowN['f'] ?? '';
                            }
                        }
                        // Si cerro la factura, ya no esta en por_cobrar, buscarla en pagadas
                        if ($factAplRef === '' && !empty($r['cerro'])) {
                            $factAplRef = '';  // se autollenara con lo que ya quedo si aplica
                        }
                        $factAplAt  = date('Y-m-d H:i:s');
                        $factAplPor = $u['nombre'];
                        if (trim((string) $f['numero_factura']) === '' && $factAplRef !== '') {
                            db()->prepare('UPDATE pagos SET numero_factura = :nf WHERE id = :id')
                                ->execute([':nf' => $factAplRef, ':id' => $id]);
                        }
                        $avisoCartera = $r['mensaje'];  // mensaje informativo del resultado
                    } else {
                        $avisoCartera = $r['mensaje'];
                    }
                } else {
                    // Flujo NORMAL: cartera_aplicar (pago completo)
                    $r = cartera_aplicar($soporteActual, $cTipo, $cId, $u['nombre']);
                    if ($r['ok']) {
                        $factAplTabla = $cTipo;
                        $factAplId    = $cId;
                        $factAplRef   = $r['ref'];
                        $factAplAt    = date('Y-m-d H:i:s');
                        $factAplPor   = $u['nombre'];
                        // Autollenar el numero de factura del soporte si venia vacio
                        if (trim((string) $f['numero_factura']) === '' && $r['ref'] !== '') {
                            db()->prepare('UPDATE pagos SET numero_factura = :nf WHERE id = :id')
                                ->execute([':nf' => $r['ref'], ':id' => $id]);
                        }
                    } else {
                        $avisoCartera = $r['mensaje'];
                    }
                }
            }
        }

        db()->prepare(
            'UPDATE pagos SET
                valor_pago = :v, banco = :b, fecha_pago = :fp, referencia = :r,
                notas = :n, estado = :e, verificado_at = :va, verificado_por = :vp,
                factura_aplicada_tabla = :fat, factura_aplicada_id = :fai,
                factura_aplicada_ref = :far, factura_aplicada_at = :faa, factura_aplicada_por = :fap,
                ocr_estado = IF(ocr_estado = "pendiente" AND :v2 IS NOT NULL, "manual", ocr_estado)
             WHERE id = :id'
        )->execute([
            ':v' => $valor, ':b' => $banco ?: null, ':fp' => $fecha, ':r' => $ref ?: null,
            ':n' => $notas ?: null, ':e' => $estado, ':va' => $verAt, ':vp' => $verPor,
            ':fat' => $factAplTabla, ':fai' => $factAplId, ':far' => $factAplRef,
            ':faa' => $factAplAt, ':fap' => $factAplPor,
            ':v2' => $valor, ':id' => $id,
        ]);

        // Sincronizar el RC del panel con la factura del soporte (fuente central).
        // Si la factura ya tenia OTRO RC, rc_set_factura() genera notificacion.
        if (!empty($rcPanel) && function_exists('rc_set_factura')) {
            $facParaRc = trim((string) ($factAplRef ?: ($f['numero_factura'] ?? '')));
            if ($facParaRc !== '') {
                $tipoParaRc = (string) ($factAplTabla ?: '');
                rc_set_factura($facParaRc, $rcPanel, $tipoParaRc !== '' ? $tipoParaRc : null, $u['nombre'] ?? null);
            }
        }

        if ($avisoCartera !== '') {
            redir('ver.php?id=' . $id . '&e=cartera&m=' . urlencode($avisoCartera));
        }
        redir('dashboard.php');
    }
}

if (($_GET['ok'] ?? '') === 'ia')      { $msg = 'La IA leyó el comprobante. Revisa y confirma los datos.'; }
elseif (($_GET['ok'] ?? '') === 'enlazado') { $msg = 'Ingreso del banco enlazado a este soporte.'; }
elseif (($_GET['ok'] ?? '') === 'desvinc')  { $msg = 'Se quito el enlace con el banco.'; }
elseif (($_GET['e'] ?? '') === 'movusado')  { $msg = 'Ese ingreso ya esta vinculado a otro soporte.'; }
elseif (!empty($_GET['ok']))           { $msg = 'Cambios guardados.'; }
elseif (($_GET['e'] ?? '') === 'ia_error') { $msg = 'No se pudo leer el comprobante con IA. Ingresa los datos manualmente.'; }
elseif (($_GET['e'] ?? '') === 'ia_off')   { $msg = 'La lectura con IA no está activada (falta la API key).'; }

$iaActiva     = !empty(config('gemini')['api_key']);
$soloLectura  = !puede_gestionar();

// --- Buscar coincidencias en cartera para mostrar el panel de cruce ---
$carteraOn   = cartera_disponible();
$yaAplicada  = !empty($f['factura_aplicada_id']);
$coincidencias = [];
$yaPagadas     = [];
if ($carteraOn && !$yaAplicada) {
    // Buscar por: lo que escribio el cliente, la referencia leida, y TODAS las
    // referencias posibles que la IA detecto en el comprobante (autorizacion, factura, etc.).
    // Asi, si el cliente puso mal la factura pero el codigo real esta en el archivo, igual cruza.
    $candidatos = [];
    $fuentes = [(string) ($f['numero_factura'] ?? ''), (string) ($f['referencia'] ?? '')];
    // RC actual de la factura del soporte (para precargar el campo RC del panel)
    $rcActualPanel = '';
    if (function_exists('rc_de_factura')) {
        $facRcPre = trim((string) (($f['factura_aplicada_ref'] ?? '') ?: ($f['numero_factura'] ?? '')));
        if ($facRcPre !== '') { $rcActualPanel = (string) (rc_de_factura($facRcPre) ?? ''); }
    }
    // Extraer referencias_posibles del ocr_json
    if (!empty($f['ocr_json'])) {
        $oj = json_decode((string) $f['ocr_json'], true);
        if (is_array($oj)) {
            foreach (['referencia', 'autorizacion'] as $k) {
                if (!empty($oj[$k])) { $fuentes[] = (string) $oj[$k]; }
            }
            if (!empty($oj['referencias_posibles']) && is_array($oj['referencias_posibles'])) {
                foreach ($oj['referencias_posibles'] as $rp) { $fuentes[] = (string) $rp; }
            }
        }
    }
    foreach ($fuentes as $cand) {
        $cand = trim($cand);
        if ($cand !== '' && !in_array($cand, $candidatos, true)) {
            $candidatos[] = $cand;
        }
    }
    $vistos = [];
    foreach ($candidatos as $cand) {
        foreach (cartera_buscar($cand, null, $f['valor_pago'] !== null ? (float) $f['valor_pago'] : null) as $m) {
            $clave = $m['_tipo'] . ':' . $m['id'];
            if (!isset($vistos[$clave])) {
                $vistos[$clave] = true;
                $coincidencias[] = $m;
            }
        }
    }
    // Búsqueda por PLACA (afiliados) — clave del formulario único:
    // el cliente que solo dio su placa cruza igual que el que dio factura.
    if (!$coincidencias && !empty($f['placa'])) {
        foreach (cartera_buscar_placa((string) $f['placa']) as $m) {
            $clave = $m['_tipo'] . ':' . $m['id'];
            if (!isset($vistos[$clave])) { $vistos[$clave] = true; $coincidencias[] = $m; }
        }
    }
    // Búsqueda por Cédula/NIT + valor leído del comprobante
    if (!$coincidencias && !empty($f['nit_cedula']) && $f['valor_pago'] !== null && (float) $f['valor_pago'] > 0) {
        foreach (cartera_buscar('', (string) $f['nit_cedula'], (float) $f['valor_pago']) as $m) {
            $clave = $m['_tipo'] . ':' . $m['id'];
            if (!isset($vistos[$clave])) { $vistos[$clave] = true; $coincidencias[] = $m; }
        }
    }

    // Si nada por factura/referencia, intentar el barrido por valor solo (ya lo hace cartera_buscar con NIT,
    // pero sin NIT confiable, dejamos el resultado de arriba).

    // --- Antiguedad del comprobante: detectar pagos viejos ---
    $antiguedad_dias = null;
    $antiguedad_nivel = null;     // null | 'mes_anterior' | 'muy_antiguo'
    if (!empty($f['fecha_pago'])) {
        $ts = strtotime((string) $f['fecha_pago']);
        if ($ts !== false) {
            $antiguedad_dias = (int) floor((time() - $ts) / 86400);
            if ($antiguedad_dias < 0)       { $antiguedad_nivel = 'fecha_futura'; }
            elseif ($antiguedad_dias > 60)  { $antiguedad_nivel = 'muy_antiguo'; }
            elseif ($antiguedad_dias > 30)  { $antiguedad_nivel = 'mes_anterior'; }
        }
    }

    // --- Deteccion de duplicado: otro soporte con mismos datos de pago ---
    // Compara por: referencia exacta, autorizacion del ocr_json, o archivo_hash
    $duplicados = [];
    $idActual   = (int) $f['id'];
    $refSop2    = trim((string) ($f['referencia'] ?? ''));
    $ocr2       = is_string($f['ocr_json'] ?? null) ? json_decode($f['ocr_json'], true) : null;
    $autSop     = is_array($ocr2) ? trim((string) ($ocr2['autorizacion'] ?? '')) : '';

    if ($refSop2 !== '' || $autSop !== '') {
        $where = []; $par = [':id' => $idActual];
        if ($refSop2 !== '') {
            $where[] = 'referencia = :r';
            $par[':r'] = $refSop2;
        }
        if ($autSop !== '') {
            // ocr_json es TEXT; buscamos la autorizacion como subcadena. Es heuristico pero util.
            $where[] = 'ocr_json LIKE :a';
            $par[':a'] = '%"autorizacion":"' . $autSop . '"%';
        }
        $sqlD = 'SELECT id, fecha_pago, valor_pago, estado, created_at, referencia
                 FROM pagos
                 WHERE id <> :id AND (' . implode(' OR ', $where) . ')
                 ORDER BY id ASC LIMIT 5';
        try {
            $stD = db()->prepare($sqlD);
            $stD->execute($par);
            $duplicados = $stD->fetchAll();
        } catch (Throwable $e) { error_log('verif dup: ' . $e->getMessage()); }
    }

        // --- Verificacion en BANCO: confronta el soporte contra los ingresos del extracto ---
    $banco_matches = [];
    if ((float) ($f['valor_pago'] ?? 0) > 0) {
        $valSop = (float) $f['valor_pago'];
        $refSop = trim((string) ($f['referencia'] ?? ''));
        $sqlB = "SELECT m.id, m.fecha_mov, m.canal, m.descripcion, m.referencia, m.valor,
                        m.soporte_id, m.rc, e.cuenta, e.archivo_nombre
                 FROM extracto_movs m JOIN extractos e ON e.id = m.extracto_id
                 WHERE m.es_ingreso = 1 AND m.valor = :v
                 ORDER BY m.fecha_mov DESC LIMIT 10";
        try {
            $stB = db()->prepare($sqlB);
            $stB->execute([':v' => $valSop]);
            foreach ($stB->fetchAll() as $bm) {
                $tipo = 'valor'; $score = 1;
                // Match por referencia si la del soporte aparece en la del extracto o viceversa
                if ($refSop !== '' && $bm['referencia'] !== '') {
                    if (stripos($bm['referencia'], $refSop) !== false
                     || stripos($refSop, $bm['referencia']) !== false) {
                        $tipo = 'referencia'; $score = 3;
                    }
                }
                // Match por fecha cercana (+/- 3 dias)
                if ($tipo === 'valor' && !empty($f['fecha_pago'])) {
                    $dif = abs(strtotime($bm['fecha_mov']) - strtotime($f['fecha_pago']));
                    if ($dif <= 3 * 86400) { $tipo = 'valor_fecha'; $score = 2; }
                }
                $bm['_match'] = $tipo;
                $bm['_score'] = $score;
                $bm['_ya_usado'] = ($bm['soporte_id'] !== null && (int) $bm['soporte_id'] !== (int) $f['id']);
                $banco_matches[] = $bm;
            }
            // Ordenar por score (referencia > valor+fecha > valor)
            usort($banco_matches, fn($a,$b) => $b['_score'] <=> $a['_score']);
        } catch (Throwable $e) { error_log('verif banco: ' . $e->getMessage()); }
    }

        // Anti-duplicado: si no está en por_cobrar, mirar en PAGADAS
    // (el flujo real elimina la fila de por_cobrar al pagar).
    if (!$coincidencias) {
        foreach ($candidatos as $cand) {
            $yaPagadas = cartera_buscar_pagadas($cand);
            if ($yaPagadas) { break; }
        }
    }
}
$avisoCruce = (($_GET['e'] ?? '') === 'cartera') ? (string) ($_GET['m'] ?? '') : '';

// --- Semaforo de confianza del cruce ---
// verde  = 1 factura por cobrar + valor coincide exacto -> listo para confirmar
// amarillo = encontrada pero valor difiere / varias candidatas / sin valor leido
// rojo   = ninguna, o la unica candidata ya esta pagada
$nivel = 'rojo';
$nivelMsg = 'Sin factura en cartera. Verifica sin aplicar o revisa manualmente.';
$factSugerida = null;   // tipo:id a preseleccionar

if ($carteraOn && !$yaAplicada && $coincidencias) {
    $porCobrar = array_values(array_filter($coincidencias, fn($c) => !cartera_esta_pagada($c['estado'])));
    $vsop = $f['valor_pago'] !== null ? (float) $f['valor_pago'] : null;

    if (!$porCobrar) {
        $nivel = 'rojo';
        $nivelMsg = 'La factura encontrada ya figura PAGADA. Posible pago duplicado: revisa antes de aplicar.';
    } elseif (count($porCobrar) === 1) {
        $c = $porCobrar[0];
        $coincide = $vsop !== null && abs($vsop - (float) $c['valor']) < 1;
        $factSugerida = $c['_tipo'] . ':' . $c['id'];
        if ($vsop === null) {
            $nivel = 'amarillo';
            $nivelMsg = 'Factura encontrada, pero falta leer el valor del comprobante. Usa "Leer con IA" o escríbelo.';
        } elseif ($coincide) {
            $nivel = 'verde';
            $nivelMsg = 'Factura única y valor coincide exacto. Listo para confirmar.';
        } else {
            $nivel = 'amarillo';
            $dif = $vsop - (float) $c['valor'];
            $nivelMsg = 'Factura encontrada, pero el valor difiere en $' . number_format(abs($dif), 0, ',', '.')
                      . ' (' . ($dif > 0 ? 'soporte mayor' : 'soporte menor') . '). Revisa antes de aplicar.';
        }
    } else {
        $nivel = 'amarillo';
        $nivelMsg = 'Hay ' . count($porCobrar) . ' facturas posibles. Elige a cuál aplicar.';
        // Preseleccionar la "mejor" candidata para reducir la friccion de Andrea:
        //  - Primero: los que tengan valor coincidente exacto con el soporte
        //  - Entre esos: el mas antiguo (por fecha_venc si existe, si no por fecha emision)
        // Si nadie coincide en valor, deja factSugerida en null (Andrea decide).
        if ($vsop !== null) {
            $coinciden = array_values(array_filter($porCobrar,
                fn($c) => abs($vsop - (float) $c['valor']) < 1));
            if (count($coinciden) === 1) {
                $factSugerida = $coinciden[0]['_tipo'] . ':' . $coinciden[0]['id'];
            } elseif (count($coinciden) > 1) {
                // Varios coinciden en valor -> el mas antiguo
                $masViejo = null;
                $fMin = null;
                foreach ($coinciden as $cc) {
                    $fRef = $cc['fecha_venc'] ?? $cc['fecha'] ?? null;
                    if (!$fRef) { continue; }
                    if ($fMin === null || $fRef < $fMin) {
                        $fMin = $fRef;
                        $masViejo = $cc;
                    }
                }
                if ($masViejo) {
                    $factSugerida = $masViejo['_tipo'] . ':' . $masViejo['id'];
                } else {
                    // Sin fechas confiables, escoger el primero que coincida
                    $factSugerida = $coinciden[0]['_tipo'] . ':' . $coinciden[0]['id'];
                }
            }
            // Si count($coinciden) === 0, factSugerida queda en null (Andrea decide)
        }
    }
}
if ($carteraOn && !$yaAplicada && !$coincidencias && $yaPagadas) {
    $pg = $yaPagadas[0];
    $nivel = 'rojo';
    $nivelMsg = 'La factura ' . $pg['factura'] . ' ya figura como PAGADA en cartera ('
              . $pg['_etiqueta'] . '). Posible pago duplicado — verifica antes de continuar.';
}
if ($yaAplicada) { $nivel = 'aplicado'; $nivelMsg = ''; }


$esImg = str_starts_with((string) $f['archivo_mime'], 'image/');
$esPdf = $f['archivo_mime'] === 'application/pdf';
$titulo = 'Soporte #' . $f['id'];
require __DIR__ . '/header.php';
?>
<a href="dashboard.php" style="font-size:.86rem;color:var(--muted);text-decoration:none">← Volver al listado</a>
<h1 style="margin-top:10px">
  Soporte #<?= (int) $f['id'] ?>
  <span class="tag" style="vertical-align:middle"><?= ['escolar' => 'Escolar', 'facturacion' => 'Facturación', 'soporte' => 'Soporte'][$f['tipo']] ?? 'Soporte' ?></span>
</h1>
<p class="lead">Recibido el <?= e(date('d/m/Y \a \l\a\s H:i', strtotime($f['created_at']))) ?></p>

<?php if ($msg): ?>
  <div style="background:#e7f4ee;color:var(--accent);padding:11px 14px;border-radius:9px;margin-bottom:18px;font-size:.9rem"><?= e($msg) ?></div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1.4fr 1fr;gap:20px;align-items:start" class="grid2">
  <!-- Vista previa del comprobante -->
  <div class="panel" style="padding:18px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
      <strong style="font-size:.92rem">Comprobante</strong>
      <div style="display:flex;gap:8px">
        <a class="btn gh" href="descargar.php?id=<?= (int) $f['id'] ?>" target="_blank">Abrir en grande ↗</a>
      </div>
    </div>
    <?php if ($esImg): ?>
      <a href="descargar.php?id=<?= (int) $f['id'] ?>" target="_blank" style="display:block;text-align:center">
        <img src="descargar.php?id=<?= (int) $f['id'] ?>" alt="Comprobante"
             style="max-width:100%;max-height:760px;border-radius:9px;border:1px solid var(--line)">
      </a>
    <?php elseif ($esPdf): ?>
      <iframe src="descargar.php?id=<?= (int) $f['id'] ?>#view=FitH&toolbar=1"
              title="Comprobante PDF"
              style="width:100%;height:780px;border-radius:9px;border:1px solid var(--line);background:#fff"></iframe>
    <?php else: ?>
      <p style="color:var(--muted)">Archivo: <?= e($f['archivo_original']) ?></p>
    <?php endif; ?>
    <p style="font-size:.78rem;color:var(--muted);margin:10px 0 0">
      <?= e($f['archivo_original']) ?> · <?= e(formatear_bytes($f['archivo_tamano'])) ?>
    </p>
  </div>

  <!-- Datos + verificación -->
  <div class="panel" style="padding:22px">
    <dl style="margin:0 0 18px;font-size:.9rem">
      <?php $estiloDt = 'color:var(--muted);font-size:.78rem;text-transform:uppercase;letter-spacing:.05em'; ?>
      <?php if (!empty($f['nombre_estudiante'])): ?>
        <dt style="<?= $estiloDt ?>"><?= $f['tipo'] === 'escolar' ? 'Estudiante' : 'Nombre' ?></dt>
        <dd style="margin:2px 0 12px;font-weight:600"><?= e($f['nombre_estudiante']) ?></dd>
      <?php endif; ?>
      <?php if (!empty($f['telefono'])): ?>
        <dt style="<?= $estiloDt ?>">Celular</dt>
        <dd style="margin:2px 0 12px;font-weight:600"><?= e($f['telefono']) ?></dd>
      <?php endif; ?>
      <?php if (!empty($f['nit_cedula'])): ?>
        <dt style="<?= $estiloDt ?>">Cédula / NIT</dt>
        <dd style="margin:2px 0 12px;font-weight:600"><?= e($f['nit_cedula']) ?></dd>
      <?php endif; ?>
      <?php if (!empty($f['placa'])): ?>
        <dt style="<?= $estiloDt ?>">Placa</dt>
        <dd style="margin:2px 0 12px;font-weight:600"><?= e($f['placa']) ?></dd>
      <?php endif; ?>
      <dt style="<?= $estiloDt ?>">Factura</dt>
      <dd style="margin:2px 0 0;font-weight:600"><?= e($f['numero_factura'] ?: '—') ?></dd>
    </dl>

    <?php if ($avisoCruce !== ''): ?>
      <div class="cruce-aviso"><?= e($avisoCruce) ?></div>
    <?php endif; ?>

    <!-- ===== Avisos de antiguedad y duplicado ===== -->
    <?php if ($duplicados): ?>
      <div class="aviso-bloque aviso-rojo">
        <div class="ab-h">POSIBLE DUPLICADO</div>
        <div class="ab-b">
          Este pago ya aparece en
          <?php if (count($duplicados) === 1): ?>
            otro soporte:
          <?php else: ?>
            otros <?= count($duplicados) ?> soportes:
          <?php endif; ?>
          <?php foreach ($duplicados as $i => $dp): ?>
            <a href="ver.php?id=<?= (int) $dp['id'] ?>" class="ab-link">
              #<?= (int) $dp['id'] ?>
              (<?= e(ucfirst((string) $dp['estado'])) ?><?php if (!empty($dp['fecha_pago'])): ?>, <?= e(date('d/m/Y', strtotime($dp['fecha_pago']))) ?><?php endif; ?>)
            </a><?= $i < count($duplicados) - 1 ? ',' : '' ?>
          <?php endforeach; ?>.
          Verifica que no se aplique el mismo pago dos veces.
        </div>
      </div>
    <?php endif; ?>

    <?php if ($antiguedad_nivel): ?>
      <?php
        // Mapeo de nivel a color del aviso
        $color_aviso = 'amarillo';
        if ($antiguedad_nivel === 'muy_antiguo') { $color_aviso = 'naranja'; }
        if ($antiguedad_nivel === 'fecha_futura') { $color_aviso = 'rojo'; }
      ?>
      <div class="aviso-bloque aviso-<?= $color_aviso ?>">
        <div class="ab-h">
          <?php if ($antiguedad_nivel === 'fecha_futura'): ?>
            FECHA SOSPECHOSA: POSTERIOR A HOY
          <?php elseif ($antiguedad_nivel === 'muy_antiguo'): ?>
            COMPROBANTE MUY ANTIGUO (<?= (int) $antiguedad_dias ?> dias)
          <?php else: ?>
            Comprobante de mes anterior (<?= (int) $antiguedad_dias ?> dias)
          <?php endif; ?>
        </div>
        <div class="ab-b">
          La fecha del pago es <strong><?= e(date('d/m/Y', strtotime($f['fecha_pago']))) ?></strong>.
          <?php if ($antiguedad_nivel === 'fecha_futura'): ?>
            Es muy probable que la IA haya leido el formato al reves (DD/MM como MM/DD).
            Revisa el comprobante y, si la fecha real es otra, corrigela en BD.
          <?php else: ?>
            Verifica con cuidado que no se haya aplicado antes y que sea el comprobante correcto.
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <style>
      .aviso-bloque{border-radius:12px;padding:14px 16px;margin-bottom:14px;border:1px solid}
      .aviso-bloque .ab-h{font-weight:800;font-size:.88rem;letter-spacing:.04em;text-transform:uppercase;margin-bottom:6px}
      .aviso-bloque .ab-b{font-size:.85rem;line-height:1.5}
      .aviso-bloque .ab-link{color:inherit;text-decoration:underline;font-weight:700}
      .aviso-rojo{background:#FBE7E4;border-color:#F0BFB7;color:#7A1F12}
      .aviso-naranja{background:#FBE9D7;border-color:#F0CFA7;color:#7A4710}
      .aviso-amarillo{background:#FBF4DC;border-color:#EFDD9C;color:#7A5410}
    </style>

        <form method="post" id="form-pago">
      <?= csrf_campo() ?>

      <div style="border-top:1px solid var(--line);padding-top:16px;margin-bottom:6px;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <strong style="font-size:.86rem">Datos del pago</strong>
        <?php if ($f['ocr_estado'] === 'procesado'): ?>
          <span class="tag" style="background:#e7f4ee;color:var(--accent)">leído por IA</span>
        <?php elseif ($f['ocr_estado'] === 'manual'): ?>
          <span class="tag">manual</span>
        <?php endif; ?>
        <?php if ($iaActiva && !$soloLectura): ?>
          <a class="btn gh" style="margin-left:auto;font-size:.8rem;padding:6px 12px"
             href="leer_ia.php?id=<?= (int) $f['id'] ?>">✨ Leer con IA</a>
        <?php endif; ?>
      </div>

      <?php $dis = $soloLectura ? 'disabled' : ''; ?>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:10px 0">
        <div>
          <label style="font-size:.8rem">Valor pagado (COP)</label>
          <input type="text" name="valor_pago" inputmode="numeric" <?= $dis ?>
                 value="<?= $f['valor_pago'] !== null ? e(number_format((float) $f['valor_pago'], 0, ',', '.')) : '' ?>"
                 style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit">
        </div>
        <div>
          <label style="font-size:.8rem">Banco / entidad</label>
          <input type="text" name="banco" <?= $dis ?> value="<?= e($f['banco'] ?? '') ?>"
                 style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit">
        </div>
        <div>
          <label style="font-size:.8rem">Fecha del pago</label>
          <input type="date" name="fecha_pago" <?= $dis ?> value="<?= e($f['fecha_pago'] ?? '') ?>"
                 style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit">
        </div>
        <div>
          <label style="font-size:.8rem">Referencia</label>
          <input type="text" name="referencia" <?= $dis ?> value="<?= e($f['referencia'] ?? '') ?>"
                 style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit">
        </div>
        <div>
          <label style="font-size:.8rem">RC (Recibo de caja)</label>
          <input type="text" name="rc" maxlength="60" <?= $dis ?> value="<?= e($rcActualPanel ?? '') ?>"
                 placeholder="N° de recibo de caja"
                 style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit">
          <?php if ($rcActualPanel !== ''): ?>
            <small style="color:var(--muted);font-size:.72rem">Vinculado a la factura. Cambiarlo se refleja en Pagados.</small>
          <?php endif; ?>
        </div>
      </div>

      <label style="font-size:.8rem;margin-top:6px">Notas internas</label>
      <textarea name="notas" rows="2" <?= $dis ?>
                style="width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit;resize:vertical"><?= e($f['notas'] ?? '') ?></textarea>

      <?php if (!$soloLectura): ?>
      <div class="acciones-sticky" style="display:flex;gap:9px;flex-wrap:wrap;position:fixed;bottom:18px;right:18px;background:#fff;padding:12px 14px;border:1px solid #d8d8d8;border-radius:12px;box-shadow:0 8px 28px -6px rgba(0,0,0,0.30);z-index:50">
        <button class="btn gh" type="submit" name="accion" value="guardar">Guardar</button>
        <button class="btn g <?= $nivel === 'verde' ? 'btn-pulse' : '' ?>" type="submit" name="accion" value="verificar" id="btn-verificar">
          <span class="btn-txt-normal">
            <?php if ($nivel === 'verde'): ?>✓ Confirmar y aplicar pago
            <?php elseif ($factSugerida || $yaAplicada): ?>✓ Marcar verificado
            <?php else: ?>✓ Verificar (sin aplicar)<?php endif; ?>
          </span>
          <span class="btn-txt-saldo" style="display:none">✓ Cubrir saldo y cerrar factura</span>
        </button>
        <button class="btn g btn-pulse" type="submit" name="accion" value="verificar_abono" id="btn-abono" style="display:none;background:#E98E0E;border-color:#C77509">
          ✓ Aplicar como abono parcial <span id="btn-abono-monto"></span>
        </button>
        <button class="btn r" type="submit" name="accion" value="rechazar">Rechazar</button>
      </div>
      <?php else: ?>
      <p style="font-size:.82rem;color:var(--muted);margin-top:16px">Tu rol es de consulta: puedes ver la información pero no modificarla.</p>
      <?php endif; ?>

      <p style="font-size:.8rem;color:var(--muted);margin:14px 0 0">
        Estado actual:
        <strong style="color:var(--ink)"><?= ucfirst($f['estado']) ?></strong>
        <?php if ($f['verificado_por']): ?>
          · por <?= e($f['verificado_por']) ?> el <?= e(date('d/m/Y H:i', strtotime($f['verificado_at']))) ?>
        <?php endif; ?>
      </p>
    </form>

        <!-- ===== Verificacion en BANCO (Fase 1) ===== -->
    <div class="banco-block">
      <div class="banco-h">
        Verificacion en banco
        <?php if ($banco_matches):
            $top = $banco_matches[0];
            $est = $top['_match']; ?>
          <span class="sem sem-<?= $est === 'referencia' ? 'verde' : ($est === 'valor_fecha' ? 'amarillo' : 'amarillo') ?>">
            <?= $est === 'referencia' ? 'Confirmado en banco'
              : ($est === 'valor_fecha' ? 'Probable (valor + fecha)'
              : 'Probable (mismo valor)') ?>
          </span>
        <?php else: ?>
          <span class="sem sem-gris">Aun no aparece</span>
        <?php endif; ?>
      </div>
      <?php if (!$banco_matches): ?>
        <div class="banco-vacio">
          No hay ingreso por <strong>$<?= number_format((float)($f['valor_pago'] ?? 0), 0, ',', '.') ?></strong>
          en los extractos cargados. Es posible que el banco aun no haya procesado el pago,
          o que el extracto del dia no se haya subido al sistema.
        </div>
      <?php else: ?>
        <div class="banco-lista">
          <?php foreach (array_slice($banco_matches, 0, 3) as $bm):
              $fmt = $bm['fecha_mov'] ? date('d/m/Y', strtotime($bm['fecha_mov'])) : '—'; ?>
            <div class="banco-row <?= $bm['_ya_usado'] ? 'usado' : '' ?>">
              <div class="banco-r1">
                <strong><?= e($fmt) ?></strong>
                <span class="banco-canal"><?= e($bm['canal'] ?: 'BANCO') ?></span>
                <span class="banco-valor">$<?= number_format((float) $bm['valor'], 0, ',', '.') ?></span>
              </div>
              <div class="banco-r2">
                <?= e(mb_substr((string) $bm['descripcion'], 0, 60)) ?>
                <?php if (!empty($bm['referencia'])): ?>
                  · Ref: <code><?= e($bm['referencia']) ?></code>
                <?php endif; ?>
              </div>
              <?php if ($bm['_ya_usado']): ?>
                <div class="banco-r3 aviso">Este ingreso ya fue vinculado a otro soporte (#<?= (int) $bm['soporte_id'] ?>).</div>
              <?php elseif ($bm['_match'] === 'referencia'): ?>
                <div class="banco-r3 ok">La referencia coincide con la del soporte.</div>
              <?php elseif ($bm['_match'] === 'valor_fecha'): ?>
                <div class="banco-r3">Mismo valor y fecha cercana (+/- 3 dias).</div>
              <?php else: ?>
                <div class="banco-r3">Mismo valor, fechas distintas.</div>
              <?php endif; ?>
              <?php $estaVinc = ((int) ($bm['soporte_id'] ?? 0) === (int) $f['id']); ?>
              <?php if ($estaVinc): ?>
                <div style="font-size:.8rem;color:#2E7D4F;font-weight:600;margin-top:6px">
                  &#10003; Vinculado a este soporte<?php if (!empty($bm['rc'])): ?> &middot; RC <strong><?= e($bm['rc']) ?></strong><?php endif; ?><?php if (!empty($bm['cuenta'])): ?> &middot; entr&oacute; a la cuenta <strong><?= e($bm['cuenta']) ?></strong><?php endif; ?>
                </div>
                <?php if (!$soloLectura): ?>
                <form method="post" style="margin-top:7px">
                  <?= csrf_campo() ?>
                  <input type="hidden" name="accion" value="desvincular_banco">
                  <input type="hidden" name="mov_id" value="<?= (int) $bm['id'] ?>">
                  <button class="btn r" type="submit" style="padding:6px 12px;font-size:.82rem">Desvincular</button>
                </form>
                <?php endif; ?>
              <?php elseif (empty($bm['_ya_usado']) && !$soloLectura): ?>
                <form method="post" style="display:flex;gap:6px;align-items:center;margin-top:8px;flex-wrap:wrap">
                  <?= csrf_campo() ?>
                  <input type="hidden" name="accion" value="enlazar_banco">
                  <input type="hidden" name="mov_id" value="<?= (int) $bm['id'] ?>">
                  <input type="text" name="rc" maxlength="60" placeholder="N&uacute;mero de recibo de caja (RC)" style="padding:6px 9px;border:1px solid #ccc;border-radius:7px;font:inherit;font-size:.8rem;max-width:200px">
                  <button class="btn g" type="submit" style="padding:6px 12px;font-size:.82rem">Enlazar a este soporte &#10003;</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php if (count($banco_matches) > 3): ?>
            <div class="banco-mas">Hay <?= count($banco_matches) - 3 ?> ingreso(s) mas con este mismo valor.</div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <style>
      .banco-block{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:18px;box-shadow:var(--shadow)}
      .banco-h{display:flex;align-items:center;justify-content:space-between;font-weight:800;font-size:.95rem;margin-bottom:12px}
      .sem-gris{background:#E5E5E5;color:#555}
      .banco-vacio{color:var(--text-2);font-size:.85rem;line-height:1.5;padding:8px 0}
      .banco-row{border:1px solid var(--line);border-radius:10px;padding:11px 13px;margin-bottom:8px;background:#FAFAFA}
      .banco-row.usado{opacity:.7;border-style:dashed}
      .banco-r1{display:flex;align-items:center;gap:10px;font-size:.86rem;margin-bottom:4px}
      .banco-r1 strong{color:var(--text)}
      .banco-canal{background:#EAEAF5;color:#555;padding:1px 7px;border-radius:5px;font-size:.7rem;font-weight:700;text-transform:uppercase}
      .banco-valor{margin-left:auto;font-weight:800;color:var(--text)}
      .banco-r2{font-size:.78rem;color:var(--text-2);line-height:1.4}
      .banco-r2 code{background:#EFEFEF;padding:1px 5px;border-radius:4px;font-size:.78rem}
      .banco-r3{font-size:.76rem;color:var(--text-2);margin-top:5px;font-style:italic}
      .banco-r3.ok{color:#2E7D4F;font-weight:600;font-style:normal}
      .banco-r3.aviso{color:#B3402F;font-weight:600;font-style:normal}
      .banco-mas{font-size:.76rem;color:var(--muted);text-align:center;padding-top:4px}
    </style>

    <?php if ($carteraOn): ?>
      <div class="cruce">
        <div class="cruce-h">
          Cruce con cartera
          <?php if ($nivel !== 'aplicado'): ?>
            <span class="sem sem-<?= $nivel ?>">
              <?= $nivel === 'verde' ? 'Alta confianza' : ($nivel === 'amarillo' ? 'Revisar' : 'Atención') ?>
            </span>
          <?php endif; ?>
        </div>
        <?php if ($nivel !== 'aplicado' && $nivelMsg !== ''): ?>
          <div class="sem-msg sem-msg-<?= $nivel ?>"><?= e($nivelMsg) ?></div>
        <?php endif; ?>
        <?php if ($yaAplicada): ?>
          <div class="cruce-aplicada">
            Aplicado a <strong><?= e($f['factura_aplicada_ref'] ?: '—') ?></strong>
            (<?= e($f['factura_aplicada_tabla']) ?>)
            <?php if ($f['factura_aplicada_por']): ?>
              · por <?= e($f['factura_aplicada_por']) ?>
              el <?= e(date('d/m/Y H:i', strtotime($f['factura_aplicada_at']))) ?>
            <?php endif; ?>
          </div>
        <?php elseif ($yaPagadas): $pg = $yaPagadas[0]; ?>
          <div class="cruce-vacio" style="color:var(--danger);font-weight:600">
            La factura <strong><?= e($pg['factura']) ?></strong> ya figura como <strong>PAGADA</strong>
            (<?= e($pg['_etiqueta']) ?> · <?= e($pg['nombre'] ?: '—') ?> ·
            $<?= number_format((float) $pg['valor'], 0, ',', '.') ?>).
            Posible pago duplicado — no se aplicará a ninguna factura.
          </div>
        <?php elseif (!$coincidencias): ?>
          <div class="cruce-vacio">
            No se encontró factura en cartera con
            <?= $f['numero_factura'] ? 'el número <strong>' . e($f['numero_factura']) . '</strong>' : 'los datos del soporte' ?>.
            Al verificar, el soporte queda registrado sin aplicar a una factura.
          </div>
        <?php else: ?>
          <div class="cruce-lista">
            <?php
            // Identificar la factura mas antigua entre las POR COBRAR (no pagadas).
            // La fecha de referencia es la de vencimiento si existe (afiliados),
            // si no la de emision (escolar, clientes).
            $idMasAntigua = null;
            $fechaMin = null;
            foreach ($coincidencias as $cc) {
                if (cartera_esta_pagada($cc['estado'])) { continue; }
                $fRef = $cc['fecha_venc'] ?? $cc['fecha'] ?? null;
                if (!$fRef) { continue; }
                if ($fechaMin === null || $fRef < $fechaMin) {
                    $fechaMin = $fRef;
                    $idMasAntigua = $cc['_tipo'] . ':' . $cc['id'];
                }
            }
            // Sincronizar chip "MAS ANTIGUA — SUGERIDA" con la preseleccion del sistema
            // (si el sistema escogio una factura por coincidencia en valor + antigua,
            // que el chip naranja apunte a esa misma para no confundir a Andrea)
            if ($factSugerida !== null) {
                $idMasAntigua = $factSugerida;
            }
            // Si hay 2 o mas por cobrar, vale la pena resaltar la mas vieja
            $totalPorCobrar = 0;
            foreach ($coincidencias as $cc) {
                if (!cartera_esta_pagada($cc['estado'])) { $totalPorCobrar++; }
            }
            $resaltarMasVieja = $totalPorCobrar >= 2;
            ?>
            <?php foreach ($coincidencias as $i => $c):
                $vsop  = $f['valor_pago'] !== null ? (float) $f['valor_pago'] : null;
                $vfac  = (float) $c['valor'];
                $pagada = cartera_esta_pagada($c['estado']);

                // === ABONOS: calcular saldo real de esta factura ===
                $saldoInfo  = null;
                $saldoFact  = (int) $vfac;
                $abonosPrev = 0;
                if (!$pagada) {
                    $saldoInfo = abono_saldo_factura($c['_tipo'], (int) $c['id']);
                    if ($saldoInfo !== null) {
                        $saldoFact  = (int) $saldoInfo['saldo'];
                        $abonosPrev = (int) $saldoInfo['num_abonos'];
                    }
                }
                // ¿Este soporte cubre exacto el saldo? (incluyendo casi-pago de hasta $10)
                $coincide   = $vsop !== null && abs($vsop - $saldoFact) < 1;
                $diferencia = $vsop !== null ? ($vsop - $saldoFact) : null;
                $esCasiPago = !$coincide && $diferencia !== null && abs($diferencia) >= 1 && abs($diferencia) <= 10;
                // ¿Es candidato a abono parcial?
                $esAbonoParcial = !$pagada && $vsop !== null && $vsop > 0 && $vsop < $saldoFact && !$esCasiPago;
                $saldoSiAplico  = $esAbonoParcial ? ($saldoFact - (int) $vsop) : 0;
                $esMasVieja = $resaltarMasVieja && ($c['_tipo'] . ':' . $c['id']) === $idMasAntigua;
                // Calcular dias de antiguedad para mostrar
                $fEmi  = !empty($c['fecha']) ? strtotime($c['fecha']) : null;
                $fVen  = !empty($c['fecha_venc']) ? strtotime($c['fecha_venc']) : null;
                $diasVen = $fVen !== null ? (int) floor((time() - $fVen) / 86400) : null;
                $diasEmi = $fEmi !== null ? (int) floor((time() - $fEmi) / 86400) : null;
            ?>
              <label class="cruce-item <?= $pagada ? 'is-pagada' : '' ?> <?= $esMasVieja ? 'es-mas-vieja' : '' ?>">
                <input type="radio" name="aplicar_factura"
                       value="<?= e($c['_tipo'] . ':' . $c['id']) ?>"
                       data-abono="<?= $esAbonoParcial ? '1' : '0' ?>"
                       data-valor-soporte="<?= (int) ($vsop ?? 0) ?>"
                       data-saldo-actual="<?= $saldoFact ?>"
                       data-saldo-si-aplico="<?= $saldoSiAplico ?>"
                       data-cubre-saldo="<?= ($coincide && $abonosPrev > 0) ? '1' : '0' ?>"
                       <?= ($soloLectura || $pagada) ? 'disabled' : '' ?>
                       <?= (($c['_tipo'] . ':' . $c['id']) === $factSugerida) ? 'checked' : '' ?>
                       form="form-pago">
                <div class="ci-cuerpo">
                  <div class="ci-top">
                    <span class="tag"><?= e($c['_etiqueta']) ?></span>
                    <strong><?= e($c['factura']) ?></strong>
                    <?php if ($c['_match'] === 'nit_valor'): ?>
                      <span class="ci-match">por NIT + valor</span>
                    <?php endif; ?>
                    <?php if ($esMasVieja): ?>
                      <span class="chip-vieja">Mas antigua &mdash; sugerida</span>
                    <?php endif; ?>
                  </div>
                  <div class="ci-datos">
                    <?= e($c['nombre'] ?: '—') ?>
                    <?php if (!empty($c['placa'])): ?> · Placa <?= e($c['placa']) ?><?php endif; ?>
                    · <span class="ci-valor">$<?= number_format($vfac, 0, ',', '.') ?></span>
                  </div>
                  <?php if ($esAbonoParcial): ?>
                    <div class="aviso-abono">
                      <strong>⚠ Abono parcial detectado</strong>
                      <span>Soporte $<?= number_format((float) $vsop, 0, ',', '.') ?> de saldo $<?= number_format($saldoFact, 0, ',', '.') ?> · quedaria saldo $<?= number_format($saldoSiAplico, 0, ',', '.') ?></span>
                    </div>
                  <?php elseif ($coincide && $abonosPrev > 0): ?>
                    <div class="aviso-saldo-cierre">
                      <strong>✓ Cubre el saldo restante</strong>
                      <span>Al aplicar, la factura quedara saldada y descargada de cartera.</span>
                    </div>
                  <?php endif; ?>
                  <div class="ci-estado">
                    <?php if ($pagada): ?>
                      <span class="pill p-ver">Ya pagada</span>
                    <?php else: ?>
                      <span class="pill p-pend">Por cobrar</span>
                      <?php if ($abonosPrev > 0): ?>
                        <span class="ci-cmp saldo">💧 Saldo: $<?= number_format($saldoFact, 0, ',', '.') ?> (<?= $abonosPrev ?> abono<?= $abonosPrev > 1 ? 's' : '' ?> previo<?= $abonosPrev > 1 ? 's' : '' ?>)</span>
                      <?php endif; ?>
                      <?php if ($vsop !== null): ?>
                        <?php if ($coincide): ?>
                          <span class="ci-cmp ok">✓ Valor coincide</span>
                        <?php elseif ($esCasiPago): ?>
                          <?php $dif = (int) round($diferencia); ?>
                          <?php if ($dif < 0): ?>
                            <span class="ci-cmp casipago">💡 Casi-pago: faltan $<?= number_format(abs($dif), 0, ',', '.') ?></span>
                          <?php else: ?>
                            <span class="ci-cmp casipago">💡 Casi-pago: sobran $<?= number_format($dif, 0, ',', '.') ?></span>
                          <?php endif; ?>
                        <?php else: ?>
                          <span class="ci-cmp dif">Δ Soporte $<?= number_format($vsop, 0, ',', '.') ?></span>
                        <?php endif; ?>
                      <?php endif; ?>
                      <?php if ($diasVen !== null): ?>
                        <span class="ci-cmp dias"><?= $diasVen > 0 ? 'Vencida hace ' . $diasVen . ' d&iacute;as' : ($diasVen === 0 ? 'Vence hoy' : 'Vence en ' . abs($diasVen) . ' d&iacute;as') ?></span>
                      <?php elseif ($diasEmi !== null): ?>
                        <span class="ci-cmp dias">Emitida hace <?= $diasEmi ?> d&iacute;as</span>
                      <?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
              </label>
            <?php endforeach; ?>
            <?php if (!$soloLectura): ?>
              <label class="cruce-no">
                <input type="radio" name="aplicar_factura" value="" form="form-pago"
                       <?= $factSugerida === null ? 'checked' : '' ?>>
                No aplicar a ninguna factura
              </label>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    
  </div>
</div>

<style>
  .cruce{border:1px solid var(--line);border-radius:11px;margin-bottom:18px;overflow:hidden}
  .cruce-h{background:#FAF9F6;padding:11px 15px;font-weight:700;font-size:.82rem;
    text-transform:uppercase;letter-spacing:.05em;color:var(--ink-soft);border-bottom:1px solid var(--line)}
  .cruce-vacio,.cruce-aplicada{padding:14px 15px;font-size:.88rem;color:var(--text-2)}
  .cruce-aplicada{background:#E4F2E9;color:var(--accent-d)}
  .cruce-lista{padding:8px}
  .cruce-item{display:flex;gap:11px;align-items:flex-start;padding:11px;border:1px solid var(--line);
    border-radius:10px;margin-bottom:7px;cursor:pointer;transition:border-color .12s,background .12s}
  .cruce-item:hover{border-color:var(--brand);background:#FDF8F0}
  .cruce-item input{margin-top:3px}
  .cruce-item.is-pagada{opacity:.6;cursor:not-allowed}
  .ci-cuerpo{flex:1;min-width:0}
  .ci-top{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px}
  .ci-match{font-size:.72rem;color:var(--brand-d);background:var(--brand-soft);padding:1px 7px;border-radius:5px;font-weight:600}
  .ci-datos{font-size:.86rem;color:var(--text-2);margin-bottom:5px}
  .ci-valor{font-weight:700;color:var(--text)}
  .ci-estado{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
  .ci-cmp{font-size:.76rem;font-weight:700}
  .ci-cmp.ok{color:var(--accent-d)}
  .ci-cmp.dif{color:var(--amber)}
  .cruce-h{display:flex;align-items:center;justify-content:space-between;gap:10px}
  .sem{font-size:.7rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;
    padding:3px 10px;border-radius:20px}
  .sem-verde{background:#E4F2E9;color:var(--accent-d)}
  .sem-amarillo{background:#FBF2E2;color:var(--amber)}
  .sem-rojo{background:#F9E7E4;color:var(--danger)}
  .sem-msg{padding:10px 15px;font-size:.85rem;font-weight:500;border-bottom:1px solid var(--line)}
  .sem-msg-verde{background:#F2FAF5;color:var(--accent-d)}
  .sem-msg-amarillo{background:#FEFBF3;color:#8A5A08}
  .sem-msg-rojo{background:#FDF4F2;color:var(--danger)}
  .btn-pulse{box-shadow:0 0 0 0 rgba(30,122,69,.5);animation:pulso 1.8s infinite}
  @keyframes pulso{0%{box-shadow:0 0 0 0 rgba(30,122,69,.45)}70%{box-shadow:0 0 0 10px rgba(30,122,69,0)}100%{box-shadow:0 0 0 0 rgba(30,122,69,0)}}
  .cruce-no{display:flex;align-items:center;gap:9px;padding:9px 11px;font-size:.86rem;
    color:var(--muted);cursor:pointer;border-radius:9px}
  .cruce-no:hover{background:#FAF9F6}
  .cruce-aviso{background:#FBF2E2;color:var(--amber);padding:11px 14px;border-radius:9px;
    margin-bottom:16px;font-size:.88rem;font-weight:600}
  @media(max-width:760px){.grid2{grid-template-columns:1fr !important}}

      .cruce-item.es-mas-vieja{border-color:#E98E0E;background:#FFF8EE;box-shadow:0 0 0 1px #E98E0E}
      .chip-vieja{display:inline-block;background:#E98E0E;color:#fff;font-size:.7rem;font-weight:700;padding:2px 7px;border-radius:4px;letter-spacing:.02em;text-transform:uppercase}
      .ci-cmp.dias{color:#7A5410;background:#FBF4DC;padding:1px 7px;border-radius:4px;font-size:.78rem}
      .ci-cmp.casipago{color:#7A4710;background:#FFE8C7;padding:1px 7px;border-radius:4px;font-size:.78rem;font-weight:700;border:1px solid #F0CFA7}
      .ci-cmp.saldo{color:#385498;background:#E5EAF5;padding:1px 7px;border-radius:4px;font-size:.78rem;font-weight:700;border:1px solid #C9D4EA}
      .aviso-abono{background:#FFF4DC;border:1px solid #F0CFA7;border-radius:8px;padding:8px 12px;margin:8px 0;font-size:.82rem;color:#7A4710;display:flex;flex-direction:column;gap:3px}
      .aviso-abono strong{color:#7A2F10;font-size:.85rem}
      .aviso-abono span{color:#7A4710}
      .aviso-saldo-cierre{background:#E5F3E5;border:1px solid #B7DFC0;border-radius:8px;padding:8px 12px;margin:8px 0;font-size:.82rem;color:#2E5C3A;display:flex;flex-direction:column;gap:3px}
      .aviso-saldo-cierre strong{color:#1F4A2A;font-size:.85rem}
    </style>

<script>
(function() {
  // Maneja el cambio dinamico de botones cuando Andrea selecciona un radio
  var btnVerificar = document.getElementById('btn-verificar');
  var btnAbono     = document.getElementById('btn-abono');
  var btnAbonoTxt  = document.getElementById('btn-abono-monto');
  if (!btnVerificar || !btnAbono) { return; }

  var radios = document.querySelectorAll('input[name="aplicar_factura"]');
  if (!radios.length) { return; }

  function formatoPesos(n) {
    return '$' + Number(n).toLocaleString('es-CO');
  }

  function actualizarBotones() {
    var seleccionado = null;
    for (var i = 0; i < radios.length; i++) {
      if (radios[i].checked) { seleccionado = radios[i]; break; }
    }

    var txtNormal = btnVerificar.querySelector('.btn-txt-normal');
    var txtSaldo  = btnVerificar.querySelector('.btn-txt-saldo');

    // Por defecto: boton normal visible, abono oculto
    if (txtNormal) txtNormal.style.display = '';
    if (txtSaldo)  txtSaldo.style.display  = 'none';
    btnAbono.style.display = 'none';

    if (!seleccionado || !seleccionado.value) { return; }

    var esAbono     = seleccionado.dataset.abono === '1';
    var cubreSaldo  = seleccionado.dataset.cubreSaldo === '1';
    var valorSop    = parseInt(seleccionado.dataset.valorSoporte, 10) || 0;

    if (esAbono && valorSop > 0) {
      // Caso: abono parcial -> mostrar boton naranja, ocultar el de verificar
      btnVerificar.style.display = 'none';
      btnAbono.style.display = '';
      btnAbonoTxt.textContent = '(' + formatoPesos(valorSop) + ')';
    } else if (cubreSaldo) {
      // Caso: el soporte cubre el saldo restante exacto (factura con abonos previos)
      btnVerificar.style.display = '';
      if (txtNormal) txtNormal.style.display = 'none';
      if (txtSaldo)  txtSaldo.style.display  = '';
    } else {
      // Caso normal: boton estandar visible
      btnVerificar.style.display = '';
    }
  }

  // Ejecutar al cargar y cuando cambien los radios
  actualizarBotones();
  for (var i = 0; i < radios.length; i++) {
    radios[i].addEventListener('change', actualizarBotones);
  }
})();
</script>

<?php require __DIR__ . '/footer.php'; ?>
