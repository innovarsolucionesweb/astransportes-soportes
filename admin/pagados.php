<?php
/**
 * pagados.php — Vista espejo de facturas pagadas.
 *
 * SOLO LECTURA: lee directo de la BD del sistema de facturación
 * (wwwastra_admin_fac) por la conexión 'cartera_db' que ya existe.
 * No hace ningún INSERT/UPDATE/DELETE contra esas tablas.
 *
 * Pestañas: afiliado | escolar | clientes
 * Buscador universal: factura, NIT, nombre, placa, concepto...
 * Filtros: rango de fechas. Paginación. Exportación a Excel.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/cartera.php';
require_once __DIR__ . '/../includes/notificaciones.php';

$titulo = 'Facturas pagadas';

require_once __DIR__ . '/_pagados_helpers.php';

/* ---------- Parámetros ---------- */
$mapas  = pag_mapa();
$tipo   = $_GET['tipo'] ?? 'afiliado';
if (!isset($mapas[$tipo])) { $tipo = 'afiliado'; }
$m      = $mapas[$tipo];

$q      = trim((string) ($_GET['q'] ?? ''));
$desde  = trim((string) ($_GET['desde'] ?? ''));
$hasta  = trim((string) ($_GET['hasta'] ?? ''));
$origen = (string) ($_GET['origen'] ?? '');   // '' | manual | wompi
$rcFiltro = (string) ($_GET['rc'] ?? '');       // '' | con | sin
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$por    = 25;
$off    = ($pagina - 1) * $por;

[$where, $params] = pag_filtros($m, $q, $desde, $hasta, $origen);

/* ---------- Filtro por RC (Con RC / Sin RC) cruzando con la BD de soportes ---------- */
if ($rcFiltro === 'con' || $rcFiltro === 'sin') {
    $colFactF = trim((string) ($m['col_fact'] ?? ''), '`');
    $factsConRc = [];
    try {
        foreach (db()->query("SELECT DISTINCT factura_aplicada_ref AS f FROM extracto_movs WHERE rc IS NOT NULL AND rc <> '' AND factura_aplicada_ref IS NOT NULL AND factura_aplicada_ref <> ''")->fetchAll() as $r) {
            $fk = trim((string) $r['f']); if ($fk !== '') { $factsConRc[$fk] = true; }
        }
        foreach (db()->query("SELECT DISTINCT factura_ref AS f FROM rc_facturas WHERE rc IS NOT NULL AND rc <> '' AND factura_ref <> ''")->fetchAll() as $r) {
            $fk = trim((string) $r['f']); if ($fk !== '') { $factsConRc[$fk] = true; }
        }
    } catch (Throwable $e) { /* si falla, no aplicamos el filtro para no romper la pantalla */ }

    $lista = array_keys($factsConRc);
    if ($rcFiltro === 'con') {
        if (!$lista) {
            $where = ($where !== '' ? $where . ' AND ' : 'WHERE ') . '1 = 0';
        } else {
            $ix = 0; $ph = [];
            foreach ($lista as $f) { $k = ':rcf' . $ix++; $ph[] = $k; $params[$k] = $f; }
            $where = ($where !== '' ? $where . ' AND ' : 'WHERE ') . "`{$colFactF}` IN (" . implode(',', $ph) . ')';
        }
    } else {
        if ($lista) {
            $ix = 0; $ph = [];
            foreach ($lista as $f) { $k = ':rcf' . $ix++; $ph[] = $k; $params[$k] = $f; }
            $where = ($where !== '' ? $where . ' AND ' : 'WHERE ') . "`{$colFactF}` NOT IN (" . implode(',', $ph) . ')';
        }
    }
}
$pdo = cartera_db();

