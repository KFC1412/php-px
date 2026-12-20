<?php
/**
 * ============================================================================
 *  统一消息与错误出口（全站唯一真源）
 * ============================================================================
 *
 *  改造前的现状：每个页面各自维护一份 $msgMap 与一段内联的
 *      <?php if (isset($msgMap[$msg])): ?><div class="msg <?= ... ?>">…</div><?php endif; ?>
 *  同一句提示（尤其 err）在不同页面文案不同，样式类判定规则也各不相同
 *  （有的 `$msg==='err'?'err':'ok'`、有的 `in_array($msg,$okList)?'ok':'err'`），
 *  于是「改一处漏一处」几乎必然发生。
 *
 *  本文件把两件事收敛到一处：
 *    ① 文案 —— msg_sites() 注册表，按【渲染站点】分组（不是按码分组！
 *       `err` / `ok` 这类码在不同站点文案不同，按码分组必然改文案）；
 *    ② 样式 —— 每个站点声明 ok / warn / err 三组码 + 兜底 default，
 *       注册表里连「哪个码算成功」也只写一次。
 *
 *  站点划分原则：**同一个 $msgMap 且同一套样式规则的渲染点**才共用站点键；
 *  例如 admin/schedule.php 的两个渲染点连「哪些码算成功」都不一样
 *  （表单页含 unfinishok、列表页含 partok），所以拆成 .form / .list 两个键。
 *
 *  ⚠️ 三条约定（改动本文件前必须确认）：
 *    1. **文案一个字都不能动**。注册表与 .workbuddy/tests/_msg_legacy.php
 *       （改动前机器抽取的原始文案）逐条比对，由 _msg_equiv.php 守着。
 *    2. **样式类判定等价**。全部用 strict in_array；PHP 8 下字符串针与字符串
 *       数组用非 strict 的结果相同（原代码有的写 strict 有的没写），故等价。
 *    3. 未知码一律**不渲染**（与改造前 `isset($msgMap[$msg])` 行为一致），
 *       不抛错、不兜底成通用文案 —— 否则凭空多出一条从前没有的提示。
 */
// 由 config.php 统一 require_once，各页面不需要单独 require。
require_once __DIR__ . '/error_messages.php';

// ---------------------------------------------------------------------------
//  站点注册表
// ---------------------------------------------------------------------------
/** 取站点定义；不存在的站点返回空数组（调用方按「不渲染」处理） */
function msg_site(string $site): array {
    $all = msg_sites();
    return $all[$site] ?? [];
}

/**
 * 取某码在某站点的文案。未知码返回 ''。
 * 文案值可以是字符串，也可以是**闭包**（用于需要请求上下文的动态文案）。
 */
function msg_text(string $site, string $code): string {
    $s = msg_site($site);
    if (!isset($s['map'][$code])) return '';
    $v = $s['map'][$code];
    return (string)($v instanceof Closure ? $v() : $v);
}

/**
 * 取某码在某站点该用的样式类（ok / warn / err）。
 * 判定顺序与改造前的 `in_array($msg, $okList) ? 'ok' : 'err'` 一致。
 */
function msg_class(string $site, string $code): string {
    $s = msg_site($site);
    if (in_array($code, $s['ok']   ?? [], true)) return 'ok';
    if (in_array($code, $s['warn'] ?? [], true)) return 'warn';
    if (in_array($code, $s['err']  ?? [], true)) return 'err';
    return (string)($s['default'] ?? 'err');
}

/** 某站点是否存在该消息码（用于「有才渲染」的判断） */
function msg_has(string $site, string $code): bool {
    return msg_text($site, $code) !== '';
}

/**
 * 渲染一条提示。未知码返回 ''（页面原样渲染「什么都没有」，与改造前一致）。
 *
 * $opt:
 *   'msg'   => 显式指定消息码（默认取 $_GET['msg']）
 *   'text'  => 显式指定文案，跳过注册表（用于登录锁定这类运行时算出的提示）
 *   'class' => 强制样式类
 */
function msg_html(string $site, array $opt = []): string {
    $code = array_key_exists('msg', $opt) ? msg_code($opt['msg']) : msg_code($_GET['msg'] ?? '');
    if (array_key_exists('text', $opt)) {
        $text = msg_code($opt['text']);
    } else {
        $text = msg_text($site, $code);
    }
    if ($text === '') return '';
    $cls = (string)($opt['class'] ?? msg_class($site, $code));
    $html = '<div class="msg ' . $cls . '">' . xclean($text) . '</div>';
    // 一次性提示：渲染后立即把 URL 里的 msg 参数清掉（replaceState 不刷新、不进历史）。
    // 这样刷新页面 / 复制地址栏链接都不会再看到同一条提示 ——
    // 否则「保存成功」会因为 URL 残留而每次刷新都重播，误导用户以为又提交了一次。
    // 只删 msg，其他参数（act / page / student_id 等）原样保留；多渲染点重复执行无害。
    $html .= '<script>(function(){try{var u=new URL(location.href);'
           . 'if(u.searchParams.has("msg")){u.searchParams.delete("msg");'
           . 'history.replaceState(null,"",u.pathname+u.search+u.hash);}}catch(e){}})();</script>';
    return $html;
}

