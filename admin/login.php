<?php
require_once __DIR__ . '/../includes/functions.php';
iniciar_sesion();

if (!empty($_SESSION['uid'])) {
    redir('dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verificar_csrf()) {
        $error = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $email = limpiar($_POST['email'] ?? '', 160);
        $pass  = (string) ($_POST['password'] ?? '');

        $st = db()->prepare('SELECT * FROM usuarios WHERE email = :e AND activo = 1 LIMIT 1');
        $st->execute([':e' => $email]);
        $usr = $st->fetch();

        if ($usr && password_verify($pass, $usr['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['uid']     = (int) $usr['id'];
            $_SESSION['unombre'] = $usr['nombre'];
            $_SESSION['uemail']  = $usr['email'];
            $_SESSION['urol']    = $usr['rol'] ?? 'admin';
            db()->prepare('UPDATE usuarios SET ultimo_login = NOW() WHERE id = :id')
                ->execute([':id' => $usr['id']]);
            redir('dashboard.php');
        } else {
            $error = 'Correo o contraseña incorrectos.';
        }
    }
}

$app = config('app');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Ingreso · AS Transportes</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root{--brand:#E98E0E;--brand-d:#C77607;--indigo:#36318F;--line:#D9D6CE;--muted:#75747C;--danger:#BB3524;--text:#1B1A20}
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:grid;place-items:center;
    font-family:"Montserrat",system-ui,sans-serif;color:var(--text);background:#F2F1ED}
  /* Franja vial naranja: el horizonte del logo */
  body::before{content:"";position:fixed;left:0;right:0;top:0;height:5px;background:var(--brand)}
  .login{width:390px;max-width:92vw;position:relative;z-index:1}
  .login .logo{text-align:center;margin-bottom:24px}
  .login .logo img{width:230px;max-width:75%}
  .box{background:#fff;border-radius:14px;padding:32px 30px;border:1px solid var(--line);border-top:4px solid var(--brand);
    box-shadow:0 24px 60px -30px rgba(27,26,32,.45)}
  h1{font-weight:800;font-size:1.3rem;text-transform:uppercase;letter-spacing:.01em;margin:0 0 3px}
  p.s{color:var(--muted);font-size:.88rem;margin:0 0 22px}
  label{display:block;font-weight:600;font-size:.84rem;margin:0 0 6px}
  input{width:100%;padding:12px 14px;border:1px solid var(--line);border-radius:9px;font:inherit;
    margin-bottom:16px;transition:border-color .15s,box-shadow .15s}
  input:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px rgba(233,142,14,.2)}
  .btn{width:100%;padding:13px;border:none;border-radius:9px;background:var(--brand);color:#1B1206;
    font:inherit;font-weight:700;cursor:pointer;transition:background .15s,color .15s}
  .btn:hover{background:var(--brand-d);color:#fff}
  .err{background:#F9E7E4;color:var(--danger);padding:11px 13px;border-radius:9px;
    font-size:.85rem;margin-bottom:16px;font-weight:600}
  .pie{text-align:center;color:#9A98A2;font-size:.78rem;margin-top:18px}
</style>
</head>
<body>
<div class="login">
  <div class="logo"><img src="../assets/logo_as.png" alt="<?= e($app['empresa']) ?>"></div>
  <div class="box">
    <h1>Panel de soportes</h1>
    <p class="s">Ingresa con tus credenciales</p>
    <?php if ($error): ?><div class="err"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_campo() ?>
      <label for="email">Correo</label>
      <input type="email" id="email" name="email" required autofocus>
      <label for="password">Contraseña</label>
      <input type="password" id="password" name="password" required>
      <button class="btn" type="submit">Ingresar</button>
    </form>
  </div>
  <div class="pie">Soluciones en Movimiento</div>
</div>
</body>
</html>