/* ---------- Guardar / cambiar RC (recibo de caja) en rc_facturas (BD soportes) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['accion'] ?? ''), ['guardar_rc', 'cambiar_rc'], true)) {
    $volver = 'pagados.php?' . http_build_query($_GET);
    if (function_exists('verificar_csrf') && !verificar_csrf()) {
        header('Location: ' . $volver); exit;
    }
    $facRef = trim((string) ($_POST['factura_ref'] ?? ''));
    $rcTipo = trim((string) ($_POST['cartera_tipo'] ?? ''));
    $u2 = function_exists('usuario_actual') ? usuario_actual() : ['nombre' => null];
    if ($facRef !== '') {
        if (($_POST['accion'] ?? '') === 'cambiar_rc') {
            // Quitar el RC de esta factura (para volver a capturarlo)
            try { db()->prepare('DELETE FROM rc_facturas WHERE factura_ref = :f')->execute([':f' => $facRef]); }
            catch (Throwable $e) { /* noop */ }
            try { db()->prepare("UPDATE extracto_movs SET rc = NULL WHERE factura_aplicada_ref = :f")->execute([':f' => $facRef]); }
            catch (Throwable $e) { /* noop */ }
        } else {
            // Guardar RC vía función central (sincroniza + detecta conflictos)
            $rcNew = trim((string) ($_POST['rc'] ?? ''));
            if ($rcNew !== '' && function_exists('rc_set_factura')) {
                $res = rc_set_factura($facRef, $rcNew, $rcTipo !== '' ? $rcTipo : null, $u2['nombre'] ?? null);
                // Si hubo conflicto, se generó una notificación automáticamente.
                $_SESSION['rc_flash'] = $res['mensaje'] ?? '';
            }
        }
    }
    header('Location: ' . $volver); exit;
}

