<?php
// ============================================================================
// 税务测算与申报台账公共函数库
// ----------------------------------------------------------------------------
// 政策依据（均为录入时的现行规定，所有税率/阈值均可在后台调整）：
// 1) 增值税：财税〔2016〕36号附件1《营业税改征增值税试点实施办法》
//    羽毛球培训属于「生活服务—文化体育服务」，一般纳税人适用 6% 税率，
//    小规模纳税人适用 3% 征收率。
// 2) 小规模纳税人优惠：财政部 税务总局公告2023年第19号
//    月销售额 10 万元以下（含本数）免征增值税；3% 征收率减按 1% 征收，
//    执行至 2027-12-31。销售额指「不含税销售额」。
// 3) 附加税费：《城市维护建设税法》按市区 7%、县城/镇 5%、其他 1%；
//    教育费附加 3%；地方教育附加 2%，均以实际缴纳的增值税为计税依据。
// 4) 「六税两费」减半：财政部 税务总局公告2023年第12号，
//    增值税小规模纳税人、小型微利企业和个体工商户可减半征收。
// 5) 企业所得税：小型微利企业减按 25% 计入应纳税所得额、按 20% 税率，
//    实际税负 5%，执行至 2027-12-31（财政部 税务总局公告2023年第12号）。
// 6) 印花税：培训服务合同不属于《印花税法》所附税目税率表列举的应税凭证，
//    不征印花税。
// ⚠️ 税收政策会调整，本模块只做「申报测算与台账管理」，
//    最终应纳金额以电子税务局申报结果及主管税务机关认定为准。
// ============================================================================

// 税务参数默认值（首次读取时写入 tax_setting 表）
function tax_defaults(): array {
    return [
        'company_name'     => '',        // 单位名称（打印申报表用）
        'taxpayer_no'      => '',        // 纳税人识别号
        'declare_place'    => '',        // 主管税务机关
        'taxpayer_type'    => 'small',   // 纳税人类型：small=小规模 / general=一般
        'vat_rate_small'   => 1,         // 小规模征收率（%，现行减按1%）
        'vat_rate_general' => 6,         // 一般纳税人税率（%）
        'small_exempt'     => 100000,    // 小规模月销售额免税标准（元，0=不启用）
        'surtax_city'      => 7,         // 城市维护建设税税率（%）
        'surtax_edu'       => 3,         // 教育费附加费率（%）
        'surtax_local_edu' => 2,         // 地方教育附加费率（%）
        'surtax_halve'     => 1,         // 是否享受「六税两费」减半：1是 0否
        'cit_mode'         => 'revenue', // 企业所得税方式：none=不测算 / revenue=按收入核定 / profit=按收入减课酬
        'cit_income_rate'  => 10,        // 核定征收应税所得率（%）
        'cit_rate'         => 5,         // 企业所得税实际税负（%，小型微利默认5%）
    ];
}

// 读取税务参数：数据库值覆盖默认值，并做类型转换
function tax_config(PDO $pdo): array {
    $cfg = tax_defaults();
    try {
        $rows = $pdo->query("SELECT skey, sval FROM tax_setting")->fetchAll();
        foreach ($rows as $r) {
            if (array_key_exists($r['skey'], $cfg)) { $cfg[$r['skey']] = $r['sval']; }
        }
    } catch (PDOException $e) {
        // 表尚未建立时退回默认值，避免整页 500
    }
    // 数值型参数统一转 float/int，避免字符串参与计算
    foreach (['vat_rate_small','vat_rate_general','small_exempt','surtax_city','surtax_edu','surtax_local_edu','cit_income_rate','cit_rate'] as $k) {
        $cfg[$k] = (float)$cfg[$k];
    }
    $cfg['surtax_halve'] = (int)$cfg['surtax_halve'];
    // 纳税人类型与所得税方式必须落在白名单内
    if (!in_array($cfg['taxpayer_type'], ['small','general'], true)) { $cfg['taxpayer_type'] = 'small'; }
    if (!in_array($cfg['cit_mode'], ['none','revenue','profit'], true)) { $cfg['cit_mode'] = 'revenue'; }
    return $cfg;
}

