<?php
require_once __DIR__ . '/auth.php';
$titulo = 'Soportes';

// -------- Filtros --------
$tipo   = in_array($_GET['tipo'] ?? '', ['escolar', 'facturacion', 'soporte'], true) ? $_GET['tipo'] : '';
$estado = in_array($_GET['estado'] ?? '', ['pendiente', 'verificado', 'rechazado'], true) ? $_GET['estado'] : '';
$mes    = preg_match('/^(\d{4}-\d{2}|sin)$/', $_GET['mes'] ?? '') ? $_GET['mes'] : '';
$q      = trim((string) ($_GET['q'] ?? ''));
$desde  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde'] ?? '') ? $_GET['desde'] : '';
$hasta  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'] ?? '') ? $_GET['hasta'] : '';
$page   = max(1, (int) ($_GET['page'] ?? 1));
$porPagina = 25;

// -------- WHERE dinámico --------
$where  = [];
$params = [];
if ($tipo !== '')   { $where[] = 'tipo = :tipo';     $params[':tipo'] = $tipo; }
if ($estado !== '') { $where[] = 'estado = :estado'; $params[':estado'] = $estado; }
if ($q !== '') {
    // Placeholders únicos por columna: PDO con prepares nativos no permite
    // repetir el mismo placeholder con nombre (HY093).
    $like = '%' . $q . '%';
    $or = [];
    foreach (['nombre_estudiante', 'numero_factura', 'referencia', 'banco',
              'nit_cedula', 'placa', 'telefono'] as $i => $c) {
        $or[] = $c . ' LIKE :q' . $i;
        $params[':q' . $i] = $like;
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
if ($mes === 'sin') {
    $where[] = 'fecha_pago IS NULL';
} elseif ($mes !== '') {
    $where[] = "DATE_FORMAT(fecha_pago, '%Y-%m') = :mes";
    $params[':mes'] = $mes;
}
if ($desde !== '') { $where[] = 'created_at >= :desde'; $params[':desde'] = $desde . ' 00:00:00'; }
if ($hasta !== '') { $where[] = 'created_at <= :hasta'; $params[':hasta'] = $hasta . ' 23:59:59'; }
$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

// -------- Conteo + paginación --------
$stc = db()->prepare('SELECT COUNT(*) FROM pagos' . $whereSql);
$stc->execute($params);
$total   = (int) $stc->fetchColumn();
$paginas = max(1, (int) ceil($total / $porPagina));
$page    = min($page, $paginas);
$off     = ($page - 1) * $porPagina;

$st = db()->prepare('SELECT * FROM pagos' . $whereSql . ' ORDER BY created_at DESC LIMIT ' . (int) $off . ', ' . (int) $porPagina);
$st->execute($params);
$filas = $st->fetchAll();

// -------- Estadísticas globales --------
$tot = db()->query("SELECT
        COUNT(*) total,
        SUM(estado='pendiente')  pend,
        SUM(estado='verificado') ver,
        SUM(estado='rechazado')  rech
    FROM pagos")->fetch();

// -------- Helper de URL conservando filtros --------
$url_con = function (array $over = []) use ($tipo, $estado, $q, $desde, $hasta, $mes, $page) {
    $base = ['tipo' => $tipo, 'estado' => $estado, 'q' => $q, 'desde' => $desde, 'hasta' => $hasta, 'mes' => $mes, 'page' => $page];
    $m = array_merge($base, $over);
    $m = array_filter($m, fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'dashboard.php' . ($m ? '?' . http_build_query($m) : '');
};

$iniReg = $total ? $off + 1 : 0;
$finReg = min($off + $porPagina, $total);

$expQ    = array_filter(['tipo' => $tipo, 'estado' => $estado, 'q' => $q, 'desde' => $desde, 'hasta' => $hasta, 'mes' => $mes], fn($v) => $v !== '');
$expBase = 'exportar.php' . ($expQ ? '?' . http_build_query($expQ) . '&' : '?');

// Lista de meses disponibles para el dropdown (solo los que tengan datos)
$mesesDisp = db()->query(
    "SELECT DATE_FORMAT(fecha_pago, '%Y-%m') AS mes, COUNT(*) AS n
     FROM pagos
     WHERE fecha_pago IS NOT NULL
     GROUP BY mes
     ORDER BY mes DESC"
)->fetchAll();
$mesesNull = (int) db()->query("SELECT COUNT(*) FROM pagos WHERE fecha_pago IS NULL")->fetchColumn();

$mesesEs = ['01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
            '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
            '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'];

require __DIR__ . '/header.php';
?>
<h1>Soportes de pago</h1>
<p class="lead">Registros recibidos desde el formulario público.</p>

<div class="stats">
  <div class="stat"><div class="n"><?= (int) $tot['total'] ?></div><div class="l">Total</div></div>
  <div class="stat"><div class="n" style="color:var(--amber)"><?= (int) $tot['pend'] ?></div><div class="l">Pendientes</div></div>
  <div class="stat"><div class="n" style="color:var(--accent)"><?= (int) $tot['ver'] ?></div><div class="l">Verificados</div></div>
  <div class="stat"><div class="n" style="color:var(--danger)"><?= (int) $tot['rech'] ?></div><div class="l">Rechazados</div></div>
</div>

<div class="tabs">
  <a href="<?= e($url_con(['estado' => '', 'page' => 1])) ?>" class="<?= $estado === '' ? 'on' : '' ?>">Todos</a>
  <a href="<?= e($url_con(['estado' => 'pendiente', 'page' => 1])) ?>" class="<?= $estado === 'pendiente' ? 'on' : '' ?>">Pendientes</a>
  <a href="<?= e($url_con(['estado' => 'verificado', 'page' => 1])) ?>" class="<?= $estado === 'verificado' ? 'on' : '' ?>">Verificados</a>
  <a href="<?= e($url_con(['estado' => 'rechazado', 'page' => 1])) ?>" class="<?= $estado === 'rechazado' ? 'on' : '' ?>">Rechazados</a>
</div>

<!-- Buscador + rango de fechas -->
<form class="filtros" method="get" action="dashboard.php">
  <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
  <input type="hidden" name="estado" value="<?= e($estado) ?>">
  <div class="f-search">
    <input type="text" name="q" value="<?= e($q) ?>" placeholder="Buscar por nombre, cédula/NIT, placa, factura, referencia, banco o celular…">
  </div>
  <label class="fl">Desde<input type="date" name="desde" value="<?= e($desde) ?>"></label>
  <label class="fl">Hasta<input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
  <label class="fl">Mes del pago
    <select name="mes">
      <option value="">(Todos)</option>
      <?php foreach ($mesesDisp as $md):
          $anio = substr($md['mes'], 0, 4);
          $mn   = substr($md['mes'], 5, 2);
          $etq  = ($mesesEs[$mn] ?? $mn) . ' ' . $anio . ' (' . (int) $md['n'] . ')';
      ?>
        <option value="<?= e($md['mes']) ?>" <?= $mes === $md['mes'] ? 'selected' : '' ?>><?= e($etq) ?></option>
      <?php endforeach; ?>
      <?php if ($mesesNull > 0): ?>
        <option value="sin" <?= $mes === 'sin' ? 'selected' : '' ?>>Sin fecha de pago (<?= $mesesNull ?>)</option>
      <?php endif; ?>
    </select>
  </label>
  <div class="acc">
    <button class="btn" type="submit">Buscar</button>
    <?php if ($q !== '' || $desde !== '' || $hasta !== '' || $mes !== ''): ?>
      <a class="btn gh" href="<?= e($url_con(['q' => '', 'desde' => '', 'hasta' => '', 'mes' => '', 'page' => 1])) ?>">Limpiar</a>
    <?php endif; ?>
    <button class="btn gh" type="button" onclick="document.getElementById('modalExp').classList.add('open')">⬇ Exportar</button>
  </div>
</form>

<div class="panel">
  <?php if (!$filas): ?>
    <div class="vacio">No hay soportes con estos filtros.</div>
  <?php else: ?>
  <div class="tabla-scroll">
  <table>
    <thead>
      <tr>
        <th>Fecha</th><th>Nombre</th><th>Cédula/NIT</th><th>Placa</th>
        <th>Factura</th><th>Valor</th><th>Estado</th><th class="right">Acción</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($filas as $f):
        $clasePill = ['pendiente' => 'p-pend', 'verificado' => 'p-ver', 'rechazado' => 'p-rech'][$f['estado']];
        $g = '<span style="color:var(--muted)">—</span>';
    ?>
      <tr>
        <td><?= e(date('d/m/Y H:i', strtotime($f['created_at']))) ?></td>
        <td><?= $f['nombre_estudiante'] ? e($f['nombre_estudiante']) : $g ?></td>
        <td><?= !empty($f['nit_cedula']) ? e($f['nit_cedula']) : $g ?></td>
        <td><?= !empty($f['placa']) ? e($f['placa']) : $g ?></td>
        <td><?= $f['numero_factura'] ? e($f['numero_factura']) : $g ?></td>
        <td><?= $f['valor_pago'] !== null ? '$' . number_format((float) $f['valor_pago'], 0, ',', '.') : $g ?></td>
        <td><span class="pill <?= $clasePill ?>"><?= ucfirst($f['estado']) ?></span></td>
        <td class="right"><a class="btn gh" href="ver.php?id=<?= (int) $f['id'] ?>">Ver</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <!-- Paginador -->
  <div class="pager">
    <div class="info">Mostrando <?= $iniReg ?>–<?= $finReg ?> de <?= $total ?></div>
    <?php if ($paginas > 1):
        $ventana = 2;
        $pa = max(1, $page - $ventana);
        $pb = min($paginas, $page + $ventana);
    ?>
    <div class="nums">
      <a class="<?= $page <= 1 ? 'off' : '' ?>" href="<?= e($url_con(['page' => $page - 1])) ?>">‹</a>
      <?php if ($pa > 1): ?>
        <a href="<?= e($url_con(['page' => 1])) ?>">1</a>
        <?php if ($pa > 2): ?><span class="off">…</span><?php endif; ?>
      <?php endif; ?>
      <?php for ($i = $pa; $i <= $pb; $i++): ?>
        <a class="<?= $i === $page ? 'on' : '' ?>" href="<?= e($url_con(['page' => $i])) ?>"><?= $i ?></a>
      <?php endfor; ?>
      <?php if ($pb < $paginas): ?>
        <?php if ($pb < $paginas - 1): ?><span class="off">…</span><?php endif; ?>
        <a href="<?= e($url_con(['page' => $paginas])) ?>"><?= $paginas ?></a>
      <?php endif; ?>
      <a class="<?= $page >= $paginas ? 'off' : '' ?>" href="<?= e($url_con(['page' => $page + 1])) ?>">›</a>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Popup exportar -->
<div class="modal" id="modalExp" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal-box">
    <h3>Exportar soportes</h3>
    <p style="color:var(--muted);font-size:.9rem;margin:4px 0 18px">
      Se exportará lo que tienes filtrado (<?= $total ?> registro<?= $total === 1 ? '' : 's' ?>).
    </p>
    <div style="display:flex;flex-direction:column;gap:10px">
      <a class="btn" href="<?= e($expBase . 'formato=csv') ?>">Descargar CSV</a>
      <a class="btn gh" href="<?= e($expBase . 'formato=xlsx') ?>">Descargar Excel (.xlsx)</a>
    </div>
    <button type="button" class="modal-cancel" onclick="document.getElementById('modalExp').classList.remove('open')">Cancelar</button>
  </div>
</div>

<style>
  .filtros{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px;
    background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;box-shadow:var(--shadow)}
  .filtros .f-search{flex:1;min-width:230px}
  .filtros input[type=text],.filtros input[type=date]{padding:10px 12px;border:1px solid var(--line-2);
    border-radius:10px;font:inherit;color:var(--text);background:#fff}
  .filtros .f-search input{width:100%}
  .filtros input:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px rgba(233,142,14,.16)}
  .filtros .fl{display:flex;flex-direction:column;gap:4px;font-size:.7rem;color:var(--muted);
    font-weight:700;text-transform:uppercase;letter-spacing:.05em}
  .filtros .acc{display:flex;gap:8px}
  .pager{display:flex;align-items:center;justify-content:space-between;gap:12px;
    padding:14px 18px;border-top:1px solid var(--line);flex-wrap:wrap}
  .pager .info{font-size:.85rem;color:var(--muted)}
  .pager .nums{display:flex;gap:6px;flex-wrap:wrap}
  .pager .nums a,.pager .nums span{padding:7px 12px;border-radius:9px;font-size:.85rem;font-weight:700;
    text-decoration:none;border:1px solid var(--line);color:var(--text-2);background:#fff}
  .pager .nums a:hover{border-color:var(--brand);color:var(--brand)}
  .pager .nums .on{background:var(--brand);color:#fff;border-color:var(--brand)}
  .pager .nums .off{opacity:.4;pointer-events:none}
  @media(max-width:680px){.filtros .acc .btn{flex:1}}
  .modal{position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;
    justify-content:center;z-index:50;padding:20px}
  .modal.open{display:flex}
  .modal-box{background:#fff;border-radius:16px;padding:26px;width:360px;max-width:100%;
    box-shadow:0 30px 70px -25px rgba(0,0,0,.5)}
  .modal-box h3{margin:0;font-weight:800;font-size:1.2rem}
  .modal-box .btn{text-decoration:none}
  .modal-cancel{margin-top:14px;width:100%;background:none;border:none;color:var(--muted);
    font:inherit;font-weight:700;cursor:pointer;padding:8px}
  .modal-cancel:hover{color:var(--text)}
</style>
<?php require __DIR__ . '/footer.php'; ?>
