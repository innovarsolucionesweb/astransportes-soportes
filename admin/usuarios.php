<?php
/**
 * Gestión de usuarios del panel (solo administradores).
 * Crear, editar, cambiar rol, activar/desactivar y restablecer contraseña.
 */
require_once __DIR__ . '/auth.php';
requiere_admin();

$titulo = 'Usuarios';
$yo     = usuario_actual();
$msg    = '';
$err    = '';

$ROLES = ['admin' => 'Administrador', 'cartera' => 'Cartera', 'consulta' => 'Consulta'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $accion = $_POST['accion'] ?? '';

        try {
            /* ---------------- Crear usuario ---------------- */
            if ($accion === 'crear') {
                $nombre = limpiar($_POST['nombre'] ?? '', 120);
                $email  = strtolower(limpiar($_POST['email'] ?? '', 160));
                $rol    = isset($ROLES[$_POST['rol'] ?? '']) ? $_POST['rol'] : 'consulta';
                $pass   = (string) ($_POST['password'] ?? '');

                if ($nombre === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $err = 'Nombre y correo válido son obligatorios.';
                } elseif (mb_strlen($pass) < 8) {
                    $err = 'La contraseña debe tener mínimo 8 caracteres.';
                } else {
                    db()->prepare('INSERT INTO usuarios (nombre, email, password_hash, rol, activo)
                                   VALUES (:n, :e, :p, :r, 1)')
                        ->execute([
                            ':n' => $nombre, ':e' => $email,
                            ':p' => password_hash($pass, PASSWORD_DEFAULT), ':r' => $rol,
                        ]);
                    $msg = 'Usuario creado: ' . $nombre . ' (' . $ROLES[$rol] . ').';
                }
            }

            /* ---------------- Actualizar usuario ---------------- */
            if ($accion === 'actualizar') {
                $idu    = (int) ($_POST['id'] ?? 0);
                $nombre = limpiar($_POST['nombre'] ?? '', 120);
                $email  = strtolower(limpiar($_POST['email'] ?? '', 160));
                $rol    = isset($ROLES[$_POST['rol'] ?? '']) ? $_POST['rol'] : 'consulta';
                $activo = !empty($_POST['activo']) ? 1 : 0;
                $pass   = (string) ($_POST['password'] ?? '');

                if ($idu <= 0 || $nombre === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $err = 'Datos incompletos.';
                } elseif ($pass !== '' && mb_strlen($pass) < 8) {
                    $err = 'La nueva contraseña debe tener mínimo 8 caracteres.';
                } else {
                    // Protección: nadie se quita a sí mismo el acceso ni el rol de administrador
                    if ($idu === (int) $yo['id']) {
                        $rol    = 'admin';
                        $activo = 1;
                    }

                    db()->prepare('UPDATE usuarios SET nombre = :n, email = :e, rol = :r, activo = :a WHERE id = :id')
                        ->execute([':n' => $nombre, ':e' => $email, ':r' => $rol, ':a' => $activo, ':id' => $idu]);

                    if ($pass !== '') {
                        db()->prepare('UPDATE usuarios SET password_hash = :p WHERE id = :id')
                            ->execute([':p' => password_hash($pass, PASSWORD_DEFAULT), ':id' => $idu]);
                    }

                    // Si me edité a mí mismo, refrescar la sesión
                    if ($idu === (int) $yo['id']) {
                        $_SESSION['unombre'] = $nombre;
                        $_SESSION['uemail']  = $email;
                    }
                    $msg = 'Cambios guardados' . ($pass !== '' ? ' (contraseña actualizada)' : '') . '.';
                }
            }
        } catch (PDOException $e) {
            $err = (str_contains($e->getMessage(), 'Duplicate'))
                 ? 'Ya existe un usuario con ese correo.'
                 : 'No se pudo guardar. Intenta de nuevo.';
        }
    }
}

$usuarios = db()->query('SELECT * FROM usuarios ORDER BY activo DESC, nombre ASC')->fetchAll();

require __DIR__ . '/header.php';
?>
<h1>Usuarios del panel</h1>
<p class="lead">Quién puede ingresar y con qué alcance. Los cambios aplican en el siguiente inicio de sesión.</p>

<?php if ($msg): ?><div class="aviso ok"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="aviso mal"><?= e($err) ?></div><?php endif; ?>

<!-- Alcance de cada rol -->
<div class="roles-info">
  <div><span class="tag" style="background:#FCF1DF;color:var(--brand-d)">Administrador</span> gestiona soportes y usuarios, exporta.</div>
  <div><span class="tag">Cartera</span> gestiona soportes (verifica, rechaza, lee con IA) y exporta. No administra usuarios.</div>
  <div><span class="tag" style="background:#EFEEE9;color:var(--text-2)">Consulta</span> solo ve y busca soportes, y descarga informes.</div>
</div>

<details class="crear panel">
  <summary>+ Crear usuario</summary>
  <form method="post" class="f-usuario">
    <?= csrf_campo() ?>
    <input type="hidden" name="accion" value="crear">
    <div class="fila">
      <label>Nombre completo<input type="text" name="nombre" required maxlength="120"></label>
      <label>Correo<input type="email" name="email" required maxlength="160"></label>
    </div>
    <div class="fila">
      <label>Rol
        <select name="rol">
          <option value="consulta">Consulta (solo lectura)</option>
          <option value="cartera" selected>Cartera (gestiona soportes)</option>
          <option value="admin">Administrador (todo)</option>
        </select>
      </label>
      <label>Contraseña (mín. 8)<input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
    </div>
    <button class="btn" type="submit">Crear usuario</button>
  </form>
