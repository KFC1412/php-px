<?php
/**
 * ============================================================================
 *  人员档案公共函数：性别 / 出生日期（年龄自动算） / 级别 / 教练专职兼职
 * ============================================================================
 *
 *  适用范围：student 表与 coach 表都有 性别 / 出生日期 / 级别 三列；coach 另有
 *  任职类型（专职 / 兼职）。四个字段的「取值集合 → 文案 → 样式」只在本文档里定义，
 *  管理员端、学员端、教练端一律调用这里，避免「同一列在三处显示成三种说法」。
 *
 *  ⚠️ 三条约定：
 *    1. **年龄不落库**。库里只存出生日期 birthday（YYYY-MM-DD），年龄每次按当前日期现算
 *       （见 age_from_birthday）。存下来必然过期，而且要写定时任务去修正，得不偿失。
 *    2. **年龄算不出时返回 null，不是 0**。"0 岁"是合法值（不满一周岁的婴儿），
 *       拿 0 当"未知"会让婴儿显示成未知；调用方拿到 null 才走「不显示 / 显示 —」。
 *    3. **未知性别/未设置任职类型不给彩色 badge**（返回灰色破折号），
 *       否则老数据整列都是彩色块，看起来像"全都有值"。
 *
 *  由 config.php 统一 require_once（auth.php 会 require config.php），
 *  各页面不需要单独 require。
 */

// ============ 性别 ============
const GENDER_UNKNOWN = 0;   // 未设置（老数据默认，也是表单默认）
const GENDER_MALE    = 1;
const GENDER_FEMALE  = 2;

/** 性别取值集合：值 => 文案（表单下拉与列表展示共用同一份） */
function gender_options(): array {
    return [GENDER_UNKNOWN => '未设置', GENDER_MALE => '男', GENDER_FEMALE => '女'];
}

/** 性别文案；非法/越界值一律回落到「未设置」，不显示数字 */
function gender_text($v): string {
    $opts = gender_options();
    return $opts[(int)$v] ?? $opts[GENDER_UNKNOWN];
}

/** 性别单元格 HTML：未知显示灰色破折号（不占彩色） */
function gender_html($v): string {
    $v = (int)$v;
    if ($v === GENDER_MALE)   return '<span class="badge blue">男</span>';
    if ($v === GENDER_FEMALE) return '<span class="badge orange">女</span>';
    return '<span style="color:#999">—</span>';
}

/** 写入前的收敛：只接受白名单内的值，其余当作「未设置」 */
function gender_norm($v): int {
    $v = (int)$v;
    return in_array($v, [GENDER_UNKNOWN, GENDER_MALE, GENDER_FEMALE], true) ? $v : GENDER_UNKNOWN;
}

// ============ 出生日期 / 年龄 ============

/**
 * 由出生日期算「周岁」。
 * 返回 null = 算不出（空 / 格式非法 / 早于 1900 年 / 未来日期），调用方必须分开处理。
 * 周岁口径：今年生日已过（或就是今天）记整岁，未到则减 1。
 *
 * ⚠️ 入参**故意不写 `string` 类型**：数据可能来自「会话里的 id 已不存在 → fetch() 返回 false」
 *    这类场景，取出来的键是 null。强类型签名会把原本只是 warning 的页面直接变成
 *    **致命 TypeError → HTTP 500**（本项目实测踩过一次）。这里统一 `(string)` 收敛成空串。
 */
function age_from_birthday($birthday): ?int {
    $birthday = trim((string)$birthday);
    if ($birthday === '') return null;
    // 只认"年月日"完整日期；v_date() 会顺带校验 2 月 30 日这类不存在的日子
    if (!function_exists('v_date') || !v_date($birthday)) return null;
    $p = array_map('intval', explode('-', $birthday));
    if (count($p) !== 3) return null;
    [$y, $m, $d] = $p;
    $cy = (int)date('Y'); $cm = (int)date('n'); $cd = (int)date('j');
    if ($y < 1900 || $y > $cy) return null;
    $age = $cy - $y;
    if ($cm < $m || ($cm === $m && $cd < $d)) $age--;   // 今年生日还没到
    return $age >= 0 ? $age : null;
}

/** 年龄文案：算不出返回空串（页面据此整段不显示，而不是显示「0 岁」或「未知」） */
function age_text($birthday): string {
    $a = age_from_birthday($birthday);
    return $a === null ? '' : $a . ' 岁';
}

