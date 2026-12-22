<?php
// ============================================================
// 维护模式全局守卫
// ------------------------------------------------------------------
// 由 config.php 在末尾自动引入并执行。所有入口都 require config.php，
// 因此这里能覆盖前台页面、三端登录、api.php、ajax 等所有请求。
//
// 规则（服务端强制，不依赖前端）：
//   1. web_setting.maintenance_mode != '1' → 直接放行
//   2. 管理员已登录 → 放行（管理员可在维护期间继续操作后台）
//   3. 白名单路径放行：管理员登录页/登录处理、维护模式静态资源
//   4. 其余一律返回维护页（HTTP 200，避免被搜索引擎/监控当成故障），不执行业务代码
//
// ⚠️ 判断登录需要 session，而 config.php 里会话尚未启动；
//    这里只启动会话读取 admin_id，不做任何写操作，随后立即释放锁。
// ============================================================

if (!function_exists('maintenance_guard')) {

    /**
     * 读取维护模式配置（不缓存，页面与守卫共用同一份计算）
     * @return array{on:bool, manual:bool, scheduled:bool, start:string, end:string, active_by:string, reason:string}
     */
    function maintenance_status(): array {
        $def = [
            'on' => false, 'manual' => false, 'scheduled' => false,
            'start' => '', 'end' => '', 'active_by' => '', 'reason' => '',
        ];
        try {
            $pdo = db();
            $rows = $pdo->query("SELECT skey, sval FROM web_setting WHERE skey IN
                ('maintenance_mode','maintenance_scheduled','maintenance_start','maintenance_end')")->fetchAll();
            $cfg = [];
            foreach ($rows as $r) { $cfg[$r['skey']] = (string)$r['sval']; }

            $manual    = ($cfg['maintenance_mode'] ?? '') === '1';
            $scheduled = ($cfg['maintenance_scheduled'] ?? '') === '1';
            $start     = trim($cfg['maintenance_start'] ?? '');
            $end       = trim($cfg['maintenance_end'] ?? '');

            $inWindow = false;
            $reason = '';
            if ($scheduled && $start !== '' && $end !== '') {
                $ts  = time();
                $s   = strtotime($start);
                $e   = strtotime($end);
                if ($s !== false && $e !== false) {
                    if ($e >= $s) {
                        // 同一天内的区间
                        $inWindow = ($ts >= $s && $ts <= $e);
                    } else {
                        // 跨天区间（如 22:00 → 次日 06:00）
                        $inWindow = ($ts >= $s || $ts <= $e);
                    }
                    // 过期判断用"结束绝对时间"（跨天时结束视为次日）
                    $eEnd = ($e < $s) ? $e + 86400 : $e;
                    if ($inWindow) {
                        $reason = 'scheduled';
                    } elseif ($ts > $eEnd) {
                        // 定时维护已结束 → 自动取消「启用定时」（一次性计划，不循环）
                        static $autoOffDone = false;
                        if (!$autoOffDone) {
                            $autoOffDone = true;
                            try {
                                $pdo->prepare("UPDATE web_setting SET sval='0', remark=?, updated_at=? WHERE skey='maintenance_scheduled'")
                                     ->execute(['定时维护结束自动关闭', date('Y-m-d H:i:s')]);
                                if (function_exists('log_operation')) {
                                    log_operation('维护模式定时结束', '定时维护已于 ' . $end . ' 结束，已自动取消启用定时');
                                }
                            } catch (Throwable $e2) { }
                        }
                        $scheduled = false;   // 本次返回即视为未启用
                    }
                } else {
                    $reason = 'invalid_time';
                }
            }

            $on = $manual || $inWindow;
            return [
                'on'        => $on,
                'manual'    => $manual,
                'scheduled' => $scheduled,
                'start'     => $start,
                'end'       => $end,
                'active_by' => $manual ? 'manual' : ($inWindow ? 'scheduled' : ''),
                'reason'    => $reason,
            ];
        } catch (Throwable $e) {
            return $def;   // 配置表不可用时不阻断站点
        }
    }

    /**
     * 倒计时信息：给全站横幅/维护页用
     * @return array{show:bool, target:int, mode:string, label:string, start:int, end:int}
     *   mode=start 未进入维护（距开始）；mode=end 维护生效中（距结束）
     */
    function maintenance_countdown(): array {
        $def = ['show' => false, 'target' => 0, 'mode' => '', 'label' => '', 'start' => 0, 'end' => 0];
        $st = maintenance_status();
        if (!$st['scheduled'] || $st['start'] === '' || $st['end'] === '') return $def;

        $s = strtotime($st['start']);
        $e = strtotime($st['end']);
        if ($s === false || $e === false) return $def;
        if ($e < $s) $e += 86400;   // 跨天：结束视为次日

        $now = time();
        if ($st['on']) {
            // 维护生效中 → 距结束（若结束已过但手动仍开着，target 给过去，JS 会显示已到点）
            return [
                'show' => true, 'target' => $e, 'mode' => 'end',
                'label' => '距离维护结束', 'start' => $s, 'end' => $e,
            ];
        }
        // 未生效 → 距开始（开始时间若已过，视为下一次循环：+1天，避免负数）
        if ($s <= $now) $s += 86400;
        return [
            'show' => true, 'target' => $s, 'mode' => 'start',
            'label' => '距离维护开始', 'start' => $s, 'end' => $e,
        ];
    }

    /** 维护模式是否开启（手动 或 定时区间内） */
    function maintenance_enabled(): bool {
        static $on = null;
        if ($on !== null) return $on;
        $on = maintenance_status()['on'];
        return $on;
    }

    /** 当前请求是否在维护模式白名单中 */
    function maintenance_is_whitelisted(): bool {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $base   = basename($script);
        // 管理员登录必须放行，否则维护期间无人能进入后台
        if ($script === '/admin/login.php' || $script === '/admin/login_do.php') return true;
        if ($base === 'login.php' && strpos($script, '/admin/') !== false) return true;
        if ($base === 'login_do.php' && strpos($script, '/admin/') !== false) return true;
        // 外部定时任务触发器必须放行：维护模式下备份轮换/合同提醒照常执行
        // （它自身有密钥校验 + 频率限制，不会被滥用）
        if ($base === 'cron.php') return true;
        return false;
    }

    /** 管理员是否已登录（只读判断） */
    function maintenance_admin_logged_in(): bool {
        if (session_status() === PHP_SESSION_NONE) {
            // 复用项目统一的会话参数（config.php::session_boot）
            if (function_exists('session_boot')) session_boot();
            else session_start();
        }
        $ok = !empty($_SESSION['admin_id']);
        // 不在此处 session_write_close：后续业务还要用会话；
        // 守卫只读 $_SESSION，不写，不会引入锁竞争。
        return $ok;
    }

    /** 输出维护页并终止 */
    function maintenance_render_and_exit(): void {
        // 标记：本响应是维护页，shutdown 钩子不再重复注入顶部横幅
        if (!defined('MAINTENANCE_PAGE_RENDERED')) define('MAINTENANCE_PAGE_RENDERED', true);

        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        // 尽量复用站点名；取不到用默认值，绝不因配置读取失败而崩溃
        $siteName = '羽毛球培训';
        try {
            $v = site_config('site_name');
            if ($v !== '') $siteName = $v;
        } catch (Throwable $e) { }
        // 自定义维护页文案（后台「系统模式」页配置，web_setting 存储）：
        //   maintenance_title   —— 大标题；留空用默认「系统维护中」
        //   maintenance_message —— 正文；留空用默认文案，支持 {site} 占位符引用站点名
        // 读取失败/未配置一律回退默认，维护页绝不能因为文案配置问题而崩溃。
        $custTitle = '';
        $custMsg   = '';
        try {
            $custTitle = trim((string)site_config('maintenance_title'));
            $custMsg   = trim((string)site_config('maintenance_message'));
        } catch (Throwable $e) { $custTitle = ''; $custMsg = ''; }
        // 生效标题与正文：自定义优先，回退默认；{site} 占位符替换为站点名。
        // 转义在计算处一次定型：自定义文案按纯文本整体转义（管理员输入不允许 HTML）；
        // 转义【之后】再把换行符转成 <br> —— 顺序不能颠倒，否则用户输入里的 <br> 会被当成真 HTML 执行（XSS）。
        // 兼容 CRLF / LF / CR 三种换行；默认文案里站点名先转义、<br> 作为固定标记保留。
        $showTitle = $custTitle !== '' ? $custTitle : '系统维护中';
        if ($custMsg !== '') {
            $s = str_replace('{site}', $siteName, $custMsg);
            $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $showMsgHtml = preg_replace("/\r\n|\r|\n/", '<br>', $s);
        } else {
            $showMsgHtml = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '正在进行系统升级维护，<br>暂时无法访问，请稍后再来。';
        }
        // 定时维护时，维护页显示结束倒计时；归零自动刷新恢复
        $cd = maintenance_countdown();
        $hasEndCd = ($cd['show'] && $cd['mode'] === 'end');
        ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($showTitle, ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></title>
<style>
  * { box-sizing: border-box; }
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
         font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;
         background:linear-gradient(135deg,#f5f7fa 0%,#e8eef5 100%); color:#1f2329; padding:24px; }
  .box { width:100%; max-width:480px; background:#fff; border-radius:20px; padding:48px 36px;
         text-align:center; box-shadow:0 12px 40px rgba(31,35,41,.08); }
  .icon { font-size:72px; line-height:1; }
  h1 { margin:20px 0 8px; font-size:28px; }
  p  { margin:0; color:#646a73; font-size:15px; line-height:1.8; }
  .tip { margin-top:28px; padding-top:20px; border-top:1px solid #eef0f2;
         color:#8a9099; font-size:13px; }
  .cd-box { margin-top:22px; padding:16px; background:#f7f8fa; border-radius:12px; }
  .cd-label { color:#646a73; font-size:13px; margin-bottom:6px; }
  .cd-time { font-size:26px; font-weight:700; color:#d93026; font-variant-numeric:tabular-nums; }
  .btn-refresh { display:inline-block; margin-top:20px; padding:10px 24px; background:#1565c0;
                 color:#fff; border:none; border-radius:8px; font-size:14px; cursor:pointer;
                 text-decoration:none; font-family:inherit; }
  .btn-refresh:hover { background:#0d4fa0; }
  .btn-refresh:active { transform:translateY(1px); }
  .admin-entry { margin-top:16px; color:#646a73; font-size:13px; }
  .admin-entry a { color:#1565c0; text-decoration:none; font-weight:500; }
  .admin-entry a:hover { text-decoration:underline; }
</style>
</head>
<body>
  <div class="box">
    <div class="icon">🛠️</div>
    <h1><?= htmlspecialchars($showTitle, ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= $showMsgHtml ?></p>
    <?php if ($hasEndCd): ?>
      <div class="cd-box">
        <div class="cd-label">预计恢复时间倒计时</div>
        <div class="cd-time" id="maintEndCd">--:--:--</div>
      </div>
    <?php endif; ?>
    <div><button type="button" class="btn-refresh" id="maintRefreshBtn" onclick="window.location.reload()">立即刷新</button></div>
    <div class="admin-entry">
      管理员如需在维护期间继续操作，<a href="<?= htmlspecialchars(site_url('admin/login.php'), ENT_QUOTES, 'UTF-8') ?>">前往后台登录 ›</a>
    </div>
    <div class="tip">维护期间仅管理员可登录后台 · 普通访客请稍后再来</div>
  </div>
  <?php if ($hasEndCd): ?>
  <script>
  (function () {
    var target = <?= (int)$cd['target'] ?>;
    var el = document.getElementById('maintEndCd');
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(sec) {
      sec = Math.max(0, sec);
      var d = Math.floor(sec / 86400), h = Math.floor(sec % 86400 / 3600),
          m = Math.floor(sec % 3600 / 60), s = sec % 60;
      return (d > 0 ? d + '天 ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
    }
    function tick() {
      var left = target - Math.floor(Date.now() / 1000);
      if (left <= 0) {
        if (el) el.textContent = '00:00:00';
        // 结束倒计时归零 → 自动刷新，服务端重新判定后恢复正常站点
        setTimeout(function () { window.location.reload(); }, 300);
        return;
      }
      if (el) el.textContent = fmt(left);
      setTimeout(tick, 1000);
    }
    tick();
  })();
  </script>
  <?php endif; ?>
</body>
</html>
        <?php
        exit;
    }

    /**
     * 注册全站顶部倒计时横幅（通过 shutdown 注入，无需逐页改模板）
     * 仅在"定时计划已启用"时输出；HTML 响应才注入，JSON/AJAX 不污染。
     */
    function maintenance_banner_register(): void {
        // 维护页自身渲染时不注入横幅（它有自己的结束倒计时展示）
        if (defined('MAINTENANCE_PAGE_RENDERED')) return;
        register_shutdown_function(function () {
            if (defined('MAINTENANCE_PAGE_RENDERED')) return;

            // 只注入 text/html 响应：检查已发送的 Content-Type 响应头
            $isHtml = true;
            if (function_exists('headers_list')) {
                foreach (headers_list() as $h) {
                    if (stripos($h, 'Content-Type:') === 0) {
                        $isHtml = (stripos($h, 'text/html') !== false);
                        break;
                    }
                }
            }
            if (!$isHtml) return;

            $cd = maintenance_countdown();
            if (!$cd['show']) return;

            $target = (int)$cd['target'];
            $label  = $cd['label'];
            $mode   = $cd['mode'];
            ?>
<script>
(function () {
  // 全站维护倒计时：定时计划启用时显示；归零自动刷新以切换维护状态
  if (window.__maintBannerReady) return;
  window.__maintBannerReady = true;
  var target = <?= (int)$target ?>;
  var label  = <?= json_encode($label, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  var mode   = <?= json_encode($mode, JSON_UNESCAPED_SLASHES) ?>;

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function fmt(sec) {
    sec = Math.max(0, sec);
    var d = Math.floor(sec / 86400), h = Math.floor(sec % 86400 / 3600),
        m = Math.floor(sec % 3600 / 60), s = sec % 60;
    return (d > 0 ? d + '天 ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
  }
  function reloadAtZero(el) {
    return function () {
      var left = target - Math.floor(Date.now() / 1000);
      if (left <= 0) {
        if (el) el.textContent = '00:00:00';
        setTimeout(function () { window.location.reload(); }, 300);
        return true;
      }
      if (el) el.textContent = fmt(left);
      return false;
    };
  }

  // ---------- 顶部横幅：全站统一 ----------
  var bar = document.createElement('div');
  bar.id = '__maintCountdownBar';
  bar.setAttribute('style',
    'position:fixed;top:0;left:0;right:0;z-index:99998;' +
    'background:' + (mode === 'end' ? '#a8071a' : '#8a5a00') + ';' +
    'color:#fff;text-align:center;padding:9px 12px;font-size:14px;' +
    'font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;' +
    'box-shadow:0 2px 10px rgba(0,0,0,.2);letter-spacing:.3px');
  bar.innerHTML = label + ' <strong id="__maintCd" style="font-variant-numeric:tabular-nums;font-size:15px">--:--:--</strong>';

  function mount() {
    if (!document.body) { setTimeout(mount, 30); return; }
    document.body.insertBefore(bar, document.body.firstChild);
    // 给页面内容让出横幅高度，避免遮挡顶部
    document.body.style.paddingTop = (parseFloat(document.body.style.paddingTop || '0') || 0) + 38 + 'px';
    var t = reloadAtZero(document.getElementById('__maintCd'));
    (function loop(){ if (!t()) setTimeout(loop, 1000); })();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
  } else {
    mount();
  }
})();
</script>
            <?php
        });
    }

    /** 执行守卫 */
    function maintenance_guard(): void {
        if (!maintenance_enabled()) return;
        if (maintenance_is_whitelisted()) return;
        if (maintenance_admin_logged_in()) return;
        maintenance_render_and_exit();
    }
}
