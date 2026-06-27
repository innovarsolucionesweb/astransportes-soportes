<?php
/**
 * bancos.php — Cuadre de bancos (Parte 2: persistencia + gestión).
 *
 * - Sube extracto Bancolombia PDF → se guarda en BD (anti-duplicado por hash).
 * - Historial de extractos subidos con su avance.
 * - Vista del extracto: tabla tipo extracto con campos de gestión por ingreso
 *   (NIT/Nombre, RC, Observación, Estado) y reclasificación de movimientos.
 */
require_once __DIR__ . '/auth.php';
requiere_gestion();
require_once __DIR__ . '/../includes/conciliacion.php';

$titulo = 'Cuadre de bancos';
$u      = usuario_actual();
$err    = '';

/* ---------- POST: subir extracto ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['extracto'])) {
    if (!verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } elseif (empty($_FILES['extracto']['tmp_name'])) {
        $err = 'Selecciona el archivo PDF del extracto.';
    } elseif (mime_content_type($_FILES['extracto']['tmp_name']) !== 'application/pdf') {
        $err = 'El archivo debe ser un PDF.';
    } else {
        $tmp  = $_FILES['extracto']['tmp_name'];
        $hash = conc_hash_archivo($tmp);
        $ya   = conc_extracto_por_hash($hash);
        if ($ya) {
            redir('bancos.php?id=' . (int) $ya['id'] . '&dup=1');
        }
        try {
            $res   = conc_procesar_pdf($tmp);
            $extId = conc_guardar_extracto($res, $hash, $_FILES['extracto']['name'] ?? 'extracto.pdf', $u['nombre']);
            redir('bancos.php?id=' . $extId . '&ok=1');
        } catch (RuntimeException $e) {
            $err = $e->getMessage();
        }
    }
}

/* ---------- POST: guardar gestión de movimientos ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'guardar_gestion') {
    if (!verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $extId    = (int) ($_POST['extracto_id'] ?? 0); $ctaPost = preg_replace('/\D/','',(string)($_POST['cuenta'] ?? '')); $volverA = $ctaPost !== '' ? 'bancos.php?cuenta=' . $ctaPost : 'bancos.php?id=' . $extId;
        $excluir  = (int) ($_POST['excluir'] ?? 0);
        $estadosOk = ['pendiente', 'realizado', 'sin_identificar', 'sin_novedades'];

        $st = db()->prepare(
            'UPDATE extracto_movs SET
                nit_nombre = :nn, placa = :pl, rc = :rc, observacion = :ob, estado_gestion = :eg,
                cartera_tipo = :ct,
                gestionado_por = :gp, gestionado_at = :ga
             WHERE id = :id AND es_ingreso = 1'
        );
        foreach (($_POST['m'] ?? []) as $movId => $c) {
            $eg = in_array($c['estado'] ?? '', $estadosOk, true) ? $c['estado'] : 'pendiente';
$ct = in_array($c['cartera_tipo'] ?? '', ['escolar', 'afiliados', 'clientes'], true) ? $c['cartera_tipo'] : null;
            $nn = limpiar((string) ($c['nit'] ?? ''), 180);
            $pl = strtoupper(limpiar((string) ($c['placa'] ?? ''), 10));
            $rc = limpiar((string) ($c['rc'] ?? ''), 60);
            $ob = limpiar((string) ($c['obs'] ?? ''), 500);
            $tocado = ($eg !== 'pendiente' || $nn !== '' || $pl !== '' || $rc !== '' || $ob !== '');
            $st->execute([
                ':nn' => $nn !== '' ? $nn : null,
                ':pl' => $pl !== '' ? $pl : null,
                ':rc' => $rc !== '' ? $rc : null,
                ':ob' => $ob !== '' ? $ob : null,
                ':eg' => $eg,
                ':ct' => $ct,
                ':gp' => $tocado ? $u['nombre'] : null,
                ':ga' => $tocado ? date('Y-m-d H:i:s') : null,
                ':id' => (int) $movId,
            ]);
        }
        // --- Fase 1: factura seleccionada por movimiento (solo fija la referencia) ---
        $cambiarFac = (int) ($_POST['cambiar_factura'] ?? 0);
        foreach (($_POST['m'] ?? []) as $movId => $c) {
            if ((int) $movId === $cambiarFac) { continue; }
            $facSel = trim((string) ($c['factura'] ?? ''));
            if ($facSel === '' || substr_count($facSel, ':') < 2) { continue; }
            [$fTipo, $fId, $fRef] = explode(':', $facSel, 3);
            $mapTipo = ['afiliado' => 'afiliados', 'afiliados' => 'afiliados', 'escolar' => 'escolar', 'escolares' => 'escolar', 'cliente' => 'clientes', 'clientes' => 'clientes'];
            $fTipo = $mapTipo[strtolower(trim($fTipo))] ?? '';
            $fId   = (int) $fId;
            $fRef  = limpiar($fRef, 120);
            if ($fTipo === '' || $fId <= 0) { continue; }
            db()->prepare(
                'UPDATE extracto_movs
                    SET factura_aplicada_tabla = :ft, factura_aplicada_id = :fi,
                        factura_aplicada_ref = :fr, factura_aplicada_at = :fa,
                        factura_aplicada_por = :fp
                  WHERE id = :id'
            )->execute([
                ':ft' => $fTipo, ':fi' => $fId, ':fr' => $fRef !== '' ? $fRef : null,
                ':fa' => date('Y-m-d H:i:s'), ':fp' => $u['nombre'], ':id' => (int) $movId,
            ]);
        }
        if ($cambiarFac > 0) {
            db()->prepare(
                'UPDATE extracto_movs SET factura_aplicada_tabla = NULL, factura_aplicada_id = NULL,
                        factura_aplicada_ref = NULL, factura_aplicada_at = NULL, factura_aplicada_por = NULL
                 WHERE id = :m'
            )->execute([':m' => $cambiarFac]);
        }

        if ($excluir > 0) {
            db()->prepare(
                'UPDATE extracto_movs SET es_ingreso = 0, estado_gestion = "no_aplica"
                 WHERE id = :id'
            )->execute([':id' => $excluir]);
        }

        // Vincular movimiento <-> soporte subido por el cliente
        $vincular = trim((string) ($_POST['vincular'] ?? ''));
        if ($vincular !== '' && strpos($vincular, ':') !== false) {
            [$vMov, $vSop] = array_map('intval', explode(':', $vincular, 2));
            $chk = db()->prepare('SELECT COUNT(*) FROM extracto_movs WHERE soporte_id = :s');
            $chk->execute([':s' => $vSop]);
            $sopUsado = (int) $chk->fetchColumn() > 0;
            if ($sopUsado) {
                redir($volverA . '&e=sopusado');
            }
            if ($vMov > 0 && $vSop > 0) {
                $sp = db()->prepare('SELECT nombre_estudiante, numero_factura FROM pagos WHERE id = :s LIMIT 1');
                $sp->execute([':s' => $vSop]);
                $spF = $sp->fetch();
                $nom = $spF ? trim((string) ($spF['nombre_estudiante'] ?: $spF['numero_factura'])) : '';
                db()->prepare(
                    'UPDATE extracto_movs SET soporte_id = :s,
                            nit_nombre = COALESCE(nit_nombre, :n)
                     WHERE id = :m'
                )->execute([
                    ':s' => $vSop, ':n' => $nom !== '' ? $nom : null,
                    ':m' => $vMov,
                ]);
            }
        }
        $desvincular = (int) ($_POST['desvincular'] ?? 0);
        if ($desvincular > 0) {
            db()->prepare('UPDATE extracto_movs SET soporte_id = NULL WHERE id = :m')
                ->execute([':m' => $desvincular]);
        }
        redir($volverA . '&g=1');
    }
}

/* ---------- POST: reclasificar egreso como ingreso ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'reclasificar') {
    if (verificar_csrf()) {
        $extId = (int) ($_POST['extracto_id'] ?? 0); $ctaPost = preg_replace('/\D/','',(string)($_POST['cuenta'] ?? '')); $volverA = $ctaPost !== '' ? 'bancos.php?cuenta=' . $ctaPost : 'bancos.php?id=' . $extId;
        $movId = (int) ($_POST['mov_id'] ?? 0);
        $st = db()->prepare('SELECT valor FROM extracto_movs WHERE id = :id LIMIT 1');
        $st->execute([':id' => $movId]);
        if ($fila = $st->fetch()) {
            $cl = conc_clasificar(abs((float) $fila['valor']));
            db()->prepare(
                'UPDATE extracto_movs SET es_ingreso = 1, estado_gestion = "pendiente",
                        nivel = :n, motivo = :m
                 WHERE id = :id'
            )->execute([':n' => $cl['nivel'], ':m' => $cl['motivo'], ':id' => $movId]);
        }
        redir($volverA . '&g=1');
    }
}

/* ---------- Datos para render ---------- */
$verId    = (int) ($_GET['id'] ?? 0);
$extracto = $verId > 0 ? conc_cargar_extracto($verId) : null;
$movs     = $extracto ? conc_cargar_movs($verId) : [];
$lista    = $extracto ? [] : conc_listar_extractos(); $verCuenta = preg_replace('/\D/', '', (string)($_GET['cuenta'] ?? '')); if ($verCuenta !== '') { $stCta = db()->prepare('SELECT m.* FROM extracto_movs m JOIN extractos e ON e.id = m.extracto_id WHERE e.cuenta = :c ORDER BY m.fecha_mov ASC, m.id ASC'); $stCta->execute([':c' => $verCuenta]); $movs = $stCta->fetchAll(); $stCtaE = db()->prepare('SELECT * FROM extractos WHERE cuenta = :c ORDER BY id DESC LIMIT 1'); $stCtaE->execute([':c' => $verCuenta]); $extracto = $stCtaE->fetch() ?: null; $lista = []; }

