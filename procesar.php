<?php
/**
 * Procesa el envío del formulario público de soportes.
 *
 * Tipo 'soporte' (formulario único actual):
 *   - Comprobante obligatorio.
 *   - AL MENOS UNO de: nit_cedula, placa, numero_factura.
 *   - Nombre y celular opcionales.
 *
 * Tipos 'escolar' y 'facturacion' se mantienen por compatibilidad
 * (enlaces viejos), aunque sus formularios ya redirigen al único.
 *
 * Responde JSON cuando la petición llega por AJAX.
 */
require_once __DIR__ . '/includes/functions.php';

$esAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redir('index.php');
}

$tipoPost = (string) ($_POST['tipo'] ?? 'soporte');
$tipo     = in_array($tipoPost, ['escolar', 'facturacion', 'soporte'], true) ? $tipoPost : 'soporte';

/* Origen para volver con el error (todos los caminos llevan al formulario único) */
$origen = 'index.php';

/* Campos */
$ne    = limpiar($_POST['nombre_estudiante'] ?? '', 255);   // legacy escolar
$no    = limpiar($_POST['nombre']            ?? '', 255);   // formulario único
$nf    = limpiar($_POST['numero_factura']    ?? '', 100);
$nit   = limpiar($_POST['nit_cedula']        ?? '', 30);
$placa = strtoupper(str_replace([' ', '-'], '', limpiar($_POST['placa'] ?? '', 15)));
$tel   = limpiar($_POST['telefono']          ?? '', 30);

/* Si el POST completo supera post_max_size, PHP entrega $_FILES y $_POST vacíos */
if (empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    if ($esAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'El archivo es demasiado grande para el servidor. Súbelo más liviano o conviértelo a PDF.']);
        exit;
    }
    redir($origen . '?' . http_build_query(['e' => 'El archivo es demasiado grande para el servidor.']));
}

function responder_error(string $msg): void
{
    global $esAjax, $origen, $nf, $nit, $placa, $no, $tel;
    if ($esAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $msg]);
        exit;
    }
    redir($origen . '?' . http_build_query([
        'e'   => $msg,
        'nf'  => $nf,
        'nit' => $nit,
        'pl'  => $placa,
        'no'  => $no,
        'te'  => $tel,
    ]));
}

function responder_ok(): void
{
    global $esAjax;
    if ($esAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
    redir('gracias.php');
}

/* Honeypot (si viene lleno, es un bot) -> respuesta silenciosa de éxito */
if (!empty($_POST['website'])) {
    responder_ok();
}

/* -------------------- Validaciones por tipo -------------------- */
if ($tipo === 'soporte') {
    // Regla del negocio: al menos uno de los tres identificadores
    if ($nf === '' && $nit === '' && $placa === '') {
        responder_error('Debes indicar al menos uno: Cédula/NIT, placa del vehículo o número de factura.');
    }
} elseif ($tipo === 'escolar' && $ne === '') {
    responder_error('El nombre del estudiante es obligatorio.');
} elseif ($tipo === 'facturacion' && $nf === '') {
    responder_error('El número de factura es obligatorio.');
}

/* -------------------- Archivo -------------------- */
try {
    $arch = procesar_archivo('soporte');
} catch (RuntimeException $ex) {
    responder_error($ex->getMessage());
}

/* Nombre a guardar: el del formulario único, o el legacy escolar */
$nombreGuardar = $tipo === 'escolar' ? $ne : $no;

/* -------------------- Guardar en base de datos -------------------- */
try {
    $st = db()->prepare(
        'INSERT INTO pagos
            (tipo, nombre_estudiante, telefono, numero_factura, nit_cedula, placa,
             archivo_guardado, archivo_original, archivo_mime, archivo_tamano,
             ip, user_agent)
         VALUES
            (:tipo, :ne, :tel, :nf, :nit, :pl, :ag, :ao, :am, :at, :ip, :ua)'
    );
    $st->execute([
        ':tipo' => $tipo,
        ':ne'   => $nombreGuardar !== '' ? $nombreGuardar : null,
        ':tel'  => $tel !== '' ? $tel : null,
        ':nf'   => $nf !== '' ? $nf : null,
        ':nit'  => $nit !== '' ? $nit : null,
        ':pl'   => $placa !== '' ? $placa : null,
        ':ag'   => $arch['guardado'],
        ':ao'   => $arch['original'],
        ':am'   => $arch['mime'],
        ':at'   => $arch['tamano'],
        ':ip'   => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
        ':ua'   => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
    ]);
} catch (PDOException $ex) {
    @unlink(rtrim(config('app')['ruta_uploads'], '/') . '/' . $arch['guardado']);
    error_log('procesar.php INSERT: ' . $ex->getMessage());
    responder_error('No se pudo registrar el soporte. Intenta más tarde.');
}

/* Lectura automática con IA: llena los campos al instante (no decide nada).
 * Si la IA no está configurada o falla, el soporte queda igual y se podrá leer manualmente. */
$nuevoId = (int) db()->lastInsertId();
if ($nuevoId > 0) {
    try {
        require_once __DIR__ . '/includes/ia_lectura.php';
        leer_comprobante_ia($nuevoId);
    } catch (Throwable $e) {
        error_log('IA auto-lectura soporte ' . $nuevoId . ': ' . $e->getMessage());
    }
}

responder_ok();
