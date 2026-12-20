<?php
/**
 * 无 cron 环境的兜底触发器（InfinityFree 免费版适配）
 * ---------------------------------------------------------------------------
 * 背景：免费主机不提供 cron jobs，admin/alert_cron.php 的 CLI 定时任务永远不会跑。
 * 做法：后台页面请求收尾时（fastcgi_finish_request 之后）轻量执行一次，
 *       用 web_setting 里的时间戳做日锁，每天最多扫一次，不拖慢用户响应。
 *
 * 只在后台 admin/ 页面加载；CLI 与其它端不受影响。
 */

/** 每天首次访问后台时触发一次预警扫描（幂等，失败静默） */
function cron_daily_alert(): void {
    $lockKey = 'cron_alert_last_run';
    try {
        $pdo = db();
        // 日锁：24 小时内只跑一次
        $st = $pdo->prepare("SELECT sval FROM web_setting WHERE skey=?");
        $st->execute([$lockKey]);
        $last = (string)$st->fetchColumn();
        if ($last !== '' && (time() - strtotime($last)) < 86400) return;

        // 先写锁再执行，防止并发请求重复跑
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,'预警访问触发日锁',?)
                       ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
            ->execute([$lockKey, $now, $now]);

        require_once dirname(__DIR__) . '/admin/alert_lib.php';
        $rows = alert_build($pdo, 14, 5, 30);
        $sent = 0; $dup = 0;
        foreach ($rows as $r) {
            $tag = alert_top_tag($r['tags']);
            $res = alert_notify($pdo, $r, 7);
            if ($res === 'sent') $sent++;
            elseif ($res === 'dup') $dup++;
        }
        $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at) VALUES(NULL,?,?,?)")
            ->execute(['预警访问触发', "扫描 " . count($rows) . " 人，发出 {$sent} 条，跳过 {$dup} 条", $now]);
    } catch (Throwable $e) {
        // 触发器绝不能影响页面响应；失败静默，下次请求会重试（锁已写，故要等 24h）
        // ⚠️ 若刚写锁就失败，会漏一天——可接受（预警是提醒，不是关键业务）
    }
}

/** 注册到请求收尾（在 admin/header.php 中调用一次即可） */
function cron_trigger_register(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    register_shutdown_function(function () {
        // 响应先发给浏览器，再执行扫描（InfinityFree 10秒限制下不拖慢用户）
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        cron_daily_alert();
    });
}
