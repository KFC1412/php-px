<?php
// 学员管理操作处理 - 开通/重置/状态切换/批量操作/CSV导出
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$admin = current_admin();
$act = v_get('act', '', false);

// 导出CSV
if ($act === 'export') {
    $nameFilter = v_get('name');
    $phoneFilter = v_get('phone');
    $statusFilter = v_get('status', '', false);
    $lowFilter = v_get('low', '', false);
    $sql = "SELECT id,name,gender,birthday,level,phone,remain_lesson,status,created_at FROM student WHERE 1=1";
    $params = [];
    if ($nameFilter !== '') { $sql .= " AND name LIKE ?"; $params[] = '%' . $nameFilter . '%'; }
    if ($phoneFilter !== '') { $sql .= " AND phone LIKE ?"; $params[] = '%' . $phoneFilter . '%'; }
    if ($statusFilter === '1' || $statusFilter === '0') { $sql .= " AND status=?"; $params[] = (int)$statusFilter; }
    if ($lowFilter === '1') { $sql .= " AND remain_lesson<=5"; }
    $sql .= " ORDER BY id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $list = $stmt->fetchAll();

    // 清空缓冲，避免输出损坏CSV
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="students_' . date('Ymd') . '.csv"');
    // UTF-8 BOM 让Excel正确识别中文
    echo "\xEF\xBB\xBF";
    echo "ID,姓名,性别,出生日期,年龄,手机号,级别,剩余课时,状态,注册时间\n";
    foreach ($list as $r) {
        // 年龄与页面同源（lib/profile.php），不落库；出生日期为空时年龄也留空
        $age = age_from_birthday((string)$r['birthday']);
        echo $r['id'] . ',' . $r['name'] . ',' . gender_text($r['gender']) . ','
            . $r['birthday'] . ',' . ($age === null ? '' : $age) . ','
            . $r['phone'] . ',' . $r['level'] . ','
            . $r['remain_lesson'] . ',' . ($r['status']==1?'启用':'禁用') . ',' . $r['created_at'] . "\n";
    }
    log_operation('学员导出', '导出 ' . count($list) . ' 条学员记录');
    exit;
}

// 档案字段（性别/出生日期/级别）的读取与校验 —— 开通与编辑两处共用，避免两套规则
// ⚠️ 取值规则：**整块缺失按「未设置/留空」处理**（老表单、脚本调用不带这几个控件也得能用），
//    但**只要传了就必须合法**，非法值直接拒绝 —— 不静默改成未设置，否则用户以为填上了。
// 返回 [gender, birthday, level]；不合法返回 null。
$readProfileFields = function () {
    $gRaw = v_post('gender', '', false);
    $bRaw = trim(v_post('birthday', '', false));
    $lRaw = trim(v_post('level', '', false));
    if ($gRaw !== '' && !v_in($gRaw, ['0', '1', '2'])) return null;
    if (!profile_birthday_ok($bRaw)) return null;                 // 空串合法；未来日期/2月30日这类拒绝
    if (mb_strlen($lRaw, 'UTF-8') > LEVEL_MAX_LEN) return null;   // 自由文本但有长度上限
    return [$gRaw === '' ? GENDER_UNKNOWN : (int)$gRaw, $bRaw, $lRaw];
};

