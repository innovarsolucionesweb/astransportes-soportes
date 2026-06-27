<?php
// admin/consulta.php — Modulo de consulta transversal
// Busca un pago en 3 fuentes: soportes (pagos), banco (extracto_movs), facturas pagadas.
// Devuelve estado: Ingresado / Identificado pendiente / Sin identificar.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

$valor    = trim((string) ($_GET['v'] ?? ''));
$desde    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde'] ?? '') ? $_GET['desde'] : '';
$hasta    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'] ?? '') ? $_GET['hasta'] : '';
$texto    = trim((string) ($_GET['q'] ?? ''));

$valNum   = $valor !== '' ? (int) preg_replace('/[^\d]/', '', $valor) : null;
$buscando = $valNum !== null || $desde !== '' || $hasta !== '' || $texto !== '';

$resultados = [];

if ($buscando) {
    $pdo = db();

    // ===== 1) Buscar en SOPORTES (tabla pagos) =====
    $w = []; $p = [];
    if ($valNum !== null)  { $w[] = 'valor_pago = :v';            $p[':v'] = $valNum; }
    if ($desde !== '')     { $w[] = 'fecha_pago >= :d';           $p[':d'] = $desde; }
    if ($hasta !== '')     { $w[] = 'fecha_pago <= :h';           $p[':h'] = $hasta; }
    if ($texto !== '') {
        $w[] = '(referencia LIKE :t OR numero_factura LIKE :t OR nit_cedula LIKE :t OR nombre_estudiante LIKE :t OR placa LIKE :t)';
        $p[':t'] = '%' . $texto . '%';
    }
    if ($w) {
        $sql = "SELECT id, fecha_pago, valor_pago, banco, referencia, numero_factura,
                       nit_cedula, nombre_estudiante AS nombre, placa, estado,
                       factura_aplicada_tipo, factura_aplicada_id, factura_aplicada_num,
                       created_at, ocr_json
                FROM pagos
                WHERE " . implode(' AND ', $w) . "
                ORDER BY COALESCE(fecha_pago, DATE(created_at)) DESC, id DESC
                LIMIT 50";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            // RC: se busca en ocr_json o en factura_aplicada_num
            $rc = '';
            if (!empty($r['factura_aplicada_num'])) { $rc = $r['factura_aplicada_num']; }

            // Estado del soporte:
            //  - verificado + factura_aplicada -> Ingresado
            //  - verificado sin factura        -> Identificado pendiente
            //  - pendiente o rechazado         -> Pendiente
            if ($r['estado'] === 'verificado' && !empty($r['factura_aplicada_id'])) {
                $est = 'ingresado';
            } elseif ($r['estado'] === 'verificado') {
                $est = 'identificado_pendiente';
            } elseif ($r['estado'] === 'pendiente') {
                $est = 'sin_identificar';
            } else {
                $est = 'rechazado';
            }

            $resultados[] = [
                'origen'        => 'Soporte',
                'fecha'         => $r['fecha_pago'] ?: substr($r['created_at'], 0, 10),
                'valor'         => (float) $r['valor_pago'],
                'banco'         => $r['banco'] ?: '—',
                'referencia'    => $r['referencia'] ?: '',
                'identif'       => trim(($r['nombre'] ?: '') . ($r['placa'] ? ' · ' . $r['placa'] : '') . ($r['nit_cedula'] ? ' · NIT ' . $r['nit_cedula'] : '')),
                'rc'            => $rc,
                'estado'        => $est,
                'enlace'        => 'ver.php?id=' . (int) $r['id'],
                'id_origen'     => '#' . $r['id'],
            ];
        }
    }

    // ===== 2) Buscar en BANCO (extracto_movs, solo ingresos) =====
    $w = ['m.es_ingreso = 1']; $p = [];
    if ($valNum !== null)  { $w[] = 'm.valor = :v';            $p[':v'] = $valNum; }
    if ($desde !== '')     { $w[] = 'm.fecha_mov >= :d';       $p[':d'] = $desde; }
    if ($hasta !== '')     { $w[] = 'm.fecha_mov <= :h';       $p[':h'] = $hasta; }
    if ($texto !== '') {
        $w[] = '(m.referencia LIKE :t OR m.descripcion LIKE :t OR m.nit_nombre LIKE :t OR m.rc LIKE :t)';
        $p[':t'] = '%' . $texto . '%';
    }
    $sql = "SELECT m.id, m.fecha_mov, m.valor, m.canal, m.descripcion, m.referencia,
                   m.nit_nombre, m.rc, m.estado_gestion, m.cartera_tipo, m.soporte_id,
                   e.cuenta, e.archivo_nombre, e.id AS ext_id
            FROM extracto_movs m
            JOIN extractos e ON e.id = m.extracto_id
            WHERE " . implode(' AND ', $w) . "
            ORDER BY m.fecha_mov DESC, m.id DESC
            LIMIT 50";
    $st = $pdo->prepare($sql);
    $st->execute($p);
    foreach ($st->fetchAll() as $r) {
        // Estado:
        //  - Tiene RC                              -> Ingresado
        //  - Tiene NIT/nombre pero sin RC          -> Identificado pendiente
        //  - Sin nada                              -> Sin identificar
        if (!empty($r['rc'])) {
            $est = 'ingresado';
        } elseif (!empty($r['nit_nombre']) || !empty($r['soporte_id'])) {
            $est = 'identificado_pendiente';
        } else {
            $est = 'sin_identificar';
        }

        $identif = trim((string) $r['nit_nombre']);
        if ($identif === '') { $identif = mb_substr((string) $r['descripcion'], 0, 50); }

        $resultados[] = [
            'origen'      => 'Banco',
            'fecha'       => $r['fecha_mov'],
            'valor'       => (float) $r['valor'],
            'banco'       => 'Bancolombia · ' . ($r['canal'] ?: 'CTA ' . substr((string) $r['cuenta'], -4)),
            'referencia'  => $r['referencia'] ?: '',
            'identif'     => $identif,
            'rc'          => $r['rc'] ?: '',
            'estado'      => $est,
            'enlace'      => 'bancos.php?id=' . (int) $r['ext_id'] . '#m' . (int) $r['id'],
            'id_origen'   => 'mov#' . $r['id'],
        ];
    }
}

