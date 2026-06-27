<?php
/**
 * Funciones auxiliares: sesión segura, CSRF, escape de salida,
 * y validación/almacenamiento de archivos subidos.
 */

require_once __DIR__ . '/db.php';

function iniciar_sesion(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $segura = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $segura,
        ]);
        session_start();
    }
}

/* -------------------- CSRF -------------------- */
function csrf_token(): string
{
    iniciar_sesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verificar_csrf(): bool
{
    iniciar_sesion();
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && is_string($_POST['csrf'])
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

/* -------------------- Utilidades -------------------- */
function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function redir(string $url): void
{
    header("Location: $url");
    exit;
}

function limpiar(?string $s, int $max = 255): string
{
    $s = trim((string) $s);
    if (mb_strlen($s) > $max) {
        $s = mb_substr($s, 0, $max);
    }
    return $s;
}

function formatear_bytes(?int $bytes): string
{
    $bytes = (int) $bytes;
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 0) . ' KB';
    }
    return $bytes . ' B';
}

/* -------------------- Manejo de archivos -------------------- */
/**
 * Valida y guarda el archivo subido. Devuelve metadatos o lanza excepción.
 *
 * @throws RuntimeException
 */
function procesar_archivo(string $campo): array
{
    $cfg = config('app');

    if (!isset($_FILES[$campo]) || $_FILES[$campo]['error'] === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Debe adjuntar el soporte de pago.');
    }

    $f = $_FILES[$campo];

    if ($f['error'] !== UPLOAD_ERR_OK) {
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new RuntimeException('El archivo es demasiado grande para el servidor. Súbelo más liviano o conviértelo a PDF.');
        }
        throw new RuntimeException('No se pudo subir el archivo. Intenta nuevamente.');
    }

    $maxBytes = $cfg['max_archivo_mb'] * 1024 * 1024;
    if ($f['size'] <= 0 || $f['size'] > $maxBytes) {
        throw new RuntimeException('El archivo debe pesar menos de ' . $cfg['max_archivo_mb'] . ' MB.');
    }

    // Validación real del tipo (no confiar en lo que reporta el navegador)
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($f['tmp_name']);
    if (!in_array($mime, $cfg['tipos_permitidos'], true)) {
        throw new RuntimeException('Tipo de archivo no permitido. Solo imágenes (JPG, PNG, WEBP) o PDF.');
    }

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $cfg['ext_permitidas'], true)) {
        throw new RuntimeException('Extensión de archivo no permitida.');
    }

    if (!is_dir($cfg['ruta_uploads']) && !@mkdir($cfg['ruta_uploads'], 0755, true)) {
        throw new RuntimeException('No existe la carpeta de almacenamiento.');
    }

    $nombreGuardado = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destino        = rtrim($cfg['ruta_uploads'], '/') . '/' . $nombreGuardado;

    if (!move_uploaded_file($f['tmp_name'], $destino)) {
        throw new RuntimeException('No se pudo guardar el archivo en el servidor.');
    }

    return [
        'guardado' => $nombreGuardado,
        'original' => limpiar($f['name']),
        'mime'     => $mime,
        'tamano'   => (int) $f['size'],
    ];
}
