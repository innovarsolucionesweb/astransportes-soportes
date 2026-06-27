<?php
/**
 * recibos_zip.php — Descarga masiva de recibos en un ZIP.
 *
 * Toma los pagados según los filtros activos (tipo, búsqueda, fechas, origen)
 * y empaqueta hasta 200 recibos PDF en un solo archivo descargable.
 *
 * - Reusa la generación del recibo unificado (Wompi + Manual).
 * - Si un recibo no se puede generar (JSON Wompi inexistente o corrupto,
 *   factura sin transacción válida), se OMITE silenciosamente del ZIP.
 *   El ZIP solo trae los recibos que sí existen.
 *
 * Mismos parámetros que pagados.php: tipo, q, desde, hasta, origen.
 */
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/cartera.php';

/* ===== Configuración ===== */
const RECIBOS_ZIP_TOPE = 2000;          // máximo de recibos por ZIP
@set_time_limit(600);                  // hasta 3 minutos para generar
@ini_set('memory_limit', '1024M');

/* Reusamos los mapas/filtros de pagados.php para mantener un solo criterio */
require_once __DIR__ . '/_pagados_helpers.php';
require_once __DIR__ . '/recibo.php';

$mapas  = pag_mapa();
$tipo   = (string) ($_GET['tipo'] ?? 'afiliado');
if (!isset($mapas[$tipo])) { $tipo = 'afiliado'; }
$m      = $mapas[$tipo];

$q      = trim((string) ($_GET['q']      ?? ''));
$desde  = trim((string) ($_GET['desde']  ?? ''));
$hasta  = trim((string) ($_GET['hasta']  ?? ''));
$origen = (string) ($_GET['origen'] ?? '');

/* ===== Límite de seguridad: el ZIP no puede abarcar más de 31 días ===== */
const RECIBOS_ZIP_MAX_DIAS = 31;
$reDate = '/^\d{4}-\d{2}-\d{2}$/';
$hayDesde = preg_match($reDate, $desde) === 1;
$hayHasta = preg_match($reDate, $hasta) === 1;
if ($hayDesde && $hayHasta) {
    $tsD = strtotime($desde . ' 00:00:00');
    $tsH = strtotime($hasta . ' 00:00:00');
    if ($tsD !== false && $tsH !== false) {
        if ($tsD > $tsH) { $tmp = $desde; $desde = $hasta; $hasta = $tmp; $tsTmp = $tsD; $tsD = $tsH; $tsH = $tsTmp; }
        $dias = (int) floor(($tsH - $tsD) / 86400) + 1;
        if ($dias > RECIBOS_ZIP_MAX_DIAS) {
            $volver = 'pagados.php?' . http_build_query([
                'tipo' => $tipo, 'q' => $q, 'desde' => $desde, 'hasta' => $hasta, 'origen' => $origen,
                'zip_err' => 'El ZIP no puede abarcar más de ' . RECIBOS_ZIP_MAX_DIAS . ' días (elegiste ' . $dias . '). Ajusta el rango de fechas y vuelve a intentar.',
            ]);
            header('Location: ' . $volver);
            exit;
        }
    }
} else {
    $hasta = date('Y-m-d');
    $desde = date('Y-m-d', strtotime('-' . (RECIBOS_ZIP_MAX_DIAS - 1) . ' days'));
}

[$where, $params] = pag_filtros($m, $q, $desde, $hasta, $origen);

$pdo = cartera_db();
if (!$pdo) {
    http_response_code(500);
    die('No hay conexión con la base de cartera.');
}

/* Traer hasta RECIBOS_ZIP_TOPE filas, las más recientes primero */
$factCol = trim($m['col_fact'], '`');
$sql = "SELECT * FROM `{$m['tabla']}` $where
        ORDER BY `{$m['col_fecha']}` DESC, id DESC
        LIMIT " . RECIBOS_ZIP_TOPE;
$st = $pdo->prepare($sql);
$st->execute($params);
$filas = $st->fetchAll();

if (!$filas) {
    http_response_code(404);
    die('No se encontraron facturas con esos filtros.');
}

/* Crear ZIP en archivo temporal */
$tmpZip = tempnam(sys_get_temp_dir(), 'recibos');
$zip    = new ZipArchive();
if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    die('No se pudo crear el archivo ZIP.');
}

$generados = 0;
$omitidos  = 0;
$usados    = [];   // para evitar nombres duplicados en el ZIP

foreach ($filas as $fila) {
    try {
        $pdfBin = recibo_generar_pdf($tipo, (int) $fila['id'], null, $fila);
        if ($pdfBin === null) { $omitidos++; continue; }

        $ref  = (string) ($fila[$factCol] ?? ('id-' . (int) $fila['id']));
        $ref  = preg_replace('/[^A-Za-z0-9\-_]/', '_', $ref);
        $base = $ref;
        $name = $base . '.pdf';
        $i = 1;
        while (isset($usados[$name])) { $name = $base . '_' . (++$i) . '.pdf'; }
        $usados[$name] = true;

        $zip->addFromString($name, $pdfBin);
        $generados++;
    } catch (Throwable $e) {
        $omitidos++;
    }
}

$zip->close();

if ($generados === 0) {
    @unlink($tmpZip);
    http_response_code(404);
    die('No se pudo generar ningún recibo (los pagos no tienen datos válidos).');
}

/* Nombre del ZIP: descriptivo según filtros */
$piezas = ['Recibos', ucfirst($tipo)];
if ($desde !== '' || $hasta !== '') {
    $piezas[] = ($desde ?: '...') . '_a_' . ($hasta ?: '...');
} else {
    $piezas[] = date('Y-m-d');
}
if ($origen === 'manual') { $piezas[] = 'Manuales'; }
elseif ($origen === 'wompi') { $piezas[] = 'Wompi'; }
$nombreZip = implode(' ', $piezas) . '.zip';

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $nombreZip . '"');
header('Content-Length: ' . filesize($tmpZip));
header('X-Recibos-Generados: ' . $generados);
header('X-Recibos-Omitidos: '  . $omitidos);
readfile($tmpZip);
@unlink($tmpZip);
exit;
