<?php
// 学员管理操作处理 - 开通/重置/状态切换/批量操作/CSV导出
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/month_close.php';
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
    $sql = "SELECT id,name,gender,birthday,level,phone,email,remain_lesson,status,guardian_name,guardian_relation,guardian_phone,created_at FROM student WHERE 1=1";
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
    echo "ID,姓名,性别,出生日期,年龄,是否未成年,手机号,级别,电子邮箱,监护人,与学员关系,监护人电话,剩余课时,状态,注册时间\n";
    foreach ($list as $r) {
        // 年龄与页面同源（lib/profile.php），不落库；出生日期为空时年龄也留空
        $age = age_from_birthday((string)$r['birthday']);
        echo $r['id'] . ',' . $r['name'] . ',' . gender_text($r['gender']) . ','
            . $r['birthday'] . ',' . ($age === null ? '' : $age) . ','
            . (student_is_minor($r) ? '未成年' : '成年') . ','
            . $r['phone'] . ',' . $r['level'] . ',' . $r['email'] . ','
            . $r['guardian_name'] . ',' . $r['guardian_relation'] . ',' . $r['guardian_phone'] . ','
            . $r['remain_lesson'] . ',' . ($r['status']==1?'启用':'禁用') . ',' . $r['created_at'] . "\n";
    }
    log_operation('学员导出', '导出 ' . count($list) . ' 条学员记录');
    exit;
}

// 表单一次性 nonce（防双标签页并发 / 刷新重放）：只校验 POST 表单，
// GET 快速操作（重置/状态/导出/归档监护人）不在此列（带 csrf_token 参数走 csrf_check）。
// 未知 act 不校验（scope 留空跳过），保持前向兼容。
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nonceScope = ($act === '' || $act === 'add') ? 'student:add'
        : ($act === 'edit' ? 'student:edit'
        : ($act === 'adjust_lesson' ? 'student:adjust'
        : ($act === 'batch' ? 'student:batch' : '')));
    if ($nonceScope !== '' && !form_nonce_check($nonceScope, (string)($_POST['form_nonce'] ?? ''))) {
        header('Location: ' . site_url('admin/student.php?msg=expired'));
        exit;
    }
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

// 监护人（法定代理人）字段的读取与校验 —— 与出生日期联动：
//   · 未成年（含生日未填，保守兜底）→ 三个字段可填可不填，但**只要填了就必须合法**（姓名 2~20 字、
//     关系在白名单内、电话为 11 位手机号），不允许把半截信息存进库；
//   · 成年 → 一律清空，避免「成年学员还挂着监护人」这种脏数据（合同发起时也就不用再判断）。
// 返回 [name, relation, phone]；不合法返回 null。
$readGuardianFields = function (string $birthday) {
    if (!student_is_minor(['birthday' => $birthday])) return ['', '', ''];
    $n = trim(v_post('guardian_name', '', false));
    $r = trim(v_post('guardian_relation', '', false));
    $p = trim(v_post('guardian_phone', '', false));
    if ($n === '' && $p === '') return ['', '', ''];      // 整块没填 = 暂不登记，允许先建档后补
    if (!v_all([v_len($n, 2, 20), v_in($r, guardian_relations()), v_phone($p)])) return null;
    return [$n, $r, $p];
};

