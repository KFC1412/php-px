<?php
// 学员异常 / 伤病记录（v13 新增）
// 登记（哪节课、哪位教练、什么情况、现场怎么处理）+ 家长确认状态
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/injury.php';
$pdo = db();
$admin = current_admin();

$stuFilter = (int)($_GET['student_id'] ?? 0);
$ackFilter = isset($_GET['ack']) && $_GET['ack'] !== '' ? (int)$_GET['ack'] : -1;
$rows = injury_list($pdo, $stuFilter, $ackFilter);

$students = $pdo->query("SELECT id,name,phone FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
$coaches  = $pdo->query("SELECT id,name FROM coach WHERE status=1 ORDER BY name ASC")->fetchAll();

// 该学员最近的排课（登记时可选是哪节课）
$schedOpts = [];
if ($stuFilter > 0) {
    $st = $pdo->prepare("SELECT id, start_time FROM schedule
                         WHERE status IN (0,1,4) AND (student_id=? OR (',' || REPLACE(student_ids,' ','') || ',') LIKE ?)
                         ORDER BY start_time DESC LIMIT 30");
    $st->execute([$stuFilter, '%,' . $stuFilter . ',%']);
    $schedOpts = $st->fetchAll(PDO::FETCH_ASSOC);
}
?>
<div class="card">
    <h2>学员异常 / 伤病记录</h2>
    <?= msg_html('admin.injury') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/alert.php') ?>">流失预警</a>
        <a href="<?= site_url('admin/student.php') ?>">学员管理</a>
        <a href="<?= site_url('admin/index.php') ?>">仪表盘</a>
    </div>

    <div class="warn" style="margin-bottom:12px">
        这不是"记录一下"的表格：发生异常请<strong>当场登记</strong>，写清部位与处置，系统会立即给家长发通知。
        家长确认后本行变成「已确认」。真有争议时，这份带时间的原始记录比任何口头说明都有用。
    </div>

    <form method="post" action="<?= site_url('admin/injury_do.php') ?>" style="border:1px solid #ddd;padding:10px;background:#fafafa;margin-bottom:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add">
        <div class="form-row">
            <label>学员 *</label>
            <div class="ctrl">
                <select name="student_id" required onchange="location.href='<?= site_url('admin/injury.php') ?>?student_id='+this.value">
                    <option value="">请选择学员</option>
                    <?php foreach ($students as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= $stuFilter === (int)$s['id'] ? 'selected' : '' ?>><?= xclean($s['name']) ?>（<?= xclean($s['phone']) ?>）</option>
                    <?php endforeach; ?>
                </select>
                <span style="color:#999;font-size:12px">选择后本页刷新，可再挂到具体哪节课</span>
            </div>
        </div>
        <div class="form-row">
            <label>关联排课</label>
            <div class="ctrl"><select name="schedule_id">
                <option value="0">不关联（课外来馆/路上发生）</option>
                <?php foreach ($schedOpts as $o): ?><option value="<?= (int)$o['id'] ?>">#<?= (int)$o['id'] ?> · <?= xclean(mb_substr((string)$o['start_time'], 0, 16)) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>在场教练</label>
            <div class="ctrl"><select name="coach_id">
                <option value="0">未指定</option>
                <?php foreach ($coaches as $c): ?><option value="<?= (int)$c['id'] ?>"><?= xclean($c['name']) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>发生时间</label>
            <div class="ctrl"><input type="text" name="happen_at" value="<?= date('Y-m-d H:i') ?>" placeholder="2026-01-01 09:30" style="width:200px"></div>
        </div>
        <div class="form-row">
            <label>程度</label>
            <div class="ctrl"><select name="level">
                <option value="1">轻微（擦伤/磕碰，现场处理即可）</option>
                <option value="2">需就医（需送医或家长接走）</option>
                <option value="3">较严重（骨折/头部撞击等）</option>
            </select></div>
        </div>
        <div class="form-row">
            <label>情况描述 *</label>
            <div class="ctrl"><textarea name="detail" maxlength="1000" required placeholder="如：做后场高远球步伐时右脚踝内翻，当场倒地，右踝外侧轻度肿胀，无破皮"></textarea></div>
        </div>
        <div class="form-row">
            <label>现场处置</label>
            <div class="ctrl"><textarea name="handle" maxlength="500" placeholder="如：立即停止训练，冰敷 10 分钟，通知家长到馆接回，建议就医拍片"></textarea></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">登记并通知家长</button></div>
        </div>
    </form>

    <div class="btnbar" style="margin-bottom:8px">
        <a class="btn small <?= $ackFilter === -1 ? '' : 'gray' ?>" href="<?= site_url('admin/injury.php' . ($stuFilter ? '?student_id=' . $stuFilter : '')) ?>">全部</a>
        <a class="btn small <?= $ackFilter === 0 ? '' : 'gray' ?>" href="<?= site_url('admin/injury.php?ack=0' . ($stuFilter ? '&student_id=' . $stuFilter : '')) ?>">待家长确认（<?= injury_pending_count($pdo) ?>）</a>
        <a class="btn small <?= $ackFilter === 1 ? '' : 'gray' ?>" href="<?= site_url('admin/injury.php?ack=1' . ($stuFilter ? '&student_id=' . $stuFilter : '')) ?>">已确认</a>
    </div>

    <div class="table-wrap"><table class="grid">
        <tr><th>发生时间</th><th>学员</th><th>程度</th><th>情况</th><th>现场处置</th><th>教练</th><th>确认</th><th>操作</th></tr>
        <?php if (!$rows): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">暂无记录（这是好事）</td></tr>
        <?php else: foreach ($rows as $r):
            [$lt, $lb] = injury_level_meta((int)$r['level']); ?>
            <tr class="<?= (int)$r['ack_status'] === 0 ? 'hl-yellow' : '' ?>">
                <td><?= xclean(mb_substr((string)$r['happen_at'], 0, 16)) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$r['student_id']) ?>"><?= xclean((string)$r['stu_name']) ?></a></td>
                <td><span class="badge <?= $lb ?>"><?= $lt ?></span></td>
                <td style="max-width:260px;font-size:13px"><?= nl2br(xclean((string)$r['detail'])) ?></td>
                <td style="max-width:200px;font-size:13px;color:#555"><?= xclean((string)$r['handle']) ?></td>
                <td><?= xclean((string)$r['coach_name']) ?></td>
                <td>
                    <?php if ((int)$r['ack_status'] === 1): ?>
                        <span class="badge green">已确认</span>
                        <div style="font-size:12px;color:#888"><?= xclean((string)$r['ack_name']) ?> · <?= xclean(mb_substr((string)$r['ack_at'], 0, 16)) ?></div>
                        <?php if ((string)$r['ack_note'] !== ''): ?><div style="font-size:12px;color:#666"><?= xclean((string)$r['ack_note']) ?></div><?php endif; ?>
                    <?php else: ?>
                        <span class="badge orange">待确认</span>
                    <?php endif; ?>
                </td>
                <td style="min-width:190px">
                    <?php if ((int)$r['ack_status'] === 0): ?>
                        <details>
                            <summary class="small blue" style="cursor:pointer">代为确认</summary>
                            <form method="post" action="<?= site_url('admin/injury_do.php') ?>" style="margin-top:6px">
                                <?= csrf_field() ?>
                                <input type="hidden" name="act" value="ack">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <!-- 竖排 + 块级宽度：内联两行会被表格列宽挤成几像素，家长姓名根本看不清自己填了什么 -->
                                <input type="text" name="ack_name" placeholder="确认人（家长姓名）" required style="display:block;width:100%;box-sizing:border-box;margin-bottom:4px">
                                <input type="text" name="note" placeholder="家长意见（选填）" style="display:block;width:100%;box-sizing:border-box;margin-bottom:4px">
                                <button class="small" type="submit">确认</button>
                            </form>
                        </details>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div style="color:#888;font-size:12px;margin-top:6px">
        口径：待确认的记录会一直排在列表最前；「需就医」及以上程度建议当天再电话确认一次，并把家长意见填进确认备注。
        记录属于学员档案的一部分，删除只会被停用（保留审计价值）。
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>