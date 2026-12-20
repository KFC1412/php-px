<?php
// 学员我的课表 - 核心页面
// 列表+日历双视图，月度与状态筛选
// 每条排课：查看教练弹窗、课程详情弹窗、提交请假按钮
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/attendance.php';
$stu = current_student();
$pdo = db();

// 默认查询当前月，可按month=YYYY-MM筛选
$monthGet = $_GET['month'] ?? date('Y-m');
$statusGet = $_GET['status'] ?? '';
$mode = $_GET['mode'] ?? 'list';   // list=列表 / cal=日历

// 计算月份起止
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));

// 构造查询：按学员归属过滤（student_id 或 student_ids CSV 列），仅查询本人数据
$sql = "SELECT s.*, c.name AS course_name, c.`desc` AS course_desc, c.price,
               ct.name AS court_name, ct.type AS court_type
        FROM schedule s
        LEFT JOIN course c  ON s.course_id = c.id
        LEFT JOIN court ct  ON s.court_id   = ct.id
        WHERE (s.student_id = ? OR (',' || s.student_ids || ',') LIKE ?) AND s.start_time BETWEEN ? AND ?";
$params = [$stu['id'], '%,' . $stu['id'] . ',%', $monthStart, $monthEnd];
if ($statusGet !== '' && in_array($statusGet, ['0','1','2','3','4'], true)) {
    $sql .= " AND s.status = ?";
    $params[] = $statusGet;
}
$sql .= " ORDER BY s.start_time ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

$statusText = [0=>'待上课',1=>'已上完',2=>'请假待审',3=>'已取消',4=>'上课中'];
$statusBadge = [0=>'orange',1=>'green',2=>'blue',3=>'gray',4=>'red'];

// 操作结果提示（请假提交/失败等回跳信息）

// 本人对这些排课的请假状态（学员级请假：多人班级中只影响本人，不影响其他学员）
$leaveMap = sched_leave_map($pdo, array_column($list, 'id'), (int)$stu['id']);
$leaveText  = [0 => '请假待审', 1 => '已请假', 2 => '请假驳回'];
$leaveBadge = [0 => 'blue', 1 => 'gray', 2 => 'red'];
// 是否允许再次提交请假：无待审/已通过记录时才显示按钮（被驳回可重新申请）
$canLeave = function ($scheduleId) use ($leaveMap) {
    return !isset($leaveMap[$scheduleId]) || (int)$leaveMap[$scheduleId] === 2;
};

// 本人的考勤记录（一次性批量取）：schedule_id => row
$attMap = [];
if ($list) {
    $ids = implode(',', array_map(function ($x) { return (int)$x['id']; }, $list));
    $aq = $pdo->prepare("SELECT schedule_id,status,sign_at FROM attendance WHERE student_id=? AND schedule_id IN ($ids)");
    $aq->execute([(int)$stu['id']]);
    foreach ($aq->fetchAll() as $r) { $attMap[(int)$r['schedule_id']] = $r; }
}
// 是否可自助签到：待上课/上课中、未签到、且在当前时间窗内
$canSign = function ($s) use ($attMap, $pdo) {
    if (!in_array((int)$s['status'], [0, 4], true)) return false;
    if (isset($attMap[(int)$s['id']])) return false;
    return att_window($pdo, $s)['ok'];
};

// 日历视图：按日期分组
$calData = [];
foreach ($list as $s) {
    $d = substr($s['start_time'], 0, 10);
    $calData[$d][] = $s;
}
?>
<div class="card">
    <h2>我的课表</h2>
