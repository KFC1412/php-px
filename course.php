<?php
// 课程中心（列表 + 详情弹窗）
// 详情改为 AJAX 弹窗，不再有 course.php?id=N 实际页面
require_once __DIR__ . '/config.php';
$pdo = db();

$pageTitle = '课程中心 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
$courses = $pdo->query("SELECT * FROM course ORDER BY id ASC")->fetchAll();
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>课程中心</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach.php') ?>">看看教练团队</a>
        <a href="<?= site_url('court.php') ?>">看看训练场地</a>
        <a href="<?= site_url('trial_book.php') ?>">预约体验课</a>
        <a href="<?= site_url('contact.php') ?>">联系我们</a>
    </div>
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>课程名称</th><th>类型</th><th>价格</th><th>介绍</th><th style="width:210px">操作</th>
        </tr>
        <?php if (!$courses): ?>
            <tr><td colspan="5" style="color:#999;text-align:center">暂无课程</td></tr>
        <?php else: foreach ($courses as $c): ?>
            <tr>
                <td><?= xclean($c['name']) ?></td>
                <td><span class="badge blue"><?= xclean($c['type']) ?></span></td>
                <td class="hl-green">¥<?= number_format($c['price'],2) ?></td>
                <td><?= xclean(mb_substr($c['desc'],0,40,'UTF-8')) ?>…</td>
                <td>
                    <button class="small" onclick="showCourseDetail(<?= (int)$c['id'] ?>)">详情</button>
                    <a href="<?= site_url('trial_book.php?course_id=' . (int)$c['id']) ?>" title="预约这门课程的体验课" class="btn small gray">预约体验</a>
                    <button class="small gray" title="生成这门课的预约二维码（可打印/转发）"
                            onclick="qrCourse(<?= (int)$c['id'] ?>, <?= htmlspecialchars(json_encode($c['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)">二维码</button>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<!-- 二维码：前端本地生成（static/js/qrcode.js），不请求任何在线接口 -->
<script src="<?= site_url('static/js/qrcode.js') ?>"></script>
<script src="<?= site_url('static/js/qr.js') ?>"></script>
<script>
// 课程预约二维码：内容为带上 course_id 的预约链接，扫码后表单自动预选该课程
function qrCourse(id, name) {
    var url = '<?= site_url('trial_book.php?course_id=') ?>' + id;
    qrCode.modal(name + ' · 预约二维码', url, {
        tip: '扫码打开预约表单，课程已自动选中',
        filename: '预约二维码-' + name,
        alt: name + ' 预约二维码'
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