// 保存税务参数：只接受白名单键，逐项校验范围后 UPSERT
function tax_config_save(PDO $pdo, array $in): array {
    $cur = tax_config($pdo);
    // 文本类字段：长度限制，去掉控制字符
    $textKeys = ['company_name','taxpayer_no','declare_place'];
    foreach ($textKeys as $k) {
        $v = trim((string)($in[$k] ?? $cur[$k]));
        $cur[$k] = mb_substr($v, 0, 100, 'UTF-8');
    }
    // 枚举类字段
    $cur['taxpayer_type'] = (($in['taxpayer_type'] ?? $cur['taxpayer_type']) === 'general') ? 'general' : 'small';
    $citMode = (string)($in['cit_mode'] ?? $cur['cit_mode']);
    $cur['cit_mode'] = in_array($citMode, ['none','revenue','profit'], true) ? $citMode : 'revenue';
    // 百分比类字段：限定 0~100
    $pctKeys = ['vat_rate_small','vat_rate_general','surtax_city','surtax_edu','surtax_local_edu','cit_income_rate','cit_rate'];
    foreach ($pctKeys as $k) {
        $v = (float)($in[$k] ?? $cur[$k]);
        if ($v < 0) { $v = 0; }
        if ($v > 100) { $v = 100; }
        $cur[$k] = round($v, 4);
    }
    // 免税标准：非负数，最多两位小数
    $cur['small_exempt'] = max(0, round((float)($in['small_exempt'] ?? $cur['small_exempt']), 2));
    // 减半开关：只接受 0/1
    $cur['surtax_halve'] = ((int)($in['surtax_halve'] ?? $cur['surtax_halve']) === 1) ? 1 : 0;

    // 逐键写入（UPSERT），updated_at 统一取上海时区当前时间
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare("INSERT INTO tax_setting(skey, sval, updated_at) VALUES(?,?,?)
        ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at");
    foreach ($cur as $k => $v) {
        $st->execute([$k, (string)$v, $now]);
    }
    return $cur;
}

// 解析申报所属期：返回起止时间、月份列表、展示名称；非法输入返回 null
function tax_period(string $type, string $period): ?array {
    $type = ($type === 'quarter') ? 'quarter' : 'month';
    if ($type === 'month') {
        // 月度格式：YYYY-MM
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) { return null; }
        $start = $period . '-01';                                  // 当月第一天
        $end   = date('Y-m-t', strtotime($start));                 // 当月最后一天
        $label = $m[1] . '年' . (int)$m[2] . '月';                 // 展示名称
        $months = [$period];                                       // 所属月份列表
    } else {
        // 季度格式：YYYY-Q1 ~ YYYY-Q4
        if (!preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) { return null; }
        $q  = (int)$m[2];                                          // 季度序号
        $sm = ($q - 1) * 3 + 1;                                    // 季度首月
        $start = sprintf('%s-%02d-01', $m[1], $sm);                // 季度第一天
        $em    = $sm + 2;                                          // 季度末月
        $end   = date('Y-m-t', strtotime(sprintf('%s-%02d-01', $m[1], $em))); // 季度最后一天
        $label = $m[1] . '年第' . $q . '季度';                     // 展示名称
        $months = [];                                              // 所属月份列表
        for ($i = 0; $i < 3; $i++) {
            $months[] = date('Y-m', strtotime($start . ' +' . $i . ' month'));
        }
    }
    // 申报期限：次月 15 日内（遇节假日顺延，页面注明以税务局公告为准）
    $nextFirst = date('Y-m-01', strtotime($end . ' +1 day'));      // 次月第一天
    $due = date('Y-m-d', strtotime($nextFirst . ' +14 days'));     // 次月15日
    return [
        'type'   => $type,
        'period' => $period,
        'start'  => $start . ' 00:00:00',
        'end'    => $end . ' 23:59:59',
        'label'  => $label,
        'months' => $months,
        'due'    => $due,
    ];
}

// 金额统一保留两位小数（四舍五入）
function tax_r2($v): float {
    return round((float)$v, 2);
}