<?= msg_html('student.my_schedule') ?>
    <!-- 相关页面 -->
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/index.php') ?>">首页</a>
        <a href="<?= site_url('student/scan.php') ?>">扫一扫签到</a>
        <a href="<?= site_url('student/my_finance.php') ?>">缴费/课时记录</a>
        <a href="<?= site_url('student/my_notice.php') ?>">站内通知</a>
        <a href="<?= site_url('student/my_schedule.php?status=0') ?>">只看待上课</a>
    </div>
    <?php
        // 本页二维码地址：带上当前筛选条件，扫码后看到的课表与电脑上一致
        $qrParams = array_filter(['month' => $monthGet, 'status' => $statusGet, 'mode' => $mode], function ($v) { return $v !== '' && $v !== 'list'; });
        $qrUrl = site_url('student/my_schedule.php' . ($qrParams ? '?' . http_build_query($qrParams) : ''));
    ?>
    <div class="btnbar">
        <a href="<?= site_url('student/scan.php') ?>" class="btn small">扫一扫签到</a>
        <button type="button" class="small gray" onclick="qrPage(<?= htmlspecialchars(json_encode('我的课表', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($qrUrl, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)">手机打开本页（二维码）</button>
        <a href="<?= site_url('student/ics.php') ?>" class="btn small gray" title="下载 .ics 文件，用手机/电脑日历打开即可订阅我的上课时间">导出到日历（.ics）</a>
    </div>
    <!-- 筛选条 -->
    <form method="get" style="margin-bottom:8px;">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <?php foreach ($statusText as $k => $v): ?>
                <option value="<?= $k ?>" <?= $statusGet===(string)$k?'selected':'' ?>><?= $v ?></option>
            <?php endforeach; ?>
        </select>
        <select name="mode" style="width:auto;display:inline-block">
            <option value="list" <?= $mode==='list'?'selected':'' ?>>列表视图</option>
            <option value="cal"  <?= $mode==='cal'?'selected':'' ?>>日历视图</option>
        </select>
        <button type="submit" class="small">查询</button>
        <a href="<?= site_url('student/my_schedule.php') ?>" class="btn small gray">重置</a>
    </form>
</div>

<?php if ($mode === 'list'): ?>
<!-- 列表视图 -->
<div class="card">
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>开始</th><th>结束</th><th>课程</th><th>教练</th><th>场地</th><th>状态</th><th>考勤</th><th style="width:240px">操作</th>
        </tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">本月份无课表记录</td></tr>
        <?php else: foreach ($list as $s): ?>
            <tr class="<?= $s['status']===0 && strtotime($s['start_time'])<=strtotime('+3 days')?'hl-yellow':'' ?>">
                <td><?= xclean($s['start_time']) ?></td>
                <td><?= xclean($s['end_time']) ?></td>
                <td><?= xclean($s['course_name']) ?></td>
                <td><?= sched_names_text(sched_names($pdo, sched_id_list($s, 'coach_ids', 'coach_id'), 'coach')) ?></td>
                <td><?= xclean($s['court_name']) ?></td>
                <td><span class="badge <?= $statusBadge[$s['status']] ?>"><?= $statusText[$s['status']] ?></span>
                    <?php if (isset($leaveMap[$s['id']])): ?>
                        <br><span class="badge <?= $leaveBadge[$leaveMap[$s['id']]] ?>"><?= $leaveText[$leaveMap[$s['id']]] ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (isset($attMap[$s['id']])): $am = att_status_meta((int)$attMap[$s['id']]['status']); ?>
                        <span class="badge <?= $am[1] ?>"><?= xclean($am[0]) ?></span>
                    <?php elseif ((int)$s['status'] === 3): ?>
                        <span style="color:#999">—</span>
                    <?php else: ?>
                        <span class="badge gray">未签到</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php foreach (sched_id_list($s, 'coach_ids', 'coach_id') as $cid): ?>
                        <button class="small" onclick="showCoach(<?= $cid ?>, <?= (int)$s['id'] ?>)">查看教练</button>
                    <?php endforeach; ?>
                    <button class="small gray" onclick="showCourse(<?= (int)$s['id'] ?>)">课程详情</button>
                    <?php if ($canSign($s)): ?>
                        <a href="<?= xclean(att_enter_url($s)) ?>" class="btn small"><?= xclean(att_enter_label($s)) ?></a>
                    <?php endif; ?>
                    <?php if ($s['status'] === 0 && $canLeave($s['id'])): ?>
                        <button class="small red" onclick="askLeave(<?= (int)$s['id'] ?>, '<?= xclean($s['start_time']) ?>')">请假</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php else: ?>
