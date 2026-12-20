<?php
/**
 * 批量排课模板 —— 解析与展开生成逻辑
 * ------------------------------------------------------------------
 * 「模板」描述的是一个固定班次：每周几、几点到几点、哪些教练、哪些学员、在哪个场地上什么课。
 * 「生成」是按目标月份把模板展开成一条条真实的 schedule 记录。
 *
 * 三条铁律：
 *  1) 幂等：同一模板在同一天只会有一条排课。判定依据是 schedule.template_id + 日期，
 *     所以重复点「生成」不会产生第二份，也不会误伤手工创建的排课（template_id=0）。
 *  2) 冲突预检：逐条走 lib/schedule_guard.php，教练（含多值 coach_ids）或场地冲突、
 *     场地处于维护时段的一律跳过并记录原因，绝不静默写坏数据。
 *  3) 状态一律为 0（待上课）：生成的排课不扣课时，课时只在「标记已上完」时消耗。
 */

if (!function_exists('sched_id_list')) {
    require_once __DIR__ . '/../config.php';
}
require_once __DIR__ . '/../lib/schedule_guard.php';

/** 星期数字 → 中文（1=周一 … 7=周日，与 date('N') 一致） */
function stpl_wd_name(int $w): string {
    static $m = [1 => '周一', 2 => '周二', 3 => '周三', 4 => '周四', 5 => '周五', 6 => '周六', 7 => '周日'];
    return $m[$w] ?? ('周' . $w);
}

/** '1,3,5' → [1,3,5]（去重、排序、丢弃非法值） */
function stpl_wd_list(string $s): array {
    $out = [];
    foreach (explode(',', $s) as $x) {
        $x = trim($x);
        if ($x === '') continue;
        $n = (int)$x;
        if ($n >= 1 && $n <= 7) $out[$n] = $n;
    }
    ksort($out);
    return array_values($out);
}

/** '1,3,5' → '周一、周三、周五' */
function stpl_wd_text(string $s): string {
    $l = stpl_wd_list($s);
    return $l ? implode('、', array_map('stpl_wd_name', $l)) : '—';
}

/** 校验 HH:MM（24小时制，且必须是真实时刻） */
// 时刻格式校验：实现见 lib/validator.php，这里只保留模块内别名（避免两处规则漂移）
function stpl_hm_ok(string $v): bool {
    return v_hm($v);
}

/** 校验 YYYY-MM（实现见 lib/validator.php） */
function stpl_month_ok(string $v): bool {
    return v_month($v);
}

/**
 * 展开模板在某月的所有上课日期（只做日期计算，不查库）。
 *
 * @return array 每项：['date'=>'Y-m-d', 'start'=>'Y-m-d H:i:s', 'end'=>'Y-m-d H:i:s']
 */
function stpl_expand(array $tpl, string $month): array {
    if (!stpl_month_ok($month)) return [];
    $wds   = stpl_wd_list((string)($tpl['weekdays'] ?? ''));
    $start = (string)($tpl['start_hm'] ?? '');
    $end   = (string)($tpl['end_hm'] ?? '');
    if (!$wds || !stpl_hm_ok($start) || !stpl_hm_ok($end) || $end <= $start) return [];

    $y = (int)substr($month, 0, 4);
    $m = (int)substr($month, 5, 2);
    $days = (int)date('t', strtotime(sprintf('%04d-%02d-01', $y, $m)));

    $out = [];
    for ($d = 1; $d <= $days; $d++) {
        $date = sprintf('%04d-%02d-%02d', $y, $m, $d);
        $w = (int)date('N', strtotime($date));  // 1=周一 … 7=周日
        if (!in_array($w, $wds, true)) continue;
        $out[] = ['date' => $date, 'start' => $date . ' ' . $start . ':00', 'end' => $date . ' ' . $end . ':00'];
    }
    return $out;
}

/** 该模板在该日期是否已生成过（幂等判定） */
function stpl_exists(PDO $pdo, int $tplId, string $date): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE template_id=? AND start_time>=? AND start_time<?");
    $st->execute([$tplId, $date . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($date . ' +1 day'))]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * 按模板生成某月排课。
 *
 * @param array $tpl       模板行（含 id/weekdays/start_hm/end_hm/coach_id(s)/student_id(s)/court_id/course_id/remark）
 * @param string $month    YYYY-MM
 * @param bool  $skipPast  是否跳过今天之前的日期（默认跳过，避免补出历史无效排课）
 * @return array ['total','created','skipped','past','failed'=>[['date','reason'],...],'created_ids'=>[]]
 */
