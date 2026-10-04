<?php
// 网站内容配置操作处理 - 新增/编辑/删除 + 图片/附件上传
// ------------------------------------------------------------------
// 附件安全模型：
//   1) 扩展名白名单（不含任何可执行扩展），随机重命名存储；
//   2) 存 upload/files/ —— upload/.htaccess 只放行图片扩展名，附件**无法被直链访问**；
//   3) 下载只能走根目录 web_file.php，按父内容的 visible 鉴权（student 公告要先登录）。
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

// 附件扩展名白名单（⛔ 刻意不含 php/html/svg 等可执行/可脚本类型）
const WEBCFG_ATTACH_EXT = ['pdf','doc','docx','xls','xlsx','ppt','pptx','txt','zip','rar','jpg','jpeg','png','gif','webp'];
const WEBCFG_ATTACH_MAX = 2097152;   // 2MB（受 php.ini upload_max_filesize 约束，超限 PHP 侧也会报 UPLOAD_ERR_INI_SIZE）

// 保存一个附件：校验 → 随机重命名 → 存 upload/files/，返回 web_file 行字段
function webcfg_save_attach(array $f): array {
    if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('上传失败');
    if ($f['size'] <= 0 || $f['size'] > WEBCFG_ATTACH_MAX) throw new RuntimeException('附件大小超限（单个 ≤2MB）');
    $orig = trim((string)$f['name']);
    if ($orig === '' || strlen($orig) > 200) $orig = 'attachment';
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, WEBCFG_ATTACH_EXT, true)) throw new RuntimeException('附件类型不支持：.' . $ext);
    $dir = UPLOAD_DIR . 'files';
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) throw new RuntimeException('附件目录创建失败');
    $rel = 'files/' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!@move_uploaded_file($f['tmp_name'], UPLOAD_DIR . $rel)) throw new RuntimeException('附件保存失败');
    return ['name' => $orig, 'path' => 'upload/' . $rel, 'size' => (int)$f['size']];
}

// 删除一个附件（文件 + 行）。⚠️ realpath 必须仍在 UPLOAD_DIR 内，防路径穿越。
function webcfg_unlink_path(string $relPath): void {
    $base = realpath(UPLOAD_DIR);
    $full = realpath(dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $relPath), '/'));
    if ($base !== false && $full !== false && strpos($full, $base) === 0 && is_file($full)) {
        @unlink($full);
    }
}

// ---------- 异步插图上传（介绍/公告正文编辑器用，fetch + JSON） ----------
if (v_get('act', '', false) === 'uploadimg') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => 0, 'msg' => '方法不允许'], 405);
    csrf_check();
    try {
        $rel = save_image('file');   // 复用 config.php 的压缩存储（≤20KB、随机名 .jpg）
        json_out(['ok' => 1, 'url' => site_url($rel)]);
    } catch (RuntimeException $e) {
        json_out(['ok' => 0, 'msg' => $e->getMessage()]);
    }
}

// ---------- 删除单个附件 ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && v_get('act', '', false) === 'delfile') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $fid = v_get_int('fid');
    $back = v_get_int('id');
    if ($fid > 0) {
        $st = $pdo->prepare("SELECT * FROM web_file WHERE id=?");
        $st->execute([$fid]);
        $fr = $st->fetch();
        if ($fr) {
            webcfg_unlink_path((string)$fr['path']);
            $pdo->prepare("DELETE FROM web_file WHERE id=?")->execute([$fid]);
            log_operation('网站附件删除', '内容ID=' . (int)$fr['content_id'] . ' 附件ID=' . $fid . ' ' . (string)$fr['name']);
        }
    }
    header('Location: ' . site_url('admin/web_config.php?act=edit&id=' . $back . '&msg=delfileok'));
    exit;
}

// ---------- 删除内容（连同附件文件） ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && v_get('act', '', false) === 'del') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $id = v_get_int('id');
    if ($id > 0) {
        $st = $pdo->prepare("SELECT path FROM web_file WHERE content_id=?");
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) webcfg_unlink_path((string)$p);
        $pdo->prepare("DELETE FROM web_file WHERE content_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM web_content WHERE id=?")->execute([$id]);
        log_operation('网站内容删除', '内容ID=' . $id);
        header('Location: ' . site_url('admin/web_config.php?msg=delok'));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/web_config.php'));
    exit;
}
csrf_check();

$id = v_post_int('id');
$type = v_post('type', 'notice', false);
$title = v_post('title');
$content = v_post('content', '', false);          // HTML 正文：保留原样（首尾空白也属于排版意图）
$sort = v_post_int('sort', 1);
$isTop = v_post_is('is_top') ? 1 : 0;
$visible = v_post('visible', 'all', false);
$expireAt = v_post('expire_at');
$status = v_post_int('status', 1);
$linkUrl = trim(v_post('link_url', '', false));
$delImg = v_post_is('delimg') ? true : false;

// 编辑态先取旧行（图片沿用/替换/删除都要用到）
$old = null;
if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM web_content WHERE id=?");
    $st->execute([$id]);
    $old = $st->fetch();
}
if (!$old) $id = 0;   // 编辑不存在的行 → 按新增处理