<!-- 日历视图：按日期分组 -->
<div class="card">
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:120px">日期</th><th>当日课程</th></tr>
        <?php if (!$calData): ?>
            <tr><td colspan="2" style="color:#999;text-align:center">本月无课程</td></tr>
        <?php else: foreach ($calData as $d => $arr): ?>
            <tr>
                <td class="nowrap"><strong><?= xclean($d) ?></strong></td>
                <td>
                    <?php foreach ($arr as $s): ?>
                        <div style="padding:4px;border-bottom:1px dashed #eee;">
                            <span class="badge <?= $statusBadge[$s['status']] ?>"><?= $statusText[$s['status']] ?></span>
                            <?= xclean(substr($s['start_time'],11,5)) ?>-<?= xclean(substr($s['end_time'],11,5)) ?>
                            <strong><?= xclean($s['course_name']) ?></strong>
                            <?php $coachNames = sched_names($pdo, sched_id_list($s, 'coach_ids', 'coach_id'), 'coach'); ?>
                            (<?= sched_names_text($coachNames) ?> @ <?= xclean($s['court_name']) ?>)
                            <?php if (isset($leaveMap[$s['id']])): ?>
                                <span class="badge <?= $leaveBadge[$leaveMap[$s['id']]] ?>"><?= $leaveText[$leaveMap[$s['id']]] ?></span>
                            <?php endif; ?>
                            <?php if (isset($attMap[$s['id']])): $am = att_status_meta((int)$attMap[$s['id']]['status']); ?>
                                <span class="badge <?= $am[1] ?>"><?= xclean($am[0]) ?></span>
                            <?php endif; ?>
                            <?php foreach (sched_id_list($s, 'coach_ids', 'coach_id') as $cid): ?>
                                <button class="small" onclick="showCoach(<?= $cid ?>, <?= (int)$s['id'] ?>)">教练</button>
                            <?php endforeach; ?>
                            <?php if ($canSign($s)): ?>
                                <a href="<?= xclean(att_enter_url($s)) ?>" class="btn small"><?= xclean(att_enter_label($s)) ?></a>
                            <?php endif; ?>
                            <?php if ($s['status'] === 0 && $canLeave($s['id'])): ?>
                                <button class="small red" onclick="askLeave(<?= (int)$s['id'] ?>, '<?= xclean($s['start_time']) ?>')">请假</button>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php endif; ?>

<!-- 教练弹窗：AJAX加载，接口校验权限 -->
<div class="modal-mask" id="coachModal" onclick="if(event.target===this)this.classList.remove('show')">
    <div class="modal-box">
        <span class="close" onclick="document.getElementById('coachModal').classList.remove('show')">×</span>
        <div id="coachBody">加载中...</div>
    </div>
</div>

<!-- 课程详情弹窗：直接从列表数据渲染 -->
<div class="modal-mask" id="courseModal" onclick="if(event.target===this)this.classList.remove('show')">
    <div class="modal-box">
        <span class="close" onclick="document.getElementById('courseModal').classList.remove('show')">×</span>
        <div id="courseBody">加载中...</div>
    </div>
</div>

<!-- 请假弹窗 -->
<div class="modal-mask" id="leaveModal" onclick="if(event.target===this)this.classList.remove('show')">
    <div class="modal-box">
        <span class="close" onclick="document.getElementById('leaveModal').classList.remove('show')">×</span>
        <h3>提交请假申请</h3>
        <div id="leaveInfo" style="margin-bottom:8px;color:#666"></div>
        <form id="leaveForm" action="<?= site_url('student/leave_apply_do.php') ?>" method="post" onsubmit="return checkLeave()">
            <?= csrf_field() ?>
            <input type="hidden" name="schedule_id" id="leaveSid">
            <input type="hidden" name="back_month" value="<?= xclean($monthGet) ?>">
            <input type="hidden" name="back_mode" value="<?= xclean($mode) ?>">
            <div class="form-row">
                <label>请假原因</label>
                <div class="ctrl"><textarea name="reason" id="leaveReason" maxlength="200" required style="min-height:80px" placeholder="请填写 5～200 个字，例如：身体不适需要休息"></textarea></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">提交申请</button>
                <button type="button" class="gray" onclick="document.getElementById('leaveModal').classList.remove('show')">取消</button></div>
            </div>
        </form>
    </div>
</div>

