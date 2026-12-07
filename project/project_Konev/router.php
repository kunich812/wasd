<?php
declare(strict_types=1);

/* ============================================================
 * Роутер для dev-сервера php -S (запуск: php -S localhost:8000 router.php).
 * Отдаёт только файлы с разрешёнными расширениями; всё остальное
 * (.sql, .sh, .py, .json, .txt, .ini, .lock и т.п.) — 404.
 * На Apache защиту дают .htaccess, этот файл не используется.
 * ============================================================ */

$allowedExt = [
    'php', 'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'svg',
    'ttf', 'otf', 'woff', 'woff2', 'ico', 'map',
];

$path = (string) (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');

if ($path === '/') {
    return false; // пусть сервер сам отдаст index.php
}

$file = __DIR__ . $path;
$real = realpath($file);
$root = realpath(__DIR__);

if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
    http_response_code(404);
    exit('Not found');
}

if (!is_file($real)) {
    http_response_code(404);
    exit('Not found');
}

$ext = strtolower((string) pathinfo($real, PATHINFO_EXTENSION));
if (!in_array($ext, $allowedExt, true)) {
    http_response_code(404);
    exit('Not found');
}

return false; // файл разрешён — сервер отдаст/исполнит его штатно