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
第十一条　未成年人特别约定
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
 * 正文口径与《羽毛球培训服务合同（修订稿）》一致：七日无理由退款、阶梯退费、
 * 预收费不超过 3 个月或 60 课时且单次不超过 5000 元。
 */
function contract_default_template(): string {
    return <<<'TXT'
合同编号：{{contract_no}}

羽毛球培训服务合同

甲方（培训机构）：{{party_a}}
办学地址：{{party_a_addr}}
联系电话：{{party_a_phone}}

乙方（学员）：{{student_name}}
联系电话：{{student_phone}}{{guardian_block}}

根据《中华人民共和国民法典》《中华人民共和国未成年人保护法》《中华人民共和国个人信息保护法》《青少年体育培训行为规范》等规定，甲乙双方就学员参加甲方羽毛球培训服务事宜，在平等、自愿、公平、诚信的基础上协商一致，订立本合同。

第一条　培训服务内容
（一）课程项目：羽毛球培训；授课形式：线下。
（二）授课地点：{{court_name}}。
（三）主教练：{{coach_name}}。
（四）教学内容：握拍与挥拍、发球与接发球、高远球、吊球、杀球、网前技术、步法与体能训练、竞赛规则讲解等基础与进阶内容，具体进度以双方确认的教学计划为准。

第二条　课时、费用与支付
（一）报名总课时{{total_lesson}}课时，单课时长{{lesson_minutes}}分钟，课程单价人民币{{unit_price}}元／课时。
（二）课程总费用人民币{{amount}}元（大写：{{amount_cn}}），含课时费、场地费和基础教学器材使用费；教材、服装、球拍等个人用品由乙方自行购置，甲方不得强制搭售。
（三）乙方按甲方公示的收费项目和标准支付，甲方收款后应当开具发票或者其他收费凭证。
（四）依据《青少年体育培训行为规范》第十九条，甲方不得一次性收取或者以充值、次卡等形式变相收取时间跨度超过三个月或六十课时的费用，且单次收取费用不得超过人民币5000元。学员培训需求超出上述范围的，双方另行签订分期培训协议。

第三条　培训期限与上课安排
（一）培训期限自{{start_date}}起至{{end_date}}止，具体上课时间以双方确认的课表为准。
（二）甲方因场地维修、赛事占用、教练安排等原因需要调整上课时间的，应当提前二十四小时通知乙方，并另行安排补课或者顺延。

第四条　请假、补课与考勤
（一）学员因故不能按时上课的，乙方应当提前二十四小时向甲方请假；未请假缺席的，该课时视为已消耗。
（二）乙方每月请假不超过两次的，甲方免费安排补课；超过两次的部分，甲方可以不再安排补课。
（三）甲方应当如实记录每次上课情况，考勤记录是计算剩余课时、办理退费的依据；甲方无正当理由拒不提供考勤记录的，以乙方主张的课时数为准。

第五条　双方权利义务
（一）甲方应当公示登记证书、收费标准、执教人员资质和投诉电话，保证场地、器材符合安全、消防、卫生标准。
（二）甲方及其工作人员不得体罚或者变相体罚、辱骂学员，不得向学员出售含酒精饮料和烟草制品。
（三）乙方应当如实告知学员的健康状况、既往病史及不适宜参加剧烈运动的情形，督促学员遵守课堂纪律。
（四）学员故意或者过失损坏场地、器材的，由乙方照价赔偿。

第六条　退费与课程转让
（一）七日无理由退款。乙方自支付课程费用之日起七日内提出退费的，除乙方在订立本合同前已从甲方或者其他经营者处获得过相同培训服务外，甲方应当按未消耗课时全额退还相应费用，不扣减手续费；已经上过的课时按课程单价扣除。
（二）开课七日后的退费。乙方因个人原因提出退费的：学员尚未开始上课的，甲方全额退还课程费用，已实际发生的教材、服装等费用凭票据据实扣除；已开始上课且剩余课时占报名总课时百分之五十以上的，甲方按剩余课时费用的百分之九十退还；剩余课时占报名总课时百分之五十及以下的，按剩余课时费用的百分之八十退还。剩余课时费用＝课程单价×剩余课时。
（三）因甲方停课、终止经营、变更授课地点致乙方明显不便、未经乙方同意将培训服务转由第三方提供等甲方原因解除合同的，甲方应当全额退还剩余课时费用，并自解除之日起按全国银行间同业拆借中心公布的一年期贷款市场报价利率计付利息。
（四）学员因伤病、残疾等身体健康原因不能继续参加培训的，凭二级以上医疗机构诊断证明，甲方应当按剩余课时全额退还费用。
（五）甲方应当在收到书面退费申请之日起五个工作日内完成课时核对并告知退费金额，双方无异议的，在十个工作日内退款到账。
（六）乙方可以将剩余课时转让给第三人一次，受让人应当符合相应课程的健康与年龄要求；甲方不得收取转让手续费。

第七条　安全与风险告知
（一）羽毛球运动存在肌肉拉伤、关节扭伤、跌倒碰撞、球拍误伤等风险，甲方已在签约前向乙方及学员告知。
（二）学员患有心脏病、高血压、哮喘、癫痫等疾病，或者骨关节、脊柱有伤病史、近期接受过手术的，乙方应当在报名时书面告知。乙方隐瞒或者虚报健康状况的，由此造成的损害由乙方自行承担；甲方明知仍安排不适宜课程的，由甲方承担相应责任。
（三）培训期间学员发生身体不适或者意外伤害的，甲方应当立即采取现场急救措施，及时通知乙方并协助送医。
（四）因甲方场地、器材存在安全隐患，或者甲方及其工作人员故意、重大过失造成学员人身损害的，甲方依法承担赔偿责任，本合同的任何约定均不免除该责任。

第八条　个人信息与肖像使用
（一）甲方收集的学员及监护人信息仅用于教学管理、安全保障、费用结算和应急处置，不得向第三方提供，法律另有规定或者取得单独同意的除外。
（二）甲方将学员肖像、姓名、训练影像用于招生宣传的，应当事先取得乙方书面同意；乙方不同意的，甲方不得使用。

第九条　违约责任、合同解除与争议解决
（一）甲方未按约定提供培训服务，经乙方书面催告后七日内仍未改正的，乙方有权解除合同并要求退还剩余费用。
（二）乙方逾期支付费用超过三十日的，甲方有权解除合同，按实际已消耗课时结算。
（三）因本合同发生的争议，双方应当友好协商解决；协商不成的，任何一方可以向合同履行地（培训场所所在地）人民法院提起诉讼。

第十条　其他约定
（一）本合同自双方签署（乙方在线签名、甲方确认）之日起生效，一式两份，双方各执一份，具有同等效力。
（二）本合同未尽事宜，双方可以签订书面补充协议，补充协议与本合同具有同等效力。
（三）甲方已提请乙方注意本合同中与乙方有重大利害关系的条款，并应乙方要求作出说明。
{{guardian_clause}}
TXT;
}

