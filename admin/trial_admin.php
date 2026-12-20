<?php
// 管理员体验课预约管理（含转化漏斗：预约 → 到访 → 成交，按来源渠道统计）
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 状态/漏斗动作统一在输出 HTML 前处理（header() 必须在输出前）
if ($act === 'status' && (int)($_GET['id'] ?? 0) > 0) {
    csrf_check_get();
    $id = (int)$_GET['id'];
    $v = (int)($_GET['v'] ?? 0);
    if (in_array($v, [0, 1, 2], true)) {
        $pdo->prepare("UPDATE trial_book SET status=? WHERE id=?")->execute([$v, $id]);
        log_operation('体验预约状态', '预约ID=' . $id . ' 状态=' . $v);
    }
    header('Location: ' . site_url('admin/trial_admin.php?msg=ok'));
    exit;
}

if ($act === 'visit' && (int)($_GET['id'] ?? 0) > 0) {
    csrf_check_get();
    $id = (int)$_GET['id'];
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE trial_book SET visit_at=?, status=1 WHERE id=? AND visit_at=''")->execute([$now, $id]);
    log_operation('体验课到访', '预约ID=' . $id . ' 到访时间=' . $now);
    header('Location: ' . site_url('admin/trial_admin.php?msg=visitok'));
    exit;
}