/* ---------- Buscador global de movimientos (portada) ---------- */
$busqueda   = trim((string) ($_GET['q'] ?? ''));
$resultados = [];
if (!$extracto && $busqueda !== '') {
    $like   = '%' . $busqueda . '%';
    $digits = preg_replace('/[^0-9]/', '', $busqueda);
    $cond = ['m.nit_nombre LIKE :q1', 'm.descripcion LIKE :q2', 'm.referencia LIKE :q3', 'm.placa LIKE :q4', 'm.observacion LIKE :q5', 'm.factura_aplicada_ref LIKE :q6'];
    $par  = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like, ':q5' => $like, ':q6' => $like];
    if ($digits !== '') { $cond[] = 'CAST(ABS(m.valor) AS UNSIGNED) LIKE :qv'; $par[':qv'] = '%' . $digits . '%'; }
    $sqlB = 'SELECT m.*, e.cuenta AS e_cuenta, e.archivo_nombre AS e_archivo FROM extracto_movs m JOIN extractos e ON e.id = m.extracto_id WHERE ' . implode(' OR ', $cond) . ' ORDER BY m.fecha_mov DESC, m.id DESC LIMIT 300';
    $stB = db()->prepare($sqlB);
    $stB->execute($par);
    $resultados = $stB->fetchAll();
}

$ingresos = array_values(array_filter($movs, fn($m) => (int) $m['es_ingreso'] === 1));
$egresos  = array_values(array_filter($movs, fn($m) => (int) $m['es_ingreso'] === 0));
$resumen  = ['verde' => 0, 'amarillo' => 0, 'rojo' => 0];
$gestionados = 0;
foreach ($ingresos as $in) {
    if (isset($resumen[$in['nivel']])) { $resumen[$in['nivel']]++; }
    $trabajada = $in['estado_gestion'] !== 'pendiente'
              || $in['nit_nombre'] !== null || $in['rc'] !== null || $in['observacion'] !== null;
    if ($trabajada) { $gestionados++; }
}