/* ---------- Exportar Excel (mismo motor que /facturacion) ---------- */
if (($_GET['exp'] ?? '') === '1') {
    if (!$pdo) { http_response_code(500); die('Sin conexión a cartera.'); }

    /* === Export IDÉNTICO al de /facturacion (exportar_facturas_pagadas.php) ===
       Mismas columnas, mismo nombre de archivo y mismo formato. Lee la misma BD
       por cartera_db(), así que la descarga sale calcada. Mantiene el filtro Origen. */
    $EXP_METODO = "CASE WHEN JSON_VALID(data) THEN COALESCE("
        . "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(data,'$.motivo')),'null'),''),"
        . "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(data,'$.data.transaction.payment_method_type')),'null'),'')"
        . ") ELSE NULL END";
    $EXP_BRAND = "CASE WHEN JSON_VALID(data) THEN COALESCE("
        . "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(data,'$.data.transaction.payment_method.extra.financial_institution_name')),'null'),''),"
        . "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(data,'$.data.transaction.payment_method.extra.brand')),'null'),'')"
        . ") ELSE NULL END";

    $expCfg = [
        'escolar' => [
            'tabla'     => 'facturas_pagadas',
            'columnas'  => [
                'Nit Cliente'     => 'NIT_CLIENTE',
                'Factura/Nota'    => '`FACTURA/NOTA`',
                'Fecha'           => "SUBSTRING_INDEX(fecha_creacion,' ',1)",
                'Hora'            => "IF(LOCATE(' ',fecha_creacion) > 0, SUBSTRING_INDEX(fecha_creacion,' ',-1), '')",
                'Valor Facturado' => 'VALOR_FACTURADO',
                'Nombre Cliente'  => 'NOMBRE_CLIENTE',
                'Metodo Pago'     => $EXP_METODO,
                'Brand'           => $EXP_BRAND,
            ],
            'moneda'    => ['Valor Facturado'],
            'col_fecha' => 'fecha_creacion',
            'buscables' => ['NIT_CLIENTE', '`FACTURA/NOTA`', 'NOMBRE_CLIENTE', 'VALOR_FACTURADO'],
        ],
        'afiliado' => [
            'tabla'     => 'facturas_pagadas_afiliado',
            'columnas'  => [
                'FECHA'                => 'fecha',
                'PLACA'                => 'PLACA',
                'CEDULA'               => 'NIT_CEDULA',
                'NOMBRE TRANSPORTADOR' => 'NOMBRE_TRANSPORTADOR',
                'DOCUM'                => 'FACTURA',
                'DESCRIPCION'          => 'DESCON',
                'VALOR'                => 'VALOR',
                'Anulada'              => 'ANULADA',
                'Metodo de Pago'       => $EXP_METODO,
                'Brand'                => $EXP_BRAND,
            ],
            'moneda'    => ['VALOR'],
            'col_fecha' => 'fecha',
            'buscables' => ['NIT_CEDULA', 'FACTURA', 'NOMBRE_TRANSPORTADOR', 'PLACA', 'DESCON', 'VALOR'],
        ],
        'clientes' => [
            'tabla'     => 'facturas_pagadas_clientes',
            'columnas'  => [
                'Tipo Contrato'   => 'TIPO_CONTRATO',
                'Asesor'          => 'ASESOR',
                'Nombre Asesor'   => 'NOMBRE_ASESOR',
                'Nit Cliente'     => 'NIT_CLIENTE',
                'Nombre Cliente'  => 'NOMBRE_CLIENTE',
                'Contrato'        => 'CONTRATO',
                'Concepto'        => 'CONCEPTO',
                'Nombre Concepto' => 'NOMBRE_CONCEPTO',
                'Centro'          => 'CENTRO',
                'Factura Nota'    => 'FACTURA_NOTA',
                'Fecha'           => 'FECHA_2',
                'Valor Facturado' => 'VALOR_FACTURADO',
                'Valor Pagado'    => 'VALOR_PAGADO',
                'Utilidad'        => 'UTILIDAD',
                'Metodo Pago'     => $EXP_METODO,
                'Brand'           => $EXP_BRAND,
            ],
            'moneda'    => ['Valor Facturado', 'Valor Pagado', 'Utilidad'],
            'col_fecha' => 'FECHA_2',
            'buscables' => ['NIT_CLIENTE', 'FACTURA_NOTA', 'NOMBRE_CLIENTE', 'NOMBRE_ASESOR', 'CONTRATO', 'VALOR_FACTURADO'],
        ],
    ];
    $cfg = $expCfg[$tipo] ?? $expCfg['afiliado'];

    $selExp = []; $ix = 0;
    foreach ($cfg['columnas'] as $expr) { $selExp[] = $expr . ' AS c' . $ix++; }
    $sqlE = 'SELECT ' . implode(', ', $selExp) . ' FROM `' . $cfg['tabla'] . '`';

    $condE = []; $parE = [];
    if ($q !== '') {
        $orE = [];
        foreach ($cfg['buscables'] as $cb) { $orE[] = $cb . ' LIKE ?'; $parE[] = '%' . $q . '%'; }
        $condE[] = '(' . implode(' OR ', $orE) . ')';
    }
    if ($desde !== '') { $condE[] = 'DATE(`' . $cfg['col_fecha'] . '`) >= ?'; $parE[] = $desde; }
    if ($hasta !== '') { $condE[] = 'DATE(`' . $cfg['col_fecha'] . '`) <= ?'; $parE[] = $hasta; }
    if ($origen === 'manual') {
        $condE[] = "JSON_EXTRACT(`data`, '$.origen') = '\"soporte_manual\"'";
    } elseif ($origen === 'wompi') {
        $condE[] = "(JSON_EXTRACT(`data`, '$.origen') IS NULL OR JSON_EXTRACT(`data`, '$.origen') <> '\"soporte_manual\"')";
    }
    if ($condE) { $sqlE .= ' WHERE ' . implode(' AND ', $condE); }
    $sqlE .= ' ORDER BY id DESC';

    $stE = $pdo->prepare($sqlE);
    $stE->execute($parE);

    $labels = array_keys($cfg['columnas']);
    $nCols  = count($labels);
    $idxMoney = [];
    foreach ($labels as $pos => $lab) { if (in_array($lab, $cfg['moneda'], true)) { $idxMoney[$pos] = true; } }

    $escX  = fn($s) => htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $celda = fn($v) => '<c t="inlineStr"><is><t xml:space="preserve">' . $v . '</t></is></c>';

    $filas = '<row r="1">';
    foreach ($labels as $lab) { $filas .= $celda($escX($lab)); }
    $filas .= '</row>';
    $rN = 2;
    while ($row = $stE->fetch(PDO::FETCH_NUM)) {
        $filas .= '<row r="' . $rN . '">';
        foreach ($row as $pos => $v) {
            $v = $v === null ? '' : (string) $v;
            if (strtolower($v) === 'undefined') { $v = 'No Definido'; }
            if ($v === '' && ($pos === $nCols - 1 || $pos === $nCols - 2)) { $v = 'No Definido'; }
            if (isset($idxMoney[$pos]) && $v !== '' && is_numeric($v)) { $v = '$ ' . number_format((float) $v, 0, ',', '.'); }
            $filas .= $celda($escX($v));
        }
        $filas .= '</row>';
        $rN++;
    }

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>' . $filas . '</sheetData></worksheet>';
    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>';
    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';

    if (!class_exists('ZipArchive')) { http_response_code(500); die('ZipArchive no disponible.'); }
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', $contentTypes);
    $z->addFromString('_rels/.rels', $rootRels);
    $z->addFromString('xl/workbook.xml', $workbookXml);
    $z->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $z->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $z->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="SISTEMA CONTROL  Facturas Pagadas.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp); @unlink($tmp);
    exit;
}

