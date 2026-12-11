<?php
declare(strict_types=1);

/**
 * Router for PHP's built-in server:
 *   php -S localhost:8080 router.php
 * Blocks the CSV log from being downloaded directly. Apache uses storage/.htaccess.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($path) || $path === '') {
    $path = '/';
}

if (preg_match('#^/storage(?:/|$)#', $path) === 1) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    return true;
}

if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}

$root = realpath(__DIR__);
$full = realpath(__DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $path));
if (
    $root !== false
    && $full !== false
    && is_file($full)
    && (str_starts_with($full, $root . DIRECTORY_SEPARATOR))
) {
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not found\n";
return true;
