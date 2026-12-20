<?php
// 合同操作处理：发起签约（POST）/ 确认生效 / 作废（GET + csrf）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();
$admin = current_admin();
$operator = (string)($admin['realname'] ?: $admin['username']);

$act = v_get('act', '');

// ---------- 确认生效：已签署待确认 → 已生效 ----------
if ($act === 'confirm') {
    csrf_check_get();
    $id = v_get_int('id');
    $stmt = $pdo->prepare("SELECT c.*, s.name AS stu_name FROM contract c LEFT JOIN student s ON s.id=c.student_id WHERE c.id=?");
    $stmt->execute([$id]);
    $c = $stmt->fetch();
    if (!$c || (int)$c['status'] !== 1) {
        header('Location: ' . site_url('admin/contract.php?msg=err'));
        exit;
    }
    // 合同是双方行为：乙方签了、甲方经办人没签字，就不能生效。
    // 先让管理员去详情页签经办人签名（那里有手写区并会存证），不要在这里直接放行。
    if (!contract_agency_signed($c)) {
        header('Location: ' . site_url('admin/contract_view.php?id=' . $id . '&msg=needagency'));
        exit;
    }
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE contract SET status=2, confirm_by=?, confirm_time=?, updated_at=? WHERE id=? AND status=1")
        ->execute([$operator, $now, $now, $id]);
    // 生效时再生成一次快照：此时双方签名（乙方笔迹 + 甲方经办人笔迹）都已落库，归档才完整
    $c['confirm_by']   = $operator;
    $c['confirm_time'] = $now;
    $snap = contract_snapshot_save($c, ['by' => '确认生效 ' . $operator]);
    if ($snap !== '') {
        $pdo->prepare("UPDATE contract SET sign_snapshot=? WHERE id=?")->execute([$snap, $id]);
    }
    notice_to_student((int)$c['student_id'], '培训合同已生效',
        '您签署的《' . $c['title'] . '》（编号 ' . $c['no'] . '）已由机构确认盖章，合同正式生效。可在「我的合同」中查看。', true);
    log_operation('合同确认生效', '合同ID=' . $id . ' 编号=' . $c['no'] . ' 甲方经办人=' . $c['agency_sign_name']);
    header('Location: ' . site_url('admin/contract.php?msg=confirmok'));
    exit;
}

