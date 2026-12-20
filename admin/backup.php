<?php
// 管理员数据库备份 - 一键下载SQLite数据库文件（可选打包upload目录）
// 安全：本页可导出整库（含全部业务数据与密码哈希），敏感度与「数据库管理」同级 ——
//       管理页改错数据还留在服务器上，这里下载等于数据出境，因此同样纳入二次验证保护。
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_ops.php';
require_once __DIR__ . '/db_admin_secure.php';

// 二次验证关卡：未验证一律跳转验证页
dbm_guard_require();

$act = $_GET['act'] ?? 'view';

// 下载属敏感操作：要求 5 分钟内真实验证过（信任设备不满足该条件）
if ($act === 'download' || $act === 'download_full') {
    dbm_guard_require(true, site_url('admin/backup.php'));
}

// ============ 下载完整备份（数据库 + upload 目录打包 ZIP） ============
if ($act === 'download_full') {
    csrf_check_get();
    if (!class_exists('ZipArchive')) {
        // ZipArchive 不可用时回退到仅下载数据库
        header('Location: ' . site_url('admin/backup.php?msg=' . urlencode('服务器未启用 zip 扩展，已为您下载纯数据库备份')));
        // 直接走 download 分支
        $act = 'download';
    } else {
        $pdo = db();
        $pdo->exec("PRAGMA wal_checkpoint(FULL)");

        $srcDb = DB_FILE;
        if (!is_file($srcDb)) {
            echo msg_raw('数据库文件不存在', 'err');
            require __DIR__ . '/header.php';
            require __DIR__ . '/footer.php';
            exit;
        }

        // 临时 zip 文件
        $tmpZip = __DIR__ . '/../db/backup_full_' . date('Ymd_His') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            echo msg_raw('无法创建ZIP文件', 'err');
            require __DIR__ . '/header.php';
            require __DIR__ . '/footer.php';
            exit;
        }

        // 加入数据库文件（复制到临时名避免锁）
        $tmpDb = $srcDb . '.bak_' . date('Ymd_His');
        copy($srcDb, $tmpDb);
        $zip->addFile($tmpDb, 'badminton.db');
        // 加入 upload 目录
        $uploadDir = __DIR__ . '/../upload';
        $uploadAdded = 0;
        if (is_dir($uploadDir)) {
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iter as $f) {
                if (!$f->isFile()) continue;
                if ($f->getFilename() === '.htaccess') continue;  // 跳过 .htaccess（部署时各自配置）
                $relPath = 'upload/' . ltrim(substr($f->getPathname(), strlen($uploadDir)), '/\\');
                $zip->addFile($f->getPathname(), $relPath);
                $uploadAdded++;
            }
        }
        $zip->close();
        // 删除临时数据库副本
        @unlink($tmpDb);

        // 流式下载
        while (ob_get_level() > 0) ob_end_clean();
        $zipName = 'backup_full_' . date('Ymd_His') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-cache');
        readfile($tmpZip);
        @unlink($tmpZip);

        log_operation('完整备份', '管理员下载完整备份ZIP（含数据库与upload目录，共 ' . $uploadAdded . ' 个上传文件）');
        exit;
    }
}

// ============ 仅下载数据库文件 ============
if ($act === 'download') {
    csrf_check_get();
    $pdo = db();
    $pdo->exec("PRAGMA wal_checkpoint(FULL)");

    $srcFile = DB_FILE;
    if (!is_file($srcFile)) {
        echo msg_raw('数据库文件不存在', 'err');
        require __DIR__ . '/header.php';
        require __DIR__ . '/footer.php';
        exit;
    }
    $tmpFile = $srcFile . '.bak_' . date('Ymd_His');
    copy($srcFile, $tmpFile);

    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="badminton_' . date('Ymd_His') . '.db"');
    header('Content-Length: ' . filesize($tmpFile));
    header('Cache-Control: no-cache');
    readfile($tmpFile);
    @unlink($tmpFile);

    log_operation('数据库备份', '管理员下载SQLite备份 ' . basename($tmpFile));
    exit;
}

// ============ 备份可恢复性校验（只读：复制到临时目录打开，不碰生产库） ============
$verify = null;
$bakDir = __DIR__ . '/../db/backup';
$bakFiles = [];
if (is_dir($bakDir)) {
    foreach (glob($bakDir . '/*.db') ?: [] as $f) {
        $bakFiles[] = ['name' => basename($f), 'size' => filesize($f) ?: 0, 'time' => date('Y-m-d H:i:s', filemtime($f) ?: time())];
    }
    usort($bakFiles, function ($a, $b) { return strcmp($b['time'], $a['time']); });
}
if ($act === 'verify') {
    dbm_guard_require(true, site_url('admin/backup.php'));
    csrf_check_get();
    $pick = basename((string)($_GET['file'] ?? ''));
    $path = $bakDir . '/' . $pick;
    // 白名单：只允许校验 db/backup 下、扩展名为 .db 的真实文件（basename 已挡穿越）
    if ($pick === '' || !preg_match('/^[\w\-\.]+\.db$/', $pick) || !is_file($path)) {
        $verify = ['ok' => false, 'msg' => '备份文件不存在或文件名不合法', 'items' => [], 'size' => 0];
    } else {
        require_once __DIR__ . '/../lib/backup_verify.php';
        $verify = backup_verify(db(), $path);
        log_operation('备份校验', '校验文件=' . $pick . ' 结果=' . ($verify['ok'] ? '通过' : '异常'));
        // 校验通过就自动销掉 cron 留下的告警，避免首页一直挂着旧问题
        if (!empty($verify['ok'])) {
            db()->prepare("DELETE FROM web_setting WHERE skey='backup_alert'")->execute();
        }
    }
}

