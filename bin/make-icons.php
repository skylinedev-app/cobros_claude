<?php
declare(strict_types=1);

/**
 * Genera los íconos PNG de la PWA en assets/icons/ (requiere la extensión GD y una fuente TTF).
 * Uso:  php bin/make-icons.php [ruta/a/fuente-negrita.ttf]
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$font = $argv[1] ?? 'C:/Windows/Fonts/arialbd.ttf';
if (!function_exists('imagecreatetruecolor') || !is_file($font)) {
    fwrite(STDERR, "Necesito GD y una fuente TTF (pásala como argumento).\n");
    exit(1);
}
$dir = dirname(__DIR__) . '/assets/icons';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    fwrite(STDERR, "No pude crear $dir\n");
    exit(1);
}

/** @param float $glyph tamaño del símbolo como fracción del lado (menor en maskable: zona segura) */
function icon(int $size, float $glyph, string $out, string $font): void
{
    $im = imagecreatetruecolor($size, $size);
    // Degradado diagonal esmeralda: #0f766e → #064e3b
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            $t = ($x + $y) / (2 * $size);
            $c = imagecolorallocate($im, (int) (15 + (6 - 15) * $t), (int) (118 + (78 - 118) * $t), (int) (110 + (59 - 110) * $t));
            imagesetpixel($im, $x, $y, $c);
        }
    }
    $white = imagecolorallocate($im, 255, 255, 255);
    $amber = imagecolorallocate($im, 251, 191, 36);
    $px = (int) round($size * $glyph);
    $box = imagettfbbox($px, 0, $font, '$');
    $w = $box[2] - $box[0];
    $h = $box[1] - $box[7];
    $x = (int) round(($size - $w) / 2 - $box[0]);
    $y = (int) round(($size + $h) / 2 - $box[1]);
    imagettftext($im, $px, 0, $x, $y, $white, $font, '$');
    // punto ámbar (el "interés") en la esquina del símbolo
    $r = (int) round($size * 0.055);
    imagefilledellipse($im, (int) ($size * 0.72), (int) ($size * 0.30), $r * 2, $r * 2, $amber);
    imagepng($im, $out, 9);
    imagedestroy($im);
    echo basename($out) . " ({$size}px)\n";
}

icon(192, 0.62, "$dir/icon-192.png", $font);
icon(512, 0.62, "$dir/icon-512.png", $font);
icon(512, 0.44, "$dir/maskable-512.png", $font);   // glifo dentro de la zona segura
icon(180, 0.50, "$dir/apple-touch-icon.png", $font);
icon(32, 0.70, "$dir/favicon-32.png", $font);
