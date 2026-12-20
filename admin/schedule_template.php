<?php
// 批量排课模板 - 列表 + 新增/编辑（多选教练×多选学员）+ 按月份一键展开生成
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/schedule_template_lib.php';
$pdo = db();

$cd  = trim((string)($_GET['cd'] ?? ''));
if (mb_strlen($cd) > 800) $cd = mb_substr($cd, 0, 800) . '…';

$genMonth = trim((string)($_GET['gen_month'] ?? date('Y-m')));
if (!stpl_month_ok($genMonth)) $genMonth = date('Y-m');

$list = $pdo->query("SELECT * FROM schedule_template ORDER BY status DESC, id ASC")->fetchAll();

// 多选控件数据源（与排课页保持同一套 UI 模式，带级别/任职类型便于区分重名）
$students = $pdo->query("SELECT id,name,phone,remain_lesson,level FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
// v16：班级列表（含成员ID）——模板表单「从班级选择」一键勾选；编辑时带出当前模板的班级
$classRows = $pdo->query("SELECT g.id,g.name,
    (SELECT GROUP_CONCAT(m.student_id) FROM class_member m WHERE m.class_id=g.id) mids
    FROM class_group g WHERE g.deleted_at='' AND g.status=1 ORDER BY g.name ASC")->fetchAll(PDO::FETCH_ASSOC);
$classMap = [];
foreach ($classRows as $cr) {
    $classMap[(int)$cr['id']] = ['name' => $cr['name'], 'ids' => array_values(array_filter(array_map('intval', explode(',', (string)$cr['mids'])), fn($x) => $x > 0))];
}
$coaches  = $pdo->query("SELECT id,name,job_type FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
$courts   = $pdo->query("SELECT id,name FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
$courses  = $pdo->query("SELECT id,name,type,price FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();

// 供弹窗 JS 回填的模板数据（含已选教练/学员ID）
$tplJson = [];
foreach ($list as $t) {
    $tplJson[(int)$t['id']] = [
        'id'        => (int)$t['id'],
        'name'      => (string)$t['name'],
        'weekdays'  => stpl_wd_list((string)$t['weekdays']),
        'start_hm'  => (string)$t['start_hm'],
        'end_hm'    => (string)$t['end_hm'],
        'coach_ids' => sched_id_list($t, 'coach_ids', 'coach_id'),
        'stu_ids'   => sched_id_list($t, 'student_ids', 'student_id'),
        'class_id'  => (int)($t['class_id'] ?? 0),
        'court_id'  => (int)$t['court_id'],
        'course_id' => (int)$t['course_id'],
        'remark'    => (string)$t['remark'],
        'status'    => (int)$t['status'],
    ];
}

// 冲突原因明细（gen 回传，条目之间用 STPL_SEP 分隔；单条内部可能还有「；」连接的多条原因）
$cdList = [];
if ($cd !== '') { $cdList = array_filter(array_map('trim', explode(STPL_SEP, $cd))); }
?>
<div class="card">
    <h2>批量排课模板</h2>
<?= msg_html('admin.schedule_template') ?>
    <?php if ($cdList): ?>
        <div class="msg warn">具体原因：<?= xclean(implode(' ｜ ', array_slice($cdList, 0, 40))) ?><?= count($cdList) > 40 ? ' …（共 ' . count($cdList) . ' 条）' : '' ?></div>
    <?php endif; ?>

    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/schedule.php') ?>">排课管理</a>
        <a href="<?= site_url('admin/coach.php') ?>">教练管理</a>
        <a href="<?= site_url('admin/student.php') ?>">学员管理</a>
        <a href="<?= site_url('admin/court.php') ?>">场地管理</a>
        <a href="<?= site_url('admin/course.php') ?>">课程管理</a>
    </div>

    <div class="btnbar">
        <button type="button" onclick="openTplModal(0)">新增模板</button>
    </div>

    <!-- 一键生成 -->
    <form action="<?= site_url('admin/schedule_template_do.php') ?>" method="post" style="margin:8px 0;padding:8px;background:#f7f9fc;border:1px solid #e0e6ee">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="gen">
        <label style="display:inline-block;margin-right:8px">生成月份
            <input type="month" name="month" value="<?= xclean($genMonth) ?>" style="width:auto;display:inline-block" required>
        </label>
        <label style="display:inline-block;margin-right:8px">模板
            <select name="tpl_id" style="width:auto;display:inline-block">
                <option value="0">全部启用模板</option>
                <?php foreach ($list as $t): if ((int)$t['status'] !== 1) continue; ?>
                    <option value="<?= (int)$t['id'] ?>"><?= xclean($t['name']) ?>（<?= xclean(stpl_wd_text((string)$t['weekdays'])) ?> <?= xclean($t['start_hm']) ?>-<?= xclean($t['end_hm']) ?>）</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label style="display:inline-block;margin-right:8px">
            <input type="checkbox" name="skip_past" value="1" checked> 跳过今天之前的日期
        </label>
        <button type="submit" class="small" onclick="return confirm('确认按模板展开生成排课？已存在的「模板+日期」会自动跳过。')">一键生成排课</button>
    </form>

    <div class="table-wrap"><table class="grid">
        <tr>
            <th>ID</th><th>模板名称</th><th>上课星期</th><th>时段</th><th>教练</th><th>学员</th>
            <th>场地</th><th>课程</th><th>状态</th><th>操作</th>
        </tr>
        <?php if (!$list): ?>
            <tr><td colspan="10" style="color:#999;text-align:center">暂无排课模板，点上方「新增模板」创建固定班次</td></tr>
        <?php else: foreach ($list as $t): ?>
            <tr>
                <td><?= (int)$t['id'] ?></td>
                <td><?= xclean($t['name']) ?></td>
                <td><?= xclean(stpl_wd_text((string)$t['weekdays'])) ?></td>
                <td><?= xclean($t['start_hm']) ?> ~ <?= xclean($t['end_hm']) ?></td>
                <td><?= sched_names_links($pdo, sched_id_list($t, 'coach_ids', 'coach_id'), 'coach') ?></td>
                <td><?= sched_names_links($pdo, sched_id_list($t, 'student_ids', 'student_id'), 'student') ?></td>
                <td><?php if ((int)$t['court_id'] > 0): ?><a href="<?= site_url('admin/schedule.php?court_id=' . (int)$t['court_id']) ?>" title="看该场地的排课"><?= xclean((string)$pdo->query("SELECT name FROM court WHERE id=" . (int)$t['court_id'])->fetchColumn()) ?></a><?php else: ?>—<?php endif; ?></td>
                <td><?php if ((int)$t['course_id'] > 0): ?><a href="<?= site_url('admin/schedule.php?course_id=' . (int)$t['course_id']) ?>" title="看该课程的排课"><?= xclean((string)$pdo->query("SELECT name FROM course WHERE id=" . (int)$t['course_id'])->fetchColumn()) ?></a><?php else: ?>—<?php endif; ?></td>
                <td><span class="badge <?= (int)$t['status'] === 1 ? 'green' : 'gray' ?>"><?= (int)$t['status'] === 1 ? '启用' : '停用' ?></span></td>
                <td>
                    <form action="<?= site_url('admin/schedule_template_do.php') ?>" method="post" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="gen">
                        <input type="hidden" name="tpl_id" value="<?= (int)$t['id'] ?>">
                        <input type="hidden" name="month" value="<?= xclean($genMonth) ?>">
                        <input type="hidden" name="skip_past" value="1">
                        <button class="small" type="submit">生成 <?= xclean($genMonth) ?></button>
                    </form>
                    <button class="small" type="button" onclick="openTplModal(<?= (int)$t['id'] ?>)">编辑</button>
                    <a href="<?= site_url('admin/schedule_template_do.php?act=toggle&id=' . (int)$t['id'] . '&csrf_token=' . csrf_token()) ?>" class="btn small gray"><?= (int)$t['status'] === 1 ? '停用' : '启用' ?></a>
                    <a href="<?= site_url('admin/schedule_template_do.php?act=del&id=' . (int)$t['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认删除该模板？已生成的排课记录不会被删除。')" class="btn small red">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <div class="stat-foot">说明：模板只描述「固定班次」，不会自动扣课时；生成的排课状态为「待上课」，课时在「标记已上完」时才消耗。
        同一模板同一天只会生成一条（重复点击「生成」会自动跳过）。</div>
</div>

<!-- ============ 模板新增/编辑弹窗 ============ -->
<div class="modal-mask" id="tplModal" onclick="if(event.target===this)closeTplModal()">
    <div class="modal-box">
        <span class="close" onclick="closeTplModal()">×</span>
        <h3 id="tplModalTitle">新增排课模板</h3>
        <form action="<?= site_url('admin/schedule_template_do.php') ?>" method="post" onsubmit="return checkTplForm()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="save">
            <input type="hidden" name="id" id="tpl_id" value="0">

            <div class="form-row">
                <label>模板名称</label>
                <div class="ctrl"><input type="text" name="name" id="tpl_name" maxlength="50" required placeholder="如「周二四六晚班」"></div>
            </div>
            <div class="form-row">
                <label>上课星期</label>
                <div class="ctrl" id="wdBox">
                    <?php foreach ([1=>'周一',2=>'周二',3=>'周三',4=>'周四',5=>'周五',6=>'周六',7=>'周日'] as $w => $wn): ?>
                        <label class="pick-item" style="display:inline-block;margin-right:10px;cursor:pointer">
                            <input type="checkbox" name="weekdays[]" value="<?= $w ?>"> <?= $wn ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="form-row">
                <label>上课时段</label>
                <div class="ctrl">
                    <input type="time" name="start_hm" id="tpl_start" required style="width:auto;display:inline-block" value="09:00">
                    ~
                    <input type="time" name="end_hm" id="tpl_end" required style="width:auto;display:inline-block" value="10:00">
                    <span style="color:#999;font-size:12px">（每天同一时段）</span>
                </div>
            </div>
            <div class="form-row">
                <label>学员（可多选）</label>
                <div class="ctrl">
                    <div style="margin-bottom:8px;padding:6px 8px;background:#eef6ff;border:1px solid #cfe0f5;border-radius:6px">
                        <label style="font-weight:normal;margin:0 8px 0 0">从班级选择：</label>
                        <select id="tplClassSel" onchange="applyClass(this, 'tplStuList')" style="max-width:220px">
                            <option value="0">— 手动勾选学员 —</option>
                            <?php foreach ($classMap as $cid => $cm): ?>
                            <option value="<?= $cid ?>"><?= xclean($cm['name']) ?>（<?= count($cm['ids']) ?>人）</option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="class_id" id="tplClassId" value="0">
                        <span style="color:#5a7fa8;font-size:12px">选班级后自动勾选成员，仍可手动增删</span>
                    </div>
                    <input type="text" placeholder="搜索姓名/手机号" oninput="filterPick('tplStuList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="tplStuList" style="max-height:150px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($students as $s): ?>
                            <label class="pick-item" data-key="<?= xclean($s['name']) ?> <?= xclean($s['phone']) ?> <?= xclean($s['level']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="student_id[]" value="<?= (int)$s['id'] ?>">
                                <?= xclean($s['name']) ?><?= $s['level'] !== '' ? '·' . xclean($s['level']) : '' ?>（<?= xclean($s['phone']) ?>，剩余<?= (int)$s['remain_lesson'] ?>课时）
                            </label>
                        <?php endforeach; ?>
                        <?php if (!$students): ?><div style="color:#999;padding:4px">暂无在职学员</div><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>教练（可多选）</label>
                <div class="ctrl">
                    <input type="text" placeholder="搜索教练姓名" oninput="filterPick('tplCoachList', this.value)" style="width:100%;margin-bottom:4px">
                    <div id="tplCoachList" style="max-height:120px;overflow-y:auto;border:1px solid #ddd;padding:4px;background:#fafafa">
                        <?php foreach ($coaches as $c): ?>
                            <label class="pick-item" data-key="<?= xclean($c['name']) ?> <?= coach_job_text((int)$c['job_type']) ?>" style="display:block;padding:3px 4px;cursor:pointer">
                                <input type="checkbox" name="coach_id[]" value="<?= (int)$c['id'] ?>">
                                <?= xclean($c['name']) ?><?= (int)$c['job_type'] > 0 ? '·' . xclean(coach_job_text((int)$c['job_type'])) : '' ?>
                            </label>
                        <?php endforeach; ?>
                        <?php if (!$coaches): ?><div style="color:#999;padding:4px">暂无在职教练</div><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>场地</label>
                <div class="ctrl"><select name="court_id" id="tpl_court" required>
                    <option value="">请选择场地</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= xclean($c['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>课程</label>
                <div class="ctrl"><select name="course_id" id="tpl_course" required>
                    <option value="">请选择课程</option>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= xclean($c['name']) ?> (<?= xclean($c['type']) ?> ¥<?= number_format($c['price'], 2) ?>)</option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>备注</label>
                <div class="ctrl"><textarea name="remark" id="tpl_remark" maxlength="200" placeholder="会写入每条生成的排课备注"></textarea></div>
            </div>
            <div class="form-row">
                <label>状态</label>
                <div class="ctrl"><select name="status" id="tpl_status" style="width:auto">
                    <option value="1">启用</option>
                    <option value="0">停用</option>
                </select></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <button type="button" class="gray" onclick="closeTplModal()">取消</button></div>
            </div>
        </form>
    </div>
</div>

<script>
var TPL_DATA = <?= json_encode($tplJson, JSON_UNESCAPED_UNICODE) ?>;
// v16：班级成员映射 + 一键选人（模板弹窗用 tplStuList / tplClassId）
window.CLASS_MAP = <?= json_encode($classMap, JSON_UNESCAPED_UNICODE) ?>;
function applyClass(sel, listId) {
    var cid = parseInt(sel.value, 10) || 0;
    var box = document.getElementById('tplClassId');
    if (box) box.value = String(cid);
    var list = document.getElementById(listId);
    if (!list) return;
    var checks = list.querySelectorAll('input[type="checkbox"][name="student_id[]"]');
    var entry = (window.CLASS_MAP && window.CLASS_MAP[cid]) || null;
    var ids = (entry && entry.ids) || [];   // CLASS_MAP[cid] 是 {name, ids} 对象，取 .ids 才是成员数组
    for (var i = 0; i < checks.length; i++) {
        checks[i].checked = cid > 0 ? (ids.indexOf(parseInt(checks[i].value, 10)) !== -1) : false;
    }
}

function openTplModal(id) {
    var d = TPL_DATA[id] || null;
    document.getElementById('tpl_id').value = id || 0;
    document.getElementById('tplModalTitle').textContent = d ? ('编辑模板 #' + id + ' · ' + d.name) : '新增排课模板';
    var f = document.querySelector('#tplModal form');
    f.querySelector('#tpl_name').value  = d ? d.name : '';
    f.querySelector('#tpl_start').value = d ? d.start_hm : '09:00';
    f.querySelector('#tpl_end').value   = d ? d.end_hm : '10:00';
    f.querySelector('#tpl_court').value = d ? String(d.court_id) : '';
    f.querySelector('#tpl_course').value = d ? String(d.course_id) : '';
    f.querySelector('#tpl_remark').value = d ? d.remark : '';
    f.querySelector('#tpl_status').value = d ? String(d.status) : '1';
    // 星期
    var wds = d ? d.weekdays : [];
    var boxes = f.querySelectorAll('#wdBox input[name="weekdays[]"]');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = wds.indexOf(parseInt(boxes[i].value, 10)) >= 0;
    // 教练 / 学员
    var cs = d ? d.coach_ids : [];
    var cbs = f.querySelectorAll('input[name="coach_id[]"]');
    for (var j = 0; j < cbs.length; j++) cbs[j].checked = cs.indexOf(parseInt(cbs[j].value, 10)) >= 0;
    var ss = d ? d.stu_ids : [];
    var sbs = f.querySelectorAll('input[name="student_id[]"]');
    for (var k = 0; k < sbs.length; k++) sbs[k].checked = ss.indexOf(parseInt(sbs[k].value, 10)) >= 0;
    // 班级回填：有 class_id 则选中对应下拉；否则设为手动
    var classSel = document.getElementById('tplClassSel');
    var classId  = d ? (d.class_id || 0) : 0;
    if (classSel) classSel.value = String(classId);
    var classHidden = document.getElementById('tplClassId');
    if (classHidden) classHidden.value = String(classId);
    document.getElementById('tplModal').classList.add('show');
}
function closeTplModal() { document.getElementById('tplModal').classList.remove('show'); }

function filterPick(listId, kw) {
    kw = String(kw || '').trim().toLowerCase();
    var items = document.querySelectorAll('#' + listId + ' .pick-item');
    for (var i = 0; i < items.length; i++) {
        var key = (items[i].getAttribute('data-key') || '').toLowerCase();
        items[i].style.display = (!kw || key.indexOf(kw) >= 0) ? '' : 'none';
    }
}
function checkTplForm() {
    var f = document.querySelector('#tplModal form');
    if (!f.name.value.trim()) { alert('请填写模板名称'); return false; }
    if (!f.querySelectorAll('#wdBox input[name="weekdays[]"]:checked').length) { alert('请至少选择一个上课星期'); return false; }
    var st = f.querySelector('#tpl_start').value, et = f.querySelector('#tpl_end').value;
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(st) || !/^([01]\d|2[0-3]):[0-5]\d$/.test(et)) { alert('时段格式应为 HH:MM'); return false; }
    if (et <= st) { alert('下课时刻必须晚于上课时刻'); return false; }
    if (!f.querySelectorAll('input[name="student_id[]"]:checked').length) { alert('请至少选择一名学员'); return false; }
    if (!f.querySelectorAll('input[name="coach_id[]"]:checked').length) { alert('请至少选择一名教练'); return false; }
    if (!f.querySelector('#tpl_court').value || !f.querySelector('#tpl_course').value) { alert('请选择场地与课程'); return false; }
    return true;
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
