<?php
/**
 * 法律与合规信息真源
 * ============================================================================
 * 为什么单独一个文件：
 *   · 机构名称/办学许可证号/统一社会信用代码/监管账户这些东西，合同、服务协议、
 *     隐私政策、收费公示、页脚公示五处都要用；散着写必然出现「合同改了、公示没改」，
 *     那正是监管检查最容易被抓的破绽。这里只留一份。
 *   · 取值全部来自后台「网站基础信息」（web_setting 的 legal_* 键），管理员改一处即可；
 *     未填写的项统一显示「未公示」而不是空白 —— 空白会被读成「没有许可证」。
 *
 * 取值口径（四川·成都）：
 *   · 机构须持《办学许可证》并完成法人登记（营业执照/民办非企业登记证书）；
 *   · 预收费全额进入在省管理平台备案的监管专用账户；
 *   · 一次性收费不超过 3 个月或 60 课时，且不超过 5000 元；
 *   · 线下培训结束时间不晚于 20:30。
 *   详见 legal_basis() 的依据清单。
 */

// 协议版本：任何一次实质修改都要同时改这两行（页面会显示版本与生效日期）
// v1.1（2026-12-14）：依据清单全面换为现行有效文件——
//   国家体育总局《青少年体育培训行为规范》自 2026-11-01 施行，
//   原《课外体育培训行为规范》已于 2024-12-14 失效，不再引用；
//   四川省川教函〔2022〕709 号已有效期届满，相应表述一并删除。
const LEGAL_VER  = 'v1.1';
const LEGAL_DATE = '2026-12-14';

/**
 * 机构合规信息（单次请求只读一次库，走 site_config 的静态缓存）
 */
function legal_info(): array
{
    static $info = null;
    if ($info === null) {
        $info = [
            'name'        => (string)(site_config('site_name') ?: '羽毛球培训中心'),
            'address'     => (string)site_config('contact_address'),
            'phone'       => (string)site_config('contact_phone'),
            'email'       => (string)site_config('contact_email'),
            // 证照与主体
            'license'     => (string)site_config('legal_license'),
            'credit_code' => (string)site_config('legal_credit_code'),
            'rep'         => (string)site_config('legal_rep'),
            // 主管与监督
            'supervisor'  => (string)(site_config('legal_supervisor') ?: '办学场所所在地体育行政部门'),
            'sv_phone'    => (string)site_config('legal_supervisor_phone'),
            'complaint'   => (string)(site_config('legal_complaint_phone') ?: (string)site_config('contact_phone')),
            // 资金监管
            'account'     => (string)site_config('legal_account'),
            'bank'        => (string)site_config('legal_bank'),
            'insurance'   => (string)site_config('legal_insurance'),
            // 协议版本
            'ver'         => (string)(site_config('legal_terms_ver') ?: LEGAL_VER),
            'date'        => (string)(site_config('legal_terms_date') ?: LEGAL_DATE),
        ];
    }
    return $info;
}

/** 取单项；空值统一显示「未公示」（不要显示空白，空白看起来像没资质） */
function legal_val(string $key, string $empty = '未公示'): string
{
    $v = (string)(legal_info()[$key] ?? '');
    return $v !== '' ? $v : $empty;
}

/**
 * 页脚/协议页顶部的机构公示行（表格）
 * 只输出有值的项？不 —— 证照类必须always显示，缺了就显示「未公示」，这是自查清单。
 */
function legal_public_table(): string
{
    $i = legal_info();
    $rows = [
        ['机构名称',   legal_val('name', '未填写')],
        ['办学许可证', legal_val('license')],
        ['统一社会信用代码', legal_val('credit_code')],
        ['法定代表人', legal_val('rep')],
        ['办学地址',   legal_val('address', '未填写')],
        ['主管部门',   legal_val('supervisor', '未填写')],
        ['监督电话',   legal_val('sv_phone', '可拨打 12345 政务服务热线转属地体育部门')],
        ['投诉电话',   legal_val('complaint', '12315')],
        ['预收费监管账户', legal_val('account')],
        ['开户银行',   legal_val('bank')],
        ['机构责任保险', legal_val('insurance', '未投保')],
    ];
    $h = '<div class="table-wrap"><table class="grid">';
    foreach ($rows as $r) {
        $h .= '<tr><th style="width:160px">' . xclean($r[0]) . '</th><td>' . xclean($r[1]) . '</td></tr>';
    }
    return $h . '</table></div>';
}

/**
 * 法律与政策依据清单（页面底部「制定依据」用）
 * ============================================================================
 * 收录口径（2026-12-14 核定）：**只列现行有效文件**，附文号与施行/印发时间。
 * 已失效的一律不出现：
 *   · 国家体育总局《课外体育培训行为规范》—— 已于 2024-12-14 失效，
 *     现行为《青少年体育培训行为规范》，2026-11-01 施行、有效期 5 年；
 *   · 四川省川教函〔2022〕709 号（非学科类管理办法 + 体育类设置标准）—— 已有效期届满。
 * 省级体育类培训机构的审批与场所设置标准，按办学场所所在地体育行政部门
 * 现行公布的细则执行（这是 709 号失效后四川省教育厅答复的明确口径）。
 */
