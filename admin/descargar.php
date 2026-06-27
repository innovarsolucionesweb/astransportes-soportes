<?php
/**
 * Sirve los comprobantes SOLO a usuarios autenticados del panel.
 * Los archivos nunca se exponen por URL directa.
 */
require_once __DIR__ . '/auth.php';

$id = (int) ($_GET['id'] ?? 0);
$st = db()->prepare('SELECT archivo_guardado, archivo_original, archivo_mime FROM pagos WHERE id = :id LIMIT 1');
$st->execute([':id' => $id]);
$f = $st->fetch();
if (!$f) {
    http_response_code(404);
    exit('No encontrado.');
}

$ruta = rtrim(config('app')['ruta_uploads'], '/') . '/' . basename($f['archivo_guardado']);
if (!is_file($ruta)) {
    http_response_code(404);
    exit('Archivo no disponible.');
}

$mime = $f['archivo_mime'] ?: 'application/octet-stream';
// Imágenes y PDF se muestran en línea; el resto se descarga.
$inline = (str_starts_with($mime, 'image/') || $mime === 'application/pdf');

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($ruta));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . basename($f['archivo_original']) . '"');
header('X-Content-Type-Options: nosniff');
readfile($ruta);
exit;
