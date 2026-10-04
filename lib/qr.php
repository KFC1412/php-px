<?php
/**
 * 本地二维码生成（服务端）—— 离线，不依赖任何 CDN / 在线接口
 * ------------------------------------------------------------------
 * 底层库：lib/qrcode/qrcode.php（MIT License, Copyright (c) 2009 Kazuhiko Arase）
 * 本文件只做一层封装，解决底层库在 PHP 8 下的两个使用障碍：
 *   1) 版本锁定：底层默认 typeNumber = 1，稍长的文本会直接
 *      trigger_error(E_USER_ERROR) 致命退出，无法 try/catch；
 *      这里按标准容量公式自动挑最小可用版本。
 *   2) 输出单一：底层只提供 GD 位图，这里补上内嵌 SVG（矢量、体积极小、可无损缩放打印）。
 *
 * 用法：
 *   echo qr_svg('https://example.com/');                       // 内嵌 SVG，默认 160px
 *   echo qr_svg($text, ['size'=>200, 'margin'=>4, 'alt'=>'扫码预约']);
 *   $uri = qr_png_datauri($text, ['scale'=>6]);                // PNG DataURI（邮件/下载用）
 */

require_once __DIR__ . '/qrcode/qrcode.php';

/**
 * 纠错等级常量映射。等级越高越耐污损，但同版本容量越小。
 * L≈7%  M≈15%  Q≈25%  H≈30%
 */
function qr_ecl_const(string $ecl): int {
    switch (strtoupper($ecl)) {
        case 'L': return QR_ERROR_CORRECT_LEVEL_L;
        case 'Q': return QR_ERROR_CORRECT_LEVEL_Q;
        case 'H': return QR_ERROR_CORRECT_LEVEL_H;
        case 'M':
        default:  return QR_ERROR_CORRECT_LEVEL_M;
    }
}

/**
 * 8bit 字节模式下，指定「版本 + 纠错等级」能容纳的字节数。
 * 由 RS 块表推导，避免手抄标准容量表出错：
 *   可用位数 = 数据码字总数 × 8 − 模式指示符(4bit) − 长度指示符(8bit 或 16bit)
 */
function qr_byte_capacity(int $type, string $ecl): int {
    if ($type < 1) $type = 1;
    if ($type > 40) $type = 40;
    try {
        $blocks = QRRSBlock::getRSBlocks($type, qr_ecl_const($ecl));
    } catch (Throwable $e) {
        return 0;
    }
    $dataBytes = 0;
    foreach ($blocks as $b) {
        $dataBytes += $b->getDataCount();
    }
    $lenBits = $type <= 9 ? 8 : 16;          // 版本 10 起长度指示符升为 16 位
    $cap = intdiv($dataBytes * 8 - 4 - $lenBits, 8);
    return $cap > 0 ? $cap : 0;
}

/**
 * 找到能容纳 $bytes 字节的最小版本号（1~40）。超出 40 版容量时返回 40（由底层报错）。
 */
function qr_min_type(int $bytes, string $ecl): int {
    for ($t = 1; $t <= 40; $t++) {
        if (qr_byte_capacity($t, $ecl) >= $bytes) return $t;
    }
    return 40;
}

/**
 * 生成二维码矩阵。
 * @return array{count:int,type:int,ecl:string,matrix:array<int,array<int,int>>}
 */
function qr_matrix(string $text, string $ecl = 'M'): array {
    // 单次请求内缓存：列表页同一文本可能被多次渲染
    static $cache = [];
    $key = $ecl . "\0" . $text;
    if (isset($cache[$key])) return $cache[$key];

    $ecl  = strtoupper($ecl);
    $type = qr_min_type(strlen($text), $ecl);

    $q = new QRCode();
    $q->setTypeNumber($type);
    $q->setErrorCorrectLevel(qr_ecl_const($ecl));
    // 强制字节模式：中文/UTF-8 或含符号时行为一致（自动模式会改写容量估算）
    $q->addData($text, QR_MODE_8BIT_BYTE);
    $q->make();

    $n = $q->getModuleCount();
    $matrix = [];
    for ($r = 0; $r < $n; $r++) {
        $row = [];
        for ($c = 0; $c < $n; $c++) {
            $row[] = $q->isDark($r, $c) ? 1 : 0;
        }
        $matrix[] = $row;
    }
    return $cache[$key] = ['count' => $n, 'type' => $type, 'ecl' => $ecl, 'matrix' => $matrix];
}

