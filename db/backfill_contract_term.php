<?php
/**
 * 一次性回填：从合同正文里取出「培训期限」写进 contract.start_date / end_date
 * ============================================================================
 * 背景：v9 之前培训期限只渲染进正文，库里没有字段，导致「一键续签」拿不到原周期，
 * 只能退化成「从今天起 365 天」。本脚本把历史合同正文里的期限补回字段。
 *
 * 用法：
 *     php db/backfill_contract_term.php          # 只补 start_date/end_date 为空的合同
 *     php db/backfill_contract_term.php --dry    # 只列出会改什么，不写库
 *
 * 取不到的（正文被手工改过、格式不符）保持为空并逐条打印，绝不猜。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本只允许命令行执行\n");
}

require __DIR__ . '/../config.php';

$dry = in_array('--dry', $argv, true);
$pdo = db();

$rows = $pdo->query("SELECT id, no, content, start_date, end_date FROM contract ORDER BY id")->fetchAll();
$fixed = 0; $skip = 0; $fail = [];

foreach ($rows as $r) {
    // 已经填过的不动（人工填写的优先）
    if ((string)$r['start_date'] !== '' && (string)$r['end_date'] !== '') { $skip++; continue; }

    $s = ''; $e = '';
    // 模板固定句式：培训期限自{{start_date}}起至{{end_date}}止
    if (preg_match('/自\s*(\d{4}-\d{2}-\d{2})\s*起\s*至\s*(\d{4}-\d{2}-\d{2})\s*止/u', (string)$r['content'], $m)) {
        $s = $m[1]; $e = $m[2];
    } elseif (preg_match('/(\d{4})\s*年\s*(\d{1,2})\s*月\s*(\d{1,2})\s*日\s*[至到\-—~]\s*(\d{4})\s*年\s*(\d{1,2})\s*月\s*(\d{1,2})\s*日/u', (string)$r['content'], $m)) {
        // 兼容「2026年3月1日至2026年6月1日」这类手写格式
        $s = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        $e = sprintf('%04d-%02d-%02d', $m[4], $m[5], $m[6]);
    }

    if ($s === '' || $e === '') { $fail[] = $r['no'] . "(ID={$r['id']})"; continue; }

    echo "  {$r['no']} (ID={$r['id']})  →  {$s} ~ {$e}\n";
    if (!$dry) {
        $pdo->prepare("UPDATE contract SET start_date=?, end_date=?, updated_at=?
                       WHERE id=? AND (start_date='' OR end_date='')")
            ->execute([$s, $e, date('Y-m-d H:i:s'), (int)$r['id']]);
        // 命令行里没有登录态，不写 operation_log（它依赖当前管理员），改记独立日志文件
        @file_put_contents(__DIR__ . '/../logs/backfill.log',
            date('Y-m-d H:i:s') . " 合同={$r['no']} ID={$r['id']} 期限={$s}~{$e}\n", FILE_APPEND);
    }
    $fixed++;
}

printf("\n待补 %d 条，已填跳过 %d 条，取不到 %d 条%s\n",
    $fixed, $skip, count($fail), $dry ? '（--dry 未写库）' : '');
if ($fail) echo '  取不到：' . implode('、', $fail) . "\n";