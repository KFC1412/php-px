<?php
/**
 * 打印凭证：收费收据 / 结业证明 / 学期成长报告（v14 增加成长报告与打印留痕）
 * ============================================================================
 * 刻意不引 PDF 库、不引任何 CDN：
 *   · 版式用 @media print 控制，浏览器「打印 → 另存为 PDF」即可得到可存档文件；
 *   · A4 尺寸、无背景色块（省墨、复印清晰），印章位留白由机构手工盖章。
 * 打印留痕（v14）：每次打开本页都会在 print_log 记一条（谁、何时、第几次、编号），
 *   同一份凭证再次打开会标注「重打（第 N 次）」，防止同一编号被重复开出多份而无人知晓；
 *   退费凭证若对应的退费申请不是「已退款」状态，页面上会打「作废」水印。
 * 需要管理员登录（含学员姓名与金额，不能公开访问）。
 */
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$type = (string)($_GET['type'] ?? 'receipt');
$id   = (int)($_GET['id'] ?? 0);

$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$addr      = site_config('contact_address') ?: '';
$phone     = site_config('contact_phone') ?: '';
$license   = site_config('legal_license') ?: '';
$credit    = site_config('legal_credit_code') ?: '';
$admin     = current_admin();

$title = '';
$no = '';
$docId = $id;
$lines = [];      // [[标签, 值], ...]
$rows = [];       // 明细表头 + 行
$footNote = '';
$watermark = '';  // 非空则整页斜向水印（作废）
$rep = null;      // 学期成长报告数据

