<?php

declare(strict_types=1);

// Router for the PHP built-in server used by HttpTransportTest. Never used in production code.

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

// Every request that reaches the server is logged, so tests can prove a request was NOT sent.
file_put_contents(
    sys_get_temp_dir() . '/urlkit-server-' . ($_SERVER['SERVER_PORT'] ?? '0') . '.log',
    ($_SERVER['REQUEST_METHOD'] ?? '?') . ' ' . $path . "\n",
    FILE_APPEND,
);

switch ($path) {
    case '/ok':
        header('X-URLKit: yes');
        echo str_repeat('body ', 1000);
        break;
    case '/redirect':
        header('Location: /ok', true, 302);
        break;
    case '/relative-redirect':
        header('Location: ok', true, 301);
        break;
    case '/to-file':
        header('Location: file:///etc/passwd', true, 302);
        break;
    case '/head-not-allowed':
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
            http_response_code(405);
            break;
        }
        echo 'get works';
        break;
    case '/missing':
        http_response_code(404);
        break;
    default:
        http_response_code(500);
}
