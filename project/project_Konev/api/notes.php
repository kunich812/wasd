<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-3 (безопасность):
 *  1) Добавлена авторизация: без сессии — 401.
 *  2) Убран CORS-заголовок Access-Control-Allow-Origin: *.
 *  3) IDOR: обычный пользователь всегда получает только свои
 *     заметки; user_id учитывается лишь для sysadmin/admin.
 * ПАТЧ-9: ревалидация сессии через session_guard.php.
 * ============================================================ */

session_start();
header('Content-Type: application/json; charset=utf-8');

function fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(
        ['error' => $message],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    fail(405, 'Метод не поддерживается. Используйте GET.');
}

// ПАТЧ-9: ревалидация сессии ДО проверки ниже
require_once __DIR__ . '/../session_guard.php';

if (!isset($_SESSION['user_id'])) {
    fail(401, 'Требуется авторизация');
}

require_once __DIR__ . '/../db.php';

$isAdmin = in_array($_SESSION['role'] ?? '', ['sysadmin', 'admin'], true);
$userId  = 0;

if ($isAdmin) {
    if (isset($_GET['user_id'])) {
        $raw = $_GET['user_id'];
        if (!is_string($raw) || !preg_match('/^\d+$/', $raw) || (int) $raw <= 0) {
            fail(400, 'Параметр user_id должен быть целым положительным числом');
        }
        $userId = (int) $raw;
    }
} else {
    $userId = (int) $_SESSION['user_id'];
}

$limit = 50;
if (isset($_GET['limit'])) {
    $raw = $_GET['limit'];
    if (!is_string($raw) || !preg_match('/^\d+$/', $raw)) {
        fail(400, 'Параметр limit должен быть целым числом');
    }
    $limit = (int) $raw;
    if ($limit < 1 || $limit > 100) {
        fail(400, 'Параметр limit должен быть в диапазоне от 1 до 100');
    }
}

$offset = 0;
if (isset($_GET['offset'])) {
    $raw = $_GET['offset'];
    if (!is_string($raw) || !preg_match('/^\d+$/', $raw)) {
        fail(400, 'Параметр offset должен быть целым неотрицательным числом');
    }
    $offset = (int) $raw;
}

$where  = [];
$params = [];
$types  = '';
if ($userId > 0) {
    $where[]  = "n.id_user = ?";
    $params[] = $userId;
    $types   .= 'i';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$sql = "
    SELECT
        n.id,
        n.title,
        n.content,
        n.created_at,
        u.login AS user_login
    FROM `notes` n
    LEFT JOIN `user` u ON u.id_u = n.id_user
    $whereSql
    ORDER BY n.created_at DESC, n.id DESC
    LIMIT ? OFFSET ?
";

$stmt   = null;
$result = null;
try {
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('Ошибка подготовки SQL-запроса');
    }
    $paramsWithLimit   = $params;
    $paramsWithLimit[] = $limit;
    $paramsWithLimit[] = $offset;
    $typesWithLimit    = $types . 'ii';
    $stmt->bind_param($typesWithLimit, ...$paramsWithLimit);
    if (!$stmt->execute()) {
        throw new RuntimeException('Ошибка выполнения SQL-запроса');
    }
    $result = $stmt->get_result();
    if ($result === false) {
        throw new RuntimeException('Ошибка получения результата');
    }
} catch (Throwable $e) {
    error_log('API notes error: ' . $e->getMessage());
    fail(500, 'Внутренняя ошибка сервера');
}

$notes = [];
while ($row = $result->fetch_assoc()) {
    $id        = str_pad((string) $row['id'], 5, '0', STR_PAD_LEFT);
    $login     = $row['user_login'] ?? 'unknown';
    $titleUser = $row['title'] . ' - ' . $login;
    try {
        $dt = new DateTime($row['created_at']);
        $formattedDate = $dt->format('d.m.Y');
    } catch (Throwable $e) {
        $formattedDate = '';
    }
    $notes[] = [
        'id'             => $id,
        'title_user'     => $titleUser,
        'content'        => $row['content'],
        'formatted_date' => $formattedDate,
    ];
}

if ($stmt instanceof mysqli_stmt) {
    $stmt->close();
}

echo json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);