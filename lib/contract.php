<?php
/**
 * ============================================================================
 *  合同签约业务库（2026-12-10 新增）
 * ============================================================================
 *
 *  业务流程：
 *    ① 管理员在后台「合同管理 → 发起签约」选择学员/模板并填写课时、金额；
 *    ② 系统生成合同编号 + 正文快照 + 一次性签署令牌（token），并给学员发站内通知；
 *    ③ 家长/学员打开签署链接（无需登录），在手机上阅读全文并手写签名；
 *    ④ 管理员核对后在后台「确认生效」，合同状态置为已生效，可打印存档；
 *    ⑤ 任何阶段均可作废（保留记录，不物理删除）。
 *
 *  设计要点：
 *    - **正文快照**：content 在发起时就把 {{变量}} 替换完并落库，改模板不影响已签合同；
 *    - **签署令牌**：token 为 32 位十六进制随机串，唯一索引；只对「待签署」状态有效；
 *    - **签名图**：canvas 生成的 base64 图统一转 20KB 以内的 JPEG，存 upload/sign/；
 *    - 本文件只放纯函数，不直接输出 HTML，供后台 / 学员端 / 公开签署页共用。
 */

// 合同正文要披露机构证照与监管账户，取值统一走 lib/legal.php。
// ⚠️ 必须在这里主动加载：之前靠函数内 function_exists('legal_val') 兜底，
//    而发起页/详情页都没引 legal.php，结果填了资质也只渲染出「未公示」。
require_once __DIR__ . '/legal.php';

// 合同状态：0待签署 1已签署待确认 2已生效 3已作废
function contract_status_map(): array {
    return [0 => '待签署', 1 => '已签署待确认', 2 => '已生效', 3 => '已作废'];
}

// 状态 → 徽标样式（与 common.css 的 badge 配色对齐）
function contract_status_cls(int $status): string {
    $map = [0 => 'orange', 1 => 'blue', 2 => 'green', 3 => 'gray'];
    return $map[$status] ?? 'gray';
}

// 一次性签署令牌：16 字节随机 → 32 位十六进制
function contract_token_new(): string {
    return bin2hex(random_bytes(16));
}

/**
 * 是否需要监护人（法定代理人）代签。
 * ⚠️ 生日没填或日期非法时**按未成年处理**：漏保护未成年人的代价远大于多要一次监护人信息，
 *    管理员可在发起页手动取消勾选（例如成年学员补填生日前）。
 */
function contract_is_minor($stu): bool {
    // 口径统一收敛到 lib/profile.php 的 student_is_minor()，避免「合同说未成年、学员列表说成年」
    if (function_exists('student_is_minor')) return student_is_minor($stu);
    $birthday = trim((string)($stu['birthday'] ?? ''));
    if ($birthday === '') return true;
    $age = function_exists('age_from_birthday') ? age_from_birthday($birthday) : null;
    if ($age === null) return true;
    return $age < 18;
}

/** 监护人与学员关系（下拉选项，也是服务端校验白名单） */
function contract_guardian_relations(): array {
    return function_exists('guardian_relations') ? guardian_relations() : ['父亲', '母亲', '祖父母', '外祖父母', '兄姐', '其他监护人'];
}

/**
 * 生成合同编号：HT + 年月日 + '-' + 当日 4 位流水号（HT20261210-0001）。
 * 依赖 contract.no 唯一索引兜底：并发下万一撞号，插入会失败，由调用方重试。
 * $offset 供重试使用：撞号那一条并没有落库，MAX 结果不变，若不偏移会永远算出同一个号。
 */
function contract_no_next(PDO $pdo, int $offset = 0): string {
    $prefix = 'HT' . date('Ymd') . '-';
    $stmt = $pdo->prepare("SELECT no FROM contract WHERE no LIKE ? ORDER BY no DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = (string)$stmt->fetchColumn();
    $seq = 1;
    if ($last !== '' && preg_match('/-(\d+)$/', $last, $m)) $seq = (int)$m[1] + 1;
    return $prefix . str_pad((string)($seq + max(0, $offset)), 4, '0', STR_PAD_LEFT);
}

/**
 * 金额转人民币大写（用于合同正文的「大写」栏）。
 * 只处理到「万亿」，超出范围按数字原样返回，避免出现错误的大写。
 */
function contract_rmb_cn(float $num): string {
    $num = round($num, 2);
    if ($num < 0) return number_format($num, 2, '.', '');
    $digits = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'];
    $units  = ['', '拾', '佰', '仟'];
    $big    = ['', '万', '亿', '万亿'];

    $int = (int)floor($num);
    $dec = (int)round(($num - $int) * 100);
    if ($dec >= 100) { $int += 1; $dec -= 100; }   // 四舍五入进位

    $res = '';
    if ($int === 0) {
        $res = '零';
    } else {
        $groups = [];
        $n = $int;
        while ($n > 0) { $groups[] = $n % 10000; $n = intdiv($n, 10000); }
        if (count($groups) > count($big)) return number_format($num, 2, '.', '');
        $needZero = false;
        for ($gi = count($groups) - 1; $gi >= 0; $gi--) {
            $g = $groups[$gi];
            if ($g === 0) { $needZero = true; continue; }
            if ($res !== '' && ($needZero || $g < 1000)) $res .= '零';
            $str = str_pad((string)$g, 4, '0', STR_PAD_LEFT);
            $gs = '';
            $innerZero = false;
            for ($k = 0; $k < 4; $k++) {
                $d = (int)$str[$k];
                $pos = 3 - $k;
                if ($d === 0) {
                    if ($gs !== '') $innerZero = true;
                } else {
                    if ($innerZero) { $gs .= '零'; $innerZero = false; }
                    $gs .= $digits[$d] . $units[$pos];
                }
            }
            $res .= $gs . $big[$gi];
            $needZero = false;
        }
    }

    if ($dec === 0) return $res . '元整';
    $jiao = intdiv($dec, 10);
    $fen  = $dec % 10;
    $out  = $res . '元';
    if ($jiao > 0) $out .= $digits[$jiao] . '角';
    elseif ($fen > 0) $out .= '零';
    if ($fen > 0) $out .= $digits[$fen] . '分';
    return $out;
}

/** 渲染模板：把 {{key}} 替换为 $vars[key]，未提供的变量替换为空串 */
function contract_render(string $tpl, array $vars): string {
    return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', function ($m) use ($vars) {
        $k = strtolower($m[1]);
        return isset($vars[$k]) ? (string)$vars[$k] : '';
    }, $tpl);
}

/**
 * 合同变量中文名（v13 模板变量体检用）。
 * 只用于界面提示，不影响渲染；新增变量时要在这里与 contract_vars() 同步补一行。
 */