/* ---------- Cruce con soportes subidos (precarga) ---------- */
$poolSoportes = [];   // valor -> [soportes]
$vinculados   = [];   // soporte_id -> resumen
if ($extracto && $ingresos) {
    $vals = array_values(array_unique(array_map(fn($i) => (string) (float) $i['valor'], $ingresos)));
    $ph   = implode(',', array_fill(0, count($vals), '?'));
    $st   = db()->prepare(
        "SELECT id, tipo, nombre_estudiante, numero_factura, valor_pago, fecha_pago,
                banco, estado, referencia, ocr_json
         FROM pagos WHERE valor_pago IN ($ph)"
    );
    $st->execute($vals);
    foreach ($st->fetchAll() as $sp) {
        $poolSoportes[(string) (float) $sp['valor_pago']][] = $sp;
    }

    $ids = array_values(array_filter(array_map(fn($i) => (int) ($i['soporte_id'] ?? 0), $ingresos)));
    if ($ids) {
        $ph2 = implode(',', array_fill(0, count($ids), '?'));
        $st2 = db()->prepare(
            "SELECT id, tipo, nombre_estudiante, numero_factura, valor_pago, estado
             FROM pagos WHERE id IN ($ph2)"
        );
        $st2->execute($ids);
        foreach ($st2->fetchAll() as $sp) {
            $sp['etiq'] = trim((string) ($sp['nombre_estudiante'] ?: $sp['numero_factura'] ?: $sp['tipo']));
            $vinculados[(int) $sp['id']] = $sp;
        }
    }
}

/* Asignación de candidatos en dos pasadas:
   1) match por REFERENCIA: el soporte se asigna a ESE movimiento y se consume.
   2) match por valor+fecha: solo soportes libres; si uno sirve a varios
      movimientos iguales, se marca como ambiguo. Los ya vinculados (en
      cualquier extracto) nunca se ofrecen. */
$candidatosPorMov = [];
if ($extracto && $ingresos) {
    $consumidos = [];
    foreach (db()->query('SELECT DISTINCT soporte_id FROM extracto_movs WHERE soporte_id IS NOT NULL') as $rC) {
        $consumidos[(int) $rC['soporte_id']] = true;
    }

    $crudos = [];
    foreach ($ingresos as $in) {
        if ((int) ($in['soporte_id'] ?? 0) > 0) { continue; }
        $pool = $poolSoportes[(string) (float) $in['valor']] ?? [];
        $pool = array_values(array_filter($pool, fn($sp) => !isset($consumidos[(int) $sp['id']])));
        $crudos[(int) $in['id']] = conc_candidatos_soporte($in, $pool);
    }

    // Pasada 1: referencia consume
    foreach ($crudos as $mid => $lista) {
        foreach ($lista as $c) {
            if ($c['match'] === 'referencia' && !isset($consumidos[(int) $c['id']])) {
                $candidatosPorMov[$mid][] = $c;
                $consumidos[(int) $c['id']] = true;
            }
        }
    }
    // Pasada 2: valor+fecha de los libres, con conteo de ambigüedad
    $usos = [];
    foreach ($crudos as $mid => $lista) {
        if (!empty($candidatosPorMov[$mid])) { continue; }
        foreach ($lista as $c) {
            if ($c['match'] === 'valor_fecha' && !isset($consumidos[(int) $c['id']])) {
                $usos[(int) $c['id']] = ($usos[(int) $c['id']] ?? 0) + 1;
            }
        }
    }
    foreach ($crudos as $mid => $lista) {
        if (!empty($candidatosPorMov[$mid])) { continue; }
        foreach ($lista as $c) {
            $cid = (int) $c['id'];
            if ($c['match'] === 'valor_fecha' && !isset($consumidos[$cid])) {
                $c['ambiguo'] = ($usos[$cid] ?? 0) > 1;
                $candidatosPorMov[$mid][] = $c;
            }
        }
    }
}

require __DIR__ . '/header.php';
?>

<?php if (!$extracto): ?>
  <!-- ================= PORTADA: subir + historial ================= -->
  <h1>Cuadre de bancos</h1>
