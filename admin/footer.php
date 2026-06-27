</div><!-- /.cont -->
<script>
/* Cierra el menu de usuario al hacer clic fuera */
document.addEventListener('click', function (e) {
  var d = document.querySelector('details.quien[open]');
  if (d && !d.contains(e.target)) { d.removeAttribute('open'); }
});
</script>
</body>
</html>
