<?php
require_once __DIR__ . '/functions.php';
$app    = config('app');
$titulo = $titulo ?? $app['nombre'];

// Evitar que LiteSpeed/el navegador cacheen las páginas con formulario
if (!headers_sent()) {
    header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-LiteSpeed-Cache-Control: no-cache');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($titulo) ?> · <?= e($app['empresa']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root{
    --brand:#2563eb; --brand-d:#1d4ed8; --brand-soft:#eff4ff;
    --text:#0f172a; --text-2:#334155; --line:#e2e8f0; --line-2:#cbd5e1;
    --paper:#f1f5f9; --card:#ffffff; --accent:#16a34a; --danger:#dc2626;
    --muted:#64748b;
    --shadow:0 1px 2px rgba(15,23,42,.05),0 14px 34px -18px rgba(37,99,235,.25);
  }
  *{box-sizing:border-box}
  body{margin:0;font-family:"Plus Jakarta Sans",system-ui,sans-serif;color:var(--text);background:var(--paper);
    background-image:radial-gradient(circle at 50% -10%,#e4ecfb,transparent 45%);
    line-height:1.55;-webkit-font-smoothing:antialiased}
  .wrap{max-width:600px;margin:0 auto;padding:44px 20px 80px}
  .marca{display:flex;flex-direction:column;align-items:center;gap:11px;margin-bottom:28px}
  .brandlock{display:flex;align-items:center;gap:11px}
  .brandlock .mk{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;
    background:linear-gradient(135deg,var(--brand),#3b82f6);box-shadow:0 10px 20px -8px rgba(37,99,235,.5)}
  .brandlock .mk svg{width:24px;height:24px;stroke:#fff}
  .brandlock .wm{font-size:1.5rem;font-weight:800;letter-spacing:-.02em;line-height:1}
  .brandlock .wm b{color:var(--text)}
  .brandlock .wm i{color:var(--brand);font-style:normal;margin-left:5px}
  .marca .cap{font-size:.72rem;color:var(--muted);letter-spacing:.12em;text-transform:uppercase;font-weight:700}
  .card{background:var(--card);border:1px solid var(--line);border-radius:18px;box-shadow:var(--shadow);overflow:hidden}
  .card-top{height:6px;background:linear-gradient(90deg,var(--brand),#60a5fa)}
  .card-body{padding:34px 32px}
  h1{font-weight:800;font-size:1.5rem;letter-spacing:-.02em;margin:0 0 6px}
  .sub{color:var(--muted);margin:0 0 26px;font-size:.93rem}
  label{display:block;font-weight:700;font-size:.88rem;margin:0 0 7px}
  label .req{color:var(--danger)}
  .ayuda{font-size:.82rem;color:var(--muted);margin:-2px 0 10px}
  input[type=text]{width:100%;padding:12px 14px;border:1px solid var(--line-2);border-radius:11px;font:inherit;
    color:var(--text);background:#fff;transition:border-color .15s,box-shadow .15s}
  input[type=text]:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px rgba(37,99,235,.15)}
  .campo{margin-bottom:22px}
  .file{border:1.5px dashed var(--line-2);border-radius:13px;padding:24px;text-align:center;background:#f8fafc;
    cursor:pointer;transition:border-color .15s,background .15s}
  .file:hover{border-color:var(--brand);background:var(--brand-soft)}
  .file input{display:none}
  .file .ico{line-height:0}
  .file .ico svg{width:42px;height:42px;color:var(--brand);animation:flotaIco 2.6s ease-in-out infinite;transition:scale .2s}
  .file:hover .ico svg{scale:1.12}
  .file.tiene .ico svg{animation:none;color:var(--accent)}
  @keyframes flotaIco{0%,100%{transform:translateY(0)}50%{transform:translateY(-5px)}}
  .file .t{font-weight:700;font-size:.92rem;margin-top:4px}
  .file .h{font-size:.8rem;color:var(--muted);margin-top:2px}
  .file.tiene{border-style:solid;border-color:var(--brand);background:var(--brand-soft)}
  .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:14px 18px;border:none;
    border-radius:12px;background:var(--brand);color:#fff;font:inherit;font-weight:700;cursor:pointer;
    transition:background .15s,transform .05s,box-shadow .15s}
  .btn:hover{background:var(--brand-d);box-shadow:0 12px 24px -12px var(--brand)}
  .btn:active{transform:translateY(1px)}
  .alerta{padding:12px 14px;border-radius:11px;font-size:.9rem;margin-bottom:22px;font-weight:500}
  .alerta.error{background:#fee2e2;color:var(--danger);border:1px solid #fecaca}
  .subiendo{text-align:center;padding:14px 4px}
  .subiendo .sb-t{font-weight:700;margin-bottom:16px}
  .sb-bar{height:12px;background:#e2e8f0;border-radius:999px;overflow:hidden}
  .sb-bar i{display:block;height:100%;width:0;border-radius:999px;
    background:linear-gradient(90deg,var(--brand),#60a5fa);transition:width .2s ease}
  .sb-pct{margin-top:10px;font-weight:700;color:var(--brand);font-size:.95rem}
  .subiendo.done .sb-check{width:68px;height:68px;border-radius:50%;background:#dcfce7;color:var(--accent);
    font-size:2.1rem;font-weight:800;display:grid;place-items:center;margin:4px auto 16px;animation:pop .35s ease}
  .subiendo.done .sb-h{color:var(--muted);font-size:.9rem;margin:6px 0 0}
  .subiendo.done .btn{margin-top:16px;text-decoration:none}
  @keyframes pop{0%{transform:scale(.5);opacity:0}70%{transform:scale(1.08)}100%{transform:scale(1);opacity:1}}
  .pie{text-align:center;margin-top:24px;font-size:.78rem;color:var(--muted)}
  @media(max-width:520px){.card-body{padding:26px 20px}h1{font-size:1.32rem}}
</style>
</head>
<body>
<div class="wrap">
  <div class="marca">
    <div class="brandlock">
      <div class="mk"><svg viewBox="0 0 24 24" fill="none" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 16l7-8 7 8"/></svg></div>
      <div class="wm"><b>Innovar</b><i>CRM</i></div>
    </div>
    <div class="cap">Soporte de pagos</div>
  </div>