<?php $ctasV=[]; foreach($lista as $lx){ if(!empty($lx['cuenta'])) $ctasV[$lx['cuenta']]=1; } if($ctasV){ echo '<div class="ver-cuentas" style="background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:12px;margin:10px 0;font-weight:600">Ver consolidado por cuenta: '; foreach(array_keys($ctasV) as $cta){ echo '<a class="btn chico" href="bancos.php?cuenta='.e($cta).'" style="margin-left:6px;font-weight:600">Cuenta '.e($cta).'</a>'; } echo '</div>'; } ?>
  <!-- ============ Buscador global de movimientos ============ -->
  <form method="get" class="buscador-bancos" style="background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:12px;margin:10px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <input type="text" name="q" value="<?= e($busqueda) ?>" placeholder="Buscar en TODOS los movimientos: NIT, nombre, descripcion, referencia, valor..." style="flex:1;min-width:240px;padding:9px 12px;border:1px solid #ccc;border-radius:8px">
    <button class="btn" type="submit">Buscar</button>
    <?php if ($busqueda !== ''): ?><a class="btn chico" href="bancos.php" style="font-weight:600">Limpiar</a><?php endif; ?>
  </form>
  <?php if ($busqueda !== ''): ?>
  <div class="panel" style="margin:10px 0">
    <div class="panel-h" style="padding:10px 12px;font-weight:700">Resultados para &laquo;<?= e($busqueda) ?>&raquo; &mdash; <?= count($resultados) ?> movimiento(s)</div>
    <?php if (!$resultados): ?>
      <p style="padding:14px;color:var(--muted)">No se encontraron movimientos con ese criterio.</p>
    <?php else: ?>
      <div class="tabla-scroll">
      <table>
        <thead><tr><th>Fecha</th><th>Descripcion</th><th>NIT / Nombre</th><th class="right">Valor</th><th>Cuenta</th><th>Estado</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($resultados as $r): ?>
          <tr>
            <td style="white-space:nowrap"><?= e(date('d/m/Y', strtotime($r['fecha_mov']))) ?></td>
            <td><?= e($r['descripcion']) ?><?php if (!empty($r['canal'])): ?> <small class="canal"><?= e($r['canal']) ?></small><?php endif; ?></td>
            <td><?= ($r['nit_nombre'] !== null && $r['nit_nombre'] !== '') ? e($r['nit_nombre']) : '<span style="color:var(--muted)">&mdash;</span>' ?></td>
            <td class="right" style="white-space:nowrap;font-weight:700;color:<?= ((int) $r['es_ingreso']) === 1 ? '#137333' : '#b00020' ?>"><?= ((int) $r['es_ingreso']) === 1 ? '+' : '-' ?>$<?= number_format(abs((float) $r['valor']), 0, ',', '.') ?></td>
            <td style="white-space:nowrap"><?= e($r['e_cuenta']) ?></td>
            <td><?= e($r['estado_gestion']) ?></td>
            <td><a class="btn chico" href="bancos.php?cuenta=<?= e($r['e_cuenta']) ?>#mov-<?= (int) $r['id'] ?>">Ver</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <p class="lead">Sube el extracto del banco. El sistema separa los ingresos, marca cuáles parecen pagos de afiliación y guarda el cuadre para que cartera lo gestione.</p>

  <?php if ($err): ?><div class="aviso mal"><?= e($err) ?></div><?php endif; ?>

  <form method="post" enctype="multipart/form-data" class="subir panel">
    <?= csrf_campo() ?>
    <div class="subir-in">
      <div>
        <strong>Extracto bancario (PDF)</strong>
        <p>Extracto Bancolombia en PDF, como lo descarga cartera de la sucursal virtual.</p>
      </div>
      <div class="subir-acc">
        <input type="file" name="extracto" accept="application/pdf" required>
        <button class="btn" type="submit">Analizar y guardar</button>
      </div>
    </div>
  </form>

  <details class="panel"><summary class="panel-h" style="cursor:pointer">Extractos subidos (clic para ver historial)</summary>
    <div class="tabla-scroll">
    <table>
      <thead>
        <tr><th>Subido</th><th>Archivo</th><th>Cuenta</th><th>Ingresos</th><th>Avance</th><th>Por</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($lista as $ex): ?>
        <tr>
          <td style="white-space:nowrap"><?= e(date('d/m/Y H:i', strtotime($ex['created_at']))) ?></td>
          <td><?= e($ex['archivo_nombre']) ?></td>
          <td><?= e($ex['cuenta'] ?: '—') ?></td>
          <td>
            <span class="mini verde"><?= (int) $ex['n_verde'] ?></span>
            <span class="mini amarillo"><?= (int) $ex['n_amarillo'] ?></span>
            <span class="mini rojo"><?= (int) $ex['n_rojo'] ?></span>
          </td>
          <td><?= (int) $ex['gestionados'] ?> / <?= (int) $ex['total_ingresos'] ?> gestionados</td>
          <td><?= e($ex['subido_por']) ?></td>
          <td><a class="btn gh chico" href="bancos.php?id=<?= (int) $ex['id'] ?>">Abrir</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$lista): ?>
        <tr><td colspan="7" class="vacio">Aún no se ha subido ningún extracto.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>
  </details>
