<?php
/**
 * Botón "Leer con IA" del panel: vuelve a leer el comprobante a demanda.
 * La lectura automática al subir ya la hace procesar.php; esto es el re-leer manual.
 */
require_once __DIR__ . '/auth.php';
requiere_gestion();

require_once __DIR__ . '/../includes/ia_lectura.php';

$id  = (int) ($_GET['id'] ?? 0);
$cfg = config('gemini');

if (empty($cfg['api_key'])) {
    redir('ver.php?id=' . $id . '&e=ia_off');
}

$ok = leer_comprobante_ia($id);
redir('ver.php?id=' . $id . ($ok ? '&ok=ia' : '&e=ia_error'));