/** 生成内嵌 SVG 二维码（推荐：矢量、保留任意缩放清晰度、体积通常 < 2KB） */
function qr_svg(string $text, array $opt = []): string {
    $ecl    = (string)($opt['ecl'] ?? 'M');
    $size   = (int)($opt['size'] ?? 160);        // 显示边长（px），受 CSS max-width 约束可自适应
    $margin = (int)($opt['margin'] ?? 2);        // 静默区（模块数），规范建议 4，页面上 2 更紧凑
    $dark   = (string)($opt['dark'] ?? '#000000');
    $light  = (string)($opt['light'] ?? '#ffffff');
    $class  = (string)($opt['class'] ?? 'qr-img');
    $alt    = (string)($opt['alt'] ?? '二维码');
    if ($size < 40)  $size = 40;
    if ($margin < 0) $margin = 0;

    $m     = qr_matrix($text, $ecl);
    $n     = $m['count'];
    $total = $n + $margin * 2;

    // 逐行把连续暗模块合并成一条 path 子路径（比 <rect> 体积小一个数量级，
    // 如 21x21 的版本 1 二维码：rect 版 ~5KB，path 版 ~1.5KB）
    $d = '';
    for ($r = 0; $r < $n; $r++) {
        $row = $m['matrix'][$r];
        $c = 0;
        while ($c < $n) {
            if (!$row[$c]) { $c++; continue; }
            $start = $c;
            while ($c < $n && $row[$c]) $c++;
            $w = $c - $start;
            $d .= 'M' . ($start + $margin) . ' ' . ($r + $margin) . 'h' . $w . 'v1h-' . $w . 'z';
        }
    }

    return '<svg class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"'
         . ' xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '"'
         . ' viewBox="0 0 ' . $total . ' ' . $total . '"'
         . ' shape-rendering="crispEdges" role="img"'
         . ' aria-label="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '">'
         . '<path fill="' . $light . '" d="M0 0h' . $total . 'v' . $total . 'h-' . $total . 'z"/>'
         . '<path fill="' . $dark . '" d="' . $d . '"/>'
         . '</svg>';
}

/** 生成 PNG DataURI（需要 GD；用于下载、邮件内嵌等必须位图的场景） */
function qr_png_datauri(string $text, array $opt = []): string {
    if (!function_exists('imagecreatetruecolor')) return '';
    $ecl    = (string)($opt['ecl'] ?? 'M');
    $scale  = (int)($opt['scale'] ?? 6);         // 每个模块的像素数
    $margin = (int)($opt['margin'] ?? 4);
    if ($scale < 2) $scale = 2;

    $m     = qr_matrix($text, $ecl);
    $n     = $m['count'];
    $total = $n + $margin * 2;
    $px    = $total * $scale;

    $img = imagecreatetruecolor($px, $px);
    $white = imagecolorallocate($img, 255, 255, 255);
    $black = imagecolorallocate($img, 0, 0, 0);
    imagefilledrectangle($img, 0, 0, $px - 1, $px - 1, $white);
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            if (!$m['matrix'][$r][$c]) continue;
            $x1 = ($c + $margin) * $scale;
            $y1 = ($r + $margin) * $scale;
            imagefilledrectangle($img, $x1, $y1, $x1 + $scale - 1, $y1 + $scale - 1, $black);
        }
    }
    ob_start();
    imagepng($img);
    $bin = (string)ob_get_clean();
    imagedestroy($img);
    return 'data:image/png;base64,' . base64_encode($bin);
}

/** 便捷：直接输出 <img> 标签（默认用 SVG DataURI，体积小且不需 GD） */
function qr_img(string $text, array $opt = []): string {
    $size  = (int)($opt['size'] ?? 160);
    $alt   = (string)($opt['alt'] ?? '二维码');
    $class = (string)($opt['class'] ?? 'qr-img');
    $svg   = qr_svg($text, ['size' => $size, 'margin' => (int)($opt['margin'] ?? 2), 'ecl' => (string)($opt['ecl'] ?? 'M'), 'alt' => $alt]);
    return '<img class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" width="' . $size . '" height="' . $size . '"'
         . ' alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '"'
         . ' src="data:image/svg+xml;base64,' . base64_encode($svg) . '">';
}

/** 二维码版本信息（调试/测试用） */
function qr_info(string $text, string $ecl = 'M'): array {
    $m = qr_matrix($text, $ecl);
    return ['version' => $m['type'], 'modules' => $m['count'], 'ecl' => $m['ecl'], 'bytes' => strlen($text)];
}