/** 首次使用时写入默认模板（幂等：只在模板表为空时插入） */
function contract_ensure_seed(PDO $pdo): void {
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM contract_template")->fetchColumn();
    if ($cnt === 0) {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO contract_template(name,version,content,status,created_at,updated_at) VALUES(?,?,?,1,?,?)")
            ->execute(['羽毛球培训服务合同（标准版）', 'v1.2', contract_default_template(), $now, $now]);
        return;
    }
    // 老库升级一：v1.0 且正文里没有任何未成年人变量 → 说明还是系统自带的旧默认稿（没被人工改过），
    // 直接升级为当前默认稿；只要管理员动过正文（或已含 guardian_clause）就一律不碰。
    $row = $pdo->query("SELECT id, version, content FROM contract_template ORDER BY id LIMIT 1")->fetch();
    if ($row && (string)$row['version'] === 'v1.0' && strpos((string)$row['content'], 'guardian_clause') === false) {
        $pdo->prepare("UPDATE contract_template SET content=?, version='v1.2', updated_at=? WHERE id=?")
            ->execute([contract_default_template(), date('Y-m-d H:i:s'), (int)$row['id']]);
        return;
    }
    // 老库升级二：v1.1 的统一句已改由「第十一条 未成年人特别约定」承载，这里只替换那一句原文，
    // 其余人工改动（改过的金额口径、加过的条款）全部保留。
    $pdo->exec("UPDATE contract_template
                   SET content = REPLACE(content, '乙方本人或者其法定代理人代为在线签名', '乙方在线签名'),
                       version = 'v1.2',
                       updated_at = '" . date('Y-m-d H:i:s') . "'
                 WHERE content LIKE '%乙方本人或者其法定代理人代为在线签名%'");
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
 * 返回相对路径（upload/sign/xxx.jpg）；无有效图片时返回空串（按「仅实名签署」处理）。
 */
function contract_sign_save(string $dataUrl): string {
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
    $name = 'sign_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.jpg';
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
 * 口径：合同金额与实收净额比较，允许 0.01 的浮点误差。
 */
function contract_pay_state(array $c, array $paid): array {
    $amount = (float)($c['amount'] ?? 0);
    $net    = (float)($paid['net'] ?? 0);
    if ($amount <= 0)                 return ['key' => 'free',  'text' => '未约定金额', 'cls' => 'gray'];
    if ($net <= 0.009)                return ['key' => 'none',  'text' => '未收款',     'cls' => 'red'];
    if ($net + 0.01 < $amount)        return ['key' => 'part',  'text' => '部分收款',   'cls' => 'orange'];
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
        // 合同课时不足
        $total = (int)$c['total_lesson'];
        if ($total > 0) {
            $st = $pdo->prepare("SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id=?");
            $st->execute([(int)$c['student_id']]);
            $remain = (int)$st->fetchColumn();
            if ($remain <= $lessonLeft) {
                $list[] = ['type' => '课时不足', 'cls' => $remain <= 0 ? 'red' : 'orange', 'id' => (int)$c['id'], 'no' => $c['no'],
                    'student_id' => (int)$c['student_id'], 'stu_name' => $c['stu_name'],
                    'text' => '该生剩余课时 ' . $remain . ' 节（合同 ' . $total . ' 节），需提醒续费', 'weight' => $remain <= 0 ? 0 : 2 + $remain];
            }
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