// 重置密码（GET快速操作）
if ($act === 'reset' && v_get_int('id') > 0) {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $sid = v_get_int('id');
    $newHash = password_hash('123456', PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE student SET password=?, updated_at=? WHERE id=?")->execute([$newHash, date('Y-m-d H:i:s'), $sid]);
    log_operation('学员密码重置', '学员ID=' . $sid . ' 密码已重置为123456');
    // 通知学员
    notice_to_student($sid, '密码已重置', '您的密码已被管理员重置为 123456，请尽快登录后修改。');
    header('Location: ' . site_url('admin/student.php?msg=resetok'));
    exit;
}

// 单个状态切换（GET）
if ($act === 'status' && v_get_int('id') > 0) {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $sid = v_get_int('id');
    $v = v_get_int('v', 1);
    if (!v_in($v, [0, 1])) $v = 1;
    $pdo->prepare("UPDATE student SET status=? WHERE id=?")->execute([$v, $sid]);
    log_operation('学员状态切换', '学员ID=' . $sid . ' 状态=' . ($v==1?'启用':'禁用'));
    header('Location: ' . site_url('admin/student.php?msg=ok'));
    exit;
}

// 批量操作（POST）
if ($act === 'batch') {
    csrf_check();
    $ids = v_post_ids('ids');                 // 已去重、过滤掉非正整数
    $op = v_post('op', '', false);
    if (!$ids || !v_in($op, ['enable', 'disable'])) {
        header('Location: ' . site_url('admin/student.php?msg=err'));
        exit;
    }
    $v = $op === 'enable' ? 1 : 0;
    $in = implode(',', $ids);
    $pdo->exec("UPDATE student SET status={$v} WHERE id IN ({$in})");
    log_operation('学员批量操作', $op . ' 学员ID列表：' . $in);
    header('Location: ' . site_url('admin/student.php?msg=ok'));
    exit;
}

// 课时调整（POST）—— 管理员手工补录/修正课时的唯一入口，必须走 lesson_log 流水
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'adjust_lesson') {
    csrf_check();
    $sid = v_post_int('id');
    $change = v_post_int('change_num');
    $remark = v_post('remark');

    if (!v_all([$sid > 0, $change !== 0, v_len($remark, 2, 100)])) {
        header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=err'));
        exit;
    }

    $stmt = $pdo->prepare("SELECT name, remain_lesson FROM student WHERE id=?");
    $stmt->execute([$sid]);
    $stu = $stmt->fetch();
    if (!$stu) {
        header('Location: ' . site_url('admin/student.php?msg=err'));
        exit;
    }
    // 扣减后剩余课时不能为负
    if ($change < 0 && (int)$stu['remain_lesson'] + $change < 0) {
        header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=low'));
        exit;
    }

    // 写课时流水：触发器会自动同步 student.remain_lesson
    $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,change_num,type,remark,created_by,created_at) VALUES(?,NULL,?,'管理员调整',?,?,?)")
        ->execute([$sid, $change, $remark, $admin['username'], date('Y-m-d H:i:s')]);

    log_operation('课时调整', "学员={$stu['name']} ID={$sid} 变动=" . ($change > 0 ? '+' : '') . "{$change} 原因={$remark}");
    notice_to_student($sid, '课时已调整',
        '管理员已为您调整课时 ' . ($change > 0 ? '+' : '') . $change . ' 课时（' . $remark . '），可在「中心首页」查看剩余课时。');
    header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=adjustok'));
    exit;
}

// 开通学员账号（POST）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($act === '' || $act === 'add')) {
    csrf_check();
    $name = v_post('name');
    $phone = v_post('phone');
    $password = v_post('password', '', false);
    $pf = $readProfileFields();

    if (!v_all([v_name($name), v_phone($phone), v_pwd($password, 6, 20), $pf !== null])) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=err'));
        exit;
    }
    [$gender, $birthday, $level] = $pf;

    // 校验手机号唯一
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM student WHERE phone=?");
    $cnt->execute([$phone]);
    if ((int)$cnt->fetchColumn() > 0) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=dup'));
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    try {
        $pdo->prepare("INSERT INTO student(name,phone,password,remain_lesson,status,gender,birthday,level,created_at,updated_at) VALUES(?,?,?,0,1,?,?,?,?,?)")
            ->execute([$name, $phone, $hash, $gender, $birthday, $level, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $newId = (int)$pdo->lastInsertId();
        log_operation('学员开通', '学员 ' . $name . ' ' . $phone . ' ID=' . $newId);
        $_welcomeName = site_config('site_name') ?: '阳光羽毛球培训中心';
        notice_to_student($newId, '账号已开通', '欢迎您加入' . $_welcomeName . '，初始密码：' . $password . '，请尽快登录后修改。');
        header('Location: ' . site_url('admin/student.php?msg=ok'));
    } catch (PDOException $e) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=err'));
    }
    exit;
}

// 编辑学员基本信息（POST）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'edit') {
    csrf_check();
    $sid = v_post_int('id');
    $name = v_post('name');
    $phone = v_post('phone');
    $status = v_post_int('status', 1);
    if (!v_in($status, [0, 1])) $status = 1;
    $pf = $readProfileFields();

    // 字段校验（规则见 lib/validator.php）
    if (!v_all([$sid > 0, v_name($name), v_phone($phone), $pf !== null])) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
        exit;
    }
    [$gender, $birthday, $level] = $pf;
    // 手机号唯一性校验（排除自己）
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM student WHERE phone=? AND id<>?");
    $cnt->execute([$phone, $sid]);
    if ((int)$cnt->fetchColumn() > 0) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
        exit;
    }

    try {
        // 注意：remain_lesson 不能在此修改，只能通过 lesson_log 流水联动
        $pdo->prepare("UPDATE student SET name=?, phone=?, status=?, gender=?, birthday=?, level=?, updated_at=? WHERE id=?")
            ->execute([$name, $phone, $status, $gender, $birthday, $level, date('Y-m-d H:i:s'), $sid]);
        log_operation('学员资料编辑', "学员ID={$sid} 姓名={$name} 手机={$phone} 状态=" . ($status==1?'启用':'禁用')
            . ' 性别=' . gender_text($gender) . ' 出生日期=' . ($birthday === '' ? '未填' : $birthday)
            . ' 级别=' . ($level === '' ? '未填' : $level));
        header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=ok'));
    } catch (PDOException $e) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
    }
    exit;
}

header('Location: ' . site_url('admin/student.php'));
exit;
