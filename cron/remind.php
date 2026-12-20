<?php
/**
 * 课前提醒（v14 新增）
 * ============================================================================
 *  每天跑一次：扫描「明天」的全部未取消排课（status 0 待上课 / 4 上课中），
 *  给每位学员写入一条站内通知（同时发邮件，若学员登记了邮箱且通知邮件开关打开）。
 *
 *  去重：同一学员 + 同一节课当天只发一次（正文带「（课节#<排课ID>）」标记，按标记查当天是否已发），
 *  所以哪怕这个脚本一小时跑一次也不会轰炸家长。
 *
 *  用法：
 *    0 9 * * * /usr/bin/php /站点路径/cron/remind.php
 *    php cron/remind.php            # 手动跑一次（提醒明天的课）
 *    php cron/remind.php --dry      # 只看会发什么，不写库
 *    php cron/remind.php --day=2    # 提醒后天（默认 1=明天）
 */

if (!defined('SYNC_AUTOPUSH_OFF')) define('SYNC_AUTOPUSH_OFF', 1);

// 仅限 CLI；根目录 cron.php（外部定时任务触发器，带密钥校验）可携带 CRON_HTTP_TRIGGERED 豁免
if (PHP_SAPI !== 'cli' && !defined('CRON_HTTP_TRIGGERED')) {
    http_response_code(403);
    exit("本脚本仅限命令行执行\n");
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';

$pdo = db();
$dry = in_array('--dry', $argv ?? [], true);
$dayOff = 1;
foreach (($argv ?? []) as $a) {
    if (preg_match('/^--day=(\d+)$/', (string)$a, $m)) $dayOff = max(0, min(7, (int)$m[1]));
}
// 也支持 cron.php?job=remind&day=2 走 HTTP 时透传
if (isset($_GET['day']) && is_numeric($_GET['day'])) $dayOff = max(0, min(7, (int)$_GET['day']));

$targetDay = date('Y-m-d', strtotime('+' . $dayOff . ' day'));
$start = $targetDay . ' 00:00:00';
$end   = $targetDay . ' 23:59:59';

$st = $pdo->prepare("SELECT sc.id, sc.start_time, sc.end_time, sc.student_id, sc.student_ids,
                            c.name AS course_name, ct.name AS court_name,
                            sc.coach_id, sc.coach_ids
                     FROM schedule sc
                     LEFT JOIN course c ON sc.course_id = c.id
                     LEFT JOIN court  ct ON sc.court_id = ct.id
                     WHERE IFNULL(sc.deleted_at,'')='' AND sc.status IN (0,4)
                       AND sc.start_time BETWEEN ? AND ?
                     ORDER BY sc.start_time ASC");
$st->execute([$start, $end]);
$list = $st->fetchAll(PDO::FETCH_ASSOC);

// 教练姓名映射（用于文案）
$coachName = [];
foreach ($pdo->query("SELECT id, name FROM coach") as $r) { $coachName[(int)$r['id']] = (string)$r['name']; }

$todayStart = date('Y-m-d 00:00:00');
$sent = 0; $skip = 0; $log = [];

foreach ($list as $s) {
    $schId = (int)$s['id'];
    $tag = '（课节#' . $schId . '）';
    // 统一取学员 ID 列表：student_id + student_ids(CSV)
    $ids = [];
    if ((int)$s['student_id'] > 0) $ids[] = (int)$s['student_id'];
    if ((string)$s['student_ids'] !== '') {
        foreach (explode(',', (string)$s['student_ids']) as $x) {
            $x = (int)trim($x);
            if ($x > 0) $ids[] = $x;
        }
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) continue;

    // 教练姓名串
    $cids = [];
    if ((int)$s['coach_id'] > 0) $cids[] = (int)$s['coach_id'];
    foreach (explode(',', (string)$s['coach_ids']) as $x) { $x = (int)trim($x); if ($x > 0) $cids[] = $x; }
    $cids = array_values(array_unique($cids));
    $cnames = [];
    foreach ($cids as $cid) { if (($coachName[$cid] ?? '') !== '') $cnames[] = $coachName[$cid]; }

    $hm = substr((string)$s['start_time'], 11, 5);
    $dayTxt = $dayOff === 0 ? '今天' : ($dayOff === 1 ? '明天' : date('n月j日', strtotime($targetDay)));
    $course = (string)($s['course_name'] ?? '') !== '' ? (string)$s['course_name'] : '羽毛球培训课';
    $court  = (string)($s['court_name'] ?? '') !== '' ? (string)$s['court_name'] : '（场地待定）';
    $body = '提醒：您报名的《' . $course . '》将于' . $dayTxt . ' ' . $hm . ' 在 ' . $court . ' 上课'
          . ($cnames ? '，带课教练：' . implode('、', $cnames) : '')
          . '。请提前 10 分钟到场热身；如不能来，请尽早在「我的课表」里申请请假。' . $tag;

    foreach ($ids as $sid) {
        // 当天同一学员同一节课已发过就跳过
        $q = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND title='课前提醒' AND created_at>=? AND content LIKE ?");
        $q->execute([$sid, $todayStart, '%' . $tag . '%']);
        if ((int)$q->fetchColumn() > 0) { $skip++; continue; }

        if ($dry) { $sent++; $log[] = '[dry] 学员#' . $sid . ' → ' . $body; continue; }
        notice_to_student($sid, '课前提醒', $body, true);   // 第 4 参 true：同时发通知邮件
        $sent++;
        $log[] = '学员#' . $sid . ' → ' . $body;
    }
}

$line = '[' . date('Y-m-d H:i:s') . '] 目标日 ' . $targetDay . '：扫描 ' . count($list) . ' 节课，发送 ' . $sent . ' 条，跳过 ' . $skip . ' 条（当天已发）';
echo $line . "\n";
foreach ($log as $l) echo $l . "\n";
@file_put_contents(__DIR__ . '/../logs/remind.log', $line . "\n" . implode("\n", $log) . "\n", FILE_APPEND);
exit(0);