/** 「出生日期（年龄）」合并展示；没填出生日期显示 — */
function birthday_age_text($birthday): string {
    $birthday = trim((string)$birthday);
    if ($birthday === '') return '—';
    $a = age_from_birthday($birthday);
    return $birthday . ($a === null ? '' : '（' . $a . ' 岁）');
}

/** 允许的出生日期区间（校验与前端 min/max 共用同一处定义） */
function birthday_range(): array {
    return ['1900-01-01', date('Y-m-d')];
}

/**
 * 出生日期校验：允许留空；非空必须是合法的年月日，且在 [1900-01-01, 今天] 之内。
 * ⚠️ 不接受未来日期 —— 未来出生日期会让年龄算成负数，属于脏数据。
 * （放在本文件而不是 lib/validator.php：validator 里的每个函数都有「与原实现等价」的
 *   对照用例守着，那是纯搬运；这是业务新增规则，不属于那一类。）
 */
function profile_birthday_ok($s): bool {
    $s = trim((string)$s);
    if ($s === '') return true;
    if (!v_date($s)) return false;
    [$lo, $hi] = birthday_range();
    return $s >= $lo && $s <= $hi;
}

/** 出生日期写入前的收敛：非法一律存空串（不把脏值写进库） */
function birthday_norm($s): string {
    $s = trim((string)$s);
    return profile_birthday_ok($s) ? $s : '';
}

// ============ 级别（自由文本） ============
const LEVEL_MAX_LEN = 20;

/** 级别写入前收敛：去首尾空白、截断到上限（页面与后端用同一个上限） */
function level_norm($v): string {
    return mb_substr(trim((string)$v), 0, LEVEL_MAX_LEN, 'UTF-8');
}

/** 级别展示（原始文本，供 JSON / CSV 等非 HTML 场景）；空显示破折号 */
function level_text($v): string {
    $v = trim((string)$v);
    return $v === '' ? '—' : $v;
}

/**
 * 级别单元格 HTML：**已转义**，可直接 echo。
 * ⚠️ level 是用户自由文本，输出到 HTML 必须转义；请页面统一用本函数，
 *    不要直接 echo level_text()（漏转义 = 存储型 XSS）。
 */
function level_html($v): string {
    return xclean(level_text($v));
}

// ============ 教练任职类型（专职 / 兼职，仅管理员可设） ============
const JOB_UNSET = 0;   // 未设置（老数据默认）
const JOB_FULL  = 1;   // 专职
const JOB_PART  = 2;   // 兼职

/** 任职类型取值集合 */
function coach_job_options(): array {
    return [JOB_UNSET => '未设置', JOB_FULL => '专职', JOB_PART => '兼职'];
}

function coach_job_text($v): string {
    $opts = coach_job_options();
    return $opts[(int)$v] ?? $opts[JOB_UNSET];
}

/** 任职类型单元格 HTML：未设置显示灰色破折号 */
function coach_job_html($v): string {
    $v = (int)$v;
    if ($v === JOB_FULL) return '<span class="badge green">专职</span>';
    if ($v === JOB_PART) return '<span class="badge orange">兼职</span>';
    return '<span style="color:#999">—</span>';
}

function coach_job_norm($v): int {
    $v = (int)$v;
    return in_array($v, [JOB_UNSET, JOB_FULL, JOB_PART], true) ? $v : JOB_UNSET;
}

// ============ 未成年判定 / 监护人（法定代理人） ============
/**
 * 是否未成年学员。
 * 口径与合同模块完全一致：按 birthday 现算年龄，**不满 18 周岁即未成年**；
 * 生日为空或非法一律按未成年处理（保守兜底 —— 漏判成成年要比多要一次监护人信息严重得多）。
 */
function student_is_minor($row): bool {
    if (!is_array($row)) return true;
    $birthday = trim((string)($row['birthday'] ?? ''));
    if ($birthday === '') return true;
    $age = age_from_birthday($birthday);
    if ($age === null) return true;
    return $age < 18;
}

/** 监护人与学员关系：下拉选项，同时是服务端校验白名单 */
function guardian_relations(): array {
    return ['父亲', '母亲', '祖父母', '外祖父母', '兄姐', '其他监护人'];
}

/**
 * 渲染「监护人」三行表单控件（学员管理开通/编辑共用）。
 * 与 gender/birthday 一样只负责初始值；「填了生日就自动显示/隐藏」由 static/js/profile.js 处理。
 */