// ---------- 一键续签：复制一份新合同（待签），周期顺延 ----------
// 为什么是"复制"而不是"延期原合同"：原合同是双方签过字、有指纹和存证的证据，
// 改它的日期等于篡改证据。续签必须生成新合同，老合同原样留档。
if ($act === 'renew') {
    csrf_check_get();
    $id = v_get_int('id');
    $stmt = $pdo->prepare("SELECT c.*, s.name AS stu_name FROM contract c LEFT JOIN student s ON s.id=c.student_id WHERE c.id=?");
    $stmt->execute([$id]);
    $c = $stmt->fetch();
    if (!$c) { header('Location: ' . site_url('admin/contract.php?msg=err')); exit; }
    // 只有已签署（1）或已生效（2）的合同才谈得上续签；待签的先把这份签掉
    if (!in_array((int)$c['status'], [1, 2], true)) {
        header('Location: ' . site_url('admin/contract_view.php?id=' . $id . '&msg=renewstate'));
        exit;
    }
    $stu = $pdo->prepare("SELECT * FROM student WHERE id=?");
    $stu->execute([(int)$c['student_id']]);
    $stuRow = $stu->fetch() ?: [];

    // 周期顺延：新合同从老合同结束日的次日开始，时长与老合同一致（按天差算）
    $oldStart = substr((string)$c['start_date'], 0, 10);
    $oldEnd   = substr((string)$c['end_date'], 0, 10);
    $days = 365;
    if ($oldStart !== '' && $oldEnd !== '' && strtotime($oldEnd) > strtotime($oldStart)) {
        $days = (int)round((strtotime($oldEnd) - strtotime($oldStart)) / 86400) + 1;
    }
    $newStart = $oldEnd !== '' ? date('Y-m-d', strtotime($oldEnd . ' +1 day')) : date('Y-m-d');
    $newEnd   = date('Y-m-d', strtotime($newStart . ' +' . ($days - 1) . ' days'));

    // 正文用**当前模板**重渲染：条款会升级（本项目模板已多次升版），续签不该套用旧条款
    $tplRow = $pdo->query("SELECT content FROM contract_template ORDER BY id DESC LIMIT 1")->fetch();
    $tpl = $tplRow ? (string)$tplRow['content'] : (string)$c['content'];

    $data = [
        'title'             => (string)$c['title'],
        'amount'            => (float)$c['amount'],
        'total_lesson'      => (int)$c['total_lesson'],
        'unit_price'        => (float)$c['unit_price'],
        'lesson_minutes'    => (int)($c['lesson_minutes'] ?? 0),
        'start_date'        => $newStart,
        'end_date'          => $newEnd,
        'coach_name'        => (string)$c['coach_name'],
        'court_name'        => (string)$c['court_name'],
        'is_minor'          => (int)$c['is_minor'],
        'guardian_name'     => (string)$c['guardian_name'],
        'guardian_relation' => (string)$c['guardian_relation'],
        'guardian_phone'    => (string)$c['guardian_phone'],
    ];
    $varsBase = contract_vars($data, $stuRow);

    // 续签同样过监管拦截：续签 = 新合同 = 新的单次收费，超限时请拆分或先调监管上限
    require_once __DIR__ . '/../lib/supervise.php';
    $supMs1 = strtotime($newStart); $supMs2 = strtotime($newEnd);
    $supMonths = ($supMs1 > 0 && $supMs2 > $supMs1) ? (int)ceil(($supMs2 - $supMs1) / (30 * 86400)) : 0;
    [$supOk] = sup_check_new($pdo, (int)$c['student_id'], (int)$data['total_lesson'], (float)$data['amount'], $newStart, $supMonths);
    if (!$supOk) { header('Location: ' . site_url('admin/contract_view.php?id=' . $id . '&msg=suplimit')); exit; }

    $now = date('Y-m-d H:i:s');
    $newId = 0; $newNo = ''; $newToken = '';
    for ($try = 0; $try < 5 && $newId === 0; $try++) {
        $newNo    = contract_no_next($pdo, $try);
        $newToken = contract_token_new();
        $vars = $varsBase;
        $vars['contract_no'] = $newNo;
        $text = contract_render($tpl, $vars);
        $hash = contract_hash([
            'no' => $newNo, 'student_id' => (int)$c['student_id'],
            'amount' => $data['amount'], 'total_lesson' => $data['total_lesson'], 'content' => $text,
        ]);
        try {
            $pdo->prepare("INSERT INTO contract(no,student_id,template_id,title,content,amount,total_lesson,unit_price,
                    is_minor,guardian_name,guardian_relation,guardian_phone,status,token,expire_at,remark,created_by,created_at,updated_at,
                    content_hash,template_ver,lesson_minutes,start_date,end_date)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$newNo, (int)$c['student_id'], (int)$c['template_id'], $data['title'], $text,
                    $data['amount'], $data['total_lesson'], $data['unit_price'],
                    $data['is_minor'], $data['guardian_name'], $data['guardian_relation'], $data['guardian_phone'],
                    $newToken, date('Y-m-d 23:59:59', strtotime('+7 days')),
                    '续签自 ' . $c['no'], $operator, $now, $now,
                    $hash, CONTRACT_TPL_VER, $data['lesson_minutes'], $newStart, $newEnd]);
            $newId = (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'UNIQUE') === false) {
                header('Location: ' . site_url('admin/contract_view.php?id=' . $id . '&msg=renewerr'));
                exit;
            }
        }
    }
    if ($newId === 0) {
        header('Location: ' . site_url('admin/contract_view.php?id=' . $id . '&msg=renewerr'));
        exit;
    }

    log_operation('合同续签', '原合同=' . $c['no'] . "(ID={$id}) → 新合同={$newNo}(ID={$newId}) 学员=" . (string)$c['stu_name']
        . ' 周期=' . $newStart . '~' . $newEnd . ' 课时=' . $data['total_lesson']);
    header('Location: ' . site_url('admin/contract_view.php?id=' . $newId . '&msg=renewok'));
    exit;
}

// ---------- 作废 ----------
if ($act === 'void') {
    csrf_check_get();
    $id = v_get_int('id');
    $reason = v_get('reason', '管理员手动作废');
    $stmt = $pdo->prepare("SELECT * FROM contract WHERE id=?");
    $stmt->execute([$id]);
    $c = $stmt->fetch();
    if (!$c || (int)$c['status'] === 3) {
        header('Location: ' . site_url('admin/contract.php?msg=err'));
        exit;
    }
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE contract SET status=3, void_reason=?, updated_at=? WHERE id=? AND status<>3")
        ->execute([mb_substr($reason, 0, 100), $now, $id]);
    // 作废不物理删除：合同文本、签名与时间线都要留档，便于事后核对
    notice_to_student((int)$c['student_id'], '培训合同已作废',
        '《' . $c['title'] . '》（编号 ' . $c['no'] . '）已作废，如需重新签约请联系机构。', true);
    log_operation('合同作废', '合同ID=' . $id . ' 编号=' . $c['no'] . ' 原因=' . $reason);
    header('Location: ' . site_url('admin/contract.php?msg=voidok'));
    exit;
}

