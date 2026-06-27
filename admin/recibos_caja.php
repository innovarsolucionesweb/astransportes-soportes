<?php
/**
 * recibos_caja.php — Módulo de Recibos de Caja (PDF).
 *
 * Subida MASIVA por lotes (hasta 20 PDF/tanda).
 * El nombre identifica el RC y las facturas:
 *   - RC       = primer grupo de dígitos del nombre ("107151 E57554-E57385.pdf" -> 107151).
 *   - Facturas = chunks letra+dígito, VALIDADOS contra facturación (solo lectura).
 *                Lo que no exista como factura real se descarta (ej. "_v2").
 * Si el RC ya existe, NO se reemplaza: se avisa.
 *
 * Edición manual: Andrea puede ajustar las facturas de cada RC (?editar=ID).
 *   Valida contra facturación y AVISA si una no existe, pero deja guardar igual.
 *
 * Conexión RC↔factura se guarda SOLO en wwwastra_pagos (rc_pdfs.facturas + rc_facturas).
 * Facturación (wwwastra_admin_fac) es SOLO LECTURA.
 *
 * PDF fuera del docroot (/home/wwwastra/libs/rc_pdfs), servidos por ?descargar=ID.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/cartera.php';
requiere_gestion();

define('RC_PDF_DIR', '/home/wwwastra/libs/rc_pdfs');
const RC_POR_PAGINA = 50;

$titulo = 'Recibos de Caja';
$u      = usuario_actual();
$msg    = '';
$err    = '';
$resumen = null;        // resultado de subida por lote
$editResult = null;     // resultado de edición de facturas

/* ===================== Helpers de parseo / validación ===================== */
function rc_parse_nombre(string $nombre): array {
    $base = preg_replace('/\.[^.]*$/', '', $nombre);
    $rc = null;
    if (preg_match('/\d+/', $base, $m)) { $rc = $m[0]; }
    $chunks = preg_split('/[^A-Za-z0-9]+/', $base, -1, PREG_SPLIT_NO_EMPTY);
    $cands = [];
    foreach ($chunks as $c) {
        if (preg_match('/[A-Za-z]/', $c) && preg_match('/\d/', $c)) { $cands[] = strtoupper($c); }
    }
    return [$rc, array_values(array_unique($cands))];
}
/** Tipo de cartera si la factura existe en facturación (solo lectura); null si no. */
function rc_tipo_si_existe(string $factura): ?string {
    static $cache = [];
    static $disp = null;
    if ($disp === null) { $disp = cartera_disponible(); }
    $f = strtoupper(trim($factura));
    if ($f === '') { return null; }
    if (!$disp) { $l = substr($f,0,1); return $l==='E'?'escolar':($l==='M'?'afiliado':null); }
    if (array_key_exists($f, $cache)) { return $cache[$f]; }
    $tipo = null;
    $m = cartera_buscar_pagadas($f);
    if (!$m) { $m = cartera_buscar($f); }
    if ($m) { $tipo = $m[0]['_tipo'] ?? null; }
    $cache[$f] = $tipo;
    return $tipo;
}
/** Sincroniza las facturas de un RC en rc_pdfs.facturas + rc_facturas.
 *  $facturas = lista MAYUS validada de facturas que deben quedar para $rc.
 *  Borra de rc_facturas solo las de ESTE rc que ya no estén; respeta otras filas. */