function contract_var_labels(): array {
    return [
        'contract_no'        => '合同编号',
        'title'              => '合同标题',
        'site_name'          => '机构名称',
        'party_a'            => '甲方名称',
        'party_a_addr'       => '甲方地址',
        'party_a_phone'      => '甲方电话',
        'party_a_license'    => '办学许可证号',
        'party_a_credit'     => '统一社会信用代码',
        'party_a_rep'        => '法定代表人',
        'party_a_account'    => '预收费监管账户',
        'party_a_bank'       => '开户银行',
        'party_a_insurance'  => '投保情况',
        'party_a_supervisor' => '主管部门',
        'student_name'       => '学员姓名',
        'student_phone'      => '学员电话',
        'student_age'        => '学员年龄',
        'total_lesson'       => '总课时',
        'unit_price'         => '课程单价',
        'lesson_minutes'     => '单课时长',
        'amount'             => '合同总金额',
        'amount_cn'          => '金额大写',
        'start_date'         => '开课日期',
        'end_date'           => '结课日期',
        'coach_name'         => '主教练',
        'court_name'         => '授课场地',
        'sign_date'          => '签署日期',
        'guardian_name'      => '监护人姓名',
        'guardian_relation'  => '监护关系',
        'guardian_phone'     => '监护人电话',
        'guardian_block'     => '监护人身份块（整段）',
        'guardian_clause'    => '未成年人特别条款（整段）',
    ];
}

/**
 * 合同模板变量体检（v13）
 * ------------------------------------------------------------------
 * 为什么需要：contract_render() 对「没有的变量」是静默替换成空串的。
 * 模板里把 {{student_name}} 打成 {{student_nmae}}，合同正文那一行就空白，
 * 而合同已经发给家长签了 —— 这种错只能靠人眼看出来，几乎必漏。
 *
 * 做法：用「成年」「未成年」两套示例数据各渲染一次，
 *   · 两套里都不认识的变量 → unknown（打错字/非法字符），保存时要拦；
 *   · 两套里都渲染成空的变量 → empty（多为站点资质没填），只提醒不拦；
 *   · 关键变量根本没出现在模板里 → required_missing，只提醒（可能有别的模板版本）。
 *
 * @param string $tpl  模板正文
 * @param array  $base 可选的示例合同字段（不传则用一套满值示例）
 * @return array{used:array<int,string>,unknown:array<int,array{raw:string,key:string}>,empty:array<int,array{key:string,label:string}>,required_missing:array<int,array{key:string,label:string}>}
 */
function contract_template_lint(string $tpl, array $base = []): array {
    $demo = [
        'no' => 'HT-DEMO-0001', 'title' => '羽毛球培训服务合同',
        'amount' => 3980, 'total_lesson' => 40, 'unit_price' => 99.5, 'lesson_minutes' => 60,
        'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
        'coach_name' => '张教练', 'court_name' => '一号场地',
        'is_minor' => 1, 'guardian_name' => '李某某', 'guardian_relation' => '母亲', 'guardian_phone' => '13800000000',
    ];
    foreach ($base as $k => $v) $demo[$k] = $v;

    $stuMinor = ['name' => '示例学员', 'phone' => '13900000000', 'birthday' => '2012-05-01'];
    $stuAdult = ['name' => '示例学员', 'phone' => '13900000000', 'birthday' => '1998-05-01'];
    $varsMinor = contract_vars($demo, $stuMinor);
    $demoAdult = $demo; $demoAdult['is_minor'] = 0;
    $varsAdult = contract_vars($demoAdult, $stuAdult);

    // 允许出现的占位符字母范围与 contract_render() 一致；其余字符一律算写错
    preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $tpl, $m);
    $used = [];
    $unknown = [];
    foreach ($m[1] as $raw) {
        $key = strtolower(trim($raw));
        if ($key === '') { $unknown[''] = ['raw' => '{{}}', 'key' => '']; continue; }
        if (!preg_match('/^[a-z0-9_]+$/', $key) || (!isset($varsMinor[$key]) && !isset($varsAdult[$key]))) {
            if (!isset($unknown[$key])) $unknown[$key] = ['raw' => '{{' . $raw . '}}', 'key' => $key];
            continue;
        }
        $used[$key] = true;
    }

    $labels = contract_var_labels();
    $empty = [];
    foreach (array_keys($used) as $k) {
        $a = (string)($varsMinor[$k] ?? '');
        $b = (string)($varsAdult[$k] ?? '');
        if (trim($a) === '' && trim($b) === '') {
            $empty[] = ['key' => $k, 'label' => (string)($labels[$k] ?? $k)];
        }
    }

    // 合同成立的最低信息量：缺这些，签下来的纸没法定量
    $required = ['contract_no', 'party_a', 'student_name', 'total_lesson', 'amount', 'start_date', 'end_date'];
    $missing = [];
    foreach ($required as $k) {
        if (!isset($used[$k])) $missing[] = ['key' => $k, 'label' => (string)($labels[$k] ?? $k)];
    }

    return [
        'used'             => array_keys($used),
        'unknown'          => array_values($unknown),
        'empty'            => $empty,
        'required_missing' => $missing,
    ];
}

/**
 * 合同变量表：正文模板里可用的占位符。
 * 金额/课时等以 contract 记录为准，甲方信息取站点配置，学员信息取 student 表。
 * 未成年人（is_minor=1）额外提供监护人四个变量 + 监护人条款整段 {{guardian_clause}}。
 */
