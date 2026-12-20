<?php
// 回收站：软删记录的查看 / 恢复 / 彻底清理
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/trash.php';
$pdo = db();
$pageTitle = '回收站';

$tableF = (string)($_GET['table'] ?? '');
$counts = trash_counts($pdo);
$total = array_sum($counts);
$list = trash_list($pdo, $tableF, 300);
$map = trash_tables();
?>
<div class="card">
    <h2>回收站</h2>
<?= msg_html('admin.recycle') ?>
    <div class="msg info">
        删除改为「移入回收站」：记录只是打了标记，可以随时恢复。<b>仅主数据与内容</b>做软删；
        课时流水、财务流水、考勤属于账目凭证，仍走真删并由各自流程冲正 —— 否则学员课时余额就再也算不准了。<br>
        保留期默认 30 天，「彻底清理」会真删超过保留期的记录，且不可恢复。删除前会先检查业务占用（未完成排课 / 未签合同）。
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:30%"><div class="stat-box orange"><div class="num"><?= $total ?></div><div class="lbl">回收站记录总数</div></div></div>
        <?php $i = 0; foreach ($counts as $t => $n): if ($n <= 0 || $i >= 2) continue; $i++; ?>
        <div class="stat-cell" style="width:35%"><div class="stat-box"><div class="num"><?= $n ?></div><div class="lbl"><?= xclean($map[$t]['label']) ?></div></div>
            <div class="stat-foot"><a href="<?= site_url('admin/recycle.php?table=' . $t) ?>">只看这一类</a></div></div>
        <?php endforeach; ?>
    </div>

    <div class="btnbar">
        <a class="btn gray small" href="<?= site_url('admin/recycle.php') ?>">全部（<?= $total ?>）</a>
        <?php foreach ($map as $t => $m): if ($counts[$t] <= 0) continue; ?>
            <a class="btn small <?= $tableF === $t ? '' : 'gray' ?>" href="<?= site_url('admin/recycle.php?table=' . $t) ?>"><?= xclean($m['label']) ?>（<?= $counts[$t] ?>）</a>
        <?php endforeach; ?>
        <form method="post" action="<?= site_url('admin/recycle_do.php') ?>" style="display:inline-block;margin-left:10px"
              onsubmit="return confirm('彻底删除超过保留期的记录？此操作不可恢复。')">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="purge">
            超过 <input type="number" name="days" value="30" min="1" max="3650" style="width:70px;display:inline-block"> 天
            <button type="submit" class="small red">彻底清理</button>
        </form>
    </div>

    <div class="table-wrap"><table class="grid">
        <tr><th>类型</th><th>ID</th><th>名称 / 摘要</th><th>删除时间</th><th>删除人</th><th>操作</th></tr>
        <?php if (!$list): ?><tr><td colspan="6" style="color:#999;text-align:center">回收站是空的</td></tr>
        <?php else: foreach ($list as $r): ?>
        <tr>
            <td><span class="badge blue"><?= xclean($r['label']) ?></span></td>
            <td><?= (int)$r['id'] ?></td>
            <td><?= xclean(mb_substr($r['shown'], 0, 40)) ?: '—' ?></td>
            <td><?= xclean((string)$r['deleted_at']) ?></td>
            <td><?= xclean((string)$r['deleted_by']) ?: '—' ?></td>
            <td>
                <a class="btn small" href="<?= site_url('admin/recycle_do.php?act=restore&table=' . urlencode($r['table']) . '&id=' . (int)$r['id'] . '&csrf_token=' . csrf_token()) ?>">恢复</a>
                <a class="btn small gray" href="<?= site_url($map[$r['table']]['link'] ?? 'admin/index.php') ?>">去看列表</a>
            </td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>