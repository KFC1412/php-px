<?php
// 学员查看教练信息AJAX接口 - 严格权限校验
// 校验：当前学员必须有一条排课记录绑定该教练，否则禁止查询
require_once __DIR__ . '/../auth.php';
require_student_login();

// 仅允许GET方法
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_out(['code' => 405, 'msg' => '请求方法不允许'], 405);
}

// CSRF校验（AJAX接口统一校验）
ajax_csrf_check();

$stu = current_student();
$coachId = (int)($_GET['coach_id'] ?? 0);
$scheduleId = (int)($_GET['schedule_id'] ?? 0);

if ($coachId <= 0 || $scheduleId <= 0) {
    json_out(['code' => 400, 'msg' => '参数错误']);
}

$pdo = db();
// 权限校验：该schedule必须属于当前学员（student_id 或 student_ids CSV 列），
// 且请求的 coach_id 必须在该排课的教练列表（coach_id 或 coach_ids CSV 列）中
$stmt = $pdo->prepare("SELECT coach_id, coach_ids, student_id, student_ids FROM schedule WHERE id=?");
$stmt->execute([$scheduleId]);
$row = $stmt->fetch();
$belongStu = false; $belongCoach = false;
if ($row) {
    $stuList = sched_id_list($row, 'student_ids', 'student_id');
    $cchList = sched_id_list($row, 'coach_ids', 'coach_id');
    $belongStu = in_array((int)$stu['id'], $stuList, true);
    $belongCoach = in_array($coachId, $cchList, true);
}
if (!$row || !$belongStu || !$belongCoach) {
    // 越权查询：拒绝
    json_out(['code' => 403, 'msg' => '无权查看此教练信息'], 403);
}

// 查询教练详情（仅在职或休假或停用都返回，避免泄露存在性的差异）
// 联系方式：仅在「该教练确实教过当前学员这门课」的校验通过后才下发（见上方归属校验），
// 不会因为接口可枚举而泄露任意教练的手机号
$stmt = $pdo->prepare("SELECT name, avatar, intro, skill, phone, gender, job_type, level FROM coach WHERE id=?");
$stmt->execute([$coachId]);
$c = $stmt->fetch();
if (!$c) {
    json_out(['code' => 404, 'msg' => '教练不存在']);
}

json_out(['code' => 0, 'msg' => 'ok', 'data' => [
    'name'   => $c['name'],
    'avatar' => $c['avatar'],
    'intro'  => $c['intro'],
    'skill'  => $c['skill'],
    'phone'  => $c['phone'],
    // 档案字段：与前台/管理端同一套展示口径（统一给文本，未设置时给「未设置」/「—」，前端据此决定是否渲染该行）
    'gender' => gender_text((int)$c['gender']),
    'job'    => coach_job_text((int)$c['job_type']),
    'level'  => level_text((string)$c['level']),
]]);