function rc_sync_facturas(string $rc, array $facturas, array $tipos, string $by): void {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // texto en rc_pdfs
        $pdo->prepare('UPDATE rc_pdfs SET facturas = :f WHERE rc = :rc')
            ->execute([':f' => ($facturas ? implode(',', $facturas) : null), ':rc' => $rc]);
        // upsert de cada factura -> este rc
        $ins = $pdo->prepare(
            'INSERT INTO rc_facturas (factura_ref, cartera_tipo, rc, guardado_por)
             VALUES (:f,:t,:rc,:by)
             ON DUPLICATE KEY UPDATE cartera_tipo=VALUES(cartera_tipo), rc=VALUES(rc), guardado_por=VALUES(guardado_por)'
        );
        foreach ($facturas as $f) { $ins->execute([':f'=>$f, ':t'=>($tipos[$f] ?? null), ':rc'=>$rc, ':by'=>$by]); }
        // borrar las de este rc que ya no estén
        if ($facturas) {
            $ph = implode(',', array_fill(0, count($facturas), '?'));
            $sql = "DELETE FROM rc_facturas WHERE rc = ? AND UPPER(factura_ref) NOT IN ($ph)";
            $pdo->prepare($sql)->execute(array_merge([$rc], $facturas));
        } else {
            $pdo->prepare('DELETE FROM rc_facturas WHERE rc = ?')->execute([$rc]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}

function rc_fmt_peso($b) {
    $b = (int) $b;
    if ($b >= 1048576) { return number_format($b/1048576, 1, ',', '.') . ' MB'; }
    if ($b >= 1024)    { return number_format($b/1024, 0, ',', '.') . ' KB'; }
    return $b . ' B';
}

/* ===================== Descarga de un PDF ===================== */
if (isset($_GET['descargar'])) {
    $idDoc = (int) $_GET['descargar'];
    $st = db()->prepare('SELECT rc, archivo, nombre_original FROM rc_pdfs WHERE id = :id LIMIT 1');
    $st->execute([':id' => $idDoc]);
    $doc = $st->fetch();
    if (!$doc) { http_response_code(404); exit('Recibo no encontrado.'); }
    $ruta = RC_PDF_DIR . '/' . $doc['archivo'];
    if (!is_file($ruta)) { http_response_code(404); exit('Archivo no disponible.'); }
    $nombreDescarga = $doc['nombre_original'] ?: ('RC-' . $doc['rc'] . '.pdf');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $nombreDescarga) . '"');
    header('Content-Length: ' . filesize($ruta));
    readfile($ruta);
    exit;
}

/* ===================== Guardar edición manual de facturas ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'editar_facturas') {
    if (!verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $idDoc = (int) ($_POST['id'] ?? 0);
        $st = db()->prepare('SELECT id, rc, nombre_original FROM rc_pdfs WHERE id = :id LIMIT 1');
        $st->execute([':id' => $idDoc]);
        $doc = $st->fetch();
        if (!$doc) {
            $err = 'Recibo no encontrado.';
        } else {
            // Parsear lo que escribió Andrea (coma, espacio, salto, guion como separadores)
            $raw = (string) ($_POST['facturas'] ?? '');
            $tokens = preg_split('/[^A-Za-z0-9]+/', strtoupper($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $tokens = array_values(array_unique($tokens));
            $validas = []; $tipos = []; $noExisten = [];
            foreach ($tokens as $t) {
                if (!preg_match('/[A-Za-z]/', $t) || !preg_match('/\d/', $t)) { continue; } // descarta tokens raros
                $tipo = rc_tipo_si_existe($t);
                $validas[] = $t;
                $tipos[$t] = $tipo;
                if ($tipo === null) { $noExisten[] = $t; }
            }
            try {
                rc_sync_facturas($doc['rc'], $validas, $tipos, ($u['nombre'] ?? 'cartera'));
                $editResult = ['rc' => $doc['rc'], 'guardadas' => $validas, 'no_existen' => $noExisten];
                $msg = 'Facturas actualizadas para el RC ' . $doc['rc'] . '.';
            } catch (Throwable $e) {
                $err = 'No se pudo guardar: ' . $e->getMessage();
            }
        }
    }
}

/* ===================== Subida masiva por lote ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'subir') {
    if (!verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } elseif (empty($_FILES['pdfs']) || !is_array($_FILES['pdfs']['name'])) {
        $err = 'No se seleccionaron archivos.';
    } else {
        $oks = []; $yaExist = []; $errs = [];
        $files = $_FILES['pdfs'];
        $n = count($files['name']);
        for ($i = 0; $i < $n; $i++) {
            $nombreOrig = (string) $files['name'][$i];
            if ($nombreOrig === '') { continue; }
            if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { $errs[] = $nombreOrig.' (error de subida)'; continue; }
            $ext = strtolower(pathinfo($nombreOrig, PATHINFO_EXTENSION));
            if ($ext !== 'pdf') { $errs[] = $nombreOrig.' (no es PDF)'; continue; }
            $tmp = $files['tmp_name'][$i];
            $fh  = @fopen($tmp, 'rb');
            $cab = $fh ? fread($fh, 5) : '';
            if ($fh) { fclose($fh); }
            if (strpos((string) $cab, '%PDF-') !== 0) { $errs[] = $nombreOrig.' (no parece PDF válido)'; continue; }

            // RC + facturas del nombre
            [$rc, $cands] = rc_parse_nombre($nombreOrig);
            if ($rc === null || strlen($rc) > 60) { $errs[] = $nombreOrig.' (sin número de RC en el nombre)'; continue; }
            $facs = []; $tipos = [];
            foreach ($cands as $c) { $t = rc_tipo_si_existe($c); if ($t !== null) { $facs[] = $c; $tipos[$c] = $t; } }
            $facStr = $facs ? implode(',', $facs) : null;

            // ¿Ya existe ese RC?
            $chk = db()->prepare('SELECT id FROM rc_pdfs WHERE rc = :rc LIMIT 1');
            $chk->execute([':rc' => $rc]);
            if ($chk->fetch()) { $yaExist[] = $rc; continue; }

            $destino  = $rc . '_' . bin2hex(random_bytes(4)) . '.pdf';
            $rutaDest = RC_PDF_DIR . '/' . $destino;
            if (!@move_uploaded_file($tmp, $rutaDest)) { $errs[] = $nombreOrig.' (no se pudo guardar)'; continue; }
            @chmod($rutaDest, 0644);
            try {
                db()->prepare(
                    'INSERT INTO rc_pdfs (rc, facturas, archivo, nombre_original, tamano, subido_por)
                     VALUES (:rc,:fac,:ar,:no,:ta,:up)'
                )->execute([
                    ':rc'=>$rc, ':fac'=>$facStr, ':ar'=>$destino, ':no'=>$nombreOrig,
                    ':ta'=>(int)($files['size'][$i] ?? 0), ':up'=>$u['nombre'] ?? null,
                ]);
                // vincular facturas (sin pisar las que ya tengan otro RC)
                if ($facs) {
                    $ins = db()->prepare(
                        'INSERT INTO rc_facturas (factura_ref, cartera_tipo, rc, guardado_por)
                         VALUES (:f,:t,:rc,:by) ON DUPLICATE KEY UPDATE id = id'
                    );
                    foreach ($facs as $f) {
                        try { $ins->execute([':f'=>$f, ':t'=>$tipos[$f], ':rc'=>$rc, ':by'=>$u['nombre'] ?? null]); }
                        catch (Throwable $e2) { /* ignora choques, ya quedó el pdf */ }
                    }
                }
                $oks[] = $rc;
            } catch (Throwable $e) { @unlink($rutaDest); $errs[] = $nombreOrig.' (error al registrar)'; }
        }
        $resumen = ['oks'=>$oks, 'ya'=>$yaExist, 'errs'=>$errs];
    }
}