<script>
// 查看教练：AJAX调用ajax_get_coach.php，传入coach_id和schedule_id
// 接口会校验该教练是否真的属于当前学员本次排课，禁止越权查询任意coach_id
function showCoach(coachId, scheduleId) {
    var body = document.getElementById('coachBody');
    body.innerHTML = '加载中...';
    document.getElementById('coachModal').classList.add('show');
    // 携带CSRF token（从当前页面任意表单中读取）
    var token = document.querySelector('input[name=csrf_token]').value;
    fetch('<?= site_url('student/ajax_get_coach.php') ?>?coach_id=' + coachId + '&schedule_id=' + scheduleId, {
        headers: { 'X-CSRF-Token': token }
    })
    .then(function(r){ return r.json(); })
    .then(function(d){
        if (d.code !== 0) {
            body.innerHTML = '<div class="msg err">' + d.msg + '</div>';
            return;
        }
        var c = d.data;
        var html = '<h3>' + c.name + '</h3>';
        if (c.avatar) {
            html += '<div style="text-align:center;margin-bottom:8px"><img src="<?= site_url("") ?>' + c.avatar + '" style="max-width:160px;border:1px solid #ddd"></div>';
        }
        html += '<table class="grid">';
        // 联系方式：有手机号则给可拨号链接，方便学员课前临时沟通
        html += '<tr><th style="width:80px">联系方式</th><td>' +
                (c.phone
                    ? '<a href="tel:' + encodeURIComponent(c.phone) + '" title="点击拨号">' + c.phone + '</a> <span style="color:#999;font-size:12px">（点击可直接拨打）</span>'
                    : '<span style="color:#999">教练未填写</span>') +
                '</td></tr>';
        html += '<tr><th>擅长</th><td>' + c.skill + '</td></tr>';
        // 任职类型/级别：未设置时不渲染空行（后端统一给「未设置」/「—」）
        if (c.job && c.job !== '未设置') html += '<tr><th>任职类型</th><td>' + c.job + '</td></tr>';
        if (c.level && c.level !== '—') html += '<tr><th>级别</th><td>' + c.level + '</td></tr>';
        html += '<tr><th>简介</th><td>' + c.intro + '</td></tr></table>';
        body.innerHTML = html;
    })
    .catch(function(){ body.innerHTML = '<div class="msg err">加载失败</div>'; });
}

// 课程详情：使用列表内联数据
var courseMap = {};
<?php foreach ($list as $s): ?>
courseMap[<?= (int)$s['id'] ?>] = {
    name: '<?= xclean($s['course_name']) ?>',
    desc: '<?= xclean($s['course_desc']) ?>',
    price: '<?= number_format($s['price'], 2) ?>',
    court: '<?= xclean($s['court_name']) ?> (<?= xclean($s['court_type']) ?>)',
    start: '<?= xclean($s['start_time']) ?>',
    end: '<?= xclean($s['end_time']) ?>',
    remark: '<?= xclean($s['remark']) ?>'
};
<?php endforeach; ?>
function showCourse(sid) {
    var c = courseMap[sid];
    if (!c) { document.getElementById('courseBody').innerHTML = '<div class="msg err">课程数据不存在</div>'; }
    else {
        document.getElementById('courseBody').innerHTML =
            '<h3>' + c.name + '</h3>' +
            '<table class="grid">' +
            '<tr><th style="width:80px">上课时间</th><td>' + c.start + ' ~ ' + c.end + '</td></tr>' +
            '<tr><th>场地</th><td>' + c.court + '</td></tr>' +
            '<tr><th>价格</th><td>¥' + c.price + '</td></tr>' +
            '<tr><th>课程介绍</th><td>' + c.desc + '</td></tr>' +
            '<tr><th>备注</th><td>' + (c.remark || '无') + '</td></tr>' +
            '<tr><th>上课须知</th><td>请提前10分钟到达场地，自备球拍与运动服装，禁止穿皮鞋上课。</td></tr>' +
            '</table>';
    }
    document.getElementById('courseModal').classList.add('show');
}

// 请假弹窗
function askLeave(sid, startTime) {
    document.getElementById('leaveSid').value = sid;
    document.getElementById('leaveInfo').innerHTML = '排课ID：' + sid + '，开始时间：' + startTime;
    document.getElementById('leaveReason').value = '';
    document.getElementById('leaveModal').classList.add('show');
}
// 请假表单前端校验：原因 5～200 字
function checkLeave() {
    var r = document.getElementById('leaveReason').value.trim();
    if (r.length < 5) { alert('请假原因至少 5 个字，请补充说明'); return false; }
    if (r.length > 200) { alert('请假原因最多 200 个字'); return false; }
    return true;
}
</script>
<!-- 二维码：前端本地生成（static/js/qr-pack.js，合并包），不请求任何在线接口 -->
<script src="<?= site_url('static/js/qr-pack.js') ?>"></script>
<script>
function qrPage(title, url) {
    qrCode.modal(title, url, {
        tip: '扫码用手机打开本页（需登录本人账号）',
        filename: title,
        alt: title + '二维码'
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
