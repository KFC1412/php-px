<?php
/**
 * CSV 导出（2026-12-15 新增）
 * ------------------------------------------------------------------
 * 为什么用 CSV 而不是 Excel：不引入任何第三方库（本项目禁框架/禁 CDN），
 * Excel 与 WPS 都能直接双击打开；带 UTF-8 BOM 可避免中文乱码。
 *
 * 两个必须处理的坑：
 *   1) BOM：不加 BOM，Excel 打开中文列名会变成乱码；
 *   2) 公式注入：单元格以 = + - @ 开头时，Excel 会当公式执行，
 *      学员姓名写成 `=1+1` 就能被计算 —— 统一在前面加单引号，导出即纯文本。
 */

/** 单元格安全化：去掉换行/制表符，公式前缀加单引号 */
function csv_cell($v): string {
    $s = (string)$v;
    // 换行会被 Excel 当成新行，压成空格
    $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $s);
    if ($s !== '' && strpos('=+-@', $s[0]) !== false) $s = "'" . $s;
    return $s;
}

/**
 * 直接输出 CSV 到浏览器（调用后必须 exit）
 * @param string $filename 不含扩展名，会拼成 xxx_20261215.csv
 * @param array  $header   表头文字
 * @param array  $rows     二维数组
 */
function csv_out(string $filename, array $header, array $rows): void {
    $safe = preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9_\-]+/u', '_', $filename);
    if ($safe === '' || $safe === null) $safe = 'export';
    $fname = $safe . '_' . date('Ymd_His') . '.csv';

    // 清掉可能存在的输出缓冲，避免 BOM 前混入空白导致 Excel 解析错列
    while (ob_get_level() > 0) { @ob_end_clean(); }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"; filename*=UTF-8\'\'' . rawurlencode($fname));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                 // UTF-8 BOM
    fputcsv($out, array_map('csv_cell', $header), ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_cell', $r), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/** 金额格式化（导出用两位小数，避免 Excel 显示 12.0000001） */
function csv_money($v): string {
    return number_format((float)$v, 2, '.', '');
}