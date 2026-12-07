<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-4 (безопасность): CSRF-слой.
 *  csrf_token() — получить/создать токен (один на сессию).
 *  csrf_field() — скрытый input для вставки в формы.
 *  csrf_check() — проверка токена в POST; при ошибке 419.
 * ============================================================ */

function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8')
        . '">';
}

function csrf_check(): void
{
    $token = (string) ($_POST['csrf_token'] ?? '');
    $real  = (string) ($_SESSION['csrf_token'] ?? '');

    if ($token === '' || $real === '' || !hash_equals($real, $token)) {
        http_response_code(419);
        exit('Ошибка проверки CSRF-токена');
    }
}