// ---------- 发起签约 ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/contract.php'));
    exit;
}
csrf_check();
if (v_post('act') !== 'create') {
    header('Location: ' . site_url('admin/contract.php'));
    exit;
}

$studentId   = v_post_int('student_id');
$templateId  = v_post_int('template_id');
$title       = v_post('title');
$totalLesson = v_post_int('total_lesson');
$minutes     = v_post_int('lesson_minutes');
$unitPrice   = v_post_float('unit_price');
$amount      = v_post_float('amount');
$startDate   = v_post('start_date');
$endDate     = v_post('end_date');
$coachName   = v_post('coach_name');
$courtName   = v_post('court_name');
$expireDate  = v_post('expire_at');
$remark      = v_post('remark');
$content     = v_post('content');
$isMinor     = v_post('is_minor') === '1' ? 1 : 0;
$gName       = v_post('guardian_name');
$gRel        = v_post('guardian_relation');
$gTel        = v_post('guardian_phone');

$back = function (string $m) {
    return site_url('admin/contract_edit.php?msg=' . $m);
};

// 学员必须存在且在读
$stu = null;
if ($studentId > 0) {
    $q = $pdo->prepare("SELECT id, name, phone, birthday, status, guardian_name, guardian_relation, guardian_phone FROM student WHERE id=?");
    $q->execute([$studentId]);
    $stu = $q->fetch();
    if (!$stu) $stu = null;
}
if (!$stu) { header('Location: ' . $back('nostudent')); exit; }

if (!v_all([
    v_len($title, 4, 60),
    v_between($totalLesson, 1, 1000),
    v_between($minutes, 15, 240),
    v_between($unitPrice, 0, 10000),
    v_between($amount, 0, 100000),
    v_len($content, 50, 20000),
    $startDate === '' || v_date($startDate),
    $endDate === ''   || v_date($endDate),
    $expireDate === '' || v_date($expireDate),
])) {
    header('Location: ' . $back('err'));
    exit;
}

// 培训期限先后顺序校验（都填了才比较）
if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
    header('Location: ' . $back('err'));
    exit;
}

// 价格口径闭环：合同总额必须等于「单价 × 课时」，允许 1 元以内四舍五入差。
// 以前三个字段各校验各的范围，20 课时 0 元的合同也能入库存档，
// 结算、退费、开票全都没法核对。要给优惠就改单价（或单独记减免），不要动总额。
if ($unitPrice > 0 || $amount > 0) {
    $expect = round($unitPrice * $totalLesson, 2);
    if (abs($amount - $expect) > 1.00) {
        header('Location: ' . $back('price'));
        exit;
    }
}

// 未成年人合同：监护人姓名/关系/电话三项必填（签署页与正文都依赖它）
// 发起页没填或只填了一部分时，先回落到「学员档案 → 监护人」——档案里登记过就不必重复录入。
if ($isMinor === 1) {
    if ($gName === '' || $gTel === '') {
        $sName = trim((string)($stu['guardian_name'] ?? ''));
        $sRel  = trim((string)($stu['guardian_relation'] ?? ''));
        $sTel  = trim((string)($stu['guardian_phone'] ?? ''));
        if ($sName !== '' && $sTel !== '') {
            if ($gName === '') { $gName = $sName; $gRel = $sRel; }
            if ($gTel === '')  { $gTel = $sTel; }
        }
    }
    if (!v_all([v_len($gName, 2, 20), v_in($gRel, contract_guardian_relations()), v_phone($gTel)])) {
        header('Location: ' . $back('minor'));
        exit;
    }
} else {
    // 成年合同不保存监护人信息，避免「成年了还写着监护人」的脏数据
    $gName = ''; $gRel = ''; $gTel = '';
}

$expireAt = $expireDate !== '' ? $expireDate . ' 23:59:59' : '';
$now = date('Y-m-d H:i:s');
$data = [
    'title'             => $title,
    'amount'            => $amount,
    'total_lesson'      => $totalLesson,
    'unit_price'        => $unitPrice,
    'lesson_minutes'    => $minutes,
    'start_date'        => $startDate,
    'end_date'          => $endDate,
    'coach_name'        => $coachName,
    'court_name'        => $courtName,
    // 正文渲染要用到：未成年人会在乙方身份块与第十一条里带出监护人信息
    'is_minor'          => $isMinor,
    'guardian_name'     => $gName,
    'guardian_relation' => $gRel,
    'guardian_phone'    => $gTel,
];
$varsBase = contract_vars($data, $stu);