// ============ 备份页 ============
require __DIR__ . '/header.php';
$pdo = db();
$dbSize = is_file(DB_FILE) ? filesize(DB_FILE) : 0;
$walFile = DB_FILE . '-wal';
$walSize = is_file($walFile) ? filesize($walFile) : 0;

// 统计 upload 目录文件数与总大小
$uploadDir = __DIR__ . '/../upload';
$uploadCnt = 0;
$uploadBytes = 0;
if (is_dir($uploadDir)) {
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iter as $f) {
        if ($f->isFile()) {
            $uploadCnt++;
            $uploadBytes += $f->getSize();
        }
    }
}
$zipAvailable = class_exists('ZipArchive');
$msg = $_GET['msg'] ?? '';
?>
<div class="card">
    <h2>数据备份</h2>
    <?= msg_raw($msg, 'ok') ?>
    <table class="grid">
        <tr><th style="width:160px">数据库文件路径</th><td><?= xclean(DB_FILE) ?></td></tr>
        <tr><th>主库文件大小</th><td><?= number_format($dbSize / 1024, 2) ?> KB</td></tr>
        <tr><th>WAL日志大小</th><td><?= number_format($walSize / 1024, 2) ?> KB</td></tr>
        <tr><th>upload 目录文件数</th><td><?= $uploadCnt ?> 个文件，合计 <?= number_format($uploadBytes / 1024 / 1024, 2) ?> MB</td></tr>
        <tr><th>ZIP 扩展</th><td><?= $zipAvailable ? '<span class="badge green">已启用</span>' : '<span class="badge red">未启用</span>' ?></td></tr>
    </table>

    <div class="btnbar">
        <a href="<?= site_url('admin/backup.php?act=download&csrf_token=' . csrf_token()) ?>" class="btn">仅下载数据库</a>
        <?php if ($zipAvailable): ?>
            <a href="<?= site_url('admin/backup.php?act=download_full&csrf_token=' . csrf_token()) ?>" class="btn green">下载完整备份（含图片）</a>
            <span style="color:#999;font-size:12px;margin-left:8px">完整备份会打包数据库+upload目录全部图片为一个ZIP文件</span>
        <?php else: ?>
            <span style="color:#c62828;font-size:12px;margin-left:8px">服务器未启用 ZipArchive 扩展，无法打包图片，仅支持数据库下载</span>
        <?php endif; ?>
    </div>

    <div class="msg ok mt16">
        <strong>本页已纳入二次验证保护。</strong>
        能下载整个数据库 = 能拿到全部学员手机号、缴费记录和密码哈希，所以进入本页需要验证身份，
        点下载还会要求 5 分钟内重新验证过。
        <a href="<?= site_url('admin/db_admin.php?act=security') ?>">安全设置</a>
        &nbsp;|&nbsp;
        <a href="<?= site_url('admin/db_admin.php?act=history') ?>">操作记录与回滚</a>
    </div>

    <div class="msg info mt16">
        备份说明：
        1. 仅下载数据库：导出 badminton.db 单文件，包含全部业务数据；
        2. 下载完整备份（含图片）：打包 badminton.db + upload/ 目录全部图片文件为 ZIP；
        3. 下载前会自动执行 WAL checkpoint，确保所有数据写入主库；
        4. 建议每周至少备份一次，备份文件请保存到本地或云端安全位置；
        5. 下载记录会写入操作日志；如需恢复到历史时点，用「操作记录与回滚」更直接。
    </div>
</div>

<div class="card">
    <h2>备份可恢复性校验</h2>
    <div class="msg info">
        「备份成功」不等于「能恢复」。这里把备份文件复制到临时目录后真正打开：跑完整性检查、外键检查，
        并逐表比对行数。备份比主库多出来的行才可疑（说明数据被回滚过或混入了别的库），主库多出来的是备份之后的新数据，属正常。
        全程只读，不会改动生产库，也不会在 db/backup 里留下 WAL 垃圾文件。
    </div>

    <?php if ($verify): ?>
        <div class="msg <?= $verify['ok'] ? 'ok' : 'warn' ?>">
            <b><?= $verify['ok'] ? '校验通过' : '发现异常' ?></b>：<?= xclean((string)$verify['msg']) ?>
            　文件大小 <?= number_format(((int)$verify['size']) / 1024, 1) ?> KB
        </div>
        <?php if (!empty($verify['items'])): ?>
        <div class="table-wrap"><table class="grid">
            <tr><th>检查项 / 数据表</th><th>主库</th><th>备份</th><th>结论</th></tr>
            <?php foreach ($verify['items'] as $it): ?>
            <tr<?= $it['ok'] ? '' : ' style="background:#fff5f5"' ?>>
                <td><?= xclean((string)$it['name']) ?></td>
                <td><?= xclean((string)$it['main']) ?></td>
                <td><?= xclean((string)$it['bak']) ?></td>
                <td><?= $it['ok'] ? '<span class="badge green">正常</span>' : '<span class="badge red">需确认</span>' ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="table-wrap"><table class="grid">
        <tr><th>备份文件（db/backup）</th><th>大小</th><th>生成时间</th><th>操作</th></tr>
        <?php if (!$bakFiles): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">本目录还没有备份文件（系统自动备份会写到这里）</td></tr>
        <?php else: foreach (array_slice($bakFiles, 0, 20) as $f): ?>
            <tr>
                <td><?= xclean($f['name']) ?></td>
                <td><?= number_format($f['size'] / 1024, 1) ?> KB</td>
                <td><?= xclean($f['time']) ?></td>
                <td><a class="btn small" href="<?= site_url('admin/backup.php?act=verify&file=' . urlencode($f['name']) . '&csrf_token=' . csrf_token()) ?>">校验可恢复性</a></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
