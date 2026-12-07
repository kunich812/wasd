<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/../backup.php';

$pageTitle  = 'Админ-панель — Резервные копии';
$activeMenu = 'backup';

/* ---------- Обработка POST-действий (с CSRF-защитой) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['do'] ?? '';

    if ($action === 'create') {
        $gzip = !empty($_POST['gzip']);
        $res = backup_run($conn, $gzip);
        if ($res['success']) {
            @file_put_contents(
                __DIR__ . '/audit_backup.log',
                date('c') . ' user_id=' . (int) ($_SESSION['user_id'] ?? 0)
                . " создал бекап {$res['file']} ({$res['method']})\n",
                FILE_APPEND
            );
            header('Location: backup.php?msg=created&file=' . urlencode((string) $res['file']));
        } else {
            header('Location: backup.php?msg=err_create&e=' . urlencode((string) $res['error']));
        }
        exit;
    }

    if ($action === 'delete') {
        $name = (string) ($_POST['name'] ?? '');
        header('Location: backup.php?msg=' . (backup_delete($name) ? 'deleted' : 'err_generic'));
        exit;
    }

    if ($action === 'restore') {
        $name = (string) ($_POST['name'] ?? '');
        $res = backup_restore($name);
        if ($res['success']) {
            @file_put_contents(
                __DIR__ . '/audit_backup.log',
                date('c') . ' user_id=' . (int) ($_SESSION['user_id'] ?? 0)
                . " восстановил БД из $name (" . (int) $res['queries'] . " запросов)\n",
                FILE_APPEND
            );
            header('Location: backup.php?msg=restored&file=' . urlencode($name));
        } else {
            header('Location: backup.php?msg=err_restore&e=' . urlencode((string) $res['error']));
        }
        exit;
    }

    header('Location: backup.php?msg=err_generic');
    exit;
}

/* ---------- Скачивание бекапа (GET, токен-параметр не заменяет auth) ---------- */
if (isset($_GET['download'])) {
    $path = backup_path((string) $_GET['download']);
    if ($path === null || !is_file($path)) {
        http_response_code(404);
        exit('Файл не найден.');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$backups   = backup_list();
$totalSize = array_sum(array_column($backups, 'size'));
$dirInfo   = @disk_free_space(BACKUP_DIR);

$messages = [
    'created'     => 'Резервная копия успешно создана.',
    'deleted'     => 'Файл бекапа удалён.',
    'restored'    => 'База данных восстановлена из бекапа. Все изменения после создания копии потеряны.',
    'err_create'  => 'Не удалось создать резервную копию.',
    'err_restore' => 'Ошибка восстановления из бекапа.',
    'err_generic' => 'Не удалось выполнить операцию.',
];
$msg = (string) ($_GET['msg'] ?? '');
?>
<?php require __DIR__ . '/_header.php'; ?>
<div class="stats">
    <div class="stat"><div class="num"><?= count($backups) ?></div><div class="lbl">Всего копий</div></div>
    <div class="stat"><div class="num"><?= h(backup_format_size((int) $totalSize)) ?></div><div class="lbl">Общий размер</div></div>
    <div class="stat"><div class="num"><?= $dirInfo !== false ? h(backup_format_size((int) $dirInfo)) : '—' ?></div><div class="lbl">Свободно на диске</div></div>
    <div class="stat"><div class="num" style="font-size:18px;"><?= BACKUP_KEEP ?></div><div class="lbl">Хранится копий</div></div>
</div>

<?php if ($msg !== '') : ?>
<div class="alert alert-<?= str_starts_with($msg, 'err_') ? 'error' : 'success' ?>">
    <?= h($messages[$msg] ?? 'Операция выполнена.') ?>
    <?php if (!empty($_GET['file'])) : ?><code><?= h((string) $_GET['file']) ?></code><?php endif; ?>
    <?php if (!empty($_GET['e'])) : ?><br><small><?= h((string) $_GET['e']) ?></small><?php endif; ?>
</div>
<?php endif; ?>

<h2><i class="fas fa-database"></i> Создание резервной копии</h2>
<form method="post" action="backup.php" class="filters" style="justify-content:flex-start; gap:15px;">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="create">
    <button type="submit" class="btn btn-success"><i class="fas fa-cloud-download-alt"></i> Создать бекап БД</button>
    <label style="display:flex; align-items:center; gap:6px;">
        <input type="checkbox" name="gzip" value="1"> Сжать (gz)
    </label>
    <span style="color:#888; font-size:13px;">
        Будет выгружена база «<?= h((string) ($GLOBALS['db'] ?? '')) ?>» целиком (структура + данные).
    </span>
</form>

<h2 style="margin-top:30px;"><i class="fas fa-archive"></i> Список резервных копий</h2>
<table>
    <thead>
    <tr>
        <th>Файл</th>
        <th>Дата создания</th>
        <th>Размер</th>
        <th style="width: 260px;">Действия</th>
    </tr>
    </thead>
    <tbody>
    <?php if (empty($backups)) : ?>
        <tr><td colspan="4" style="text-align:center; color:#888; padding:30px;">
            Резервные копии не найдены. Создайте первую копию базы данных.
        </td></tr>
    <?php else : ?>
        <?php foreach ($backups as $b) : ?>
            <tr>
                <td><code><?= h($b['name']) ?></code></td>
                <td><?= h(date('d.m.Y H:i:s', (int) $b['mtime'])) ?></td>
                <td><?= h(backup_format_size((int) $b['size'])) ?></td>
                <td>
                    <a href="backup.php?download=<?= urlencode($b['name']) ?>"
                       class="btn btn-sm btn-secondary" title="Скачать файл">
                        <i class="fas fa-download"></i>
                    </a>
                    <form method="post" action="backup.php" style="display:inline;"
                          onsubmit="return confirm('ВНИМАНИЕ! Восстановление перезапишет ВСЮ текущую базу данных из копии <?= h($b['name']) ?>. Продолжить?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="do" value="restore">
                        <input type="hidden" name="name" value="<?= h($b['name']) ?>">
                        <button type="submit" class="btn btn-sm btn-primary" title="Восстановить БД из этой копии">
                            <i class="fas fa-history"></i> Восстановить
                        </button>
                    </form>
                    <form method="post" action="backup.php" style="display:inline;"
                          onsubmit="return confirm('Удалить файл бекапа <?= h($b['name']) ?>?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="do" value="delete">
                        <input type="hidden" name="name" value="<?= h($b['name']) ?>">
                        <button type="submit" class="btn btn-sm btn-danger" title="Удалить копию">
                            <i class="fas fa-trash"></i>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>
<p style="color:#888; font-size:13px; margin-top:15px;">
    <i class="fas fa-info-circle"></i>
    Копии хранятся в защищённой папке <code>backups/</code>. Автоматически сохраняется
    последние <?= BACKUP_KEEP ?> копий — старые удаляются при создании новых.
</p>
<?php require __DIR__ . '/_footer.php'; ?>
