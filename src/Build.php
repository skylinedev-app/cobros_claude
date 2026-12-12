<?php
declare(strict_types=1);

/**
 * Versión de la interfaz. Se calcula sola: la fecha de modificación más reciente de los archivos del
 * shell (un `git pull` que cambie cualquiera la sube). Así no hay que acordarse de subir un número.
 *
 * - index.php inyecta ?v=<build> en css/js y la etiqueta <meta name="app-build">.
 * - Toda respuesta de la API lleva la cabecera X-App-Build: si es mayor que la de la app abierta,
 *   la app limpia su caché local y recarga con ?v=<build> (ver assets/app.js).
 */
final class Build
{
    /** Versión legible (se muestra en "Más"); el número que decide actualizar es id(). */
    public const VERSION = '1.3.0';

    private const FILES = ['index.html', 'sw.js', 'manifest.webmanifest', 'assets/app.js', 'assets/app.css', 'assets/theme.js'];

    public static function id(): int
    {
        $max = 0;
        foreach (self::FILES as $f) {
            $t = @filemtime(COBRO_ROOT . '/' . $f);
            if ($t !== false && $t > $max) {
                $max = (int) $t;
            }
        }
        return $max;
    }

    /** Devuelve el HTML con los archivos propios versionados y las etiquetas de versión. */
    public static function render(string $html, ?int $id = null): string
    {
        $id = $id ?? self::id();
        $html = str_replace(
            ['href="assets/app.css"', 'src="assets/theme.js"', 'src="assets/app.js"'],
            ['href="assets/app.css?v=' . $id . '"', 'src="assets/theme.js?v=' . $id . '"', 'src="assets/app.js?v=' . $id . '"'],
            $html
        );
        $meta = '<meta name="app-build" content="' . $id . '">' . "\n  " . '<meta name="app-version" content="' . self::VERSION . '">';
        return preg_replace('/<meta charset="utf-8">/i', '<meta charset="utf-8">' . "\n  " . $meta, $html, 1) ?? $html;
    }
}
