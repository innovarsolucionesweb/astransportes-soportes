// Subida con barra de progreso y confirmación visible.
// Se activa solo si existe un formulario con id="frm".
(function () {
  var form = document.getElementById('frm');
  if (!form) return;

  var card = form.parentNode;        // .card-body
  var btn  = form.querySelector('button[type=submit]');

  function mostrarError(msg) {
    var ex = card.querySelector('.alerta.error');
    if (!ex) {
      ex = document.createElement('div');
      ex.className = 'alerta error';
      card.insertBefore(ex, form);
    }
    ex.textContent = msg;
    ex.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  form.addEventListener('submit', function (e) {
    // Si el navegador detecta campos requeridos vacíos, deja que muestre su aviso
    if (!form.checkValidity()) return;
    e.preventDefault();

    if (btn) btn.disabled = true;

    // Construir panel de progreso
    var prog = document.createElement('div');
    prog.className = 'subiendo';
    prog.innerHTML =
      '<div class="sb-t">Enviando soporte…</div>' +
      '<div class="sb-bar"><i></i></div>' +
      '<div class="sb-pct">0%</div>';
    form.style.display = 'none';
    card.appendChild(prog);

    var fill = prog.querySelector('.sb-bar i');
    var pct  = prog.querySelector('.sb-pct');
    var ttl  = prog.querySelector('.sb-t');

    var xhr = new XMLHttpRequest();
    xhr.open('POST', form.getAttribute('action') || 'procesar.php');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

    xhr.upload.onprogress = function (ev) {
      if (!ev.lengthComputable) return;
      var p = Math.round((ev.loaded / ev.total) * 100);
      fill.style.width = p + '%';
      pct.textContent = p + '%';
      if (p >= 100) { ttl.textContent = 'Procesando…'; pct.textContent = 'Casi listo…'; }
    };

    xhr.onload = function () {
      var ok = false, msg = 'Ocurrió un error. Intenta de nuevo.';
      try {
        var r = JSON.parse(xhr.responseText);
        ok = !!r.ok;
        if (r.error) msg = r.error;
      } catch (_) {}

      if (ok) {
        prog.className = 'subiendo done';
        prog.innerHTML =
          '<div class="sb-check">✓</div>' +
          '<div class="sb-t">¡Soporte recibido!</div>' +
          '<div class="sb-h">Tu comprobante se envió correctamente. El equipo lo verificará pronto.</div>' +
          '<a class="btn" href="index.php">Enviar otro soporte</a>';
      } else {
        prog.remove();
        form.style.display = '';
        if (btn) btn.disabled = false;
        mostrarError(msg);
      }
    };

    xhr.onerror = function () {
      prog.remove();
      form.style.display = '';
      if (btn) btn.disabled = false;
      mostrarError('No se pudo conectar. Revisa tu conexión e intenta de nuevo.');
    };

    xhr.send(new FormData(form));
  });
})();
