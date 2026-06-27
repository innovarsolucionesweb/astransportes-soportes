<?php
/**
 * notificaciones.php — Centro de notificaciones.
 * Lista las notificaciones pendientes del usuario y permite confirmar o descartar.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/notificaciones.php';

$titulo = 'Notificaciones';
$u      = function_exists('usuario_actual') ? usuario_actual() : null;
$nombre = $u['nombre'] ?? null;
$admin  = function_exists('es_admin') && es_admin();

$msg = ''; $err = '';

/* ---- Resolver (confirmar / descartar) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verificar_csrf') && !verificar_csrf()) {
        $err = 'La sesión expiró. Intenta de nuevo.';
    } else {
        $accion = $_POST['accion'] ?? '';
        $id     = (int) ($_POST['id'] ?? 0);
        if ($id > 0 && in_array($accion, ['confirmar', 'descartar'], true)) {
            $estado = $accion === 'confirmar' ? 'confirmada' : 'descartada';
            if (notif_resolver($id, $estado, $nombre)) {
                $msg = $accion === 'confirmar' ? 'Notificación confirmada.' : 'Notificación descartada.';
            } else {
                $err = 'No se pudo procesar (quizás ya estaba resuelta).';
            }
        }
    }
}

$pendientes = notif_listar_pendientes($nombre, $admin, 100);

require __DIR__ . '/header.php';
?>
<h1>Notificaciones</h1>
<p class="lead">Avisos pendientes de revisar. Confirma los vínculos correctos o descarta los que no apliquen.</p>

<?php if ($msg): ?><div class="nf-aviso ok"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="nf-aviso mal"><?= e($err) ?></div><?php endif; ?>

<div class="panel">
  <?php if (!$pendientes): ?>
    <div class="nf-vacio">
      <div class="nf-vacio-ico">🔔</div>
      <p>No tienes notificaciones pendientes.</p>
    </div>
  <?php else: ?>
    <ul class="nf-lista">
      <?php foreach ($pendientes as $n): ?>
        <li class="nf-item">
          <div class="nf-cuerpo">
            <div class="nf-tit"><?= e($n['titulo']) ?></div>
            <?php if (!empty($n['mensaje'])): ?>
              <div class="nf-msg"><?= e($n['mensaje']) ?></div>
            <?php endif; ?>
            <div class="nf-meta">
              <?php if (!empty($n['factura_ref'])): ?><span class="nf-chip">Factura: <?= e($n['factura_ref']) ?></span><?php endif; ?>
              <?php if (!empty($n['rc'])): ?><span class="nf-chip">RC: <?= e($n['rc']) ?></span><?php endif; ?>
              <span class="nf-fecha"><?= e(date('d/m/Y H:i', strtotime($n['creada_at']))) ?></span>
            </div>
          </div>
          <div class="nf-acc">
            <?php if (!empty($n['enlace'])): ?>
              <a class="btn gh chico" href="<?= e($n['enlace']) ?>">Ver</a>
            <?php endif; ?>
            <form method="post" style="display:inline">
              <?= csrf_campo() ?>
              <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
              <input type="hidden" name="accion" value="confirmar">
              <button class="btn g chico" type="submit">✓ Confirmar</button>
            </form>
            <form method="post" style="display:inline">
              <?= csrf_campo() ?>
              <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
              <input type="hidden" name="accion" value="descartar">
              <button class="btn r chico" type="submit">✕ Descartar</button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>

<style>
  .nf-aviso{padding:11px 14px;border-radius:9px;margin-bottom:16px;font-size:.9rem;font-weight:600}
  .nf-aviso.ok{background:#E4F2E9;color:var(--accent-d)}
  .nf-aviso.mal{background:#F9E7E4;color:var(--danger)}
  .nf-vacio{padding:54px;text-align:center;color:var(--muted)}
  .nf-vacio-ico{font-size:2.4rem;margin-bottom:10px;opacity:.5}
  .nf-lista{list-style:none;margin:0;padding:0}
  .nf-item{display:flex;align-items:center;justify-content:space-between;gap:16px;
    padding:16px 20px;border-bottom:1px solid #F0EEE8;flex-wrap:wrap}
  .nf-item:last-child{border-bottom:none}
  .nf-cuerpo{flex:1;min-width:260px}
  .nf-tit{font-weight:700;color:var(--text);font-size:.95rem;margin-bottom:3px}
  .nf-msg{color:var(--text-2);font-size:.86rem;margin-bottom:6px}
  .nf-meta{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .nf-chip{display:inline-block;padding:2px 9px;border-radius:6px;background:#ECEBF6;
    color:var(--indigo);font-size:.74rem;font-weight:700}
  .nf-fecha{color:var(--muted);font-size:.76rem}
  .nf-acc{display:flex;gap:7px;align-items:center;flex-wrap:wrap}
  .btn.chico{padding:6px 12px;font-size:.8rem}
</style>
<?php require __DIR__ . '/footer.php'; ?>
