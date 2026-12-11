<?php
// 后台 - 邮件通知（独立页面）
// 把原先塞在「数据库管理 → 安全设置」里的三块内容拆出来，各占一个页签：
//   ① 发信通道：API 优先 + 本地 SMTP 容灾 的配置与测试
//   ② 业务通知：给学员/教练发通知邮件的总开关与事件清单
//   ③ 发信日志：logs/mail.log 的查询、筛选、清空
// 配置与发信实现仍在 lib/mail.php（全站唯一入口），本页只负责界面与保存。
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';

// 二次验证：仅在管理员启用了动态口令时要求（与「数据库管理」保持一致；未启用时不打扰）
if (function_exists('dbm_totp_on') && dbm_totp_on()) {
    dbm_guard_require(false, site_url('admin/mail.php'));
}

$tab  = (string)($_GET['tab'] ?? 'channel');
if (!in_array($tab, ['channel', 'notify', 'logs'], true)) $tab = 'channel';
$msg  = trim((string)($_GET['msg'] ?? ''));
$typ  = (string)($_GET['t'] ?? 'ok');

$mcfg = mail_config();
$mlog = mail_log_stat();
$pageTitle = '邮件通知';

// 通道状态摘要：一眼看出「现在这封信会怎么发出去」
$apiReady  = !empty($mcfg['api_on']) && trim((string)$mcfg['api_key']) !== '';
$smtpReady = trim((string)$mcfg['host']) !== '';
if (!empty($mcfg['enabled']) && $apiReady)      $chanText = '① SMTP Hub 接口' . ($smtpReady ? '（失败自动回退本地 SMTP）' : '（无备用通道）');
elseif (!empty($mcfg['enabled']) && $smtpReady)  $chanText = '② 本地 SMTP（接口未启用）';
else                                             $chanText = '未启用，任何邮件都不会发出';
?>
<?php require __DIR__ . '/header.php'; ?>
<div class="wrap">
<?php if ($msg !== ''): ?>
    <div class="msg <?= $typ === 'err' ? 'err' : ($typ === 'warn' ? 'warn' : 'ok') ?>"><?= xclean($msg) ?></div>
<?php endif; ?>

<div class="card">
    <h2>邮件通知</h2>
    <div class="msg info">
        全站发信只有一条链路（<code>lib/mail.php</code>）：<strong>SMTP Hub 接口优先，失败自动回退本地 SMTP</strong>。
        两类邮件共用这条链路但彼此独立：<strong>① 安全告警</strong>（发给管理员）、<strong>② 业务通知</strong>（发给学员 / 教练）。
    </div>
    <table class="grid">
        <tr><th style="width:120px">当前通道</th><td><?= xclean($chanText) ?></td></tr>
        <tr><th>发件人</th><td><?= xclean((string)($mcfg['from'] !== '' ? $mcfg['from'] : ($mcfg['user'] ?? ''))) ?: '<span style="color:#c0392b">未填写</span>' ?>
            <?= (string)$mcfg['from_name'] !== '' ? '（' . xclean((string)$mcfg['from_name']) . '）' : '' ?></td></tr>
        <tr><th>业务通知</th><td><?= mail_notify_on() ? '<span style="color:#178a3b">已开启</span>' : '<span style="color:#999">已关闭</span>' ?>
            ，配置在「业务通知」页签</td></tr>
        <tr><th>发信日志</th><td><?= (int)$mlog['lines'] ?> 条，<?= $mlog['size'] > 0 ? number_format($mlog['size'] / 1024, 1) . ' KB' : '空文件' ?>
            <?= $mlog['last'] !== '' ? '，最后一条 ' . xclean($mlog['last']) : '' ?>
            <span style="color:#999;font-size:12px">（logs/mail.log，整目录禁止 Web 访问）</span></td></tr>
    </table>

    <p style="margin-top:12px">
        <a class="btn small <?= $tab === 'channel' ? '' : 'gray' ?>" href="<?= site_url('admin/mail.php?tab=channel') ?>">发信通道</a>
        <a class="btn small <?= $tab === 'notify'  ? '' : 'gray' ?>" href="<?= site_url('admin/mail.php?tab=notify') ?>">业务通知</a>
        <a class="btn small <?= $tab === 'logs'    ? '' : 'gray' ?>" href="<?= site_url('admin/mail.php?tab=logs') ?>">发信日志</a>
    </p>
