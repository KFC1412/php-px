<?php
/**
 * 统一输入校验器 —— lib/validator.php
 * ------------------------------------------------------------------
 * 目的：把散落在各 _do.php 里的「取参 + 长度 + 格式」判断收敛到一处。
 *       同一条规则（如手机号）此前在 8 个文件里各写一份，改一处必然漏一处。
 *
 * 三条约定（务必遵守，否则会变成"换个地方继续散"）：
 *  1) 纯函数：只做判断，不 header() 跳转、不写库、不 echo。
 *     校验失败时跳到哪里、用哪个 msg= 码，仍由调用方决定。
 *  2) 语义与替换前**逐字等价**。本文件所有函数都是照抄原有写法抽出来的：
 *     例如 v_int() 就是 (int) 强转（'12abc' → 12），不是更严格的数值解析；
 *     v_in() 带 strict，等价 in_array($v, $allow, true)。
 *     若要收紧规则（例如把 2026-13 也判为非法月份），请单独提出，不要在这里悄悄改。
 *  3) 中文提示文案与本文件无关：msg= 码和提示语仍写在调用处，替换后零影响。
 *
 * 命名：v_ 前缀（validate）。
 *   取参   v_post() / v_get() / v_post_int() / v_ids() / v_post_is()
 *   判断   v_len() / v_blen() / v_name() / v_phone() / v_pwd() / v_in() / v_between()
 *          v_dt() / v_date() / v_ym() / v_month() / v_hm() / v_email() / v_digit()
 *   组合   v_all() 全部通过才 true（短路） / v_first() 取第一条失败原因
 *
 * 长度约定：v_len/v_blen 的 $min <= 0 表示不限下限，$max <= 0 表示不限上限。
 */

// ============================================================
// 一、安全取参（避免 "Undefined array key" 告警，并把数组/对象挡在外面）
// ============================================================

/**
 * 任意输入 → 字符串。数组/对象/null 一律回落 $def（防止 (string)array 报错）。
 * 等价于原来的 trim($_POST['x'] ?? '')。
 */
function v_s($v, string $def = '', bool $trim = true): string {
    if ($v === null || is_array($v) || is_object($v)) return $def;
    if (is_bool($v)) return $v ? '1' : '';
    $s = (string)$v;
    return $trim ? trim($s) : $s;
}

/** 任意输入 → int。与 (int) 强转完全一致（'12abc' → 12、'' → 0）。 */
function v_int($v, int $def = 0): int {
    if (is_int($v))   return $v;
    if (is_float($v)) return (int)$v;
    if (is_string($v))return (int)$v;
    if (is_bool($v))  return $v ? 1 : 0;
    return $def;   // null / array / object
}

/** 任意输入 → float。与 (float) 强转完全一致。 */
function v_float($v, float $def = 0.0): float {
    if (is_int($v) || is_float($v)) return (float)$v;
    if (is_string($v))              return (float)$v;
    if (is_bool($v))                return $v ? 1.0 : 0.0;
    return $def;
}

/** 读 $_POST 字符串（默认 trim）。 */
function v_post(string $k, string $def = '', bool $trim = true): string {
    return v_s($_POST[$k] ?? null, $def, $trim);
}

/** 读 $_GET 字符串（默认 trim）。 */
function v_get(string $k, string $def = '', bool $trim = true): string {
    return v_s($_GET[$k] ?? null, $def, $trim);
}

/** 读 $_POST 整数。 */
function v_post_int(string $k, int $def = 0): int {
    return v_int($_POST[$k] ?? null, $def);
}

/** 读 $_GET 整数。 */
function v_get_int(string $k, int $def = 0): int {
    return v_int($_GET[$k] ?? null, $def);
}

/** 读 $_POST 浮点（金额/单价）。 */
function v_post_float(string $k, float $def = 0.0): float {
    return v_float($_POST[$k] ?? null, $def);
}

/**
 * 复选框/开关：POST 中该键存在且严格等于 $on 才算选中。
 * 等价于原写法 isset($_POST['x']) && $_POST['x'] === '1'。
 */
function v_post_is(string $k, string $on = '1'): bool {
    return isset($_POST[$k]) && $_POST[$k] === $on;
}

/**
 * 多选 ID 数组 → 去重后的正整数数组（保持首次出现顺序）。
 * 等价于 array_map('intval') → array_filter(>0) → array_unique → array_values。
 * 传入标量时按单元素数组处理（原来直接 array_map 会 TypeError 崩 500）。
 */
function v_ids($v): array {
    if ($v === null || $v === '') $v = [];
    elseif (!is_array($v))        $v = [$v];
    $out = [];
    foreach ($v as $x) {
        $n = v_int($x);
        if ($n > 0) $out[$n] = $n;   // 以值为键天然去重
    }
    return array_values($out);
}