function contract_vars(array $c, array $stu = []): array {
    $amount      = (float)($c['amount'] ?? 0);
    $totalLesson = (int)($c['total_lesson'] ?? 0);
    $unitPrice   = (float)($c['unit_price'] ?? 0);
    if ($unitPrice <= 0 && $totalLesson > 0 && $amount > 0) $unitPrice = round($amount / $totalLesson, 2);

    // 未成年人：监护人信息缺失时用下划线占位，避免出现「监护人：（）」这种断句
    $isMinor = (int)($c['is_minor'] ?? 0) === 1;
    $gName   = trim((string)($c['guardian_name'] ?? ''));
    $gRel    = trim((string)($c['guardian_relation'] ?? ''));
    $gTel    = trim((string)($c['guardian_phone'] ?? ''));
    $gDesc   = $gName !== '' ? $gName . ($gRel !== '' ? '（' . $gRel . '）' : '') : '＿＿＿＿＿＿';

    // 乙方身份块：未成年时在学员行下方补监护人一行（成年则为空串，不留多余空行）
    $guardianBlock = '';
    if ($isMinor) {
        $guardianBlock = "\n法定代理人（监护人）：" . $gDesc . "\n监护人联系电话：" . ($gTel !== '' ? $gTel : '＿＿＿＿＿＿＿＿＿＿＿');
    }

    $guardianClause = '';
    if ($isMinor) {
        $guardianClause = <<<TXT
第十二条　未成年人特别约定
（一）乙方学员签署本合同时未满十八周岁，本合同由监护人{$gDesc}作为法定代理人代为阅读、理解并签署，签署行为视为学员与其法定代理人的共同意思表示。
（二）监护人确认已充分了解培训内容、收费标准、退费规则及羽毛球运动风险，并已如实告知学员健康状况与既往病史。
（三）学员在培训期间发生身体不适或者意外伤害的，甲方应当按本合同第七条立即处置并第一时间通知监护人（{$gTel}）。
（四）学员成年后本合同继续有效，后续变更、续费、退费等事宜由学员本人与甲方协商办理。
TXT;
    }

    return [
        'contract_no'    => (string)($c['no'] ?? ''),
        'title'          => (string)($c['title'] ?? '羽毛球培训服务合同'),
        'site_name'      => (string)(site_config('site_name') ?: '羽毛球培训中心'),
        'party_a'        => (string)(site_config('site_name') ?: '羽毛球培训中心'),
        'party_a_addr'   => (string)(site_config('contact_address') ?: ''),
        'party_a_phone'  => (string)(site_config('contact_phone') ?: ''),
        // 资质与监管账户：合同正文必须披露，缺项落「未公示」而不是空白（见 lib/legal.php）
        'party_a_license' => legal_val('license'),
        'party_a_credit'  => legal_val('credit_code'),
        'party_a_rep'     => legal_val('rep'),
        'party_a_account' => legal_val('account'),
        'party_a_bank'    => legal_val('bank'),
        'party_a_insurance'  => legal_val('insurance', '未投保'),
        'party_a_supervisor' => legal_val('supervisor', '属地体育行政部门'),
        'student_name'   => (string)($stu['name'] ?? ''),
        'student_phone'  => (string)($stu['phone'] ?? ''),
        'student_age'    => (string)(function_exists('age_text') ? age_text($stu['birthday'] ?? '') : ''),
        'total_lesson'   => (string)$totalLesson,
        'unit_price'     => $unitPrice > 0 ? number_format($unitPrice, 2, '.', '') : '＿＿＿＿',
        'lesson_minutes' => (string)($c['lesson_minutes'] ?? 60),
        'amount'         => $amount > 0 ? number_format($amount, 2, '.', ',') : '＿＿＿＿',
        'amount_cn'      => $amount > 0 ? contract_rmb_cn($amount) : '＿＿＿＿＿＿＿＿',
        'start_date'     => (string)($c['start_date'] ?? ''),
        'end_date'       => (string)($c['end_date'] ?? ''),
        // 教练/场地没填时不能留空成「教练 ，场地 ，」这种断句，统一落「待定」
        'coach_name'     => ($c['coach_name'] ?? '') !== '' ? (string)$c['coach_name'] : '待定',
        'court_name'     => ($c['court_name'] ?? '') !== '' ? (string)$c['court_name'] : '待定',
        'sign_date'      => date('Y年n月j日'),
        // 未成年人相关（成年时 guardian_* 为空、guardian_clause 为空串）
        'guardian_name'     => $gName,
        'guardian_relation' => $gRel,
        'guardian_phone'    => $gTel,
        'guardian_block'    => $guardianBlock,
        'guardian_clause'   => $guardianClause,
    ];
}

/**
 * 默认合同模板（首次进入合同管理时自动入库一份）。
 * v1.3 口径（四川·成都）：
 *   · 甲方披露办学许可证、统一社会信用代码、法定代表人、预收费监管账户；
 *   · 一次性收费不超过 3 个月或 60 课时且不超过 5000 元，禁培训贷，必须开票；
 *   · 退费按成都市预收费监管实施细则：开课前 5 个工作日全额退（扣不可退订费用），
 *     开课后按已完成课时比例、15 个工作日内退；机构原因提前一个月告知并全额退剩余；
 *   · 线下培训结束不晚于 20:30；班额 ≤35 人、人均 ≥5 ㎡；
 *   · 不免责声明、个人信息与未成年人单独同意、知识产权、投诉渠道、电子签名效力。
 * 之所以把旧的「90%/80% 阶梯退费」改掉：那是机构自定的折扣退费，低于成都细则
 * 「按已完成课时比例扣除」的要求，属于对消费者不利的格式条款，有被认定无效的风险。
 */