</div>

<?php if ($tab === 'channel'): ?>
<div class="card">
    <h3>① 主通道：SMTP Hub 接口</h3>
    <div class="msg info">
        接口地址默认 <code><?= MAIL_API_DEFAULT_URL ?></code>，请求头带 <code>X-API-Key</code>。
        接口不通（网络错误 / 非 200 / 返回 <code>ok:false</code> / 返回不是 JSON）时自动回退下方本地 SMTP。
    </div>
    <form method="post" action="<?= site_url('admin/mail_do.php') ?>" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save">
        <div class="form-row">
            <label>启用邮件</label>
            <div class="ctrl"><label class="dbm-ck2"><input type="checkbox" name="enabled" value="1" <?= !empty($mcfg['enabled']) ? 'checked' : '' ?>> 允许系统发信（告警与业务通知都依赖它）</label></div>
        </div>
        <div class="form-row">
            <label>发件人</label>
            <div class="ctrl">
                <input type="text" name="from" value="<?= xclean((string)$mcfg['from']) ?>" style="width:320px" placeholder="发件邮箱，如 notice@yourdomain.com">
                <input type="text" name="from_name" value="<?= xclean((string)$mcfg['from_name']) ?>" style="width:180px;margin-left:8px" placeholder="显示名（留空用站点名）">
            </div>
        </div>
        <div class="form-row">
            <label>系统收件人</label>
            <div class="ctrl">
                <input type="text" name="to" value="<?= xclean((string)$mcfg['to']) ?>" placeholder="留空则发给上面的发件邮箱">
                <div class="hint">只用于<strong>安全告警</strong>与「发送测试邮件」；学员/教练的业务通知各发各的档案邮箱，不看这里。</div>
            </div>
        </div>
        <div class="form-row">
            <label>启用 API</label>
            <div class="ctrl">
                <label class="dbm-ck2"><input type="checkbox" name="api_on" value="1" <?= !empty($mcfg['api_on']) ? 'checked' : '' ?>> 优先调用 SMTP Hub 发信</label>
                <?php if (!empty($mcfg['api_on']) && (string)$mcfg['api_key'] === ''): ?>
                    <br><span class="dbm-warn">已启用但未填写 API 密钥，当前不会调用接口（只走本地 SMTP）。</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="form-row">
            <label>接口地址</label>
            <div class="ctrl"><input type="text" name="api_url" value="<?= xclean((string)$mcfg['api_url']) ?>" placeholder="<?= MAIL_API_DEFAULT_URL ?>"></div>
        </div>
        <div class="form-row">
            <label>API 密钥</label>
            <div class="ctrl">
                <input type="password" name="api_key" maxlength="128" autocomplete="new-password"
                       placeholder="<?= (string)$mcfg['api_key'] !== '' ? '（已保存，留空表示不修改）' : 'sk_xxxxxxxx（在 SMTP Hub 控制台申请）' ?>">
            </div>
        </div>
        <div class="form-row">
            <label>超时 / 证书</label>
            <div class="ctrl">
                <input type="text" name="api_timeout" value="<?= (int)$mcfg['api_timeout'] ?>" style="width:70px"> 秒
                <label class="dbm-ck2" style="margin-left:12px"><input type="checkbox" name="api_verify" value="1" <?= !empty($mcfg['api_verify']) ? 'checked' : '' ?>> 校验 HTTPS 证书</label>
                <span class="dbm-note">自签证书或内网 IP 访问时可取消勾选</span>
            </div>
        </div>

        <h3 class="mt16">② 备用通道：本地 SMTP（容灾）</h3>
        <div class="form-row">
            <label>SMTP 服务器</label>
            <div class="ctrl"><input type="text" name="host" value="<?= xclean((string)$mcfg['host']) ?>" placeholder="smtp.qq.com / smtp.163.com / smtp.exmail.qq.com"></div>
        </div>
        <div class="form-row">
            <label>端口 / 加密</label>
            <div class="ctrl">
                <input type="text" name="port" value="<?= (int)$mcfg['port'] ?>" style="width:90px" placeholder="465">
                <select name="secure" style="width:auto;display:inline-block">
                    <?php foreach (['ssl' => 'SSL（常用，465）', 'tls' => 'STARTTLS（587）', 'none' => '不加密（不推荐）'] as $sv => $sl): ?>
                        <option value="<?= $sv ?>" <?= (string)$mcfg['secure'] === $sv ? 'selected' : '' ?>><?= xclean($sl) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="smtp_timeout" value="<?= (int)$mcfg['smtp_timeout'] ?>" style="width:70px"> 秒
            </div>
        </div>
        <div class="form-row">
            <label>账号</label>
            <div class="ctrl"><input type="text" name="user" value="<?= xclean((string)$mcfg['user']) ?>" placeholder="完整邮箱地址"></div>
        </div>
        <div class="form-row">
            <label>授权码 / 密码</label>
            <div class="ctrl">
                <input type="password" name="pass" maxlength="128" autocomplete="new-password"
                       placeholder="<?= (string)$mcfg['pass'] !== '' ? '（已保存，留空表示不修改）' : '邮箱 SMTP 授权码（不是登录密码）' ?>">
                <div class="hint">API 密钥与 SMTP 密码都不会回显，留空即表示不修改。</div>
            </div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit" class="small">保存发信配置</button></div>
        </div>
    </form>

    <form method="post" action="<?= site_url('admin/mail_do.php') ?>" style="margin-top:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="test">
        <button type="submit" class="small gray">发送测试邮件</button>
        <span class="dbm-note">会先试 API，失败才回退 SMTP；提示里写明实际走通的通道与两段失败原因。</span>
    </form>
