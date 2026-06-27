<?php
/**
 * index.php — Formulario público ÚNICO de soporte de pagos.
 *
 * Reemplaza el selector de dos opciones (escolar / facturación).
 * Regla del negocio: comprobante obligatorio + AL MENOS UNO de:
 * Cédula/NIT, placa del vehículo o número de factura.
 *
 * Identidad: AS Transportes (misma línea del panel admin).
 * Autocontenido: no usa el header/footer público anterior.
 */
require_once __DIR__ . '/includes/functions.php';

$error  = limpiar($_GET['e'] ?? '', 300);
$nf     = limpiar($_GET['nf']  ?? '', 100);
$nit    = limpiar($_GET['nit'] ?? '', 30);
$placa  = limpiar($_GET['pl']  ?? '', 15);
$nom    = limpiar($_GET['no']  ?? '', 255);
$tel    = limpiar($_GET['te']  ?? '', 30);
$maxMb  = (int) config('app')['max_archivo_mb'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Soporte de pagos — AS Transportes</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root{
    --bg:#F2F1ED; --card:#FFFFFF; --line:#E4E1D8;
    --brand:#E98E0E; --brand-d:#C77708;
    --text:#26252B; --text-2:#5C5A52; --muted:#8A8678;
    --danger:#B3402F; --ok:#2E7D4F;
  }
  *{box-sizing:border-box;margin:0;padding:0}
  body{
    font-family:'Montserrat',system-ui,sans-serif;background:var(--bg);
    color:var(--text);min-height:100vh;display:flex;flex-direction:column;
    align-items:center;padding:34px 16px 40px;
  }
  .marca{display:flex;flex-direction:column;align-items:center;gap:8px;margin-bottom:22px;text-align:center}
  .marca img{height:100px;width:auto;max-width:90vw}
  .marca .t1{font-size:1.05rem;font-weight:800;letter-spacing:.01em}
  .marca .t2{font-size:.72rem;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:var(--muted)}
  .card{
    width:100%;max-width:520px;background:var(--card);border-radius:14px;
    box-shadow:0 10px 34px rgba(38,37,43,.10);overflow:hidden;
  }
  .card-top{height:5px;background:linear-gradient(90deg,var(--brand),var(--brand-d))}
  .card-body{padding:26px 26px 30px}
  h1{font-size:1.28rem;font-weight:800;margin-bottom:6px}
  .sub{font-size:.88rem;color:var(--text-2);line-height:1.45;margin-bottom:16px}
  .instruccion{
    background:#FBF4E7;border:1px solid #F0DDBC;border-radius:10px;
    padding:12px 14px;font-size:.83rem;line-height:1.5;color:#7A5410;
    margin-bottom:20px;font-weight:500;
  }
  .alerta{
    border-radius:10px;padding:12px 14px;font-size:.86rem;font-weight:600;margin-bottom:18px;
  }
  .alerta.error{background:#F9E7E4;color:var(--danger)}
  .grupo{
    border:1px solid var(--line);border-radius:12px;padding:16px 16px 6px;margin-bottom:18px;
  }
  .grupo-titulo{
    font-size:.72rem;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
    color:var(--text-2);margin-bottom:12px;
  }
  .grupo-titulo .req{color:var(--brand-d)}
  .campo{margin-bottom:14px}
  .campo label{
    display:block;font-size:.78rem;font-weight:700;margin-bottom:5px;color:var(--text)
  }
  .campo label .op{font-weight:500;color:var(--muted);font-size:.72rem}
  .campo input[type=text],.campo input[type=tel]{
    width:100%;padding:11px 13px;border:1px solid var(--line);border-radius:9px;
    font:inherit;font-size:.92rem;color:var(--text);background:#fff;
  }
  .campo input:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px rgba(233,142,14,.16)}
  .ayuda{font-size:.74rem;color:var(--muted);margin-bottom:7px}
  .file{
    display:flex;flex-direction:column;align-items:center;gap:6px;cursor:pointer;
    border:2px dashed var(--line);border-radius:12px;padding:22px 14px;text-align:center;
    transition:border-color .15s, background .15s;
  }
  .file:hover{border-color:var(--brand)}
  .file.tiene{border-color:var(--ok);background:#F1F8F3;border-style:solid}
  .file input{display:none}
  .file .ico{width:34px;height:34px;color:var(--brand-d)}
  .file .ico svg{width:100%;height:100%}
  .file .t{font-size:.9rem;font-weight:700}
  .file .h{font-size:.74rem;color:var(--muted)}
  .btn{
    width:100%;margin-top:6px;padding:14px;border:0;border-radius:10px;cursor:pointer;
    background:var(--brand);color:#fff;font:inherit;font-size:.98rem;font-weight:800;
    letter-spacing:.01em;transition:background .15s;
  }
  .btn:hover{background:var(--brand-d)}
  .btn:disabled{opacity:.6;cursor:wait}
  .nota{margin-top:18px;font-size:.74rem;color:var(--muted);text-align:center}
  .err-grupo{display:none;font-size:.78rem;font-weight:700;color:var(--danger);margin:-6px 0 12px}
  .err-grupo.on{display:block}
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
    <h1>Reporta tu pago</h1>
    <p class="sub">Envía el comprobante y los datos para aplicar tu pago correctamente.</p>

    <div class="instruccion">
      Adjunte el soporte de pago e indique <strong>al menos uno</strong> de los siguientes datos:
      <strong>Cédula/NIT</strong>, <strong>placa del vehículo</strong> o <strong>número de factura</strong>.
      Esta información es obligatoria para la correcta aplicación del pago.
    </div>

    <?php if ($error): ?>
      <div class="alerta error"><?= e($error) ?></div>
    <?php endif; ?>

    <form action="procesar.php" method="post" enctype="multipart/form-data" id="frm" novalidate>
      <?= csrf_campo() ?>
      <input type="hidden" name="tipo" value="soporte">
      <input type="text" name="website" tabindex="-1" autocomplete="off"
             style="position:absolute;left:-9999px" aria-hidden="true">

      <div class="grupo">
        <div class="grupo-titulo">Datos para aplicar el pago — al menos uno <span class="req">*</span></div>

        <div class="campo">
          <label for="nit">Cédula / NIT</label>
          <input type="text" id="nit" name="nit_cedula" maxlength="30"
                 inputmode="numeric" value="<?= e($nit) ?>" placeholder="Ej: 900123456">
        </div>

        <div class="campo">
          <label for="pl">Placa del vehículo</label>
          <input type="text" id="pl" name="placa" maxlength="15"
                 value="<?= e($placa) ?>" placeholder="Ej: ABC123" style="text-transform:uppercase">
        </div>

        <div class="campo">
          <label for="nf">Número de factura</label>
          <input type="text" id="nf" name="numero_factura" maxlength="100"
                 value="<?= e($nf) ?>" placeholder="Ej: M58900">
        </div>
      </div>
      <div class="err-grupo" id="errGrupo">Debes indicar al menos uno: Cédula/NIT, placa o número de factura.</div>

      <div class="grupo">
        <div class="grupo-titulo">Datos de contacto <span style="font-weight:500;text-transform:none;letter-spacing:0">(opcional, por si necesitamos confirmar algo)</span></div>

        <div class="campo">
          <label for="no">Nombre <span class="op">— opcional</span></label>
          <input type="text" id="no" name="nombre" maxlength="255" value="<?= e($nom) ?>">
        </div>

        <div class="campo">
          <label for="te">Celular <span class="op">— opcional</span></label>
          <input type="tel" id="te" name="telefono" maxlength="30" inputmode="tel" value="<?= e($tel) ?>">
        </div>
      </div>

      <div class="campo">
        <label>Soporte de pago <span style="color:var(--brand-d)">*</span></label>
        <div class="ayuda">Imagen o PDF · máximo <?= $maxMb ?> MB</div>
        <label class="file" id="drop">
          <input type="file" name="soporte" id="soporte" required
                 accept=".jpg,.jpeg,.png,.webp,.pdf,image/*,application/pdf">
          <div class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/><path d="M12 16V4"/><path d="M7 9l5-5 5 5"/></svg></div>
          <div class="t" id="ftxt">Añadir archivo</div>
          <div class="h">Toca para seleccionar el comprobante</div>
        </label>
      </div>

      <button class="btn" type="submit" id="btnEnviar">Enviar soporte</button>
    </form>

    <div class="nota">Nunca compartas contraseñas en este formulario.</div>
  </div>
</div>

<script>
  var inp = document.getElementById('soporte'),
      box = document.getElementById('drop'),
      txt = document.getElementById('ftxt'),
      frm = document.getElementById('frm'),
      btn = document.getElementById('btnEnviar'),
      errG = document.getElementById('errGrupo'),
      pl  = document.getElementById('pl');

  inp.addEventListener('change', function () {
    if (inp.files.length) { txt.textContent = inp.files[0].name; box.classList.add('tiene'); }
    else { txt.textContent = 'Añadir archivo'; box.classList.remove('tiene'); }
  });

  pl.addEventListener('input', function () { pl.value = pl.value.toUpperCase(); });

  frm.addEventListener('submit', function (ev) {
    var nit = document.getElementById('nit').value.trim(),
        pla = pl.value.trim(),
        nf  = document.getElementById('nf').value.trim();

    // Regla: al menos uno de los tres identificadores
    if (nit === '' && pla === '' && nf === '') {
      ev.preventDefault();
      errG.classList.add('on');
      document.getElementById('nit').focus();
      window.scrollTo({ top: errG.offsetTop - 140, behavior: 'smooth' });
      return;
    }
    errG.classList.remove('on');

    // Archivo obligatorio (refuerzo del required nativo)
    if (!inp.files.length) {
      ev.preventDefault();
      box.style.borderColor = 'var(--danger)';
      return;
    }

    btn.disabled = true;
    btn.textContent = 'Enviando…';
  });
</script>
</body>
</html>
