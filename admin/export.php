<?php
// 数据导出（CSV）：学员 / 财务 / 课时流水 / 合同 / 课酬结算 / 签到 / 退费申请
// 只读操作，仍要求管理员登录；按 type 白名单取数，避免被用来"导出任意表"。
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/export.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

$type  = (string)($_GET['type'] ?? '');
$month = (string)($_GET['month'] ?? '');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');

$mStart = $month . '-01 00:00:00';
$mEnd   = date('Y-m-t 23:59:59', strtotime($mStart));
$stMap  = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];

switch ($type) {
    // ---------------- 学员名册 ----------------
    case 'student':
        $rows = [];
        foreach ($pdo->query("SELECT id,name,phone,gender,birthday,level,remain_lesson,status,email,
                                     guardian_name,guardian_relation,guardian_phone,created_at
                              FROM student ORDER BY status DESC, id ASC") as $r) {
            $rows[] = [
                $r['id'], $r['name'], $r['phone'],
                [0 => '', 1 => '男', 2 => '女'][(int)$r['gender']] ?? '',
                $r['birthday'], $r['level'], (int)$r['remain_lesson'],
                (int)$r['status'] === 1 ? '在读' : '停用',
                $r['email'], $r['guardian_name'], $r['guardian_relation'], $r['guardian_phone'], $r['created_at'],
            ];
        }
        csv_out('学员名册_' . date('Ymd'), [
            'ID', '姓名', '手机号', '性别', '生日', '级别', '剩余课时', '状态',
            '邮箱', '监护人', '关系', '监护人电话', '建档时间',
        ], $rows);

    // ---------------- 财务流水 ----------------
    case 'finance':
        $st = $pdo->prepare("SELECT f.*, s.name AS stu_name, c.no AS ct_no
                             FROM finance f
                             LEFT JOIN student s ON f.student_id = s.id
                             LEFT JOIN contract c ON f.contract_id = c.id
                             WHERE f.created_at BETWEEN ? AND ? ORDER BY f.created_at ASC");
        $st->execute([$mStart, $mEnd]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                $r['created_at'], $r['type'], $r['stu_name'], $r['amount'], (int)$r['lessons'],
                $r['pay_type'], $r['ct_no'] ?: '散单', $r['created_by'], $r['remark'],
            ];
        }
        csv_out('财务流水_' . $month, ['时间', '类型', '学员', '金额', '课时', '支付方式', '关联合同', '操作人', '备注'], $rows);

    // ---------------- 课时流水 ----------------
    case 'lesson':
        $st = $pdo->prepare("SELECT l.*, s.name AS stu_name, c.no AS ct_no, sc.start_time
                             FROM lesson_log l
                             LEFT JOIN student s ON l.student_id = s.id
                             LEFT JOIN contract c ON l.contract_id = c.id
                             LEFT JOIN schedule sc ON l.schedule_id = sc.id
                             WHERE l.created_at BETWEEN ? AND ? ORDER BY l.created_at ASC");
        $st->execute([$mStart, $mEnd]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                $r['created_at'], $r['stu_name'], $r['type'], (int)$r['change_num'],
                $r['ct_no'] ?: '未归属', $r['start_time'] ?: '', $r['created_by'], $r['remark'],
            ];
        }
        csv_out('课时流水_' . $month, ['时间', '学员', '类型', '变动', '归属合同', '关联排课时间', '操作人', '备注'], $rows);

    // ---------------- 合同台账 ----------------
    case 'contract':
        $rows = [];
        $rowsRaw = $pdo->query("SELECT c.*, s.name AS stu_name FROM contract c
                                LEFT JOIN student s ON c.student_id = s.id ORDER BY c.id DESC")->fetchAll();
        $sMap = [0 => '待签署', 1 => '已签署待确认', 2 => '已生效', 3 => '已作废'];
        foreach ($rowsRaw as $r) {
            $rows[] = [
                $r['no'], $r['stu_name'], $r['title'], $r['amount'], (int)$r['total_lesson'], $r['unit_price'],
                $r['start_date'], $r['end_date'], $sMap[(int)$r['status']] ?? '',
                (int)$r['is_minor'] === 1 ? '未成年（监护人代签）' : '成年',
                $r['sign_name'], $r['sign_time'], $r['confirm_time'], $r['created_by'], $r['created_at'],
            ];
        }
        csv_out('合同台账_' . date('Ymd'), [
            '合同编号', '学员', '标题', '金额', '课时', '单价', '开始', '结束', '状态',
            '签约主体', '签署人', '签署时间', '生效时间', '发起人', '创建时间',
        ], $rows);

    // ---------------- 课酬结算 ----------------
    // 注意：结算页（admin/coach_settle.php?act=export）已有一份更完整的导出，
    // 带教练手机号与实时计算的课时数。为避免两套口径并存，这里不再重复实现结算导出。

    // ---------------- 签到明细 ----------------
    case 'attendance':
        $st = $pdo->prepare("SELECT a.*, s.name AS stu_name, sc.start_time, c.name AS coach_name
                             FROM attendance a
                             LEFT JOIN student s ON a.student_id = s.id
                             LEFT JOIN schedule sc ON a.schedule_id = sc.id
                             LEFT JOIN coach c ON sc.coach_id = c.id
                             WHERE sc.start_time BETWEEN ? AND ? ORDER BY sc.start_time ASC");
        $st->execute([$mStart, $mEnd]);
        $aMap = [1 => '出勤', 2 => '迟到', 0 => '缺席'];
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                $r['start_time'], $r['stu_name'], $r['coach_name'], $aMap[(int)$r['status']] ?? '',
                $r['sign_at'], $r['sign_by'], $r['remark'],
            ];
        }
        csv_out('签到明细_' . $month, ['上课时间', '学员', '教练', '状态', '签到时间', '签到方式', '备注'], $rows);

    // ---------------- 退费申请 ----------------
    case 'refund':
        $rows = [];
        $rowsRaw = $pdo->query("SELECT ra.*, s.name AS stu_name, c.no AS ct_no FROM refund_apply ra
                                LEFT JOIN student s ON ra.student_id = s.id
                                LEFT JOIN contract c ON ra.contract_id = c.id
                                ORDER BY ra.id DESC")->fetchAll();
        $rMap = [0 => '待审', 1 => '已退款', 2 => '已驳回', 3 => '已撤销'];
        foreach ($rowsRaw as $r) {
            $rows[] = [
                $r['id'], $r['apply_at'], $r['stu_name'], $r['amount'], (int)$r['lessons'], $r['pay_type'],
                $r['ct_no'] ?: '散单', $rMap[(int)$r['status']] ?? '', $r['reason'],
                $r['apply_by'], $r['audit_by'], $r['audit_at'], $r['audit_note'],
                (int)$r['finance_id'] > 0 ? $r['finance_id'] : '',
            ];
        }
        csv_out('退费申请_' . date('Ymd'), [
            '申请单号', '申请时间', '学员', '金额', '课时', '退款方式', '合同', '状态',
            '原因', '申请人', '审批人', '审批时间', '审批意见', '财务单号',
        ], $rows);

    default:
        header('Location: ' . site_url('admin/index.php?msg=badtype'));
        exit;
}

// 走到这里说明 type 不合法（各分支都 exit 了）
header('Location: ' . site_url('admin/index.php'));
exit;