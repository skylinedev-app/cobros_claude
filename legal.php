<?php
declare(strict_types=1);

/**
 * Páginas legales públicas (sin sesión): legal.php?p=privacidad | legal.php?p=terminos
 * Los datos del responsable salen de config.php → 'legal'; lo que falte se ve como [COMPLETAR: …].
 */
require __DIR__ . '/src/bootstrap.php';
cobro_security_headers();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');

$p = ($_GET['p'] ?? '') === 'terminos' ? 'terminos' : 'privacidad';
$l = array_map(function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}, cobro_legal());
$title = $p === 'terminos' ? 'Términos y condiciones' : 'Política de tratamiento de datos';
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="robots" content="noindex,nofollow">
  <meta name="color-scheme" content="light dark">
  <title><?= $title ?> · Cobro</title>
  <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32.png">
  <link rel="stylesheet" href="assets/legal.css?v=<?= (int) @filemtime(__DIR__ . '/assets/legal.css') ?>">
</head>
<body>
<nav aria-label="Páginas legales">
  <a href="./">Volver a Cobro</a>
  <a href="legal.php?p=privacidad"<?= $p === 'privacidad' ? ' aria-current="page"' : '' ?>>Privacidad</a>
  <a href="legal.php?p=terminos"<?= $p === 'terminos' ? ' aria-current="page"' : '' ?>>Términos</a>
</nav>
<main>
<h1><?= $title ?></h1>
<p class="v">Versión <?= Spaces::TERMS_VERSION ?></p>
<?php if ($p === 'privacidad') { ?>
<p>Esta política explica cómo se tratan los datos personales en Cobro, según la Ley 1581 de 2012 y el Decreto 1377 de 2013 de Colombia.</p>
<h2>1. Responsable</h2>
<p><?= $l['responsable'] ?><br><?= $l['ciudad'] ?><br>Contacto: <?= $l['correo'] ?></p>
<h2>2. Qué datos se guardan</h2>
<ul>
  <li><b>De quien usa un espacio:</b> nombre, usuario, correo (si se registró), contraseña cifrada de forma irreversible y la fecha en que aceptó estos textos.</li>
  <li><b>De las personas a quienes les presta:</b> nombre, teléfono, notas, préstamos, abonos y recordatorios. Los escribe quien usa el espacio.</li>
  <li><b>De su dinero:</b> cuentas, saldos, ingresos, gastos y datos para recibir pagos.</li>
  <li><b>Técnicos:</b> dirección IP en los intentos de entrada y en el registro de acciones sensibles.</li>
</ul>
<h2>3. Para qué se usan</h2>
<p>Solo para llevar las cuentas de los préstamos, preparar recordatorios, permitir la entrada y la recuperación de la contraseña, hacer copias de seguridad y proteger el servicio. No se venden ni se usan para publicidad.</p>
<h2>4. Face ID o huella (opcional)</h2>
<p>Es un dato sensible y nadie está obligado a usarlo. El rostro o la huella nunca salen del teléfono ni llegan a Cobro: el servidor solo guarda una clave pública que confirma el desbloqueo. Se activa y se desactiva en Más.</p>
<h2>5. Quién puede ver los datos</h2>
<p>Cada espacio se guarda en un archivo separado y dentro de la app una persona no ve el espacio de otra. El responsable administra el servidor y las copias, por lo que tiene acceso técnico a los archivos.</p>
<p>También intervienen el proveedor de alojamiento y, si están configurados, los servicios de correo y Google Drive donde se guardan copias. Al abrir la app se descargan dos librerías desde jsDelivr y code.jquery.com, que reciben la dirección IP. Los mensajes de WhatsApp solo salen cuando el usuario los envía. Algunos de estos servicios pueden estar fuera de Colombia.</p>
<h2>6. Cookies y almacenamiento</h2>
<p>Se usa una sola cookie, necesaria para mantener la sesión. El teléfono guarda además una copia de los datos y las preferencias para funcionar sin internet; se borra al cerrar sesión, salvo preferencias como el tema. No hay cookies de analítica ni de publicidad.</p>
<h2>7. Cuánto tiempo se guardan</h2>
<p>Mientras el espacio exista. Al eliminar la cuenta se borran del servidor los datos del espacio y sus copias locales. Las copias que ya se enviaron por correo o a Drive no se borran solas: se pide su eliminación al contacto del punto 1. Queda un registro mínimo de la eliminación (usuario, fecha e IP) como prueba; los registros de acciones se borran al año.</p>
<h2>8. Derechos</h2>
<p>Toda persona, incluidas aquellas a quienes se les prestó dinero, puede conocer, actualizar, rectificar y suprimir sus datos, pedir prueba de la autorización, revocarla y presentar quejas ante la Superintendencia de Industria y Comercio. Se ejercen escribiendo a <?= $l['correo'] ?>. Las consultas se responden en máximo 10 días hábiles y los reclamos en máximo 15 días hábiles, prorrogables según la ley.</p>
<h2>9. Eliminar la cuenta</h2>
<p>En la app: Más → Eliminar mi cuenta. Si no puede entrar, escriba a <?= $l['correo'] ?>.</p>
<h2>10. Cambios</h2>
<p>Si esta política cambia de forma importante, la app volverá a pedir la aceptación.</p>
<?php } else { ?>
<p>Al usar un espacio en Cobro se aceptan estas reglas.</p>
<h2>1. Qué es Cobro</h2>
<p>Una herramienta privada para anotar préstamos, abonos y dinero propio. No es un banco ni una entidad financiera: no presta, no recibe, no guarda ni mueve dinero. Es gratuita y no hay pagos dentro de la app.</p>
<h2>2. Quién puede usarla</h2>
<p>Personas mayores de 18 años a las que el administrador les creó un espacio.</p>
<h2>3. Responsabilidad de quien usa un espacio</h2>
<ul>
  <li>Cuidar su contraseña y su teléfono.</li>
  <li>Registrar información verdadera y tener autorización de las personas cuyos datos anota.</li>
  <li>Cobrar con respeto y dentro de la ley, incluido el límite legal de intereses.</li>
</ul>
<h2>4. Cálculos</h2>
<p>Los intereses, cuotas y saldos se calculan con los datos registrados. Son una ayuda: conviene revisarlos antes de cobrar o de firmar un acuerdo.</p>
<h2>5. Disponibilidad</h2>
<p>Se hacen esfuerzos razonables para que funcione y para guardar copias, pero puede haber fallas o interrupciones.</p>
<h2>6. Suspensión y eliminación</h2>
<p>El administrador puede desactivar un espacio por uso indebido. Cada persona puede eliminar su cuenta cuando quiera desde Más → Eliminar mi cuenta.</p>
<h2>7. Propiedad</h2>
<p>El código y el diseño pertenecen a su titular. Los datos registrados son de quien los registra.</p>
<h2>8. Ley y contacto</h2>
<p>Aplican las leyes de Colombia. Contacto: <?= $l['responsable'] ?>, <?= $l['ciudad'] ?>, <?= $l['correo'] ?>.</p>
<?php } ?>
</main>
<footer>© <?= date('Y') ?> <?= $l['responsable'] ?> · <?= $l['ciudad'] ?> · <?= $l['correo'] ?></footer>
</body>
</html>