/* ---------- Descarga masiva: redirigir a recibos_zip.php ---------- */
if (($_GET['zip'] ?? '') === '1') {
    $qs = $_GET; unset($qs['zip']);
    header('Location: recibos_zip.php?' . http_build_query($qs));
    exit;
}

/* ---------- Datos para tabla ---------- */
$total = 0; $rows = []; $err = '';
$zipErr = trim((string) ($_GET['zip_err'] ?? ''));
if ($zipErr !== '') { $err = mb_substr($zipErr, 0, 300); }
if (!$pdo) {
    $err = 'No hay conexión con la base de cartera.';
} else {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM `{$m['tabla']}` $where");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        $sel = [];
        foreach ($m['columnas'] as $c) { $sel[] = $c[0]; }
        $sel[] = "JSON_EXTRACT(`data`, '$.origen') AS origen";
        $sql = "SELECT id, " . implode(', ', $sel) . " FROM `{$m['tabla']}` $where
                ORDER BY `{$m['col_fecha']}` DESC, id DESC LIMIT $por OFFSET $off";
        $st  = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        $err = 'No se pudieron leer las pagadas: ' . $e->getMessage();
    }
}

// --- RC (recibo de caja) traido del banco, cruzando por numero de factura ---
$rcPorFactura = [];
if ($rows) {
    $colFact = trim((string) ($m['col_fact'] ?? ''), '`');
    $facturas = [];
    foreach ($rows as $rr) {
        $fv = trim((string) ($rr[$colFact] ?? ''));
        if ($fv !== '') { $facturas[$fv] = true; }
    }
    if ($facturas) {
        $facturas = array_keys($facturas);
        $ph = implode(',', array_fill(0, count($facturas), '?'));
        try {
            $stRc = db()->prepare(
                "SELECT factura_aplicada_ref AS f, rc
                   FROM extracto_movs
                  WHERE rc IS NOT NULL AND rc <> '' AND factura_aplicada_ref IN ($ph)"
            );
            $stRc->execute($facturas);
            foreach ($stRc->fetchAll() as $rrc) {
                $fk = trim((string) $rrc['f']);
                if ($fk !== '' && !isset($rcPorFactura[$fk])) {
                    $rcPorFactura[$fk] = (string) $rrc['rc'];
                }
            }
        } catch (Throwable $e) { /* si falla el cruce, simplemente no se muestran RC */ }
        // Completar con RC guardados manualmente en rc_facturas (sin pisar los del banco)
        try {
            $stRc2 = db()->prepare("SELECT factura_ref AS f, rc FROM rc_facturas WHERE factura_ref IN ($ph)");
            $stRc2->execute($facturas);
            foreach ($stRc2->fetchAll() as $rrc2) {
                $fk2 = trim((string) $rrc2['f']);
                if ($fk2 !== '' && !isset($rcPorFactura[$fk2])) {
                    $rcPorFactura[$fk2] = (string) $rrc2['rc'];
                }
            }
        } catch (Throwable $e) { /* noop */ }
    }
}
// --- PDF del recibo de caja: mapa factura -> id en rc_pdfs (para enlazar al PDF) ---
$rcPdfIdPorFactura = [];
if ($rcPorFactura) {
    // RCs unicos que ya tenemos por factura
    $rcsUnicos = array_values(array_unique(array_map('strval', $rcPorFactura)));
    if ($rcsUnicos) {
        $phRc = implode(',', array_fill(0, count($rcsUnicos), '?'));
        $rcToPdfId = [];
        try {
            $stPdf = db()->prepare("SELECT rc, id FROM rc_pdfs WHERE rc IN ($phRc)");
            $stPdf->execute($rcsUnicos);
            foreach ($stPdf->fetchAll() as $rp) {
                $rck = trim((string) $rp['rc']);
                if ($rck !== '' && !isset($rcToPdfId[$rck])) { $rcToPdfId[$rck] = (int) $rp['id']; }
            }
        } catch (Throwable $e) { /* si falla, simplemente no hay enlaces a PDF */ }
        // mapear factura -> id del pdf, via su numero de rc
        foreach ($rcPorFactura as $fac => $rcNum) {
            $rcNum = (string) $rcNum;
            if (isset($rcToPdfId[$rcNum])) { $rcPdfIdPorFactura[$fac] = $rcToPdfId[$rcNum]; }
        }
    }
}
$paginas = max(1, (int) ceil($total / $por));