// 核心测算：按所属期汇总收入、计算增值税/附加税费/企业所得税
// $inputTax 仅一般纳税人使用（本期进项税额），$carryIn 为上期留抵税额
function tax_calc(PDO $pdo, array $cfg, string $type, string $period, float $inputTax = 0, float $carryIn = 0): array {
    $p = tax_period($type, $period);
    if ($p === null) {
        return ['ok' => false, 'msg' => '所属期格式不正确'];
    }
    // 当期缴费合计（含税）
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='缴费' AND created_at BETWEEN ? AND ?");
    $st->execute([$p['start'], $p['end']]);
    $pay = tax_r2($st->fetchColumn());
    // 当期退费合计（含税，正数）
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='退费' AND created_at BETWEEN ? AND ?");
    $st->execute([$p['start'], $p['end']]);
    $refund = tax_r2($st->fetchColumn());
    // 净收入（含税）：退费冲减当期销售额
    $net = tax_r2($pay - $refund);

    // 适用税率/征收率
    $rate = ($cfg['taxpayer_type'] === 'general') ? (float)$cfg['vat_rate_general'] : (float)$cfg['vat_rate_small'];
    // 不含税销售额 = 含税收入 ÷ (1 + 税率)
    $sales = ($rate > 0) ? tax_r2($net / (1 + $rate / 100)) : $net;

    // 小规模纳税人免税判定：月销售额不超过标准（季度按 3 个月合计）
    $exempt = false;
    if ($cfg['taxpayer_type'] === 'small' && (float)$cfg['small_exempt'] > 0) {
        $limit = ($p['type'] === 'quarter') ? (float)$cfg['small_exempt'] * 3 : (float)$cfg['small_exempt'];
        if ($net >= 0 && $sales <= $limit) { $exempt = true; }
    }

    // 销项税额（免税时为 0；负数销售额不产生负数税额）
    $vatOutput = $exempt ? 0.00 : tax_r2(max(0, $sales) * $rate / 100);

    // 实际应纳增值税与留抵结转
    $inputTax = max(0, tax_r2($inputTax));
    $carryIn  = max(0, tax_r2($carryIn));
    if ($cfg['taxpayer_type'] === 'general') {
        // 一般纳税人：应纳 = 销项 - 进项 - 上期留抵，不足部分结转下期
        $available = tax_r2($inputTax + $carryIn);                 // 可抵扣合计
        $vatPayable = tax_r2(max(0, $vatOutput - $available));     // 本期应纳
        $carryOut   = tax_r2(max(0, $available - $vatOutput));     // 期末留抵
    } else {
        // 小规模纳税人：不得抵扣进项，直接按征收率计算
        $vatPayable = $vatOutput;
        $carryOut   = 0.00;
    }

    // 附加税费：以实际缴纳的增值税为计税依据，增值税为 0 则附加为 0
    $city     = tax_r2($vatPayable * (float)$cfg['surtax_city'] / 100);
    $edu      = tax_r2($vatPayable * (float)$cfg['surtax_edu'] / 100);
    $localEdu = tax_r2($vatPayable * (float)$cfg['surtax_local_edu'] / 100);
    $surtax   = tax_r2($city + $edu + $localEdu);
    // 「六税两费」减半：仅小规模纳税人且开关开启时适用
    $halve = ($cfg['taxpayer_type'] === 'small' && (int)$cfg['surtax_halve'] === 1 && $surtax > 0);
    if ($halve) {
        $city     = tax_r2($city / 2);
        $edu      = tax_r2($edu / 2);
        $localEdu = tax_r2($localEdu / 2);
        $surtax   = tax_r2($city + $edu + $localEdu);
    }

    // 企业所得税：按季预缴，月度不测算；查账征收仅扣除课酬支出
    $citTaxable = 0.00;
    $citAmount  = 0.00;
    $coachCost  = 0.00;
    if ($p['type'] === 'quarter' && $cfg['cit_mode'] !== 'none') {
        if ($cfg['cit_mode'] === 'profit') {
            // 课酬支出：按所属月份汇总已生成的课酬结算单
            $ph = implode(',', array_fill(0, count($p['months']), '?'));
            $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM coach_settle WHERE month IN ({$ph})");
            $st->execute($p['months']);
            $coachCost = tax_r2($st->fetchColumn());
            $citTaxable = tax_r2(max(0, $sales - $coachCost));
        } else {
            // 核定征收：应纳税所得额 = 不含税销售额 × 应税所得率
            $citTaxable = tax_r2(max(0, $sales) * (float)$cfg['cit_income_rate'] / 100);
        }
        $citAmount = tax_r2($citTaxable * (float)$cfg['cit_rate'] / 100);
    }

    // 本期税费合计
    $total = tax_r2($vatPayable + $surtax + $citAmount);

    // 合规提示：随测算结果一起返回，页面上逐条展示
    $notes = [];
    if ($exempt) {
        $notes[] = '本期不含税销售额未超过小规模纳税人免税标准，增值税及附加税费为 0（财政部 税务总局公告2023年第19号）。';
    }
    if ($cfg['taxpayer_type'] === 'general' && $carryOut > 0) {
        $notes[] = '本期进项税额大于销项税额，形成期末留抵 ' . number_format($carryOut, 2) . ' 元，可结转下期继续抵扣。';
    }
    if ($cfg['taxpayer_type'] === 'small' && (float)$cfg['vat_rate_small'] == 1.0) {
        $notes[] = '小规模纳税人 3% 征收率减按 1% 执行，政策执行至 2027-12-31；如政策调整请在「税务设置」中修改征收率。';
    }
    if ($halve) {
        $notes[] = '已按「六税两费」减半政策计算城市维护建设税、教育费附加和地方教育附加（财政部 税务总局公告2023年第12号）。';
    }
    if ($p['type'] === 'month' && $cfg['cit_mode'] !== 'none') {
        $notes[] = '企业所得税按季预缴，本页月度测算不计企业所得税，请选择季度所属期测算。';
    }
    if ($cfg['cit_mode'] === 'profit') {
        $notes[] = '查账征收下仅扣除了课酬结算支出，场地租金、水电、折旧等成本请由财务在申报时补充，实际应纳税所得额以账载金额为准。';
    }
    if ($net < 0) {
        $notes[] = '本期退费大于缴费，净销售额为负数；增值税申报需按红字发票或留抵规定处理，请人工复核。';
    }
    $notes[] = '培训服务合同不属于《印花税法》税目，不征印花税；如涉及场地租赁合同，请另行申报印花税。';
    $notes[] = '本页为申报测算台账，最终应纳税额以电子税务局申报结果及主管税务机关认定为准。';

    return [
        'ok'             => true,
        'period_type'    => $p['type'],
        'period'         => $p['period'],
        'period_label'   => $p['label'],
        'period_start'   => $p['start'],
        'period_end'     => $p['end'],
        'due_date'       => $p['due'],
        'months'         => $p['months'],
        'taxpayer_type'  => $cfg['taxpayer_type'],
        'pay_total'      => $pay,
        'refund_total'   => $refund,
        'net_revenue'    => $net,
        'vat_rate'       => $rate,
        'sales_ex_tax'   => $sales,
        'vat_exempt'     => $exempt ? 1 : 0,
        'vat_output'     => $vatOutput,
        'input_tax'      => $inputTax,
        'carry_in'       => $carryIn,
        'vat_payable'    => $vatPayable,
        'carry_out'      => $carryOut,
        'city_tax'       => $city,
        'edu_tax'        => $edu,
        'local_edu_tax'  => $localEdu,
        'surtax_amount'  => $surtax,
        'surtax_halve'   => $halve ? 1 : 0,
        'cit_mode'       => $cfg['cit_mode'],
        'cit_taxable'    => $citTaxable,
        'cit_rate'       => (float)$cfg['cit_rate'],
        'cit_amount'     => $citAmount,
        'coach_cost'     => $coachCost,
        'total_tax'      => $total,
        'notes'          => $notes,
    ];
}

