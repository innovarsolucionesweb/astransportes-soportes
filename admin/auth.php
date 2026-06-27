<?php
/**
 * Incluir al inicio de toda página protegida del panel.
 *
 * Roles:
 *   admin    -> todo (incluida la gestión de usuarios)
 *   cartera  -> gestiona soportes: guarda, verifica, rechaza, lee con IA
 *   consulta -> solo lectura: ve listados, detalles y exporta informes
 */
require_once __DIR__ . '/../includes/functions.php';
iniciar_sesion();

if (empty($_SESSION['uid'])) {
    redir('login.php');
}

function usuario_actual(): array
{
    return [
        'id'     => $_SESSION['uid'] ?? null,
        'nombre' => $_SESSION['unombre'] ?? '',
        'email'  => $_SESSION['uemail'] ?? '',
        'rol'    => usuario_rol(),
    ];
}

function usuario_rol(): string
{
    $r = $_SESSION['urol'] ?? 'admin';
    return in_array($r, ['admin', 'cartera', 'consulta'], true) ? $r : 'consulta';
}

function rol_nombre(?string $rol = null): string
{
    $rol = $rol ?? usuario_rol();
    return ['admin' => 'Administrador', 'cartera' => 'Cartera', 'consulta' => 'Consulta'][$rol] ?? $rol;
}

/** ¿Puede gestionar soportes? (guardar, verificar, rechazar, leer con IA) */
function puede_gestionar(): bool
{
    return in_array(usuario_rol(), ['admin', 'cartera'], true);
}

function es_admin(): bool
{
    return usuario_rol() === 'admin';
}

/** Corta la ejecución si el usuario no es administrador. */
function requiere_admin(): void
{
    if (!es_admin()) {
        redir('dashboard.php');
    }
}

/** Corta la ejecución si el usuario no puede gestionar soportes. */
function requiere_gestion(): void
{
    if (!puede_gestionar()) {
        redir('dashboard.php');
    }
}
