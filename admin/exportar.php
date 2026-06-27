<?php
/**
 * Exporta los soportes (respetando filtros) a CSV o XLSX nativo.
 * formato = csv | xlsx
 * El XLSX se construye con ZipArchive (sin librerías externas).
 */
require_once __DIR__ . '/auth.php';

$tipo   = in_array($_GET['tipo'] ?? '', ['escolar', 'facturacion', 'soporte'], true) ? $_GET['tipo'] : '';
$estado = in_array($_GET['estado'] ?? '', ['pendiente', 'verificado', 'rechazado'], true) ? $_GET['estado'] : '';
$mes    = preg_match('/^(\d{4}-\d{2}|sin)$/', $_GET['mes'] ?? '') ? $_GET['mes'] : '';
$q      = trim((string) ($_GET['q'] ?? ''));
$desde  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde'] ?? '') ? $_GET['desde'] : '';
$hasta  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'] ?? '') ? $_GET['hasta'] : '';
$ff     = $_GET['formato'] ?? 'csv';
$formato = ($ff === 'xlsx' || $ff === 'xls') ? 'xlsx' : 'csv';

$where = [];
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

$st = db()->prepare('SELECT * FROM pagos' . $whereSql . ' ORDER BY created_at DESC');
$st->execute($params);
$filas = $st->fetchAll();

$cols = ['Fecha recibido', 'Tipo', 'Nombre', 'Cédula/NIT', 'Placa', 'Celular',
         'Factura', 'Valor pago', 'Banco', 'Fecha pago', 'Referencia',
         'Estado', 'Verificado por', 'Notas'];

function fila_datos(array $f): array
{
    $tipoEtiqueta = ['escolar' => 'Escolar', 'facturacion' => 'Facturación', 'soporte' => 'Soporte'];
    return [
        date('d/m/Y H:i', strtotime($f['created_at'])),
        $tipoEtiqueta[$f['tipo']] ?? 'Soporte',
        $f['nombre_estudiante'] ?? '',
        $f['nit_cedula'] ?? '',
        $f['placa'] ?? '',
        $f['telefono'] ?? '',
        $f['numero_factura'] ?? '',
        $f['valor_pago'] !== null ? (int) $f['valor_pago'] : '',
        $f['banco'] ?? '',
        $f['fecha_pago'] ? date('d/m/Y', strtotime($f['fecha_pago'])) : '',
        $f['referencia'] ?? '',
        ucfirst($f['estado']),
        $f['verificado_por'] ?? '',
        $f['notas'] ?? '',
    ];
}

$nombre = 'soportes_' . date('Ymd_His');

/* ---------------- CSV (o respaldo si no hay ZipArchive) ---------------- */
if ($formato === 'csv' || !class_exists('ZipArchive')) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombre . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $cols, ';');
    foreach ($filas as $f) {
        fputcsv($out, fila_datos($f), ';');
    }
    fclose($out);
    exit;
}

/* ---------------- XLSX nativo ---------------- */
function col_letra(int $n): string
{
    $s = '';
    while ($n > 0) {
        $m = ($n - 1) % 26;
        $s = chr(65 + $m) . $s;
        $n = intdiv($n - 1, 26);
    }
    return $s;
}
function xml_esc($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

$rowsXml = '<row r="1">';
foreach ($cols as $i => $c) {
    $rowsXml .= '<c r="' . col_letra($i + 1) . '1" t="inlineStr"><is><t>' . xml_esc($c) . '</t></is></c>';
}
$rowsXml .= '</row>';

$r = 2;
foreach ($filas as $row) {
    $rowsXml .= '<row r="' . $r . '">';
    foreach (fila_datos($row) as $i => $v) {
        $ref = col_letra($i + 1) . $r;
        if (is_int($v)) {
            $rowsXml .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
        } else {
            $rowsXml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xml_esc($v) . '</t></is></c>';
        }
    }
    $rowsXml .= '</row>';
    $r++;
}

$sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<sheetData>' . $rowsXml . '</sheetData></worksheet>';

$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '</Types>';

$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>';

$workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
    . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<sheets><sheet name="Soportes" sheetId="1" r:id="rId1"/></sheets></workbook>';

$wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '</Relationships>';

$tmp = rtrim(config('app')['ruta_uploads'], '/') . '/_exp_' . bin2hex(random_bytes(5)) . '.xlsx';
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    exit('No se pudo generar el Excel.');
}
$zip->addFromString('[Content_Types].xml', $contentTypes);
$zip->addFromString('_rels/.rels', $rels);
$zip->addFromString('xl/workbook.xml', $workbook);
$zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
$zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
$zip->close();

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nombre . '.xlsx"');
header('Content-Length: ' . filesize($tmp));
readfile($tmp);
@unlink($tmp);
exit;
