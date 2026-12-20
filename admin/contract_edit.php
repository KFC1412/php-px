<?php
// 发起签约 - 选择学员与模板，填写课时金额期限，生成合同快照与签署链接
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();
contract_ensure_seed($pdo);

$students = $pdo->query("SELECT id, name, phone, remain_lesson, birthday, guardian_name, guardian_relation, guardian_phone FROM student WHERE status=1 ORDER BY name")->fetchAll();
$templates = $pdo->query("SELECT id, name, version, content FROM contract_template WHERE status=1 ORDER BY id DESC")->fetchAll();
$coaches = $pdo->query("SELECT id, name FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY name")->fetchAll();
$courts  = $pdo->query("SELECT id, name FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY id")->fetchAll();

// 从「已作废」的合同重新发起：预填学员，其余留给管理员重新填写
$fromId = v_get_int('from');
$fromStu = 0;
if ($fromId > 0) {
    $q = $pdo->prepare("SELECT student_id FROM contract WHERE id=?");
    $q->execute([$fromId]);
    $fromStu = (int)$q->fetchColumn();
}

// 模板正文以 JSON 给前端，切换模板时直接填进编辑框
$tplJson = [];
foreach ($templates as $t) {
    $tplJson[(int)$t['id']] = ['name' => $t['name'], 'content' => $t['content']];
}
$firstTpl = $templates[0] ?? null;
$today = date('Y-m-d');

