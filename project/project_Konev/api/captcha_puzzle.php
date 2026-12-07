<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-2 (безопасность):
 *  1) Правильный ответ — перестановка случайных токенов кусочков;
 *     имена файлов больше не содержат позиций (p1..p4).
 *  2) Кусочки хранятся в captcha_tmp/{captcha_id}/ — параллельные
 *     пользователи не удаляют капчу друг другу.
 *  3) Очистка по TTL старых папок, а не glob+unlink всей директории
 *     (net_cache.txt мониторинга больше не страдает).
 * ============================================================ */

session_start();
header('Content-Type: application/json');

const PUZZLE_TTL_SECONDS = 1800;

$srcDir = __DIR__ . '/../captcha_src/';
$tmpDir = __DIR__ . '/../captcha_tmp/';

if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

// 1. Удаляем только просроченные папки капч и старые одиночные png
$now = time();
foreach (glob($tmpDir . '*', GLOB_ONLYDIR) as $dir) {
    if ($now - (int) filemtime($dir) > PUZZLE_TTL_SECONDS) {
        foreach (glob($dir . '/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }
}
foreach (glob($tmpDir . '*.png') as $file) {
    if ($now - (int) filemtime($file) > PUZZLE_TTL_SECONDS) {
        unlink($file);
    }
}

// 2. Выбираем случайную картинку
$images = glob($srcDir . '*.{jpg,jpeg,png}', GLOB_BRACE);
if (empty($images)) {
    echo json_encode(['error' => 'Нет картинок в папке captcha_src'], JSON_UNESCAPED_UNICODE);
    exit;
}
shuffle($images);
$sourceImage = $images[0];
$info = getimagesize($sourceImage);
if (!$info) {
    echo json_encode(['error' => 'Ошибка чтения картинки'], JSON_UNESCAPED_UNICODE);
    exit;
}
switch ($info[2]) {
    case IMAGETYPE_JPEG:
        $img = imagecreatefromjpeg($sourceImage);
        break;
    case IMAGETYPE_PNG:
        $img = imagecreatefrompng($sourceImage);
        break;
    default:
        echo json_encode(['error' => 'Формат не поддерживается'], JSON_UNESCAPED_UNICODE);
        exit;
}

$width  = imagesx($img);
$height = imagesy($img);
$size   = (int) min($width, $height);
$srcX   = (int) (($width - $size) / 2);
$srcY   = (int) (($height - $size) / 2);
$half   = (int) ($size / 2);

$captchaId  = bin2hex(random_bytes(4));
$captchaDir = $tmpDir . $captchaId;
if (!is_dir($captchaDir)) {
    mkdir($captchaDir, 0777, true);
}

// 3. Нарезаем кусочки; публичное имя = случайный токен без позиции
$pieces       = [];
$correctOrder = [];
for ($row = 0; $row < 2; $row++) {
    for ($col = 0; $col < 2; $col++) {
        $piece = imagecreatetruecolor($half, $half);
        imagealphablending($piece, false);
        imagesavealpha($piece, true);
        $transparent = imagecolorallocatealpha($piece, 0, 0, 0, 127);
        imagefill($piece, 0, 0, $transparent);
        imagecopyresampled(
            $piece,
            $img,
            0,
            0,
            (int) ($srcX + ($col * $half)),
            (int) ($srcY + ($row * $half)),
            $half,
            $half,
            $half,
            $half
        );
        $token    = bin2hex(random_bytes(4));
        $fileName = $captchaId . '_' . $token . '.png';
        imagepng($piece, $captchaDir . '/' . $fileName);
        $pieces[]       = $captchaId . '/' . $fileName;
        $correctOrder[] = $token;
    }
}

// 4. Перемешиваем отображаемый порядок, исключаем случайную правильную сборку
$correctPieces = $pieces;
shuffle($pieces);
while ($pieces === $correctPieces) {
    shuffle($pieces);
}

$_SESSION['puzzle_id']      = $captchaId;
$_SESSION['puzzle_answer']  = implode(',', $correctOrder);
$_SESSION['puzzle_created'] = time();

echo json_encode([
    'captcha_id' => $captchaId,
    'pieces'     => $pieces,
]);