// 电子邮箱：空或合法邮箱（空=不接收通知邮件）。整块没传也按空处理，老表单/脚本调用不受影响。
$readEmail = function () {
    $e = email_norm(v_post('email', '', false));
    return email_ok($e) ? $e : null;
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

// 成年自动切换：学员满 18 岁后，档案里的监护人信息不再有法律意义，
// 由管理员一键归档（清空 + 留日志）。这里强制校验"确实已成年"，
// 否则有人手滑点一下就把未成年学员的监护人抹了，合同签署会立刻缺信息。
if ($act === 'archive_guardian' && v_get_int('id') > 0) {
    csrf_check_get();
    $sid = v_get_int('id');
    $stmt = $pdo->prepare("SELECT id, name, birthday, guardian_name FROM student WHERE id=?");
    $stmt->execute([$sid]);
    $s = $stmt->fetch();
    if (!$s) {
        header('Location: ' . site_url('admin/student.php?msg=err'));
        exit;
    }
    if (student_is_minor($s)) {
        // 未成年（或生日未填）一律拒绝，转回档案页让人先补生日
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=minor'));
        exit;
    }
    $old = (string)$s['guardian_name'];
    $pdo->prepare("UPDATE student SET guardian_name='', guardian_relation='', guardian_phone='', updated_at=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), $sid]);
    log_operation('监护人信息归档', '学员=' . $s['name'] . ' ID=' . $sid . ' 已成年，原监护人=' . ($old !== '' ? $old : '（空）'));
    notice_to_student($sid, '监护人信息已归档', '您已成年，档案中的监护人信息已归档清理。此后签署合同由本人签字即可。');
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
    // safe: 值来自 v_post_ids() 的 int 数组，这里再显式 intval 固化类型，杜绝注入
    $v = (int)$v;
    $in = implode(',', array_map('intval', $ids));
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

    // 月结锁定（v14）：当月已结账，不允许再调整课时
    if (mc_is_locked($pdo, date('Y-m'))) {
        header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=locked'));
        exit;
    }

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
    $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at) VALUES(?,NULL,0,?,'管理员调整',?,?,?)")
        ->execute([$sid, $change, $remark, $admin['username'], date('Y-m-d H:i:s')]);

    log_operation('课时调整', "学员={$stu['name']} ID={$sid} 变动=" . ($change > 0 ? '+' : '') . "{$change} 原因={$remark}");
    notice_to_student($sid, '课时已调整',
        '管理员已为您调整课时 ' . ($change > 0 ? '+' : '') . $change . ' 课时（' . $remark . '），可在「中心首页」查看剩余课时。', true);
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
    $email = $readEmail();
    if ($email === null) {   // 单独给「邮箱格式」的提示，别混进笼统的 err
        header('Location: ' . site_url('admin/student.php?act=add&msg=emailbad'));
        exit;
    }

    if (!v_all([v_name($name), v_phone($phone), v_pwd($password, 6, 20), $pf !== null, $email !== null])) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=err'));
        exit;
    }
    [$gender, $birthday, $level] = $pf;
    $gf = $readGuardianFields($birthday);
    if ($gf === null) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=guardian'));
        exit;
    }
    [$gName, $gRel, $gTel] = $gf;

    // 校验手机号唯一
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM student WHERE phone=?");
    $cnt->execute([$phone]);
    if ((int)$cnt->fetchColumn() > 0) {
        header('Location: ' . site_url('admin/student.php?act=add&msg=dup'));
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    // 健康告知（v13）：开通时即可登记，勾选确认才写确认时间
    $hNote  = trim(v_post('health_note', '', false));
    if (mb_strlen($hNote) > 500) $hNote = mb_substr($hNote, 0, 500);
    $hBy    = trim(v_post('health_ack_by', '', false));
    if (mb_strlen($hBy) > 30) $hBy = mb_substr($hBy, 0, 30);
    $hAcked = v_post('health_ack', '', false) === '1';
    // 来源渠道（v14）：必须在枚举内，否则按「未登记」存空
    $source = trim(v_post('source', '', false));
    if (!in_array($source, stu_sources(), true)) $source = '';
    try {
        $pdo->prepare("INSERT INTO student(name,phone,email,password,remain_lesson,status,gender,birthday,level,guardian_name,guardian_relation,guardian_phone,created_at,updated_at,health_note,health_ack_at,health_ack_by,source) VALUES(?,?,?,?,0,1,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$name, $phone, $email, $hash, $gender, $birthday, $level, $gName, $gRel, $gTel, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
                       $hNote, $hAcked ? date('Y-m-d H:i:s') : '', $hAcked ? $hBy : '', $source]);
        $newId = (int)$pdo->lastInsertId();
        log_operation('学员开通', '学员 ' . $name . ' ' . $phone . ' ID=' . $newId
            . ($email !== '' ? ' 邮箱=' . $email : ' 未留邮箱')
            . ($gName !== '' ? ' 监护人=' . $gName . '(' . $gRel . ')' . $gTel : ($birthday === '' ? ' 生日未填(按未成年)' : ' 成年学员')));
        $_welcomeName = site_config('site_name') ?: '阳光羽毛球培训中心';
        // 留了邮箱 → 站内通知 + 一封开户邮件（含初始密码，方便家长转存）
        notice_to_student($newId, '账号已开通', '欢迎您加入' . $_welcomeName . '，初始密码：' . $password . '，请尽快登录后修改。', true);

        // 从「体验课成交」进来的：回写预约记录，并直接把人带到「发起合同」，不用再点三次菜单
        $trialId = v_post_int('trial_id');
        if ($trialId > 0) {
            $st = $pdo->prepare("SELECT id, convert_at, visit_at FROM trial_book WHERE id=?");
            $st->execute([$trialId]);
            $tb = $st->fetch(PDO::FETCH_ASSOC);
            if ($tb) {
                $pdo->prepare("UPDATE trial_book SET student_id=?, convert_at=CASE WHEN convert_at='' THEN ? ELSE convert_at END,
                                      visit_at=CASE WHEN visit_at='' THEN ? ELSE visit_at END WHERE id=?")
                    ->execute([$newId, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $trialId]);
                log_operation('体验课成交', '预约ID=' . $trialId . ' 新建学员ID=' . $newId . ' 姓名=' . $name);
                header('Location: ' . site_url('admin/contract_edit.php?student_id=' . $newId . '&msg=fromtrial'));
                exit;
            }
        }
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
    $email = $readEmail();
    if ($email === null) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=emailbad'));
        exit;
    }

    // 字段校验（规则见 lib/validator.php）
    if (!v_all([$sid > 0, v_name($name), v_phone($phone), $pf !== null, $email !== null])) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
        exit;
    }
    [$gender, $birthday, $level] = $pf;
    $gf = $readGuardianFields($birthday);
    if ($gf === null) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=guardian'));
        exit;
    }
    [$gName, $gRel, $gTel] = $gf;
    // 手机号唯一性校验（排除自己）
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM student WHERE phone=? AND id<>?");
    $cnt->execute([$phone, $sid]);
    if ((int)$cnt->fetchColumn() > 0) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
        exit;
    }

    // 健康告知（v13）：内容 maxlength 500；勾选确认才写确认时间，取消勾选清除时间但保留内容
    $hNote = trim(v_post('health_note', '', false));
    if (mb_strlen($hNote) > 500) $hNote = mb_substr($hNote, 0, 500);
    $hBy   = trim(v_post('health_ack_by', '', false));
    if (mb_strlen($hBy) > 30) $hBy = mb_substr($hBy, 0, 30);
    $hAcked = v_post('health_ack', '', false) === '1';
    $source = trim(v_post('source', '', false));
    if (!in_array($source, stu_sources(), true)) $source = '';

    try {
        // 注意：remain_lesson 不能在此修改，只能通过 lesson_log 流水联动
        $pdo->prepare("UPDATE student SET name=?, phone=?, email=?, status=?, gender=?, birthday=?, level=?, guardian_name=?, guardian_relation=?, guardian_phone=?, updated_at=?, source=? WHERE id=?")
            ->execute([$name, $phone, $email, $status, $gender, $birthday, $level, $gName, $gRel, $gTel, date('Y-m-d H:i:s'), $source, $sid]);

        // 健康告知单独一条 UPDATE：确认时间只在「勾选」且原来没有时才写，取消勾选则清空
        $cur = $pdo->prepare("SELECT health_note, health_ack_at, health_ack_by FROM student WHERE id=?");
        $cur->execute([$sid]);
        $oldH = $cur->fetch(PDO::FETCH_ASSOC) ?: ['health_note' => '', 'health_ack_at' => '', 'health_ack_by' => ''];
        $ackAt = $hAcked ? ((string)$oldH['health_ack_at'] !== '' ? (string)$oldH['health_ack_at'] : date('Y-m-d H:i:s')) : '';
        $pdo->prepare("UPDATE student SET health_note=?, health_ack_at=?, health_ack_by=? WHERE id=?")
            ->execute([$hNote, $ackAt, $hAcked ? $hBy : '', $sid]);
        if ((string)$oldH['health_note'] !== $hNote || (string)$oldH['health_ack_at'] !== $ackAt) {
            log_operation('学员健康告知修改', '学员ID=' . $sid . ' 内容=' . ($hNote === '' ? '（清空）' : mb_substr($hNote, 0, 60))
                . ' 监护人确认=' . ($ackAt !== '' ? ($hBy !== '' ? $hBy : '已勾选') : '未确认'), 'student:' . $sid);
        }

        log_operation('学员资料编辑', "学员ID={$sid} 姓名={$name} 手机={$phone} 邮箱=" . ($email === '' ? '未填' : $email) . ' 状态=' . ($status==1?'启用':'禁用')
            . ' 性别=' . gender_text($gender) . ' 出生日期=' . ($birthday === '' ? '未填' : $birthday)
            . ' 级别=' . ($level === '' ? '未填' : $level)
            . ' 监护人=' . ($gName === '' ? '无' : $gName . '(' . $gRel . ')' . $gTel)
            . ' 来源=' . ($source === '' ? '未登记' : $source));
        header('Location: ' . site_url('admin/student.php?act=view&id=' . $sid . '&msg=ok'));
    } catch (PDOException $e) {
        header('Location: ' . site_url('admin/student.php?act=edit&id=' . $sid . '&msg=err'));
    }
    exit;
}

header('Location: ' . site_url('admin/student.php'));
exit;