if ($act === 'convert' && (int)($_GET['id'] ?? 0) > 0) {
    csrf_check_get();
    $id = (int)$_GET['id'];
    $sid = (int)($_GET['student_id'] ?? 0);
    $now = date('Y-m-d H:i:s');
    // 成交必须落到具体学员：没有学员就统计不出「体验 → 报名」的真实转化
    if ($sid <= 0) {
        header('Location: ' . site_url('admin/trial_admin.php?msg=nosut'));
        exit;
    }
    $chk = $pdo->prepare("SELECT id FROM student WHERE id=? AND deleted_at=''");
    $chk->execute([$sid]);
    if (!$chk->fetchColumn()) {
        header('Location: ' . site_url('admin/trial_admin.php?msg=nosut'));
        exit;
    }
    // 首次成交才写 convert_at；已成交的再次点击不覆盖时间（时间点不可重写）
    $pdo->prepare("UPDATE trial_book SET convert_at=CASE WHEN convert_at='' THEN ? ELSE convert_at END,
                   student_id=CASE WHEN student_id=0 THEN ? ELSE student_id END, status=2 WHERE id=?")
        ->execute([$now, $sid, $id]);
    log_operation('体验课成交', '预约ID=' . $id . ' 学员ID=' . $sid . ' 成交时间=' . $now);
    header('Location: ' . site_url('admin/trial_admin.php?msg=convertok'));
    exit;
}

if ($act === 'edit' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $id = v_post_int('id');
    $src = mb_substr(v_post('source'), 0, 20);
    $note = mb_substr(v_post('follow_note'), 0, 500);
    $owner = mb_substr(v_post('owner'), 0, 30);
    $old = $pdo->prepare("SELECT source, follow_note, owner FROM trial_book WHERE id=?");
    $old->execute([$id]);
    $o = $old->fetch(PDO::FETCH_ASSOC) ?: [];
    $pdo->prepare("UPDATE trial_book SET source=?, follow_note=?, owner=? WHERE id=?")->execute([$src, $note, $owner, $id]);
    log_operation('体验预约跟进', '预约ID=' . $id . ' 渠道=' . $src . ' 跟进人=' . $owner, 'trial_book:' . $id, $o,
        ['source' => $src, 'follow_note' => $note, 'owner' => $owner]);
    header('Location: ' . site_url('admin/trial_admin.php?msg=ok'));
    exit;
}

require __DIR__ . '/header.php';

$list = $pdo->prepare("SELECT tb.*, cr.name AS course_name, s.name AS stu_name
                       FROM trial_book tb
                       LEFT JOIN course cr ON tb.course_id = cr.id
                       LEFT JOIN student s ON tb.student_id = s.id
                       WHERE tb.deleted_at=''
                       ORDER BY tb.status ASC, tb.id DESC");
$list->execute();
$list = $list->fetchAll(PDO::FETCH_ASSOC);
$students = $pdo->query("SELECT id,name,phone FROM student WHERE deleted_at='' ORDER BY name ASC")->fetchAll();

$statusMap = [0 => '未联系', 1 => '已到访/已联系', 2 => '已成交'];
$statusCls = [0 => 'orange', 1 => 'blue', 2 => 'green'];

// 漏斗统计
$tot = count($list);
$visited = 0; $converted = 0; $bySrc = [];
foreach ($list as $t) {
    if ((string)$t['visit_at'] !== '') $visited++;
    if ((string)$t['convert_at'] !== '') $converted++;
    $src = (string)$t['source'] !== '' ? (string)$t['source'] : '未标注';
    if (!isset($bySrc[$src])) $bySrc[$src] = ['t' => 0, 'v' => 0, 'c' => 0];
    $bySrc[$src]['t']++;
    if ((string)$t['visit_at'] !== '') $bySrc[$src]['v']++;
    if ((string)$t['convert_at'] !== '') $bySrc[$src]['c']++;
}
arsort($bySrc);
$editId = (int)($_GET['edit'] ?? 0);
$editing = null;
foreach ($list as $t) { if ((int)$t['id'] === $editId) { $editing = $t; break; } }
?>
<div class="card">
    <h2>体验课预约与转化</h2>
<?= msg_html('admin.trial_admin') ?>
    <div class="msg info">
        漏斗：<b>预约</b>（官网/地推提交）→ <b>到访</b>（实际来了才点，别提前点）→ <b>成交</b>（必须落到具体学员）。
        来源渠道是后面算获客成本的唯一依据，别留空。
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:25%"><div class="stat-box"><div class="num"><?= $tot ?></div><div class="lbl">预约总数</div></div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box blue"><div class="num"><?= $visited ?></div><div class="lbl">已到访</div></div>
            <div class="stat-foot"><?= $tot > 0 ? round($visited / $tot * 100, 1) : 0 ?>% 到访率</div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box green"><div class="num"><?= $converted ?></div><div class="lbl">已成交</div></div>
            <div class="stat-foot"><?= $visited > 0 ? round($converted / $visited * 100, 1) : 0 ?>% 到访成交率</div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box orange"><div class="num"><?= $tot > 0 ? round($converted / $tot * 100, 1) : 0 ?>%</div><div class="lbl">总转化率</div></div></div>
    </div>

    <?php if ($bySrc): ?>
    <h3>按渠道</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>渠道</th><th>预约</th><th>到访</th><th>成交</th><th>到访率</th><th>成交率</th></tr>
        <?php foreach ($bySrc as $src => $v): ?>
        <tr>
            <td><?= xclean((string)$src) ?></td>
            <td><?= (int)$v['t'] ?></td>
            <td><?= (int)$v['v'] ?></td>
            <td><?= (int)$v['c'] ?></td>
            <td><?= $v['t'] > 0 ? round($v['v'] / $v['t'] * 100, 1) : 0 ?>%</td>
            <td><?= $v['v'] > 0 ? round($v['c'] / $v['v'] * 100, 1) : 0 ?>%</td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if ($editing): ?>
    <div style="border:1px solid #ddd;padding:10px;margin-top:12px;background:#fafafa">
        <form action="<?= site_url('admin/trial_admin.php?act=edit') ?>" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
            <div class="form-row"><label>渠道</label><div class="ctrl">
                <select name="source">
                    <?php foreach (['', '地推', '转介绍', '朋友圈', '搜索', '抖音', '路过门店', '其他'] as $o): ?>
                        <option value="<?= xclean($o) ?>" <?= (string)$editing['source'] === $o ? 'selected' : '' ?>><?= $o === '' ? '— 未标注 —' : xclean($o) ?></option>
                    <?php endforeach; ?>
                </select></div></div>
            <div class="form-row"><label>跟进人</label><div class="ctrl">
                <input type="text" name="owner" maxlength="30" value="<?= xclean((string)$editing['owner']) ?>"></div></div>
            <div class="form-row"><label>跟进记录</label><div class="ctrl">
                <textarea name="follow_note" rows="2" maxlength="500"><?= xclean((string)$editing['follow_note']) ?></textarea></div></div>
            <div class="form-row"><label></label><div class="ctrl"><button type="submit">保存</button>
                <a class="btn gray" href="<?= site_url('admin/trial_admin.php') ?>">取消</a></div></div>
        </form>
    </div>
    <?php endif; ?>

    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>姓名</th><th>手机号</th><th>课程</th><th>期望时间</th><th>渠道</th><th>到访</th><th>成交</th><th>状态</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="10" style="color:#999;text-align:center">暂无预约</td></tr>
        <?php else: foreach ($list as $t): ?>
            <tr>
                <td><?= (int)$t['id'] ?></td>
                <td><?= xclean((string)$t['name']) ?></td>
                <td><?= xclean((string)$t['phone']) ?></td>
                <td><?= xclean((string)($t['course_name'] ?: '不限')) ?></td>
                <td><?= xclean((string)$t['book_time']) ?></td>
                <td><?= xclean((string)$t['source']) ?: '<span class="muted">未标注</span>' ?></td>
                <td><?= (string)$t['visit_at'] !== '' ? '<span class="badge blue">' . xclean(substr((string)$t['visit_at'], 0, 10)) . '</span>' : '—' ?></td>
                <td><?= (string)$t['convert_at'] !== '' ? '<span class="badge green">' . xclean((string)($t['stu_name'] ?? '')) . '</span>' : '—' ?></td>
                <td><span class="badge <?= $statusCls[(int)$t['status']] ?? 'gray' ?>"><?= $statusMap[(int)$t['status']] ?? '?' ?></span></td>
                <td>
                    <?php if ((string)$t['visit_at'] === ''): ?>
                        <a class="btn small" href="<?= site_url('admin/trial_admin.php?act=visit&id=' . (int)$t['id'] . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('确认该学员已实际到访？')">标记到访</a>
                    <?php endif; ?>
                    <?php if ((string)$t['convert_at'] === ''): ?>
                        <form action="<?= site_url('admin/trial_admin.php') ?>" method="get" style="display:inline-block">
                            <input type="hidden" name="act" value="convert">
                            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                            <select name="student_id" style="width:auto;display:inline-block;font-size:12px">
                                <option value="0">选学员…</option>
                                <?php foreach ($students as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>"><?= xclean((string)$s['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="small">成交</button>
                        </form>
                        <a class="btn small" href="<?= site_url('admin/student.php?act=add&trial=' . (int)$t['id']) ?>"
                           title="该体验者还不是学员：先登记档案，成交状态与合同会自动接上">新学员成交</a>
                    <?php endif; ?>
                    <a class="btn small gray" href="<?= site_url('admin/trial_admin.php?edit=' . (int)$t['id']) ?>">跟进</a>
                    <a class="btn small red" href="<?= site_url('admin/recycle_do.php?act=del&table=trial_book&id=' . (int)$t['id'] . '&csrf_token=' . csrf_token()) ?>"
                       onclick="return confirm('移入回收站？')">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>