function legal_basis(): array
{
    return [
        ['中华人民共和国民法典', '第496条格式条款提示说明义务；第1019条肖像权；第1198—1201条安全保障与教育机构责任'],
        ['中华人民共和国体育法（2022年修订，2023年1月1日施行）', '体育培训、高危险性体育项目许可与监督管理'],
        ['中华人民共和国未成年人保护法', '第62条密切接触未成年人单位入职查询；培训期间人身安全保障'],
        ['中华人民共和国个人信息保护法', '告知同意、最小必要；第31条不满十四周岁须取得监护人同意'],
        ['中华人民共和国电子签名法', '第13、14条可靠电子签名与手写签名或盖章具有同等法律效力'],
        ['中华人民共和国民办教育促进法', '非学历培训机构设立与法人登记'],
        ['校外培训行政处罚暂行办法（教育部令第53号，2023年10月15日施行）', '校外培训违法情形与处罚，含擅自办学、预收费与从业人员管理违规'],
        ['教育部等十三部门《关于规范面向中小学生的非学科类校外培训的意见》（教监管〔2022〕4号）', '设置标准底线、师资条件、预收费监管'],
        ['教育部等六部门《关于加强校外培训机构预收费监管工作的通知》（教监管函〔2021〕2号）', '预收费全额监管、银行托管或风险保证金'],
        ['国家体育总局《青少年体育培训行为规范》（2026年11月1日施行，有效期5年）', '第8条人均培训面积（其他项目≥5㎡、棋牌类≥3㎡）；第12条班次≤35人、超10人配2名执教人员、高危项目≤20人；第14条执教人员6类证书；第16条背景审查与禁聘在职教师；第19条收费3个月/60课时/5000元与合同示范文本；第23—28条安全、视频留存90日、急救与保险'],
        ['教育部、市场监管总局《中小学生校外培训服务合同（示范文本）》（2021年修订版）', '合同条款参照该文本制定'],
        ['儿童个人信息网络保护规定', '不满十四周岁儿童个人信息的专门处理规则'],
        ['成都市体育发展条例（2025年6月1日施行）', '第23条体育类校外培训机构场所设置标准；第44条急救设备与人员；第53条体育纠纷多元化解'],
        ['成都市非学科类校外培训机构预收费监管工作实施细则（试行）（成文广旅发〔2023〕15号）', '预收费全部进入省管理平台监管专用账户；开课前5个工作日、开课后15个工作日按原渠道退费'],
        ['四川省《关于进一步减轻义务教育阶段学生作业负担和校外培训负担的实施方案》（2022年印发）', '分类归口审批（体育部门主管体育类培训）；线下培训结束不晚于20:30'],
    ];
}

/** 依据清单的适用范围说明（挂在依据表下方，避免读者误以为全国统一口径） */
function legal_basis_note(): string
{
    return '以上均为现行有效文件。省级体育类培训机构的审批条件与场所设置标准，按办学场所所在地体育行政部门现行公布的细则执行；'
        . '如遇文件修订或废止，以主管部门最新公布为准。';
}

/** 协议生效行（页面顶部/底部统一格式） */
function legal_meta_line(): string
{
    $i = legal_info();
    return '版本 ' . xclean($i['ver']) . '　生效日期 ' . xclean($i['date']) . '　机构：' . xclean($i['name']);
}

/**
 * 同意勾选组件（前台表单统一用这个，保证口径一致）
 *
 * @param string $ctx        业务说明，如「预约体验课」「提交留言」
 * @param bool   $needMinor  是否需要额外的监护人确认（面向未成年人时用）
 */
function legal_consent_field(string $ctx = '', bool $needMinor = false): string
{
    $t = site_url('terms.php');
    $p = site_url('privacy.php');
    $h  = '<div class="form-row"><label></label><div class="ctrl">';
    $h .= '<label class="chk" style="display:block;line-height:1.7">'
        . '<input type="checkbox" name="agree" value="1" required> '
        . '我已阅读并同意<a href="' . $t . '" target="_blank">《用户服务协议》</a>和'
        . '<a href="' . $p . '" target="_blank">《个人信息保护政策》</a>'
        . ($ctx !== '' ? '，并知悉' . xclean($ctx) . '的相关说明' : '')
        . '</label>';
    if ($needMinor) {
        $h .= '<label class="chk" style="display:block;line-height:1.7;margin-top:6px">'
            . '<input type="checkbox" name="guardian_ok" value="1" required> '
            . '学员未满十八周岁的，本人为法定监护人（或已取得监护人同意），同意提交学员信息并接受课程服务'
            . '</label>';
    }
    return $h . '</div></div>';
}

/** 服务端校验：表单是否勾选同意（未勾选直接判失败，前端 required 只防手滑） */
function legal_consent_ok(): bool
{
    return (string)($_POST['agree'] ?? '') === '1';
}

/** 服务端校验：监护人确认（需要时才调用） */
function legal_guardian_ok(): bool
{
    return (string)($_POST['guardian_ok'] ?? '') === '1';
}