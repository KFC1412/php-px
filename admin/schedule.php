<?php
// 管理员排课管理 - 列表 + 弹窗新增（多选教练×多选学员） + 批量周期排课 + 修改/取消
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/table_guard.php';
// 兜底：班级表缺失时按需自愈，避免整页白屏（线上曾出现版本号到位但表缺失）
if (!table_guard_ensure(['class_group', 'class_member'])) {
    echo '<div class="card"><h2>排课管理暂不可用</h2><div class="msg err">'
        . '数据库缺少班级相关数据表且自动修复失败。排课功能需要这些表来提供「从班级选择」能力，请联系管理员确认数据库完整性。</div></div>';
    require __DIR__ . '/footer.php';
    exit;
}
// 签到方式 / 一键签到 的选项文案与判定都来自 lib/attendance.php（与教练端共用同一份真源）
require_once __DIR__ . '/../lib/attendance.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';
// v15：班级列表（含成员ID）——供新增/编辑排课弹窗「从班级选择」一键勾选成员
$classRows = $pdo->query("SELECT g.id,g.name,
    (SELECT GROUP_CONCAT(m.student_id) FROM class_member m WHERE m.class_id=g.id) mids
    FROM class_group g WHERE g.deleted_at='' AND g.status=1 ORDER BY g.name ASC")->fetchAll(PDO::FETCH_ASSOC);
$classMap = [];
foreach ($classRows as $cr) {
    $classMap[(int)$cr['id']] = ['name' => $cr['name'], 'ids' => array_values(array_filter(array_map('intval', explode(',', (string)$cr['mids'])), fn($x) => $x > 0))];
}
$cd  = trim((string)($_GET['cd'] ?? ''));   // 冲突/跳过详情（由 schedule_do.php 回传，URL 编码）
if (mb_strlen($cd) > 600) $cd = mb_substr($cd, 0, 600) . '…';
// 4=上课中（教练端"开始上课"后进入，"结束上课"后转为已上完）
$stMap = [0=>'待上课',1=>'已上完',2=>'请假待审',3=>'已取消',4=>'上课中'];
$stCls = [0=>'orange',1=>'green',2=>'blue',3=>'gray',4=>'red'];

// act=add 不再是独立页面：回到列表页并自动打开新增弹窗（支持 student_id 预选）
// makeup_leave=<请假ID>：从「请假审核」点「安排补课」进来，预填该学员/教练/课程，保存后回写请假单
$autoOpenAdd   = ($act === 'add');
$presetStudent = (int)($_GET['student_id'] ?? 0);
$makeupLeave   = (int)($_GET['makeup_leave'] ?? 0);
$makeupInfo    = null;
if ($makeupLeave > 0) {
    $q = $pdo->prepare("SELECT la.*, s.course_id, s.coach_ids, s.coach_id, s.court_id, s.start_time, s.end_time,
                               st.name AS stu_name
                        FROM leave_apply la
                        LEFT JOIN schedule s ON la.schedule_id = s.id
                        LEFT JOIN student st ON la.student_id = st.id
                        WHERE la.id=?");
    $q->execute([$makeupLeave]);
    $makeupInfo = $q->fetch() ?: null;
    // 只有「已通过审核」的请假才谈得上补课
    if ($makeupInfo && (int)$makeupInfo['audit_status'] === 1) {
        $presetStudent = (int)$makeupInfo['student_id'];
        $autoOpenAdd = true;
    } else {
        $makeupInfo = null;   // 不合格就当作普通新增，别误导管理员
        $makeupLeave = 0;
    }
}

// 编辑表单（独立页面，单选）
if ($act === 'edit') {
    $id = (int)($_GET['id'] ?? 0);
    $students = $pdo->query("SELECT id,name,phone,remain_lesson,level FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
    $coaches = $pdo->query("SELECT id,name,job_type FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
    $courts = $pdo->query("SELECT id,name FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
    $courses = $pdo->query("SELECT id,name,type,price FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();

    $sc = ['id'=>0,'student_id'=>$presetStudent,'coach_id'=>'','court_id'=>'','course_id'=>'',
           'start_time'=>date('Y-m-d 09:00:00'),'end_time'=>date('Y-m-d 10:00:00'),
           'status'=>0,'remark'=>''];
    $editStudentIds = $presetStudent > 0 ? [$presetStudent] : [];
    $editCoachIds = [];
    $editClassId = 0;
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM schedule WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row) {
            $sc = $row;
            $editStudentIds = sched_id_list($row, 'student_ids', 'student_id');
            $editCoachIds   = sched_id_list($row, 'coach_ids', 'coach_id');
            $editClassId    = (int)($row['class_id'] ?? 0);
        }
    }
    ?>
    <div class="card">
        <h2>编辑排课 #<?= $id ?></h2>
<?= msg_html('admin.schedule.form') ?>
        <?php if ($cd !== ''): ?>
            <div class="msg warn">具体原因：<?= xclean($cd) ?></div>
        <?php endif; ?>
        <form action="<?= site_url('admin/schedule_do.php') ?>" method="post" onsubmit="return checkSchedule()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="edit">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-row">
                <label>学员（可多选）</label>
                <div class="ctrl">
                    <div style="margin-bottom:8px;padding:6px 8px;background:#eef6ff;border:1px solid #cfe0f5;border-radius:6px">
                        <label style="font-weight:normal;margin:0 8px 0 0">从班级选择：</label>
                        <select onchange="applyClass(this, 'stuList')" style="max-width:220px">
                            <option value="0">— 手动勾选学员 —</option>
<?php foreach ($classMap as $cid => $cm): ?>
                            <option value="<?= $cid ?>" <?= $editClassId === (int)$cid ? 'selected' : '' ?>><?= xclean($cm['name']) ?>（<?= count($cm['ids']) ?>人）</option>
<?php endforeach; ?>
                        </select>
                        <input type="hidden" name="class_id" id="class_id_edit" value="<?= (int)$editClassId ?>">
                        <span style="color:#5a7fa8;font-size:12px">选班级后自动勾选全部成员，仍可手动增删</span>
                    </div>
                    <input type="text" placeholder="搜索姓名/手机号" oninput="filterPick('stuList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="stuList" style="max-height:150px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($students as $s): ?>
                            <label class="pick-item" data-key="<?= xclean($s['name']) ?> <?= xclean($s['phone']) ?> <?= xclean($s['level']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="student_id[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $editStudentIds, true)?'checked':'' ?>>
                                <?= xclean($s['name']) ?><?= $s['level'] !== '' ? '·' . xclean($s['level']) : '' ?>（<?= xclean($s['phone']) ?>，剩余<?= (int)$s['remain_lesson'] ?>课时）
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>教练（可多选）</label>
                <div class="ctrl">
                    <input type="text" placeholder="搜索教练姓名" oninput="filterPick('coachList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="coachList" style="max-height:120px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($coaches as $c): ?>
                            <label class="pick-item" data-key="<?= xclean($c['name']) ?> <?= coach_job_text((int)$c['job_type']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="coach_id[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $editCoachIds, true)?'checked':'' ?>>
                                <?= xclean($c['name']) ?><?= (int)$c['job_type'] > 0 ? '·' . xclean(coach_job_text((int)$c['job_type'])) : '' ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>场地</label>
                <div class="ctrl"><select name="court_id" id="court_id" required>
                    <option value="">请选择场地</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= (int)$sc['court_id']===$c['id']?'selected':'' ?>><?= xclean($c['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>课程</label>
                <div class="ctrl"><select name="course_id" id="course_id" required>
                    <option value="">请选择课程</option>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= (int)$sc['course_id']===$c['id']?'selected':'' ?>><?= xclean($c['name']) ?> (<?= xclean($c['type']) ?> ¥<?= number_format($c['price'],2) ?>)</option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>开始时间</label>
                <div class="ctrl"><input type="text" name="start_time" id="start_time" required placeholder="2026-01-01 09:00:00" value="<?= xclean($sc['start_time']) ?>"></div>
            </div>
            <div class="form-row">
                <label>结束时间</label>
                <div class="ctrl"><input type="text" name="end_time" id="end_time" required placeholder="2026-01-01 10:00:00" value="<?= xclean($sc['end_time']) ?>"></div>
            </div>
            <div class="form-row">
                <label>签到方式</label>
                <div class="ctrl"><select name="sign_mode" id="sign_mode">
                    <?php foreach (att_mode_options() as $mv => $ml): ?>
                        <option value="<?= (int)$mv ?>" <?= att_sign_mode($sc) === $mv ? 'selected' : '' ?>><?= xclean($ml) ?></option>
                    <?php endforeach; ?>
                </select>
                <span style="color:#999;font-size:12px">学员自助签到只能按该方式（教练点名不受限）；教练在点名台也可改</span></div>
            </div>
            <div class="form-row">
                <label>一键签到</label>
                <div class="ctrl"><select name="direct_sign" id="direct_sign">
                    <option value="<?= (int)ATT_DIRECT_OFF ?>" <?= att_direct_allows($sc) ? '' : 'selected' ?>>不允许（默认：学员须扫码或输签到码）</option>
                    <option value="<?= (int)ATT_DIRECT_ON ?>" <?= att_direct_allows($sc) ? 'selected' : '' ?>>允许（学员端点一下即可签到）</option>
                </select>
                <span style="color:#999;font-size:12px">⚠️ 改成「允许」后，本节课的二维码与签到码对学员就不再是必需的</span></div>
            </div>
            <div class="form-row">
                <label>备注</label>
                <div class="ctrl"><textarea name="remark" maxlength="200"><?= xclean($sc['remark']) ?></textarea></div>
            </div>
            <div class="conflict-hint msg warn" style="display:none;margin-bottom:8px"></div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/schedule.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
// 班级成员映射（服务端注入）：选班级时一键勾选成员
window.CLASS_MAP = <?= json_encode($classMap, JSON_UNESCAPED_UNICODE) ?>;
// 班级一键选人：勾选该班全部成员，并记下 class_id（选「手动」则清空勾选与 class_id）
function applyClass(sel, listId) {
    var cid = parseInt(sel.value, 10) || 0;
    var box = sel.parentNode.querySelector('input[name="class_id"]');
    if (box) box.value = String(cid);
    var list = document.getElementById(listId);
    if (!list) return;
    var checks = list.querySelectorAll('input[type="checkbox"][name="student_id[]"]');
    var entry = (window.CLASS_MAP && window.CLASS_MAP[cid]) || null;
    var ids = (entry && entry.ids) || [];   // CLASS_MAP[cid] 是 {name, ids} 对象，取 .ids 才是成员数组
    for (var i = 0; i < checks.length; i++) {
        checks[i].checked = cid > 0 ? (ids.indexOf(parseInt(checks[i].value, 10)) !== -1) : false;
    }
    if (typeof updatePreview === 'function') updatePreview();
}

    function filterPick(listId, kw) {
        kw = String(kw || '').trim().toLowerCase();
        var items = document.querySelectorAll('#' + listId + ' .pick-item');
        for (var i = 0; i < items.length; i++) {
            var key = (items[i].getAttribute('data-key') || '').toLowerCase();
            items[i].style.display = (!kw || key.indexOf(kw) >= 0) ? '' : 'none';
        }
    }
    function pickedCount(name) {
        return document.querySelectorAll('input[name="' + name + '"]:checked').length;
    }
    // 校验 datetime 字符串：格式正确 + 日期真实存在（拒绝 2026-09-31、25:00 等）
    function isValidDateTime(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(s);
        if (!m) return false;
        if (+m[4] > 23 || +m[5] > 59 || +m[6] > 59) return false;
        var d = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]);
        return d.getFullYear() === +m[1] && d.getMonth() === +m[2] - 1 && d.getDate() === +m[3];
    }
    function checkSchedule() {
        var s = pickedCount('student_id[]');
        var c = pickedCount('coach_id[]');
        var tid = document.getElementById('court_id').value;
        var crid = document.getElementById('course_id').value;
        var st = document.getElementById('start_time').value.trim();
        var et = document.getElementById('end_time').value.trim();
        if (s < 1) { alert('请至少选择一名学员'); return false; }
        if (c < 1) { alert('请至少选择一名教练'); return false; }
        if (!tid || !crid) { alert('请选择场地/课程'); return false; }
        if (!isValidDateTime(st)) { alert('开始时间格式应为 YYYY-MM-DD HH:MM:SS，且必须是真实存在的日期时间'); return false; }
        if (!isValidDateTime(et)) { alert('结束时间格式应为 YYYY-MM-DD HH:MM:SS，且必须是真实存在的日期时间'); return false; }
        if (et <= st) { alert('结束时间必须大于开始时间'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表+筛选
$studentFilter = (int)($_GET['student_id'] ?? 0);
$coachFilter = (int)($_GET['coach_id'] ?? 0);
$courseFilter = (int)($_GET['course_id'] ?? 0);
$courtFilter = (int)($_GET['court_id'] ?? 0);
$statusFilter = $_GET['status'] ?? '';
$monthGet = $_GET['month'] ?? date('Y-m');
$dateFilter = trim($_GET['date'] ?? '');
// 指定某一天时，区间收窄到当天（仪表盘「今日排课」点进来即是此路径）
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $monthGet   = substr($dateFilter, 0, 7);
    $monthStart = $dateFilter . ' 00:00:00';
    $monthEnd   = $dateFilter . ' 23:59:59';
} else {
    $dateFilter = '';
    $monthStart = $monthGet . '-01 00:00:00';
    $monthEnd   = date('Y-m-t 23:59:59', strtotime($monthStart));
}

$sql = "SELECT s.*, st.name AS stu_name, st.phone AS stu_phone, c.name AS coach_name, ct.name AS court_name, cr.name AS course_name
        FROM schedule s
        LEFT JOIN student st ON s.student_id = st.id
        LEFT JOIN coach c    ON s.coach_id   = c.id
        LEFT JOIN court ct    ON s.court_id   = ct.id
        LEFT JOIN course cr   ON s.course_id  = cr.id
        WHERE s.start_time BETWEEN ? AND ?";
$params = [$monthStart, $monthEnd];
// 筛选：学员/教练按归属匹配（含CSV多值列）
if ($studentFilter > 0) { $sql .= " AND (s.student_id=? OR (',' || s.student_ids || ',') LIKE ?)"; $params[] = $studentFilter; $params[] = '%,' . $studentFilter . ',%'; }
if ($coachFilter > 0)   { $sql .= " AND (s.coach_id=?   OR (',' || s.coach_ids   || ',') LIKE ?)"; $params[] = $coachFilter;   $params[] = '%,' . $coachFilter . ',%'; }
if ($courseFilter > 0)  { $sql .= " AND s.course_id=?"; $params[] = $courseFilter; }
if ($courtFilter > 0)   { $sql .= " AND s.court_id=?";  $params[] = $courtFilter; }
if (in_array($statusFilter, ['0','1','2','3','4'], true)) { $sql .= " AND s.status=?"; $params[] = $statusFilter; }
$sql .= " ORDER BY s.start_time ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

// 考勤进度（只读展示，点名在教练端；一次性批量取避免逐行查库）
// lib/attendance.php 已在文件顶部 require（签到方式/一键签到的选项与判定也来自它）
$attCnts = att_counts($pdo, array_column($list, 'id'));

// 筛选下拉 + 弹窗多选列表共用（带剩余课时/级别，方便排课时参考与区分重名学员）
$students = $pdo->query("SELECT id,name,phone,remain_lesson,level FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
$coaches = $pdo->query("SELECT id,name,job_type FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
$courses = $pdo->query("SELECT id,name FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();

// 当前生效的筛选摘要（用于提示"你正在看的是筛选后的结果"，并给一键清除）
$filterTips = [];
if ($dateFilter !== '') { $filterTips[] = '日期 ' . $dateFilter; }
if ($studentFilter > 0) { foreach ($students as $s) if ((int)$s['id'] === $studentFilter) $filterTips[] = '学员 ' . $s['name']; }
if ($coachFilter > 0)   { foreach ($coaches as $c) if ((int)$c['id'] === $coachFilter) $filterTips[] = '教练 ' . $c['name']; }
if ($courseFilter > 0)  { foreach ($courses as $c) if ((int)$c['id'] === $courseFilter) $filterTips[] = '课程 ' . $c['name']; }
if ($courtFilter > 0)   { $filterTips[] = '场地ID ' . $courtFilter; }
if (in_array($statusFilter, ['0','1','2','3','4'], true)) { $filterTips[] = '状态 ' . ($stMap[(int)$statusFilter] ?? $statusFilter); }
$hasFilter = (bool)$filterTips;
?>
<div class="card">
    <h2>排课管理</h2>
<?= msg_html('admin.schedule.list') ?>
    <?php if ($cd !== ''): ?>
        <div class="msg warn">具体原因：<?= xclean($cd) ?></div>
    <?php endif; ?>
    <div class="btnbar">
        <button type="button" onclick="openAddModal()">新增排课</button>
        <a class="btn gray small" href="<?= site_url('admin/schedule_shift.php') ?>" title="节假日停课/整体延期：一次移动一批排课">批量顺延</a>
        <a class="btn gray small" href="<?= site_url('admin/coach_avail.php') ?>" title="维护教练可排时段，排课时会高亮空闲时段">教练可排时段</a>
    </div>
    <?php if ($hasFilter): ?>
        <div class="rel">
            <b>当前筛选：</b><?= xclean(implode(' / ', $filterTips)) ?>（共 <?= count($list) ?> 条）
            <a href="<?= site_url('admin/schedule.php') ?>">清除筛选</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <?php if ($dateFilter !== ''): ?><input type="hidden" name="date" value="<?= xclean($dateFilter) ?>"><?php endif; ?>
        <?php if ($courseFilter > 0): ?><input type="hidden" name="course_id" value="<?= $courseFilter ?>"><?php endif; ?>
        <?php if ($courtFilter > 0): ?><input type="hidden" name="court_id" value="<?= $courtFilter ?>"><?php endif; ?>
        <select name="student_id" style="width:auto;display:inline-block">
            <option value="0">全部学员</option>
            <?php foreach ($students as $s): ?>
                <option value="<?= $s['id'] ?>" <?= $studentFilter===$s['id']?'selected':'' ?>><?= xclean($s['name']) ?><?= $s['level'] !== '' ? '·' . xclean($s['level']) : '' ?></option>
            <?php endforeach; ?>
        </select>
        <select name="coach_id" style="width:auto;display:inline-block">
            <option value="0">全部教练</option>
            <?php foreach ($coaches as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $coachFilter===$c['id']?'selected':'' ?>><?= xclean($c['name']) ?><?= (int)$c['job_type'] > 0 ? '·' . xclean(coach_job_text((int)$c['job_type'])) : '' ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <?php foreach ($stMap as $k => $v): ?>
                <option value="<?= $k ?>" <?= $statusFilter===(string)$k?'selected':'' ?>><?= $v ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>开始</th><th>结束</th><th>学员</th><th>教练</th><th>场地</th><th>课程</th><th>考勤</th><th>签到</th><th>状态</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="11" style="color:#999;text-align:center">本区间无排课记录</td></tr>
        <?php else: foreach ($list as $s): ?>
            <tr class="<?= $s['status']===0 && strtotime($s['start_time'])<=strtotime('+3 days')?'hl-yellow':'' ?>">
                <td><?= (int)$s['id'] ?></td>
                <td><?= xclean($s['start_time']) ?></td>
                <td><?= xclean($s['end_time']) ?></td>
                <td><?= sched_names_links($pdo, sched_id_list($s, 'student_ids', 'student_id'), 'student') ?></td>
                <td><?= sched_names_links($pdo, sched_id_list($s, 'coach_ids', 'coach_id'), 'coach') ?></td>
                <td><?php if ((int)$s['court_id'] > 0): ?><a href="<?= site_url('admin/schedule.php?court_id=' . (int)$s['court_id'] . '&month=' . $monthGet) ?>" title="看该场地的排课"><?= xclean($s['court_name']) ?></a><?php else: ?>—<?php endif; ?></td>
                <td><?php if ((int)$s['course_id'] > 0): ?><a href="<?= site_url('admin/schedule.php?course_id=' . (int)$s['course_id'] . '&month=' . $monthGet) ?>" title="看该课程的排课"><?= xclean($s['course_name']) ?></a><?php else: ?>—<?php endif; ?></td>
                <td><?php if ((int)$s['status'] === 3): ?>—<?php else: ?><?= xclean(att_count_text($attCnts[(int)$s['id']] ?? [], count(sched_id_list($s, 'student_ids', 'student_id')))) ?><?php endif; ?></td>
                <td><?= xclean(att_mode_label($s)) ?><?php if (att_direct_allows($s)): ?> <span class="badge orange">一键签到</span><?php endif; ?></td>
                <td><span class="badge <?= $stCls[$s['status']] ?? 'gray' ?>"><?= $stMap[$s['status']] ?? '?' ?></span></td>
                <td>
                    <?php if ($s['status'] === 0): ?>
                        <a href="<?= site_url('admin/schedule.php?act=edit&id=' . $s['id']) ?>" class="btn small">修改</a>
                        <a href="<?= site_url('admin/schedule_do.php?act=cancel&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认取消该排课？')" class="btn small red">取消</a>
                        <a href="<?= site_url('admin/schedule_do.php?act=finish&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认标记为已上完？将自动扣减1课时')" class="btn small">标记已上完</a>
                    <?php elseif ($s['status'] === 4): ?>
                        <a href="<?= site_url('admin/schedule_do.php?act=finish&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认结束该课程？将自动扣减1课时')" class="btn small">结束上课</a>
                        <a href="<?= site_url('admin/schedule_do.php?act=cancel&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认取消该排课？')" class="btn small red">取消</a>
                    <?php elseif ($s['status'] === 2): ?>
                        <a href="<?= site_url('admin/leave.php?student_id=' . (int)$s['student_id']) ?>" class="btn small">请假待审</a>
                        <a href="<?= site_url('admin/schedule_do.php?act=cancel&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认取消该排课？将同步驳回其请假申请')" class="btn small red">取消</a>
                    <?php elseif ($s['status'] === 1): ?>
                        <a href="<?= site_url('admin/schedule_do.php?act=unfinish&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认撤销「已上完」？将返还1课时并恢复为待上课')" class="btn small gray">撤销完成</a>
                    <?php else: ?>
                        <span style="color:#999">-</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<!-- ============ 新增排课弹窗（多选教练 × 多选学员，单条记录承载整堂课） ============ -->
<div class="modal-mask" id="addModal" onclick="if(event.target===this)closeAddModal()">
    <div class="modal-box">
        <span class="close" onclick="closeAddModal()">×</span>
        <h3>新增排课</h3>
        <form action="<?= site_url('admin/schedule_do.php') ?>" method="post" onsubmit="return checkSchedule()" data-draft="schedule_add">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="add">
            <?php if ($makeupLeave > 0): ?>
                <input type="hidden" name="makeup_leave" value="<?= $makeupLeave ?>">
                <div class="msg info" style="margin-bottom:8px">
                    <b>正在安排补课</b>：<?= xclean((string)$makeupInfo['stu_name']) ?> 于
                    <?= xclean((string)$makeupInfo['start_time']) ?> 的课已请假（第 <?= $makeupLeave ?> 号申请）。
                    请选择补课时间；保存后会自动回写到该请假单并通知学员。<br>
                    口径：请假当天不扣课时，<b>补课当天照常扣 1 课时</b>。
                </div>
            <?php endif; ?>
            <div class="form-row">
                <label>学员</label>
                <div class="ctrl">
                    <div style="margin-bottom:8px;padding:6px 8px;background:#eef6ff;border:1px solid #cfe0f5;border-radius:6px">
                        <label style="font-weight:normal;margin:0 8px 0 0">从班级选择：</label>
                        <select onchange="applyClass(this, 'stuList')" style="max-width:220px">
                            <option value="0">— 手动勾选学员 —</option>
<?php foreach ($classMap as $cid => $cm): ?>
                            <option value="<?= $cid ?>" <?= 0 === (int)$cid ? 'selected' : '' ?>><?= xclean($cm['name']) ?>（<?= count($cm['ids']) ?>人）</option>
<?php endforeach; ?>
                        </select>
                        <input type="hidden" name="class_id" id="class_id_add" value="0">
                        <span style="color:#5a7fa8;font-size:12px">选班级后自动勾选全部成员，仍可手动增删</span>
                    </div>
                    <input type="text" placeholder="搜索姓名/手机号" oninput="filterPick('stuList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="stuList" style="max-height:150px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($students as $s): ?>
                            <label class="pick-item" data-key="<?= xclean($s['name']) ?> <?= xclean($s['phone']) ?> <?= xclean($s['level']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="student_id[]" value="<?= (int)$s['id'] ?>" <?= $presetStudent===(int)$s['id']?'checked':'' ?> onchange="updatePreview()">
                                <?= xclean($s['name']) ?><?= $s['level'] !== '' ? '·' . xclean($s['level']) : '' ?>（<?= xclean($s['phone']) ?>，剩余<?= (int)$s['remain_lesson'] ?>课时）
                            </label>
                        <?php endforeach; ?>
                        <?php if (!$students): ?><div style="color:#999;padding:4px">暂无在职学员</div><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>教练</label>
                <div class="ctrl">
                    <input type="text" placeholder="搜索教练姓名" oninput="filterPick('coachList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="coachList" style="max-height:120px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($coaches as $c): ?>
                            <label class="pick-item" data-key="<?= xclean($c['name']) ?> <?= coach_job_text((int)$c['job_type']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="coach_id[]" value="<?= (int)$c['id'] ?>" <?= ($makeupInfo && in_array((int)$c['id'], sched_id_list($makeupInfo, 'coach_ids', 'coach_id'), true)) ? 'checked' : '' ?> onchange="updatePreview()">
                                <?= xclean($c['name']) ?><?= (int)$c['job_type'] > 0 ? '·' . xclean(coach_job_text((int)$c['job_type'])) : '' ?>
                            </label>
                        <?php endforeach; ?>
                        <?php if (!$coaches): ?><div style="color:#999;padding:4px">暂无在职教练</div><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>场地</label>
                <div class="ctrl"><select name="court_id" id="court_id" required>
                    <option value="">请选择场地</option>
                    <?php foreach ($pdo->query("SELECT id,name FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC") as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= ($makeupInfo && (int)$makeupInfo['court_id'] === (int)$c['id']) ? 'selected' : '' ?>><?= xclean($c['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>课程</label>
                <div class="ctrl"><select name="course_id" id="course_id" required>
                    <option value="">请选择课程</option>
                    <?php foreach ($pdo->query("SELECT id,name,type,price FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY name ASC") as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= ($makeupInfo && (int)$makeupInfo['course_id'] === (int)$c['id']) ? 'selected' : '' ?>><?= xclean($c['name']) ?> (<?= xclean($c['type']) ?> ¥<?= number_format($c['price'],2) ?>)</option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>开始时间</label>
                <div class="ctrl"><input type="text" name="start_time" id="start_time" required placeholder="2026-01-01 09:00:00" value="<?= date('Y-m-d 09:00:00') ?>"></div>
            </div>
            <div class="form-row">
                <label>结束时间</label>
                <div class="ctrl"><input type="text" name="end_time" id="end_time" required placeholder="2026-01-01 10:00:00" value="<?= date('Y-m-d 10:00:00') ?>"></div>
            </div>
            <?php
            // 教练可排时段速查（v13）：折叠展示，排课选人前先看一眼谁这个时间真的有空
            $availRows = $pdo->query("SELECT a.*, c.name AS cname FROM coach_avail a
                                      LEFT JOIN coach c ON c.id = a.coach_id
                                      WHERE a.kind=1 AND c.status=1
                                      ORDER BY a.coach_id ASC, a.weekday ASC, a.start_time ASC")->fetchAll(PDO::FETCH_ASSOC);
            $offRows = $pdo->query("SELECT a.*, c.name AS cname FROM coach_avail a
                                    LEFT JOIN coach c ON c.id = a.coach_id
                                    WHERE a.kind=2 AND a.day >= '" . date('Y-m-d') . "'
                                    ORDER BY a.day ASC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
            ?>
            <?php if ($availRows || $offRows): ?>
            <details style="margin:6px 0 10px;font-size:13px">
                <summary style="cursor:pointer;color:#555">教练可排时段速查（点击展开）</summary>
                <div style="background:#f7f7f7;border:1px solid #eee;padding:8px;margin-top:6px;max-height:180px;overflow:auto">
                    <?php
                    $byCoach = [];
                    foreach ($availRows as $a) { $byCoach[(string)$a['cname']][] = '周' . (int)$a['weekday'] . ' ' . substr((string)$a['start_time'], 0, 5) . '~' . substr((string)$a['end_time'], 0, 5); }
                    foreach ($byCoach as $nm => $list): ?>
                        <div><b><?= xclean($nm) ?></b>：<?= xclean(implode('、', $list)) ?></div>
                    <?php endforeach; ?>
                    <?php if ($offRows): ?>
                        <div style="margin-top:6px;color:#c62828"><b>近期不可排：</b>
                            <?php foreach ($offRows as $o): ?>
                                <?= xclean((string)$o['cname']) ?> <?= xclean(substr((string)$o['day'], 5)) ?><?= (string)$o['note'] !== '' ? '(' . xclean((string)$o['note']) . ')' : '' ?>；
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!$byCoach): ?><div style="color:#999">还没有教练登记每周可排时段（未登记视为不限制）。可到「教练可排时段」页维护。</div><?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
            <div class="form-row">
                <label>签到方式</label>
                <div class="ctrl"><select name="sign_mode" id="sign_mode">
                    <?php foreach (att_mode_options() as $mv => $ml): ?>
                        <option value="<?= (int)$mv ?>" <?= att_sign_mode([]) === $mv ? 'selected' : '' ?>><?= xclean($ml) ?></option>
                    <?php endforeach; ?>
                </select>
                <span style="color:#999;font-size:12px">学员自助签到只能按该方式（教练点名不受限）</span></div>
            </div>
            <div class="form-row">
                <label>一键签到</label>
                <div class="ctrl"><select name="direct_sign" id="direct_sign">
                    <option value="<?= (int)ATT_DIRECT_OFF ?>" selected>不允许（默认：学员须扫码或输签到码）</option>
                    <option value="<?= (int)ATT_DIRECT_ON ?>">允许（学员端点一下即可签到）</option>
                </select>
                <span style="color:#999;font-size:12px">⚠️ 改成「允许」后，本节课的二维码与签到码对学员就不再是必需的</span></div>
            </div>
            <div class="form-row">
                <label>备注</label>
                <div class="ctrl"><textarea name="remark" maxlength="200"></textarea></div>
            </div>
            <div class="form-row">
                <label>批量周期排课</label>
                <div class="ctrl">
                    <label><input type="checkbox" name="batch" value="1" onchange="updatePreview()"> 启用周期排课</label>
                    <input type="number" name="repeat_weeks" min="1" max="20" value="4" style="width:60px;display:inline-block" onchange="updatePreview()" oninput="updatePreview()">
                    <span style="color:#999;font-size:12px">周数（每周同一时段各建一轮）</span>
                </div>
            </div>
            <div id="comboPreview" style="margin:0 0 8px 0;padding:6px 8px;background:#e3f2fd;color:#0d47a1;font-size:13px"></div>
            <div class="conflict-hint msg warn" style="display:none;margin-bottom:8px"></div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <button type="button" class="gray" onclick="closeAddModal()">取消</button></div>
            </div>
        </form>
    </div>
</div>

<script>
// 班级成员映射（服务端注入）：选班级时一键勾选成员
window.CLASS_MAP = <?= json_encode($classMap, JSON_UNESCAPED_UNICODE) ?>;
// 班级一键选人：勾选该班全部成员，并记下 class_id（选「手动」则清空勾选与 class_id）
function applyClass(sel, listId) {
    var cid = parseInt(sel.value, 10) || 0;
    var box = sel.parentNode.querySelector('input[name="class_id"]');
    if (box) box.value = String(cid);
    var list = document.getElementById(listId);
    if (!list) return;
    var checks = list.querySelectorAll('input[type="checkbox"][name="student_id[]"]');
    var entry = (window.CLASS_MAP && window.CLASS_MAP[cid]) || null;
    var ids = (entry && entry.ids) || [];   // CLASS_MAP[cid] 是 {name, ids} 对象，取 .ids 才是成员数组
    for (var i = 0; i < checks.length; i++) {
        checks[i].checked = cid > 0 ? (ids.indexOf(parseInt(checks[i].value, 10)) !== -1) : false;
    }
    if (typeof updatePreview === 'function') updatePreview();
}

function openAddModal() {
    document.getElementById('addModal').classList.add('show');
    updatePreview();
}
function closeAddModal() {
    document.getElementById('addModal').classList.remove('show');
}
// 多选列表关键字过滤
function filterPick(listId, kw) {
    kw = String(kw || '').trim().toLowerCase();
    var items = document.querySelectorAll('#' + listId + ' .pick-item');
    for (var i = 0; i < items.length; i++) {
        var key = (items[i].getAttribute('data-key') || '').toLowerCase();
        items[i].style.display = (!kw || key.indexOf(kw) >= 0) ? '' : 'none';
    }
}
function pickedCount(name) {
    return document.querySelectorAll('input[name="' + name + '"]:checked').length;
}
// 校验 datetime 字符串：格式正确 + 日期真实存在（拒绝 2026-09-31、25:00 等）
function isValidDateTime(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(s);
    if (!m) return false;
    if (+m[4] > 23 || +m[5] > 59 || +m[6] > 59) return false;
    var d = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]);
    return d.getFullYear() === +m[1] && d.getMonth() === +m[2] - 1 && d.getDate() === +m[3];
}
// 组合预览：教练数 × 学员数（× 周数）
function updatePreview() {
    var c = pickedCount('coach_id[]'), s = pickedCount('student_id[]');
    var weeks = 1;
    var box = document.querySelector('#addModal input[name="batch"]');
    if (box && box.checked) {
        weeks = parseInt(document.querySelector('#addModal input[name="repeat_weeks"]').value, 10) || 1;
        if (weeks < 1) weeks = 1; if (weeks > 20) weeks = 20;
    }
    var el = document.getElementById('comboPreview');
    if (el) el.innerHTML = '将生成 <b>' + weeks + '</b> 条排课记录（每条承载 ' + c + ' 位教练与 ' + s + ' 名学员' + (weeks > 1 ? '，按周共 ' + weeks + ' 轮' : '') + '）';
}
function checkSchedule() {
    var s = pickedCount('student_id[]');
    var c = pickedCount('coach_id[]');
    var tid = document.getElementById('court_id').value;
    var crid = document.getElementById('course_id').value;
    var st = document.getElementById('start_time').value.trim();
    var et = document.getElementById('end_time').value.trim();
    if (s < 1) { alert('请至少选择一名学员'); return false; }
    if (c < 1) { alert('请至少选择一名教练'); return false; }
    if (!tid || !crid) { alert('请选择场地/课程'); return false; }
    if (!isValidDateTime(st)) { alert('开始时间格式应为 YYYY-MM-DD HH:MM:SS，且必须是真实存在的日期时间'); return false; }
    if (!isValidDateTime(et)) { alert('结束时间格式应为 YYYY-MM-DD HH:MM:SS，且必须是真实存在的日期时间'); return false; }
    if (et <= st) { alert('结束时间必须大于开始时间'); return false; }
    // 注意：weeks 原来只在 updatePreview() 里作为局部变量存在，
    // 这里直接引用会抛 ReferenceError，导致这一句确认弹窗【永远不会执行】。
    // 现在就地按表单值重算一次。
    var weeks = 1;
    var modal = document.getElementById('addModal');
    var box = modal ? modal.querySelector('input[name="batch"]') : null;
    if (box && box.checked) {
        var wEl = modal.querySelector('input[name="repeat_weeks"]');
        weeks = parseInt(wEl ? wEl.value : '1', 10) || 1;
        if (weeks < 1) weeks = 1;
        if (weeks > 20) weeks = 20;
    }
    if (!confirm('确认创建 ' + weeks + ' 条排课记录（每条含 ' + c + ' 位教练、' + s + ' 名学员）？')) return false;
    return true;
}

/* ---------- 排课冲突实时预检 ----------
   服务端在保存时一定会拦截（admin/schedule_do.php），这里只是把「为什么会被拦」
   提前显示出来，避免管理员反复提交试错。表单里所有相关字段变化时都会重新查询。 */
function scheduleConflictCheck(form) {
    if (!form) return;
    var hint = form.querySelector('.conflict-hint');
    if (!hint) return;

    var stEl = form.querySelector('input[name="start_time"]');
    var etEl = form.querySelector('input[name="end_time"]');
    var ctEl = form.querySelector('select[name="court_id"]');
    var tokEl = form.querySelector('input[name="csrf_token"]');
    var idEl = form.querySelector('input[name="id"]');
    if (!stEl || !etEl || !ctEl) return;
    var st = stEl.value.trim(), et = etEl.value.trim();
    if (!isValidDateTime(st) || !isValidDateTime(et) || et <= st) { hint.style.display = 'none'; return; }

    var picked = form.querySelectorAll('input[name="coach_id[]"]:checked');
    var used = pickedCount('coach_id[]');
    if (used < 1) { hint.style.display = 'none'; return; }

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?= site_url('admin/ajax_check_conflict.php') ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4 || xhr.status !== 200) return;
        var r;
        try { r = JSON.parse(xhr.responseText); } catch (e) { return; }
        if (!r || r.code !== 0) return;
        if (r.conflicts > 0 || r.maintain) {
            var msgs = [];
            if (r.maintain) msgs.push('所选时段处于场地维护期，无法排课');
            if (r.conflicts > 0) msgs.push('时间冲突：' + r.text);
            hint.innerHTML = '⚠ ' + msgs.join('；');
            hint.style.display = 'block';
        } else {
            hint.style.display = 'none';
        }
    };
    var body = 'csrf_token=' + encodeURIComponent(tokEl ? tokEl.value : '')
             + '&start_time=' + encodeURIComponent(st)
             + '&end_time=' + encodeURIComponent(et)
             + '&court_id=' + encodeURIComponent(ctEl.value)
             + '&exclude_id=' + encodeURIComponent(idEl ? idEl.value : '0');
    for (var i = 0; i < picked.length; i++) {
        body += '&coach_id[]=' + encodeURIComponent(picked[i].value);
    }
    xhr.send(body);
}
document.addEventListener('change', function (e) {
    var f = e.target && e.target.form;
    if (f && /schedule_do\.php/.test(f.getAttribute('action') || '')) scheduleConflictCheck(f);
});
document.addEventListener('input', function (e) {
    var t = e.target;
    if (!t || !t.form || !/^(start_time|end_time)$/.test(t.name || '')) return;
    if (/schedule_do\.php/.test(t.form.getAttribute('action') || '')) scheduleConflictCheck(t.form);
});
<?php if ($autoOpenAdd): ?>openAddModal();<?php endif; ?>
</script>
<?php require __DIR__ . '/footer.php'; ?>