require __DIR__ . '/header.php';

/** Helper para conservar filtros en los enlaces. */
function pag_url(array $extra = []): string
{
    $q = array_merge($_GET, $extra);
    return 'pagados.php?' . http_build_query($q);
}
?>
<h1>Facturas pagadas</h1>
<p class="lead">Consulta de las facturas pagadas registradas en cartera. Solo lectura — los cambios se hacen en el sistema de facturación.</p>

<?php if ($err): ?><div class="aviso mal"><?= e($err) ?></div><?php endif; ?>

<!-- Pestañas -->
<div class="tabs2">
  <?php foreach ($mapas as $k => $mm):
      $aQS = $_GET; $aQS['tipo'] = $k; unset($aQS['p']);
  ?>
    <a class="<?= $tipo === $k ? 'on' : '' ?>" href="pagados.php?<?= e(http_build_query($aQS)) ?>"><?= e($mm['etiq']) ?></a>
  <?php endforeach; ?>
</div>

<!-- Filtros -->
<form method="get" class="filtros panel">
  <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
  <div class="filtros-in">
    <label class="crece">
      <span>Buscar</span>
      <input type="text" name="q" value="<?= e($q) ?>" placeholder="Factura, NIT, nombre, placa, concepto…" autofocus>
    </label>
    <label>
      <span>Desde</span>
      <input type="date" name="desde" value="<?= e($desde) ?>">
    </label>
    <label>
      <span>Hasta</span>
      <input type="date" name="hasta" value="<?= e($hasta) ?>">
    </label>
    <label>
      <span>RC</span>
      <select name="rc">
        <option value=""    <?= $rcFiltro === ''    ? 'selected' : '' ?>>Todos</option>
        <option value="con" <?= $rcFiltro === 'con' ? 'selected' : '' ?>>Con RC</option>
        <option value="sin" <?= $rcFiltro === 'sin' ? 'selected' : '' ?>>Sin RC</option>
      </select>
    </label>
    <label>
      <span>Origen</span>
      <select name="origen">
        <option value="">Todos</option>
        <option value="manual" <?= $origen === 'manual' ? 'selected' : '' ?>>Manual (este sistema)</option>
        <option value="wompi"  <?= $origen === 'wompi'  ? 'selected' : '' ?>>Wompi / Otros</option>
      </select>
    </label>
    <div class="acc">
      <button class="btn" type="submit">Buscar</button>
      <a class="btn gh" href="pagados.php?tipo=<?= e($tipo) ?>">Limpiar</a>
      <a class="btn g" href="<?= e(pag_url(['exp' => 1])) ?>">📥 Excel</a>
      <a class="btn gh" href="<?= e(pag_url(['zip' => 1])) ?>" title="Descarga hasta 200 recibos en un ZIP, respetando los filtros">📦 Recibos (ZIP)</a>
    </div>
  </div>
