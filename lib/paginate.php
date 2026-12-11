<?php
/**
 * ============================================================================
 *  通用分页库（2026-12-10 新增）
 * ============================================================================
 *
 *  为什么要有它：学员/合同/课时流水这些列表原来都是 fetchAll() 全量取出，
 *  几千条数据一次性渲染，页面越来越慢，手机端更是直接卡死。
 *
 *  用法（三步）：
 *    list($page, $per, $offset) = page_ctx(20);            // ① 取页码与偏移
 *    $total = (int)$pdo->query(...)->fetchColumn();        // ② 单独查总数（带同样的 WHERE）
 *    $rows  = $pdo->prepare("... LIMIT $per OFFSET $offset"); // ③ 主查询带 LIMIT
 *    然后 <?= pager_html($total, $per, $page) ?>            // ④ 输出翻页条
 *
 *  约定：页码参数统一叫 page；翻页链接自动继承当前全部 GET 参数（筛选条件不丢）。
 */

/** 每页条数：?per=50 可临时放大，限制在 10~200 之间 */
function page_per(int $def = 20): int {
    $per = (int)($_GET['per'] ?? $def);
    if ($per < 10) $per = $def;
    if ($per > 200) $per = 200;
    return $per;
}

/** 当前页码（从 1 开始） */
function page_no(): int {
    $p = (int)($_GET['page'] ?? 1);
    return $p < 1 ? 1 : $p;
}

/** 一次取齐三个值，省得每页写三行 */
function page_ctx(int $def = 20): array {
    $per = page_per($def);
    $page = page_no();
    return [$page, $per, ($page - 1) * $per];
}

/**
 * 输出翻页条。总数不足一页时返回空串（不占版面）。
 * $over 可覆盖/追加链接参数（例如强制带上某个筛选值）。
 */
function pager_html(int $total, int $per, int $page, array $over = []): string {
    if ($per < 1) $per = 20;
    $pages = (int)ceil($total / $per);
    if ($pages < 1) $pages = 1;
    if ($page > $pages) $page = $pages;

    // 链接基础：当前脚本 + 当前全部 GET（去掉 page），避免翻页丢筛选条件
    $qs = $_GET;
    unset($qs['page']);
    foreach ($over as $k => $v) {
        if ($v === null || $v === '') { unset($qs[$k]); } else { $qs[$k] = (string)$v; }
    }
    $script = ltrim((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/');
    $mk = function (int $p) use ($qs, $script): string {
        $q = $qs;
        if ($p > 1) $q['page'] = $p;
        $query = http_build_query($q);
        return site_url($script . ($query !== '' ? '?' . $query : ''));
    };

    $from = $total > 0 ? ($page - 1) * $per + 1 : 0;
    $to   = min($total, $page * $per);
    $h  = '<div class="pager">';
    $h .= '<span class="pg-info">共 ' . $total . ' 条，第 ' . $page . '/' . $pages . ' 页';
    if ($total > 0) $h .= '（本页 ' . $from . '-' . $to . '）';
    $h .= '</span>';

    if ($pages > 1) {
        $btn = function (int $p, string $txt, bool $disabled = false, bool $cur = false) use ($mk): string {
            if ($disabled) return '<span class="pg-btn pg-off">' . $txt . '</span>';
            if ($cur)      return '<span class="pg-btn pg-cur">' . $txt . '</span>';
            return '<a class="pg-btn" href="' . $mk($p) . '">' . $txt . '</a>';
        };
        $h .= $btn(1, '首页', $page <= 1);
        $h .= $btn($page - 1, '‹ 上页', $page <= 1);
        // 页码窗口：当前页前后各 2 页
        $start = max(1, $page - 2);
        $end   = min($pages, $page + 2);
        if ($start > 1 && $start > 2) $h .= '<span class="pg-dot">…</span>';
        for ($i = $start; $i <= $end; $i++) $h .= $btn($i, (string)$i, false, $i === $page);
        if ($end < $pages && $end < $pages - 1) $h .= '<span class="pg-dot">…</span>';
        $h .= $btn($page + 1, '下页 ›', $page >= $pages);
        $h .= $btn($pages, '末页', $page >= $pages);
    }
    $h .= '</div>';
    return $h;
}