</details>

<div class="panel">
  <div class="tabla-scroll">
  <table>
    <thead>
      <tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th><th>Último ingreso</th><th class="right">Acción</th></tr>
    </thead>
    <tbody>
    <?php foreach ($usuarios as $usr): $esYo = ((int) $usr['id'] === (int) $yo['id']); ?>
      <tr>
        <td style="font-weight:600;color:var(--text)">
          <?= e($usr['nombre']) ?><?= $esYo ? ' <span class="tag" style="background:#ECEBF6">tú</span>' : '' ?>
        </td>
        <td><?= e($usr['email']) ?></td>
        <td><span class="tag"><?= e($ROLES[$usr['rol'] ?? 'consulta'] ?? $usr['rol']) ?></span></td>
        <td>
          <?php if ((int) $usr['activo'] === 1): ?>
            <span class="pill p-ver">Activo</span>
          <?php else: ?>
            <span class="pill p-rech">Inactivo</span>
          <?php endif; ?>
        </td>
        <td><?= $usr['ultimo_login'] ? e(date('d/m/Y H:i', strtotime($usr['ultimo_login']))) : '<span style="color:var(--muted)">Nunca</span>' ?></td>
        <td class="right">
          <details class="editar">
            <summary class="btn gh">Editar</summary>
            <div class="editar-caja">
              <form method="post" class="f-usuario">
                <?= csrf_campo() ?>
                <input type="hidden" name="accion" value="actualizar">
                <input type="hidden" name="id" value="<?= (int) $usr['id'] ?>">
                <label>Nombre<input type="text" name="nombre" value="<?= e($usr['nombre']) ?>" required maxlength="120"></label>
                <label>Correo<input type="email" name="email" value="<?= e($usr['email']) ?>" required maxlength="160"></label>
                <label>Rol
                  <select name="rol" <?= $esYo ? 'disabled' : '' ?>>
                    <?php foreach ($ROLES as $rk => $rn): ?>
                      <option value="<?= e($rk) ?>" <?= ($usr['rol'] ?? '') === $rk ? 'selected' : '' ?>><?= e($rn) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <label class="chk">
                  <input type="checkbox" name="activo" value="1" <?= (int) $usr['activo'] === 1 ? 'checked' : '' ?> <?= $esYo ? 'disabled' : '' ?>>
                  Puede ingresar al panel
                </label>
                <label>Nueva contraseña <small>(dejar vacío para no cambiarla)</small>
                  <input type="password" name="password" minlength="8" autocomplete="new-password" placeholder="••••••••">
                </label>
                <?php if ($esYo): ?>
                  <p class="nota">Tu propio rol y acceso no se pueden modificar desde aquí.</p>
                <?php endif; ?>
                <button class="btn" type="submit">Guardar cambios</button>
              </form>
            </div>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<style>
  .aviso{padding:11px 14px;border-radius:9px;margin-bottom:18px;font-size:.9rem;font-weight:600}
  .aviso.ok{background:#E4F2E9;color:var(--accent-d)}
  .aviso.mal{background:#F9E7E4;color:var(--danger)}
  .roles-info{display:flex;flex-direction:column;gap:6px;margin-bottom:20px;
    font-size:.86rem;color:var(--text-2)}

  .crear{margin-bottom:18px}
  .crear > summary{list-style:none;cursor:pointer;padding:14px 18px;font-weight:700;
    font-size:.92rem;color:var(--brand-d)}
  .crear > summary::-webkit-details-marker{display:none}
  .crear[open] > summary{border-bottom:1px solid var(--line)}
  .crear .f-usuario{padding:18px}

  .f-usuario label{display:block;font-size:.82rem;font-weight:600;margin-bottom:12px}
  .f-usuario label small{font-weight:500;color:var(--muted)}
  .f-usuario input[type=text],.f-usuario input[type=email],.f-usuario input[type=password],.f-usuario select{
    width:100%;margin-top:5px;padding:10px 12px;border:1px solid var(--line-2);border-radius:9px;
    font:inherit;background:#fff}
  .f-usuario input:focus,.f-usuario select:focus{outline:none;border-color:var(--brand);
    box-shadow:0 0 0 3px rgba(233,142,14,.18)}
  .f-usuario .fila{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  .f-usuario .chk{display:flex;align-items:center;gap:8px;font-weight:600}
  .f-usuario .chk input{width:auto;margin:0}
  .f-usuario .nota{font-size:.78rem;color:var(--muted);margin:0 0 12px}

  .editar{position:relative;display:inline-block}
  .editar > summary{list-style:none}
  .editar > summary::-webkit-details-marker{display:none}
  .editar-caja{position:absolute;right:0;top:calc(100% + 8px);z-index:40;width:330px;
    background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;text-align:left;
    box-shadow:0 26px 60px -24px rgba(0,0,0,.45)}
  @media(max-width:760px){
    .f-usuario .fila{grid-template-columns:1fr}
    .editar-caja{position:fixed;left:14px;right:14px;width:auto;top:20vh}
  }
</style>
<script>
/* Solo un panel de edición abierto a la vez */
document.querySelectorAll('details.editar').forEach(function (d) {
  d.addEventListener('toggle', function () {
    if (d.open) {
      document.querySelectorAll('details.editar[open]').forEach(function (o) {
        if (o !== d) { o.removeAttribute('open'); }
      });
    }
  });
});
</script>
<?php require __DIR__ . '/footer.php'; ?>