/** 多选 ID 数组 → "1,2,3"（CSV 列存储用）。 */
function v_ids_csv($v): string {
    return implode(',', v_ids($v));
}

/** 读 $_POST 多选 ID 数组。 */
function v_post_ids(string $k): array {
    return v_ids($_POST[$k] ?? []);
}

// ============================================================
// 二、长度与取值
// ============================================================

/** 字符数区间（mb_strlen）。$min<=0 不限下限，$max<=0 不限上限。 */
function v_len(string $s, int $min, int $max): bool {
    $n = mb_strlen($s);
    return ($min <= 0 || $n >= $min) && ($max <= 0 || $n <= $max);
}

/** 字节数区间（strlen）。密码类字段沿用字节口径，与替换前一致。 */
function v_blen(string $s, int $min, int $max): bool {
    $n = strlen($s);
    return ($min <= 0 || $n >= $min) && ($max <= 0 || $n <= $max);
}

/** 姓名：2～20 字。 */
function v_name(string $s): bool {
    return v_len($s, 2, 20);
}

/** 密码：默认 6～20 字节（与原 strlen 判断一致）。 */
function v_pwd(string $s, int $min = 6, int $max = 20): bool {
    return v_blen($s, $min, $max);
}

/** 中国大陆手机号。 */
function v_phone(string $s): bool {
    return (bool)preg_match('/^1[3-9]\d{9}$/', $s);
}

/** 邮箱（允许空串由调用方先判，这里只做格式）。 */
function v_email(string $s): bool {
    return filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
}

/** 纯数字串（至少一位）。等价 ctype_digit。 */
function v_digit(string $s): bool {
    return $s !== '' && ctype_digit($s);
}

/** 枚举取值：严格匹配，等价 in_array($v, $allow, true)。 */
function v_in($v, array $allow): bool {
    return in_array($v, $allow, true);
}

/**
 * 数值区间（含端点）。$min/$max 传 null 表示该侧不限。
 * 等价于原来的 $x < 0 || $x > 99999 之类写法。
 */
function v_between($v, $min = null, $max = null): bool {
    if ($min !== null && $v < $min) return false;
    if ($max !== null && $v > $max) return false;
    return true;
}

// ============================================================
// 三、日期时间（必须含日历有效性：正则挡不住 2026-09-31、25:00）
// ============================================================

/** 'Y-m-d H:i:s'，且日期真实存在（等价原 schedule_do.php 里的 $validDt 闭包）。 */
function v_dt(string $s): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) return false;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return false;
    return (int)$m[4] < 24 && (int)$m[5] < 60 && (int)$m[6] < 60;
}

/** 'Y-m-d'，且日期真实存在。 */
function v_date(string $s): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * 'YYYY-MM' 仅格式校验（月份 00~99 都放过）。
 * ⚠️ 这是项目里原有的散落写法（coach_settle_do / coach:leave_do / student:leave_apply_do），
 *    抽出来只为去重，行为一字未改 —— 它确实会放过 '2026-13'，收紧需另行确认。
 */
function v_ym(string $s): bool {
    return (bool)preg_match('/^\d{4}-\d{2}$/', $s);
}

/** 'YYYY-MM' 且月份 1~12 有效（等价 stpl_month_ok）。 */
function v_month(string $s): bool {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $s, $m)) return false;
    return (int)$m[2] >= 1 && (int)$m[2] <= 12;
}

/** 'HH:MM' 24 小时制（等价 stpl_hm_ok）。 */
function v_hm(string $s): bool {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

// ============================================================
// 四、组合器
// ============================================================

/**
 * 全部通过才返回 true，任一不通过立即返回 false（短路）。
 * 用法：if (!v_all([v_name($name), v_phone($phone), v_len($note,0,200)])) { ... }
 */
function v_all(array $checks): bool {
    foreach ($checks as $c) {
        if (!($c instanceof Closure ? $c() : $c)) return false;
    }
    return true;
}

/**
 * 取**第一条**不通过的原因（顺序与原来的 if/elseif 链一致），全部通过返回 null。
 * $checks 用「提示语 => 判断」形式书写，提示语会被原样返回，可直接写进日志/页面。
 *
 *   $fail = v_first([
 *       '模板名称必填且不超过 50 字' => fn() => $name !== '' && v_len($name, 0, 50),
 *       '请至少选择一个上课星期'     => fn() => (bool)$wd,
 *   ]) ?? '';
 *
 * 判断项写成闭包可延迟求值，后面依赖前面结果的规则（原 elseif 语义）自然成立。
 */
function v_first(array $checks): ?string {
    foreach ($checks as $label => $c) {
        if (!($c instanceof Closure ? $c() : $c)) return (string)$label;
    }
    return null;
}
