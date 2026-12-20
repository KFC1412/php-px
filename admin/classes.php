<?php
// 班级管理：把一组学员编排成可复用的班级，排课时一键展开成员
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/table_guard.php';
// 兜底：线上库若「版本号到位但班级表缺失」，会 PDO 异常导致整页白屏；这里按需自愈补建
if (!table_guard_ensure(['class_group', 'class_member'])) {
    echo '<div class="card"><h2>班级管理暂不可用</h2><div class="msg err">'
        . '数据库缺少班级相关数据表且自动修复失败。请联系管理员确认数据库完整性（lib/schema.php 的 class_group / class_member 建表语句）。</div></div>';
    require __DIR__ . '/footer.php';
    exit;
}
$pdo = db();
$act = v_get('act', 'list', false);
$id  = v_get_int('id');

// ---------- 详情视图 ----------
if ($act === 'view' && $id > 0) {
    $st = $pdo->prepare("SELECT * FROM class_group WHERE id=? AND deleted_at=''");
    $st->execute([$id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { echo msg_raw('班级不存在或已删除', 'err'); require __DIR__ . '/footer.php'; exit; }

    // 成员
    $members = $pdo->prepare("SELECT s.id,s.name,s.phone,s.level FROM class_member m
        JOIN student s ON s.id=m.student_id WHERE m.class_id=? AND IFNULL(s.deleted_at,'')='' ORDER BY m.id");
    $members->execute([$id]);
    $members = $members->fetchAll(PDO::FETCH_ASSOC);

    // 课程与教练名
    $courseName = $pdo->prepare("SELECT name FROM course WHERE id=?"); $courseName->execute([(int)$g['course_id']]); $courseName = (string)$courseName->fetchColumn();
    $coachName  = $pdo->prepare("SELECT name FROM coach WHERE id=?");  $coachName->execute([(int)$g['coach_id']]);  $coachName  = (string)$coachName->fetchColumn();

    // 班级课与出勤统计（口径与 admin/report.php 一致：attendance.status IN (1,2) 算出勤）
    $qSched = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE class_id=?");
    $qSched->execute([$id]);
    $schedCnt = (int)$qSched->fetchColumn();
    $qAtt = $pdo->prepare("SELECT COUNT(*) FROM attendance a JOIN schedule s ON a.schedule_id=s.id WHERE s.class_id=? AND a.status IN (1,2)");
    $qAtt->execute([$id]);
    $attArrive = (int)$qAtt->fetchColumn();
    // 应到人次 = 班级课数 × 成员数（历史快照，成员变动后为近似值，仅供参考）
    $attShould = $schedCnt * count($members);
    $attRate = $attShould > 0 ? min(100, round($attArrive / $attShould * 100, 1)) : null;
    ?>
    <div class="card">
        <h2>班级详情：<?= xclean($g['name']) ?> <a class="more" href="<?= site_url('admin/classes.php') ?>">返回列表 ›</a></h2>
        <?= msg_html('admin.classes') ?>
        <div style="color:#646a73;font-size:13px;line-height:2;margin-bottom:12px">
            课程：<?= xclean($courseName ?: '不限') ?>　·　默认教练：<?= xclean($coachName ?: '不限') ?>　·　级别：<?= xclean($g['level'] ?: '—') ?>　·　容量：<?= (int)$g['capacity'] > 0 ? (int)$g['capacity'] . ' 人' : '不限' ?><br>
            备注：<?= xclean($g['remark'] ?: '—') ?>
        </div>
        <h3>成员（<?= count($members) ?> 人）</h3>
        <?php if (!$members): ?>
            <p style="color:#8a9099">暂无成员，点右上角「编辑」添加。</p>
        <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <thead><tr><th>ID</th><th>姓名</th><th>手机</th><th>级别</th></tr></thead>
            <tbody>
            <?php foreach ($members as $m): ?>
                <tr><td><?= (int)$m['id'] ?></td><td><?= xclean($m['name']) ?></td><td><?= xclean($m['phone']) ?></td><td><?= xclean($m['level'] ?: '—') ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
        <div style="margin-top:16px;padding:12px 14px;background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;font-size:13px;color:#1f2329;line-height:2">
            <b>班级课概览</b>　累计排课 <b style="color:#1565c0"><?= $schedCnt ?></b> 节　·
            出勤 <b style="color:#2e7d32"><?= $attArrive ?></b> 人次 / 应到约 <?= $attShould ?> 人次　·
            出勤率 <b style="color:#ef6c00"><?= $attRate === null ? '—' : $attRate . '%' ?></b>
            <div style="color:#8a9099;font-size:12px">应到人次按「历史班级课数 × 当前成员数」估算，成员中途变动后为近似值，仅供快速参考；精确口径见经营报表。</div>
        </div>
        <p style="margin-top:14px"><a href="<?= site_url('admin/classes.php?act=edit&id=' . (int)$g['id']) ?>" class="btn">编辑班级 / 成员</a></p>
    </div>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}

// ---------- 新增 / 编辑 ----------
if ($act === 'add' || $act === 'edit') {
    $g = ['name'=>'','course_id'=>0,'coach_id'=>0,'level'=>'','capacity'=>0,'status'=>1,'remark'=>''];
    $curMembers = [];
    if ($act === 'edit' && $id > 0) {
        $st = $pdo->prepare("SELECT * FROM class_group WHERE id=? AND deleted_at=''");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo msg_raw('班级不存在或已删除', 'err'); require __DIR__ . '/footer.php'; exit; }
        $g = $row;
        $ms = $pdo->prepare("SELECT student_id FROM class_member WHERE class_id=?");
        $ms->execute([$id]);
        $curMembers = array_map('intval', array_column($ms->fetchAll(PDO::FETCH_ASSOC), 'student_id'));
    }
    $courses = $pdo->query("SELECT id,name FROM course ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $coaches = $pdo->query("SELECT id,name FROM coach WHERE status=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $students = $pdo->query("SELECT id,name,phone,level FROM student WHERE status=1 AND IFNULL(deleted_at,'')='' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="card">
        <h2><?= $act === 'add' ? '新增班级' : '编辑班级' ?></h2>
        <?= msg_html('admin.classes') ?>
        <form action="<?= site_url('admin/classes_do.php') ?>" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= $act === 'add' ? 'add' : 'edit' ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <div class="form-row"><label>班级名称</label><div class="ctrl"><input type="text" name="name" maxlength="40" required value="<?= xclean($g['name']) ?>" placeholder="如：周六上午初级班"></div></div>
            <div class="form-row"><label>关联课程</label><div class="ctrl"><select name="course_id">
                <option value="0">不限</option>
                <?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$g['course_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= xclean($c['name']) ?></option><?php endforeach; ?>
            </select></div></div>
            <div class="form-row"><label>默认教练</label><div class="ctrl"><select name="coach_id">
                <option value="0">不限（排课时再定）</option>
                <?php foreach ($coaches as $co): ?><option value="<?= (int)$co['id'] ?>" <?= (int)$g['coach_id'] === (int)$co['id'] ? 'selected' : '' ?>><?= xclean($co['name']) ?></option><?php endforeach; ?>
            </select></div></div>
            <div class="form-row"><label>级别标签</label><div class="ctrl"><input type="text" name="level" maxlength="30" value="<?= xclean($g['level']) ?>" placeholder="如：初级 / 提高"></div></div>
            <div class="form-row"><label>人数上限</label><div class="ctrl"><input type="number" name="capacity" min="0" max="999" value="<?= (int)$g['capacity'] ?>"><span style="color:#8a9099;font-size:12px"> 0 = 不限</span></div></div>
            <div class="form-row"><label>状态</label><div class="ctrl"><select name="status">
                <option value="1" <?= (int)$g['status'] === 1 ? 'selected' : '' ?>>启用</option>
                <option value="0" <?= (int)$g['status'] === 0 ? 'selected' : '' ?>>停用</option>
            </select></div></div>
            <div class="form-row"><label>备注</label><div class="ctrl"><input type="text" name="remark" maxlength="200" value="<?= xclean($g['remark']) ?>"></div></div>
            <div class="form-row"><label>班级成员</label><div class="ctrl">
                <div style="max-height:240px;overflow:auto;border:1px solid #e5e8eb;border-radius:6px;padding:8px">
                <?php if (!$students): ?>暂无学员<?php endif; ?>
                <?php foreach ($students as $s): ?>
                    <label style="display:inline-block;margin:3px 12px 3px 0;font-weight:normal;white-space:nowrap">
                        <input type="checkbox" name="student_ids[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $curMembers, true) ? 'checked' : '' ?>>
                        <?= xclean($s['name']) ?><?= $s['level'] ? '（' . xclean($s['level']) . '）' : '' ?>
                    </label>
                <?php endforeach; ?>
                </div>
                <div style="color:#8a9099;font-size:12px;margin-top:4px">可多选，一个学员也可同时在多个班。保存后成员会自动同步到班级课。</div>
            </div></div>
            <div class="form-row"><label></label><div class="ctrl"><button type="submit" class="btn">保存</button> <a href="<?= site_url('admin/classes.php') ?>">取消</a></div></div>
        </form>
    </div>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}

// ---------- 列表 ----------
$rows = $pdo->query("SELECT g.*,
    (SELECT COUNT(*) FROM class_member m WHERE m.class_id=g.id) member_cnt,
    (SELECT COUNT(*) FROM schedule s WHERE s.class_id=g.id) sched_cnt
    FROM class_group g WHERE g.deleted_at='' ORDER BY g.status DESC, g.id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="card">
    <h2>班级管理 <a class="more" href="<?= site_url('admin/classes.php?act=add') ?>">＋ 新增班级</a></h2>
    <?= msg_html('admin.classes') ?>
    <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#646a73;line-height:1.9">
        <b style="color:#1f2329">班级用途</b>：把一组学员编排成班级后，排课时可直接「从班级选择」，一键把全部成员带入一节课；班级课会保留 class_id，便于批量改期/取消与出勤统计。
    </div>
    <div class="table-wrap"><table class="grid">
        <thead><tr><th>ID</th><th>班级名称</th><th>课程</th><th>默认教练</th><th>级别</th><th>成员</th><th>排课</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <?php
            $cn = $pdo->prepare("SELECT name FROM course WHERE id=?"); $cn->execute([(int)$r['course_id']]); $cn = (string)$cn->fetchColumn();
            $co = $pdo->prepare("SELECT name FROM coach WHERE id=?");  $co->execute([(int)$r['coach_id']]);  $co = (string)$co->fetchColumn();
            ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><a href="<?= site_url('admin/classes.php?act=view&id=' . (int)$r['id']) ?>"><?= xclean($r['name']) ?></a></td>
                <td><?= xclean($cn ?: '—') ?></td>
                <td><?= xclean($co ?: '—') ?></td>
                <td><?= xclean($r['level'] ?: '—') ?></td>
                <td><?= (int)$r['member_cnt'] ?> 人</td>
                <td><?= (int)$r['sched_cnt'] ?> 节</td>
                <td><?= (int)$r['status'] === 1 ? '<span style="color:#0a8f2a">启用</span>' : '<span style="color:#d93026">停用</span>' ?></td>
                <td>
                    <a href="<?= site_url('admin/classes.php?act=view&id=' . (int)$r['id']) ?>">详情</a> ·
                    <a href="<?= site_url('admin/classes.php?act=edit&id=' . (int)$r['id']) ?>">编辑</a> ·
                    <a href="<?= site_url('admin/classes_do.php?act=del&id=' . (int)$r['id'] . '&t=' . csrf_token()) ?>"
                       onclick="return confirm('确认删除班级「<?= xclean($r['name']) ?>」？已有班级课不受影响。')">删除</a>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="9" style="text-align:center;color:#8a9099">暂无班级，点右上角「新增班级」开始编排。</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
