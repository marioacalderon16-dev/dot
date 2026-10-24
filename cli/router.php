<?php

declare(strict_types=1);

// Router de `php -S` (dot serve): los archivos de public/ se sirven tal cual; el resto va a public/index.php.
$root = is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? $_SERVER['DOCUMENT_ROOT'] : 'public';
$uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$path = parse_url($uri, PHP_URL_PATH);
if (is_string($path) && $path !== '/' && is_file($root . $path)) {
    return false;
}
require "$root/index.php";
