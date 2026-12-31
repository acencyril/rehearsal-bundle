<?php

// A tiny application for the robot. BROKEN says what this copy has wrong.
session_start();
$broken = trim((string) @file_get_contents(__DIR__.'/broken'));
$path = parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH);
$file = __DIR__.'/orders';
$post = 'POST' === $_SERVER['REQUEST_METHOD'];
$go = static function (string $to): never { header('Location: '.$to, true, 303); exit; };
$page = static function (string $title, string $body): void {
    echo '<html><head><title>', $title, '</title><link rel="stylesheet" href="/style.css"></head><body><h1>', $title, '</h1><a href="/orders">Orders</a> <a href="/logout">Log out</a><p>', random_int(0, 999999), '</p>', $body, '</body></html>';
};
match (true) {
    '/' === $path => $page('Shop', '<a href="/login">Sign in</a><a href="/contact">Contact</a><a href="https://example.com/">Elsewhere</a>'),
    '/login' === $path && $post => 'login' !== $broken && 'test' === $_POST['user'] && 'secret' === $_POST['password'] ? ($_SESSION['in'] = true) && $go('/orders') : $go('/login'),
    '/login' === $path => $page('Sign in', '<form method="post"><input name="user"><input type="password" name="password"><button>Go</button></form>'),
    '/logout' === $path => (session_destroy() || true) && $go('/'),
    '/contact' === $path && $post => 'strict' === $broken || '' === $_POST['email'] ? http_response_code(422) && $page('Contact', '') : $go('/'),
    '/contact' === $path => $page('Contact', '<form method="post" name="contact"><input type="email" name="email"><textarea name="text"></textarea><button>Send</button></form>'),
    !isset($_SESSION['in']) => $go('/login'),
    '/orders' === $path && $post => ('silent' === $broken || file_put_contents($file, $_POST['what'].' '.bin2hex(random_bytes(10))."\n", \FILE_APPEND)) && $go('/orders'),
    '/orders' === $path => 'crash' === $broken ? throw new RuntimeException('no orders') : $page('Orders', '<p>Total: '.('sum' === $broken ? 102 : 120).' €</p><pre>'.uniqid().'</pre><ul><li>'.htmlspecialchars((string) @file_get_contents($file)).'</li></ul><form method="post"><input name="what" required><button>Order</button></form>'),
    default => http_response_code(404),
};
