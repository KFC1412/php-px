<?php
// 新闻公告列表 + 详情页
require_once __DIR__ . '/config.php';
$pdo = db();
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$today = date('Y-m-d H:i:s');

if ($id > 0) {
    // 详情：访客只能看 visible='all' 且未过期的公告
    $stmt = $pdo->prepare("SELECT * FROM web_content WHERE id=? AND type='notice' AND status=1 AND IFNULL(deleted_at,'') = '' AND visible='all' AND (expire_at='' OR expire_at >= ?)");
    $stmt->execute([$id, $today]);
    $n = $stmt->fetch();
    $pageTitle = ($n ? $n['title'] : '公告') . ' - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
    require __DIR__ . '/header.php';
    if (!$n) {
        echo msg_raw('公告不存在或已下线', 'err');
    } else {
        // 附件（下载经 web_file.php 鉴权；本页只列 visible='all' 能看的公告，链接可直接给）
        $stf = $pdo->prepare("SELECT id,name,size FROM web_file WHERE content_id=? ORDER BY sort ASC, id ASC");
        $stf->execute([$id]);
        $files = $stf->fetchAll();
        ?>
        <div class="card">
            <h2><?= xclean($n['title']) ?></h2>
            <div style="color:#999;font-size:12px;margin-bottom:8px;">发布时间：<?= xclean($n['created_at']) ?></div>
            <!-- 正文支持 HTML：输出前必须经 safe_html() 净化（剥脚本/事件属性/危险协议） -->
            <div style="line-height:1.8"><?= safe_html((string)$n['content']) ?></div>
            <?php if ($files): ?>
            <div style="margin-top:14px;border-top:1px dashed #eee;padding-top:10px;">
                <b style="font-size:13px">附件（<?= count($files) ?>）：</b>
                <?php foreach ($files as $fr): ?>
                    <div style="font-size:13px;line-height:2">
                        <a href="<?= site_url('web_file.php?id=' . (int)$fr['id']) ?>" target="_blank">📎 <?= xclean($fr['name']) ?></a>
                        <span style="color:#999">（<?= max(1, (int)ceil($fr['size'] / 1024)) ?>KB）</span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="btnbar"><a href="<?= site_url('news.php') ?>" class="btn gray">返回列表</a></div>
        </div>
        <?php
    }
    require __DIR__ . '/footer.php';
    exit;
}

// 列表：仅访客可见（all）且未过期
$pageTitle = '新闻公告 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
$stmt = $pdo->prepare("SELECT id,title,content,created_at,is_top FROM web_content WHERE type='notice' AND status=1 AND IFNULL(deleted_at,'') = '' AND visible='all' AND (expire_at='' OR expire_at >= ?) ORDER BY is_top DESC, sort ASC, id DESC");
$stmt->execute([$today]);
$news = $stmt->fetchAll();
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>新闻公告</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:60px">置顶</th><th>标题</th><th style="width:160px">发布时间</th></tr>
        <?php if (!$news): ?>
            <tr><td colspan="3" style="color:#999;text-align:center">暂无公告</td></tr>
        <?php else:
            $newsData = [];
            $ids = [];
            foreach ($news as $n) { $ids[] = (int)$n['id']; }
            // 附件按内容归组（弹窗里给下载链接；下载经 web_file.php 鉴权）
            $fileMap = [];
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $stf = $pdo->prepare("SELECT id,content_id,name FROM web_file WHERE content_id IN ($ph) ORDER BY sort ASC, id ASC");
                $stf->execute($ids);
                foreach ($stf->fetchAll() as $fr) {
                    $fileMap[(int)$fr['content_id']][] = ['id' => (int)$fr['id'], 'name' => (string)$fr['name']];
                }
            }
            foreach ($news as $n) {
                $nid = (int)$n['id'];
                $newsData[$nid] = [
                    'title' => (string)$n['title'],
                    'html'  => safe_html((string)$n['content']),   // 正文支持 HTML：服务端净化后直接给弹窗渲染
                    'time'  => (string)$n['created_at'],
                    'files' => $fileMap[$nid] ?? [],
                ];
            }
            foreach ($news as $n): ?>
            <tr>
                <td class="text-center"><?= $n['is_top'] ? '<span class="badge red">置顶</span>' : '' ?></td>
                <td><a href="javascript:void(0)" onclick="showNotice(<?= (int)$n['id'] ?>)"><?= xclean($n['title']) ?></a></td>
                <td><?= xclean($n['created_at']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<script>
// 公告弹窗数据（服务端注入并净化；html 已剥脚本，files 为附件下载链接）
var noticeData = <?= json_encode($newsData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function showNotice(id) {
    var d = noticeData[id];
    if (!d) { return; }
    var h = '<div style="color:#999;font-size:12px;margin-bottom:8px;">发布时间：' + escapeHtml(d.time) + '</div>' +
        '<div style="word-break:break-all;line-height:1.8;">' + d.html + '</div>';
    if (d.files && d.files.length) {
        h += '<div style="margin-top:12px;border-top:1px dashed #eee;padding-top:8px;"><b style="font-size:13px">附件：</b>';
        for (var i = 0; i < d.files.length; i++) {
            h += '<div style="font-size:13px;line-height:2"><a href="<?= site_url('web_file.php') ?>?id=' + d.files[i].id + '" target="_blank">📎 ' + escapeHtml(d.files[i].name) + '</a></div>';
        }
        h += '</div>';
    }
    openModal(d.title, h);
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
