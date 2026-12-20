<?php
/**
 * 学员材料归档（v13 新增）
 * ------------------------------------------------------------------
 * 为什么需要：体检表、保险单、免责声明、身份证明这些纸件以前只能塞抽屉，
 * 出事要调档时找不到；而且这些属于敏感资料，不能像宣传图一样随便放 upload/ 直链访问。
 *
 * 安全模型（与 web_config 附件一致，但不走 web_file.php）：
 *   ① 扩展名白名单，随机重命名；
 *   ② 落到 upload/students/ —— 该目录自带 .htaccess 的 Require all denied，
 *      任何扩展名（含图片）都无法直链访问，必须走下面的下载网关；
 *   ③ 下载只能走 admin/student_file_get.php，且要求管理员登录 + realpath 校验。
 * 软删除：记录保留（deleted_at 非空），文件当场物理删除 —— 敏感材料留在盘上没意义。
 */

const STU_FILE_EXT = ['pdf','jpg','jpeg','png','webp','doc','docx','xls','xlsx'];

function stu_file_dir(): string {
    return UPLOAD_DIR . 'students';
}

/**
 * 保存一个材料文件
 * @return array{ok:bool,msg:string,id?:int}
 */
function stu_file_save(PDO $pdo, int $studentId, array $file, string $title, string $category, string $by): array {
    if ($studentId <= 0) return ['ok' => false, 'msg' => '学员不存在'];
    $chk = $pdo->prepare("SELECT COUNT(*) FROM student WHERE id=?");
    $chk->execute([$studentId]);
    if ((int)$chk->fetchColumn() === 0) return ['ok' => false, 'msg' => '学员不存在'];

    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) return ['ok' => false, 'msg' => '上传失败，请重新选择文件'];
    $max = upload_attach_max();
    if ((int)$file['size'] <= 0 || (int)$file['size'] > $max) {
        return ['ok' => false, 'msg' => '文件大小超限（单个 ≤' . round($max / 1048576, 1) . 'MB）'];
    }
    $orig = trim((string)$file['name']);
    if ($orig === '' || mb_strlen($orig) > 120) $orig = 'material';
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, STU_FILE_EXT, true)) return ['ok' => false, 'msg' => '不支持该文件类型：.' . $ext];

    $dir = stu_file_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return ['ok' => false, 'msg' => '目录创建失败，请检查 upload 目录权限'];

    $rel = 'students/' . $studentId . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    if (!@move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $rel)) {
        return ['ok' => false, 'msg' => '文件保存失败，请检查目录权限'];
    }

    $title = trim($title) !== '' ? mb_substr(trim($title), 0, 60) : $orig;
    $category = in_array($category, ['体检表','保险单','免责声明','证件','其他'], true) ? $category : '其他';
    $mime = (string)($file['type'] ?? '');

    $pdo->prepare("INSERT INTO student_file(student_id,title,category,path,size,mime,note,created_by,created_at)
                   VALUES(?,?,?,?,?,?,'',?,?)")
        ->execute([$studentId, $title, $category, 'upload/' . $rel, (int)$file['size'], mb_substr($mime, 0, 80), $by, date('Y-m-d H:i:s')]);

    $id = (int)$pdo->lastInsertId();
    log_operation('学员材料上传', '学员ID=' . $studentId . ' 材料ID=' . $id . ' 名称=' . $title . ' 类型=' . $category
        . ' 大小=' . round((int)$file['size'] / 1024) . 'KB');
    return ['ok' => true, 'msg' => '已上传', 'id' => $id];
}

/** 某学员的材料列表 */
function stu_file_list(PDO $pdo, int $studentId): array {
    $st = $pdo->prepare("SELECT * FROM student_file WHERE student_id=? AND IFNULL(deleted_at,'')='' ORDER BY id DESC");
    $st->execute([$studentId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 取一条有效记录（用于下载鉴权） */
function stu_file_row(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM student_file WHERE id=? AND IFNULL(deleted_at,'')=''");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** 删除：记录软删 + 文件物理删除 */
function stu_file_del(PDO $pdo, int $id, string $by): array {
    $r = stu_file_row($pdo, $id);
    if (!$r) return [false, '记录不存在'];
    $pdo->prepare("UPDATE student_file SET deleted_at=?, deleted_by=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), $by, $id]);

    // 只允许删 upload/students/ 下的文件，realpath 校验防路径穿越
    $full = realpath(dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', (string)$r['path']), '/'));
    $base = realpath(stu_file_dir());
    if ($full !== false && $base !== false && strpos($full, $base) === 0 && is_file($full)) {
        @unlink($full);
    }
    log_operation('学员材料删除', '学员ID=' . (int)$r['student_id'] . ' 材料ID=' . $id . ' 名称=' . $r['title'] . ' 操作人=' . $by);
    return [true, '已删除'];
}

/** 文件大小格式化 */
function stu_file_size_text(int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024) return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
}