function contract_default_template(): string {
    return <<<'TXT'
合同编号：{{contract_no}}

羽毛球培训服务合同

甲方（培训机构）：{{party_a}}
办学许可证号：{{party_a_license}}
统一社会信用代码：{{party_a_credit}}
法定代表人：{{party_a_rep}}
办学地址：{{party_a_addr}}
联系电话：{{party_a_phone}}
预收费监管账户：{{party_a_account}}（{{party_a_bank}}）

乙方（学员）：{{student_name}}
联系电话：{{student_phone}}{{guardian_block}}

根据《中华人民共和国民法典》《中华人民共和国体育法》《中华人民共和国未成年人保护法》《中华人民共和国个人信息保护法》《中华人民共和国民办教育促进法》《校外培训行政处罚暂行办法》《青少年体育培训行为规范》《关于规范面向中小学生的非学科类校外培训的意见》（教监管〔2022〕4号）《成都市体育发展条例》以及成都市体育类校外培训现行监管规定，甲乙双方就学员参加甲方羽毛球培训服务事宜，在平等、自愿、公平、诚信的基础上协商一致，订立本合同。

第一条　培训服务内容
（一）课程项目：羽毛球培训（体育类非学科培训）；授课形式：线下。甲方不得在培训中安排任何学科类课程内容。
（二）授课地点：{{court_name}}。
（三）主教练：{{coach_name}}。执教人员应持有下列证书之一：体育教练员职称证书、社会体育指导员技术等级证书、全国性单项体育协会颁发的体育技能等级证书、经人力资源和社会保障部确定的人才评价机构颁发的体育职业技能等级证书、教师资格证书；甲方应在办学场所公示执教人员姓名、照片与资质证书编号。
（四）班额与场地：每班次学员不超过三十五人，超过十名学员的班次至少配备二名执教人员；羽毛球项目每班次人均培训面积不低于五平方米。开展属高危险性体育项目的培训时，每班次不超过二十人，并配备一名以上持有急救证书的救护人员。
（五）从业人员审查：甲方按《青少年体育培训行为规范》第十六条对拟录用人员进行背景审查，查询是否具有性侵害、虐待、拐卖、暴力伤害等违法犯罪记录，不录用不适合从事青少年体育培训的人员，不聘用中小学、幼儿园在职教师。
（六）教学内容：握拍与挥拍、发球与接发球、高远球、吊球、杀球、网前技术、步法与体能训练、竞赛规则讲解等基础与进阶内容，具体进度以双方确认的教学计划为准。

第二条　课时、费用与支付
（一）报名总课时{{total_lesson}}课时，单课时长{{lesson_minutes}}分钟，课程单价人民币{{unit_price}}元／课时。
（二）课程总费用人民币{{amount}}元（大写：{{amount_cn}}），含课时费、场地费和基础教学器材使用费；教材、服装、球拍等个人用品由乙方自行购置，甲方不得强制搭售或者指定购买渠道，不得在公示的收费项目和标准之外另行收取任何费用。
（三）培训费应当缴入甲方在四川省校外培训机构信息管理平台备案的预收费监管专用账户：{{party_a_account}}（{{party_a_bank}}）。甲方不得使用其他账户或者个人账户收取培训费，不得通过微信、支付宝、现金等个人方式收款。
（四）依据《青少年体育培训行为规范》第十九条及成都市非学科类校外培训预收费监管规定，甲方不得一次性收取或者以充值、次卡、代管、代存等形式变相收取时间跨度超过三个月或六十课时的费用，且单次收取费用不得超过人民币5000元；须使用《中小学生校外培训服务合同（示范文本）》。甲方不得使用"培训贷"等信贷方式收取培训费用，不得强制、诱导乙方使用消费贷款，不得在收费时捆绑贷款、保险等金融产品或者服务。
（五）甲方收款后应当依法开具发票，发票内容按实际销售情况如实开具；不得以收款收据等"白条"代替发票，不得以举办者或者其他个人名义开具收付款凭证。

第三条　培训期限与上课安排
（一）培训期限自{{start_date}}起至{{end_date}}止，具体上课时间以双方确认的课表为准。
（二）线下培训结束时间不晚于二十时三十分，且不得与学员所在中小学校的教学时间相冲突。
（三）甲方因场地维修、赛事占用、教练安排等原因需要调整上课时间的，应当提前二十四小时通知乙方，并另行安排补课或者顺延。

第四条　请假、补课与考勤
（一）学员因故不能按时上课的，乙方应当提前二十四小时向甲方请假；未请假缺席的，该课时视为已消耗。
（二）乙方每月请假不超过两次的，甲方免费安排补课；超过两次的部分，甲方可以不再安排补课。
（三）甲方应当如实记录每次上课情况，考勤记录是计算剩余课时、办理退费的依据；甲方无正当理由拒不提供考勤记录的，以乙方主张的课时数为准。

第五条　双方权利义务
（一）甲方应当公示办学许可证、营业执照或者民办非企业单位登记证书、收费标准、执教人员资质、预收费监管账户和投诉电话，保证场地、器材符合安全、消防、卫生标准。
（二）甲方及其工作人员不得体罚或者变相体罚、辱骂、歧视学员，不得向学员出售含酒精饮料和烟草制品，不得聘用中小学在职在岗教师从事培训活动。
（三）甲方不得对升学、通过考试或者培训效果作出明示或者暗示的保证性承诺，不得以虚构原价、虚假折扣、虚假宣传等方式开展经营活动。
（四）乙方应当如实告知学员的健康状况、既往病史及不适宜参加剧烈运动的情形，督促学员遵守课堂纪律。
（五）学员故意或者过失损坏场地、器材的，由乙方照价赔偿；甲方对损害发生有过错的，相应减轻乙方责任。

第六条　退费与课程转让
（一）课程开始前退费：乙方在课程开始前提出退费的，甲方应当在五个工作日内，扣除已订购且无法退订的专业训练器材、住宿、交通等必需费用后，将其余费用按原支付渠道一次性退还。
（二）课程开始后退费：乙方在课程开始后提出退费的，按已完成课时的比例扣除相应费用及前款所述必需费用，其余费用应当在十五个工作日内按原支付渠道一次性退还。剩余课时费用＝课程单价×剩余课时。
（三）因甲方原因解除：因甲方停课、终止经营、变更授课地点致乙方明显不便、未经乙方同意将培训服务转由第三方提供等甲方原因不能履行合同的，甲方应当提前一个月告知乙方，并全额退还剩余费用。
（四）因伤病退费：学员因伤病、残疾等身体健康原因不能继续参加培训的，凭二级以上医疗机构诊断证明，甲方应当按剩余课时全额退还费用。
（五）七日无理由退款（甲方自愿承诺，优于法定标准）：乙方自支付课程费用之日起七日内提出退费且未消耗课时的，甲方全额退还，不扣减任何手续费。
（六）办理时限：甲方应当在收到书面退费申请之日起三个工作日内完成课时核对，并书面告知退费金额与计算方式；双方无异议后按本条第（一）（二）项时限退款。
（七）乙方可以将剩余课时转让给第三人一次，受让人应当符合相应课程的健康与年龄要求；甲方不得收取转让手续费。
（八）退费一律按原支付渠道退回，甲方不得以"转课时""换课程""赠品抵扣"等方式替代退款，不得设置不合理的退费条件。

第七条　安全与风险告知
（一）羽毛球运动存在肌肉拉伤、关节扭伤、跌倒碰撞、球拍误伤等风险，甲方已在签约前向乙方及学员告知，并采取场地检查、热身指导、器材维护等安全保障措施。
（二）学员患有心脏病、高血压、哮喘、癫痫等疾病，或者骨关节、脊柱有伤病史、近期接受过手术的，乙方应当在报名时书面告知。乙方隐瞒或者虚报健康状况的，由此造成的损害由乙方自行承担；甲方明知仍安排不适宜课程的，由甲方承担相应责任。
（三）培训期间学员发生身体不适或者意外伤害的，甲方应当立即采取现场急救措施，及时通知乙方并协助送医；甲方按规范配备急救药品器材与不少于一名持急救证书的人员。
（四）甲方投保情况：{{party_a_insurance}}。甲方按《青少年体育培训行为规范》第二十八条投保经营场所责任险，并为学员投保人身意外险提供便利。
（五）甲方在培训场所设置视频图像采集装置，采集与回放视频资料保存不少于九十日；首节课包含场地须知、健康报备、课堂纪律、运动损伤与应急处置等安全教育内容；每年至少组织一次意外突发状况处置演练，并建立极端天气停训机制。
（六）因甲方场地、器材存在安全隐患，或者甲方及其工作人员故意、重大过失造成学员人身损害的，甲方依法承担赔偿责任。本合同任何条款均不免除甲方依法应当承担的人身损害赔偿责任，也不构成对甲方安全保障义务的减轻或者免除。
（七）依据《中华人民共和国民法典》第一千一百九十九条、第一千二百条，学员在培训期间受到人身损害的，甲方未尽到教育、管理职责的，依法承担相应责任。

第八条　个人信息与肖像使用
（一）甲方处理学员及监护人个人信息，应当遵循合法、正当、必要和诚信原则，限于教学管理、安全保障、费用结算、应急处置以及依法向主管部门报送，不得超出上述范围处理，不得向第三方提供（法律另有规定或者取得单独同意的除外）。
（二）学员未满十四周岁的，甲方处理其个人信息应当取得监护人单独同意，并遵守《儿童个人信息网络保护规定》。处理目的、方式、信息种类、保存期限及乙方权利，详见甲方公示的《个人信息保护政策》。
（三）甲方将学员肖像、姓名、训练影像用于招生宣传的，应当事先取得乙方书面（含电子）单独同意；乙方不同意的，甲方不得使用。乙方有权随时撤回该同意，撤回不影响撤回前已进行的处理。
（四）发生或者可能发生个人信息泄露、篡改、丢失的，甲方应当立即采取补救措施，并按规定告知乙方及主管部门。

第九条　知识产权
甲方开发的教学体系、课程大纲、训练视频、教材，其著作权归甲方或者相应权利人所有；乙方仅可为学员个人学习目的使用，不得复制、录制、传播或者用于商业用途。学员本人训练影像的著作权归属由双方另行约定。

第十条　违约责任与合同解除
（一）甲方未按约定提供培训服务，经乙方书面催告后七日内仍未改正的，乙方有权解除合同并要求退还剩余费用。
（二）乙方逾期支付费用超过三十日的，甲方有权解除合同，按实际已消耗课时结算。
（三）本合同中的格式条款，甲方已提请乙方注意与其有重大利害关系的内容，并应乙方要求作出说明；不合理地免除或者减轻甲方责任、加重乙方责任、排除乙方主要权利的条款无效。

第十一条　投诉、争议解决与其他
（一）乙方对收费、退费、教学质量、安全问题有异议的，可以先向甲方投诉（电话：{{party_a_phone}}），甲方应当在三个工作日内答复；也可以向主管部门（{{party_a_supervisor}}）投诉，或者拨打12315、12345。
（二）因本合同发生的争议，双方应当友好协商解决；协商不成的，任何一方可以向合同履行地（培训场所所在地）人民法院提起诉讼。
（三）本合同自乙方（未成年人由监护人作为法定代理人）在线签名、甲方经办人签名并加盖公章之日起生效。依据《中华人民共和国电子签名法》第十四条，可靠的电子签名与手写签名或者盖章具有同等法律效力；双方均对合同文本摘要（SHA-256）、签署时间、签署设备信息予以留存。
（四）本合同一式两份，双方各执一份，具有同等效力。未尽事宜可以签订书面补充协议，补充协议与本合同具有同等效力。
{{guardian_clause}}
TXT;
}