</div>
<?php endif; ?>

<?php if ($tab === 'notify'): ?>
<div class="card">
    <h3>业务通知邮件（发给学员 / 教练）</h3>
    <?php $ntOn = mail_notify_on(); ?>
    <div class="msg info">
        开启后，站内消息里的关键节点会<strong>同步发一封邮件</strong>给当事人。
        收件地址取该学员/教练档案里登记的电子邮箱；未登记、账号停用、或同一请求内重复标题则不重复发。
        与「安全告警」相互独立，开关互不影响。
    </div>
    <form method="post" action="<?= site_url('admin/mail_do.php') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="notify_save">
        <div class="form-row">
            <label>通知邮件</label>
            <div class="ctrl">
                <label class="dbm-ck2"><input type="checkbox" name="notify_on" value="1" <?= $ntOn ? 'checked' : '' ?>> 业务通知同步发送邮件</label>
                <span class="dbm-note">当前状态：<?= $ntOn ? '<span style="color:#178a3b">已开启</span>' : '<span style="color:#999">已关闭（只发站内消息）</span>' ?></span>
            </div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl">
                <button type="submit" class="small">保存通知设置</button>
                <?php if (!empty($mcfg['enabled']) && ($apiReady || $smtpReady)): ?>
                    <span class="dbm-note">发信通道已就绪。</span>
                <?php else: ?>
                    <span class="dbm-warn">发信通道尚未就绪（未启用或两路都空），开启后通知邮件也发不出去。</span>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <h3 class="mt16">会发邮件的事件</h3>
    <table class="tbl">
        <tr><th style="width:150px">对象</th><th>事件</th></tr>
        <tr><td>学员</td><td>账号开通、合同待签署（未成年写明监护人代签）、合同签署完成、合同确认生效、合同作废、合同到期 / 课时不足提醒、缴费录入、课时手动调整、请假审核结果、排课新增 / 修改 / 取消 / 批量生成</td></tr>
        <tr><td>教练</td><td>排课新增 / 修改 / 取消（含学员名单与时间，避免白跑一趟）</td></tr>
    </table>
    <p class="dbm-note">
        <strong>刻意不发邮件</strong>：上课 / 下课、考勤迟到缺席、密码重置 —— 频次高或含敏感口令，只发站内消息。
        错过一封通知不影响业务，站内消息始终是主渠道。
    </p>
    <p class="dbm-note">邮箱在各学员 / 教练档案里维护（后台表单、学员端「我的资料」、教练端「我的资料」），留空表示不接收。</p>
</div>
<?php endif; ?>