<?php else: ?>
  <!-- ================= DETALLE DEL EXTRACTO ================= -->
  <p><a href="bancos.php" style="color:var(--brand-d);text-decoration:none;font-weight:600">← Volver a extractos</a></p>
  <h1>Cuadre · <?= e($extracto['archivo_nombre']) ?></h1>
  <p class="lead">Subido el <?= e(date('d/m/Y H:i', strtotime($extracto['created_at']))) ?> por <?= e($extracto['subido_por']) ?></p>

  <?php if (isset($_GET['dup'])): ?>
    <div class="aviso info">Este extracto ya había sido subido — se abrió el cuadre existente para no duplicar movimientos.</div>
  <?php endif; ?>
  <?php if (isset($_GET['g'])): ?>
    <div class="aviso bien">Gestión guardada.</div>
  <?php endif; ?>
  <?php if (($_GET['e'] ?? '') === 'sopusado'): ?>
    <div class="aviso info">Ese soporte ya está vinculado a otro movimiento — no se puede vincular dos veces.</div>
  <?php endif; ?>
  <?php if (isset($_GET['ok'])): ?>
    <div class="aviso bien">Extracto analizado y guardado. Ya puedes gestionar los ingresos.</div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat"><span class="l">Afiliación clara</span><span class="n" style="color:var(--accent)"><?= $resumen['verde'] ?></span></div>
    <div class="stat"><span class="l">Probable afiliación</span><span class="n" style="color:var(--amber)"><?= $resumen['amarillo'] ?></span></div>
    <div class="stat"><span class="l">Otros ingresos</span><span class="n" style="color:var(--danger)"><?= $resumen['rojo'] ?></span></div>
    <div class="stat"><span class="l">Gestionados</span><span class="n"><?= $gestionados ?> / <?= count($ingresos) ?></span></div>
  </div>

  <div class="ext-cab">
    <div class="ext-cab-marca">
      <span class="ext-logo">Bancolombia</span>
      <span class="ext-flag"><i class="f-am"></i><i class="f-az"></i><i class="f-ro"></i></span>
    </div>
    <div class="ext-cab-datos">
      <div><span>Empresa</span><strong>ASOCIACIÓN DE TRANSPORTADORES ESPECIALES</strong></div>
      <?php if ($extracto['cuenta']): ?><div><span>Cuenta de Ahorros</span><strong><?= e($extracto['cuenta']) ?></strong></div><?php endif; ?>
      <?php if ($extracto['nit']): ?><div><span>NIT</span><strong><?= e($extracto['nit']) ?></strong></div><?php endif; ?>
      <?php if ($extracto['saldo']): ?><div><span>Saldo Total</span><strong>$<?= e($extracto['saldo']) ?></strong></div><?php endif; ?>
      <?php if ($extracto['fecha_consulta']): ?><div><span>Fecha consulta</span><strong><?= e($extracto['fecha_consulta']) ?></strong></div><?php endif; ?>
    </div>
  </div>

  <form method="post" id="form-gestion">
    <?= csrf_campo() ?>
    <input type="hidden" name="accion" value="guardar_gestion">
    <input type="hidden" name="cuenta" value="<?= e($verCuenta ?? '') ?>">
    <input type="hidden" name="extracto_id" value="<?= (int) $extracto['id'] ?>">

    <div class="panel">
      <div class="panel-h pg">
        <span>Ingresos (<?= count($ingresos) ?>)</span>
        <button class="btn g chico" type="submit">💾 Guardar gestión</button>
      </div>
      <div class="filtros-mov" id="filtrosMov" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:8px 0">
        <label style="font-size:12px;color:var(--muted)">Desde <input type="date" id="fMovDesde" class="inp" style="max-width:150px"></label>
        <label style="font-size:12px;color:var(--muted)">Hasta <input type="date" id="fMovHasta" class="inp" style="max-width:150px"></label>
        <input type="number" id="fMovMin" class="inp" placeholder="Valor min" min="0" style="max-width:120px">
        <input type="number" id="fMovMax" class="inp" placeholder="Valor max" min="0" style="max-width:120px">
        <button type="button" class="btn chico" id="fMovLimpiar">Limpiar</button>
        <span id="fMovCuenta" style="font-size:12px;color:var(--muted);margin-left:auto"></span>
      </div>
      <script>
      document.addEventListener('DOMContentLoaded', function(){
        var d=document.getElementById('fMovDesde'),h=document.getElementById('fMovHasta'),
            mn=document.getElementById('fMovMin'),mx=document.getElementById('fMovMax'),
            lp=document.getElementById('fMovLimpiar'),ct=document.getElementById('fMovCuenta');
        if(!d) return;
        var filas=[].slice.call(document.querySelectorAll('tr.md[data-mid]'));
        function ap(){
          var fd=d.value,fh=h.value,
              vn=mn.value!==''?parseFloat(mn.value):null,
              vx=mx.value!==''?parseFloat(mx.value):null,vis=0;
          filas.forEach(function(md){
            var f=md.getAttribute('data-fecha'),v=parseFloat(md.getAttribute('data-valor')),ok=true;
            if(fd&&f<fd)ok=false;
            if(fh&&f>fh)ok=false;
            if(vn!==null&&v<vn)ok=false;
            if(vx!==null&&v>vx)ok=false;
            md.style.display=ok?'':'none';
            var mg=document.querySelector('tr.mg[data-mid="'+md.getAttribute('data-mid')+'"]');
            if(mg)mg.style.display=ok?'':'none';
            if(ok)vis++;
          });
          ct.textContent=vis+' de '+filas.length;
        }
        [d,h,mn,mx].forEach(function(el){
          el.addEventListener('input',ap);
          el.addEventListener('keydown',function(e){if(e.key==='Enter')e.preventDefault();});
        });
        lp.addEventListener('click',function(){d.value='';h.value='';mn.value='';mx.value='';ap();});
        ap();
      });
      </script>
      <div class="tabla-scroll">
      <table class="t-gestion">
        <thead class="ext-thead">
          <tr>
            <th>FECHA</th><th>DESCRIPCIÓN</th><th>REFERENCIA / NOMBRE</th>
            <th class="right">VALOR</th><th>CLASIFICACIÓN</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($ingresos as $in): $mid = (int) $in['id']; ?>
          <tr class="md fila-<?= e($in['estado_gestion']) ?>" id="mov-<?= $mid ?>" data-mid="<?= $mid ?>" data-fecha="<?= e(date('Y-m-d', strtotime($in['fecha_mov']))) ?>" data-valor="<?= (int) $in['valor'] ?>">
            <td style="white-space:nowrap"><?= e(date('d/m', strtotime($in['fecha_mov']))) ?></td>
            <td style="color:var(--text)">
              <?= e($in['descripcion']) ?>
              <?php if ($in['canal']): ?><small class="canal"><?= e($in['canal']) ?></small><?php endif; ?>
            </td>
            <td><?= $in['referencia'] !== '' ? e($in['referencia']) : '<span style="color:var(--muted)">—</span>' ?></td>
            <td class="right" style="font-weight:700;color:var(--text);white-space:nowrap">$<?= number_format((float) $in['valor'], 0, ',', '.') ?></td>
            <td><span class="sem2 sem2-<?= e($in['nivel']) ?>"><?= e($in['motivo']) ?></span></td>
          </tr>
          <tr class="mg fila-<?= e($in['estado_gestion']) ?>" data-mid="<?= $mid ?>" data-fecha="<?= e(date('Y-m-d', strtotime($in['fecha_mov']))) ?>" data-valor="<?= (int) $in['valor'] ?>">
            <td colspan="5">
              <div class="gest">
                <label>Estado
                  <select class="inp sel" name="m[<?= $mid ?>][estado]">
                    <option value="pendiente" <?= $in['estado_gestion'] === 'pendiente' ? 'selected' : '' ?>>Pendiente</option>
                    <option value="realizado" <?= $in['estado_gestion'] === 'realizado' ? 'selected' : '' ?>>Realizado</option>
                    <option value="sin_identificar" <?= $in['estado_gestion'] === 'sin_identificar' ? 'selected' : '' ?>>Sin identificar</option>
                    <option value="sin_novedades" <?= $in['estado_gestion'] === 'sin_novedades' ? 'selected' : '' ?>>Sin novedades</option>
                  </select>
                </label>
                <label>Cartera
                  <select class="inp sel" name="m[<?= $mid ?>][cartera_tipo]">
                    <option value="" <?= empty($in['cartera_tipo']) ? 'selected' : '' ?>>(sin clasificar)</option>
                    <option value="escolar"   <?= ($in['cartera_tipo'] ?? '') === 'escolar'   ? 'selected' : '' ?>>Escolar</option>
                    <option value="afiliados" <?= ($in['cartera_tipo'] ?? '') === 'afiliados' ? 'selected' : '' ?>>Afiliados</option>
                    <option value="clientes"  <?= ($in['cartera_tipo'] ?? '') === 'clientes'  ? 'selected' : '' ?>>Clientes</option>
                  </select>
                </label>
                <label>NIT / Nombre
                  <input class="inp" name="m[<?= $mid ?>][nit]" value="<?= e($in['nit_nombre'] ?? '') ?>" placeholder="NIT o nombre">
                </label>
                <label>Placa
                  <input class="inp placa" name="m[<?= $mid ?>][placa]" value="<?= e($in['placa'] ?? '') ?>" placeholder="ABC123" maxlength="10" style="text-transform:uppercase;max-width:90px">
                </label>
                <label>RC
                  <input class="inp rc" name="m[<?= $mid ?>][rc]" value="<?= e($in['rc'] ?? '') ?>" placeholder="RC">
                </label>
                <label class="crece">Observación
                  <input class="inp obs" name="m[<?= $mid ?>][obs]" value="<?= e($in['observacion'] ?? '') ?>" placeholder="Observación">
                </label>
                <button class="btn-x" type="submit" name="excluir" value="<?= $mid ?>"
                        title="Excluir: no es un pago a gestionar"
                        onclick="return confirm('¿Excluir este movimiento de la gestión?')">✕</button>
              </div>
              <?php $facRef = trim((string) ($in['factura_aplicada_ref'] ?? '')); $facId = (int) ($in['factura_aplicada_id'] ?? 0); $facTabla = (string) ($in['factura_aplicada_tabla'] ?? ''); ?>
              <?php if ($facId > 0): ?>
                <div class="vinc" style="background:#EAF6EE;border-color:#BFE3CB">
                  &#9989; Factura seleccionada: <strong><?= e($facRef !== '' ? $facRef : ('#' . $facId)) ?></strong>
                  <?php if ($facTabla !== ''): ?><small style="color:#666">(<?= e($facTabla) ?>)</small><?php endif; ?>
                  <button class="lnk" type="submit" name="cambiar_factura" value="<?= $mid ?>">Cambiar</button>
                </div>
              <?php else: ?>
                <input type="hidden" name="m[<?= $mid ?>][factura]" id="facsel-<?= $mid ?>" value="">
                <div class="sugerencias-fac" data-mid="<?= $mid ?>" data-valor="<?= (int) $in['valor'] ?>"></div>
              <?php endif; ?>
              <?php
                $sopId = (int) ($in['soporte_id'] ?? 0);
                if ($sopId > 0 && isset($vinculados[$sopId])):
                    $vs = $vinculados[$sopId];
              ?>
                <div class="vinc ok">
                  📎 Vinculado al soporte <strong>#<?= (int) $vs['id'] ?></strong>
                  · <?= e($vs['etiq']) ?> · $<?= number_format((float) $vs['valor_pago'], 0, ',', '.') ?>
                  · <?= e(ucfirst($vs['estado'])) ?>
                  <a href="ver.php?id=<?= (int) $vs['id'] ?>" target="_blank">Ver soporte ↗</a>
                  <button class="lnk" type="submit" name="desvincular" value="<?= $mid ?>">Quitar vínculo</button>
                </div>
              <?php else:
                  $cands = $candidatosPorMov[$mid] ?? [];
                  if ($cands):
              ?>
                <div class="vinc">
                  📎 <strong>Posible soporte subido por el cliente:</strong>
                  <?php foreach ($cands as $c): ?>
                    <span class="cand">
                      #<?= (int) $c['id'] ?> · <?= e($c['etiq'] ?: '—') ?>
                      · <?= !empty($c['fecha_pago']) ? e(date('d/m', strtotime($c['fecha_pago']))) : 's/f' ?>
                      <?php if ($c['match'] === 'referencia'): ?><b class="refok">referencia coincide</b><?php endif; ?>
                      <?php if (!empty($c['ambiguo'])): ?><small class="amb">coincide con varios movimientos de este valor — confirma con la referencia</small><?php endif; ?>
                      <a href="ver.php?id=<?= (int) $c['id'] ?>" target="_blank">Ver ↗</a>
                      <button class="lnk" type="submit" name="vincular" value="<?= $mid ?>:<?= (int) $c['id'] ?>">Vincular</button>
                    </span>
                  <?php endforeach; ?>
                </div>
              <?php endif; endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$ingresos): ?>
          <tr><td colspan="5" class="vacio">No hay ingresos en este extracto.</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      </div>
      <div class="pie-guardar">
        <button class="btn g" type="submit">💾 Guardar gestión</button>
      </div>
    </div>
  </form>

  <details class="egresos panel">
    <summary>Egresos y movimientos no aplicables (<?= count($egresos) ?>)</summary>
    <div class="tabla-scroll">
    <table>
      <thead><tr><th>Fecha</th><th>Descripción</th><th>Referencia</th><th class="right">Valor</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($egresos as $eg): ?>
        <tr>
          <td style="white-space:nowrap"><?= e(date('d/m', strtotime($eg['fecha_mov']))) ?></td>
          <td><?= e($eg['descripcion']) ?><?php if ($eg['canal']): ?> <small class="canal"><?= e($eg['canal']) ?></small><?php endif; ?></td>
          <td><?= $eg['referencia'] !== '' ? e($eg['referencia']) : '—' ?></td>
          <td class="right" style="color:<?= (float) $eg['valor'] < 0 ? 'var(--danger)' : 'var(--text)' ?>">
            $<?= number_format((float) $eg['valor'], 0, ',', '.') ?>
          </td>
          <td>
            <form method="post" style="margin:0">
              <?= csrf_campo() ?>
              <input type="hidden" name="accion" value="reclasificar">
              <input type="hidden" name="extracto_id" value="<?= (int) $extracto['id'] ?>">
              <input type="hidden" name="mov_id" value="<?= (int) $eg['id'] ?>">
              <button class="btn gh chico" type="submit" title="Tratarlo como ingreso a gestionar">↑ Gestionar</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </details>