/**
 * 默认模板版本号（升级判断与种子共用，改模板时只改这一处）
 * v1.4（2026-12-14）：依据换为现行有效的《青少年体育培训行为规范》
 *   （2026-11-01 施行、有效期 5 年），原《课外体育培训行为规范》已于 2024-12-14 失效；
 *   同步补齐执教人员 6 类证书、背景审查、高危项目班额、视频留存 90 日、
 *   急救与安保人员、极端天气熔断、年度演练等条款。
 * v1.5（2026-12-14）：生效条件改为「乙方在线签名 + 甲方经办人签名盖章」，
 *   原「甲方确认」只体现管理员点了一次按钮，不足以证明甲方签约主体意思表示。
 */
const CONTRACT_TPL_VER = 'v1.5';

/** 首次使用时写入默认模板（幂等：只在模板表为空时插入） */
function contract_ensure_seed(PDO $pdo): void {
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM contract_template")->fetchColumn();
    if ($cnt === 0) {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO contract_template(name,version,content,status,created_at,updated_at) VALUES(?,?,?,1,?,?)")
            ->execute(['羽毛球培训服务合同（标准版）', CONTRACT_TPL_VER, contract_default_template(), $now, $now]);
        return;
    }
    // 老库升级一：v1.0 是系统最初始的默认稿，一律升级为当前默认稿。
    // ⚠️ 不再叠加「content 是否含 guardian_clause」判断：
    //    那种判断在「管理员改过 v1.0 正文但忘了升级版本号」时仍会误覆盖；
    //    而版本号本身就是「是否经过升级」的标记，纯版本号判断更可靠。
    //    若管理员确实改过 v1.0 正文，应在保存时同步提升版本号。
    $row = $pdo->query("SELECT id, version, content FROM contract_template ORDER BY id LIMIT 1")->fetch();
    if ($row && (string)$row['version'] === 'v1.0') {
        $pdo->prepare("UPDATE contract_template SET content=?, version=?, updated_at=? WHERE id=?")
            ->execute([contract_default_template(), CONTRACT_TPL_VER, date('Y-m-d H:i:s'), (int)$row['id']]);
        return;
    }
    // 老库升级二：v1.1 的统一句已改由「未成年人特别约定」承载，只替换那一句原文
    $pdo->exec("UPDATE contract_template
                   SET content = REPLACE(content, '乙方本人或者其法定代理人代为在线签名', '乙方在线签名'),
                       version = 'v1.2',
                       updated_at = '" . date('Y-m-d H:i:s') . "'
                 WHERE content LIKE '%乙方本人或者其法定代理人代为在线签名%'");
    // 老库升级三（v1.2 → v1.3）：只看「版本仍是 v1.2 且退费条款还是旧默认稿」。
    // 旧稿的 90%/80% 阶梯退费低于成都市细则「按已完成课时比例扣除」的要求，
    // 属于对消费者不利的格式条款，必须换成合规口径；
    // 管理员自行改过条款并升级过版本的，一律不动。
    $row = $pdo->query("SELECT id, version, content FROM contract_template ORDER BY id LIMIT 1")->fetch();
    if ($row && (string)$row['version'] === 'v1.2'
        && strpos((string)$row['content'], '按剩余课时费用的百分之九十退还') !== false) {
        $pdo->prepare("UPDATE contract_template SET content=?, version=?, updated_at=? WHERE id=?")
            ->execute([contract_default_template(), CONTRACT_TPL_VER, date('Y-m-d H:i:s'), (int)$row['id']]);
        return;
    }
    // 老库升级四（v1.3 → v1.4）：v1.3 引用了已失效的《课外体育培训行为规范》。
    // 现行文件是国家体育总局《青少年体育培训行为规范》（2026-11-01 施行），
    // 依据错误会直接影响合同效力判断，所以整篇换成 v1.4；管理员自建模板（不含该引用）不动。
    $row = $pdo->query("SELECT id, version, content FROM contract_template ORDER BY id LIMIT 1")->fetch();
    if ($row && in_array((string)$row['version'], ['v1.3'], true)
        && strpos((string)$row['content'], '课外体育培训行为规范') !== false) {
        $pdo->prepare("UPDATE contract_template SET content=?, version=?, updated_at=? WHERE id=?")
            ->execute([contract_default_template(), CONTRACT_TPL_VER, date('Y-m-d H:i:s'), (int)$row['id']]);
        return;
    }
    // 老库升级五（v1.4 补丁）：v1.4 初版未在开头列明《成都市体育发展条例》，同期补齐。
    $row = $pdo->query("SELECT id, version, content FROM contract_template ORDER BY id LIMIT 1")->fetch();
    if ($row && (string)$row['version'] === 'v1.4'
        && strpos((string)$row['content'], '成都市体育发展条例') === false) {
        $pdo->prepare("UPDATE contract_template SET content=?, version=?, updated_at=? WHERE id=?")
            ->execute([contract_default_template(), CONTRACT_TPL_VER, date('Y-m-d H:i:s'), (int)$row['id']]);
        return;
    }
    // 老库升级六（v1.4 → v1.5）：生效条件加入「甲方经办人签名」。
    // 只替换那一句原文：管理员如果自己改过正文（不含这句）则一律不动。
    $pdo->exec("UPDATE contract_template
                   SET content = REPLACE(content,
                         '本合同自双方签署（乙方在线签名、甲方确认）之日起生效。依据《中华人民共和国电子签名法》第十四条，可靠的电子签名与手写签名或者盖章具有同等法律效力；甲方对合同文本摘要（SHA-256）、签署时间、签署设备信息予以留存。',
                         '本合同自乙方（未成年人由监护人作为法定代理人）在线签名、甲方经办人签名并加盖公章之日起生效。依据《中华人民共和国电子签名法》第十四条，可靠的电子签名与手写签名或者盖章具有同等法律效力；双方均对合同文本摘要（SHA-256）、签署时间、签署设备信息予以留存。'),
                       version = '" . CONTRACT_TPL_VER . "',
                       updated_at = '" . date('Y-m-d H:i:s') . "'
                 WHERE version = 'v1.4'
                   AND content LIKE '%本合同自双方签署（乙方在线签名、甲方确认）之日起生效%'");
}

/** 公开签署链接（家长手机直接打开，无需登录） */
function contract_url(string $token): string {
    return site_url('contract_sign.php?token=' . urlencode($token));
}

/** 签署是否已过期（expire_at 为空表示不限） */
function contract_expired(array $c): bool {
    $exp = (string)($c['expire_at'] ?? '');
    return $exp !== '' && $exp < date('Y-m-d H:i:s');
}

/**
 * 保存 canvas 手写签名（data:image/png;base64,...），统一压成 20KB 以内的 JPEG。
 * 返回相对路径（upload/sign/<prefix>_xxx.jpg）；无有效图片时返回空串（按「仅实名签署」处理）。
 * $prefix：sign（乙方/学员）｜agency（甲方经办人）—— 同一目录下用前缀区分双方签名，便于归档核对。
 */
function contract_sign_save(string $dataUrl, string $prefix = 'sign'): string {
    if (!preg_match('#^data:image/(?:png|jpeg|jpg);base64,#i', $dataUrl, $m)) return '';
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || strlen($bin) < 200) return '';
    if (strlen($bin) > 2 * 1024 * 1024) throw new RuntimeException('签名图过大');

    $im = @imagecreatefromstring($bin);
    if (!$im) return '';

    // 统一铺白底：canvas 透明区域转 JPEG 后会变黑，必须先填充白色
    $w = imagesx($im);
    $h = imagesy($im);
    $canvas = imagecreatetruecolor($w, $h);
    $white  = imagecolorallocate($canvas, 255, 255, 255);
    imagefilledrectangle($canvas, 0, 0, $w - 1, $h - 1, $white);
    imagecopy($canvas, $im, 0, 0, 0, 0, $w, $h);
    imagedestroy($im);
    $im = $canvas;

    // 与 save_image() 同样的双循环压缩：先降质量，仍超标再缩尺寸
    $limit = UPLOAD_IMG_MAX_BYTES;
    $maxW  = 600;
    $floor = 120;
    $data  = null;
    while (true) {
        $cw = imagesx($im);
        $ch = imagesy($im);
        $cur = $im;
        if ($cw > $maxW) {
            $nh  = max(1, (int)round($ch * $maxW / $cw));
            $cur = imagecreatetruecolor($maxW, $nh);
            imagecopyresampled($cur, $im, 0, 0, 0, 0, $maxW, $nh, $cw, $ch);
        }
        $ok = null; $last = null;
        for ($q = 85; $q >= 25; $q -= 5) {
            ob_start();
            imagejpeg($cur, null, $q);
            $d = ob_get_clean();
            $last = $d;
            if (strlen($d) <= $limit) { $ok = $d; break; }
        }
        if ($cur !== $im) imagedestroy($cur);
        if ($ok !== null) { $data = $ok; break; }
        if ($maxW <= $floor) { $data = $last; break; }
        $maxW = (int)round($maxW * 0.8);
    }
    imagedestroy($im);
    if ($data === null) return '';

    $dir = UPLOAD_DIR . 'sign/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $prefix = preg_replace('/[^a-z]/', '', strtolower($prefix));
    if ($prefix === '') $prefix = 'sign';
    $name = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    if (@file_put_contents($dir . $name, $data) === false) return '';
    return 'upload/sign/' . $name;
}

/** 客户端 IP（含反代场景），只取第一个地址；用于签署留痕 */
function contract_ip(): string {
    $fwd = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($fwd !== '') {
        $first = trim(explode(',', $fwd)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) return $first;
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

// ============================================================================
//  签署存证加强（2026-12-10 新增）
//  电子签名要能"对得上"，必须能证明三件事：签的是哪一版正文、谁在哪台设备签的、
//  签完之后正文没被人改过。做法：正文算 sha256 冻结 → 签署时记录 UA → 生成只读快照。
// ============================================================================

/**
 * 合同正文指纹：正文 + 关键要素（编号/学员/金额/课时）一起哈希。
 * 只哈希正文不够——把金额从 3000 改成 300、正文里数字跟着变，哈希也会变，
 * 但把"金额"字段单独改掉而正文不动的情况只有把要素一起纳入才能发现。
 */
function contract_hash(array $c): string {
    $raw = implode("\x1F", [
        (string)($c['no'] ?? ''),
        (string)($c['student_id'] ?? ''),
        number_format((float)($c['amount'] ?? 0), 2, '.', ''),
        (string)($c['total_lesson'] ?? ''),
        str_replace(["\r\n", "\r"], "\n", (string)($c['content'] ?? '')),
    ]);
    return hash('sha256', $raw);
}

/** 指纹是否与当前正文一致（不一致说明落库后被改动过） */
function contract_hash_ok(array $c): bool {
    $h = (string)($c['content_hash'] ?? '');
    if ($h === '') return true;                  // 老合同没有指纹，不判异常
    return hash_equals($h, contract_hash($c));
}

/**
 * 合同的「展示状态」：在数据库 status 之外补一个「已过期」。
 * 为什么不把 status 改成 4：合同到期不等于失效（未上完的课时仍要履约），
 * 也不该由定时任务去翻状态（本机没有计划任务）。这里按 expire_at 现算，永远准确。
 * @return array{key:string,text:string,cls:string} key: draft/pending/active/expired/void
 */
function contract_state(array $c): array {
    $st = (int)($c['status'] ?? 0);
    if ($st === 0) return ['key' => 'draft',  'text' => '待签署', 'cls' => 'orange'];
    if ($st === 1) return ['key' => 'pending', 'text' => '已签署待确认', 'cls' => 'blue'];
    if ($st === 3) return ['key' => 'void',   'text' => '已作废', 'cls' => 'gray'];
    if ($st === 2) {
        $exp = (string)($c['expire_at'] ?? '');
        if ($exp !== '' && substr($exp, 0, 10) < date('Y-m-d')) {
            return ['key' => 'expired', 'text' => '已到期', 'cls' => 'red'];
        }
        return ['key' => 'active', 'text' => '已生效', 'cls' => 'green'];
    }
    return ['key' => 'unknown', 'text' => '未知', 'cls' => 'gray'];
}

/**
 * 某份合同已消耗的课时（= 归属该合同的负向流水绝对值）。
 * 只有 lesson_log.contract_id 归属正确时才有意义，所以写入端必须走 contract_pick_for_lesson()。
 */
function contract_lesson_used(PDO $pdo, int $contractId): int {
    if ($contractId <= 0) return 0;
    $st = $pdo->prepare("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE contract_id=? AND change_num<0");
    $st->execute([$contractId]);
    return (int)$st->fetchColumn();
}

/**
 * 某份合同还剩多少课时（按「实缴课时 − 已消耗」算，不含其他合同与散单）。
 * 实缴课时取 finance.lessons（缴费正、退费负），比 total_lesson 更贴近真实购买量。
 */
function contract_lesson_left(PDO $pdo, array $c): int {
    $cid = (int)($c['id'] ?? 0);
    if ($cid <= 0) return 0;
    $paid = contract_paid($pdo, $cid);
    $bought = (int)$paid['lessons'];
    if ($bought === 0) $bought = (int)($c['total_lesson'] ?? 0);   // 还没录缴费时按合同课时估算
    return $bought - contract_lesson_used($pdo, $cid);
}

/**
 * 为一次课时消耗挑选归属合同（先进先出）。
 * 规则：该学员「已生效(status=2)」的合同按 id 升序，取第一份「还剩课时 > 0」的；
 *       一份都没有则返回 0（记作未归属，绝不硬塞给某份合同）。
 * 为什么 FIFO 而不是按排课所选课程：课时是学员级预付费，先买的先用完才符合家长直觉，
 * 也让「最早的合同先结清」这件事在账面上成立。
 */
function contract_pick_for_lesson(PDO $pdo, int $studentId): int {
    if ($studentId <= 0) return 0;
    $st = $pdo->prepare("SELECT * FROM contract WHERE student_id=? AND status=2 ORDER BY id ASC");
    $st->execute([$studentId]);
    foreach ($st->fetchAll() as $c) {
        $left = contract_lesson_left($pdo, $c);
        if ($left > 0) return (int)$c['id'];
    }
    return 0;
}
/**
 * 甲方经办人是否已完成签名。
 * 口径：姓名 + 手写签名图 + 时间三项都要有 —— 只有姓名没有笔迹，等于没签。
 */
function contract_agency_signed(array $c): bool {
    return trim((string)($c['agency_sign_name'] ?? '')) !== ''
        && trim((string)($c['agency_sign_image'] ?? '')) !== ''
        && trim((string)($c['agency_sign_time'] ?? '')) !== '';
}

/**
 * 生成签署快照（HTML，只读存档）：签完那一刻的正文 + 签署要素一次性固化成文件。
 * 之后就算数据库被改、模板被换，翻出这个文件仍能看到"他当时签的是什么"。
 * 返回相对路径 upload/contract/xxx.html，失败返回空串。
 */
function contract_snapshot_save(array $c, array $extra = []): string {
    $dir = UPLOAD_DIR . 'contract/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_dir($dir)) return '';

    $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $rows = [
        '合同编号'   => $c['no'] ?? '',
        '学员'       => ($c['stu_name'] ?? '') . '（ID ' . ($c['student_id'] ?? '') . '）',
        '合同金额'   => '¥' . number_format((float)($c['amount'] ?? 0), 2),
        '合同课时'   => (int)($c['total_lesson'] ?? 0) . ' 课时',
        '签署人'     => $c['sign_name'] ?? '',
        '监护人'     => trim((string)($c['guardian_name'] ?? '') . ' ' . (string)($c['guardian_relation'] ?? '')),
        '签署时间'   => $c['sign_time'] ?? '',
        '签署 IP'    => $c['sign_ip'] ?? '',
        '签署设备'   => $c['sign_ua'] ?? '',
        '甲方经办人' => $c['agency_sign_name'] ?? '',
        '经办人签名' => $c['agency_sign_image'] ?? '',
        '经办人签名时间' => $c['agency_sign_time'] ?? '',
        '正文指纹'   => 'sha256:' . ($c['content_hash'] ?? ''),
        '快照生成'   => date('Y-m-d H:i:s') . '（' . ($extra['by'] ?? '系统') . '）',
    ];
    $tbl = '';
    foreach ($rows as $k => $v) {
        $tbl .= '<tr><th>' . $h($k) . '</th><td>' . $h($v) . '</td></tr>';
    }
    $html = "<!DOCTYPE html>\n<html lang=\"zh-CN\"><head><meta charset=\"utf-8\">"
        . '<title>签署存证 ' . $h($c['no'] ?? '') . '</title>'
        . '<style>body{font-family:"Microsoft YaHei",SimSun,sans-serif;font-size:14px;line-height:1.9;color:#222;max-width:780px;margin:24px auto;padding:0 16px}'
        . 'h1{font-size:18px;text-align:center}table.ev{width:100%;border-collapse:collapse;margin:12px 0 20px}'
        . 'table.ev th{width:110px;text-align:right;font-weight:normal;color:#666;padding:3px 8px;border-bottom:1px solid #eee}'
        . 'table.ev td{padding:3px 8px;border-bottom:1px solid #eee;word-break:break-all}'
        . '.body{white-space:pre-wrap;border:1px solid #ddd;padding:14px;background:#fcfcfc;margin-top:8px}'
        . '.sig{color:#888;font-size:12px;margin-top:16px}</style></head><body>'
        . '<h1>羽毛球培训服务合同 · 签署存证</h1>'
        . '<table class="ev">' . $tbl . '</table>'
        . '<div style="font-weight:bold">合同正文（签署时版本）</div>'
        . '<div class="body">' . $h($c['content'] ?? '') . '</div>'
        . '<div class="sig">本文件由系统在签署完成时自动生成，正文与数据库指纹一一对应；如需核验，重新计算正文 SHA-256 与上方指纹比对即可。</div>'
        . '</body></html>';

    $name = 'ct_' . preg_replace('/[^0-9A-Za-z_-]/', '', (string)($c['no'] ?? 'x')) . '_'
        . (int)($c['id'] ?? 0) . '_' . date('YmdHis') . '.html';
    if (@file_put_contents($dir . $name, $html) === false) return '';
    return 'upload/contract/' . $name;
}

// ============================================================================
//  合同 ↔ 缴费 ↔ 课时（2026-12-10 新增）
// ============================================================================

/**
 * 某份合同的收款/课时履约情况。
 * 退费按负数冲抵，所以「实收」= 缴费合计 − 退费合计。
 */
function contract_paid(PDO $pdo, int $contractId): array {
    $out = ['pay' => 0.0, 'refund' => 0.0, 'net' => 0.0, 'lessons' => 0, 'rows' => 0];
    if ($contractId <= 0) return $out;
    $st = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN type='缴费' THEN amount ELSE 0 END),0) AS pay,
            COALESCE(SUM(CASE WHEN type='退费' THEN amount ELSE 0 END),0) AS refund,
            COALESCE(SUM(CASE WHEN type='缴费' THEN lessons ELSE -lessons END),0) AS lessons,
            COUNT(*) AS rows
        FROM finance WHERE contract_id=?");
    $st->execute([$contractId]);
    $r = $st->fetch() ?: [];
    $out['pay']     = (float)($r['pay'] ?? 0);
    $out['refund']  = (float)($r['refund'] ?? 0);
    $out['net']     = $out['pay'] - $out['refund'];
    $out['lessons'] = (int)($r['lessons'] ?? 0);
    $out['rows']    = (int)($r['rows'] ?? 0);
    return $out;
}

/**
 * 履约状态：结清 / 部分收款 / 未收款 / 超收。
 * 口径（2026-12-17 修正）：欠不欠只看「缴费合计」——退费是机构退钱给学员，
 * 不构成学员欠款，不能拿净额（缴费−退费）当待收，否则退过费的合同永远停在
 * 「部分收款」且待收 > 0，误导催收与补缴。超收则用实收净额判断（缴满后退完
 * 净额仍超合同金额才是真多收）。允许 0.01 的浮点误差。
 */
function contract_pay_state(array $c, array $paid): array {
    $amount = (float)($c['amount'] ?? 0);
    $pay    = (float)($paid['pay'] ?? $paid['net'] ?? 0);  // 缴费合计（判欠款）；调用方只传 net 时退化为旧口径
    $net    = (float)($paid['net'] ?? $pay);               // 实收净额（判超收）
    if ($amount <= 0)                 return ['key' => 'free',  'text' => '未约定金额', 'cls' => 'gray'];
    if ($pay <= 0.009)                return ['key' => 'none',  'text' => '未收款',     'cls' => 'red'];
    if ($pay + 0.01 < $amount)        return ['key' => 'part',  'text' => '部分收款',   'cls' => 'orange'];
    if ($net - 0.01 > $amount)        return ['key' => 'over',  'text' => '超收',       'cls' => 'red'];
    return ['key' => 'done', 'text' => '已结清', 'cls' => 'green'];
}

// ============================================================================
//  到期 / 课时 / 待签提醒（2026-12-10 新增）
//  只做"扫一遍给结论"，怎么展示、要不要发通知由调用方决定。
// ============================================================================

/**
 * 扫描需要关注的合同，返回按紧急度排序的列表。
 *  $days       生效合同距到期 <= $days 天要提醒
 *  $signDays   待签署超过 $signDays 天还没签要提醒（合同发出去没人签，是最常见的漏洞）
 *  $lessonLeft 合同课时已用剩 <= $lessonLeft 课时要提醒
 */
function contract_alert_scan(PDO $pdo, int $days = 30, int $signDays = 3, int $lessonLeft = 2): array {
    $today = date('Y-m-d');
    $pos   = $pdo->prepare("SELECT c.*, s.name AS stu_name, s.phone AS stu_phone
        FROM contract c LEFT JOIN student s ON c.student_id = s.id
        WHERE c.status = 2 ORDER BY c.id DESC");
    $pos->execute();
    $list = [];
    foreach ($pos->fetchAll() as $c) {
        // 到期提醒
        if (!empty($c['expire_at'])) {
            $left = (int)floor((strtotime(substr($c['expire_at'], 0, 10)) - strtotime($today)) / 86400);
            if ($left < 0) {
                $list[] = ['type' => '过期', 'cls' => 'red', 'id' => (int)$c['id'], 'no' => $c['no'],
                    'student_id' => (int)$c['student_id'], 'stu_name' => $c['stu_name'],
                    'text' => '合同已于 ' . substr($c['expire_at'], 0, 10) . ' 到期（逾期 ' . (-$left) . ' 天），请续签', 'weight' => 0];
            } elseif ($left <= $days) {
                $list[] = ['type' => '将到期', 'cls' => 'orange', 'id' => (int)$c['id'], 'no' => $c['no'],
                    'student_id' => (int)$c['student_id'], 'stu_name' => $c['stu_name'],
                    'text' => '合同 ' . $left . ' 天后到期（' . substr($c['expire_at'], 0, 10) . '），可提前续签', 'weight' => 1 + $left];
            }
        }
        // 合同课时不足：按「本合同」口径算（实缴课时 − 本合同已消耗），
        // 不再拿学员全局池余额去比单份合同的课时数 —— 一个人两份合同时那样会永远不报。
        $leftLesson = contract_lesson_left($pdo, $c);
        if ((int)$c['total_lesson'] > 0 && $leftLesson <= $lessonLeft) {
            $used = contract_lesson_used($pdo, (int)$c['id']);
            $list[] = ['type' => '课时不足', 'cls' => $leftLesson <= 0 ? 'red' : 'orange', 'id' => (int)$c['id'], 'no' => $c['no'],
                'student_id' => (int)$c['student_id'], 'stu_name' => $c['stu_name'],
                'text' => '本合同剩余 ' . $leftLesson . ' 课时（约定 ' . (int)$c['total_lesson'] . '、已用 ' . $used . '），需提醒续费',
                'weight' => $leftLesson <= 0 ? 0 : 2 + $leftLesson];
        }
    }
    // 待签署超时
    $pend = $pdo->prepare("SELECT c.*, s.name AS stu_name FROM contract c LEFT JOIN student s ON c.student_id = s.id
        WHERE c.status = 0 ORDER BY c.id DESC");
    $pend->execute();
    foreach ($pend->fetchAll() as $c) {
        $out = (int)floor((time() - strtotime($c['created_at'])) / 86400);
        if ($out >= $signDays) {
            $list[] = ['type' => '待签署', 'cls' => 'blue', 'id' => (int)$c['id'], 'no' => $c['no'],
                'student_id' => (int)$c['student_id'], 'stu_name' => $c['stu_name'],
                'text' => '发出 ' . $out . ' 天仍未签署，请提醒家长或重新发送链接', 'weight' => 3];
        }
    }
    usort($list, function ($a, $b) { return $a['weight'] <=> $b['weight']; });
    return $list;
}