// 图片：有新上传就压缩入库；勾了「移除」就清空；否则沿用旧值
$image = $old ? (string)$old['image'] : '';
try {
    if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $newImg = save_image('image');   // 复用 config.php 的压缩存储（≤20KB、随机名 .jpg）
        if ($old && (string)$old['image'] !== '' && (string)$old['image'] !== $newImg) {
            webcfg_unlink_path((string)$old['image']);       // 换新图后清掉旧图，别堆孤儿
        }
        $image = $newImg;
    } elseif ($delImg && $image !== '') {
        webcfg_unlink_path($image);
        $image = '';
    }
} catch (RuntimeException $e) {
    header('Location: ' . site_url('admin/web_config.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&type=' . $type . '&msg=imgerr'));
    exit;
}

// 校验（⚠️ banner 的正文可以留空——有图片即可；介绍/公告正文必填且允许 HTML，上限放大到 20000）
$contentOk = ($type === 'banner')
    ? mb_strlen($content) <= 20000
    : v_len($content, 2, 20000);
$linkOk = ($linkUrl === '' || strlen($linkUrl) <= 300)
    && ($linkUrl === '' || (preg_match('#^(https?://|/)#i', $linkUrl)
    && !preg_match('#["\'<>\s]#', $linkUrl)));   // 禁引号/尖括号/空白：链接会进弹窗 href，防拆属性
if (!v_all([
    v_in($type, ['banner', 'intro', 'notice']),
    $type === 'banner' ? v_len($title, 0, 100) : v_len($title, 2, 100),
    $contentOk,
    $linkOk,
    v_between($sort, 0, 999),
    v_in($visible, ['all', 'student']), v_in($status, [0, 1]),
])) {
    header('Location: ' . site_url('admin/web_config.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&type=' . $type . '&msg=err'));
    exit;
}
if ($expireAt !== '') $expireAt = date('Y-m-d H:i:s', strtotime($expireAt));
else $expireAt = '';

// 附件：先全部校验/落盘，任何一个不合法就整体失败（可预期，比"存了一半"好排查）
$newFiles = [];
if ($type === 'notice' && isset($_FILES['attachs']) && is_array($_FILES['attachs']['name'])) {
    $n = count($_FILES['attachs']['name']);
    for ($i = 0; $i < $n; $i++) {
        $one = [
            'name'     => $_FILES['attachs']['name'][$i],
            'type'     => $_FILES['attachs']['type'][$i] ?? '',
            'tmp_name' => $_FILES['attachs']['tmp_name'][$i] ?? '',
            'error'    => $_FILES['attachs']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $_FILES['attachs']['size'][$i] ?? 0,
        ];
        if ($one['error'] === UPLOAD_ERR_NO_FILE) continue;   // 没选文件的槽位跳过
        try {
            $newFiles[] = webcfg_save_attach($one);
        } catch (RuntimeException $e) {
            foreach ($newFiles as $nf) webcfg_unlink_path($nf['path']);   // 回滚已落盘的
            header('Location: ' . site_url('admin/web_config.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&type=notice&msg=fileerr'));
            exit;
        }
    }
}

try {
    if ($id > 0) {
        $pdo->prepare("UPDATE web_content SET type=?, title=?, content=?, image=?, link_url=?, sort=?, is_top=?, visible=?, expire_at=?, status=? WHERE id=?")
            ->execute([$type, $title, $content, $image, $linkUrl, $sort, $isTop, $visible, $expireAt, $status, $id]);
        $cid = $id;
        log_operation('网站内容编辑', '内容ID=' . $cid . ' ' . $type . ' ' . $title
            . ($image !== '' ? ' 图片=有' : '') . ($newFiles ? ' 附件' . count($newFiles) . '个' : ''));
    } else {
        $pdo->prepare("INSERT INTO web_content(type,title,content,image,link_url,sort,is_top,visible,expire_at,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$type, $title, $content, $image, $linkUrl, $sort, $isTop, $visible, $expireAt, $status, date('Y-m-d H:i:s')]);
        $cid = (int)$pdo->lastInsertId();
        log_operation('网站内容新增', '内容ID=' . $cid . ' ' . $type . ' ' . $title
            . ($image !== '' ? ' 图片=有' : '') . ($newFiles ? ' 附件' . count($newFiles) . '个' : ''));
    }
    foreach ($newFiles as $nf) {
        $pdo->prepare("INSERT INTO web_file(content_id,name,path,size,created_at) VALUES(?,?,?,?,?)")
            ->execute([$cid, $nf['name'], $nf['path'], $nf['size'], date('Y-m-d H:i:s')]);
    }
    header('Location: ' . site_url('admin/web_config.php?msg=ok'));
} catch (PDOException $e) {
    foreach ($newFiles as $nf) webcfg_unlink_path($nf['path']);
    header('Location: ' . site_url('admin/web_config.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&type=' . $type . '&msg=err'));
}
exit;