function guardian_fields_html(array $row): string {
    $n = trim((string)($row['guardian_name'] ?? ''));
    $r = trim((string)($row['guardian_relation'] ?? ''));
    $p = trim((string)($row['guardian_phone'] ?? ''));
    if (!in_array($r, guardian_relations(), true)) $r = guardian_relations()[0];

    $show = student_is_minor($row) ? '' : ' style="display:none"';
    $h = '<div id="guardianBox"' . $show . '>'
       . '<div class="form-row"><label></label><div class="ctrl" style="color:#e65100;font-weight:bold;border-bottom:1px solid #ffe0b2;padding-bottom:4px">'
       . '监护人（法定代理人）<span class="badge orange" style="font-weight:normal;margin-left:6px">未成年学员填写</span>'
       . '<span id="guardianTip" style="color:#8d6e63;font-weight:normal;font-size:12px;margin-left:8px"></span></div></div>';

    $h .= '<div class="form-row"><label>监护人姓名</label><div class="ctrl">'
        . '<input type="text" name="guardian_name" id="guardian_name" maxlength="20" value="' . xclean($n) . '" placeholder="如：王建国">'
        . '</div></div>';
    $h .= '<div class="form-row"><label>与学员关系</label><div class="ctrl"><select name="guardian_relation" id="guardian_relation">';
    foreach (guardian_relations() as $gr) {
        $h .= '<option value="' . xclean($gr) . '"' . ($r === $gr ? ' selected' : '') . '>' . xclean($gr) . '</option>';
    }
    $h .= '</select></div></div>';
    $h .= '<div class="form-row"><label>监护人电话</label><div class="ctrl">'
        . '<input type="tel" name="guardian_phone" id="guardian_phone" maxlength="11" value="' . xclean($p) . '" placeholder="11位手机号">'
        . '<div class="hint">未成年学员签合同时由监护人代为签署，这里填的姓名/关系/电话会自动带进合同（成年学员无需填写，保存时会自动清空）。</div>'
        . '</div></div>';

    $h .= '</div>';
    return $h;
}

/** 监护人文案：未成年且填了才显示，格式「王建国（父亲）13800000000」；否则空串 */
function guardian_text($row): string {
    if (!is_array($row)) return '';
    $n = trim((string)($row['guardian_name'] ?? ''));
    if ($n === '') return '';
    $r = trim((string)($row['guardian_relation'] ?? ''));
    $p = trim((string)($row['guardian_phone'] ?? ''));
    return $n . ($r !== '' ? '（' . $r . '）' : '') . ($p !== '' ? ' ' . $p : '');
}

// ============ 表单字段渲染（管理员端 / 学员端 / 教练端共用同一份） ============
/**
 * 渲染「性别 / 出生日期 / 级别（+ 教练任职类型）」四行表单控件。
 *
 * 三端（后台学员管理、后台教练管理、学员个人资料、教练个人资料）共用同一份，
 * 避免同名字段在四处长得不一样、改一处漏三处。
 *
 * @param array $row     数据行（$stu / $coach / 空数组 都行），缺键按未设置处理
 * @param bool  $withJob 是否附带「任职类型」（专职/兼职）。只有管理员端为 true；
 *                       ⚠️ 自助端一律传 false —— 任职类型是机构内部属性，不许本人改。
 * @return string        HTML 片段（调用方直接 <?= profile_fields_html($stu) ?>）
 *
 * ⚠️ 只渲染年龄的「初始值」，「选了日期即时变」由 static/js/profile.js 负责
 *    （页面需引该脚本，见各页 <script src="…/static/js/profile.js">）。
 *    脚本没加载也不出错：初始值已经是服务端按同一口径算好的。
 */