/* ===================== Lista + buscador + paginación ===================== */
$q = trim((string) ($_GET['q'] ?? ''));
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$docs = []; $totalDocs = 0; $totalFiltrado = 0; $totalPaginas = 1;
try {
    if ($q !== '') {
        $cnt = db()->prepare('SELECT COUNT(*) FROM rc_pdfs WHERE rc LIKE :q1 OR nombre_original LIKE :q2 OR facturas LIKE :q3');
        $cnt->execute([':q1' => '%'.$q.'%', ':q2' => '%'.$q.'%', ':q3' => '%'.$q.'%']);
        $totalFiltrado = (int) $cnt->fetchColumn();
    } else {
        $totalFiltrado = (int) db()->query('SELECT COUNT(*) FROM rc_pdfs')->fetchColumn();
    }
    $totalPaginas = max(1, (int) ceil($totalFiltrado / RC_POR_PAGINA));
    if ($pagina > $totalPaginas) { $pagina = $totalPaginas; }
    $offset = ($pagina - 1) * RC_POR_PAGINA;

    if ($q !== '') {
        $st = db()->prepare(
            'SELECT id, rc, facturas, archivo, nombre_original, tamano, subido_por, subido_at
               FROM rc_pdfs WHERE rc LIKE :q1 OR nombre_original LIKE :q2 OR facturas LIKE :q3
              ORDER BY subido_at DESC, id DESC LIMIT :lim OFFSET :off'
        );
        $st->bindValue(':q1', '%'.$q.'%', PDO::PARAM_STR);
        $st->bindValue(':q2', '%'.$q.'%', PDO::PARAM_STR);
        $st->bindValue(':q3', '%'.$q.'%', PDO::PARAM_STR);
    } else {
        $st = db()->prepare(
            'SELECT id, rc, facturas, archivo, nombre_original, tamano, subido_por, subido_at
               FROM rc_pdfs ORDER BY subido_at DESC, id DESC LIMIT :lim OFFSET :off'
        );
    }
    $st->bindValue(':lim', RC_POR_PAGINA, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();
    $docs = $st->fetchAll();
    $totalDocs = (int) db()->query('SELECT COUNT(*) FROM rc_pdfs')->fetchColumn();
} catch (Throwable $e) {
    $err = $err ?: ('No se pudo leer la lista: ' . $e->getMessage());
}

/** Construye una URL de paginación conservando q. */
function rc_url(int $p, string $q): string {
    $params = ['p' => $p];
    if ($q !== '') { $params['q'] = $q; }
    return 'recibos_caja.php?' . http_build_query($params);
}

require __DIR__ . '/header.php';
?>
<h1>Recibos de Caja</h1>
<p class="lead">Sube los PDF de los recibos de caja. El sistema toma el <strong>número de RC</strong> y las <strong>facturas</strong> del nombre del archivo (ej. <code>107151 E57554-E57385.pdf</code>). Las facturas se validan contra facturación; lo que no exista se ignora. Si un RC ya existe, no se reemplaza.</p>

<?php if ($err): ?><div class="aviso mal"><?= e($err) ?></div><?php endif; ?>
<?php if ($msg): ?><div class="aviso ok"><?= e($msg) ?></div><?php endif; ?>

<?php if ($editResult !== null): ?>
  <div class="resumen panel">
    <strong style="color:var(--accent)">✓ RC <?= e($editResult['rc']) ?> actualizado.</strong>
    <p style="margin:6px 0 0">Facturas vinculadas: <strong><?= $editResult['guardadas'] ? e(implode(', ', $editResult['guardadas'])) : '(ninguna)' ?></strong></p>
    <?php if (!empty($editResult['no_existen'])): ?>
      <p style="margin:6px 0 0;color:var(--amber)">⚠️ Se guardaron pero NO existen en facturación: <strong><?= e(implode(', ', $editResult['no_existen'])) ?></strong> (revisa que estén bien escritas).</p>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($resumen !== null): ?>
  <div class="resumen panel">
    <strong>Resultado de la subida:</strong>
    <ul style="margin:8px 0 0;padding-left:18px">
      <li style="color:var(--accent)"><?= count($resumen['oks']) ?> subido(s)<?= $resumen['oks'] ? ': ' . e(implode(', ', $resumen['oks'])) : '' ?></li>
      <?php if ($resumen['ya']): ?><li style="color:var(--amber)"><?= count($resumen['ya']) ?> ya existían (no se reemplazaron): <?= e(implode(', ', $resumen['ya'])) ?></li><?php endif; ?>
      <?php if ($resumen['errs']): ?><li style="color:#B3402F"><?= count($resumen['errs']) ?> con problema: <?= e(implode(' · ', $resumen['errs'])) ?></li><?php endif; ?>
    </ul>
  </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="panel rc-subir">
  <?= csrf_campo() ?>
  <input type="hidden" name="accion" value="subir">
  <div class="rc-subir-info">
    <div class="rc-subir-ico">⬆</div>
    <div>
      <strong>Subir recibos de caja (PDF)</strong>
      <p>Hasta <strong>20 archivos</strong> por tanda · máximo <strong>2 MB</strong> cada uno. El nombre debe contener el número de RC.</p>
    </div>
  </div>
  <div class="rc-subir-acc">
    <label class="rc-file">
      <input type="file" name="pdfs[]" accept="application/pdf" multiple required>
    </label>
    <button class="btn" type="submit">Subir lote</button>
  </div>
</form>

<form method="get" class="rc-search">
  <span class="rc-search-ico" aria-hidden="true">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
  </span>
  <input type="text" name="q" value="<?= e($q) ?>" placeholder="Buscar por RC, factura o nombre de archivo…">
  <button class="btn" type="submit">Buscar</button>
  <?php if ($q !== ''): ?><a class="btn gh" href="recibos_caja.php">Limpiar</a><?php endif; ?>
</form>

<style>
  /* ===== Bloque subir ===== */
  .rc-subir{display:flex;align-items:center;justify-content:space-between;gap:20px;
    flex-wrap:wrap;padding:20px 22px;margin-bottom:18px}
  .rc-subir-info{display:flex;align-items:center;gap:16px;min-width:260px;flex:1}
  .rc-subir-ico{flex:0 0 auto;width:46px;height:46px;border-radius:12px;
    background:var(--brand-soft);color:var(--brand-d);display:grid;place-items:center;
    font-size:1.25rem;font-weight:800}
  .rc-subir-info strong{display:block;font-size:1rem;color:var(--text);margin-bottom:3px}
  .rc-subir-info p{margin:0;color:var(--muted);font-size:.84rem;line-height:1.45}
  .rc-subir-info p strong{display:inline;color:var(--text-2)}
  .rc-subir-acc{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .rc-file{display:inline-flex;align-items:center}
  .rc-file input[type=file]{font:inherit;font-size:.84rem;color:var(--text-2);max-width:230px}
  .rc-file input[type=file]::file-selector-button{font:inherit;font-weight:600;font-size:.82rem;
    padding:8px 14px;margin-right:10px;border:1px solid var(--line-2);border-radius:9px;
    background:#fff;color:var(--text-2);cursor:pointer;transition:background .15s,border-color .15s}
  .rc-file input[type=file]::file-selector-button:hover{background:#FAF9F6;border-color:var(--brand)}

  /* ===== Buscador ===== */
  .rc-search{display:flex;align-items:center;gap:10px;margin-bottom:20px;flex-wrap:wrap}
  .rc-search{position:relative}
  .rc-search-ico{position:absolute;left:16px;top:50%;transform:translateY(-50%);
    color:var(--muted);display:flex;pointer-events:none}
  .rc-search input[type=text]{flex:1;min-width:240px;padding:12px 14px 12px 44px;
    border:1px solid var(--line-2);border-radius:11px;background:var(--card);font:inherit;
    font-size:.9rem;color:var(--text);box-shadow:var(--shadow);transition:border-color .15s,box-shadow .15s}
  .rc-search input[type=text]::placeholder{color:var(--muted)}
  .rc-search input[type=text]:focus{outline:none;border-color:var(--brand);
    box-shadow:0 0 0 3px var(--brand-soft)}
  @media(max-width:640px){
    .rc-subir{flex-direction:column;align-items:stretch}
    .rc-subir-acc{justify-content:space-between}
  }
</style>

<div class="panel">
  <div class="tabla-scroll">
  <table>
    <thead>
      <tr><th>RC</th><th>Facturas</th><th>Archivo</th><th>Tamaño</th><th>Subido por</th><th>Fecha</th><th></th></tr>
    </thead>
    <tbody>
      <?php foreach ($docs as $d): ?>
        <tr>
          <td><strong style="color:var(--accent)"><?= e($d['rc']) ?></strong></td>
          <td>
            <?php if (!empty($d['facturas'])): ?>
              <?= e(str_replace(',', ', ', $d['facturas'])) ?>
            <?php else: ?>
              <span style="color:var(--amber)">— sin vincular</span>
            <?php endif; ?>
            <button type="button" class="rc-edit-btn" data-id="<?= (int) $d['id'] ?>" data-rc="<?= e($d['rc']) ?>" data-archivo="<?= e($d['nombre_original'] ?: $d['archivo']) ?>" data-facturas="<?= e($d['facturas'] ?? '') ?>" style="margin-left:6px;font-size:.8rem;color:var(--indigo);background:none;border:none;cursor:pointer;padding:0;text-decoration:underline">✏️ editar</button>
          </td>
          <td><?= e($d['nombre_original'] ?: $d['archivo']) ?></td>
          <td style="white-space:nowrap"><?= e(rc_fmt_peso($d['tamano'])) ?></td>
          <td><?= e($d['subido_por'] ?: '—') ?></td>
          <td style="white-space:nowrap"><?= e(date('d/m/Y H:i', strtotime($d['subido_at']))) ?></td>
          <td><a class="btn gh" href="recibos_caja.php?descargar=<?= (int) $d['id'] ?>" target="_blank" rel="noopener">📄 Ver</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$docs): ?>
        <tr><td colspan="7" class="vacio"><?= $q !== '' ? 'Sin resultados para esa búsqueda.' : 'Aún no se han subido recibos de caja.' ?></td></tr>
      <?php endif; ?>
    </tbody>
  </table>
  </div>

  <?php if ($totalPaginas > 1): ?>
  <div class="paginacion" style="display:flex;gap:6px;align-items:center;justify-content:center;flex-wrap:wrap;margin-top:14px">
    <?php if ($pagina > 1): ?>
      <a class="btn gh" href="<?= e(rc_url(1, $q)) ?>">« Primera</a>
      <a class="btn gh" href="<?= e(rc_url($pagina - 1, $q)) ?>">‹ Anterior</a>
    <?php endif; ?>
    <span style="padding:0 10px;color:var(--muted)">Página <strong><?= $pagina ?></strong> de <strong><?= $totalPaginas ?></strong></span>
    <?php if ($pagina < $totalPaginas): ?>
      <a class="btn gh" href="<?= e(rc_url($pagina + 1, $q)) ?>">Siguiente ›</a>
      <a class="btn gh" href="<?= e(rc_url($totalPaginas, $q)) ?>">Última »</a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <p style="color:var(--muted);font-size:.82rem;margin:10px 2px 0">
    <?php if ($q !== ''): ?>
      <strong><?= (int) $totalFiltrado ?></strong> coincidencia(s) para "<?= e($q) ?>" · total de recibos: <strong><?= (int) $totalDocs ?></strong>
    <?php else: ?>
      Total de recibos de caja: <strong><?= (int) $totalDocs ?></strong>
    <?php endif; ?>
  </p>
</div>

<!-- Modal: editar facturas de un RC -->
<div id="rcModal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,.45);align-items:flex-start;justify-content:center;padding:40px 16px;overflow:auto">
  <div style="background:#fff;border-radius:12px;max-width:520px;width:100%;box-shadow:0 10px 40px rgba(0,0,0,.25);padding:22px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
      <strong style="font-size:1.05rem">Editar facturas del RC <span id="rcModalRc" style="color:var(--accent)"></span></strong>
      <button type="button" id="rcModalX" style="background:none;border:none;font-size:1.4rem;line-height:1;cursor:pointer;color:#888">&times;</button>
    </div>
    <p id="rcModalArchivo" style="margin:0 0 14px;color:var(--muted);font-size:.88rem"></p>
    <form method="post">
      <?= csrf_campo() ?>
      <input type="hidden" name="accion" value="editar_facturas">
      <input type="hidden" name="id" id="rcModalId" value="">
      <label style="display:block;font-size:.85rem;color:#555;margin-bottom:6px">Facturas (separadas por coma o espacio):</label>
      <input type="text" name="facturas" id="rcModalFacturas" placeholder="E57554, E57385" style="width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #ccc;border-radius:8px;margin-bottom:6px">
      <p style="margin:0 0 16px;color:var(--muted);font-size:.78rem">Lo que dejes aquí reemplaza la lista actual de este RC. Las facturas que no existan en facturación se guardan igual, con un aviso.</p>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" id="rcModalCancel" class="btn gh">Cancelar</button>
        <button type="submit" class="btn">Guardar facturas</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var modal = document.getElementById('rcModal');
  var fId = document.getElementById('rcModalId');
  var fRc = document.getElementById('rcModalRc');
  var fArch = document.getElementById('rcModalArchivo');
  var fFac = document.getElementById('rcModalFacturas');

  function abrir(btn) {
    fId.value = btn.getAttribute('data-id');
    fRc.textContent = btn.getAttribute('data-rc');
    fArch.textContent = 'Archivo: ' + (btn.getAttribute('data-archivo') || '—');
    fFac.value = (btn.getAttribute('data-facturas') || '').split(',').join(', ');
    modal.style.display = 'flex';
    setTimeout(function () { fFac.focus(); }, 50);
  }
  function cerrar() { modal.style.display = 'none'; }

  document.querySelectorAll('.rc-edit-btn').forEach(function (b) {
    b.addEventListener('click', function () { abrir(b); });
  });
  document.getElementById('rcModalX').addEventListener('click', cerrar);
  document.getElementById('rcModalCancel').addEventListener('click', cerrar);
  modal.addEventListener('click', function (e) { if (e.target === modal) cerrar(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') cerrar(); });
})();
</script>
<?php require __DIR__ . '/footer.php'; ?>
