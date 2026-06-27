<?php
/**
 * gracias.php — Confirmación de soporte recibido.
 * Identidad AS Transportes, autocontenida (sin header público viejo).
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Soporte recibido — AS Transportes</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root{
    --bg:#F2F1ED; --card:#FFFFFF; --line:#E4E1D8;
    --brand:#E98E0E; --brand-d:#C77708;
    --text:#26252B; --text-2:#5C5A52; --muted:#8A8678;
    --ok:#2E7D4F;
  }
  *{box-sizing:border-box;margin:0;padding:0}
  body{
    font-family:'Montserrat',system-ui,sans-serif;background:var(--bg);
    color:var(--text);min-height:100vh;display:flex;flex-direction:column;
    align-items:center;padding:34px 16px 40px;
  }
  .marca{display:flex;flex-direction:column;align-items:center;gap:8px;margin-bottom:22px;text-align:center}
  .marca img{height:100px;width:auto;max-width:90vw}
  .marca .t2{font-size:.72rem;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:var(--muted)}
  .card{
    width:100%;max-width:520px;background:var(--card);border-radius:14px;
    box-shadow:0 10px 34px rgba(38,37,43,.10);overflow:hidden;
  }
  .card-top{height:5px;background:linear-gradient(90deg,var(--brand),var(--brand-d))}
  .card-body{padding:38px 28px 34px;text-align:center}
  .check{
    width:64px;height:64px;border-radius:50%;background:#EAF5EE;color:var(--ok);
    display:flex;align-items:center;justify-content:center;margin:0 auto 18px;
  }
  .check svg{width:34px;height:34px}
  h1{font-size:1.35rem;font-weight:800;margin-bottom:8px}
  .sub{font-size:.9rem;color:var(--text-2);line-height:1.5;margin-bottom:24px}
  .btn{
    display:inline-block;padding:13px 26px;border-radius:10px;text-decoration:none;
    background:var(--brand);color:#fff;font-weight:800;font-size:.94rem;
    transition:background .15s;
  }
  .btn:hover{background:var(--brand-d)}
  .nota{margin-top:18px;font-size:.74rem;color:var(--muted);text-align:center}
</style>
</head>
<body>

<div class="marca">
  <img src="assets/logo_as.png" alt="AS Transportes">
  <div class="t2">Soporte de pagos</div>
</div>

<div class="card">
  <div class="card-top"></div>
  <div class="card-body">
    <div class="check">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
    </div>
    <h1>¡Soporte recibido!</h1>
    <p class="sub">Tu comprobante fue enviado correctamente.<br>El equipo de cartera lo verificará pronto.</p>
    <a class="btn" href="index.php">Enviar otro soporte</a>
  </div>
</div>

<div class="nota">Nunca compartas contraseñas en este formulario.</div>

</body>
</html>
