<?php
declare(strict_types=1);

/* ============================================================
 * ПАТЧ-10: Модуль резервного копирования базы данных.
 *  backup_run()        — создать дамп всей БД (mysqldump, при
 *                        его отсутствии — чистый PHP-дамп).
 *  backup_list()       — список существующих бекапов.
 *  backup_delete()     — удалить бекап по имени файла.
 *  backup_restore()    — восстановить БД из файла бекапа.
 *  backup_prune()      — хранить только N последних бекапов.
 * Файлы бекапов хранятся во вне корня доступа в /backups
 * (защищён .htaccess'ом). Имена файлов генерируются сами —
 * пользовательские пути в функции не передаются.
 * ============================================================ */

require_once __DIR__ . '/db.php';

const BACKUP_DIR = __DIR__ . '/backups';
const BACKUP_KEEP = 10; // сколько последних бекапов хранить

/** Каталог бекапов: создать, если нужно. */
function backup_ensure_dir(): string
{
    if (!is_dir(BACKUP_DIR)) {
        mkdir(BACKUP_DIR, 0750, true);
        @file_put_contents(
            BACKUP_DIR . '/.htaccess',
            "Require all denied\n"
        );
        @file_put_contents(
            BACKUP_DIR . '/index.html',
            ''
        );
    }

    return BACKUP_DIR;
}

/** Валидация имени файла бекапа (только сгенерированные нами имена). */
function backup_valid_name(string $name): bool
{
    return (bool) preg_match('/^backup_[A-Za-z0-9]+(_[A-Za-z0-9]+)?\.sql(\.gz)?$/', $name);
}

