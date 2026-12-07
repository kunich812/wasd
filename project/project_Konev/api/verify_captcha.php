<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-2 (безопасность):
 *  1) TTL кода — 10 минут.
 *  2) Не более 5 попыток на одну картинку.
 *  3) После успеха код уничтожается (повторное использование
 *     флага без новой картинки невозможно).
 * ============================================================ */

session_start();
header('Content-Type: application/json');

const CAPTCHA_TTL_SECONDS  = 600;
const CAPTCHA_MAX_ATTEMPTS = 5;

function captcha_drop(): void
{
    unset(
        $_SESSION['captcha_code'],
        $_SESSION['captcha_created'],
        $_SESSION['captcha_attempts']
    );
}

$input     = strtoupper(trim($_POST['code'] ?? ''));
$real      = (string) ($_SESSION['captcha_code'] ?? '');
$createdAt = (int) ($_SESSION['captcha_created'] ?? 0);
$attempts  = (int) ($_SESSION['captcha_attempts'] ?? 0);

if ($real === '' || $createdAt === 0) {
    echo json_encode(['success' => false, 'reason' => 'no_captcha']);
    exit;
}

if (time() - $createdAt > CAPTCHA_TTL_SECONDS) {
    captcha_drop();
    echo json_encode(['success' => false, 'reason' => 'expired']);
    exit;
}

if ($attempts >= CAPTCHA_MAX_ATTEMPTS) {
    captcha_drop();
    echo json_encode(['success' => false, 'reason' => 'expired']);
    exit;
}

$_SESSION['captcha_attempts'] = $attempts + 1;

if ($input !== '' && hash_equals($real, $input)) {
    captcha_drop();
    $_SESSION['captcha_verified'] = true;
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false]);
}