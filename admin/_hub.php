<?php
// 标签容器页共用渲染：一组 iframe 标签页（人员/合同/排课统一入口用）
// 用法：先定义 $hubTabs = [key => [标签名, 文件名]]，$hubActive = key，$hubTitle = 标题，
//       然后 require __DIR__ . '/_hub.php'（本文件不含 header/footer，由调用方包裹）。
if (!isset($hubTabs, $hubActive, $hubTitle)) return;
if (!isset($hubTabs[$hubActive])) $hubActive = array_key_first($hubTabs);
?>
<style>
  .hub-tabs { display:flex; gap:0; border-bottom:2px solid #e5e8eb; margin:0 0 14px; flex-wrap:wrap; }
  .hub-tabs a { display:inline-block; padding:10px 20px; font-size:14px; color:#646a73;
                text-decoration:none; border-bottom:2px solid transparent; margin-bottom:-2px; }
  .hub-tabs a:hover { color:#1565c0; }
  .hub-tabs a.on { color:#1565c0; border-bottom-color:#1565c0; font-weight:600; }
  .hub-frame { width:100%; border:none; min-height:1100px; display:block; background:transparent; }
</style>
<div class="card" style="padding:0;overflow:hidden">
  <div class="hub-tabs">
    <?php foreach ($hubTabs as $k => [$label, $file]): ?>
      <a href="<?= site_url('admin/' . basename($_SERVER['SCRIPT_NAME']) . '?tab=' . $k) ?>"
         class="<?= $hubActive === $k ? 'on' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <iframe class="hub-frame" id="hubFrame"
          src="<?= site_url('admin/' . $hubTabs[$hubActive][1]) ?>?embed=1"
          onload="hubFit(this)" title="<?= $hubTabs[$hubActive][0] ?>"></iframe>
</div>
<script>
function hubFit(el) {
  try {
    var d = el.contentDocument;
    if (!d || !d.body) return;
    var h = d.body.scrollHeight;
    if (h > 400) el.style.height = (h + 20) + 'px';
  } catch (e) { }
}
(function () {
  var f = document.getElementById('hubFrame');
  if (f) window.addEventListener('resize', function () { hubFit(f); });
})();
</script>
