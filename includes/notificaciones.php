<?php
/**
 * notificaciones.php — Helpers del sistema de notificaciones (campana).
 *
 * Todas las notificaciones viven en wwwastra_pagos.notificaciones.
 * Visibilidad: el admin ve TODAS; un rol no-admin ve solo las dirigidas a él
 * (para_usuario = su nombre) o las generales (para_usuario IS NULL).
 */

require_once __DIR__ . '/db.php';

/**
 * Crea una notificación. Evita duplicar la misma notificación pendiente
 * (misma combinación tipo + factura_ref + rc que siga 'pendiente').
 *
 * @return int|null  id de la notificación creada (o de la existente), null si falla.
 */
function notif_crear(array $datos): ?int
{
    $tipo    = substr((string) ($datos['tipo'] ?? 'general'), 0, 40);
    $titulo  = substr((string) ($datos['titulo'] ?? ''), 0, 200);
    $mensaje = isset($datos['mensaje']) ? substr((string) $datos['mensaje'], 0, 500) : null;
    $facRef  = isset($datos['factura_ref']) ? substr((string) $datos['factura_ref'], 0, 120) : null;
    $rc      = isset($datos['rc']) ? substr((string) $datos['rc'], 0, 60) : null;
    $enlace  = isset($datos['enlace']) ? substr((string) $datos['enlace'], 0, 255) : null;
    $para    = isset($datos['para_usuario']) ? substr((string) $datos['para_usuario'], 0, 120) : null;
    $por     = isset($datos['creada_por']) ? substr((string) $datos['creada_por'], 0, 120) : null;

    if ($titulo === '') { return null; }

    try {
        // ¿Ya existe una pendiente igual? (no duplicar)
        if ($facRef !== null && $rc !== null) {
            $chk = db()->prepare(
                "SELECT id FROM notificaciones
                  WHERE estado = 'pendiente' AND tipo = :t AND factura_ref = :f AND rc = :rc
                  LIMIT 1"
            );
            $chk->execute([':t' => $tipo, ':f' => $facRef, ':rc' => $rc]);
            $ya = $chk->fetchColumn();
            if ($ya) { return (int) $ya; }
        }

        $st = db()->prepare(
            "INSERT INTO notificaciones (tipo, titulo, mensaje, factura_ref, rc, enlace, para_usuario, creada_por)
             VALUES (:t, :ti, :m, :f, :rc, :e, :pa, :po)"
        );
        $st->execute([
            ':t' => $tipo, ':ti' => $titulo, ':m' => $mensaje, ':f' => $facRef,
            ':rc' => $rc, ':e' => $enlace, ':pa' => $para, ':po' => $por,
        ]);
        return (int) db()->lastInsertId();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Construye el WHERE de visibilidad según el usuario/rol.
 * Admin ve todas. No-admin ve las suyas (para_usuario = nombre) o generales (NULL).
 *
 * @return array [whereSql, params]
 */
function notif_where_visibilidad(?string $nombreUsuario, bool $esAdmin): array
{
    if ($esAdmin) {
        return ['', []];
    }
    return [
        '(para_usuario = :nu OR para_usuario IS NULL)',
        [':nu' => (string) $nombreUsuario],
    ];
}

/**
 * Cuenta notificaciones pendientes visibles para el usuario.
 */
function notif_contar_pendientes(?string $nombreUsuario, bool $esAdmin): int
{
    try {
        [$vis, $params] = notif_where_visibilidad($nombreUsuario, $esAdmin);
        $sql = "SELECT COUNT(*) FROM notificaciones WHERE estado = 'pendiente'";
        if ($vis !== '') { $sql .= ' AND ' . $vis; }
        $st = db()->prepare($sql);
        $st->execute($params);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Lista notificaciones pendientes visibles (las más recientes primero).
 */
function notif_listar_pendientes(?string $nombreUsuario, bool $esAdmin, int $limite = 30): array
{
    try {
        [$vis, $params] = notif_where_visibilidad($nombreUsuario, $esAdmin);
        $sql = "SELECT id, tipo, titulo, mensaje, factura_ref, rc, enlace, para_usuario, creada_por, creada_at
                  FROM notificaciones WHERE estado = 'pendiente'";
        if ($vis !== '') { $sql .= ' AND ' . $vis; }
        $sql .= ' ORDER BY creada_at DESC, id DESC LIMIT ' . max(1, min(100, $limite));
        $st = db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Marca una notificación como confirmada o descartada.
 */
function notif_resolver(int $id, string $estado, ?string $porUsuario): bool
{
    if (!in_array($estado, ['confirmada', 'descartada'], true)) { return false; }
    try {
        $st = db()->prepare(
            "UPDATE notificaciones
                SET estado = :e, resuelta_at = NOW(), resuelta_por = :p
              WHERE id = :id AND estado = 'pendiente'"
        );
        $st->execute([':e' => $estado, ':p' => $porUsuario, ':id' => $id]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/* ============================================================================
 * SINCRONIZACIÓN DEL RC (Fase 3)
 * La factura es el ancla: el vínculo factura↔RC vive en rc_facturas (fuente
 * única de verdad). Cualquier pantalla escribe el RC llamando rc_set_factura().
 * Conflictos (la factura ya tenía OTRO RC) NO se pisan: se avisa con notificación.
 * ========================================================================== */

/**
 * Establece (o intenta establecer) el RC de una factura, de forma centralizada.
 *
 * @param string      $factura   referencia de factura (E57253, M34765, etc.)
 * @param string      $rc        número de recibo de caja
 * @param string|null $tipo      cartera (escolar/afiliado/clientes), opcional
 * @param string|null $usuario   quién lo hace
 * @param bool        $forzar    si true, pisa el RC existente aunque sea distinto
 * @return array  ['estado' => 'guardado'|'sin_cambio'|'conflicto'|'error',
 *                 'rc_anterior' => string|null, 'mensaje' => string]
 */
function rc_set_factura(string $factura, string $rc, ?string $tipo = null, ?string $usuario = null, bool $forzar = false): array
{
    $factura = strtoupper(trim($factura));
    $rc      = trim(substr($rc, 0, 60));
    if ($factura === '' || $rc === '') {
        return ['estado' => 'error', 'rc_anterior' => null, 'mensaje' => 'Factura o RC vacío.'];
    }

    try {
        // ¿La factura ya tiene un RC?
        $st = db()->prepare('SELECT rc FROM rc_facturas WHERE factura_ref = :f LIMIT 1');
        $st->execute([':f' => $factura]);
        $rcActual = $st->fetchColumn();
        $rcActual = $rcActual !== false ? (string) $rcActual : null;

        // Caso 1: ya tiene el mismo RC -> nada que hacer
        if ($rcActual !== null && $rcActual === $rc) {
            return ['estado' => 'sin_cambio', 'rc_anterior' => $rcActual, 'mensaje' => 'La factura ya tenía ese RC.'];
        }

        // Caso 2: ya tiene OTRO RC y no se fuerza -> CONFLICTO (no pisar, avisar)
        if ($rcActual !== null && $rcActual !== $rc && !$forzar) {
            notif_crear([
                'tipo'         => 'rc_conflicto',
                'titulo'       => "Conflicto de RC en la factura $factura",
                'mensaje'      => "La factura $factura ya estaba vinculada al RC $rcActual y se intentó cambiar a $rc. Revisa cuál es el correcto.",
                'factura_ref'  => $factura,
                'rc'           => $rc,
                'enlace'       => 'recibos_caja.php?q=' . rawurlencode($factura),
                'para_usuario' => null,           // visible para todos / admin
                'creada_por'   => $usuario,
            ]);
            return ['estado' => 'conflicto', 'rc_anterior' => $rcActual,
                    'mensaje' => "La factura ya tenía el RC $rcActual. Se generó una notificación para revisar el cambio a $rc."];
        }

        // Caso 3: no tiene RC (o se fuerza) -> guardar/actualizar (upsert)
        db()->prepare(
            'INSERT INTO rc_facturas (factura_ref, cartera_tipo, rc, guardado_por)
             VALUES (:f, :t, :rc, :u)
             ON DUPLICATE KEY UPDATE rc = VALUES(rc), cartera_tipo = VALUES(cartera_tipo),
                                     guardado_por = VALUES(guardado_por), guardado_at = NOW()'
        )->execute([':f' => $factura, ':t' => $tipo, ':rc' => $rc, ':u' => $usuario]);

        // Reflejar el RC en los movimientos de banco que apliquen a esta factura
        try {
            db()->prepare(
                "UPDATE extracto_movs SET rc = :rc
                  WHERE factura_aplicada_ref = :f AND (rc IS NULL OR rc = '')"
            )->execute([':rc' => $rc, ':f' => $factura]);
        } catch (Throwable $e) { /* el reflejo es best-effort */ }

        return ['estado' => 'guardado', 'rc_anterior' => $rcActual,
                'mensaje' => $rcActual !== null ? "RC cambiado a $rc." : "RC $rc vinculado a la factura $factura."];
    } catch (Throwable $e) {
        return ['estado' => 'error', 'rc_anterior' => null, 'mensaje' => 'Error al guardar: ' . $e->getMessage()];
    }
}

/**
 * Devuelve el RC vinculado a una factura (de rc_facturas), o null.
 */
function rc_de_factura(string $factura): ?string
{
    $factura = strtoupper(trim($factura));
    if ($factura === '') { return null; }
    try {
        $st = db()->prepare('SELECT rc FROM rc_facturas WHERE factura_ref = :f LIMIT 1');
        $st->execute([':f' => $factura]);
        $rc = $st->fetchColumn();
        return $rc !== false ? (string) $rc : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * ¿Existe un PDF de recibo de caja para este número de RC? Devuelve su id o null.
 */
function rc_pdf_id_por_numero(string $rc): ?int
{
    $rc = trim($rc);
    if ($rc === '') { return null; }
    try {
        $st = db()->prepare('SELECT id FROM rc_pdfs WHERE rc = :rc LIMIT 1');
        $st->execute([':rc' => $rc]);
        $id = $st->fetchColumn();
        return $id !== false ? (int) $id : null;
    } catch (Throwable $e) {
        return null;
    }
}