</form>

<div class="panel">
  <div class="panel-h pg">
    <span><?= number_format($total, 0, ',', '.') ?> resultado<?= $total === 1 ? '' : 's' ?></span>
    <?php if ($q || $desde || $hasta || $origen): ?>
      <span class="filtros-on">filtros activos</span>
    <?php endif; ?>
  </div>
  <div class="tabla-scroll">
  <table class="t-pag">
    <thead>
      <tr>
        <?php foreach ($m['columnas'] as $c): ?>
          <th><?= e(strtoupper($c[1])) ?></th>
        <?php endforeach; ?>
        <th>RC</th>
        <th>ORIGEN</th>
        <th>RECIBO</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $row):
        $or = trim((string) ($row['origen'] ?? ''), '"');
        $esManual = $or === 'soporte_manual';
      ?>
        <tr class="<?= $esManual ? 'es-manual' : '' ?>">
          <?php foreach ($m['columnas'] as $c):
              $key = trim($c[0], '`');
              $v   = $row[$key] ?? '';
          ?>
            <td<?= $key === $m['col_valor'] ? ' class="right valor"' : '' ?>>
              <?php if ($key === $m['col_valor']): ?>
                $<?= number_format((float) $v, 0, ',', '.') ?>
              <?php else: ?>
                <?= e((string) $v) ?: '<span class="m">—</span>' ?>
              <?php endif; ?>
            </td>
          <?php endforeach; ?>
          <td>
            <?php
              $facCruce = trim((string) ($row[trim((string) ($m['col_fact'] ?? ''), '`')] ?? ''));
              $rcVal = $facCruce !== '' ? ($rcPorFactura[$facCruce] ?? '') : '';
            ?>
            <?php if ($rcVal !== ''): ?>
              <?php $pdfId = $facCruce !== '' ? ($rcPdfIdPorFactura[$facCruce] ?? 0) : 0; ?>
              <?php if ($pdfId): ?>
                <a href="recibos_caja.php?descargar=<?= (int) $pdfId ?>" target="_blank" rel="noopener" title="Ver el PDF del recibo de caja" style="color:#2E7D4F;font-weight:700;text-decoration:none;border-bottom:1px dotted #2E7D4F"><?= e($rcVal) ?> &#128196;</a>
              <?php else: ?>
                <strong style="color:#2E7D4F"><?= e($rcVal) ?></strong>
              <?php endif; ?>
              <?php if ($facCruce !== ''): ?>
              <form method="post" style="display:inline;margin-left:4px">
                <?php if (function_exists('csrf_campo')) { echo csrf_campo(); } ?>
                <input type="hidden" name="accion" value="cambiar_rc">
                <input type="hidden" name="factura_ref" value="<?= e($facCruce) ?>">
                <button type="submit" class="lnk" style="font-size:.72rem;color:#999" title="Quitar este RC para volver a capturarlo">cambiar</button>
              </form>
              <?php endif; ?>
            <?php elseif ($facCruce !== ''): ?>
              <form method="post" style="display:flex;gap:4px;align-items:center">
                <?php if (function_exists('csrf_campo')) { echo csrf_campo(); } ?>
                <input type="hidden" name="accion" value="guardar_rc">
                <input type="hidden" name="factura_ref" value="<?= e($facCruce) ?>">
                <input type="hidden" name="cartera_tipo" value="<?= e($tipo) ?>">
                <input type="text" name="rc" maxlength="60" placeholder="RC" style="width:70px;padding:3px 6px;border:1px solid #ccc;border-radius:6px;font-size:.78rem">
                <button type="submit" class="btn gh" style="padding:3px 8px;font-size:.74rem">Guardar</button>
              </form>
            <?php else: ?>
              <span class="m">&mdash;</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($esManual): ?>
              <span class="oo om">Manual</span>
            <?php else: ?>
              <span class="oo ow">Wompi/Otros</span>
            <?php endif; ?>
          </td>
          <td>
            <a class="btn-rec" target="_blank" rel="noopener"
               href="recibo.php?tipo=<?= e($tipo) ?>&id=<?= (int) $row['id'] ?>"
               title="Ver / descargar recibo">📄 Recibo</a>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
        <tr><td colspan="<?= count($m['columnas']) + 3 ?>" class="vacio">Sin resultados con esos filtros.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
  </div>

  <?php if ($paginas > 1): ?>
  <div class="pager">
    <a class="btn gh chico <?= $pagina <= 1 ? 'off' : '' ?>" href="<?= e(pag_url(['p' => max(1, $pagina - 1)])) ?>">← Anterior</a>
    <span class="pag-info">Página <strong><?= $pagina ?></strong> de <?= $paginas ?></span>
    <a class="btn gh chico <?= $pagina >= $paginas ? 'off' : '' ?>" href="<?= e(pag_url(['p' => min($paginas, $pagina + 1)])) ?>">Siguiente →</a>
  </div>
  <?php endif; ?>