// 保存/更新申报台账：同一 (period_type, period) 唯一，重复保存覆盖
function tax_return_save(PDO $pdo, array $d, string $by): void {
    $now = date('Y-m-d H:i:s');
    $sql = "INSERT INTO tax_return(
                period_type, period, taxpayer_type, pay_total, refund_total, net_revenue,
                sales_ex_tax, vat_rate, vat_output, input_tax, carry_in, vat_payable, carry_out,
                vat_exempt, city_tax, edu_tax, local_edu_tax, surtax_amount, surtax_halve,
                cit_mode, cit_taxable, cit_rate, cit_amount, total_tax,
                remark, created_by, created_at, updated_at
            ) VALUES(
                :period_type, :period, :taxpayer_type, :pay_total, :refund_total, :net_revenue,
                :sales_ex_tax, :vat_rate, :vat_output, :input_tax, :carry_in, :vat_payable, :carry_out,
                :vat_exempt, :city_tax, :edu_tax, :local_edu_tax, :surtax_amount, :surtax_halve,
                :cit_mode, :cit_taxable, :cit_rate, :cit_amount, :total_tax,
                :remark, :created_by, :created_at, :updated_at
            )
            ON CONFLICT(period_type, period) DO UPDATE SET
                taxpayer_type=excluded.taxpayer_type,
                pay_total=excluded.pay_total,
                refund_total=excluded.refund_total,
                net_revenue=excluded.net_revenue,
                sales_ex_tax=excluded.sales_ex_tax,
                vat_rate=excluded.vat_rate,
                vat_output=excluded.vat_output,
                input_tax=excluded.input_tax,
                carry_in=excluded.carry_in,
                vat_payable=excluded.vat_payable,
                carry_out=excluded.carry_out,
                vat_exempt=excluded.vat_exempt,
                city_tax=excluded.city_tax,
                edu_tax=excluded.edu_tax,
                local_edu_tax=excluded.local_edu_tax,
                surtax_amount=excluded.surtax_amount,
                surtax_halve=excluded.surtax_halve,
                cit_mode=excluded.cit_mode,
                cit_taxable=excluded.cit_taxable,
                cit_rate=excluded.cit_rate,
                cit_amount=excluded.cit_amount,
                total_tax=excluded.total_tax,
                remark=excluded.remark,
                updated_at=excluded.updated_at";
    $st = $pdo->prepare($sql);
    $st->execute([
        ':period_type'  => $d['period_type'],
        ':period'       => $d['period'],
        ':taxpayer_type'=> $d['taxpayer_type'],
        ':pay_total'    => tax_r2($d['pay_total']),
        ':refund_total' => tax_r2($d['refund_total']),
        ':net_revenue'  => tax_r2($d['net_revenue']),
        ':sales_ex_tax' => tax_r2($d['sales_ex_tax']),
        ':vat_rate'     => tax_r2($d['vat_rate']),
        ':vat_output'   => tax_r2($d['vat_output']),
        ':input_tax'    => tax_r2($d['input_tax']),
        ':carry_in'     => tax_r2($d['carry_in']),
        ':vat_payable'  => tax_r2($d['vat_payable']),
        ':carry_out'    => tax_r2($d['carry_out']),
        ':vat_exempt'   => (int)$d['vat_exempt'],
        ':city_tax'     => tax_r2($d['city_tax']),
        ':edu_tax'      => tax_r2($d['edu_tax']),
        ':local_edu_tax'=> tax_r2($d['local_edu_tax']),
        ':surtax_amount'=> tax_r2($d['surtax_amount']),
        ':surtax_halve' => (int)$d['surtax_halve'],
        ':cit_mode'     => $d['cit_mode'],
        ':cit_taxable'  => tax_r2($d['cit_taxable']),
        ':cit_rate'     => tax_r2($d['cit_rate']),
        ':cit_amount'   => tax_r2($d['cit_amount']),
        ':total_tax'    => tax_r2($d['total_tax']),
        ':remark'       => (string)($d['remark'] ?? ''),
        ':created_by'   => $by,
        ':created_at'   => $now,
        ':updated_at'   => $now,
    ]);
}

