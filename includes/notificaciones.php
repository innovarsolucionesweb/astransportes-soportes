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
