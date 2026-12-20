<?php
// 批量排课模板 - 处理端：save(新增/编辑) / del / toggle / gen(按月份展开生成)
// 注意：本文件不引入 header.php，所有跳转都在输出之前完成（否则 header() 会失败）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/schedule_template_lib.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

$back = 'admin/schedule_template.php';

// ---------------- GET：切换状态 / 删除 ----------------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $act = v_get('act', '', false);
    $id  = v_get_int('id');
    if (!v_all([$id > 0, v_in($act, ['toggle', 'del'])])) {
        header('Location: ' . site_url($back . '?msg=err'));
        exit;
    }
    csrf_check_get();

    $st = $pdo->prepare("SELECT * FROM schedule_template WHERE id=?");
    $st->execute([$id]);
    $t = $st->fetch();
    if (!$t) { header('Location: ' . site_url($back . '?msg=err')); exit; }

    if ($act === 'toggle') {
        $new = (int)$t['status'] === 1 ? 0 : 1;
        $pdo->prepare("UPDATE schedule_template SET status=? WHERE id=?")->execute([$new, $id]);
        log_operation('排课模板状态切换', '模板ID=' . $id . '「' . $t['name'] . '」→ ' . ($new === 1 ? '启用' : '停用'));
        header('Location: ' . site_url($back . '?msg=togok'));
        exit;
    }

    // 删除模板：已生成的排课记录保留（template_id 只是来源标记，不级联删除业务数据）
    $pdo->prepare("DELETE FROM schedule_template WHERE id=?")->execute([$id]);
    log_operation('排课模板删除', '模板ID=' . $id . '「' . $t['name'] . '」（已生成的排课记录保留）');
    header('Location: ' . site_url($back . '?msg=delok'));
    exit;
}

// ---------------- POST ----------------
csrf_check();
$act = v_post('act', 'save', false);