<?php if ($tab === 'logs'): ?>
<div class="card">
    <h3>发信日志</h3>
    <?php
    $onlyFail = isset($_GET['fail']) && (string)$_GET['fail'] === '1';
    $onlyNt   = isset($_GET['nt'])   && (string)$_GET['nt']   === '1';
    $pg       = max(1, (int)($_GET['page'] ?? 1));
    $per      = 20;
    $res      = mail_log_page($pg, $per, $onlyFail, $onlyNt);
    $rows     = $res['rows'];
    $total    = (int)$res['total'];
    $pages    = max(1, (int)ceil($total / $per));
    $qs       = function (array $over = []) use ($onlyFail, $onlyNt, $pg) {
        $q = ['tab' => 'logs', 'fail' => $onlyFail ? 1 : null, 'nt' => $onlyNt ? 1 : null, 'page' => $pg];
        foreach ($over as $k => $v) $q[$k] = $v;
        $q = array_filter($q, function ($v) { return $v !== null && $v !== ''; });
        return site_url('admin/mail.php?' . http_build_query($q));
    };
    ?>
    <div class="msg info">
        记录每次发信的收件人、结果、实际通道与失败原因；文件 <code>logs/mail.log</code>，
        超过 200 KB 自动只留最近 400 条。时间格式为服务器本地时间（上海）。
    </div>
    <p>
        共 <strong><?= $total ?></strong> 条
        <?= $onlyFail ? '（已筛选：只看失败）' : '' ?><?= $onlyNt ? '（已筛选：只看业务通知）' : '' ?>
        <a class="btn small <?= $onlyFail ? '' : 'gray' ?>" href="<?= $qs(['fail' => $onlyFail ? null : 1, 'page' => 1]) ?>">只看失败</a>
        <a class="btn small <?= $onlyNt ? '' : 'gray' ?>" href="<?= $qs(['nt' => $onlyNt ? null : 1, 'page' => 1]) ?>">只看业务通知</a>
        <?php if ($onlyFail || $onlyNt): ?>
            <a class="btn small gray" href="<?= site_url('admin/mail.php?tab=logs') ?>">清除筛选</a>
        <?php endif; ?>
    </p>

    <?php if (!$rows): ?>
        <div class="msg warn">暂无符合条件的发信记录。</div>
    <?php else: ?>
    <div class="tbl-wrap">
        <table class="tbl">
            <tr><th style="width:140px">时间</th><th style="width:70px">用途</th><th style="width:60px">结果</th><th style="width:110px">通道</th><th>收件人 / 主题 / 失败原因</th></tr>
            <?php foreach ($rows as $lg): ?>
            <tr>
                <td><?= xclean((string)($lg['at'] ?? '')) ?></td>
                <td><?php
                    // 老记录没有 tag 字段：按主题里的固定标记兜底推断，免得整列都是「—」
                    $tag = (string)($lg['tag'] ?? '');
                    if ($tag === '') {
                        $subj = (string)($lg['subject'] ?? '');
                        if (mb_strpos($subj, '【安全告警】') !== false)      $tag = 'alert';
                        elseif (mb_strpos($subj, '【测试】') !== false)      $tag = 'test';
                    }
                    echo $tag === 'notify' ? '业务通知' : ($tag === 'alert' ? '安全告警' : ($tag === 'test' ? '测试' : '—'));
                ?></td>
                <td><?= !empty($lg['ok']) ? '<span style="color:#178a3b">成功</span>' : '<span style="color:#c0392b">失败</span>' ?></td>
                <td><?= ((string)($lg['via'] ?? '')) === 'api' ? 'SMTP Hub API' : (((string)($lg['via'] ?? '')) === 'smtp' ? '本地 SMTP' : '—') ?></td>
                <td>
                    <?= xclean((string)($lg['to'] ?? '')) ?>｜<?= xclean((string)($lg['subject'] ?? '')) ?>
                    <?php if (!empty($lg['error'])): ?><br><span style="color:#c0392b;font-size:12px"><?= xclean((string)$lg['error']) ?></span><?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <p>
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <?php if ($i === $pg): ?><strong><?= $i ?></strong>
                <?php else: ?><a href="<?= $qs(['page' => $i]) ?>"><?= $i ?></a><?php endif; ?>
                <?= $i < $pages ? ' ' : '' ?>
            <?php endfor; ?>
            <span class="dbm-note">共 <?= $pages ?> 页</span>
        </p>
    <?php endif; ?>
    <?php endif; ?>

    <form method="post" action="<?= site_url('admin/mail_do.php') ?>" style="margin-top:12px"
          onsubmit="return confirm('确认清空发信日志？清空后只剩新记录，历史排障信息将无法恢复。')">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="log_clear">
        <button type="submit" class="small red">清空日志</button>
        <span class="dbm-note">只清空 logs/mail.log 的内容，不影响任何业务数据。</span>
    </form>
</div>
<?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>