// 读取单条申报台账
function tax_return_get(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM tax_return WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

// 申报台账列表（按所属期倒序）
function tax_return_list(PDO $pdo, int $limit = 60): array {
    $limit = max(1, min(500, (int)$limit));   // safe: 已钳制为 1..500 的整数
    $st = $pdo->query("SELECT * FROM tax_return ORDER BY period DESC, id DESC LIMIT {$limit}");
    return $st->fetchAll();
}

// 更新申报状态：0未申报 1已申报 2已缴款
function tax_return_set_status(PDO $pdo, int $id, int $status, string $declareNo = ''): void {
    $status = in_array($status, [0, 1, 2], true) ? $status : 0;
    $paidAt = ($status === 2) ? date('Y-m-d') : '';
    $st = $pdo->prepare("UPDATE tax_return SET status=?, declare_no=?, paid_at=?, updated_at=? WHERE id=?");
    $st->execute([$status, $declareNo, $paidAt, date('Y-m-d H:i:s'), $id]);
}

// 删除申报台账
function tax_return_delete(PDO $pdo, int $id): void {
    $st = $pdo->prepare("DELETE FROM tax_return WHERE id=?");
    $st->execute([$id]);
}

// 申报状态文本
function tax_status_text(int $s): string {
    if ($s === 1) { return '已申报'; }
    if ($s === 2) { return '已缴款'; }
    return '未申报';
}

// 申报状态样式类（配合 common.css 的 badge）
function tax_status_class(int $s): string {
    if ($s === 2) { return 'green'; }
    if ($s === 1) { return 'blue'; }
    return 'orange';
}
