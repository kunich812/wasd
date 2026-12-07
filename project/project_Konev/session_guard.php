<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-9 (жизненный цикл сессии):
 * Ревалидация сессии по БД на каждом запросе:
 *  - пользователь удалён или заблокирован -> сессия уничтожается;
 *  - роль/ФИО/email изменились -> сессия обновляется.
 * ПАТЧ-10 (аудит): устанавливаем @app_user = логин оператора,
 * чтобы триггеры писали в user_audit.changed_by оператора,
 * а не учётную запись БД (USER()).
 * ============================================================ */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';

if (isset($_SESSION['user_id'])) {
    $guardId = (int) $_SESSION['user_id'];
    $guardStmt = $conn->prepare(
        "SELECT id_u, login, role, is_blocked, first_name, last_name, email
         FROM `user` WHERE id_u = ?"
    );
    $guardStmt->bind_param('i', $guardId);
    $guardStmt->execute();
    $guardUser = $guardStmt->get_result()->fetch_assoc();
    $guardStmt->close();

    if (!$guardUser || $guardUser['is_blocked'] === 'да') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $guardParams = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $guardParams['path'],
                $guardParams['domain'],
                $guardParams['secure'],
                $guardParams['httponly']
            );
        }
        session_destroy();
    } else {
        $_SESSION['login']      = $guardUser['login'];
        $_SESSION['role']       = $guardUser['role'];
        $_SESSION['first_name'] = $guardUser['first_name'];
        $_SESSION['last_name']  = $guardUser['last_name'];
        $_SESSION['email']      = $guardUser['email'];

        // ПАТЧ-10: оператор для триггеров аудита (на это соединение)
        $guardSet = $conn->prepare("SET @app_user = ?");
        $guardSet->bind_param('s', $guardUser['login']);
        $guardSet->execute();
        $guardSet->close();
    }
}