// ================= 保存模板 =================
if ($act === 'save') {
    $id       = v_post_int('id');
    $name     = v_post('name');
    $startHm  = v_post('start_hm');
    $endHm    = v_post('end_hm');
    $remark   = v_post('remark');
    $courtId  = v_post_int('court_id');
    $courseId = v_post_int('course_id');
    $status   = v_post_int('status', 1) === 0 ? 0 : 1;

    $wdIn = (array)($_POST['weekdays'] ?? []);
    $wd   = stpl_wd_list(implode(',', array_map('strval', $wdIn)));

    $stuIds   = v_post_ids('student_id');
    $coachIds = v_post_ids('coach_id');
    $classId  = v_post_int('class_id');
    if ($classId > 0) {
        $ck = $pdo->prepare("SELECT COUNT(*) FROM class_group WHERE id=? AND deleted_at='' AND status=1");
        $ck->execute([$classId]);
        if ((int)$ck->fetchColumn() < 1) $classId = 0;
    }

    // 逐条给出具体原因（顺序与原来的 if/elseif 链一致），提示语一字未改
    $fail = v_first([
        '模板名称必填且不超过 50 字'   => fn() => $name !== '' && v_len($name, 0, 50),
        '请至少选择一个上课星期'       => fn() => (bool)$wd,
        '上课/下课时刻格式应为 HH:MM' => fn() => v_hm($startHm) && v_hm($endHm),
        '下课时刻必须晚于上课时刻'     => fn() => $endHm > $startHm,
        '请至少选择一名学员与一名教练' => fn() => $stuIds && $coachIds,
        '请选择场地与课程'             => fn() => $courtId > 0 && $courseId > 0,
        '备注不超过 200 字'            => fn() => v_len($remark, 0, 200),
    ]) ?? '';

    if ($fail === '') {
        // 对象存在性校验（模板不涉及在职状态限制：停用后模板仍需能编辑）
        $chk = function (string $table, int $bid) use ($pdo) {
            $q = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE id=?");
            $q->execute([$bid]);
            return (int)$q->fetchColumn() > 0;
        };
        foreach ($stuIds as $sid) {
            if (!$chk('student', $sid)) { $fail = '所选学员不存在'; break; }
        }
        if ($fail === '') {
            foreach ($coachIds as $cid) {
                if (!$chk('coach', $cid)) { $fail = '所选教练不存在'; break; }
            }
        }
        if ($fail === '') {
            foreach (['court' => $courtId, 'course' => $courseId] as $tb => $tid) {
                if (!$chk($tb, $tid)) { $fail = '所选场地或课程不存在'; break; }
            }
        }
    }

    if ($fail !== '') {
        log_operation('排课模板保存失败', $fail);
        header('Location: ' . site_url($back . '?msg=err'));
        exit;
    }

    $wdCsv    = implode(',', $wd);
    $coachCsv = implode(',', $coachIds);
    $stuCsv   = implode(',', $stuIds);
    $now      = date('Y-m-d H:i:s');

    if ($id > 0) {
        $exist = $pdo->prepare("SELECT COUNT(*) FROM schedule_template WHERE id=?");
        $exist->execute([$id]);
        if ((int)$exist->fetchColumn() === 0) { header('Location: ' . site_url($back . '?msg=err')); exit; }
        $pdo->prepare("UPDATE schedule_template SET name=?, weekdays=?, start_hm=?, end_hm=?, coach_id=?, coach_ids=?, student_id=?, student_ids=?, class_id=?, court_id=?, course_id=?, remark=?, status=? WHERE id=?")
            ->execute([$name, $wdCsv, $startHm, $endHm, $coachIds[0], $coachCsv, $stuIds[0], $stuCsv, $classId, $courtId, $courseId, $remark, $status, $id]);
        log_operation('排课模板修改', '模板ID=' . $id . '「' . $name . '」' . stpl_wd_text($wdCsv) . ' ' . $startHm . '-' . $endHm);
    } else {
        $pdo->prepare("INSERT INTO schedule_template(name,weekdays,start_hm,end_hm,coach_id,coach_ids,student_id,student_ids,class_id,court_id,course_id,remark,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$name, $wdCsv, $startHm, $endHm, $coachIds[0], $coachCsv, $stuIds[0], $stuCsv, $classId, $courtId, $courseId, $remark, $status, $now]);
        $id = (int)$pdo->lastInsertId();
        log_operation('排课模板新增', '模板ID=' . $id . '「' . $name . '」' . stpl_wd_text($wdCsv) . ' ' . $startHm . '-' . $endHm . ' 学员' . count($stuIds) . '名 教练' . count($coachIds) . '名');
    }
    header('Location: ' . site_url($back . '?msg=saved'));
    exit;
}

// ================= 按月份展开生成 =================
if ($act === 'gen') {
    $tplId    = v_post_int('tpl_id');
    $month    = v_post('month');
    $skipPast = v_post_is('skip_past');

    if (!stpl_month_ok($month)) {
        header('Location: ' . site_url($back . '?msg=err'));
        exit;
    }

    if ($tplId > 0) {
        $st = $pdo->prepare("SELECT * FROM schedule_template WHERE id=?");
        $st->execute([$tplId]);
        $one = $st->fetch();
        $tpls = $one ? [$one] : [];
    } else {
        $tpls = $pdo->query("SELECT * FROM schedule_template WHERE status=1 ORDER BY id ASC")->fetchAll();
    }
    if (!$tpls) {
        header('Location: ' . site_url($back . '?msg=err'));
        exit;
    }

    $sumCreated = 0; $sumSkipped = 0; $sumPast = 0; $sumTotal = 0; $failLines = []; $logLines = [];
    foreach ($tpls as $t) {
        $r = stpl_generate($pdo, $t, $month, $skipPast);
        $sumCreated += $r['created'];
        $sumSkipped += $r['skipped'];
        $sumPast    += $r['past'];
        $sumTotal   += $r['total'];
        $logLines[] = stpl_result_text((string)$t['name'], $month, $r);
        foreach ($r['failed'] as $f) {
            $failLines[] = (string)$t['name'] . ' ' . $f['date'] . '：' . $f['reason'];
        }
    }

    log_operation('排课模板批量生成', implode('；', $logLines) . ($failLines ? ' 跳过明细：' . implode('；', array_slice($failLines, 0, 20)) : ''));

    // 有生成就通知相关学员（按模板去重，避免同一学员被重复通知）
    if ($sumCreated > 0) {
        $notified = [];
        foreach ($tpls as $t) {
            foreach (sched_id_list($t, 'student_ids', 'student_id') as $sid) {
                if (isset($notified[$sid])) continue;
                $notified[$sid] = 1;
                notice_to_student($sid, '排课已批量生成', '管理员已按固定班次为您生成 ' . $month . ' 的排课，请在「我的课表」查看。', true);
            }
        }
    }

    $msg = 'gennone';
    if ($sumCreated > 0)  $msg = $failLines ? 'genpart' : 'genok';
    // 条目之间必须用 STPL_SEP（不能复用「；」）：单条明细内部已经用「；」连接了教练与场地冲突
    $cd = $failLines ? ('&cd=' . urlencode(implode(STPL_SEP, array_slice($failLines, 0, 40)))) : '';
    header('Location: ' . site_url($back . '?msg=' . $msg . '&gen_month=' . urlencode($month) . $cd));
    exit;
}

header('Location: ' . site_url($back . '?msg=err'));
exit;
