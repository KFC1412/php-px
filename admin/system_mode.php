<?php
// 系统模式设置 - 维护模式开关
// 注：调试模式已移至「数据库管理 → 单表重置」页，本页不再提供
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/maintenance.php';

$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';

// 读取维护模式完整状态（手动 + 定时，守卫与页面共用同一计算）
$mst = maintenance_status();
$maintenanceOn = $mst['on'];
// datetime-local 控件需要 Y-m-dTH:i 格式
$toLocal = function (string $s): string {
    return $s !== '' ? str_replace(' ', 'T', substr($s, 0, 16)) : '';
};

$pageTitle = '系统模式';
require_once __DIR__ . '/header.php';

$msg = $_GET['msg'] ?? '';
?>
<style>
  .mode-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:24px 28px; margin-bottom:20px; }
  .mode-card h3 { margin:0 0 8px; font-size:18px; }
  .mode-card .desc { color:#646a73; font-size:13px; line-height:1.7; margin:0 0 18px; }
  .mode-row { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; }
  .badge { display:inline-block; padding:4px 12px; border-radius:20px; font-size:12px; font-weight:600; }
  .badge-on  { background:#fff1f0; color:#d93026; }
  .badge-off { background:#f2f3f5; color:#8a9099; }
  .warn-box { background:#fff8e6; border:1px solid #ffe0a3; color:#8a5a00; padding:14px 18px; border-radius:10px; font-size:13px; line-height:1.7; margin-top:14px; }
  .btn-danger-sm { background:#d93026 !important; color:#fff !important; padding:8px 18px; border:none; border-radius:8px; font-size:13px; cursor:pointer; text-decoration:none; display:inline-block; }
  .btn-gray-sm { background:#f2f3f5 !important; color:#1f2329 !important; padding:8px 18px; border:none; border-radius:8px; font-size:13px; cursor:pointer; text-decoration:none; display:inline-block; }
</style>

<?= msg_html('admin.system_mode') ?>

<div class="mode-card">
  <h3>维护模式</h3>
  <p class="desc">开启后，全站对游客、学员、教练、家长关闭，访问任意页面都会显示"系统维护中"页面。<b>仅管理员可正常登录和使用后台</b>。管理员登录入口会自动放行。</p>
  <div class="mode-row">
    <div>
      当前状态：
      <?php if ($maintenanceOn): ?>
        <span class="badge badge-on">生效中</span>
        <?php if ($mst['active_by'] === 'scheduled'): ?>
          <span class="dbm-note" style="margin-left:6px">（由定时计划触发，到结束时间自动关闭）</span>
        <?php elseif ($mst['active_by'] === 'manual'): ?>
          <span class="dbm-note" style="margin-left:6px">（手动开启）</span>
        <?php endif; ?>
      <?php else: ?>
        <span class="badge badge-off">已关闭</span>
      <?php endif; ?>
    </div>
    <div>
      <form method="post" action="<?= site_url('admin/system_mode_do.php') ?>" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="maintenance">
        <input type="hidden" name="value" value="<?= $mst['manual'] ? '0' : '1' ?>">
        <button type="submit" class="<?= $mst['manual'] ? 'btn-gray-sm' : 'btn-danger-sm' ?>">
          <?= $mst['manual'] ? '关闭手动开关' : '手动开启' ?>
        </button>
      </form>
    </div>
  </div>

  <hr style="border:none;border-top:1px solid #eef0f2;margin:20px 0">
  <h3 style="font-size:15px;margin:0 0 8px">定时计划</h3>
  <p class="desc" style="margin-bottom:14px">开启后，在设定时间段内自动进入维护，到结束时间自动恢复，无需手动切换。手动开关与定时计划<b>任一生效</b>即进入维护。支持跨天区间（结束时间早于开始时间视为次日）。</p>
  <form method="post" action="<?= site_url('admin/system_mode_do.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="mode" value="maintenance_schedule">
    <div class="mode-row">
      <label style="font-size:13px">
        <input type="checkbox" name="scheduled" value="1" <?= $mst['scheduled'] ? 'checked' : '' ?>> 启用定时
      </label>
      <div style="flex:1;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <span style="font-size:13px">从</span>
        <input type="datetime-local" name="start" value="<?= xclean($toLocal($mst['start'])) ?>" required style="padding:7px 10px;border:1px solid #d9dce0;border-radius:8px">
        <span style="font-size:13px">到</span>
        <input type="datetime-local" name="end" value="<?= xclean($toLocal($mst['end'])) ?>" required style="padding:7px 10px;border:1px solid #d9dce0;border-radius:8px">
        <button type="submit" class="btn-gray-sm">保存计划</button>
      </div>
    </div>
    <?php if ($mst['scheduled']): ?>
      <div class="warn-box">
        定时计划已启用：<?= xclean($mst['start']) ?> 至 <?= xclean($mst['end']) ?>
        <?php if ($mst['reason'] === 'invalid_time'): ?>（时间格式异常，请重新保存）<?php endif; ?>
        。当前<?= ($mst['on'] && $mst['active_by']==='scheduled') ? '在维护区间内' : '不在维护区间内' ?>。
      </div>
    <?php endif; ?>
  </form>

  <?php if ($maintenanceOn): ?>
    <div class="warn-box">注意：维护模式当前生效中。请确认管理员账号可正常登录，以免把自己锁在门外。定时任务（cron）不受影响。</div>
  <?php endif; ?>
</div>

<div class="mode-card">
  <h3>维护页文案自定义</h3>
  <p class="desc">自定义访客在维护期间看到的页面标题与正文。<b>留空 = 使用系统默认文案</b>。正文支持 <code>{site}</code> 占位符（显示时替换为站点名称），<b>回车换行会在维护页原样显示</b>。</p>
  <form method="post" action="<?= site_url('admin/system_mode_do.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="mode" value="maintenance_text">
    <div style="margin-bottom:12px">
      <label style="font-size:13px;display:block;margin-bottom:6px">页面标题（≤50 字，默认「系统维护中」）</label>
      <input type="text" name="title" maxlength="50" value="<?= xclean(site_config('maintenance_title')) ?>"
             placeholder="系统维护中" style="width:100%;max-width:420px;padding:7px 10px;border:1px solid #d9dce0;border-radius:8px">
    </div>
    <div style="margin-bottom:12px">
      <label style="font-size:13px;display:block;margin-bottom:6px">页面正文（≤500 字，支持 {site} 占位符与换行）</label>
      <textarea name="message" maxlength="500" rows="3"
                placeholder="默认：{site}正在进行系统升级维护，暂时无法访问，请稍后再来。"
                style="width:100%;max-width:640px;padding:7px 10px;border:1px solid #d9dce0;border-radius:8px;resize:vertical"><?= xclean(site_config('maintenance_message')) ?></textarea>
    </div>
    <div class="mode-row">
      <button type="submit" class="btn-gray-sm">保存文案</button>
      <span class="dbm-note" style="font-size:12px;color:#8a9099">保存后立即生效（维护页每次访问实时读取）；两项都留空保存即恢复默认</span>
    </div>
  </form>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
