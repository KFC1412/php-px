<?php
/**
 * 后台 —— Supabase 云端同步
 * ============================================================================
 * 这一页把「远程备份 + 双向同步 + 操作前对比」三件事集中到一处：
 *   · 环境自检：先告诉你这台服务器到底能不能连出去（curl / fopen / socket 哪条路可用），
 *     这样「服务器没开 curl」这类猜测不需要靠猜，页面直接给结论。
 *   · 配置：Supabase URL、service_role key（写）、anon key（下发给桌面端）、快照桶等。
 *   · 操作：测试连接 / 上传整库快照 / 双向同步 / 仅推送 / 仅拉取 / 差异校验。
 *   · 观察：每表同步水位、冲突台账、快照列表、最近日志。
 *
 * ⚠️ service_role key 具备**绕过 RLS 的完整读写权**，只保存在服务器端（web_setting 表），
 *    同步时会被 sync_setting_is_secret() 挡住，绝不会被推到云端、更不会下发给桌面端。
 */
$pageTitle = '云端同步';
require __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/sync.php';

$cfg  = sync_config();
$env  = Supabase::envInfo();
$flash = $_SESSION['__sync_flash'] ?? null;
unset($_SESSION['__sync_flash']);

// 只有配好了才去打扰云端，避免满屏红色报错
$ready   = ($cfg['url'] !== '' && $cfg['service_key'] !== '');
$ping    = null;
// 差异结果优先取「上次校验」的缓存（处理页执行完校验后写进 session），
// 这样点完「差异校验」回到本页就能直接看到各表的差异数，不必再跑一次。
$verDiff = $_SESSION['__sync_verify'] ?? null;
$snaps   = [];
if ($ready && ($_GET['act'] ?? '') === 'refresh') {
    $cb = sync_client(true);
    if ($cb) {
        $ping   = $cb->ping();
        $verDiff = sync_verify_all();
        sess_set('__sync_verify', $verDiff);   // 会话锁已在鉴权后释放，用 sess_set 自动重开
    }
    $snaps = sync_snapshots();
} elseif ($ready) {
    $snaps = sync_snapshots();
}

$metas     = sync_meta_all();
$conflicts = sync_conflicts(30);
$logs      = sync_logs(15);
$modes     = sync_table_modes();
$queue     = sync_queue_stat();          // 差异实时推送的待推送队列

/** 传输通道是否可用的一句话结论 */
$transportLabel = [
    'curl'   => 'curl 扩展（首选）',
    'fopen'  => 'allow_url_fopen 流（次选）',
    'socket' => 'stream_socket_client + openssl（兜底，可用）',
    'none'   => '无 —— 服务器不允许任何 HTTPS 外呼',
][$env['best_transport']] ?? $env['best_transport'];
?>
<div class="card">
    <h2>Supabase 云端同步</h2>
    <?= $flash ? msg_raw($flash['text'], $flash['cls']) : '' ?>

    <?php if ($env['best_transport'] === 'none'): ?>
        <div class="msg err">
            <b>这台服务器无法访问外部 HTTPS。</b>curl 扩展未开启、allow_url_fopen 关闭、openssl 也不可用，
            三条通道全部不通，同步功能无法工作。请在主机控制面板开启其中任意一项（推荐 curl）后重试。
        </div>
    <?php endif; ?>

    <div class="msg info">
        数据流向：<b>服务器 SQLite ⇄ Supabase(PG)</b>。
        整库快照走 Storage（可按时间点回滚），业务表按行双向同步；
        写操作前用 <code>sync_guard_check()</code> 与云端逐行对比，不一致时按下方「对比策略」处理。
    </div>
</div>