require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>发起签约</h2>
    <?= msg_html('admin.contract_edit') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/contract.php') ?>">合同列表</a>
        <a href="<?= site_url('admin/contract_template.php') ?>">合同模板</a>
    </div>

    <?php if (!$templates): ?>
        <div class="msg err">当前没有启用中的合同模板，请先到「合同模板」新增一份。</div>
    <?php endif; ?>
    <?php if (!$students): ?>
        <div class="msg warn">还没有在读学员，请先到「学员管理」新增学员。</div>
    <?php endif; ?>

    <form method="post" action="<?= site_url('admin/contract_do.php') ?>" id="contractForm" data-draft="contract">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="create">

        <div class="form-row">
            <label>签约学员</label>
            <div class="ctrl">
                <select name="student_id" id="studentId" required>
                    <option value="0">请选择学员</option>
                    <?php foreach ($students as $s):
                        $minor = contract_is_minor($s);
                        $ageTx = function_exists('age_text') ? age_text($s['birthday'] ?? '') : '';
                    ?>
                        <option value="<?= (int)$s['id'] ?>"
                                data-minor="<?= $minor ? 1 : 0 ?>"
                                data-phone="<?= xclean($s['phone']) ?>"
                                data-age="<?= xclean($ageTx) ?>"
                                data-gname="<?= xclean((string)($s['guardian_name'] ?? '')) ?>"
                                data-grel="<?= xclean((string)($s['guardian_relation'] ?? '')) ?>"
                                data-gphone="<?= xclean((string)($s['guardian_phone'] ?? '')) ?>"
                                <?= $fromStu === (int)$s['id'] ? 'selected' : '' ?>>
                            <?= xclean($s['name']) ?>（<?= xclean($s['phone']) ?>，余 <?= (int)$s['remain_lesson'] ?> 课时<?= $ageTx !== '' ? '，' . xclean($ageTx) : '' ?><?= $minor && trim((string)($s['guardian_name'] ?? '')) !== '' ? '，监护人 ' . xclean((string)$s['guardian_name']) : '' ?>）
                        </option>
                    <?php endforeach; ?>
                </select>
                <div style="color:#888;font-size:12px;margin-top:4px">
                    未满 18 周岁的学员按未成年人合同处理，需填写监护人信息并由监护人代为签署；生日未填写的默认按未成年人处理。
                </div>
            </div>
        </div>

        <!-- 监护人信息：仅未成年人合同显示；成年学员自动隐藏 -->
        <div id="guardianBox" style="display:none;border:1px solid #e0e0e0;background:#fafafa;padding:10px 12px 2px;margin:0 0 12px">
            <div style="font-weight:bold;margin:0 0 8px;color:#1565c0">
                监护人（法定代理人）信息
                <span class="badge orange" style="font-weight:normal;margin-left:6px">未成年人合同</span>
                <span id="guardianFromStu" style="font-weight:normal;color:#666;font-size:12px;margin-left:8px"></span>
            </div>
            <div class="form-row">
                <label>监护人姓名</label>
                <div class="ctrl"><input type="text" name="guardian_name" id="guardianName" maxlength="20" placeholder="如：王建国"></div>
            </div>
            <div class="form-row">
                <label>与学员关系</label>
                <div class="ctrl">
                    <select name="guardian_relation" id="guardianRelation">
                        <?php foreach (contract_guardian_relations() as $gr): ?>
                            <option value="<?= xclean($gr) ?>"><?= xclean($gr) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <label>监护人电话</label>
                <div class="ctrl"><input type="tel" name="guardian_phone" id="guardianPhone" maxlength="11" placeholder="11位手机号"></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl" style="color:#888;font-size:12px;line-height:1.8">
                    监护人信息会写进合同正文与签署页，作为突发情况的第一联系人；<br>
                    如该学员已成年，取消下方勾选即可改为学员本人签署。
                    <label class="chk">
                        <input type="checkbox" name="is_minor" id="isMinor" value="1" checked style="width:auto;vertical-align:-2px">
                        <span style="color:red">本合同为未成年人合同，由监护人代为签署（取消勾选＝学员本人签署）</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="form-row">
            <label>合同模板</label>
            <div class="ctrl">
                <select name="template_id" id="templateId">
                    <?php foreach ($templates as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= xclean($t['name']) ?> · <?= xclean($t['version']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div style="color:#888;font-size:12px;margin-top:4px">
                    切换模板会覆盖下方正文（已手工修改的内容会丢失，请先确认）。
                </div>
            </div>
        </div>

        <div class="form-row">
            <label>合同标题</label>
            <div class="ctrl"><input type="text" name="title" id="title" value="羽毛球培训服务合同" maxlength="60" required></div>
        </div>

        <div class="form-row">
            <label>报名总课时</label>
            <div class="ctrl"><input type="number" name="total_lesson" id="totalLesson" min="1" max="1000" value="20" required></div>
        </div>

        <div class="form-row">
            <label>单课时长</label>
            <div class="ctrl"><input type="number" name="lesson_minutes" id="lessonMinutes" min="15" max="240" value="60" required> 分钟</div>
        </div>

        <div class="form-row">
            <label>课程单价</label>
            <div class="ctrl"><input type="number" name="unit_price" id="unitPrice" min="0" max="10000" step="0.01" value="0"> 元／课时</div>
        </div>

        <div class="form-row">
            <label>课程总费用</label>
            <div class="ctrl">
                <input type="number" name="amount" id="amount" min="0" max="100000" step="0.01" value="0" required> 元
                <div style="color:#888;font-size:12px;margin-top:4px" id="amountTip">大写：零元整</div>
            </div>
        </div>

        <div class="form-row">
            <label>培训期限</label>
            <div class="ctrl">
                <input type="date" name="start_date" id="startDate" value="<?= xclean($today) ?>" style="width:180px;display:inline-block">
                至
                <input type="date" name="end_date" id="endDate" value="<?= xclean(date('Y-m-d', strtotime('+3 months'))) ?>" style="width:180px;display:inline-block">
            </div>
        </div>

        <div class="form-row">
            <label>主教练</label>
            <div class="ctrl">
                <select name="coach_name" id="coachName">
                    <?php foreach ($coaches as $co): ?>
                        <option value="<?= xclean($co['name']) ?>"><?= xclean($co['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-row">
            <label>培训场地</label>
            <div class="ctrl">
                <select name="court_name" id="courtName">
                    <?php foreach ($courts as $ct): ?>
                        <option value="<?= xclean($ct['name']) ?>"><?= xclean($ct['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-row">
            <label>签署截止</label>
            <div class="ctrl">
                <input type="date" name="expire_at" id="expireAt" value="<?= xclean(date('Y-m-d', strtotime('+14 days'))) ?>" style="width:180px">
                <div style="color:#888;font-size:12px;margin-top:4px">当天 23:59 前有效；留空表示不限时间。</div>
            </div>
        </div>

        <div class="form-row">
            <label>备注</label>
            <div class="ctrl"><input type="text" name="remark" maxlength="200" placeholder="内部备注，不会出现在合同正文中"></div>
        </div>

        <div class="form-row">
            <label>合同正文</label>
            <div class="ctrl">
                <textarea name="content" id="content" style="min-height:320px" required><?= xclean($firstTpl['content'] ?? '') ?></textarea>
                <div style="color:#888;font-size:12px;margin-top:6px;line-height:1.8">
                    可用变量（提交时自动替换）：{{contract_no}} 合同编号、{{party_a}} 机构名称、{{party_a_addr}} 地址、
                    {{party_a_phone}} 电话、{{student_name}} 学员姓名、{{student_phone}} 学员电话、
                    {{student_age}} 学员年龄、{{total_lesson}} 总课时、{{unit_price}} 单价、{{lesson_minutes}} 单课时长、
                    {{amount}} 总费用、{{amount_cn}} 大写金额、{{start_date}}／{{end_date}} 培训期限、
                    {{coach_name}} 主教练、{{court_name}} 场地、{{sign_date}} 发起日期；
                    未成年人合同另有 {{guardian_name}} 监护人姓名、{{guardian_relation}} 关系、{{guardian_phone}} 电话、
                    {{guardian_block}} 乙方身份块整段、{{guardian_clause}} 未成年人特别约定整条（成年合同时这两项为空）。
                </div>
            </div>
        </div>

        <div class="btnbar">
            <button type="submit" <?= (!$templates || !$students) ? 'disabled' : '' ?>>生成合同并获取签署链接</button>
            <button type="button" class="gray" id="previewBtn">预览正文</button>
            <a class="btn gray" href="<?= site_url('admin/contract.php') ?>">返回列表</a>
        </div>
    </form>
</div>

<!-- 预览弹窗 -->
<div class="modal-mask" id="previewModal" onclick="if(event.target===this)closePreview()">
    <div class="modal-box" style="max-width:820px">
        <span class="close" onclick="closePreview()">×</span>
        <h3>合同正文预览</h3>
        <div id="previewBody" style="white-space:pre-wrap;line-height:1.9;max-height:65vh;overflow:auto;border:1px solid #eee;padding:12px"></div>
        <div class="btnbar" style="margin-top:10px"><button class="gray" onclick="closePreview()">关闭</button></div>
    </div>
</div>

<script>
var TPL = <?= json_encode($tplJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function el(id) { return document.getElementById(id); }

// 金额 = 课时 × 单价，双向联动：改单价/课时自动算总价；改总价反算单价
function syncAmountFromUnit() {
    var lesson = parseFloat(el('totalLesson').value || '0');
    var price  = parseFloat(el('unitPrice').value || '0');
    el('amount').value = (lesson * price).toFixed(2);
    updateCn();
}
function syncUnitFromAmount() {
    var lesson = parseFloat(el('totalLesson').value || '0');
    var amount = parseFloat(el('amount').value || '0');
    el('unitPrice').value = lesson > 0 ? (amount / lesson).toFixed(2) : '0.00';
    updateCn();
}

// 前端只做粗算的大写展示；正式大写以服务端 contract_rmb_cn() 为准
function rmbCn(num) {
    var digits = ['零','壹','贰','叁','肆','伍','陆','柒','捌','玖'];
    var units  = ['','拾','佰','仟'];
    var big    = ['','万','亿'];
    num = Math.round((num || 0) * 100) / 100;
    if (num <= 0) return '零元整';
    var intPart = Math.floor(num);
    var dec = Math.round((num - intPart) * 100);
    var res = '';
    if (intPart === 0) { res = '零'; }
    else {
        var groups = [];
        var n = intPart;
        while (n > 0) { groups.push(n % 10000); n = Math.floor(n / 10000); }
        var needZero = false;
        for (var gi = groups.length - 1; gi >= 0; gi--) {
            var g = groups[gi];
            if (g === 0) { needZero = true; continue; }
            if (res !== '' && (needZero || g < 1000)) res += '零';
            var str = String(g);
            while (str.length < 4) str = '0' + str;
            var gs = '', innerZero = false;
            for (var k = 0; k < 4; k++) {
                var d = parseInt(str.charAt(k), 10);
                var pos = 3 - k;
                if (d === 0) { if (gs !== '') innerZero = true; }
                else {
                    if (innerZero) { gs += '零'; innerZero = false; }
                    gs += digits[d] + units[pos];
                }
            }
            res += gs + (big[gi] || '');
            needZero = false;
        }
    }
    if (dec === 0) return res + '元整';
    var jiao = Math.floor(dec / 10), fen = dec % 10, out = res + '元';
    if (jiao > 0) out += digits[jiao] + '角';
    else if (fen > 0) out += '零';
    if (fen > 0) out += digits[fen] + '分';
    return out;
}
function updateCn() {
    var v = parseFloat(el('amount').value || '0');
    el('amountTip').textContent = '大写：' + rmbCn(v);
}

el('totalLesson').addEventListener('input', syncAmountFromUnit);
el('unitPrice').addEventListener('input', syncAmountFromUnit);
el('amount').addEventListener('input', function () { syncUnitFromAmount(); });

// ---------- 未成年人判定：按所选学员的生日自动决定是否显示监护人信息 ----------
// 与服务端 contract_is_minor() 同口径：生日为空/非法 → 按未成年处理（保守兜底）
function syncGuardian() {
    var sel = el('studentId');
    var opt = sel.options[sel.selectedIndex];
    var box = el('guardianBox');
    var minor = !!opt && opt.getAttribute('data-minor') === '1';
    var hasStu = sel.value !== '0';
    box.style.display = (minor && hasStu) ? 'block' : 'none';
    el('isMinor').checked = minor;
    var tip = el('guardianFromStu');
    if (minor && opt) {
        // 优先用学员档案里登记的监护人（学员管理 → 编辑资料 → 监护人），
        // 现场已手填的内容不覆盖，只在空白时带出；带出后仍可就这一份合同单独改。
        var gName = opt.getAttribute('data-gname') || '';
        var gRel = opt.getAttribute('data-grel') || '';
        var gTel = opt.getAttribute('data-gphone') || '';
        var nameEl = el('guardianName'), relEl = el('guardianRelation'), telEl = el('guardianPhone');
        if (nameEl.value.trim() === '' && gName !== '') nameEl.value = gName;
        if (gRel !== '' && relEl.value !== gRel && nameEl.value.trim() === gName) relEl.value = gRel;
        if (telEl.value.trim() === '') telEl.value = gTel !== '' ? gTel : (opt.getAttribute('data-phone') || '');
        if (tip) {
            tip.textContent = gName !== ''
                ? '已从学员档案带出（' + gName + '），可在此修改；修改只影响本合同。'
                : '学员档案里还没有监护人信息，请在此填写并到「学员管理」补充备案。';
        }
    } else if (tip) {
        tip.textContent = '';
    }
    el('guardianName').required = minor;
    el('guardianPhone').required = minor;
}
el('studentId').addEventListener('change', syncGuardian);
// 管理员手动取消勾选（已成年学员）：保留已填内容但要撤掉必填，避免挡住提交
el('isMinor').addEventListener('change', function () {
    var on = this.checked;
    el('guardianName').required = on;
    el('guardianPhone').required = on;
});

// 切换模板：覆盖正文（模板内容来自服务端 JSON）
el('templateId').addEventListener('change', function () {
    var t = TPL[this.value];
    if (!t) return;
    if (el('content').value.trim() !== '' && !confirm('切换模板会覆盖当前正文，确定继续？')) return;
    el('content').value = t.content;
});

// 预览：按当前填写的变量做一次前端替换（最终以服务端渲染结果为准）
function currentVars() {
    var stuSel = el('studentId');
    var stuName = stuSel.options[stuSel.selectedIndex] ? stuSel.options[stuSel.selectedIndex].text.split('（')[0] : '';
    var stuPhone = stuSel.options[stuSel.selectedIndex] ? (stuSel.options[stuSel.selectedIndex].getAttribute('data-phone') || '') : '';
    var minor = el('isMinor').checked && el('studentId').value !== '0';
    var gName = el('guardianName').value.trim();
    var gRel  = el('guardianRelation').value;
    var gTel  = el('guardianPhone').value.trim();
    var gDesc = gName !== '' ? gName + (gRel !== '' ? '（' + gRel + '）' : '') : '＿＿＿＿＿＿';

    // 与 PHP contract_vars() 同口径拼出「监护人身份块」与「未成年人特别约定」
    var gBlock = '';
    var gClause = '';
    if (minor) {
        gBlock = '\n法定代理人（监护人）：' + gDesc + '\n监护人联系电话：' + (gTel !== '' ? gTel : '＿＿＿＿＿＿＿＿＿＿＿');
        gClause = '第十二条　未成年人特别约定\n'
            + '（一）乙方学员签署本合同时未满十八周岁，本合同由监护人' + gDesc + '作为法定代理人代为阅读、理解并签署，签署行为视为学员与其法定代理人的共同意思表示。\n'
            + '（二）监护人确认已充分了解培训内容、收费标准、退费规则及羽毛球运动风险，并已如实告知学员健康状况与既往病史。\n'
            + '（三）学员在培训期间发生身体不适或者意外伤害的，甲方应当按本合同第七条立即处置并第一时间通知监护人（' + gTel + '）。\n'
            + '（四）学员成年后本合同继续有效，后续变更、续费、退费等事宜由学员本人与甲方协商办理。';
    }
    return {
        contract_no: 'HT' + '（提交后生成）',
        party_a: <?= json_encode(site_config('site_name') ?: '羽毛球培训中心', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_addr: <?= json_encode(site_config('contact_address') ?: '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_phone: <?= json_encode(site_config('contact_phone') ?: '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        // 资质与监管账户：预览也要跟服务端同源，否则预览里全是「未公示」
        party_a_license: <?= json_encode(legal_val('license'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_credit: <?= json_encode(legal_val('credit_code'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_rep: <?= json_encode(legal_val('rep'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_account: <?= json_encode(legal_val('account'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_bank: <?= json_encode(legal_val('bank'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_insurance: <?= json_encode(legal_val('insurance', '未投保'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        party_a_supervisor: <?= json_encode(legal_val('supervisor', '属地体育行政部门'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        student_name: stuName,
        student_phone: stuPhone,
        guardian_name: gName,
        guardian_relation: gRel,
        guardian_phone: gTel,
        guardian_block: gBlock,
        guardian_clause: gClause,
        total_lesson: el('totalLesson').value,
        lesson_minutes: el('lessonMinutes').value,
        unit_price: parseFloat(el('unitPrice').value || '0').toFixed(2),
        amount: parseFloat(el('amount').value || '0').toFixed(2),
        amount_cn: rmbCn(parseFloat(el('amount').value || '0')),
        start_date: el('startDate').value,
        end_date: el('endDate').value,
        coach_name: el('coachName').value,
        court_name: el('courtName').value,
        sign_date: new Date().toLocaleDateString('zh-CN')
    };
}
el('previewBtn').addEventListener('click', function () {
    var vars = currentVars();
    var text = el('content').value.replace(/\{\{\s*([a-z0-9_]+)\s*\}\}/gi, function (m, k) {
        return vars[k.toLowerCase()] !== undefined ? vars[k.toLowerCase()] : '';
    });
    el('previewBody').textContent = text;
    el('previewModal').classList.add('show');
});
function closePreview() { el('previewModal').classList.remove('show'); }

// 初始化：先按单价算一次总价，再刷新大写，最后按所选学员判定是否未成年
syncGuardian();
syncAmountFromUnit();
</script>
<?php require __DIR__ . '/footer.php'; ?>