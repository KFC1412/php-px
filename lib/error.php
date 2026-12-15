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

// ---------------------------------------------------------------------------
//  站点注册表
// ---------------------------------------------------------------------------
function msg_sites(): array {
    static $s = null;
    if ($s !== null) return $s;

    // 排课页两个渲染点共用同一份文案（表单页与列表页只是「哪些码算成功」不同）
    $schedMap = [
        'ok'         => '排课保存成功',
        'partok'     => '排课部分创建成功，部分因冲突/维护时段被跳过，详情见操作日志',
        'err'        => '排课保存失败，请检查输入或时段是否冲突',
        'conflict'   => '场地或教练时间冲突，已取消',
        'maintain'   => '所选时段处于场地维护时段，禁止排课',
        'cancelok'   => '已取消排课',
        'editok'     => '已修改排课',
        'csrf'       => 'CSRF校验失败',
        'low'        => '该学员剩余课时不足，无法标记已上完，请先缴费或调整课时',
        'unfinishok' => '已撤销「已上完」并返还 1 课时',
        'staterr'    => '仅「待上课」状态的排课可以修改',
    ];

    $s = [

        // ---------------- 后台 ----------------
        'admin.alert' => [
            'default' => 'ok',
            'err'     => ['none', 'err'],
            'map'     => [
                'sent' => '通知已发送',
                'dup'  => '部分学员近期已收到同类提醒，已自动跳过（同一提醒 7 天内不重复发送）',
                'none' => '请先勾选学员',
                'err'  => '操作失败',
            ],
        ],
        'admin.coach.form' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'       => '保存成功',
                'err'      => '保存失败，请检查输入',
                'badname'  => '姓名需 2-20 个字',
                'badskill' => '擅长项目需 2-100 个字',
                'badintro' => '简介需 5-500 个字（不能少于 5 个字）',
                'badphone' => '手机号不能超过 20 个字符',
                'badrate'  => '课时费需在 0-99999 元之间',
                'badstatus'=> '状态值无效',
                'badprofile'=> '档案信息有误：出生日期需为有效日期且不晚于今天，级别不能超过 20 个字',
                'imgerr'   => '图片上传失败：请确认是 jpg/png/webp/gif 格式的正常图片',
                'imgbig'   => '图片没有被上传：原图超过服务器接收上限（2MB）。页面会自动先把图片压到 20KB 以内再传，若仍失败请换一张更小的图片',
                'csrf'     => 'CSRF校验失败',
                'pwderr'   => '登录密码长度需6-20位',
                'phoneerr' => '手机号格式不正确',
                'dup'      => '该手机号已被其他教练占用',
                'emailbad' => '邮箱格式不正确（留空表示不接收邮件通知）',
            ],
        ],
        'admin.coach_settle' => [
            'default' => 'ok',
            'err'     => ['err', 'nocoach', 'locked', 'norate'],
            'map'     => [
                'ok'      => '操作成功',
                'genok'   => '结算单已生成（金额按生成时的单价快照）',
                'payok'   => '已标记为已发放',
                'unpayok' => '已撤销发放，可重新生成',
                'rateok'  => '课时费单价已保存',
                'err'     => '操作失败，请检查输入',
                'nocoach' => '该教练不存在',
                'locked'  => '该月结算单已发放，请先撤销发放再重新生成',
                'norate'  => '该教练尚未设置课时费单价，请先填写单价',
            ],
        ],
        'admin.course' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'    => '保存成功',
                'err'   => '保存失败',
                'delok' => '已删除',
            ],
        ],
        'admin.court' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'    => '保存成功',
                'err'   => '保存失败',
                'delok' => '已删除',
            ],
        ],
        'admin.finance' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'  => '保存成功',
                'err' => '保存失败',
                'low' => '课时不足，无法退费',
                'over' => '退费金额超过该合同已收净额，请核对后再提交',
                'overlesson' => '退费课时超过该合同剩余可退课时（已发课时－已消耗课时），请核对后再提交',
            ],
        ],
        'admin.leave' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'pass'   => '已通过',
                'reject' => '已驳回',
                'err'    => '操作失败',
            ],
        ],
        'admin.refund' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'applied'    => '退费申请已提交，等待审批',
                'approved'   => '审批通过，已生成退费记录并扣减课时',
                'rejected'   => '已驳回该退费申请',
                'handled'    => '该申请已处理过，不会重复退款',
                'lowlesson'  => '学员剩余课时不足，无法退这么多课时',
                'overlesson' => '超过该合同剩余可退课时，请核对课时数',
                'over'       => '退费金额超过该合同已收净额，请核对金额',
                'badcontract'=> '所选合同不属于该学员，或尚未签署',
                'err'        => '操作失败，请检查学员、金额、课时与原因',
            ],
        ],
        'admin.login' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'err'  => '账号或密码错误',
                'lock' => '登录失败次数过多，请稍后再试',
                'ok'   => '已安全退出',
            ],
        ],
        'admin.message_admin' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'      => '保存成功',
                'err'     => '保存失败',
                'replyok' => '回复成功',
            ],
        ],
        'admin.schedule.form' => [
            'default' => 'err',
            'ok'      => ['ok', 'editok', 'cancelok', 'unfinishok'],
            'map'     => $schedMap,
        ],
        'admin.schedule.list' => [
            'default' => 'err',
            'ok'      => ['ok', 'editok', 'cancelok', 'partok'],
            'map'     => $schedMap,   // 与表单页同一份文案，只差成功码清单
        ],
        'admin.schedule_template' => [
            'default' => 'err',
            'ok'      => ['saved', 'delok', 'togok', 'genok'],
            'warn'    => ['genpart', 'gennone'],
            'map'     => [
                'saved'   => '模板已保存',
                'delok'   => '模板已删除',
                'togok'   => '模板状态已切换',
                'genok'   => '生成完成，已创建排课记录',
                'genpart' => '生成完成，部分日期因冲突或已存在被跳过，明细见下',
                'gennone' => '本月没有需要生成的新排课（均已存在或全部被跳过）',
                'err'     => '操作失败，请检查输入是否完整（名称/星期/时间/教练/学员/场地/课程均为必填）',
                'csrf'    => 'CSRF校验失败',
            ],
        ],
        'admin.site_config' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'  => '保存成功',
                'err' => '保存失败：字段校验未通过',
            ],
        ],
        'admin.student.view' => [
            'default' => 'ok',
            'err'     => ['err', 'low'],
            'map'     => [
                'ok'       => '操作成功',
                'err'      => '操作失败，请检查输入',
                'low'      => '课时不足，无法扣减',
                'adjustok' => '课时已调整，剩余课时已自动同步',
            ],
        ],
        'admin.student.edit' => [
            'default' => 'ok',
            'err'     => ['err', 'guardian'],
            'map'     => [
                'ok'       => '保存成功',
                'err'      => '保存失败：手机号已被占用或字段校验未通过',
                'guardian' => '监护人信息不完整：姓名 2~20 字、关系需在下拉项内、电话为 11 位手机号（三项要么都填、要么都不填）',
                'minor'    => '该学员未满 18 周岁（或生日未填），不能归档监护人信息；请先核对出生日期',
                'emailbad' => '邮箱格式不正确（留空表示不接收邮件通知）',
            ],
        ],
        'admin.student.add' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'       => '开通成功',
                'err'      => '开通失败，请检查输入',
                'dup'      => '手机号已被注册',
                'guardian' => '监护人信息不完整：姓名 2~20 字、关系需在下拉项内、电话为 11 位手机号（三项要么都填、要么都不填）',
                'emailbad' => '邮箱格式不正确（留空表示不接收邮件通知）',
                'csrf'     => 'CSRF校验失败',
            ],
        ],
        'admin.student.list' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'      => '操作成功',
                'err'     => '操作失败',
                'resetok' => '密码已重置为123456',
            ],
        ],
        'admin.contract' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'        => '操作成功',
                'confirmok' => '合同已确认生效，可打印存档',
                'voidok'    => '合同已作废（记录保留，可随时查阅）',
                'err'       => '操作失败，请检查输入或联系管理员',
            ],
        ],
        'admin.contract_edit' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'        => '合同已生成，请把签署链接发送给家长',
                'err'       => '生成失败：请检查学员、课时、金额、日期等输入',
                'nostudent' => '请选择签约学员',
                'notpl'     => '请选择合同模板（或先在模板管理中新增一份）',
                'nobody'    => '合同正文不能为空',
                'minor'     => '未成年人合同需填写监护人姓名、与学员关系及 11 位手机号；如学员已成年，请取消「未成年人合同」勾选',
                'price'     => '合同总额与「单价 × 课时」不一致，请核对（需优惠请改单价，不要单独改总额）',
            ],
        ],
        'admin.trial_admin' => [
            'default' => 'ok',
            'err'     => ['err'],
            'map'     => [
                'ok'  => '已更新',
                'err' => '操作失败',
            ],
        ],
        'admin.web_config' => [
            'default' => 'ok',
            'err'     => ['err', 'imgerr', 'fileerr', 'toolarge', 'renameerr'],
            'map'     => [
                'ok'        => '保存成功',
                'err'       => '保存失败',
                'delok'     => '已删除',
                'imgerr'    => '轮播图片保存失败（格式不支持或原图过大），内容未保存',
                'fileerr'   => '附件保存失败（类型不支持或超过大小限制），本次内容未保存',
                'delfileok' => '附件已删除',
                'toolarge'  => '提交内容过大，附件未上传成功（超过服务器限制）。请减少附件数量或单个大小后重试',
                'renameok'  => '附件已重命名',
                'renameerr' => '重命名失败：名称不能为空且不超过 200 字',
                'moveok'    => '顺序已调整',
            ],
        ],

        // ---------------- 教练端 ----------------
        'coach.attendance' => [
            'default' => 'err',
            'ok'      => ['markok', 'allok', 'clearok', 'modeok', 'directok'],
            'map'     => [
                'markok'  => '考勤已记录',
                'allok'   => '已全部记为出勤（已请假学员自动跳过）',
                'clearok' => '已撤销该学员的考勤记录',
                'modeok'  => '签到方式已更新',
                'directok' => '「一键签到」设置已更新',
                'noperm'  => '无权操作：您不是这节课的授课教练',
                'staterr' => '该排课已取消，不能点名',
                'err'     => '操作失败，请重试',
            ],
        ],
        'coach.leave' => [
            'default' => 'err',
            'ok'      => ['pass', 'reject'],
            'map'     => [
                // ⚠️ 唯一带请求上下文的文案：审核后回跳若带 solo=1，
                //    说明该请假是单人排课、已被同步取消，须在提示里补一句。
                'pass'    => function () {
                    return '已通过该请假申请：该学员本次课不消耗课时'
                         . (isset($_GET['solo']) ? '，单人排课已同步取消。' : '。');
                },
                'reject'  => '已驳回该请假申请。',
                'noperm'  => '无权操作：这条请假不属于您的排课。',
                'handled' => '该申请已被处理过，请查看最新状态。',
                'err'     => '操作失败，请重试。',
            ],
        ],
        'coach.my_schedule' => [
            'default' => 'err',
            'ok'      => ['startok', 'endok'],
            'map'     => [
                'startok' => '已开始上课',
                'endok'   => '课程已结束，已扣减学员 1 课时',
                'low'     => '该学员剩余课时不足，无法结束上课，请联系管理员缴费或调整课时',
                'staterr' => '排课状态已变化，请刷新后重试',
                'err'     => '操作失败，排课不存在或无权限',
            ],
        ],
        'coach.login' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'err'   => '手机号或密码错误',
                'lock'  => '登录失败次数过多，请稍后再试',
                'ok'    => '已安全退出',
                'need'  => '请先登录',
                'nopwd' => '管理员尚未为您开通登录密码',
                'stop'  => '账号已停用，禁止登录',
            ],
        ],

        // ---------------- 学员端 ----------------
        // 合同签订（2026-12-10 新增）：列表页 own 的提示，签署动作在公开签署页完成。
        'student.contract' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'  => '操作成功',
                'err' => '操作失败，请稍后再试',
            ],
        ],
        'student.my_schedule' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'       => '请假申请已提交，请等待管理员审核通过。',
                'nopermit' => '无法提交请假：只能对本人「待上课」的课程请假。',
                'dup'      => '该课程已有一条待审核的请假申请，请勿重复提交。',
                'expired'  => '无法提交请假：该课程已开始或已结束。',
                'err'      => '提交失败：请假原因需填写 5～200 个字。',
            ],
        ],
        'student.profile' => [
            'default' => 'err',
            'ok'      => ['ok', 'infook'],
            'map'     => [
                'ok'     => '密码修改成功',
                'err'    => '原密码错误或新密码不合规',
                'csrf'   => 'CSRF校验失败',
                // 2026-10-03 新增「基本资料」自助表单（性别/出生日期/级别）后的两个码。
                // ⚠️ 与密码的两个码分开：同页两个表单，用 msg_html_only() 各自只渲染自己那几个，
                //    否则提交密码成功时资料卡片也会弹一条「密码修改成功」。
                'infook'  => '资料已保存',
                'infoerr' => '资料保存失败：性别、出生日期或级别不符合要求',
                'infoemail' => '邮箱格式不正确（留空表示不接收邮件通知）',
            ],
        ],
        // 教练个人资料页（coach/profile.php）。
        // ⚠️ 这是 2026-10-03 新增的页面，改造前没有"教练自助改资料"这回事，
        //    所以没有旧文案可对照 —— 属于"新站点"，在 _msg_equiv.php 的 $NEW_SITES 里登记，
        //    由本套件（profile_e2e）的行为用例守着。
        'coach.profile' => [
            'default' => 'err',
            'ok'      => ['ok', 'infook'],
            'map'     => [
                'ok'      => '密码修改成功',
                'err'     => '原密码错误或新密码不合规',
                'infook'  => '资料已保存',
                'infoerr' => '资料保存失败：性别、出生日期或级别不符合要求',
                'infoemail' => '邮箱格式不正确（留空表示不接收邮件通知）',
            ],
        ],
        // 学员自助签到落地页（sign_in.php）。改造前该页没有 $msgMap、提示是运行时拼串，
        // 这组码是 2026-10-02 引入「签到码」后为 PRG 回跳新加的，故在 _msg_equiv.php 里
        // 登记为「新站点」（无旧基准可比），改由 att_e2e 的行为用例守着。
        'student.sign_in' => [
            'default' => 'err',
            'ok'      => ['ok', 'dup'],
            'map'     => [
                'ok'        => '签到成功',
                'dup'       => '您已签到，无需重复签到',
                'errmode'   => '本节课的签到方式与您使用的不一致，请按教练提示的方式签到',
                'errroster' => '您不在这节课的名单中，无法签到',
                'errgone'   => '排课不存在或已被删除',
                'errleave'  => '您已获准请假，本次课无需签到',
                'winearly'  => '还未到签到时间，请稍后再试',
                'winlate'   => '签到已结束，请联系教练补录',
                'wincancel' => '该排课已被取消，无需签到',
                'winbad'    => '排课时间异常，无法签到',
                'errcode'   => '签到码不正确，请核对教练出示的签到码后重试',
                'errlock'   => '签到码错误次数过多，请稍后再试',
                'errdirect' => '本节课未开放「一键签到」，请扫教练出示的二维码或输入签到码',
                'err'       => '签到失败，请重试或联系教练',
            ],
        ],
        'student.login' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'err'  => '手机号或密码错误',
                'lock' => '登录失败次数过多，请稍后再试',
                'ok'   => '已安全退出',
                'need' => '请先登录后访问',
            ],
        ],

        // 家长端登录（parent_login.php）：监护人手机 + 学员手机
        'parent.login' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'err'  => '监护人手机号与学员手机号不匹配',
                'none' => '该学员还没有登记监护人信息，请联系机构前台补录',
                'stop' => '该学员账号已停用，家长端暂不可用',
                'lock' => '登录失败次数过多，请稍后再试',
                'ok'   => '已安全退出',
                'need' => '请先登录家长端',
            ],
        ],

        // ---------------- 前台 ----------------
        // 公开签署页（contract_sign.php）：家长凭令牌打开，无需登录。
        'public.contract' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'       => '签署成功，合同已提交待机构盖章确认',
                'err'      => '签署失败，请稍后重试',
                'noname'   => '请填写签署人姓名（2～20个字）',
                'noagree'  => '请先勾选「我已阅读并同意本合同全部条款」',
                'noguardian' => '未成年人合同需填写与学员的关系及 11 位监护人手机号',
                'signed'   => '该合同已经签署，无需重复提交',
                'void'     => '该合同已作废，无法签署，请联系机构',
                'expired'  => '签署链接已过期，请联系机构重新发起',
                'notfound' => '签署链接无效或合同不存在',
            ],
        ],
        'public.trial_book' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'   => '预约成功，我们将尽快联系您安排体验课',
                'err'  => '提交失败，请检查输入',
                'csrf' => 'CSRF校验失败',
                'agree' => '请先阅读并勾选同意《用户服务协议》和《个人信息保护政策》',
            ],
        ],
        'public.message' => [
            'default' => 'err',
            'ok'      => ['ok'],
            'map'     => [
                'ok'   => '留言成功，我们会尽快联系您',
                'err'  => '提交失败，请检查输入',
                'csrf' => 'CSRF校验失败',
                'agree' => '请先阅读并勾选同意《用户服务协议》和《个人信息保护政策》',
            ],
        ],
    ];

    return $s;
}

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
    return '<div class="msg ' . $cls . '">' . xclean($text) . '</div>';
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
