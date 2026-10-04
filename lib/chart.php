<?php
/**
 * 纯手写 SVG 图表库（服务端渲染）
 * ------------------------------------------------------------------
 * 项目铁律：不引入任何前端框架 / 图表库 / CDN。
 * 所有图表都由 PHP 直接生成内联 SVG —— 矢量、可打印、无网络请求、
 * 不依赖 JS，因此在关闭 JS 的手机上也能正常显示。
 *
 * 对外函数：
 *   chart_line($labels, $series, $opt)   折线图（多序列）
 *   chart_bar($labels, $series, $opt)    柱状图（1~2 序列并列）
 *   chart_hbar($items, $opt)             横向条形排行
 *   chart_donut($items, $opt)            环形占比
 *   chart_spark($values, $opt)           迷你趋势线（无坐标轴）
 *   chart_empty($text, $height)          空数据占位
 *
 * 约定：
 *   $series = [['name'=>'缴费','color'=>'#1565c0','values'=>[1,2,3]], ...]
 *   $items  = [['label'=>'张三','value'=>48,'sub'=>'¥4800'], ...]
 * 所有图表外层为 <div class="chart-wrap">（见 common.css），
 * 窄屏时容器横向滚动，避免整张图被压到看不清字。
 */

/** 图表配色：与站点主色一致（蓝为主，绿/橙/红表正负） */
const CHART_COLORS = ['#1565c0', '#43a047', '#fb8c00', '#c62828', '#7b1fa2', '#00838f', '#5d4037', '#546e7a'];

const CHART_AXIS_COLOR = '#ddd';
const CHART_TEXT_COLOR = '#777';

/** HTML 转义 */
function chart_esc($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** 坐标轴刻度文案：上万折算成「万」，上千折算成「千」，避免挤在一起 */
function chart_num(float $v, int $dec = 0): string {
    $v = (float)$v;
    if (abs($v) >= 10000) {
        $s = number_format($v / 10000, 1, '.', '');
        return rtrim(rtrim($s, '0'), '.') . '万';
    }
    if (abs($v) >= 1000) {
        $s = number_format($v / 1000, 1, '.', '');
        return rtrim(rtrim($s, '0'), '.') . '千';
    }
    return number_format($v, $dec, '.', '');
}

/** 数值标签：金额保留两位，其余取整 */
function chart_val(float $v, int $dec = 0): string {
    return number_format($v, $dec, '.', ',');
}

/**
 * 把最大值向上取整到一个"好看"的刻度（1/1.2/1.5/2/2.5/3/4/5/6/8/10 × 10^n）。
 * 这样 Y 轴刻度都是整数，不会出现 1234.56 这种难读的数字。
 */
function chart_nice_max(float $max): float {
    if ($max <= 0) return 1;
    $exp  = floor(log10($max));
    $base = pow(10, $exp);
    $n    = $max / $base;
    foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $step) {
        if ($n <= $step + 1e-9) return $step * $base;
    }
    return 10 * $base;
}

/** 各序列的最大值 */
function chart_max_of(array $series): float {
    $m = 0.0;
    foreach ($series as $s) {
        foreach (($s['values'] ?? []) as $v) {
            $v = (float)$v;
            if ($v > $m) $m = $v;
        }
    }
    return $m;
}

/** 空数据占位（保持与其他图表一致的高度感） */
function chart_empty(string $text = '暂无数据', int $height = 160): string {
    $h = max(80, $height);
    return '<div class="chart-wrap"><svg viewBox="0 0 680 ' . $h . '" width="100%" role="img" aria-label="' . chart_esc($text) . '">'
        . '<text x="340" y="' . ($h / 2) . '" text-anchor="middle" dominant-baseline="central" font-size="13" fill="#aaa">'
        . chart_esc($text) . '</text></svg></div>';
}

/** 图例（HTML，不用 SVG 画，便于换行与点选） */
function chart_legend(array $series): string {
    if (count($series) < 2) return '';
    $out = '<div class="chart-legend">';
    foreach ($series as $s) {
        $out .= '<span><i style="background:' . chart_esc($s['color'] ?? CHART_COLORS[0]) . '"></i>'
              . chart_esc($s['name'] ?? '') . '</span>';
    }
    return $out . '</div>';
}

/**
 * 折线图（多序列）
 * $opt: height(默认220) unit(单位后缀，用于提示) area(bool 是否填充) dec(数值小数位)
 */