/** Полный безопасный путь к файлу бекапа или null. */
function backup_path(string $name): ?string
{
    if (!backup_valid_name($name)) {
        return null;
    }
    $real = realpath(BACKUP_DIR . '/' . $name);
    $dir  = realpath(BACKUP_DIR);
    if ($real === false || $dir === false || !str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $real;
}

/** Найти исполняемый mysqldump (или null). */
function backup_mysqldump_binary(): ?string
{
    foreach (['mysqldump', '/usr/bin/mysqldump', '/usr/local/bin/mysqldump'] as $bin) {
        $out = @shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null');
        if ($out !== null && trim((string) $out) !== '') {
            return trim((string) $out);
        }
        // для абсолютных путей command -v может не сработать — проверим напрямую
        if ($bin !== 'mysqldump' && is_executable($bin)) {
            return $bin;
        }
    }

    return null;
}

/**
 * Создать дамп всей базы данных.
 * @return array success(bool), file(string|null), method(string), error(string|null)
 */
function backup_run(?mysqli $conn = null, bool $gzip = false): array
{
    $result = ['success' => false, 'file' => null, 'method' => '', 'error' => null];

    // параметры соединения берём из глобальных переменных db.php
    $host = $GLOBALS['host'] ?? 'localhost';
    $dbName = $GLOBALS['db'] ?? 'project_Konev';
    $user = $GLOBALS['user'] ?? '';
    $pass = $GLOBALS['pass'] ?? '';

    $conn ??= $GLOBALS['conn'] ?? null;
    if (!$conn instanceof mysqli) {
        $result['error'] = 'Нет подключения к базе данных.';
        return $result;
    }

    $dir = backup_ensure_dir();
    $ts  = date('Ymd_His');
    $name = 'backup_' . $ts . ($gzip ? '.sql.gz' : '.sql');
    $path = $dir . '/' . $name;

    $bin = backup_mysqldump_binary();
    if ($bin !== null) {
        $result['method'] = 'mysqldump';
        $cmd = escapeshellarg($bin)
            . ' --no-tablespaces --single-transaction --routines --triggers --events'
            . ' -h ' . escapeshellarg((string) $host)
            . ' -u ' . escapeshellarg((string) $user)
            . ' -p' . escapeshellarg((string) $pass)
            . ' ' . escapeshellarg((string) $dbName);
        if ($gzip) {
            $cmd .= ' | gzip';
        }
        $fullCmd = $cmd . ' > ' . escapeshellarg($path) . ' 2>' . escapeshellarg($dir . '/.last_error');
        @exec($fullCmd, $out, $code);
        $err = @file_get_contents($dir . '/.last_error');
        @unlink($dir . '/.last_error');
        if ($code === 0 && filesize($path) > 0) {
            $result['success'] = true;
            $result['file'] = $name;
            backup_prune();
            return $result;
        }
        @unlink($path);
        $result['error'] = 'mysqldump завершился с ошибкой: ' . trim((string) $err);
        // пробуем PHP-резервный вариант
    }

    // Резервный способ: чистый PHP-дамп
    $result['method'] = 'php';
    try {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Не удалось открыть файл для записи.');
        }
        if ($gzip) {
            $fh = gzopen($path, 'wb6');
        }
        $write = static function (string $s) use ($fh, $gzip): void {
            $gzip ? gzwrite($fh, $s) : fwrite($fh, $s);
        };

        $version = $conn->server_info;
        $write("-- Резервная копия БД `{$dbName}` (MySQL {$version})\n");
        $write('-- Создана: ' . date('Y-m-d H:i:s') . "\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

        $res = $conn->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
        while ($row = $res?->fetch_row()) {
            $t = $row[0];
            $safe = '`' . str_replace('`', '``', $t) . '`';

            $create = $conn->query("SHOW CREATE TABLE $safe")->fetch_row()[1] ?? '';
            $write("-- Структура таблицы `$t`\nDROP TABLE IF EXISTS $safe;\n$create;\n\n");

            $data = $conn->query("SELECT * FROM $safe");
            $cols = [];
            foreach ($data->fetch_fields() as $f) {
                $cols[] = '`' . str_replace('`', '``', $f->name) . '`';
            }
            $colList = implode(', ', $cols);
            $batch = [];
            while ($r = $data->fetch_assoc()) {
                $vals = [];
                foreach ($r as $v) {
                    $vals[] = $v === null ? 'NULL' : "'" . $conn->real_escape_string((string) $v) . "'";
                }
                $batch[] = '(' . implode(', ', $vals) . ')';
                if (count($batch) >= 500) {
                    $write("INSERT INTO $safe ($colList) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $write("INSERT INTO $safe ($colList) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $write("\n");
        }

        $write("SET FOREIGN_KEY_CHECKS = 1;\n");
        $gzip ? gzclose($fh) : fclose($fh);

        $result['success'] = true;
        $result['file'] = $name;
        backup_prune();
    } catch (Throwable $e) {
        if (isset($fh)) {
            $gzip ? @gzclose($fh) : @fclose($fh);
        }
        @unlink($path);
        $result['error'] = 'Ошибка создания бекапа: ' . $e->getMessage();
    }

    return $result;
}

/** Список бекапов (новые -> старые). */
function backup_list(): array
{
    $dir = backup_ensure_dir();
    $items = [];
    foreach (glob($dir . '/backup_*.sql*') ?: [] as $f) {
        clearstatcache(true, $f);
        $items[] = [
            'name' => basename($f),
            'size' => filesize($f),
            'mtime' => filemtime($f),
        ];
    }
    usort($items, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);

    return $items;
}

/** Удалить бекап по имени файла. */
function backup_delete(string $name): bool
{
    $path = backup_path($name);
    if ($path === null) {
        return false;
    }

    return @unlink($path);
}

/** Оставить только $keep последних бекапов. */
function backup_prune(int $keep = BACKUP_KEEP): int
{
    $deleted = 0;
    foreach (array_slice(backup_list(), $keep) as $b) {
        if (backup_delete($b['name'])) {
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Восстановить БД из файла бекапа (построчное выполнение SQL).
 * @return array success(bool), queries(int), error(string|null)
 */
function backup_restore(string $name): array
{
    $result = ['success' => false, 'queries' => 0, 'error' => null];
    $path = backup_path($name);
    if ($path === null) {
        $result['error'] = 'Файл бекапа не найден или имя недопустимо.';
        return $result;
    }

    $conn = $GLOBALS['conn'] ?? null;
    if (!$conn instanceof mysqli) {
        $result['error'] = 'Нет подключения к базе данных.';
        return $result;
    }

    $isGz = str_ends_with($path, '.gz');
    $fh = $isGz ? @gzopen($path, 'rb') : @fopen($path, 'rb');
    if (!$fh) {
        $result['error'] = 'Не удалось открыть файл бекапа.';
        return $result;
    }

    $conn->begin_transaction();
    $conn->query('SET FOREIGN_KEY_CHECKS = 0');

    $buf = '';
    $count = 0;
    $failed = null;
    while (($line = $isGz ? gzgets($fh) : fgets($fh)) !== false) {
        $trimmed = trim($line);
        if ($buf === '' && ($trimmed === '' || str_starts_with($trimmed, '--'))) {
            continue;
        }
        $buf .= $line;
        if (str_ends_with(rtrim($buf), ';')) {
            $sql = rtrim($buf);
            $buf = '';
            if ($sql === '' || preg_match('/^\s*(--|#|\/\*)/', $sql)) {
                continue;
            }
            if (@$conn->query($sql)) {
                $count++;
            } else {
                $failed = $conn->error . ' | запрос: ' . mb_substr($sql, 0, 200);
                break;
            }
        }
    }
    $isGz ? gzclose($fh) : fclose($fh);

    $conn->query('SET FOREIGN_KEY_CHECKS = 1');

    if ($failed !== null) {
        $conn->rollback();
        $result['error'] = 'Ошибка восстановления: ' . $failed;
        return $result;
    }
    $conn->commit();
    $result['success'] = true;
    $result['queries'] = $count;

    return $result;
}

/** Человекочитаемый размер. */
function backup_format_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' Б';
    }
    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1) . ' КБ';
    }

    return round($bytes / 1024 / 1024, 2) . ' МБ';
}