function profile_fields_html(array $row, bool $withJob = false): string {
    $g  = (int)($row['gender'] ?? GENDER_UNKNOWN);
    $b  = trim((string)($row['birthday'] ?? ''));
    $lv = trim((string)($row['level'] ?? ''));
    $j  = (int)($row['job_type'] ?? JOB_UNSET);
    [$lo, $hi] = birthday_range();

    $h = '<div class="form-row"><label>性别</label><div class="ctrl"><select name="gender" id="gender">';
    foreach (gender_options() as $k => $v) {
        $h .= '<option value="' . $k . '"' . ($g === $k ? ' selected' : '') . '>' . xclean($v) . '</option>';
    }
    $h .= '</select></div></div>';

    $h .= '<div class="form-row"><label>出生日期</label><div class="ctrl">'
        . '<input type="date" name="birthday" id="birthday" min="' . xclean($lo) . '" max="' . xclean($hi)
        . '" value="' . xclean($b) . '" data-age-tip="#ageTip">'
        . '<div class="hint">年龄由出生日期<b>自动计算</b>：<b id="ageTip">' . xclean(age_text($b) ?: '未填写') . '</b>'
        . '（年龄不单独存档，每次都按当天日期现算，所以不会过期）</div>'
        . '</div></div>';

    $h .= '<div class="form-row"><label>级别</label><div class="ctrl">'
        . '<input type="text" name="level" id="level" maxlength="' . LEVEL_MAX_LEN . '" value="' . xclean($lv) . '"'
        . ' placeholder="自由填写，如 初级 / 提高班 / 私教">'
        . '<div class="hint">最多 ' . LEVEL_MAX_LEN . ' 个字，可留空</div>'
        . '</div></div>';

    if ($withJob) {
        $h .= '<div class="form-row"><label>任职类型</label><div class="ctrl"><select name="job_type" id="job_type">';
        foreach (coach_job_options() as $k => $v) {
            $h .= '<option value="' . $k . '"' . ($j === $k ? ' selected' : '') . '>' . xclean($v) . '</option>';
        }
        $h .= '</select><div class="hint">专职 / 兼职由<b>管理员在此设定</b>，教练端只读展示</div></div></div>';
    }

    return $h;
}

// ============ 电子邮箱（学员 / 教练共用） ============
// 只用于系统通知邮件，不对外展示；允许留空表示「不接收邮件」。
// 不做唯一约束：一家人共用一个邮箱是常态，强制唯一会让人填不进去。
const EMAIL_MAX_LEN = 60;

/** 规范化：去空白 + 转小写（邮箱域名不区分大小写，统一小写便于比对与排查）。
 *  ⚠️ 这里**不做截断**：截断会把域名切掉，变成一个「看着合法、其实永远收不到」的地址；
 *     超长由 email_ok() 直接判不合格，让用户看到明确的错误提示。 */
function email_norm($v): string {
    return strtolower(trim((string)$v));
}

/** 校验：空串合法（表示不接收），非空必须是合法邮箱且不超长。 */
function email_ok(string $s): bool {
    if ($s === '') return true;
    return mb_strlen($s, 'UTF-8') <= EMAIL_MAX_LEN && v_email($s);
}

/** 表单片段：电子邮箱输入框（后台与自助端共用）。 */
function email_field_html(array $row, bool $selfService = false): string {
    $e = trim((string)($row['email'] ?? ''));
    $hint = $selfService
        ? '用于接收合同、课时、排课等通知邮件；留空表示不接收，随时可修改'
        : '留空表示该学员/教练不接收邮件通知；只用于系统通知，不会在前台展示';
    return '<div class="form-row"><label>电子邮箱</label><div class="ctrl">'
        . '<input type="email" name="email" id="email" maxlength="' . EMAIL_MAX_LEN . '"'
        . ' value="' . xclean($e) . '" placeholder="name@example.com（可留空）" autocomplete="off">'
        . '<div class="hint">' . xclean($hint) . '</div>'
        . '</div></div>';
}

/** 展示用：没有邮箱时给灰色占位，避免表格里出现空白单元格。 */
function email_text($v): string {
    $s = trim((string)$v);
    return $s !== '' ? $s : '—';
}

/** 学员来源渠道枚举（v14）：固定下拉 + 「未登记」，报表按此归集 */
function stu_sources(): array {
    return ['老生转介绍', '朋友推荐', '地推活动', '线上广告', '公众号/朋友圈', '路过到店', '体验课成交', '其他'];
}

/** 表单片段：学员来源渠道下拉（后台学员新增/编辑/批量导入共用）。 */
function source_select_html(array $row, string $label = '来源渠道'): string {
    $cur = trim((string)($row['source'] ?? ''));
    $html = '<div class="form-row"><label>' . xclean($label) . '</label><div class="ctrl"><select name="source">';
    $html .= '<option value="">未登记</option>';
    foreach (stu_sources() as $s) {
        $html .= '<option value="' . xclean($s) . '"' . ($cur === $s ? ' selected' : '') . '>' . xclean($s) . '</option>';
    }
    $html .= '</select><div class="hint">方便在「经营报表 → 学员来源渠道」里看各渠道招了多少人；不确定可留「未登记」</div></div></div>';
    return $html;
}