<!-- ============ 一、环境自检 ============ -->
<div class="card">
    <h2>① 服务器环境自检</h2>
    <table class="grid">
        <tr><th style="width:200px">可用外呼通道</th>
            <td><b><?= xclean($transportLabel) ?></b>
                <div class="hint">curl：<?= xclean($env['curl_ext']) ?>（函数<?= xclean($env['curl_functions']) ?>）｜
                    allow_url_fopen：<?= xclean($env['allow_url_fopen']) ?>｜
                    openssl：<?= xclean($env['openssl_ext']) ?>｜
                    https 流封装：<?= xclean($env['https_wrapper']) ?></div>
                <div class="hint">客户端会自动按 curl → fopen → socket 的顺序回退，无需手工选择。</div>
            </td></tr>
        <tr><th>PHP 运行环境</th>
            <td><?= xclean($env['php_version']) ?>（<?= xclean($env['sapi']) ?>）｜
                mbstring：<?= xclean($env['mbstring']) ?>｜
                json：<?= xclean($env['json']) ?>｜
                pdo_sqlite：<?= xclean($env['pdo_sqlite']) ?></td></tr>
        <tr><th>被禁用的函数</th>
            <td><?= $env['disabled_funcs'] !== '' ? xclean($env['disabled_funcs']) : '<span style="color:#999">无</span>' ?>
                <?php if (stripos($env['disabled_funcs'], 'curl_') !== false): ?>
                    <div class="hint red">⚠️ 检测到 curl_* 被 disable_functions 禁用，将自动走其它通道。</div>
                <?php endif; ?></td></tr>
        <tr><th>CA 证书配置</th>
            <td>curl.cainfo：<?= $env['curl_cainfo'] !== '' ? xclean($env['curl_cainfo']) : '<span class="hint">未设置</span>' ?>｜
                openssl.cafile：<?= $env['openssl_cafile'] !== '' ? xclean($env['openssl_cafile']) : '<span class="hint">未设置</span>' ?>
                <div class="hint">为空时若出现 SSL 证书校验失败，请让主机商指定 CA 包路径，或改用 socket 通道。</div></td></tr>
    </table>
    <?php if (!$ready): ?>
        <div class="msg warn">尚未填写 Supabase URL 与 service_role key，下面的操作按钮暂不可用。</div>
    <?php endif; ?>
    <div class="btnbar">
        <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="test">
            <button type="submit" <?= $ready ? '' : 'disabled' ?>>测试连接</button>
        </form>
        <a href="<?= site_url('admin/supabase.php?act=refresh') ?>" class="btn gray">刷新状态</a>
    </div>

    <?php if ($ping): ?>
        <table class="grid" style="margin-top:12px">
            <tr><th style="width:200px">本次自检</th><td>使用通道：<b><?= xclean($ping['transport']) ?></b></td></tr>
            <?php foreach ($ping['steps'] as $s): ?>
                <tr><th><?= xclean($s['name']) ?></th>
                    <td><?= $s['ok'] ? '<span style="color:#0a0">✔</span> ' : '<span class="red">✘</span> ' ?><?= xclean($s['info']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<!-- ============ 二、配置 ============ -->
<div class="card">
    <h2>② 连接配置</h2>
    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save_config">
        <table class="grid">
            <tr><th style="width:200px">启用同步</th>
                <td><label><input type="checkbox" name="enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                        开启后，关键写操作前会与云端做一次行级对比</label>
                    <div class="hint">关闭只影响「操作前对比」，手动同步按钮仍可用。</div></td></tr>
            <tr><th>Supabase URL<span class="red">*</span></th>
                <td><input type="text" name="url" value="<?= xclean($cfg['url']) ?>" maxlength="200"
                           style="width:60%" placeholder="https://abcdefghijk.supabase.co">
                    <div class="hint">Supabase → Project Settings → API → Project URL</div></td></tr>
            <tr><th>service_role key<span class="red">*</span></th>
                <td><input type="password" name="service_key" value="" maxlength="500" style="width:60%"
                           placeholder="<?= $cfg['service_key'] !== '' ? '（已保存：' . xclean(substr($cfg['service_key'], -6)) . '，留空表示不修改）' : 'eyJhbGciOi...（service_role 那把）' ?>">
                    <div class="hint red">⚠️ 这把钥匙能绕过一切权限限制，<b>只存服务器、绝不下发</b>。同步时会被自动过滤，不会出现在云端或桌面端。</div></td></tr>
            <tr><th>anon key</th>
                <td><input type="password" name="anon_key" value="" maxlength="500" style="width:60%"
                           placeholder="<?= $cfg['anon_key'] !== '' ? '（已保存：' . xclean(substr($cfg['anon_key'], -6)) . '，留空表示不修改）' : 'eyJhbGciOi...（anon 那把，可给桌面端）' ?>">
                    <div class="hint">桌面端（易语言）用这把钥匙直连 Supabase，<b>只能读 px_v_* 视图</b>，看不到密码列。</div></td></tr>
            <tr><th>快照存储桶</th>
                <td><input type="text" name="bucket" value="<?= xclean($cfg['bucket']) ?>" maxlength="60" style="width:30%">
                    <div class="hint">需在 Supabase → Storage 里新建同名桶（建议设为 Private）</div></td></tr>
            <tr><th>快照保留份数</th>
                <td><input type="number" name="snapshot_keep" value="<?= (int)$cfg['snapshot_keep'] ?>" min="1" max="500" style="width:100px">
                    <div class="hint">超出份数的旧快照在上传成功后自动清理</div></td></tr>
            <tr><th>请求超时</th>
                <td><input type="number" name="timeout" value="<?= (int)$cfg['timeout'] ?>" min="5" max="120" style="width:100px"> 秒</td></tr>
            <tr><th>删除保护阈值</th>
                <td><input type="number" name="delete_guard" value="<?= (int)$cfg['delete_guard'] ?>" min="1" max="100" style="width:100px"> %
                    <div class="hint">单次同步要删的行数超过云端总量的这个比例时中止，防止本地库异常把云端数据带走。</div></td></tr>
            <tr><th>对比策略</th>
                <td>
                    <label style="margin-right:16px"><input type="radio" name="guard_mode" value="warn" <?= $cfg['guard_mode'] === 'warn' ? 'checked' : '' ?>> 仅告警（推荐）</label>
                    <label style="margin-right:16px"><input type="radio" name="guard_mode" value="block" <?= $cfg['guard_mode'] === 'block' ? 'checked' : '' ?>> 拒绝操作</label>
                    <label><input type="radio" name="guard_mode" value="cloud" <?= $cfg['guard_mode'] === 'cloud' ? 'checked' : '' ?>> 以云端为准（自动回写）</label>
                    <div class="hint">
                        发现本地与云端不一致时：<b>仅告警</b>=记录到冲突台账但放行；<b>拒绝操作</b>=直接拦住并提示；
                        <b>以云端为准</b>=先用云端内容覆盖本地再放行。<br>
                        ⚠️ 若云端不可达，任何策略下都会<b>放行</b>——绝不能因为云端抽风就让业务停摆。
                    </div></td></tr>
            <tr><th>差异实时推送</th>
                <td>
                    <label><input type="checkbox" name="autopush" value="1" <?= $cfg['autopush'] ? 'checked' : '' ?>>
                        每个请求收尾自动把本次改动推到云端（推荐开启）</label>
                    <div class="hint">
                        开启后，本地改一条数据，云端几秒内就能看到，无需等整表同步。<br>
                        关闭则只能靠下方「立即推送差异」或定时任务（cron）推送。
                    </div>
                    <div style="margin-top:6px">
                        单次自动推送上限 <input type="number" name="autopush_max" value="<?= (int)$cfg['autopush_max'] ?>" min="1" max="5000" style="width:90px"> 条；
                        积压超过 <input type="number" name="autopush_skip_over" value="<?= (int)$cfg['autopush_skip_over'] ?>" min="1" max="100000" style="width:100px"> 条时跳过自动推送
                    </div>
                    <div class="hint">积压阈值是为了防止「某个倒霉请求被迫推几千条」而卡住；超阈值后改由定时任务或手动按钮处理。</div>
                </td></tr>
            <tr><th>单表删除上限</th>
                <td><input type="number" name="auto_del_limit" value="<?= (int)$cfg['auto_del_limit'] ?>" min="0" max="100000" style="width:100px"> 行
                    <div class="hint">单次推送里某张表要删的行数超过这个值就先停下，需在下方勾「强制」再推；填 0 表示不限制。
                        正常单次操作删不了这么多，这道闸门防的是「本地库被误清空后批量传播到云端」。</div></td></tr>
        </table>
        <div class="btnbar"><button type="submit">保存配置</button></div>
    </form>
</div>

<!-- ============ 三、差异实时推送 ============ -->
<div class="card">
    <h2>③ 差异实时推送</h2>
    <div class="msg info">
        数据一改动，SQLite 触发器就把它记进 <code>sync_queue</code>；每个请求收尾时自动把这批差异推到云端
        （<code>sync_autopush()</code>）。所以本地改完<b>几秒内</b>云端即可见，不必等整表同步。<br>
        它和下面「④ 同步操作（整表）」是互补的：这里推的是「真正被改过的那几行」，整表同步则是兜底对账。
    </div>

    <table class="grid">
        <tr><th style="width:200px">待推送变更</th>
            <td>
                <?php if ($queue['total'] > 0): ?>
                    <b class="red" style="font-size:16px"><?= (int)$queue['total'] ?></b> 条
                <?php else: ?>
                    <b style="font-size:16px;color:#0a0">0</b> 条
                <?php endif; ?>
                <a href="<?= site_url('admin/supabase.php') ?>" style="margin-left:12px">刷新</a>
                <div class="hint">
                    自动推送：<b><?= $cfg['autopush'] ? '已开启' : '已关闭' ?></b>；
                    单次上限 <?= (int)$cfg['autopush_max'] ?> 条；
                    积压超过 <?= (int)$cfg['autopush_skip_over'] ?> 条时跳过自动推送。
                </div>
            </td></tr>
    </table>

    <?php
    // 断链判定：只要有一张表的最高重试次数达到自动推送上限(SYNC_AUTO_MAX_TRIES)，
    // 就说明这条通道已经"永久失败"——继续重试只会白等超时，必须人来看。
    $deadTries = 0; $deadTables = [];
    foreach ($queue['tables'] as $q) {
        if ((int)$q['max_tries'] >= SYNC_AUTO_MAX_TRIES) { $deadTries = max($deadTries, (int)$q['max_tries']); $deadTables[] = $q['tbl']; }
    }
    if ($queue['total'] > 0 && ($deadTables || $env['best_transport'] === 'none')):
    ?>
        <div class="msg err">
            <b>同步已中断：</b>
            <?= $env['best_transport'] === 'none'
                ? '服务器没有可用的 HTTPS 外呼通道，推送一条也发不出去。'
                : '有 <b>' . count($deadTables) . '</b> 张表（' . xclean(implode('、', array_slice($deadTables, 0, 6))) . (count($deadTables) > 6 ? ' 等' : '') . '）已重试到上限（最高 <b>' . $deadTries . '</b> 次）。' ?>
            当前积压 <b><?= (int)$queue['total'] ?></b> 条，这些改动<b>不会</b>自动再推到云端。<br>
            处理顺序：① 修好通道（见下方环境自检）→ ②「重试积压」或「整表同步」补推 → ③ 确认队列归零。
            在此之前请勿把云端数据当准数据使用。
        </div>
    <?php endif; ?>

    <?php if ($queue['tables']): ?>
        <table class="grid" style="margin-top:12px">
            <tr><th>表</th><th style="width:90px">待推送</th><th style="width:170px">最近入队</th>
                <th style="width:90px">重试次数</th><th>最近错误</th></tr>
            <?php foreach ($queue['tables'] as $q): ?>
            <tr>
                <td><b><?= xclean($q['tbl']) ?></b> <span class="hint" style="margin:0">→ px_<?= xclean($q['tbl']) ?></span></td>
                <td><?= (int)$q['cnt'] ?></td>
                <td><?= xclean((string)$q['last_at']) ?></td>
                <td><?= (int)$q['max_tries'] > 0 ? '<span class="red">' . (int)$q['max_tries'] . '</span>' : '0' ?></td>
                <td style="max-width:380px;word-break:break-all">
                    <?= $q['last_err'] !== '' ? '<span class="red">' . xclean(mb_substr((string)$q['last_err'], 0, 160)) . '</span>' : '<span style="color:#999">—</span>' ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    <?php else: ?>
        <div class="msg info">队列为空 —— 本地所有改动都已在云端。</div>
    <?php endif; ?>

    <div class="btnbar">
        <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="flush">
            <button type="submit" <?= $ready ? '' : 'disabled' ?>>立即推送差异</button>
        </form>
        <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="flush"><input type="hidden" name="force" value="1">
            <button type="submit" class="gray" <?= $ready ? '' : 'disabled' ?>>强制推送（忽略删除上限）</button>
        </form>
        <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline"
              onsubmit="return confirm('清空待推送队列？\n\n这些变更将不再上传云端，只会留在本地。\n仅在你确认它们无需上云时才这么做。');">
            <?= csrf_field() ?><input type="hidden" name="act" value="flush"><input type="hidden" name="clear" value="1">
            <button type="submit" class="gray" <?= ($ready && $queue['total'] > 0) ? '' : 'disabled' ?>>清空队列</button>
        </form>
    </div>
    <div class="hint">
        「强制」用于绕过单表删除上限（当前 <?= (int)$cfg['auto_del_limit'] ?> 行，填 0 表示不限）：
        正常批量删不了这么多，只有一次删掉几十上百行时才需要确认一次。<br>
        敏感配置（如 SMTP 授权码、Supabase 自己的 service_role key）会被自动剔除、直接出队，永远不会出现在队列里重试。
    </div>
</div>

<!-- ============ 四、整表操作 ============ -->
<div class="card">
    <h2>④ 同步操作（整表）</h2>
    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="act" value="snapshot">
        <button type="submit" <?= $ready ? '' : 'disabled' ?>>上传整库快照</button>
    </form>

    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="act" value="sync"><input type="hidden" name="mode" value="full">
        <button type="submit" <?= $ready ? '' : 'disabled' ?>>双向同步（先拉后推）</button>
    </form>

    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="act" value="sync"><input type="hidden" name="mode" value="push">
        <button type="submit" class="gray" <?= $ready ? '' : 'disabled' ?>>仅推送（本地 → 云端）</button>
    </form>

    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="act" value="sync"><input type="hidden" name="mode" value="pull">
        <button type="submit" class="gray" <?= $ready ? '' : 'disabled' ?>>仅拉取（云端 → 本地）</button>
    </form>

    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="act" value="verify">
        <button type="submit" class="gray" <?= $ready ? '' : 'disabled' ?>>差异校验（不改数据）</button>
    </form>
    <div class="hint" style="margin-top:8px">
        「双向同步」的顺序是<b>先拉后推</b>：先把云端较新的改动取回，再整体推上去。
        反过来的话，推送会先用本地旧值把云端的新改动冲掉。
    </div>
</div>

<!-- ============ 四、同步状态 ============ -->
<div class="card">
    <h2>⑤ 各表同步状态</h2>
    <table class="grid">
        <tr>
            <th>表名</th><th>模式</th><th>本地行数</th><th>云端行数</th>
            <th>最近推送</th><th>最近拉取</th><th>差异</th>
        </tr>
        <?php
        $metaByTbl = [];
        foreach ($metas as $m) $metaByTbl[$m['tbl']] = $m;
        foreach ($modes as $t => $mode):
            $m = $metaByTbl[$t] ?? null;
            $d = $verDiff['tables'][$t] ?? null;
        ?>
        <tr>
            <td><b><?= xclean($t) ?></b><div class="hint" style="margin:0">→ px_<?= xclean($t) ?></div></td>
            <td><?= $mode === 'row' ? '<span style="color:#06c">逐行</span>' : '<span style="color:#999">仅总量</span>' ?></td>
            <td><?= $m ? (int)$m['local_cnt'] : '-' ?></td>
            <td><?= $m ? (int)$m['cloud_cnt'] : '-' ?></td>
            <td><?= $m && $m['last_push_at'] !== '' ? xclean($m['last_push_at']) : '<span style="color:#bbb">未推送</span>' ?></td>
            <td><?= $m && $m['last_pull_at'] !== '' ? xclean($m['last_pull_at']) : '<span style="color:#bbb">未拉取</span>' ?></td>
            <td>
                <?php if ($d && isset($d['diff_cnt'])): ?>
                    <?php if ($d['diff_cnt'] == 0): ?><span style="color:#0a0">一致</span>
                    <?php else: ?>
                        <span class="red"><?= (int)$d['diff_cnt'] ?> 处</span>
                        <div class="hint" style="margin:0">
                            本地独有 <?= count($d['diff']['local_only']) ?>｜
                            云端独有 <?= count($d['diff']['cloud_only']) ?>｜
                            内容不同 <?= count($d['diff']['value_diff']) ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?><span style="color:#bbb">—</span><?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    <div class="hint">点上方「差异校验」后这里会刷新出具体差异。逐行模式的表参与行级对比；仅总量的表只校验行数（日志/流水类，避免大表拖慢）。</div>
</div>

<!-- ============ 五、冲突台账 ============ -->
<div class="card">
    <h2>⑥ 冲突台账（<?= count($conflicts) ?> 条）</h2>
    <?php if (!$conflicts): ?>
        <div class="msg info">暂无冲突。两侧都改过同一行且时间戳相同时才会记到这里。</div>
    <?php else: ?>
        <table class="grid">
            <tr><th>表</th><th>行ID</th><th>本地时间</th><th>云端时间</th><th>状态</th><th>处理</th></tr>
            <?php foreach ($conflicts as $c): ?>
            <tr>
                <td><?= xclean($c['tbl']) ?></td>
                <td><?= (int)$c['rid'] ?></td>
                <td><?= xclean($c['local_time']) ?></td>
                <td><?= xclean($c['cloud_time']) ?></td>
                <td><?= xclean($c['resolution']) ?></td>
                <td>
                    <form action="<?= site_url('admin/supabase_do.php') ?>" method="post" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="resolve">
                        <input type="hidden" name="cid" value="<?= (int)$c['id'] ?>">
                        <button type="submit" name="how" value="local" class="small">以本地为准</button>
                        <button type="submit" name="how" value="cloud" class="small gray">以云端为准</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<!-- ============ 六、快照 ============ -->
<div class="card">
    <h2>⑦ 整库快照（<?= count($snaps) ?> 份）</h2>
    <?php if (!$ready): ?>
        <div class="msg info">配置完成后可上传快照。</div>
    <?php elseif (!$snaps): ?>
        <div class="msg info">暂无快照。点「上传整库快照」把当前 db 文件传到 Storage，可作为时间点回滚的备份。</div>
    <?php else: ?>
        <table class="grid">
            <tr><th>文件</th><th>大小</th><th>上传时间</th></tr>
            <?php foreach (array_slice($snaps, 0, 20) as $s):
                $sz = (int)($s['metadata']['size'] ?? 0);
            ?>
            <tr>
                <td><?= xclean($s['name'] ?? '') ?></td>
                <td><?= $sz ? number_format($sz / 1024, 1) . ' KB' : '-' ?></td>
                <td><?= xclean(substr((string)($s['updated_at'] ?? $s['created_at'] ?? ''), 0, 19)) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div class="hint">恢复方式：在 Supabase 控制台 Storage 里下载对应快照，替换服务器上的 db/badminton.db（替换前请先用后台「数据库备份」留一份现网数据）。</div>
    <?php endif; ?>
</div>

<!-- ============ 七、日志 ============ -->
<div class="card">
    <h2>⑧ 最近同步日志</h2>
    <table class="grid">
        <tr><th>时间</th><th>方向</th><th>结果</th><th>推送</th><th>拉取</th><th>冲突</th><th>详情</th></tr>
        <?php foreach ($logs as $l): ?>
        <tr>
            <td><?= xclean($l['started_at']) ?></td>
            <td><?= xclean($l['direction']) ?></td>
            <td><?= $l['ok'] ? '<span style="color:#0a0">成功</span>' : '<span class="red">失败</span>' ?></td>
            <td><?= (int)$l['pushed'] ?></td>
            <td><?= (int)$l['pulled'] ?></td>
            <td><?= (int)$l['conflicts'] ?></td>
            <td style="max-width:420px;word-break:break-all"><?= xclean(mb_substr((string)$l['detail'], 0, 300)) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$logs): ?><tr><td colspan="7" style="text-align:center;color:#999">暂无记录</td></tr><?php endif; ?>
    </table>
</div>

<?php require __DIR__ . '/footer.php'; ?>