// 预收费监管超限拦截（sup_check_new 此前定义了却从未被调用，2026-12-18 接入生效）：
// 单次 ≤N 课时 / ≤N 月 / ≤X 元 + 同学员 90 天累计参考线；超限请拆分为分期合同，
// 或到「监管台账」页调整上限配置。月数按 start~end 现算（算不出时传 0，只做课时/金额检查）。
require_once __DIR__ . '/../lib/supervise.php';
$supMs1 = strtotime($startDate); $supMs2 = strtotime($endDate);
$supMonths = ($supMs1 > 0 && $supMs2 > $supMs1) ? (int)ceil(($supMs2 - $supMs1) / (30 * 86400)) : 0;
[$supOk] = sup_check_new($pdo, $studentId, $totalLesson, (float)$amount, $startDate, $supMonths);
if (!$supOk) { header('Location: ' . $back('suplimit')); exit; }

$newId = 0;
$token = '';
$no    = '';
// 编号唯一索引兜底：极小概率并发生成同号，重试 5 次
for ($try = 0; $try < 5 && $newId === 0; $try++) {
    $no    = contract_no_next($pdo, $try);
    $token = contract_token_new();
    $vars  = $varsBase;
    $vars['contract_no'] = $no;
    $text = contract_render($content, $vars);
    // 正文指纹在落库那一刻就算好：以后正文被人改动，详情页会立刻显示「正文已变动」
    $hash = contract_hash([
        'no' => $no, 'student_id' => $studentId,
        'amount' => $amount, 'total_lesson' => $totalLesson, 'content' => $text,
    ]);
    try {
        // template_ver / lesson_minutes 一并落库：条款版本可追溯，课时长可被排课与结算核对
        $stmt = $pdo->prepare("INSERT INTO contract(no,student_id,template_id,title,content,amount,total_lesson,unit_price,
                                                    is_minor,guardian_name,guardian_relation,guardian_phone,
                                                    status,token,expire_at,remark,created_by,created_at,updated_at,content_hash,
                                                    template_ver,lesson_minutes,start_date,end_date)
                               VALUES(?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([$no, $studentId, $templateId, $title, $text, $amount, $totalLesson, $unitPrice,
                        $isMinor, $gName, $gRel, $gTel,
                        $token, $expireAt, $remark, $operator, $now, $now, $hash,
                        CONTRACT_TPL_VER, $minutes, $startDate, $endDate]);
        $newId = (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        // 唯一索引冲突（编号或令牌撞车）→ 换号重试；其他错误直接失败
        if (strpos($e->getMessage(), 'UNIQUE') === false) {
            header('Location: ' . $back('err'));
            exit;
        }
    }
}

if ($newId === 0) {
    header('Location: ' . $back('err'));
    exit;
}

// 反向联动：学员档案里还没有监护人、这次合同却填了 → 顺手回写到档案，
// 下次发起/续费就不用再填一遍（只补空，不覆盖档案里已登记的信息）。
if ($isMinor === 1 && trim((string)($stu['guardian_name'] ?? '')) === '') {
    $pdo->prepare("UPDATE student SET guardian_name=?, guardian_relation=?, guardian_phone=?, updated_at=? WHERE id=? AND guardian_name=''")
        ->execute([$gName, $gRel, $gTel, date('Y-m-d H:i:s'), $studentId]);
    log_operation('监护人信息回写', '学员=' . $stu['name'] . ' ID=' . $studentId . ' 监护人=' . $gName . '(' . $gRel . ')' . $gTel . '（来源于合同发起）');
}

// 站内通知 + 操作日志
$noticeBody = '《' . $title . '》（编号 ' . $no . '）已生成，请打开以下链接阅读并手写签名：' . contract_url($token);
if ($isMinor === 1) {
    $noticeBody = '《' . $title . '》（编号 ' . $no . '）已生成。学员未成年，请由监护人（' . $gName . '）打开以下链接代其阅读并手写签名：' . contract_url($token);
}
notice_to_student($studentId, $isMinor === 1 ? '培训合同待监护人签署' : '培训合同待签署', $noticeBody, true);
log_operation('合同发起签约', '合同ID=' . $newId . ' 编号=' . $no . ' 学员=' . $stu['name'] . ' 金额=' . $amount
    . ($isMinor === 1 ? ' 未成年人 监护人=' . $gName . '(' . $gRel . ')' : ' 成年学员'));

header('Location: ' . site_url('admin/contract_view.php?id=' . $newId . '&msg=ok'));
exit;