/**
 * 只渲染「属于本表单」的那几个码（同一页有两个表单时用）。
 *
 * 一个页面上有两处提示区时，两处都写 msg_html($site) 会把同一个 $_GET['msg']
 * 各渲染一遍 —— 提交密码表单成功后，下面的「基本资料」卡片也会冒出一条同文案的提示，
 * 看起来像"我刚保存的资料也成功了"。
 * 本函数把码收窄到本表单自己的那几个：当前 msg 不在 $codes 里就返回空串。
 *
 * ⚠️ 文案与样式仍然全部来自 msg_sites() 注册表（本函数只做"该不该渲染"的判断），
 *    页面不需要自己建 $msgMap、也不内联 <div class="msg">。
 */
function msg_html_only(string $site, array $codes): string {
    return in_array(msg_code($_GET['msg'] ?? ''), $codes, true) ? msg_html($site) : '';
}

/** 自由文本提示（数据库管理等页面用运行时拼出的文案，不走注册表） */
function msg_raw(string $text, string $cls = 'ok'): string {
    if ($text === '') return '';
    if (!in_array($cls, ['ok', 'err', 'warn', 'info'], true)) $cls = 'ok';
    return '<div class="msg ' . $cls . '">' . xclean($text) . '</div>';
}

/**
 * 把外部输入收敛成字符串消息码。
 * ⚠️ `?msg[]=x` 这类数组输入在改造前会让 `isset($msgMap[$msg])` 直接抛致命错误，
 *    这里统一收敛为 ''（页面不渲染提示），属于修 bug 而非改行为。
 */
function msg_code($v): string {
    if (is_array($v)) return '';
    return (string)$v;
}

// ---------------------------------------------------------------------------
//  致命错误页（403 / 404 / 500 …）
// ---------------------------------------------------------------------------

/** 标准错误码标题 */
function err_title(int $code): string {
    $m = [400 => '请求有误', 403 => '无权限访问', 404 => '页面不存在',
          405 => '请求方式不被允许', 429 => '请求过于频繁', 500 => '服务器内部错误'];
    return $m[$code] ?? ('错误 ' . $code);
}

/**
 * 输出统一错误页并结束请求。**保留 HTTP 状态码**（测试在断言 403/404）。
 *
 * ⚠️ 若在此之前已经有 HTML 输出（headers_sent()），状态码已无法再改，
 *    此时降级为纯文本 ── 与改造前 `http_response_code(); die('文案')` 的实际效果一致，
 *    不会出现「页面里嵌着半截 HTML」的情况。
 */
function err_page(int $code, string $title, string $detail = '', array $opt = []): void {
    $title = msg_code($title);
    if (headers_sent()) {
        echo $detail === '' ? $title : ($title . "\n" . $detail);
        exit;
    }
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');

    $siteName = '';
    // 站点名取不到也要能显示（本函数常在数据库出问题时被调用，绝不能在这里再抛异常）
    if (function_exists('site_config')) {
        try { $siteName = (string)(site_config('site_name') ?: ''); } catch (Throwable $e) { $siteName = ''; }
    }
    if ($siteName === '') $siteName = '羽毛球培训管理系统';
    $back = (string)($opt['back'] ?? '');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= xclean($title) ?> - <?= xclean($siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
<style>
/* 错误页自带样式：不依赖任何前台/后台布局，未登录状态也要能正常显示 */
body.err-body { background: #f5f6f8; margin: 0; padding: 0; }
.err-wrap { max-width: 560px; margin: 12vh auto 0; padding: 0 16px; }
.err-card { background: #fff; border: 1px solid #e0e0e0; border-radius: 6px; padding: 28px 24px; text-align: center; }
.err-code { font-size: 44px; font-weight: 700; color: #c62828; line-height: 1.1; }
.err-title { font-size: 18px; color: #222; margin: 12px 0 0; }
.err-detail { font-size: 13px; color: #666; margin-top: 10px; line-height: 1.7; word-break: break-all; }
.err-actions { margin-top: 22px; }
.err-actions a { display: inline-block; margin: 4px 6px; }
.err-brand { text-align: center; color: #999; font-size: 12px; margin-top: 14px; }
</style>
</head>
<body class="err-body">
<div class="err-wrap">
    <div class="err-card">
        <div class="err-code"><?= (int)$code ?></div>
        <div class="err-title"><?= xclean($title) ?></div>
        <?php if ($detail !== ''): ?><div class="err-detail"><?= xclean($detail) ?></div><?php endif; ?>
        <div class="err-actions">
            <?php if ($back !== ''): ?><a class="btn small" href="<?= xclean($back) ?>">返回</a><?php endif; ?>
            <a class="btn gray small" href="javascript:history.back()">上一页</a>
            <a class="btn gray small" href="<?= site_url('') ?>">回到首页</a>
        </div>
    </div>
    <div class="err-brand"><?= xclean($siteName) ?></div>
</div>
</body>
</html>
    <?php
    exit;
}
