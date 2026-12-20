<?php
// 学员成长档案（管理员）：体测 + 技术等级 + 评语，含进步曲线（纯内联 SVG，不引任何图表库）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/eval.php';
$pdo = db();
$pageTitle = '成长档案';

$sid = (int)($_GET['student_id'] ?? 0);
$editId = (int)($_GET['edit'] ?? 0);
$openForm = ($_GET['act'] ?? '') === 'new' || $editId > 0;

$students = $pdo->query("SELECT id,name,phone,level FROM student WHERE deleted_at='' ORDER BY name ASC")->fetchAll();
$coaches  = $pdo->query("SELECT id,name FROM coach WHERE deleted_at='' ORDER BY name ASC")->fetchAll();

$editing = ['id' => 0, 'student_id' => $sid, 'eval_date' => date('Y-m-d'), 'height' => 0, 'weight' => 0,
            'grip' => 0, 'jump' => 0, 'shuttle' => 0, 'tech' => '', 'comment' => '', 'coach_id' => 0, 'photos' => ''];
if ($editId > 0) {
    $st = $pdo->prepare("SELECT * FROM student_eval WHERE id=? AND deleted_at=''");
    $st->execute([$editId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) { $editing = $row; $sid = (int)$row['student_id']; }
}

$list = $sid > 0 ? eval_list($pdo, $sid, false) : [];
$trend = $sid > 0 ? eval_trend($pdo, $sid) : [];
$techTrend = $sid > 0 ? eval_tech_trend($pdo, $sid) : [];
$stuName = '';
foreach ($students as $s) { if ((int)$s['id'] === $sid) { $stuName = $s['name']; break; } }

/** 画一条迷你折线（宽 260 高 60），点用圆圈，横轴为日期 */
function eval_spark(array $pts, string $unit): string {
    $n = count($pts);
    if ($n === 0) return '<div class="muted">无数据</div>';
    $vals = array_map(function ($p) { return (float)$p[1]; }, $pts);
    $min = min($vals); $max = max($vals);
    $span = $max - $min;
    if ($span <= 0) $span = max(1, $max * 0.1);
    $w = 260; $h = 60; $pad = 8;
    $coords = [];
    foreach ($pts as $i => $p) {
        $x = $n === 1 ? $w / 2 : $pad + ($w - 2 * $pad) * $i / ($n - 1);
        $y = $h - $pad - ($h - 2 * $pad) * (((float)$p[1] - $min) / $span);
        $coords[] = [round($x, 1), round($y, 1), $p[0], (float)$p[1]];
    }
    $poly = implode(' ', array_map(function ($c) { return $c[0] . ',' . $c[1]; }, $coords));
    $dots = '';
    foreach ($coords as $c) {
        $dots .= '<circle cx="' . $c[0] . '" cy="' . $c[1] . '" r="2.5" fill="#1e88e5"><title>' . xclean($c[2]) . '：' . $c[3] . $unit . '</title></circle>';
    }
    $last = $coords[count($coords) - 1];
    return '<svg width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" style="vertical-align:middle">'
        . '<polyline points="' . $poly . '" fill="none" stroke="#1e88e5" stroke-width="1.5"/>' . $dots
        . '<text x="' . $last[0] . '" y="' . max(10, $last[1] - 6) . '" font-size="10" fill="#333" text-anchor="middle">'
        . $last[3] . $unit . '</text></svg>';
}
?>
<div class="card">
    <h2>学员成长档案</h2>
<?= msg_html('eval') ?>
    <div class="msg info">
        记录体测数值与技术等级，自动生成进步曲线。数据来源：教练体测或管理员录入；学员与家长在各自端可查看（只读）。<br>
        单张照片 ≤ 20KB（系统自动压缩并重命名），仅本人及家长、教练、管理员可见。
    </div>

    <form method="get" class="filter-bar" style="margin-bottom:10px">
        <label>选择学员</label>
        <select name="student_id" onchange="this.form.submit()" style="width:auto;display:inline-block">
            <option value="">— 请选择 —</option>
            <?php foreach ($students as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= $sid === (int)$s['id'] ? 'selected' : '' ?>>
                    <?= xclean($s['name']) ?>（<?= xclean($s['phone']) ?>）
                </option>
            <?php endforeach; ?>
        </select>
        <a class="btn small" href="<?= site_url('admin/student_eval.php?act=new' . ($sid > 0 ? '&student_id=' . $sid : '')) ?>">新增评估</a>
    </form>

    <?php if ($openForm): ?>
    <div style="border:1px solid #ddd;padding:10px;margin-bottom:12px;background:#fafafa">
        <form action="<?= site_url('admin/student_eval_do.php') ?>" method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="save">
            <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
            <div class="form-row">
                <label>学员</label>
                <div class="ctrl"><select name="student_id" required>
                    <option value="">请选择</option>
                    <?php foreach ($students as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= (int)$editing['student_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= xclean($s['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>评估日期</label>
                <div class="ctrl"><input type="date" name="eval_date" required value="<?= xclean($editing['eval_date']) ?>" max="<?= date('Y-m-d') ?>"></div>
            </div>
            <div class="form-row">
                <label>体测</label>
                <div class="ctrl">
                    身高 <input type="number" step="0.1" min="0" max="250" name="height" value="<?= xclean($editing['height']) ?>" style="width:80px;display:inline-block"> cm　
                    体重 <input type="number" step="0.1" min="0" max="200" name="weight" value="<?= xclean($editing['weight']) ?>" style="width:80px;display:inline-block"> kg　
                    握力 <input type="number" step="0.1" min="0" max="120" name="grip" value="<?= xclean($editing['grip']) ?>" style="width:80px;display:inline-block"> kg<br>
                    立定跳远 <input type="number" step="0.1" min="0" max="400" name="jump" value="<?= xclean($editing['jump']) ?>" style="width:80px;display:inline-block"> cm　
                    往返跑 <input type="number" step="0.01" min="0" max="120" name="shuttle" value="<?= xclean($editing['shuttle']) ?>" style="width:80px;display:inline-block"> 秒（越小越好）
                    <div style="color:#888;font-size:12px;margin-top:4px">填 0 表示本次未测该项目，曲线不会出现 0 值断点。</div>
                </div>
            </div>
            <div class="form-row">
                <label>技术等级</label>
                <div class="ctrl">
                    <?php $tw = eval_tech($editing['tech']); ?>
                    <?php foreach (eval_tech_items() as $item): ?>
                        <span style="display:inline-block;min-width:150px;margin-bottom:4px"><?= xclean($item) ?>
                            <select name="tech[<?= xclean($item) ?>]" style="width:auto;display:inline-block">
                                <option value="">—</option>
                                <?php foreach (['A', 'B', 'C', 'D'] as $g): ?>
                                    <option value="<?= $g ?>" <?= ($tw[$item] ?? '') === $g ? 'selected' : '' ?>><?= eval_grade_label($g) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="form-row">
                <label>关联点评</label>
                <div class="ctrl">
                    <?php
                    // 只有新增时才让选：同一节课的观察从点评带过来，省得教练把课堂记录再写一遍
                    $rvList = [];
                    if ((int)$editing['id'] === 0 && $sid > 0) {
                        $q = $pdo->prepare("SELECT id, content, created_at FROM lesson_review
                                            WHERE student_id=? AND status=1 AND deleted_at=''
                                            ORDER BY id DESC LIMIT 20");
                        $q->execute([$sid]);
                        $rvList = $q->fetchAll(PDO::FETCH_ASSOC);
                    }
                    ?>
                    <?php if ($rvList): ?>
                        <select name="source_review_id" style="width:auto;display:inline-block">
                            <option value="0">— 不关联 —</option>
                            <?php foreach ($rvList as $rv): ?>
                                <option value="<?= (int)$rv['id'] ?>"><?= xclean(substr((string)$rv['created_at'], 0, 10)) ?> · <?= xclean(mb_substr((string)$rv['content'], 0, 24)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div style="color:#888;font-size:12px">选了之后，这条档案会标注来自哪节课的点评，方便对照「点评说了什么、体测有没有印证」；评语仍需自己写。</div>
                    <?php else: ?>
                        <span class="muted">暂无可用点评（该学员还没有已发布的课后点评，或正在编辑已有记录）</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="form-row">
                <label>教练评语</label>
                <div class="ctrl"><textarea name="comment" maxlength="1000" rows="3"><?= xclean($editing['comment']) ?></textarea></div>
            </div>
            <div class="form-row">
                <label>现场照片</label>
                <div class="ctrl"><input type="file" name="photo" accept="image/*">
                    <div style="color:#888;font-size:12px">可选，单张；系统会压缩到 20KB 以内。已有：<?= $editing['photos'] !== '' ? xclean($editing['photos']) : '无' ?></div>
                </div>
            </div>
            <div class="form-row">
                <label>执行教练</label>
                <div class="ctrl"><select name="coach_id">
                    <option value="0">— 不指定 —</option>
                    <?php foreach ($coaches as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)$editing['coach_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= xclean($c['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                    <a class="btn gray" href="<?= site_url('admin/student_eval.php?student_id=' . $sid) ?>">取消</a></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($sid <= 0): ?>
        <div style="color:#999;padding:20px;text-align:center">请先在上方选择一名学员</div>
    <?php else: ?>
        <h3 style="margin-top:14px"><?= xclean($stuName) ?> · 进步曲线</h3>
        <?php if (!$trend): ?>
            <div style="color:#999;padding:10px">暂无体测数据，先新增一条评估。</div>
        <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:110px">指标</th><th>趋势（横轴=评估日期）</th><th style="width:200px">最近 3 次</th></tr>
            <?php foreach ($trend as $t): $pts = array_slice($t['points'], -3); ?>
            <tr>
                <td><?= xclean($t['label']) ?>（<?= xclean($t['unit']) ?>）</td>
                <td><?= eval_spark($t['points'], $t['unit']) ?></td>
                <td>
                    <?php foreach ($pts as $p): ?>
                        <div><?= xclean($p[0]) ?>：<b><?= $p[1] ?></b><?= xclean($t['unit']) ?></div>
                    <?php endforeach; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>

        <?php if ($techTrend): ?>
        <h3 style="margin-top:16px">技术等级变化</h3>
        <div class="table-wrap"><table class="grid">
            <tr><th>考核项</th><th>变化</th><th style="width:110px">结论</th></tr>
            <?php foreach ($techTrend as $item => $hist): ?>
            <tr>
                <td><?= xclean($item) ?></td>
                <td><?php foreach ($hist as $h): ?><span class="badge <?= $h[1] === 'A' ? 'green' : ($h[1] === 'D' ? 'red' : 'blue') ?>" style="margin-right:4px"><?= xclean($h[0]) ?> <?= xclean($h[1]) ?></span><?php endforeach; ?></td>
                <td><?= xclean(eval_tech_delta($hist)) ?: '—' ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>

        <h3 style="margin-top:16px">评估记录（<?= count($list) ?> 条）</h3>
        <div class="table-wrap"><table class="grid">
            <tr><th>日期</th><th>身高</th><th>体重</th><th>握力</th><th>跳远</th><th>往返跑</th><th>技术等级</th><th>评语</th><th>教练</th><th>操作</th></tr>
            <?php if (!$list): ?><tr><td colspan="10" style="color:#999;text-align:center">暂无记录</td></tr>
            <?php else: foreach ($list as $r): $t = eval_tech($r['tech']); ?>
            <tr>
                <td><?= xclean($r['eval_date']) ?></td>
                <td><?= $r['height'] > 0 ? $r['height'] : '—' ?></td>
                <td><?= $r['weight'] > 0 ? $r['weight'] : '—' ?></td>
                <td><?= $r['grip'] > 0 ? $r['grip'] : '—' ?></td>
                <td><?= $r['jump'] > 0 ? $r['jump'] : '—' ?></td>
                <td><?= $r['shuttle'] > 0 ? $r['shuttle'] : '—' ?></td>
                <td><?php foreach ($t as $k => $g): ?><span class="badge blue"><?= xclean($k) ?>:<?= xclean($g) ?></span> <?php endforeach; ?><?= !$t ? '—' : '' ?></td>
                <td><?= xclean(mb_substr((string)$r['comment'], 0, 30)) ?><?= mb_strlen((string)$r['comment']) > 30 ? '…' : '' ?></td>
                <td><?= xclean((string)$r['coach_name']) ?: '—' ?></td>
                <td>
                    <a class="btn small" href="<?= site_url('admin/student_eval.php?student_id=' . $sid . '&edit=' . (int)$r['id']) ?>">编辑</a>
                    <a class="btn small red" href="<?= site_url('admin/student_eval_do.php?act=del&id=' . (int)$r['id'] . '&csrf_token=' . csrf_token()) ?>"
                       onclick="return confirm('移入回收站？（30 天内可恢复）')">删除</a>
                </td>
            </tr>
            <?php endforeach; endif; ?>
        </table></div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>