</div>

<style>
  .aviso{padding:11px 14px;border-radius:9px;margin-bottom:18px;font-size:.9rem;font-weight:600}
  .aviso.mal{background:#F9E7E4;color:var(--danger)}
  .tabs2{display:flex;gap:4px;border-bottom:2px solid var(--line);margin-bottom:18px}
  .tabs2 a{padding:11px 18px;text-decoration:none;font-weight:600;font-size:.9rem;
    color:var(--text-2);border-bottom:3px solid transparent;margin-bottom:-2px}
  .tabs2 a:hover{color:var(--text)}
  .tabs2 a.on{color:var(--brand-d);border-bottom-color:var(--brand)}
  .filtros{margin-bottom:18px}
  .filtros-in{display:flex;align-items:flex-end;gap:12px;padding:14px 18px;flex-wrap:wrap}
  .filtros-in label{display:flex;flex-direction:column;gap:4px;font-size:.7rem;font-weight:700;
    text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
  .filtros-in label.crece{flex:1;min-width:240px}
  .filtros-in input,.filtros-in select{padding:8px 11px;border:1px solid var(--line);
    border-radius:8px;font:inherit;font-size:.88rem;color:var(--text);background:#fff}
  .filtros-in label.crece input{width:100%}
  .filtros-in input:focus,.filtros-in select:focus{outline:none;border-color:var(--brand);
    box-shadow:0 0 0 2px rgba(233,142,14,.18)}
  .filtros-in .acc{display:flex;gap:8px;flex-wrap:wrap}
  .panel-h.pg{display:flex;align-items:center;justify-content:space-between;padding:13px 18px;
    font-weight:700;font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;
    color:var(--ink-soft);border-bottom:1px solid var(--line);background:#FAF9F6}
  .filtros-on{color:var(--brand-d);font-size:.7rem}
  .t-pag td{font-size:.85rem}
  .t-pag td.valor{font-weight:700;color:var(--text);white-space:nowrap}
  .t-pag td .m{color:var(--muted)}
  tr.es-manual td{background:#FBF7EE}
  .oo{display:inline-block;padding:2px 8px;border-radius:5px;font-size:.7rem;font-weight:700;
    text-transform:uppercase;letter-spacing:.04em}
  .oo.om{background:#FBF2E2;color:var(--amber)}
  .oo.ow{background:#EAEAF5;color:var(--ink-soft)}
  .btn-rec{display:inline-block;padding:5px 10px;border:1px solid var(--line);border-radius:7px;
    background:#fff;color:var(--text);text-decoration:none;font-size:.78rem;font-weight:600;white-space:nowrap}
  .btn-rec:hover{border-color:var(--brand);color:var(--brand-d);background:#FDF8F0}
  .pager{display:flex;align-items:center;justify-content:center;gap:14px;padding:14px;
    border-top:1px solid var(--line);font-size:.86rem}
  .pager .off{opacity:.4;pointer-events:none}
  .pag-info{color:var(--text-2)}
  .btn.chico{padding:6px 12px;font-size:.8rem}
</style>
<?php require __DIR__ . '/footer.php'; ?>
