<?php
require_once __DIR__ . '/../includes/functions.php';
$app    = config('app');
$titulo = $titulo ?? 'Panel';
$u      = function_exists('usuario_actual') ? usuario_actual() : null;
$rolAct = function_exists('usuario_rol') ? usuario_rol() : 'consulta';

$actual  = basename($_SERVER['SCRIPT_NAME'] ?? '');
$tipoGet = $_GET['tipo'] ?? '';
$onTodos = ($actual === 'dashboard.php' && $tipoGet === '') || $actual === 'ver.php';
$onUsr   = ($actual === 'usuarios.php');
$onBanco = ($actual === 'bancos.php');
$onPagd  = ($actual === 'pagados.php');
$onRC    = ($actual === 'recibos_caja.php');
$onConsulta = ($actual === 'consulta.php');

// Iniciales para el avatar
$ini = '';
foreach (preg_split('/\s+/', trim((string)($u['nombre'] ?? ''))) as $w) {
    if ($w !== '') { $ini .= mb_strtoupper(mb_substr($w, 0, 1)); }
}
$ini = mb_substr($ini, 0, 2) ?: 'U';

// Notificaciones pendientes (para la campana)
$nfPend = 0;
if (is_file(__DIR__ . '/../includes/notificaciones.php')) {
    require_once __DIR__ . '/../includes/notificaciones.php';
    $nfAdmin = function_exists('es_admin') && es_admin();
    $nfPend  = function_exists('notif_contar_pendientes')
        ? notif_contar_pendientes($u['nombre'] ?? null, $nfAdmin) : 0;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($titulo) ?> · AS Transportes</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root{
    /* Paleta AS Transportes (tomada del logo) */
    --brand:#E98E0E;            /* naranja dorado: accion primaria */
    --brand-d:#C77607;
    --brand-soft:#FCF1DF;
    --indigo:#36318F;           /* azul del logo: acentos y enlaces */
    --indigo-d:#28246B;
    --asfalto:#121116;          /* topbar */
    --asfalto-2:#1C1B22;

    --ink:#36318F;
    --ink-soft:#56555E;
    --text:#1B1A20; --text-2:#43424B;
    --paper:#F2F1ED; --card:#FFFFFF;
    --line:#E4E2DB; --line-2:#CFCCC2;
    --accent:#1E7A45; --accent-d:#155C33;   /* verificado */
    --amber:#B26E08;                          /* pendiente */
    --danger:#BB3524;                         /* rechazado */
    --muted:#75747C;
    --shadow:0 1px 2px rgba(27,26,32,.05),0 10px 26px -20px rgba(27,26,32,.35);
  }
  *{box-sizing:border-box}
  html,body{margin:0}
  body{font-family:"Montserrat",system-ui,sans-serif;color:var(--text);background:var(--paper);
    -webkit-font-smoothing:antialiased;line-height:1.5}
  a{color:var(--indigo)}
  :focus-visible{outline:3px solid var(--brand);outline-offset:2px}

  /* ================= Topbar (blanco + franja naranja) ================= */
  .top{background:#fff;border-bottom:3px solid var(--brand);box-shadow:0 1px 0 var(--line)}
  .top-in{max-width:1180px;margin:0 auto;padding:0 24px;height:64px;display:flex;align-items:center;gap:26px}
  .top .brand{display:flex;align-items:center;flex:0 0 auto}
  .top .brand img{height:40px;display:block}

  .top nav{display:flex;align-self:stretch;gap:2px}
  .top nav a{display:flex;align-items:center;padding:0 15px;color:var(--text-2);text-decoration:none;
    font-size:.9rem;font-weight:600;letter-spacing:.01em;position:relative;transition:color .15s}
  .top nav a:hover{color:var(--text)}
  .top nav a.on{color:var(--brand-d)}
  .top nav a.on::after{content:"";position:absolute;left:12px;right:12px;bottom:-3px;height:3px;background:var(--brand)}

  /* Usuario (arriba a la derecha) */
  .quien{margin-left:auto;position:relative}
  .quien summary{list-style:none;display:flex;align-items:center;gap:10px;cursor:pointer;
    padding:6px 8px;border-radius:9px;transition:background .15s}
  .quien summary::-webkit-details-marker{display:none}
  .quien summary:hover{background:#F2F1ED}
  .quien .av{width:34px;height:34px;border-radius:8px;background:var(--brand);color:#1B1206;
    display:grid;place-items:center;font-weight:700;font-size:.82rem}
  .quien .nm{color:var(--text);font-size:.88rem;font-weight:600;max-width:160px;
    overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .quien .nm small{display:block;color:var(--muted);font-weight:500;font-size:.72rem;line-height:1.2}
  .quien .caret{color:var(--muted);font-size:.7rem}
  .quien[open] .caret{transform:rotate(180deg)}
  .quien-menu{position:absolute;right:0;top:calc(100% + 10px);background:#fff;border:1px solid var(--line);
    border-radius:12px;box-shadow:0 24px 50px -22px rgba(0,0,0,.45);min-width:230px;z-index:60;overflow:hidden}
  .quien-menu .qm-top{padding:14px 16px;border-bottom:1px solid var(--line)}
  .quien-menu .qm-top b{display:block;font-size:.92rem}
  .quien-menu .qm-top span{display:block;color:var(--muted);font-size:.8rem;margin-top:1px;word-break:break-all}
  .quien-menu .qm-rol{display:inline-block;margin-top:8px;padding:2px 9px;border-radius:6px;
    background:var(--brand-soft);color:var(--brand-d);font-size:.72rem;font-weight:700;
    text-transform:uppercase;letter-spacing:.06em}
  .quien-menu a{display:block;padding:11px 16px;text-decoration:none;color:var(--text-2);
    font-size:.88rem;font-weight:600}
  .quien-menu a:hover{background:#FAF9F6;color:var(--text)}
  .quien-menu a.salir{color:var(--danger)}

  .cont{padding:30px 24px 48px;max-width:1180px;width:100%;margin:0 auto}

  h1{font-weight:800;font-size:1.5rem;letter-spacing:-.01em;text-transform:uppercase;
    color:var(--text);margin:0 0 4px}
  .lead{color:var(--muted);font-size:.92rem;margin:0 0 24px}

  /* ============ Stats: tablero de terminal ============ */
  .stats{display:grid;grid-template-columns:repeat(4,1fr);margin-bottom:24px;
    background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:var(--shadow);overflow:hidden}
  .stat{padding:18px 22px 16px;position:relative}
  .stat + .stat{border-left:1px solid var(--line)}
  .stat::before{display:none}
  .stat .l{order:-1;font-size:.7rem;color:var(--muted);font-weight:700;text-transform:uppercase;
    letter-spacing:.1em;margin:0 0 4px;display:block}
  .stat .n{font-size:2.1rem;font-weight:800;letter-spacing:-.02em;color:var(--text);
    line-height:1;font-variant-numeric:tabular-nums}
  .stat{display:flex;flex-direction:column}

  /* ============ Tabs ============ */
  .tabs{display:flex;gap:0;margin-bottom:14px;flex-wrap:wrap;background:var(--card);
    border:1px solid var(--line);border-radius:10px;padding:4px;width:fit-content;max-width:100%}
  .tabs a{padding:8px 16px;border-radius:7px;text-decoration:none;font-size:.86rem;font-weight:600;
    color:var(--text-2);border:none;background:transparent;transition:all .12s}
  .tabs a:hover{color:var(--text)}
  .tabs a.on{background:var(--asfalto);color:#fff}

  /* ============ Panel / tabla ============ */
  .panel{background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:var(--shadow);overflow:hidden}
  table{width:100%;border-collapse:collapse;font-size:.9rem}
  th{text-align:left;font-size:.7rem;text-transform:uppercase;letter-spacing:.09em;color:var(--muted);
    padding:13px 18px;border-bottom:2px solid var(--line);background:#FAF9F6;font-weight:700}
  td{padding:13px 18px;border-bottom:1px solid #F0EEE8;vertical-align:middle;color:var(--text-2);
    font-variant-numeric:tabular-nums}
  tr:last-child td{border-bottom:none}
  tbody tr{transition:background .12s}
  tbody tr:hover td{background:#FAF9F6}

  .pill{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:6px;
    font-size:.74rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
  .pill::before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}
  .p-pend{background:#FBF2E2;color:var(--amber)}
  .p-ver{background:#E4F2E9;color:var(--accent-d)}
  .p-rech{background:#F9E7E4;color:var(--danger)}
  .tag{display:inline-block;padding:3px 10px;border-radius:6px;font-size:.74rem;font-weight:700;
    background:#ECEBF6;color:var(--indigo)}

  /* ============ Botones ============ */
  .btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:9px 17px;border:none;
    border-radius:9px;background:var(--brand);color:#1B1206;font:inherit;font-weight:700;font-size:.86rem;
    cursor:pointer;text-decoration:none;transition:background .15s,transform .05s}
  .btn:hover{background:var(--brand-d);color:#fff}
  .btn:active{transform:translateY(1px)}
  .btn.g{background:var(--accent);color:#fff}.btn.g:hover{background:var(--accent-d)}
  .btn.r{background:#fff;color:var(--danger);border:1px solid #ECC8C2}.btn.r:hover{background:#FBF1EF}
  .btn.gh{background:#fff;color:var(--text-2);border:1px solid var(--line-2)}.btn.gh:hover{background:#FAF9F6;color:var(--text)}

  .vacio{padding:54px;text-align:center;color:var(--muted);font-size:.92rem}
  .right{text-align:right}

  @media(max-width:900px){
    .top-in{height:auto;flex-wrap:wrap;padding:10px 16px;gap:10px}
    .top .brand img{height:34px}
    .top nav{order:3;width:100%;overflow-x:auto;margin:0 -16px;padding:0 16px;border-top:1px solid var(--line)}
    .top nav a{padding:12px;white-space:nowrap}
    .top nav a.on::after{bottom:0}
    .quien .nm{display:none}
    .cont{padding:20px 16px 40px}
    .stats{grid-template-columns:repeat(2,1fr)}
    .stats .stat:nth-child(3),.stats .stat:nth-child(4){border-top:1px solid var(--line)}
    .stats .stat:nth-child(3){border-left:none}
    .tabla-scroll{overflow-x:auto}table{min-width:640px}
  }
  /* ===== Campana de notificaciones ===== */
  .nf-bell{position:relative;display:flex;align-items:center;justify-content:center;
    width:40px;height:40px;border-radius:10px;color:var(--text-2);text-decoration:none;
    transition:background .15s,color .15s;flex:0 0 auto}
  .nf-bell:hover{background:#F2F1ED;color:var(--text)}
  .nf-badge{position:absolute;top:4px;right:4px;min-width:17px;height:17px;padding:0 4px;
    border-radius:9px;background:var(--danger);color:#fff;font-size:.66rem;font-weight:800;
    display:flex;align-items:center;justify-content:center;line-height:1;
    box-shadow:0 0 0 2px #fff}
</style>
</head>
<body>
<header class="top">
  <div class="top-in">
    <a class="brand" href="dashboard.php">
      <img src="../assets/logo_as.png" alt="AS Transportes">
    </a>

    <nav>
      <a class="<?= $onTodos ? 'on' : '' ?>" href="dashboard.php">Soportes</a>
      <a class="<?= $onBanco ? 'on' : '' ?>" href="bancos.php">Cuadre de bancos</a>
      <!-- OCULTO temporal (consulta.php en arreglo): <a class="<?= $onConsulta ? 'on' : '' ?>" href="consulta.php">Consulta</a> -->
      <a class="<?= $onPagd ? 'on' : '' ?>" href="pagados.php">Pagados</a>
      <a class="<?= $onRC ? 'on' : '' ?>" href="recibos_caja.php">Recibos de Caja</a>
      <?php if (function_exists('es_admin') && es_admin()): ?>
        <a class="<?= $onUsr ? 'on' : '' ?>" href="usuarios.php">Usuarios</a>
      <?php endif; ?>
    </nav>

    <a class="nf-bell" href="notificaciones.php" title="Notificaciones" aria-label="Notificaciones">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
      <?php if ($nfPend > 0): ?><span class="nf-badge"><?= $nfPend > 99 ? '99+' : (int) $nfPend ?></span><?php endif; ?>
    </a>

    <details class="quien">
      <summary>
        <span class="av"><?= e($ini) ?></span>
        <span class="nm"><?= e($u['nombre'] ?? '') ?><small><?= e(rol_nombre($rolAct)) ?></small></span>
        <span class="caret">▾</span>
      </summary>
      <div class="quien-menu">
        <div class="qm-top">
          <b><?= e($u['nombre'] ?? '') ?></b>
          <span><?= e($u['email'] ?? '') ?></span>
          <span class="qm-rol"><?= e(rol_nombre($rolAct)) ?></span>
        </div>
        <a href="../escolar.php" target="_blank" rel="noopener">Abrir formulario escolar ↗</a>
        <a href="../facturacion.php" target="_blank" rel="noopener">Abrir formulario facturación ↗</a>
        <a class="salir" href="logout.php">Cerrar sesión</a>
      </div>
    </details>
  </div>
</header>

<div class="cont">