function stpl_generate(PDO $pdo, array $tpl, string $month, bool $skipPast = true): array {
    $res = ['total' => 0, 'created' => 0, 'skipped' => 0, 'past' => 0, 'failed' => [], 'created_ids' => []];

    $tplId    = (int)($tpl['id'] ?? 0);
    $courtId  = (int)($tpl['court_id'] ?? 0);
    $courseId = (int)($tpl['course_id'] ?? 0);
    $coachIds = sched_id_list($tpl, 'coach_ids', 'coach_id');
    $stuIds   = sched_id_list($tpl, 'student_ids', 'student_id');
    $classId  = (int)($tpl['class_id'] ?? 0);   // 班级课标记（成员已在 stuIds 中）
    if ($tplId <= 0 || !$coachIds || !$stuIds || $courtId <= 0 || $courseId <= 0) return $res;

    $coachId   = $coachIds[0];
    $studentId = $stuIds[0];
    $coachCsv  = implode(',', $coachIds);
    $stuCsv    = implode(',', $stuIds);
    $remark    = (string)($tpl['remark'] ?? '');
    $today     = date('Y-m-d');
    $now       = date('Y-m-d H:i:s');

    $dates = stpl_expand($tpl, $month);
    $res['total'] = count($dates);

    $ins = $pdo->prepare(
        "INSERT INTO schedule(student_id,coach_id,student_ids,coach_ids,class_id,template_id,court_id,course_id,start_time,end_time,status,remark,created_at,updated_at)
         VALUES(?,?,?,?,?,?,?,?,?,?,0,?,?,?)"
    );

    $pdo->beginTransaction();
    try {
        foreach ($dates as $d) {
            // 1) 已过去日期（可选跳过）
            if ($skipPast && $d['date'] < $today) { $res['past']++; continue; }
            // 2) 幂等：该模板这一天已经生成过
            if (stpl_exists($pdo, $tplId, $d['date'])) { $res['skipped']++; continue; }
            // 3) 场地维护时段
            if (sched_court_in_maintain($pdo, $courtId, $d['start'], $d['end'])) {
                $res['failed'][] = ['date' => $d['date'], 'reason' => '场地维护时段'];
                continue;
            }
            // 4) 教练（含多值）/场地冲突；本批次已创建的行互相之间不比对
            $conf = sched_conflicts($pdo, $d['start'], $d['end'], $coachIds, $courtId, $res['created_ids']);
            if ($conf) {
                $res['failed'][] = ['date' => $d['date'], 'reason' => sched_conflict_text($conf)];
                continue;
            }
            $ins->execute([$studentId, $coachId, $stuCsv, $coachCsv, $classId, $tplId, $courtId, $courseId, $d['start'], $d['end'], $remark, $now, $now]);
            $res['created_ids'][] = (int)$pdo->lastInsertId();
            $res['created']++;
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        $res['created'] = 0;
        $res['created_ids'] = [];
        $res['failed'][] = ['date' => '-', 'reason' => '数据库写入失败：' . $e->getMessage()];
    }
    return $res;
}

/**
 * 生成结果「条目之间的分隔符」。
 * ⚠️ 不能和 sched_conflict_text() 内部的「；」混用：一个日期可能同时命中教练与场地冲突，
 *    内部已经用「；」把多条原因连起来了，若条目之间也用「；」，页面就无法还原出
 *    「一共几个日期被跳过」。这里统一用全角竖线做条目分隔。
 */
if (!defined('STPL_SEP')) define('STPL_SEP', '｜');

/** 汇总结果 → 一行中文，用于顶部提示与操作日志 */
function stpl_result_text(string $tplName, string $month, array $r): string {
    $parts = ["模板「{$tplName}」{$month} 共匹配 {$r['total']} 个上课日"];
    $parts[] = "成功生成 {$r['created']} 条";
    if ($r['skipped']) $parts[] = "已存在跳过 {$r['skipped']} 条";
    if ($r['past'])    $parts[] = "已过去跳过 {$r['past']} 条";
    if ($r['failed'])  $parts[] = '冲突跳过 ' . count($r['failed']) . ' 条';
    return implode('，', $parts);
}

/** 生成结果 → 明细文本（冲突原因逐条列出，条目之间用 STPL_SEP） */
function stpl_fail_text(array $r): string {
    if (!$r['failed']) return '';
    $out = [];
    foreach ($r['failed'] as $f) {
        $out[] = $f['date'] . '：' . $f['reason'];
    }
    return implode(STPL_SEP, $out);
}