<?php endif; ?>

<style>
  .aviso{padding:11px 14px;border-radius:9px;margin-bottom:18px;font-size:.9rem;font-weight:600}
  .aviso.mal{background:#F9E7E4;color:var(--danger)}
  .aviso.bien{background:#E4F2E9;color:var(--accent-d)}
  .aviso.info{background:#FBF2E2;color:#8A5A08}
  .subir{margin-bottom:22px}
  .subir-in{display:flex;align-items:center;justify-content:space-between;gap:18px;padding:18px 20px;flex-wrap:wrap}
  .subir-in strong{font-size:.95rem}
  .subir-in p{margin:2px 0 0;color:var(--muted);font-size:.84rem}
  .subir-acc{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
  .subir-acc input[type=file]{font-size:.86rem}
  .panel-h{padding:13px 18px;font-weight:700;font-size:.82rem;text-transform:uppercase;
    letter-spacing:.05em;color:var(--ink-soft);border-bottom:1px solid var(--line);background:#FAF9F6}
  .panel-h.pg{display:flex;align-items:center;justify-content:space-between}
  .mini{display:inline-block;min-width:24px;text-align:center;padding:2px 6px;border-radius:6px;
    font-size:.76rem;font-weight:800;margin-right:3px}
  .mini.verde{background:#E4F2E9;color:var(--accent-d)}
  .mini.amarillo{background:#FBF2E2;color:var(--amber)}
  .mini.rojo{background:#F9E7E4;color:var(--danger)}
  .btn.chico{padding:6px 12px;font-size:.8rem}
  .ext-cab{background:#2D2A70;border-radius:12px;padding:18px 22px;margin-bottom:18px;color:#fff}
  .ext-cab-marca{display:flex;align-items:center;gap:10px;margin-bottom:14px}
  .ext-logo{font-weight:800;font-size:1.25rem;letter-spacing:-.02em}
  .ext-flag{display:inline-flex;width:30px;height:19px;border-radius:3px;overflow:hidden;flex-direction:column}
  .ext-flag i{flex:1}
  .f-am{background:#FFD200}.f-az{background:#0033A0}.f-ro{background:#EF3340}
  .ext-cab-datos{display:flex;gap:28px;flex-wrap:wrap}
  .ext-cab-datos span{display:block;font-size:.7rem;text-transform:uppercase;letter-spacing:.06em;color:#B9B7D9;margin-bottom:2px}
  .ext-cab-datos strong{font-size:.9rem;font-weight:700}
  .ext-thead th{background:#2D2A70;color:#fff;font-size:.7rem;letter-spacing:.05em}
  .t-gestion td{vertical-align:middle}
  .t-gestion tr.md td{border-bottom:none;padding-bottom:6px}
  .t-gestion tr.mg td{padding-top:0;padding-bottom:12px;border-bottom:2px solid var(--line)}
  .gest{display:flex;align-items:flex-end;gap:12px;flex-wrap:wrap}
  .gest label{display:flex;flex-direction:column;gap:4px;font-size:.66rem;font-weight:700;
    text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
  .gest .crece{flex:1;min-width:200px}
  .gest .crece .inp{width:100%}
  .canal{display:block;color:var(--muted);font-size:.7rem;letter-spacing:.04em}
  .inp{width:150px;padding:7px 9px;border:1px solid var(--line);border-radius:7px;font:inherit;font-size:.82rem}
  .inp:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 2px rgba(233,142,14,.18)}
  .inp.rc{width:90px}
  .inp.sel{width:150px;background:#fff}
  .fila-realizado td{background:#F4FAF6}
  .fila-sin_identificar td{background:#FDF6F5}
  .fila-sin_novedades td{background:#EEF4FB}
  .btn-x{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:7px;
    width:28px;height:28px;cursor:pointer;font-size:.8rem}
  .btn-x:hover{border-color:var(--danger);color:var(--danger)}
  .vinc{margin-top:9px;padding:8px 12px;border-radius:8px;background:#FBF7EE;border:1px dashed var(--brand);
    font-size:.82rem;color:var(--text-2);display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .vinc.ok{background:#EFF8F2;border:1px solid var(--accent);color:var(--accent-d)}
  .vinc.fac{background:#EEF2FB;border:1px dashed #5A78B6;color:#2E418F}
  .vinc.fac strong{color:#1F2F6E}
  .vinc.fac .cand{cursor:pointer;transition:background .15s;border-color:#C9D4EA}
  .vinc.fac .cand:hover{background:#E5EAF5}
  .vinc.fac .cand.sel{background:#D4DDEF;border-color:#5A78B6;font-weight:700}
  .vinc.fac .badge-ok{background:#2E5C3A;color:#fff;padding:1px 7px;border-radius:4px;font-size:.7rem;font-weight:700}
  .vinc.fac .meta-fac{font-size:.74rem;color:#555;margin-left:6px}
  .vinc.fac .loading{color:#666;font-size:.78rem;font-style:italic}
  .vinc.fac .err{color:#B3402F;font-size:.78rem}
  .vinc a{color:var(--brand-d);font-weight:700;text-decoration:none}
  .vinc .cand{display:inline-flex;align-items:center;gap:7px;background:#fff;border:1px solid var(--line);
    border-radius:7px;padding:5px 9px}
  .vinc .refok{color:var(--accent-d);font-size:.74rem;text-transform:uppercase;letter-spacing:.04em}
  .vinc .amb{color:var(--amber);font-size:.72rem;font-weight:600}
  .lnk{border:none;background:none;color:var(--brand-d);font:inherit;font-size:.8rem;font-weight:700;
    cursor:pointer;text-decoration:underline;padding:0}
  .pie-guardar{padding:14px 18px;border-top:1px solid var(--line);text-align:right;position:sticky;bottom:0;background:#fff;border-top:1px solid #e0e0e0;box-shadow:0 -4px 12px -4px rgba(0,0,0,0.08);z-index:10;padding:14px 16px;margin:18px -16px 0}
  /* Permitir sticky del pie-guardar quitando overflow del panel que lo contiene */
  .panel:has(.pie-guardar){overflow:visible}
  .egresos{margin-top:18px}
  .egresos > summary{list-style:none;cursor:pointer;padding:13px 18px;font-weight:600;
    font-size:.88rem;color:var(--text-2)}
  .egresos > summary::-webkit-details-marker{display:none}
  .egresos[open] > summary{border-bottom:1px solid var(--line)}
</style>

<script>
(function() {
  // === Cruce automatico de NIT/placa contra cartera ===
  // Al salir de los campos NIT o placa, consulta el endpoint
  // y muestra facturas candidatas debajo del movimiento.

  function formatoPesos(n) {
    return '$' + Number(n).toLocaleString('es-CO');
  }

  function escapeHtml(txt) {
    var div = document.createElement('div');
    div.textContent = txt || '';
    return div.innerHTML;
  }

  function renderSugerencias(contenedor, candidatos, valorMov) {
    // Solo mostramos los que coinciden en valor
    var coinciden = candidatos.filter(function(c) { return c.coincide_valor; });

    if (!coinciden.length) {
      contenedor.innerHTML = '';
      return;
    }

    var html = '<div class="vinc fac">';
    html += '<strong>📋 Posibles facturas en cartera (' + coinciden.length + '):</strong> ';

    coinciden.forEach(function(c) {
      var diasTxt = '';
      if (c.dias_vencida !== null && c.dias_vencida >= 0 && c.dias_vencida < 5000) {
        diasTxt = ' · Vencida hace ' + c.dias_vencida + ' dias';
      } else if (c.fecha) {
        diasTxt = ' · Emitida ' + c.fecha;
      }

      var abonosTxt = c.abonos_previos > 0
        ? ' · 💧 ' + c.abonos_previos + ' abono(s) previo(s)'
        : '';

      html += '<span class="cand"'
            + ' data-tipo="' + escapeHtml(c.tipo) + '"'
            + ' data-id="' + c.factura_id + '"'
            + ' data-num="' + escapeHtml(c.factura_num) + '"'
            + ' data-nit="' + escapeHtml(c.nit) + '"'
            + ' data-nombre="' + escapeHtml(c.nombre) + '">'
            + '<b>' + escapeHtml(c.factura_num) + '</b>'
            + ' · ' + escapeHtml(c.tipo_etiqueta)
            + ' · ' + escapeHtml(c.nombre.substring(0, 28))
            + ' <span class="badge-ok">' + formatoPesos(c.saldo) + '</span>'
            + '<span class="meta-fac">' + diasTxt + abonosTxt + '</span>'
            + '</span>';
    });

    html += '</div>';
    contenedor.innerHTML = html;
  }

  function consultarCartera(contenedor, nit, placa, valor) {
    if (!nit && !placa) {
      contenedor.innerHTML = '';
      return;
    }
    contenedor.innerHTML = '<div class="vinc fac"><span class="loading">Buscando en cartera...</span></div>';

    var params = new URLSearchParams({
      nit: nit || '',
      placa: placa || '',
      valor: valor || 0
    });
    fetch('api_cruce_cartera.php?' + params.toString(), { credentials: 'same-origin' })
      .then(function(r) { return r.json(); })
      .then(function(data) {
        if (!data.ok) {
          contenedor.innerHTML = '<div class="vinc fac"><span class="err">' + escapeHtml(data.mensaje || 'Error') + '</span></div>';
          return;
        }
        renderSugerencias(contenedor, data.candidatos || [], valor);
      })
      .catch(function(e) {
        contenedor.innerHTML = '<div class="vinc fac"><span class="err">Error de red al consultar cartera</span></div>';
      });
  }

  // Encontrar todos los movimientos y agregar listeners
  document.querySelectorAll('.sugerencias-fac').forEach(function(contenedor) {
    var mid = contenedor.dataset.mid;
    var valor = parseInt(contenedor.dataset.valor, 10) || 0;

    var inputNit   = document.querySelector('input[name="m[' + mid + '][nit]"]');
    var inputPlaca = document.querySelector('input[name="m[' + mid + '][placa]"]');

    if (!inputNit && !inputPlaca) { return; }

    function disparar() {
      var nit   = inputNit ? inputNit.value.trim() : '';
      var placa = inputPlaca ? inputPlaca.value.trim().toUpperCase() : '';
      consultarCartera(contenedor, nit, placa, valor);
    }

    if (inputNit)   { inputNit.addEventListener('blur', disparar); }
    if (inputPlaca) { inputPlaca.addEventListener('blur', disparar); }

    // Click en una sugerencia -> rellena NIT/Nombre y marca seleccionada
    contenedor.addEventListener('click', function(ev) {
      var card = ev.target.closest('.cand');
      if (!card) { return; }

      // Quitar 'sel' de otras tarjetas
      contenedor.querySelectorAll('.cand.sel').forEach(function(c) {
        c.classList.remove('sel');
      });
      // Marcar la actual
      card.classList.add('sel');
      // Fase 1: fijar la factura elegida y guardar de una
      var hidFac = document.getElementById('facsel-' + mid);
      if (hidFac) {
        hidFac.value = (card.dataset.tipo || '') + ':' + (card.dataset.id || '') + ':' + (card.dataset.num || '');
        var frmFac = document.getElementById('form-gestion');
        if (frmFac) { frmFac.submit(); return; }
      }

      var nit    = card.dataset.nit    || '';
      var nombre = card.dataset.nombre || '';

      // Rellenar el campo NIT/Nombre del movimiento con "NOMBRE - NIT"
      if (inputNit) {
        if (nit && nombre) {
          inputNit.value = nombre + ' - ' + nit;
        } else if (nombre) {
          inputNit.value = nombre;
        } else if (nit) {
          inputNit.value = nit;
        }
        // Disparar evento input para que se note el cambio
        inputNit.dispatchEvent(new Event('input', { bubbles: true }));
      }
    });

    // Si ya hay valor cargado (al refrescar la pagina con campos llenos), disparamos al cargar
    var nitYa   = inputNit   ? inputNit.value.trim()   : '';
    var placaYa = inputPlaca ? inputPlaca.value.trim() : '';
    if (nitYa || placaYa) {
      disparar();
    }
  });
})();
</script>

<?php require __DIR__ . '/footer.php'; ?>