function chart_line(array $labels, array $series, array $opt = []): string {
    $n = count($labels);
    if ($n === 0 || !$series) return chart_empty('暂无数据', (int)($opt['height'] ?? 220));

    $W = 680;
    $H = (int)($opt['height'] ?? 220);
    $padL = 52; $padR = 14; $padT = 14; $padB = 30;
    $plotW = $W - $padL - $padR;
    $plotH = $H - $padT - $padB;

    $yMax = chart_nice_max(chart_max_of($series));
    $steps = 4;

    $svg  = '<div class="chart-wrap">' . chart_legend($series);
    $svg .= '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="折线图">';

    // 横向网格 + Y 轴刻度
    for ($i = 0; $i <= $steps; $i++) {
        $v = $yMax * $i / $steps;
        $y = $padT + $plotH * (1 - $i / $steps);
        $svg .= '<line x1="' . $padL . '" y1="' . round($y, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($y, 1) . '" stroke="' . CHART_AXIS_COLOR . '" stroke-width="0.5"/>';
        $svg .= '<text x="' . ($padL - 6) . '" y="' . round($y, 1) . '" text-anchor="end" dominant-baseline="central" font-size="10" fill="' . CHART_TEXT_COLOR . '">' . chart_num($v) . '</text>';
    }

    // X 轴刻度：标签多时隔位显示，避免重叠
    $stepX = $n > 1 ? $plotW / ($n - 1) : 0;
    $skip  = $n > 14 ? 2 : 1;
    for ($i = 0; $i < $n; $i++) {
        if ($i % $skip !== 0 && $i !== $n - 1) continue;
        $x = $n > 1 ? $padL + $stepX * $i : $padL + $plotW / 2;
        $svg .= '<text x="' . round($x, 1) . '" y="' . ($H - $padB + 14) . '" text-anchor="middle" font-size="10" fill="' . CHART_TEXT_COLOR . '">' . chart_esc($labels[$i]) . '</text>';
    }

    // 各序列的折线
    foreach ($series as $si => $s) {
        $color = $s['color'] ?? CHART_COLORS[$si % count(CHART_COLORS)];
        $vals  = array_values($s['values'] ?? []);
        $pts   = [];
        for ($i = 0; $i < $n; $i++) {
            $v = (float)($vals[$i] ?? 0);
            $x = $n > 1 ? $padL + $stepX * $i : $padL + $plotW / 2;
            $y = $padT + $plotH * (1 - ($yMax > 0 ? $v / $yMax : 0));
            $pts[] = [round($x, 1), round($y, 1)];
        }
        $d = '';
        foreach ($pts as $k => $p) { $d .= ($k === 0 ? 'M' : 'L') . $p[0] . ' ' . $p[1]; }

        if (!empty($opt['area'])) {
            $first = $pts[0]; $last = $pts[count($pts) - 1];
            $baseY = $padT + $plotH;
            $svg .= '<path d="' . $d . 'L' . $last[0] . ' ' . $baseY . 'L' . $first[0] . ' ' . $baseY . 'Z" fill="' . $color . '" opacity="0.10"/>';
        }
        $svg .= '<path d="' . $d . '" fill="none" stroke="' . $color . '" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"/>';

        // 数据点：点太多时省略，避免糊成一片
        if ($n <= 14) {
            foreach ($pts as $p) {
                $svg .= '<circle cx="' . $p[0] . '" cy="' . $p[1] . '" r="2.4" fill="#fff" stroke="' . $color . '" stroke-width="1.6"><title>'
                      . chart_esc($s['name'] ?? '') . '</title></circle>';
            }
        }
    }

    // 基线
    $svg .= '<line x1="' . $padL . '" y1="' . ($padT + $plotH) . '" x2="' . ($W - $padR) . '" y2="' . ($padT + $plotH) . '" stroke="#bbb" stroke-width="0.8"/>';
    $svg .= '</svg></div>';
    return $svg;
}

/**
 * 柱状图（1~2 个序列并列）
 * $opt: height(默认220) dec(数值小数位)
 */
function chart_bar(array $labels, array $series, array $opt = []): string {
    $n = count($labels);
    if ($n === 0 || !$series) return chart_empty('暂无数据', (int)($opt['height'] ?? 220));

    $W = 680;
    $H = (int)($opt['height'] ?? 220);
    $padL = 52; $padR = 14; $padT = 14; $padB = 30;
    $plotW = $W - $padL - $padR;
    $plotH = $H - $padT - $padB;

    $yMax = chart_nice_max(chart_max_of($series));
    $steps = 4;
    $sc = count($series);

    $svg  = '<div class="chart-wrap">' . chart_legend($series);
    $svg .= '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="柱状图">';

    for ($i = 0; $i <= $steps; $i++) {
        $v = $yMax * $i / $steps;
        $y = $padT + $plotH * (1 - $i / $steps);
        $svg .= '<line x1="' . $padL . '" y1="' . round($y, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($y, 1) . '" stroke="' . CHART_AXIS_COLOR . '" stroke-width="0.5"/>';
        $svg .= '<text x="' . ($padL - 6) . '" y="' . round($y, 1) . '" text-anchor="end" dominant-baseline="central" font-size="10" fill="' . CHART_TEXT_COLOR . '">' . chart_num($v) . '</text>';
    }

    $groupW = $plotW / $n;
    $barW   = max(2.0, $groupW * 0.62 / $sc);
    $dec    = (int)($opt['dec'] ?? 0);
    $skip   = $n > 14 ? 2 : 1;

    foreach ($series as $si => $s) {
        $color = $s['color'] ?? CHART_COLORS[$si % count(CHART_COLORS)];
        $vals  = array_values($s['values'] ?? []);
        for ($i = 0; $i < $n; $i++) {
            $v = (float)($vals[$i] ?? 0);
            if ($v <= 0) continue;
            $h = $plotH * ($yMax > 0 ? $v / $yMax : 0);
            $cx = $padL + $groupW * $i + $groupW / 2;
            $x  = $cx - ($barW * $sc) / 2 + $barW * $si;
            $y  = $padT + $plotH - $h;
            $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($barW, 1) . '" height="' . round($h, 1)
                  . '" fill="' . $color . '" rx="1"><title>' . chart_esc($labels[$i] . ' · ' . ($s['name'] ?? '') . ' ' . chart_val($v, $dec)) . '</title></rect>';
        }
    }

    for ($i = 0; $i < $n; $i++) {
        if ($i % $skip !== 0 && $i !== $n - 1) continue;
        $cx = $padL + $groupW * $i + $groupW / 2;
        $svg .= '<text x="' . round($cx, 1) . '" y="' . ($H - $padB + 14) . '" text-anchor="middle" font-size="10" fill="' . CHART_TEXT_COLOR . '">' . chart_esc($labels[$i]) . '</text>';
    }

    $svg .= '<line x1="' . $padL . '" y1="' . ($padT + $plotH) . '" x2="' . ($W - $padR) . '" y2="' . ($padT + $plotH) . '" stroke="#bbb" stroke-width="0.8"/>';
    $svg .= '</svg></div>';
    return $svg;
}

/**
 * 横向条形排行（教练课时量、课程热度这类"排名"最适合）
 * $items: [['label'=>'张三','value'=>48,'sub'=>'¥4800','color'=>'#1565c0'], ...]
 * $opt:   barColor 单位 dec 空值文案
 */
function chart_hbar(array $items, array $opt = []): string {
    if (!$items) return chart_empty($opt['empty'] ?? '暂无数据', 120);

    $W = 680;
    $rowH = 34;
    $padT = 10; $padB = 10;
    $H = $padT + $padB + $rowH * count($items);
    $labelW = (int)($opt['labelW'] ?? 110);
    $valW   = (int)($opt['valW'] ?? 96);
    $barX   = 14 + $labelW;
    $barMax = $W - $barX - $valW - 14;

    $max = 0.0;
    foreach ($items as $it) { $max = max($max, (float)($it['value'] ?? 0)); }
    if ($max <= 0) $max = 1;

    $dec = (int)($opt['dec'] ?? 0);
    $defColor = $opt['barColor'] ?? CHART_COLORS[0];

    $svg  = '<div class="chart-wrap"><svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="' . chart_esc($opt['title'] ?? '条形排行图') . '">';
    foreach ($items as $i => $it) {
        $v   = (float)($it['value'] ?? 0);
        $y   = $padT + $rowH * $i;
        $barY = $y + 7;
        $w   = $max > 0 ? max(1.0, $barMax * $v / $max) : 0;
        $color = $it['color'] ?? $defColor;

        $svg .= '<text x="14" y="' . ($y + $rowH / 2) . '" dominant-baseline="central" font-size="12" fill="#444">'
              . chart_esc(mb_strimwidth((string)($it['label'] ?? ''), 0, 16, '…', 'UTF-8')) . '</text>';
        $svg .= '<rect x="' . $barX . '" y="' . $barY . '" width="' . $barMax . '" height="18" fill="#f1f3f6" rx="2"/>';
        $svg .= '<rect x="' . $barX . '" y="' . $barY . '" width="' . round($w, 1) . '" height="18" fill="' . $color . '" rx="2"><title>'
              . chart_esc($it['label'] ?? '') . ' ' . chart_val($v, $dec) . '</title></rect>';
        $svg .= '<text x="' . ($W - 14) . '" y="' . ($y + $rowH / 2) . '" text-anchor="end" dominant-baseline="central" font-size="12" font-weight="bold" fill="' . $color . '">'
              . chart_esc($it['sub'] ?? chart_val($v, $dec)) . '</text>';
    }
    $svg .= '</svg></div>';
    return $svg;
}

/**
 * 环形占比图（收入构成、课程类型占比）
 * $items: [['label'=>'私教','value'=>12,'color'=>'#1565c0'], ...]
 * $opt:   center 中心文案 unit dec
 */
function chart_donut(array $items, array $opt = []): string {
    $total = 0.0;
    foreach ($items as $it) { $total += (float)($it['value'] ?? 0); }
    if (!$items || $total <= 0) return chart_empty($opt['empty'] ?? '暂无数据', 180);

    $W = 680; $H = 200;
    $cx = 120; $cy = 100; $r = 62; $sw = 26;
    $circ = 2 * M_PI * $r;

    $svg = '<div class="chart-wrap"><svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="' . chart_esc($opt['title'] ?? '占比环形图') . '">';
    $acc = 0.0;
    foreach ($items as $i => $it) {
        $v = (float)($it['value'] ?? 0);
        if ($v <= 0) continue;
        $color = $it['color'] ?? CHART_COLORS[$i % count(CHART_COLORS)];
        $len   = $circ * $v / $total;
        // 用 stroke-dasharray 画弧；逆时针起点靠 dashoffset 控制
        $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . $color . '" stroke-width="' . $sw . '"'
              . ' stroke-dasharray="' . round($len, 2) . ' ' . round($circ - $len, 2) . '"'
              . ' stroke-dashoffset="' . round(-$acc, 2) . '"'
              . ' transform="rotate(-90 ' . $cx . ' ' . $cy . ')"><title>'
              . chart_esc($it['label'] ?? '') . ' ' . chart_val($v, (int)($opt['dec'] ?? 0)) . '</title></circle>';
        $acc += $len;
    }
    // 中心文案
    $svg .= '<text x="' . $cx . '" y="' . ($cy - 7) . '" text-anchor="middle" font-size="11" fill="' . CHART_TEXT_COLOR . '">' . chart_esc($opt['centerLabel'] ?? '合计') . '</text>';
    $svg .= '<text x="' . $cx . '" y="' . ($cy + 13) . '" text-anchor="middle" font-size="17" font-weight="bold" fill="#1565c0">'
          . chart_esc($opt['center'] ?? chart_num($total)) . '</text>';

    // 右侧图例（带数值与占比）
    $ly = 34;
    foreach ($items as $i => $it) {
        $v = (float)($it['value'] ?? 0);
        $color = $it['color'] ?? CHART_COLORS[$i % count(CHART_COLORS)];
        $pct = $total > 0 ? round($v / $total * 100, 1) : 0;
        $svg .= '<rect x="240" y="' . $ly . '" width="9" height="9" rx="2" fill="' . $color . '"/>';
        $svg .= '<text x="256" y="' . ($ly + 5) . '" dominant-baseline="central" font-size="12" fill="#444">'
              . chart_esc(mb_strimwidth((string)($it['label'] ?? ''), 0, 14, '…', 'UTF-8')) . '</text>';
        $svg .= '<text x="' . ($W - 20) . '" y="' . ($ly + 5) . '" text-anchor="end" dominant-baseline="central" font-size="12" fill="#666">'
              . chart_esc(chart_val($v, (int)($opt['dec'] ?? 0))) . '　' . $pct . '%</text>';
        $ly += 26;
    }
    $svg .= '</svg></div>';
    return $svg;
}

/**
 * 迷你趋势线（卡片内嵌，无坐标轴无标签）
 * $opt: height(默认36) color
 */
function chart_spark(array $values, array $opt = []): string {
    $n = count($values);
    if ($n < 2) return '';
    $W = 160; $H = (int)($opt['height'] ?? 36);
    $max = max(array_map('floatval', $values));
    $min = min(array_map('floatval', $values));
    $span = ($max - $min) > 0 ? ($max - $min) : 1;
    $color = $opt['color'] ?? CHART_COLORS[0];

    $d = '';
    foreach (array_values($values) as $i => $v) {
        $x = round($W * $i / ($n - 1), 1);
        $y = round($H - 3 - ($H - 6) * (((float)$v - $min) / $span), 1);
        $d .= ($i === 0 ? 'M' : 'L') . $x . ' ' . $y;
    }
    return '<svg class="chart-spark" viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" height="' . $H . '" role="img" aria-label="趋势">'
        . '<path d="' . $d . '" fill="none" stroke="' . $color . '" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round"/></svg>';
}