if ($type === 'receipt') {
    $st = $pdo->prepare("SELECT f.*, s.name AS stu_name, s.phone AS stu_phone, c.no AS ct_no,
                                sc.name AS course_name
                         FROM finance f
                         LEFT JOIN student s ON f.student_id = s.id
                         LEFT JOIN contract c ON f.contract_id = c.id
                         LEFT JOIN course sc ON f.course_id = sc.id
                         WHERE f.id=?");
    $st->execute([$id]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) { http_response_code(404); exit('单据不存在'); }
    $isRefund = ((int)$f['type'] === 2) || ((string)$f['type'] === '退费');
    $title = $isRefund ? '退费凭证' : '收费收据';
    $no = 'SK' . date('Ymd', strtotime((string)$f['created_at'])) . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
    $lines = [
        ['学员', (string)$f['stu_name']],
        ['手机号', (string)$f['stu_phone']],
        ['关联合同', (string)$f['ct_no'] !== '' ? (string)$f['ct_no'] : '散单（未关联合同）'],
        ['收费项目', (string)($f['course_name'] ?? '') !== '' ? (string)$f['course_name'] : '课时费'],
        ['支付方式', (string)$f['pay_type']],
        ['课时数', (string)(int)$f['lessons'] . ' 节'],
        ['经办人', (string)$f['created_by']],
        ['开单时间', (string)$f['created_at']],
    ];
    $amt = (float)$f['amount'];
    $rows = ['head' => ['项目', '金额（元）'], 'body' => [[
        ($isRefund ? '退费' : '培训费') . ((int)$f['lessons'] > 0 ? '（' . (int)$f['lessons'] . ' 课时）' : ''),
        number_format($amt, 2),
    ]], 'total' => number_format($amt, 2)];
    $footNote = '本单据为系统开具的收费/退费凭证，不等同于发票；如需发票请向机构申请。退费以实际到账为准。';
    // 退费凭证作废判定：关联退费申请存在且状态不是「1 已退款」→ 这笔退费已被驳回/撤销，凭证作废
    if ($isRefund) {
        try {
            $q = $pdo->prepare("SELECT status FROM refund_apply WHERE finance_id=? LIMIT 1");
            $q->execute([$id]);
            $ra = $q->fetchColumn();
            if ($ra !== false && (int)$ra !== 1) $watermark = '作废';
        } catch (PDOException $e) { }
    }
} elseif ($type === 'cert') {
    $st = $pdo->prepare("SELECT s.*, c.no AS ct_no, c.start_date, c.end_date, c.total_lesson,
                                COALESCE(u.used,0) used,
                                (SELECT co.name FROM schedule sc LEFT JOIN course co ON sc.course_id = co.id
                                 WHERE sc.student_id = s.id ORDER BY sc.id DESC LIMIT 1) AS course_name
                         FROM student s
                         LEFT JOIN contract c ON c.id = (SELECT id FROM contract
                                 WHERE student_id = s.id AND status = 2 ORDER BY id DESC LIMIT 1)
                         LEFT JOIN (SELECT contract_id, -SUM(change_num) used FROM lesson_log
                                    WHERE type='上课消耗' GROUP BY contract_id) u ON u.contract_id = c.id
                         WHERE s.id=?");
    $st->execute([$id]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) { http_response_code(404); exit('学员不存在'); }
    $title = '结业证明';
    $no = 'JY' . date('Y') . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    $lines = [
        ['学员姓名', (string)$s['name']],
        ['培训项目', (string)($s['course_name'] ?? '') !== '' ? (string)$s['course_name'] : '羽毛球培训'],
        ['培训期限', ((string)$s['start_date'] !== '' ? (string)$s['start_date'] : '—') . ' 至 ' . ((string)$s['end_date'] !== '' ? (string)$s['end_date'] : '—')],
        ['合同编号', (string)$s['ct_no'] !== '' ? (string)$s['ct_no'] : '—'],
        ['累计完成课时', (string)(int)$s['used'] . ' 节（合同 ' . (int)$s['total_lesson'] . ' 节）'],
        ['签发日期', date('Y-m-d')],
    ];
    $footNote = '本证明由系统按考勤与课时流水自动生成，仅证明上述学员在本机构完成相应课时培训，不作为学历或职业资格证明。';
} elseif ($type === 'report') {
    // 学期成长报告（v14）：把「课时消耗 + 出勤 + 点评 + 成长档案」四块拼成一页可打印的成长记录
    $st = $pdo->prepare("SELECT * FROM student WHERE id=?");
    $st->execute([$id]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) { http_response_code(404); exit('学员不存在'); }
    $title = '学期成长报告';
    $no = 'CR' . date('Y') . str_pad((string)$id, 4, '0', STR_PAD_LEFT);

    // 生效合同（最近一份）
    $st = $pdo->prepare("SELECT * FROM contract WHERE student_id=? AND status=2 ORDER BY id DESC LIMIT 1");
    $st->execute([$id]);
    $ct = $st->fetch(PDO::FETCH_ASSOC) ?: [];

    // 累计完成课时（上课消耗）
    $st = $pdo->prepare("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE student_id=? AND type='上课消耗'");
    $st->execute([$id]);
    $usedCnt = (int)$st->fetchColumn();

    // 出勤：1 出勤 2 迟到 0 缺席
    $att = [1 => 0, 2 => 0, 0 => 0];
    $st = $pdo->prepare("SELECT status, COUNT(*) c FROM attendance WHERE student_id=? GROUP BY status");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (int)$r['status'];
        if (isset($att[$k])) $att[$k] = (int)$r['c'];
    }
    $attTotal = $att[1] + $att[2] + $att[0];
    $attRate = $attTotal > 0 ? round(($att[1] + $att[2]) / $attTotal * 100, 1) : null;

    // 课后点评：条数 / 平均分 / 最近 5 条
    $st = $pdo->prepare("SELECT r.content, r.tags, r.score, r.created_at, c.name AS coach_name
                         FROM lesson_review r LEFT JOIN coach c ON r.coach_id = c.id
                         WHERE r.student_id=? AND IFNULL(r.deleted_at,'')='' ORDER BY r.id DESC LIMIT 5");
    $st->execute([$id]);
    $reviews = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT COUNT(*) n, COALESCE(AVG(CASE WHEN score>0 THEN score END),0) avg_score
                         FROM lesson_review WHERE student_id=? AND IFNULL(deleted_at,'')=''");
    $st->execute([$id]);
    $rvAgg = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'avg_score' => 0];

    // 成长档案（体测/技术等级），最近 4 条
    $st = $pdo->prepare("SELECT * FROM student_eval WHERE student_id=? AND IFNULL(deleted_at,'')='' ORDER BY eval_date DESC, id DESC LIMIT 4");
    $st->execute([$id]);
    $evals = $st->fetchAll(PDO::FETCH_ASSOC);

    $rep = [
        'stu' => $s, 'ct' => $ct, 'used' => $usedCnt, 'att' => $att, 'attTotal' => $attTotal, 'attRate' => $attRate,
        'reviews' => $reviews, 'rvN' => (int)$rvAgg['n'], 'rvAvg' => round((float)$rvAgg['avg_score'], 1), 'evals' => $evals,
    ];
    $lines = [
        ['学员姓名', (string)$s['name']],
        ['级别', trim((string)$s['level']) !== '' ? (string)$s['level'] : '—'],
        ['合同期限', isset($ct['start_date']) && ($ct['start_date'] !== '' || $ct['end_date'] !== '')
            ? ((string)$ct['start_date'] ?: '—') . ' 至 ' . ((string)$ct['end_date'] ?: '—') : '—'],
        ['累计完成课时', (int)$usedCnt . ' 节' . (isset($ct['total_lesson']) ? '（合同 ' . (int)$ct['total_lesson'] . ' 节）' : '')],
        ['出勤率', $attRate === null ? '—（暂无考勤记录）' : $attRate . '%（出勤 ' . $att[1] . ' / 迟到 ' . $att[2] . ' / 缺席 ' . $att[0] . '）'],
        ['课后点评', $rep['rvN'] . ' 条' . ($rep['rvAvg'] > 0 ? '，平均 ' . $rep['rvAvg'] . ' 分' : '')],
        ['报告日期', date('Y-m-d')],
    ];
    $footNote = '本报告由系统按考勤、课时流水、课后点评与成长档案自动汇总生成，仅供家长了解孩子阶段学习情况，不作为升学或资格证明。';
} else {
    http_response_code(400);
    exit('不支持的打印类型');
}

// ---------- 打印留痕（v14）----------
$prevTimes = 0; $firstPrint = null;
try {
    $q = $pdo->prepare("SELECT COUNT(*) c, MIN(printed_at) f FROM print_log WHERE doc_type=? AND doc_id=?");
    $q->execute([$type, $docId]);
    $pr = $q->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'f' => ''];
    $prevTimes = (int)$pr['c'];
    $firstPrint = (string)$pr['f'];
    $pdo->prepare("INSERT INTO print_log(doc_type,doc_id,doc_no,printed_by,printed_at,ip) VALUES(?,?,?,?,?,?)")
        ->execute([$type, $docId, $no, (string)$admin['username'], date('Y-m-d H:i:s'), (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
    if ($prevTimes > 0) {
        log_operation('凭证重打', '类型=' . $title . ' 编号=' . $no . ' 第 ' . ($prevTimes + 1) . ' 次打印 操作人=' . $admin['username']);
    }
} catch (PDOException $e) { /* 留痕失败不影响凭证本身 */ }
$isReprint = $prevTimes > 0;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title><?= xclean($title) ?><?= $isReprint ? '（重打）' : '' ?> - <?= xclean($_siteName) ?></title>
<style>
    body { font-family: "Microsoft YaHei", "SimSun", serif; color: #000; margin: 0; padding: 18px; background: #f0f0f0; }
    .sheet { position: relative; width: 190mm; min-height: 130mm; margin: 0 auto; background: #fff; padding: 14mm 12mm; box-sizing: border-box; overflow: hidden; }
    h1 { font-size: 22px; text-align: center; letter-spacing: 6px; margin: 0 0 6px; font-weight: bold; }
    .sub { text-align: center; font-size: 12px; margin-bottom: 4px; }
    .meta { display: table; width: 100%; font-size: 12px; margin-bottom: 10px; }
    .meta span { display: table-cell; }
    .meta .r { text-align: right; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { border: 1px solid #000; padding: 6px 8px; }
    th { text-align: left; width: 26%; background: none; font-weight: normal; }
    .items th, .items td { text-align: center; }
    .items th { width: auto; }
    .total { text-align: right; font-size: 14px; font-weight: bold; }
    .foot { font-size: 11px; color: #333; margin-top: 10px; line-height: 1.7; }
    .sign { margin-top: 18mm; display: table; width: 100%; font-size: 13px; }
    .sign div { display: table-cell; width: 50%; }
    .sign .r { text-align: right; }
    .toolbar { text-align: center; margin: 12px 0; }
    .toolbar button, .toolbar a { font-size: 13px; padding: 6px 16px; margin: 0 6px; cursor: pointer; }
    .stamp { margin-top: 10mm; text-align: right; font-size: 12px; color: #333; }
    .reprint { margin: 0 0 8px; padding: 4px 8px; border: 1px dashed #c62828; color: #c62828; font-size: 12px; text-align: center; }
    .wm { position: absolute; left: 50%; top: 46%; transform: translate(-50%, -50%) rotate(-28deg);
          font-size: 86px; font-weight: bold; letter-spacing: 14px; color: rgba(198, 40, 40, .16);
          pointer-events: none; white-space: nowrap; }
    .sec { margin-top: 10px; font-size: 13px; font-weight: bold; }
    .rv { font-size: 12px; line-height: 1.7; border-bottom: 1px dashed #999; padding: 4px 0; }
    @media print {
        body { background: #fff; padding: 0; }
        .sheet { width: auto; min-height: auto; margin: 0; padding: 0; box-shadow: none; }
        .toolbar { display: none; }
        @page { size: A4; margin: 18mm; }
    }
</style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">打印 / 另存为 PDF</button>
    <a href="<?= site_url($type === 'cert' ? 'admin/people.php' : ($type === 'report' ? 'admin/people.php' : 'admin/finance.php')) ?>">返回</a>
</div>
<div class="sheet">
    <?php if ($watermark !== ''): ?><div class="wm"><?= xclean($watermark) ?></div><?php endif; ?>
    <?php if ($isReprint): ?>
        <div class="reprint">重打件 · 本文书此前已打印 <?= $prevTimes ?> 次<?= $firstPrint !== '' ? '（首次打印：' . xclean($firstPrint) . '）' : '' ?> · 本次为第 <?= $prevTimes + 1 ?> 次</div>
    <?php endif; ?>
    <h1><?= xclean($title) ?></h1>
    <div class="sub"><?= xclean($_siteName) ?><?= $license !== '' ? '　办学许可证号：' . xclean($license) : '' ?></div>
    <div class="sub"><?= xclean($addr) ?><?= $phone !== '' ? '　电话：' . xclean($phone) : '' ?></div>
    <div class="meta">
        <span>编号：<?= xclean($no) ?></span>
        <span class="r">开具人：<?= xclean((string)$admin['username']) ?></span>
    </div>

    <?php if ($type === 'receipt'): ?>
        <table>
            <?php foreach ($lines as $l): ?>
                <tr><th><?= xclean($l[0]) ?></th><td><?= xclean($l[1]) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <table class="items" style="margin-top:10px">
            <tr><?php foreach ($rows['head'] as $h): ?><th><?= xclean($h) ?></th><?php endforeach; ?></tr>
            <?php foreach ($rows['body'] as $r): ?>
                <tr><?php foreach ($r as $c): ?><td><?= xclean((string)$c) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            <tr><td class="total" colspan="2">合计：￥<?= xclean($rows['total']) ?></td></tr>
        </table>
    <?php elseif ($type === 'cert'): ?>
        <p style="font-size:14px;line-height:2;text-indent:2em">
            兹证明 <b><?= xclean((string)$s['name']) ?></b> 于
            <?= xclean((string)$s['start_date'] !== '' ? (string)$s['start_date'] : '—') ?> 至
            <?= xclean((string)$s['end_date'] !== '' ? (string)$s['end_date'] : '—') ?>
            在本机构参加 <b><?= xclean((string)($s['course_name'] ?? '') !== '' ? (string)($s['course_name'] ?? '') : '羽毛球') ?></b> 培训，
            累计完成课时 <b><?= (int)$s['used'] ?></b> 节，学习期满，准予结业。
        </p>
        <table style="margin-top:10px">
            <?php foreach ($lines as $l): ?>
                <tr><th><?= xclean($l[0]) ?></th><td><?= xclean($l[1]) ?></td></tr>
            <?php endforeach; ?>
        </table>
    <?php else: /* report */ ?>
        <table>
            <?php foreach ($lines as $l): ?>
                <tr><th><?= xclean($l[0]) ?></th><td><?= xclean($l[1]) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <div class="sec">教练点评（最近 <?= count($rep['reviews']) ?> 条）</div>
        <?php if (!$rep['reviews']): ?>
            <div class="rv" style="color:#666">暂无课后点评记录。</div>
        <?php else: foreach ($rep['reviews'] as $rv): ?>
            <div class="rv">
                <span style="color:#666"><?= xclean(mb_substr((string)$rv['created_at'], 0, 10)) ?> · <?= xclean((string)$rv['coach_name']) ?><?= (int)$rv['score'] > 0 ? ' · 家长评 ' . (int)$rv['score'] . ' 分' : '' ?></span><br>
                <?= nl2br(xclean((string)$rv['content'])) ?>
                <?php if (trim((string)$rv['tags']) !== ''): ?><span style="color:#666">［<?= xclean((string)$rv['tags']) ?>］</span><?php endif; ?>
            </div>
        <?php endforeach; endif; ?>

        <div class="sec">成长档案（体测 / 技术评估）</div>
        <?php if (!$rep['evals']): ?>
            <div class="rv" style="color:#666">暂无体测或成长档案记录。</div>
        <?php else: ?>
            <table class="items" style="margin-top:4px">
                <tr><th>日期</th><th>身高cm</th><th>体重kg</th><th>握力kg</th><th>立定跳远cm</th><th>往返跑s</th><th>评语</th></tr>
                <?php foreach ($rep['evals'] as $ev): ?>
                <tr>
                    <td><?= xclean((string)$ev['eval_date']) ?></td>
                    <td><?= (float)$ev['height'] > 0 ? number_format((float)$ev['height'], 1) : '—' ?></td>
                    <td><?= (float)$ev['weight'] > 0 ? number_format((float)$ev['weight'], 1) : '—' ?></td>
                    <td><?= (float)$ev['grip'] > 0 ? number_format((float)$ev['grip'], 1) : '—' ?></td>
                    <td><?= (float)$ev['jump'] > 0 ? number_format((float)$ev['jump'], 1) : '—' ?></td>
                    <td><?= (float)$ev['shuttle'] > 0 ? number_format((float)$ev['shuttle'], 1) : '—' ?></td>
                    <td style="text-align:left"><?= xclean(mb_substr((string)$ev['comment'], 0, 40)) ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    <?php endif; ?>

    <div class="sign">
        <div>学员（监护人）签字：______________</div>
        <div class="r">机构（盖章）：______________</div>
    </div>
    <div class="stamp"><?= xclean($_siteName) ?>　<?= date('Y 年 m 月 d 日') ?></div>

    <div class="foot">
        <?= xclean($footNote) ?><br>
        <?= $credit !== '' ? '统一社会信用代码：' . xclean($credit) . '<br>' : '' ?>
        验真：本单据编号与系统记录一一对应，可在后台「财务管理 / 人员管理」按编号核对；本页每次打开均记入打印留痕。
    </div>
</div>
</body>
</html>