// Ordenar resultados unificados por fecha DESC
usort($resultados, fn($a, $b) => strcmp($b['fecha'] ?? '', $a['fecha'] ?? ''));

require __DIR__ . '/header.php';
?>
<div class="cab-pag">
  <h1>Consulta de pagos</h1>
  <p class="sub">Busca un pago por valor, fecha o texto. Cruza soportes y movimientos del banco.</p>
</div>

<form class="filtros" method="get" action="consulta.php">
  <label class="fl">Valor
    <input type="text" name="v" value="<?= e($valor) ?>" placeholder="Ej: 193000" inputmode="numeric">
  </label>
  <label class="fl">Desde<input type="date" name="desde" value="<?= e($desde) ?>"></label>
  <label class="fl">Hasta<input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
  <div class="f-search">
    <input type="text" name="q" value="<?= e($texto) ?>" placeholder="Buscar texto: referencia, NIT, nombre, RC, placa, factura…">
  </div>
  <div class="acc">
    <button class="btn" type="submit">Buscar</button>
    <?php if ($buscando): ?>
      <a class="btn gh" href="consulta.php">Limpiar</a>
    <?php endif; ?>
  </div>
</form>

<div class="panel">
  <?php if (!$buscando): ?>
    <div class="vacio">
      Ingresa un valor, fecha o texto para buscar.
      <br><small>Por ejemplo: valor <code>193000</code> y fecha <code>desde 09/06</code>.</small>
    </div>
  <?php elseif (!$resultados): ?>
    <div class="vacio">No se encontraron pagos con esos criterios.</div>
  <?php else: ?>
    <div class="tabla-scroll">
      <table>
        <thead>
          <tr>
            <th>Fecha</th>
            <th>Origen</th>
            <th>Valor</th>
            <th>Banco / Canal</th>
            <th>Referencia</th>
            <th>Identificacion</th>
            <th>RC</th>
            <th>Estado</th>
            <th class="right">Accion</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($resultados as $r):
            $color = 'gris';
            $label = 'Sin identificar';
            if ($r['estado'] === 'ingresado')              { $color = 'verde';    $label = 'Ingresado'; }
            elseif ($r['estado'] === 'identificado_pendiente') { $color = 'amarillo'; $label = 'Identificado pendiente'; }
            elseif ($r['estado'] === 'sin_identificar')        { $color = 'gris';     $label = 'Sin identificar'; }
            elseif ($r['estado'] === 'rechazado')              { $color = 'rojo';     $label = 'Rechazado'; }
          ?>
            <tr>
              <td><?= e($r['fecha'] ? date('d/m/Y', strtotime($r['fecha'])) : '—') ?></td>
              <td><span class="tag tag-<?= e(strtolower($r['origen'])) ?>"><?= e($r['origen']) ?></span> <small><?= e($r['id_origen']) ?></small></td>
              <td><strong>$<?= number_format($r['valor'], 0, ',', '.') ?></strong></td>
              <td><?= e($r['banco']) ?></td>
              <td><?php if ($r['referencia'] !== ''): ?><code><?= e($r['referencia']) ?></code><?php else: ?><span class="muted">—</span><?php endif; ?></td>
              <td><?= e($r['identif'] ?: '—') ?></td>
              <td><?php if ($r['rc'] !== ''): ?><strong><?= e($r['rc']) ?></strong><?php else: ?><span class="muted">—</span><?php endif; ?></td>
              <td><span class="estado-pill ep-<?= $color ?>"><?= e($label) ?></span></td>
              <td class="right"><a href="<?= e($r['enlace']) ?>" class="btn-sm">Ver ↗</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="resumen">
      <strong><?= count($resultados) ?></strong> resultado(s).
    </div>
  <?php endif; ?>
</div>

<style>
  .cab-pag h1{margin:0 0 4px;font-size:1.4rem}
  .cab-pag .sub{margin:0 0 18px;color:var(--text-2);font-size:.88rem}
  .tag-soporte{background:#E8EFE3;color:#2E7D4F}
  .tag-banco{background:#E5EAF5;color:#385498}
  .estado-pill{display:inline-block;padding:3px 10px;border-radius:12px;font-size:.75rem;font-weight:700;letter-spacing:.02em;text-transform:uppercase}
  .ep-verde{background:#D6EFE0;color:#2E7D4F}
  .ep-amarillo{background:#FBF4DC;color:#7A5410}
  .ep-gris{background:#E5E5E5;color:#555}
  .ep-rojo{background:#FBE7E4;color:#7A1F12}
  .resumen{padding:10px 4px;color:var(--text-2);font-size:.85rem}
  .btn-sm{padding:4px 10px;background:#fff;border:1px solid var(--line);border-radius:6px;font-size:.78rem;font-weight:700;text-decoration:none;color:var(--text)}
  .btn-sm:hover{border-color:var(--brand);color:var(--brand)}
  code{background:#EFEFEF;padding:1px 5px;border-radius:4px;font-size:.82rem}
  .muted{color:var(--muted)}
</style>

<?php require __DIR__ . '/footer.php'; ?>
