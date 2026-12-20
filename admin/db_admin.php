<?php
// ============================================================
// 管理员 - 数据库管理
// 功能：表清单 / 表结构 / 表数据浏览（分页·搜索·排序）/ 行新增·编辑·删除 / SQL 控制台 / 导出 CSV
// 安全：仅管理员可进；表名白名单校验；写操作前自动全库备份；全部动作写操作日志
// ============================================================
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_ops.php';
require_once __DIR__ . '/db_admin_secure.php';
require_once __DIR__ . '/../lib/qr.php';   // 本地二维码（动态口令绑定扫码用，离线生成）
require_once __DIR__ . '/debug_lib.php';   // 单表完全重置（集成在数据库管理内，受 debug_mode 开关控制）

// 二次验证关卡：未验证 / 已过期 / 换了浏览器，一律跳转验证页
// 注意：本行以下的所有代码（含 SQL 控制台的写操作）都不会在未通过验证时执行
dbm_guard_require();

$pdo    = db();
$admin  = current_admin();      // 安全设置页显示当前账号、生成 otpauth 绑定链接时用
$act    = (string)($_GET['act'] ?? 'tables');

// ---------- 安全设置页的两个 GET 动作：必须在这里跳转 ----------
// header() 一旦有 HTML 输出就会失效（header.php 会输出 <style> 等），
// 所以这类「改完 session 就跳走」的逻辑必须放在 require header.php 之前。
if ($act === 'security') {
    if (!empty($_GET['clear_codes'])) {
        unset($_SESSION['dbm_new_backup_codes']);
        header('Location: ' . dbm_url(['act' => 'security']));
        exit;
    }
    if (!empty($_GET['totp_new'])) {
        sess_set('dbm_totp_pending', dbm_totp_new_secret());   // 会话锁已在鉴权后释放，这里用 sess_set 自动重开
        header('Location: ' . dbm_url(['act' => 'security']));
        exit;
    }
}

$msg    = (string)($_GET['msg'] ?? '');
$msgT   = in_array(($_GET['t'] ?? ''), ['ok', 'err', 'warn'], true) ? $_GET['t'] : 'ok';
// 语义码 → 用户文案：跳转处只传码（如 mode_ok），不翻译的话 msg_raw 会把原始码裸显示在页面上
$msgMapDb = ['mode_ok' => '调试模式开关已重置，单表重置已解锁'];
if (isset($msgMapDb[$msg])) { $msg = $msgMapDb[$msg]; $msgT = 'ok'; }
$tables = dbm_tables($pdo);

// ---------- 关键业务表注意事项（避免管理员误改破坏业务规则） ----------
$TBL_NOTE = [
    'lesson_log' => '课时流水是「剩余课时」的唯一事实来源：本表任何新增/删除/修改都会由数据库触发器自动重算 student.remain_lesson。直接改 student.remain_lesson 会被触发器覆盖，请改本表。',
    'student'    => 'password 存的是 password_hash() 哈希值，不要填明文；remain_lesson 由 lesson_log 触发器维护，手工改成任意值会在下次流水变动时被覆盖。gender（0未设置/1男/2女）、birthday（YYYY-MM-DD）、level（自由文本）为档案字段；年龄按 birthday 现算，不落库，无 age 列。',
    'coach'      => 'password 存哈希值；教练端登录账号是 phone 字段，修改后教练需用新手机号登录。档案字段同 student，另有 job_type（0未设置/1专职/2兼职）仅教练独有。',
    'users'      => '后台管理员账号表，password 存哈希值（明文不可直接填）。',
    'schedule'   => '一条排课记录可含多个学员/教练：student_ids / coach_ids 为逗号分隔的ID串，student_id / coach_id 为首个ID（兼容旧数据）。status：0待上课 1已上完 2请假待审 3已取消 4上课中。',
    'operation_log' => 'admin_id 外键指向 users(id)，学员/教练端产生的日志该字段为 NULL。',
    'web_setting'   => '网站基础信息键值对配置表，skey 唯一；改这里等同于改「基础信息」页。',
    'web_content'   => '官网内容表，type 区分 banner / intro / notice；visible 控制访客可见范围。',
];

// ---------- 表级页面：先做表名校验并取列信息 ----------
$t = ''; $cols = []; $colNames = [];
if (in_array($act, ['view', 'edit', 'new', 'structure'], true)) {
    $t        = dbm_table($pdo, (string)($_GET['table'] ?? ''));
    $cols     = dbm_cols($pdo, $t);
    $colNames = array_column($cols, 'name');
}

// ---------- 分支：表结构 ----------
$idxList = []; $fkList = []; $createSql = ''; $triggerList = [];
if ($act === 'structure') {
    $idxList = $pdo->query('PRAGMA index_list(' . dbm_q($t) . ')')->fetchAll();
    foreach ($idxList as $k => $ix) {
        $idxList[$k]['cols'] = $pdo->query('PRAGMA index_info(' . dbm_q($ix['name']) . ')')->fetchAll();
    }
    $fkList = $pdo->query('PRAGMA foreign_key_list(' . dbm_q($t) . ')')->fetchAll();
    $st = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");
    $st->execute([$t]);
    $createSql = (string)$st->fetchColumn();
    $st = $pdo->prepare("SELECT name, sql FROM sqlite_master WHERE type='trigger' AND tbl_name=? ORDER BY name");
    $st->execute([$t]);
    $triggerList = $st->fetchAll();
}

// ---------- 分支：数据浏览 ----------
$list = []; $total = 0; $page = 1; $pages = 1; $size = 20; $order = ''; $dir = 'ASC'; $kw = '';
if ($act === 'view') {
    $size = (int)($_GET['size'] ?? 20);
    if (!in_array($size, [20, 50, 100, 200], true)) $size = 20;
    $order = (string)($_GET['order'] ?? '');
    if ($order !== '' && !in_array($order, $colNames, true)) $order = '';
    $dir = (strtoupper((string)($_GET['dir'] ?? 'ASC')) === 'DESC') ? 'DESC' : 'ASC';
    $kw  = trim((string)($_GET['kw'] ?? ''));

    // 搜索：对所有列做文本 LIKE（CAST 保证数字列也能比）
    $where = ''; $params = [];
    if ($kw !== '') {
        $ors = [];
        foreach ($colNames as $cn) {
            $ors[]    = 'CAST(' . dbm_q($cn) . ' AS TEXT) LIKE ?';
            $params[] = '%' . $kw . '%';
        }
        $where = '(' . implode(' OR ', $ors) . ')';
    }
    $total = dbm_count($pdo, $t, $where, $params);
    $pages = max(1, (int)ceil($total / $size));
    $page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);

    // 按 rowid 定位（SQLite 每张普通表都有唯一 rowid，等价于 INTEGER PRIMARY KEY）
    $sql = 'SELECT rowid AS __rid__, * FROM ' . dbm_q($t)
         . ($where !== '' ? ' WHERE ' . $where : '')
         . ($order !== '' ? ' ORDER BY ' . dbm_q($order) . ' ' . $dir : '')
         . ' LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $list = $st->fetchAll();
}

// ---------- 外键翻译准备：把 student_id=12 显示成「张三 #12」并链到该记录 ----------
$fkMap = []; $fkLabels = [];
if ($act === 'view' && $list) {
    $fkMap    = dbm_fk_map($pdo, $t);
    $fkLabels = $fkMap ? dbm_fk_labels($pdo, $t, $fkMap, $list) : [];
}

// ---------- 分支：行编辑 / 新增 ----------
$row = null; $rowid = 0; $isNew = false;
if ($act === 'edit') {
    $rowid = (int)($_GET['rowid'] ?? 0);
    $st = $pdo->prepare('SELECT rowid AS __rid__, * FROM ' . dbm_q($t) . ' WHERE rowid = ?');
    $st->execute([$rowid]);
    $row = $st->fetch();
    if (!$row) { err_page(404, '记录不存在（rowid=' . $rowid . '）', '该行可能已被删除，请返回列表刷新后重试。'); }
} elseif ($act === 'new') {
    $isNew = true;
}

// ---------- 分支：SQL 控制台（POST 到自身，结果直接渲染） ----------
$sqlText = ''; $sqlResult = null; $sqlAffected = null; $sqlError = ''; $sqlBak = '';
if ($act === 'sql' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $favAct  = (string)($_POST['fav_act'] ?? '');
    $sqlText = trim((string)($_POST['sql'] ?? ''));

    if ($favAct !== '') {
        // 收藏相关动作：只更新收藏清单，不碰数据库
        $favSql = trim((string)($_POST['fav_sql'] ?? ''));
        if ($favSql === '') {
            $msg = '没有可操作的 SQL 语句'; $msgT = 'err';
        } elseif ($favAct === 'toggle') {
            $on  = dbm_sql_fav_toggle($favSql, trim((string)($_POST['fav_name'] ?? '')));
            $msg = $on ? '已加入收藏' : '已取消收藏'; $msgT = 'ok';
            log_operation('数据库管理', ($on ? '收藏' : '取消收藏') . 'SQL：' . dbm_short(preg_replace('/\s+/', ' ', $favSql), 120));
        } elseif ($favAct === 'del') {
            dbm_sql_fav_del($favSql);
            $msg = '已删除该收藏'; $msgT = 'ok';
            log_operation('数据库管理', '删除收藏 SQL：' . dbm_short(preg_replace('/\s+/', ' ', $favSql), 120));
        }
        $sqlText = $favSql;
    } elseif ($sqlText === '') {
        $sqlError = '请输入要执行的 SQL 语句';
    } else {
        $danger = dbm_danger($sqlText);
        if ($danger !== '' && empty($_POST['danger_ok'])) {
            $sqlError = '检测到危险语句，未执行：' . $danger;
        } else {
            // 危险语句：要求 5 分钟内重新验证过（敏感窗口），否则跳转验证页
            // 说明：此时原 SQL 尚未执行、也未被保存，验证通过后请重新提交一次
            if ($danger !== '') {
                dbm_guard_require(true, dbm_url(['act' => 'sql']));
            }
            $sqlT0 = microtime(true);
            try {
                $isQuery = dbm_is_query($sqlText);
                // 写操作先自动备份
                if (!$isQuery) {
                    $sqlBak = dbm_backup($pdo, 'sql');
                }
                if ($isQuery) {
                    $st = $pdo->query($sqlText);
                    $sqlResult = $st ? $st->fetchAll() : [];
                    dbm_sql_add($sqlText, 'ok', count($sqlResult), (microtime(true) - $sqlT0) * 1000);
                    log_operation('数据库管理', '执行SQL(查询)：' . dbm_short(preg_replace('/\s+/', ' ', $sqlText), 180)
                        . '，返回 ' . count($sqlResult) . ' 行');
                } else {
                    $n = $pdo->exec($sqlText);
                    $sqlAffected = ($n === false) ? 0 : $n;
                    dbm_sql_add($sqlText, 'ok', $sqlAffected, (microtime(true) - $sqlT0) * 1000);
                    // 落一条操作快照，使这次写入也能被「一键回滚」撤销
                    dbm_ops_add('', 'sql', 'SQL 写入（影响 ' . $sqlAffected . ' 行）', $sqlBak, (int)$sqlAffected,
                        dbm_short(preg_replace('/\s+/', ' ', $sqlText), 200));
                    log_operation('数据库管理', '执行SQL(写入)：' . dbm_short(preg_replace('/\s+/', ' ', $sqlText), 180)
                        . '，影响 ' . $sqlAffected . ' 行，备份 ' . $sqlBak);
                    if ($danger !== '') {
                        dbm_alert('执行危险 SQL',
                            '语句：' . dbm_short(preg_replace('/\s+/', ' ', $sqlText), 200) . '，影响 ' . $sqlAffected . ' 行');
                    }
                }
            } catch (Throwable $e) {
                $sqlError = '执行失败：' . $e->getMessage();
                dbm_sql_add($sqlText, 'error', null, (microtime(true) - $sqlT0) * 1000);
            }
        }
    }
}

// ---------- 页面标题（需在 header 之前赋值，供菜单高亮与标题使用） ----------
$pageTitle = '数据库管理';
require __DIR__ . '/header.php';

// 常用快捷操作
$linkView = fn(string $tb) => dbm_url(['act' => 'view', 'table' => $tb]);
$linkStruct = fn(string $tb) => dbm_url(['act' => 'structure', 'table' => $tb]);
?>
<style>
/* 数据库管理专用样式（保持 table 极简风格，仅补少量必要样式） */
.dbm-bar { margin-bottom: 10px; }
.dbm-bar select, .dbm-bar input[type=text] { width: auto; display: inline-block; min-width: 120px; }
.dbm-tabs a { display: inline-block; padding: 4px 10px; margin-right: 6px; border: 1px solid #ddd; background: #fafafa; }
.dbm-tabs a.on { background: #1565c0; color: #fff; border-color: #1565c0; }
.dbm-sql { width: 100%; min-height: 120px; font-family: Consolas, Monaco, monospace; font-size: 13px; }
.dbm-null { color: #999; font-style: italic; }
.dbm-empty { color: #bbb; }
.dbm-pk { color: #c62828; font-weight: bold; }
.dbm-note { font-size: 12px; color: #666; }
.dbm-warn { font-size: 12px; color: #c0392b; }
.dbm-pager a, .dbm-pager span { display: inline-block; padding: 3px 8px; margin-right: 4px; border: 1px solid #ddd; background: #fff; }
.dbm-pager span.cur { background: #1565c0; color: #fff; border-color: #1565c0; }
.dbm-tbl-list a { font-family: Consolas, Monaco, monospace; }
.dbm-code { background: #f7f7f7; border: 1px solid #e0e0e0; padding: 10px; overflow-x: auto;
            font-family: Consolas, Monaco, monospace; font-size: 12.5px; white-space: pre; }
/* 二次验证状态条 */
.dbm-guard { margin: 8px 0; padding: 8px 10px; background: #f3faf4; border: 1px solid #c8e6c9; font-size: 13px; }
.dbm-guard #dbmLeft { color: #2e7d32; font-family: Consolas, Monaco, monospace; }
.dbm-sec-list { font-size: 13px; color: #444; line-height: 1.9; margin: 6px 0 0 0; padding-left: 20px; }
.dbm-sec-code { letter-spacing: 6px; font-family: Consolas, Monaco, monospace; width: 120px; text-align: center; }
/* 预设查询 / 收藏 / 外键标记 */
.dbm-presets { margin: 8px 0; }
.dbm-presets button { margin: 0 6px 6px 0; }
.dbm-fav { display: inline-block; margin: 0 8px 6px 0; white-space: nowrap; }
.dbm-fk { color: #1565c0; }
.dbm-ck2 { font-weight: normal; }
/* 操作记录 / 回滚 */
.dbm-act { font-family: Consolas, Monaco, monospace; }
.dbm-undone { color: #999; text-decoration: line-through; }
/* 字段中文速查：原生 details 折叠面板 */
.dbm-tbl { border: 1px solid #e0e0e0; margin-top: 8px; background: #fff; }
.dbm-tbl > summary { padding: 8px 10px; background: #fafafa; cursor: pointer; }
.dbm-tbl > summary:hover { background: #f0f0f0; }
.dbm-tbl[open] > summary { border-bottom: 1px solid #e0e0e0; background: #e8f1fb; }
</style>

<div class="card">
    <h2>数据库管理</h2>
    <?= msg_raw($msg, $msgT) ?>
    <div class="msg warn">
        <strong>安全提示：</strong>本模块可直接读写数据库，所有写操作（增/删/改/执行SQL）都会在 <code>db/bak/</code> 目录自动生成一份完整备份（保留最近 30 份）。
        操作前请务必确认影响范围，关键数据请先到「数据库备份」页下载到本地。
    </div>
    <div class="msg info">
        <strong>数据归属：</strong>本地库与线上主机（px.gt.tc）是<strong>两份独立数据</strong> —— 本地仅用于开发测试，日常业务数据以主机为准。
        恢复 / 导入前务必确认目标环境，避免把测试数据覆盖到主机；两边各自修改的账号密码互不相通。
    </div>

    <?php $guardSt = dbm_guard_state(); ?>
    <div class="dbm-guard">
        <span class="badge green">二次验证已通过</span>
        有效期剩余 <strong id="dbmLeft" data-left="<?= (int)$guardSt['left'] ?>">--:--</strong>
        <span class="dbm-note">（到点自动失效，需重新输入登录密码与安全码）</span>
        <span style="margin-left:10px">
            <a href="<?= dbm_url(['act' => 'security']) ?>">安全设置</a>
            <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" style="display:inline"
                  onsubmit="return confirm('确认立即锁定？锁定后需要重新验证才能进入数据库管理。');">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="lock">
                <button type="submit" class="small gray" style="margin-left:6px">立即锁定</button>
            </form>
        </span>
    </div>

    <div class="dbm-tabs">
        <a href="<?= dbm_url(['act' => 'tables']) ?>" class="<?= $act === 'tables' ? 'on' : '' ?>">数据表清单</a>
        <a href="<?= dbm_url(['act' => 'glossary']) ?>" class="<?= $act === 'glossary' ? 'on' : '' ?>">字段中文速查</a>
        <a href="<?= dbm_url(['act' => 'sql']) ?>" class="<?= $act === 'sql' ? 'on' : '' ?>">SQL 控制台</a>
        <a href="<?= dbm_url(['act' => 'history']) ?>" class="<?= $act === 'history' ? 'on' : '' ?>">操作记录与回滚</a>
        <a href="<?= dbm_url(['act' => 'reset']) ?>" class="<?= $act === 'reset' ? 'on' : '' ?>">单表重置</a>
        <a href="<?= dbm_url(['act' => 'security']) ?>" class="<?= $act === 'security' ? 'on' : '' ?>">安全设置</a>
        <a href="<?= site_url('admin/backup.php') ?>">数据库备份</a>
        <?php if ($t !== ''): ?>
            &nbsp;|&nbsp;
            <a href="<?= $linkView($t) ?>" class="<?= $act === 'view' ? 'on' : '' ?>">浏览数据</a>
            <a href="<?= $linkStruct($t) ?>" class="<?= $act === 'structure' ? 'on' : '' ?>">表结构</a>
            <a href="<?= dbm_url(['act' => 'new', 'table' => $t]) ?>" class="<?= $act === 'new' ? 'on' : '' ?>">新增记录</a>
        <?php endif; ?>
    </div>

    <?php if ($t !== ''): ?>
        <div class="msg info mt8">
            <strong>「<?= xclean($t) ?>」<?= xclean(dbm_tbl_label($t)) ?></strong>
            <?php $tDesc = dbm_tbl_desc($t); ?>
            <?php if ($tDesc !== ''): ?><br><?= xclean($tDesc) ?><?php endif; ?>
        </div>
        <?php if (isset($TBL_NOTE[$t])): ?>
            <div class="msg warn mt8"><strong>操作注意：</strong><?= xclean($TBL_NOTE[$t]) ?></div>
        <?php endif; ?>
        <?php $mods = dbm_tbl_modules($t); ?>
        <?php if ($mods): ?>
            <div class="rel mt8">
                <b>改这张表会影响：</b>
                <?php foreach ($mods as $m): ?>
                    <a href="<?= $m['url'] ?>" title="<?= xclean($m['note']) ?>"><?= xclean($m['label']) ?> ↗</a>
                <?php endforeach; ?>
                <span style="color:#999;font-size:12px">（点进去核对效果，改错了可在「操作记录与回滚」里撤销）</span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php /* ==================== 1. 数据表清单 ==================== */ ?>
<?php if ($act === 'tables'): ?>
<div class="card">
    <h2>数据表清单（共 <?= count($tables) ?> 张）</h2>
    <div class="dbm-bar">
        <input type="text" id="tblFilter" placeholder="输入表名 / 中文名 / 说明关键词筛选…" oninput="filterTables(this.value)">
    </div>
    <div class="table-wrap"><table class="grid" id="tblTable">
        <tr>
            <th style="width:46px">#</th>
            <th style="width:190px">表名</th>
            <th>中文名称 / 业务说明</th>
            <th style="width:76px">字段数</th>
            <th style="width:96px">记录数</th>
            <th style="width:190px">操作</th>
        </tr>
        <?php foreach ($tables as $i => $tb): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td class="dbm-tbl-list">
                    <a href="<?= $linkView($tb) ?>"><?= xclean($tb) ?></a>
                    <?php if (isset($TBL_NOTE[$tb])): ?><br><span class="badge blue">有业务规则</span><?php endif; ?>
                </td>
                <td>
                    <strong><?= xclean(dbm_tbl_label($tb) !== '' ? dbm_tbl_label($tb) : '未登记中文名') ?></strong>
                    <?php $d = dbm_tbl_desc($tb); ?>
                    <?php if ($d !== ''): ?><div class="dbm-note"><?= xclean($d) ?></div><?php endif; ?>
                </td>
                <td><?= count(dbm_cols($pdo, $tb)) ?></td>
                <td><?= number_format(dbm_count($pdo, $tb)) ?></td>
                <td>
                    <a href="<?= $linkView($tb) ?>" class="btn small">浏览数据</a>
                    <a href="<?= $linkStruct($tb) ?>" class="btn small gray">表结构</a>
                    <?php foreach (dbm_tbl_modules($tb) as $i2 => $m2): ?>
                        <?php if ($i2 === 0): ?>
                            <a href="<?= $m2['url'] ?>" title="<?= xclean($m2['note']) ?>" class="btn small gray"><?= xclean($m2['label']) ?> ↗</a>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?php $mst = dbm_meta_stats($pdo); ?>
    <div class="dbm-note mt8">
        说明：记录数为实时统计（COUNT(*)）；「有业务规则」表示该表受触发器或业务约束保护。
        中文备注来源：<strong>db/init.sql 表/字段注释自动解析</strong>（<?= $mst['f_has'] ?>/<?= $mst['f_total'] ?> 个字段有备注）+
        <code>admin/db_admin_meta.php</code> 人工补充。表名中文 <?= $mst['tbl_has'] ?>/<?= $mst['tbl_total'] ?><?= $mst['tbl_has'] >= $mst['tbl_total'] ? '（已全部登记）' : '' ?>。
        <?php if ($mst['tbl_has'] < $mst['tbl_total']): ?>
            <br>未登记中文名的表：<?= xclean(implode('、', array_diff($tables, array_keys(array_filter(dbm_meta(), function ($v) { return $v['label'] !== ''; }))))) ?>
        <?php endif; ?>
        <?php if ($mst['missing']): ?>
            <br><span class="hl-red">未登记备注的字段（可在 admin/db_admin_meta.php 补充）：</span><?= xclean(implode('、', $mst['missing'])) ?>
        <?php endif; ?>
    </div>
</div>
<script>
function filterTables(v) {
    v = (v || '').toLowerCase();
    var rows = document.querySelectorAll('#tblTable tr');
    for (var i = 1; i < rows.length; i++) {
        // 整行匹配：表名、中文名、业务说明任一命中即显示
        var txt = (rows[i].innerText || '').toLowerCase();
        rows[i].style.display = (v === '' || txt.indexOf(v) >= 0) ? '' : 'none';
    }
}
</script>

<?php /* ==================== 2. 表结构 ==================== */ ?>
<?php elseif ($act === 'structure'): ?>
<div class="card">
    <h2>表结构 · <?= xclean($t) ?><?= dbm_tbl_label($t) !== '' ? '（' . xclean(dbm_tbl_label($t)) . '）' : '' ?></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:40px">#</th><th style="width:170px">字段名</th><th>中文备注</th><th style="width:110px">类型</th><th style="width:80px">非空</th><th style="width:64px">主键</th><th style="width:110px">默认值</th></tr>
        <?php foreach ($cols as $c): $note = dbm_field_note($t, $c['name']); ?>
            <tr>
                <td><?= (int)$c['cid'] + 1 ?></td>
                <td>
                    <?php if ((int)$c['pk'] === 1): ?><span class="dbm-pk">🔑 </span><?php endif; ?>
                    <span style="font-family:Consolas,monospace"><?= xclean($c['name']) ?></span>
                </td>
                <td>
                    <?= $note !== '' ? xclean($note) : '<span class="hl-red">未登记（可在 admin/db_admin_meta.php 补充）</span>' ?>
                </td>
                <td><?= xclean($c['type'] !== '' ? $c['type'] : '（无类型）') ?></td>
                <td><?= (int)$c['notnull'] === 1 ? '<span class="badge red">NOT NULL</span>' : '<span class="badge gray">可空</span>' ?></td>
                <td><?= (int)$c['pk'] === 1 ? '<span class="badge green">是</span>' : '—' ?></td>
                <td><?= $c['dflt_value'] === null ? '<span class="dbm-null">NULL</span>' : xclean($c['dflt_value']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>

    <h2 class="mt16">索引（<?= count($idxList) ?>）</h2>
    <?php if (!$idxList): ?>
        <div class="dbm-note">该表没有显式索引</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th>索引名</th><th style="width:110px">唯一</th><th style="width:110px">来源</th><th>包含字段</th></tr>
            <?php foreach ($idxList as $ix): ?>
                <tr>
                    <td style="font-family:Consolas,monospace"><?= xclean($ix['name']) ?></td>
                    <td><?= (int)$ix['unique'] === 1 ? '<span class="badge green">唯一</span>' : '—' ?></td>
                    <td><?= xclean($ix['origin'] ?? '') ?></td>
                    <td><?= xclean(implode(', ', array_column($ix['cols'], 'name'))) ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>

    <h2 class="mt16">外键（<?= count($fkList) ?>）</h2>
    <?php if (!$fkList): ?>
        <div class="dbm-note">该表没有外键约束</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:40px">#</th><th>本表字段</th><th>关联表</th><th>关联字段</th><th style="width:110px">删除动作</th><th style="width:110px">更新动作</th></tr>
            <?php foreach ($fkList as $k => $fk): ?>
                <tr>
                    <td><?= $k + 1 ?></td>
                    <td style="font-family:Consolas,monospace"><?= xclean($fk['from']) ?></td>
                    <td style="font-family:Consolas,monospace"><a href="<?= $linkView($fk['table']) ?>"><?= xclean($fk['table']) ?></a></td>
                    <td style="font-family:Consolas,monospace"><?= xclean($fk['to']) ?></td>
                    <td><?= xclean($fk['on_delete']) ?></td>
                    <td><?= xclean($fk['on_update']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>

    <?php if ($triggerList): ?>
        <h2 class="mt16">触发器（<?= count($triggerList) ?>）：本表数据变动会被自动联动处理</h2>
        <?php foreach ($triggerList as $tg): ?>
            <div class="msg info mt8"><strong><?= xclean($tg['name']) ?></strong></div>
            <div class="dbm-code"><?= xclean($tg['sql']) ?></div>
        <?php endforeach; ?>
    <?php endif; ?>

    <h2 class="mt16">建表语句</h2>
    <div class="dbm-code"><?= xclean($createSql) ?></div>

    <div class="btnbar mt16">
        <a href="<?= $linkView($t) ?>" class="btn">浏览数据</a>
        <a href="<?= dbm_url(['act' => 'new', 'table' => $t]) ?>" class="btn green">新增记录</a>
    </div>
</div>

<?php /* ==================== 3. 数据浏览 ==================== */ ?>
<?php elseif ($act === 'view'): ?>
<div class="card">
    <h2>浏览数据 · <?= xclean($t) ?>（共 <?= number_format($total) ?> 条）</h2>

    <form method="get" class="dbm-bar">
        <input type="hidden" name="act" value="view">
        <input type="hidden" name="table" value="<?= xclean($t) ?>">
        <input type="text" name="kw" value="<?= xclean($kw) ?>" placeholder="输入关键字，全字段模糊搜索">
        <select name="size">
            <?php foreach ([20, 50, 100, 200] as $s): ?>
                <option value="<?= $s ?>" <?= $size === $s ? 'selected' : '' ?>>每页 <?= $s ?> 条</option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">搜索</button>
        <?php if ($kw !== ''): ?>
            <a href="<?= $linkView($t) ?>" class="btn small gray">清空搜索</a>
        <?php endif; ?>
        <a href="<?= site_url('admin/db_admin_do.php?act=export&table=' . urlencode($t) . '&csrf_token=' . csrf_token()) ?>" class="btn small gray">导出 CSV</a>
        <a href="<?= dbm_url(['act' => 'new', 'table' => $t]) ?>" class="btn small green">新增记录</a>
        <a href="<?= $linkStruct($t) ?>" class="btn small gray">表结构</a>
    </form>

    <form method="post" action="<?= site_url('admin/db_admin_do.php') ?>" id="listForm"
          onsubmit="return delChecked();">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="delete">
        <input type="hidden" name="table" value="<?= xclean($t) ?>">
        <div class="table-wrap"><table class="grid">
            <tr>
                <th style="width:36px"><input type="checkbox" onclick="checkAll(this)"></th>
                <th style="width:70px">rowid</th>
                <?php foreach ($cols as $c): $note = dbm_field_note($t, $c['name']); ?>
                    <th>
                        <a href="<?= dbm_url(['act' => 'view', 'table' => $t, 'kw' => $kw, 'size' => $size, 'order' => $c['name'], 'dir' => ($order === $c['name'] && $dir === 'ASC') ? 'DESC' : 'ASC']) ?>"
                           style="color:inherit">
                            <?= xclean($c['name']) ?>
                            <?= (int)$c['pk'] === 1 ? '🔑' : '' ?>
                            <?= $order === $c['name'] ? ($dir === 'ASC' ? '▲' : '▼') : '' ?>
                        </a>
                        <div class="dbm-note" style="font-weight:normal" title="<?= xclean($note) ?>">
                            <?= $note !== '' ? xclean(dbm_short($note, 16)) : '未登记' ?>
                        </div>
                        <?php if (isset($fkMap[$c['name']])): $fk = $fkMap[$c['name']]; ?>
                            <div class="dbm-note" style="font-weight:normal"
                                 title="外键：本列存的是 <?= xclean($fk['table']) ?>.<?= xclean($fk['to']) ?>，单元格显示对应记录名并可点击跳转">
                                <span class="dbm-fk">🔗 <?= xclean($fk['table']) ?></span>
                            </div>
                        <?php endif; ?>
                    </th>
                <?php endforeach; ?>
                <th style="width:120px">操作</th>
            </tr>
            <?php if (!$list): ?>
                <tr><td colspan="<?= count($cols) + 3 ?>" style="text-align:center;color:#999">没有匹配的记录</td></tr>
            <?php else: foreach ($list as $r): $rid = (int)$r['__rid__']; ?>
                <?php
                // 供「删除前确认」用的行摘要（取前 4 个非空字段）
                $brief = [];
                foreach ($cols as $bc) {
                    $bv = $r[$bc['name']] ?? null;
                    if ($bv === null || (string)$bv === '') continue;
                    $brief[] = $bc['name'] . '=' . dbm_short($bv, 30);
                    if (count($brief) >= 4) break;
                }
                ?>
                <tr data-rid="<?= $rid ?>" data-brief="<?= xclean(implode('，', $brief)) ?>">
                    <td><input type="checkbox" name="rids[]" value="<?= $rid ?>"></td>
                    <td><?= $rid ?></td>
                    <?php foreach ($cols as $c): $v = $r[$c['name']] ?? null; ?>
                        <td>
                            <?php if ($v === null): ?>
                                <span class="dbm-null">NULL</span>
                            <?php elseif ((string)$v === ''): ?>
                                <span class="dbm-empty">（空）</span>
                            <?php else: ?>
                                <?php $fkt = dbm_fk_render($fkLabels, $c['name'], $v); ?>
                                <?php if ($fkt !== ''): ?>
                                    <span title="<?= xclean(dbm_short($v, 200)) ?>"><?= $fkt ?></span>
                                <?php else: ?>
                                    <span title="<?= xclean(dbm_short($v, 500)) ?>"><?= xclean(dbm_short($v, 40)) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td>
                        <a href="<?= dbm_url(['act' => 'edit', 'table' => $t, 'rowid' => $rid]) ?>" class="btn small">编辑</a>
                        <button class="small red" type="button" onclick="return delOne(<?= $rid ?>);">删除</button>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>

        <?php if ($list): ?>
            <div class="btnbar">
                <button type="submit" class="small red">批量删除选中行</button>
                <span class="dbm-note">共 <?= number_format($total) ?> 条记录，第 <?= $page ?> / <?= $pages ?> 页</span>
            </div>
        <?php endif; ?>
    </form>

    <?php if ($pages > 1): ?>
        <div class="dbm-pager mt8">
            <?php
            $base = ['act' => 'view', 'table' => $t, 'kw' => $kw, 'size' => $size, 'order' => $order, 'dir' => $dir];
            $mk = function (int $p) use ($base) { return dbm_url($base + ['page' => $p]); };
            ?>
            <?php if ($page > 1): ?>
                <a href="<?= $mk(1) ?>">首页</a><a href="<?= $mk($page - 1) ?>">上一页</a>
            <?php endif; ?>
            <?php
            $from = max(1, $page - 3); $to = min($pages, $page + 3);
            for ($p = $from; $p <= $to; $p++):
                if ($p === $page): ?>
                    <span class="cur"><?= $p ?></span>
                <?php else: ?>
                    <a href="<?= $mk($p) ?>"><?= $p ?></a>
                <?php endif;
            endfor;
            if ($page < $pages): ?>
                <a href="<?= $mk($page + 1) ?>">下一页</a><a href="<?= $mk($pages) ?>">末页</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<script>
function checkAll(box) {
    var boxes = document.querySelectorAll('#listForm input[name="rids[]"]');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = box.checked;
}
// 取某行的字段摘要（删除前让用户看清将要删掉什么）
function rowBrief(rid) {
    var tr = document.querySelector('#listForm tr[data-rid="' + rid + '"]');
    return tr ? (tr.getAttribute('data-brief') || '') : '';
}
// 单行删除：先显示该行内容，再提交（form.submit 不会再次触发 onsubmit，无需担心二次确认）
function delOne(rid) {
    var b = rowBrief(rid);
    if (!confirm('确认删除 rowid=' + rid + ' 的记录？\n\n将删除的内容：\n  ' + (b || '（无摘要）')
        + '\n\n删除前会自动备份数据库，并记录一条可回滚快照。')) return false;
    var f = document.getElementById('listForm');
    var boxes = f.querySelectorAll('input[name="rids[]"]');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = (boxes[i].value === String(rid));
    f.submit();
    return false;
}
// 批量删除：逐条列出将被删除的记录
function delChecked() {
    var f = document.getElementById('listForm');
    if (!f) return true;
    var boxes = f.querySelectorAll('input[name="rids[]"]'), sel = [];
    for (var i = 0; i < boxes.length; i++) if (boxes[i].checked) sel.push(boxes[i].value);
    if (!sel.length) { alert('请先勾选要删除的记录'); return false; }

    var lines = [];
    for (var j = 0; j < sel.length && j < 8; j++) {
        lines.push('  rowid=' + sel[j] + '  ' + (rowBrief(sel[j]) || ''));
    }
    if (sel.length > 8) lines.push('  …其余 ' + (sel.length - 8) + ' 条略');
    return confirm('确认删除选中的 ' + sel.length + ' 条记录？\n\n' + lines.join('\n')
        + '\n\n删除前会自动备份数据库，并记录一条可回滚快照。删除后触发器会联动重算相关业务数据。');
}
</script>

<?php /* ==================== 4. 行编辑 / 新增 ==================== */ ?>
<?php elseif ($act === 'edit' || $act === 'new'): ?>
<div class="card">
    <h2><?= $isNew ? '新增记录' : '编辑记录' ?> · <?= xclean($t) ?><?= $isNew ? '' : ' · rowid=' . $rowid ?></h2>
    <div class="dbm-note mb8">
        提示：留空且可空的字段将写入 NULL（或使用默认值）；数字字段请填纯数字。
        <?= $isNew ? '主键（auto increment）留空即可自动编号。' : '主键字段不允许在编辑时修改。' ?>
    </div>
    <form method="post" action="<?= site_url('admin/db_admin_do.php') ?>"
          onsubmit="return diffSubmit(this, <?= $isNew ? 'true' : 'false' ?>);">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save">
        <input type="hidden" name="table" value="<?= xclean($t) ?>">
        <input type="hidden" name="rowid" value="<?= $isNew ? 0 : $rowid ?>">
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:230px">字段</th><th style="width:150px">类型 / 约束</th><th>值</th><th style="width:90px">设为 NULL</th></tr>
            <?php foreach ($cols as $c):
                $n     = $c['name'];
                $isPk  = ((int)$c['pk'] === 1);
                $readOnly = ($isPk && !$isNew);
                $cur   = $isNew ? ($c['dflt_value'] !== null ? trim((string)$c['dflt_value'], "'") : '') : ($row[$n] ?? '');
                $tyU   = strtoupper((string)$c['type']);
                $isTextArea = (strpos($tyU, 'TEXT') !== false || $tyU === '')
                              && preg_match('/desc|content|intro|remark|reason|reply|note|detail|sval|slogan|title/i', $n);
                ?>
                <tr>
                    <td>
                        <?= $isPk ? '<span class="dbm-pk">🔑 </span>' : '' ?>
                        <span style="font-family:Consolas,monospace"><?= xclean($n) ?></span>
                        <?php $fnote = dbm_field_note($t, $n); ?>
                        <div class="dbm-note" title="<?= xclean($fnote) ?>"><?= $fnote !== '' ? xclean(dbm_short($fnote, 24)) : '未登记备注' ?></div>
                    </td>
                    <td>
                        <?= xclean($c['type'] !== '' ? $c['type'] : '（无类型）') ?>
                        <?= (int)$c['notnull'] === 1 ? ' <span class="badge red">NOT NULL</span>' : '' ?>
                        <?= $isPk ? ' <span class="badge green">PK</span>' : '' ?>
                    </td>
                    <td>
                        <?php if ($readOnly): ?>
                            <span style="font-family:Consolas,monospace"><?= xclean((string)$cur) ?></span>
                            <span class="dbm-note">（主键不可修改）</span>
                        <?php elseif ($isTextArea): ?>
                            <textarea name="f[<?= xclean($n) ?>]" data-orig="<?= xclean(json_encode((string)$cur, JSON_UNESCAPED_UNICODE)) ?>" style="min-height:70px"><?= xclean((string)$cur) ?></textarea>
                        <?php else: ?>
                            <input type="text" name="f[<?= xclean($n) ?>]" value="<?= xclean((string)$cur) ?>"
                                   data-orig="<?= xclean(json_encode((string)$cur, JSON_UNESCAPED_UNICODE)) ?>"
                                   placeholder="<?= (int)$c['notnull'] === 1 ? '必填' : '可留空' ?>">
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!$readOnly && (int)$c['notnull'] === 0): ?>
                            <input type="checkbox" name="nul[<?= xclean($n) ?>]" value="1" style="width:auto"
                                   <?= (!$isNew && ($row[$n] ?? null) === null) ? 'checked' : '' ?>>
                        <?php else: ?>
                            <span class="dbm-note">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <div class="btnbar">
            <button type="submit">保存</button>
            <a href="<?= $linkView($t) ?>" class="btn gray">返回列表</a>
        </div>
    </form>
</div>
<script>
// 值截断，用于 diff 提示里展示
function dbmCut(v) {
    v = (v === null || v === undefined) ? '' : String(v);
    if (v === '') return '（空）';
    v = v.replace(/\s+/g, ' ');
    return v.length > 60 ? v.slice(0, 60) + '…' : v;
}
// 保存前列出「旧值 → 新值」，让改动一目了然（新增模式只做普通确认）
function diffSubmit(f, isNew) {
    if (isNew) {
        return confirm('确认新增该记录？\n\n保存前会自动备份数据库，并记录一条可回滚快照。');
    }
    var rows = [], els = f.querySelectorAll('[data-orig]');

    for (var i = 0; i < els.length; i++) {
        var el = els[i];
        var m = (el.getAttribute('name') || '').match(/^f\[(.+)\]$/);
        if (!m) continue;
        var name = m[1];

        var oldV = '';
        try { oldV = JSON.parse(el.getAttribute('data-orig') || '""'); } catch (e) { oldV = ''; }
        oldV = (oldV === null) ? '' : String(oldV);

        var nul    = f.querySelector('input[name="nul[' + name + ']"]');
        var toNull = !!(nul && nul.checked);

        if (toNull ? (oldV === '') : (oldV === String(el.value))) continue;   // 无实际变化
        rows.push('  ' + name + '：' + dbmCut(oldV) + '  →  ' + (toNull ? 'NULL' : dbmCut(el.value)));
    }

    if (!rows.length) {
        return confirm('没有检测到任何字段变化。\n\n仍要提交保存吗？');
    }
    return confirm('确认保存以下 ' + rows.length + ' 处修改？\n\n' + rows.join('\n')
        + '\n\n保存前会自动备份数据库，并记录一条可回滚快照。');
}
</script>

<?php /* ==================== 5. 字段中文速查 ==================== */ ?>
<?php elseif ($act === 'glossary'): ?>
<div class="card">
    <h2>字段中文速查（全库 <?= count($tables) ?> 张表）</h2>
    <div class="msg info">
        写 SQL 或排查数据时对照使用：英文表名/字段名 → 系统中对应的中文含义。
        备注来源为 <code>db/init.sql</code> 的字段注释（自动解析）+ <code>admin/db_admin_meta.php</code> 的人工补充。
    </div>
    <div class="btnbar">
        <button type="button" class="small gray" onclick="toggleAllDetails(true)">全部展开</button>
        <button type="button" class="small gray" onclick="toggleAllDetails(false)">全部折叠</button>
    </div>
    <?php foreach ($tables as $tb): $tcols = dbm_cols($pdo, $tb); ?>
        <details class="dbm-tbl">
            <summary>
                <strong><?= xclean(dbm_tbl_label($tb) !== '' ? dbm_tbl_label($tb) : '未登记中文名') ?></strong>
                <span style="font-family:Consolas,monospace">（<?= xclean($tb) ?>）</span>
                <span class="dbm-note"><?= count($tcols) ?> 个字段 · <?= number_format(dbm_count($pdo, $tb)) ?> 条记录</span>
            </summary>
            <?php $d = dbm_tbl_desc($tb); ?>
            <?php if ($d !== ''): ?><div class="dbm-note" style="margin:8px 10px 0"><?= xclean($d) ?></div><?php endif; ?>
            <div class="table-wrap" style="margin:8px"><table class="grid">
                <tr><th style="width:190px">字段名</th><th>中文备注</th><th style="width:110px">类型</th><th style="width:90px">主键</th></tr>
                <?php foreach ($tcols as $c): $note = dbm_field_note($tb, $c['name']); ?>
                    <tr>
                        <td style="font-family:Consolas,monospace">
                            <?= (int)$c['pk'] === 1 ? '<span class="dbm-pk">🔑 </span>' : '' ?><?= xclean($c['name']) ?>
                        </td>
                        <td><?= $note !== '' ? xclean($note) : '<span class="hl-red">未登记备注</span>' ?></td>
                        <td><?= xclean($c['type'] !== '' ? $c['type'] : '（无类型）') ?></td>
                        <td><?= (int)$c['pk'] === 1 ? '<span class="badge green">是</span>' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
            </table></div>
            <div style="margin:0 10px 10px">
                <a href="<?= $linkView($tb) ?>" class="btn small">浏览数据</a>
                <a href="<?= $linkStruct($tb) ?>" class="btn small gray">表结构</a>
            </div>
        </details>
    <?php endforeach; ?>
</div>
<script>
function toggleAllDetails(open) {
    var els = document.querySelectorAll('.dbm-tbl');
    for (var i = 0; i < els.length; i++) els[i].open = open;
}
</script>

<?php /* ==================== 5.5 单表完全重置（调试模式） ==================== */ ?>
<?php elseif ($act === 'reset'): ?>
<?php
$resetOn = debug_mode_enabled();
$resetWhitelist = debug_reset_whitelist();
$resetMsg = (string)($_GET['msg'] ?? '');
$resetDone = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_GET['done'] ?? ''));
?>
<div class="card">
    <h2>单表完全重置</h2>

    <?php if ($resetMsg === 'mode_ok'): ?>
        <div class="msg ok mt8">调试模式开关已更新</div>
    <?php endif; ?>

    <?php /* 调试模式开关：直接放在本页，无需跳转系统模式 */ ?>
    <div class="msg info" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
        <span>调试模式：</span>
        <strong style="color:<?= $resetOn ? '#d93026' : '#646a73' ?>"><?= $resetOn ? '已开启' : '已关闭' ?></strong>
        <form method="post" action="<?= site_url('admin/system_mode_do.php') ?>" style="display:inline;margin:0"
              onsubmit="return confirm('确认<?= $resetOn ? '关闭' : '开启' ?>调试模式？');">
            <?= csrf_field() ?>
            <input type="hidden" name="mode" value="debug">
            <input type="hidden" name="value" value="<?= $resetOn ? '0' : '1' ?>">
            <input type="hidden" name="back" value="db_admin">
            <button type="submit" class="btn small <?= $resetOn ? 'gray' : 'red' ?>"><?= $resetOn ? '关闭调试模式' : '开启调试模式' ?></button>
        </form>
        <span class="dbm-note" style="flex:1;min-width:180px">重置功能受调试模式保护；关闭后所有重置入口失效。</span>
    </div>

    <?php if (!$resetOn): ?>
        <div class="msg warn mt8">
            注意：调试模式未开启，下方重置操作不可用。点上方「开启调试模式」即可在本页启用。
        </div>
    <?php else: ?>
        <div class="msg err">
            <b>危险操作：</b>重置会<b>永久清空</b>该表全部数据，并把自增 ID 归零（下一条从 1 开始），<b>不可撤销</b>。
            执行前系统会先自动全库备份（见「操作记录与回滚」）。核心系统表（用户、配置、同步队列、日志等）已禁止重置。
        </div>

        <?php if ($resetMsg === 'reset_ok'): ?>
            <div class="msg ok mt8">已完全重置数据表：<?= xclean($resetDone) ?>（数据清空，ID 从 1 重新开始）</div>
        <?php elseif ($resetMsg === 'reset_err'): ?>
            <div class="msg err mt8">重置失败，请查看操作日志</div>
        <?php elseif ($resetMsg === 'confirm_err'): ?>
            <div class="msg warn mt8">⚠ 二次确认未通过，请输入完整表名</div>
        <?php endif; ?>

        <div class="dbm-bar mt8">
            <input type="text" id="resetFilter" placeholder="筛选表名 / 说明…" oninput="filterReset(this.value)">
            <span class="dbm-note">仅白名单内的业务表可重置</span>
        </div>

        <div class="table-wrap"><table class="grid" id="resetTable">
            <tr>
                <th style="width:190px">表名</th>
                <th>说明</th>
                <th style="width:80px">记录数</th>
                <th style="width:220px">被引用（重置后建议一并处理）</th>
                <th style="width:90px">操作</th>
            </tr>
            <?php foreach ($resetWhitelist as $tb => $label): ?>
                <?php
                try { $cnt = dbm_count($pdo, $tb); } catch (Throwable $e) { $cnt = -1; }
                $refs = debug_referenced_by($pdo, $tb);
                ?>
                <tr>
                    <td class="dbm-tbl-list"><code><?= xclean($tb) ?></code></td>
                    <td><?= xclean($label) ?></td>
                    <td><?= $cnt >= 0 ? number_format($cnt) : '—' ?></td>
                    <td class="dbm-note">
                        <?php if ($refs): ?>
                            <?php foreach ($refs as $rf): ?>
                                <span class="badge gray" title="该表引用了本表数据"><?= xclean($rf) ?></span>
                            <?php endforeach; ?>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td>
                        <button type="button" class="btn small red"
                                onclick="askReset('<?= xclean($tb) ?>','<?= xclean($label) ?>')">重置</button>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>

        <div class="msg info mt8">
            <b>禁止重置的核心表：</b>users（管理员账号）、web_setting（全站配置）、lesson_log（课时流水）、operation_log（操作日志）、
            login_guard（登录限流）、sync_*（云端同步）、sqlite_*（SQLite 内部表）。<br>
            每次重置都会写入操作日志，含操作人、时间、表名、清空行数及残留引用提示。
        </div>

        <script>
        function filterReset(kw) {
            kw = (kw || '').toLowerCase();
            var rows = document.querySelectorAll('#resetTable tr');
            for (var i = 1; i < rows.length; i++) {
                rows[i].style.display = rows[i].textContent.toLowerCase().indexOf(kw) >= 0 ? '' : 'none';
            }
        }
        function askReset(table, label) {
            var input = prompt(
                '即将完全重置「' + label + '」(' + table + ')\n' +
                '全部数据会被清空，ID 从 1 重新开始，且不可撤销。\n\n' +
                '请输入表名 ' + table + ' 以确认：'
            );
            if (input === null) return;
            if (input.trim() !== table) { alert('表名不正确，已取消'); return; }
            var f = document.createElement('form');
            f.method = 'POST';
            f.action = <?= json_encode(site_url('admin/debug_tools_do.php'), JSON_UNESCAPED_SLASHES) ?>;
            var a = document.createElement('input'); a.type='hidden'; a.name='csrf_token';
            a.value = <?= json_encode(csrf_token(), JSON_UNESCAPED_SLASHES) ?>; f.appendChild(a);
            var b = document.createElement('input'); b.type='hidden'; b.name='table'; b.value=table; f.appendChild(b);
            var c = document.createElement('input'); c.type='hidden'; c.name='confirm_table'; c.value=input.trim(); f.appendChild(c);
            var d = document.createElement('input'); d.type='hidden'; d.name='back'; d.value='db_admin'; f.appendChild(d);
            document.body.appendChild(f); f.submit();
        }
        </script>
    <?php endif; ?>
</div>

<?php /* ==================== 6. SQL 控制台 ==================== */ ?>
<?php elseif ($act === 'sql'): ?>
<div class="card">
    <h2>SQL 控制台</h2>
    <div class="msg warn">
        可直接执行任意 SQLite 语句：<code>SELECT</code> 会以表格返回结果；<code>INSERT / UPDATE / DELETE</code> 等写操作会先自动备份，再返回影响行数。
        危险语句（DROP、无 WHERE 的 DELETE/UPDATE 等）需要二次确认。
        不确定字段含义时，可先看 <a href="<?= dbm_url(['act' => 'glossary']) ?>">字段中文速查</a>。
    </div>

    <?php if ($sqlBak !== ''): ?>
        <div class="msg ok">执行前已自动备份数据库：<strong><?= xclean($sqlBak) ?></strong>（位于 db/bak/ 目录）</div>
    <?php endif; ?>
    <?php if ($sqlError !== ''): ?>
        <div class="msg err"><?= xclean($sqlError) ?></div>
    <?php endif; ?>
    <?php if ($sqlAffected !== null): ?>
        <div class="msg ok">执行成功，影响 <?= (int)$sqlAffected ?> 行。</div>
    <?php endif; ?>

    <form method="post" action="<?= dbm_url(['act' => 'sql']) ?>" onsubmit="return sqlSubmit(this);">
        <?= csrf_field() ?>
        <input type="hidden" name="danger_ok" value="">
        <textarea name="sql" class="dbm-sql" placeholder="SELECT * FROM student LIMIT 10;"><?= xclean($sqlText) ?></textarea>
        <div class="btnbar">
            <button type="submit">执行 SQL</button>
            <button type="button" class="small gray" onclick="quick('')">清空</button>
            <span class="dbm-note">在编辑框内按 Ctrl + Enter 可直接执行</span>
        </div>
    </form>

    <?php $sqlStore = dbm_sql_store(); ?>

    <h2 class="mt16">常用查询（点击填入编辑器）</h2>
    <div class="dbm-presets">
        <?php foreach (dbm_sql_presets() as $pname => $psql): ?>
            <button type="button" class="small gray"
                    onclick="quick(<?= xclean(json_encode($psql, JSON_UNESCAPED_UNICODE)) ?>)"><?= xclean($pname) ?></button>
        <?php endforeach; ?>
    </div>

    <?php if ($sqlStore['favs']): ?>
        <h2 class="mt16">收藏的语句（<?= count($sqlStore['favs']) ?>）</h2>
        <div class="dbm-presets">
            <?php foreach ($sqlStore['favs'] as $f): $fSql = (string)$f['sql']; ?>
                <span class="dbm-fav">
                    <button type="button" class="small"
                            title="<?= xclean(dbm_short($fSql, 200)) ?>"
                            onclick="quick(<?= xclean(json_encode($fSql, JSON_UNESCAPED_UNICODE)) ?>)"><?= xclean((string)$f['name']) ?></button>
                    <form method="post" action="<?= dbm_url(['act' => 'sql']) ?>" style="display:inline"
                          onsubmit="return confirm('确认删除这个收藏？');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="fav_act" value="del">
                        <input type="hidden" name="fav_sql" value="<?= xclean($fSql) ?>">
                        <button type="submit" class="small gray" title="删除该收藏">×</button>
                    </form>
                </span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($sqlStore['history']): ?>
        <h2 class="mt16">执行历史（最近 <?= count($sqlStore['history']) ?> 条）</h2>
        <div class="table-wrap"><table class="grid">
            <tr>
                <th style="width:150px">时间</th><th>语句</th>
                <th style="width:72px">结果</th><th style="width:76px">行数</th>
                <th style="width:72px">耗时</th><th style="width:160px">操作</th>
            </tr>
            <?php foreach ($sqlStore['history'] as $h): $hSql = (string)$h['sql']; ?>
                <tr>
                    <td class="dbm-note"><?= xclean((string)($h['time'] ?? '')) ?></td>
                    <td style="font-family:Consolas,monospace;font-size:12px"
                        title="<?= xclean(dbm_short($hSql, 400)) ?>"><?= xclean(dbm_short($hSql, 70)) ?></td>
                    <td><?= ($h['status'] ?? '') === 'ok'
                            ? '<span class="badge green">成功</span>'
                            : '<span class="badge red">失败</span>' ?></td>
                    <td><?= ($h['rows'] === null) ? '—' : (int)$h['rows'] ?></td>
                    <td class="dbm-note"><?= (float)($h['ms'] ?? 0) ?> ms</td>
                    <td>
                        <button type="button" class="small"
                                onclick="quick(<?= xclean(json_encode($hSql, JSON_UNESCAPED_UNICODE)) ?>)">填入</button>
                        <form method="post" action="<?= dbm_url(['act' => 'sql']) ?>" style="display:inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="fav_act" value="toggle">
                            <input type="hidden" name="fav_sql" value="<?= xclean($hSql) ?>">
                            <button type="submit" class="small gray"><?= dbm_sql_is_fav($sqlStore, $hSql) ? '取消收藏' : '收藏' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <div class="dbm-note mt8">历史与收藏保存在 <code>db/dbm_sql.json</code>，与数据库文件分离，回滚数据库不会丢失。</div>
    <?php endif; ?>

    <?php if ($sqlResult !== null): ?>
        <h2 class="mt16">查询结果（<?= count($sqlResult) ?> 行）</h2>
        <?php if (!$sqlResult): ?>
            <div class="msg info">查询成功，但没有返回任何数据行</div>
        <?php else: ?>
            <div class="table-wrap"><table class="grid">
                <tr><?php foreach (array_keys($sqlResult[0]) as $c): ?><th><?= xclean((string)$c) ?></th><?php endforeach; ?></tr>
                <?php foreach (array_slice($sqlResult, 0, 300) as $r): ?>
                    <tr>
                        <?php foreach ($r as $v): ?>
                            <td>
                                <?php if ($v === null): ?><span class="dbm-null">NULL</span>
                                <?php elseif ((string)$v === ''): ?><span class="dbm-empty">（空）</span>
                                <?php else: ?><span title="<?= xclean(dbm_short($v, 500)) ?>"><?= xclean(dbm_short($v, 60)) ?></span><?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </table></div>
            <?php if (count($sqlResult) > 300): ?>
                <div class="msg warn">结果行数过多，此处仅显示前 300 行（共 <?= count($sqlResult) ?> 行）。请用 LIMIT 缩小范围。</div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <h2 class="mt16">最近自动备份（共 <?= dbm_backup_count() ?> 份，仅保留最近 30 份）</h2>
    <form method="post" action="<?= site_url('admin/db_admin_do.php') ?>" class="mb8"
          onsubmit="return confirm('确认立即生成一份完整的数据库备份？');">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="backup">
        <button type="submit" class="small">立即备份数据库</button>
        <span class="dbm-note" style="margin-left:8px">备份文件保存在 db/bak/，需要下载请到「数据库备份」页</span>
    </form>
    <?php $bks = dbm_backups(5); ?>
    <?php if (!$bks): ?>
        <div class="dbm-note">暂无自动备份（首次执行写操作后会自动生成）</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th>备份文件</th><th style="width:120px">大小</th><th style="width:180px">生成时间</th></tr>
            <?php foreach ($bks as $b): ?>
                <tr>
                    <td style="font-family:Consolas,monospace">db/bak/<?= xclean($b['name']) ?></td>
                    <td><?= number_format($b['size'] / 1024, 1) ?> KB</td>
                    <td><?= xclean($b['time']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <div class="dbm-note mt8">需要下载备份文件请到「数据库备份」页；备份目录已禁止通过 HTTP 直接访问。</div>
    <?php endif; ?>
</div>
<script>
function quick(sql) {
    var ta = document.querySelector('.dbm-sql');
    ta.value = sql;
    ta.focus();
}
function sqlSubmit(f) {
    var s = (f.sql.value || '').toUpperCase();
    var d = '';
    if (/\bDROP\b/.test(s))                                        d = '包含 DROP：将删除数据库对象（表/索引/触发器），数据不可恢复！';
    else if (/\bTRUNCATE\b/.test(s))                               d = '包含 TRUNCATE：将清空整表数据！';
    else if (/\bDELETE\s+FROM\b/.test(s) && !/\bWHERE\b/.test(s))   d = 'DELETE 没有 WHERE 条件：将清空整表数据！';
    else if (/\bUPDATE\b/.test(s) && /\bSET\b/.test(s) && !/\bWHERE\b/.test(s)) d = 'UPDATE 没有 WHERE 条件：将修改全表数据！';
    else if (/\bREPLACE\s+INTO\b/.test(s))                         d = 'REPLACE INTO：会先删除冲突行再插入，可能丢失原有数据。';
    else if (/\bALTER\s+TABLE\b/.test(s))                          d = '包含 ALTER TABLE：将修改表结构。';
    if (d) {
        if (!confirm('⚠ 危险操作警告\n\n' + d + '\n\n执行前会自动备份数据库，是否继续？')) return false;
        f.danger_ok.value = '1';
        return true;
    }
    if (!confirm('确认执行该 SQL？\n\n写操作会先自动备份数据库。')) return false;
    return true;
}
// Ctrl/Cmd + Enter 执行。
// 必须用 btn.click() 而不是 form.submit()：后者不会触发 onsubmit，
// 会绕过上面的危险语句确认，等于给了一条静默执行 DROP 的路子。
document.addEventListener('keydown', function (e) {
    if (!(e.ctrlKey || e.metaKey) || e.key !== 'Enter') return;
    var ta = document.querySelector('.dbm-sql');
    if (!ta || document.activeElement !== ta) return;
    var f = ta.closest('form');
    var btn = f ? f.querySelector('button[type="submit"]') : null;
    if (btn) { e.preventDefault(); btn.click(); }
});
</script>
<?php endif; ?>

<?php /* ==================== 7. 操作记录与回滚 ==================== */ ?>
<?php if ($act === 'history'): ?>
<?php $ops = dbm_ops_all(); $keepNames = dbm_ops_keep(); ?>
<div class="card">
    <h2>操作记录与回滚（共 <?= count($ops) ?> 条，仅保留最近 <?= DBM_OPS_MAX ?> 条）</h2>

    <div class="msg warn">
        <strong>回滚是「整库还原」，不是「只撤销这一步」。</strong>
        点击回滚会把整个数据库恢复到<b>该操作发生之前的那一刻</b>，那一刻之后的所有改动（无论谁做的）都会一并消失。
        执行前系统会先备份当前状态，所以回滚这件事本身也能再回滚回来。
    </div>

    <div class="msg info">
        每次写操作（新增 / 编辑 / 删除 / SQL 写入）前都会自动留一份完整快照到 <code>db/bak/</code>，并被本页记录引用。
        受引用的快照在自动清理时会得到保护，不会因超出份数上限而被删掉。
    </div>

    <?php if (!$ops): ?>
        <div class="dbm-note">暂无操作记录。执行任意写操作后即会出现。</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr>
                <th style="width:150px">时间</th>
                <th style="width:86px">操作人</th>
                <th style="width:104px">类型</th>
                <th>操作对象 / 说明</th>
                <th style="width:72px">影响</th>
                <th style="width:84px">快照</th>
                <th style="width:158px">操作</th>
            </tr>
            <?php foreach ($ops as $o):
                $snapOk = !empty($o['backup']) && dbm_snap_exists((string)$o['backup']);
                $undone = !empty($o['undone']);
            ?>
                <tr>
                    <td class="dbm-note"><?= xclean((string)($o['time'] ?? '')) ?></td>
                    <td><?= xclean((string)($o['admin'] ?? '')) ?></td>
                    <td>
                        <?= xclean(dbm_act_label((string)($o['act'] ?? ''))) ?>
                        <?php if ($undone): ?><br><span class="badge gray">已被回滚</span><?php endif; ?>
                    </td>
                    <td>
                        <span class="<?= $undone ? 'dbm-undone' : '' ?>"><?= xclean((string)($o['label'] ?? '')) ?></span>
                        <?php if (!empty($o['table'])): ?>
                            <a href="<?= dbm_url(['act' => 'view', 'table' => (string)$o['table']]) ?>" class="dbm-note">· <?= xclean((string)$o['table']) ?></a>
                        <?php endif; ?>
                        <?php if (!empty($o['detail'])): ?>
                            <div class="dbm-note" title="<?= xclean((string)$o['detail']) ?>"><?= xclean(dbm_short((string)$o['detail'], 90)) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= (int)($o['rows'] ?? 0) ?></td>
                    <td><?= $snapOk ? '<span class="badge green">可用</span>' : '<span class="badge red">已清理</span>' ?></td>
                    <td>
                        <?php if ($snapOk): ?>
                            <form method="post" action="<?= site_url('admin/db_admin_do.php') ?>" style="display:inline"
                                  onsubmit="return confirmRollback(this);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="act" value="rollback">
                                <input type="hidden" name="snap" value="<?= xclean((string)$o['backup']) ?>">
                                <input type="hidden" name="goal" value="<?= xclean((string)($o['time'] ?? '')) ?>">
                                <button type="submit" class="small red">回滚到此操作前</button>
                            </form>
                        <?php else: ?>
                            <span class="dbm-note">快照已被清理</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>

    <h2 class="mt16">快照文件（最近 8 份）</h2>
    <?php $histBks = dbm_backups(8); ?>
    <?php if (!$histBks): ?>
        <div class="dbm-note">db/bak/ 目录暂无快照文件</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th>快照文件</th><th style="width:120px">大小</th><th style="width:180px">生成时间</th><th style="width:120px">用途</th></tr>
            <?php foreach ($histBks as $b): ?>
                <tr>
                    <td class="dbm-act">db/bak/<?= xclean($b['name']) ?></td>
                    <td><?= number_format($b['size'] / 1024, 1) ?> KB</td>
                    <td><?= xclean($b['time']) ?></td>
                    <td><?= in_array($b['name'], $keepNames, true)
                            ? '<span class="badge green">回滚依据</span>'
                            : '<span class="badge gray">普通备份</span>' ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>
</div>
<script>
function confirmRollback() {
    return confirm('确认回滚整个数据库？\n\n'
        + '· 数据库将恢复到该操作发生之前的状态\n'
        + '· 那一刻之后的所有改动都会消失\n'
        + '· 系统会先备份当前状态，之后还能再滚回来\n\n'
        + '回滚属于敏感操作，可能要求重新验证身份。确定继续？');
}
</script>
<?php endif; ?>

<?php /* ==================== 8. 安全设置（二次验证 + 动态口令 + 告警） ==================== */ ?>
<?php if ($act === 'security'): ?>
<?php
$gs = dbm_guard_state();
$useTotpSec  = dbm_totp_on();
$viaTrustSec = ($gs['via'] ?? '') === 'trust';
// 注意：clear_codes / totp_new 的跳转已提前到文件顶部（header 输出前）执行
$pendingTotp = (string)($_SESSION['dbm_totp_pending'] ?? '');
?>
<div class="card">
    <h2>安全设置 · 二次验证</h2>

    <div class="msg <?= $viaTrustSec ? 'info' : 'ok' ?>">
        <strong>当前状态：</strong>
        <?php if ($viaTrustSec): ?>
            通过「信任此设备」放行（本设备 <?= DBM_TRUST_DAYS ?> 天内免二次验证）。
            <br><span class="dbm-note">敏感操作（危险 SQL / 批量删除 / 回滚 / 修改安全设置）仍会要求临时验证。</span>
        <?php else: ?>
            二次验证已通过，剩余有效期约 <?= (int)ceil($gs['left'] / 60) ?> 分钟
            （本次验证时间 <?= $gs['at'] > 0 ? xclean(date('Y-m-d H:i:s', (int)$gs['at'])) : '—' ?>）。
        <?php endif; ?>
    </div>

    <h2 class="mt16">机制说明</h2>
    <ul class="dbm-sec-list">
        <li><strong>第一重</strong>：管理员登录密码（每次进入模块都要重新输入，不复用后台登录状态）。</li>
        <li><strong>第二重</strong>：独立安全码，或更安全的 <strong>动态口令（TOTP）</strong>——见下方切换。</li>
        <li>验证凭证绑定<strong>当前管理员账号 + 当前浏览器</strong>，换账号或换浏览器需重新验证（并触发告警邮件）。</li>
        <li>凭证有效期默认 <strong><?= (int)(dbm_guard_ttl() / 60) ?> 分钟</strong>，到点自动失效；也可随时点「立即锁定」手动结束。</li>
        <li>「危险 SQL」「批量删除」「数据回滚」「修改安全设置」属于关键操作，额外要求 <strong>5 分钟内</strong>真实验证过。</li>
        <li>连续输错 5 次<strong>锁定 15 分钟</strong>（按 IP + 浏览器计数，落盘保存，重开浏览器无法绕过）。</li>
        <li>验证通过、失败、锁定、改码等动作全部写入<a href="<?= site_url('admin/operation_log.php') ?>">操作日志</a>，可审计。</li>
    </ul>

    <h2 class="mt16">第二因子</h2>
    <div class="msg <?= $useTotpSec ? 'ok' : 'warn' ?>">
        <?php if ($useTotpSec): ?>
            <strong>动态口令（TOTP）已启用。</strong>验证时使用手机验证器 App 生成的 6 位一次性口令，每 30 秒变化；
            备用恢复码剩余 <strong><?= dbm_totp_backup_left() ?></strong> 个。
        <?php elseif (dbm_guard_has_code()): ?>
            <strong>当前使用 6 位静态安全码。</strong>静态码长期有效，一旦被看到就一直可用。
            建议启用下方的「动态口令」——同样的 6 位输入体验，但每 30 秒就换一次。
        <?php else: ?>
            <strong>尚未配置第二因子</strong>。首次进入数据库管理时会引导你设置 6 位安全码。
        <?php endif; ?>
    </div>

    <h2 class="mt16">动态口令（TOTP）</h2>
    <?php
        // 当前生效密钥的 otpauth 绑定链接（二维码与「点此打开」按钮共用）
        $totpNowUri = $useTotpSec ? dbm_totp_uri(dbm_totp_secret(), (string)$admin['username']) : '';
    ?>
    <?php if ($useTotpSec): ?>
        <div class="msg ok">
            已启用。当前密钥：<code><?= xclean(dbm_totp_group(dbm_totp_secret())) ?></code>
        </div>
        <div class="btnbar">
            <button type="button" class="small" onclick="dbmQrToggle('dbmQrNow', this)">显示绑定二维码</button>
            <a href="<?= xclean($totpNowUri) ?>" class="btn small gray">在手机上打开绑定链接</a>
            <span class="dbm-note">手机点开可直接唤起验证器 App；也可手动输入上面的密钥。</span>
        </div>
        <div class="dbm-qr" id="dbmQrNow" style="display:none"
             data-src="<?= xclean(site_url('admin/db_admin_qr.php')) ?>">
            <?php /* 二维码改为点击时按需取图（db_admin_qr.php）：这里本身是 display:none，
                      以前同步生成等于每次打开本页都白算一遍，实测让本页慢 140ms 左右。 */ ?>
            <div class="dbm-qr-cap">用验证器 App 扫描此码即可在本机添加（内容与上方的绑定链接相同）</div>
        </div>

        <form method="post" action="<?= site_url('admin/db_admin_sec_do.php') ?>" autocomplete="off"
              onsubmit="return confirm('确认重新生成备用恢复码？旧的一组会立即全部作废。');">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="totp_backup">
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl">
                    <input type="password" name="password" maxlength="64" required>
                    <button type="submit" class="small">重新生成 8 个备用恢复码</button>
                </div>
            </div>
        </form>

        <form method="post" action="<?= site_url('admin/db_admin_sec_do.php') ?>" autocomplete="off"
              onsubmit="return confirm('确认关闭动态口令？\n\n关闭后将回落到 6 位静态安全码（若没设置过，下次进入会要求重新设置）。\n所有信任设备也会一并吊销。');">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="totp_off">
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl">
                    <input type="password" name="password" maxlength="64" required>
                    <button type="submit" class="small gray">关闭动态口令</button>
                </div>
            </div>
        </form>

    <?php elseif ($pendingTotp === ''): ?>
        <div class="msg info">
            启用流程只有两步：把密钥加到手机验证器 App，再输入一次 App 显示的口令确认。
            过程不会影响当前的验证方式，确认成功前不会改变任何配置。
        </div>
        <a href="<?= dbm_url(['act' => 'security', 'totp_new' => 1]) ?>" class="btn small">开始启用（生成密钥）</a>

    <?php else:
        $pendUri = dbm_totp_uri($pendingTotp, (string)$admin['username']);
    ?>
        <div class="msg warn">
            <strong>第 1 步：用验证器 App 扫描下方二维码</strong>
            <div class="dbm-note">推荐用手机验证器 App（Google Authenticator / Microsoft Authenticator / 1Password 等）直接扫码。</div>
        </div>
        <div class="dbm-qr">
            <?php /* 与「已启用」分支同样改为按需取图：pending=1 表示绑定待确认的新密钥 */ ?>
            <img src="<?= xclean(site_url('admin/db_admin_qr.php?pending=1')) ?>" width="220" height="220"
                 alt="动态口令绑定二维码">
            <div class="dbm-qr-cap">
                扫不出来？在 App 中手动添加密钥：<br>
                <span style="font-family:Consolas,monospace; font-size:15px; letter-spacing:2px; color:#333"><?= xclean(dbm_totp_group($pendingTotp)) ?></span>
            </div>
            <div class="dbm-qr-cap">
                手动添加时选择「基于时间（TOTP）」类型，算法 SHA1、6 位、周期 30 秒。<br>
                手机用户也可 <a href="<?= xclean($pendUri) ?>">点此直接打开验证器</a>。
            </div>
        </div>
        <div class="msg info"><strong>第 2 步：输入验证器当前显示的 6 位口令，确认绑定</strong></div>
        <form method="post" action="<?= site_url('admin/db_admin_sec_do.php') ?>" autocomplete="off"
              onsubmit="return confirm('确认启用动态口令？启用后验证将改为输入 App 生成的口令。');">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="totp_on">
            <input type="hidden" name="secret" value="<?= xclean($pendingTotp) ?>">
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl"><input type="password" name="password" maxlength="64" required></div>
            </div>
            <div class="form-row">
                <label>验证器口令</label>
                <div class="ctrl">
                    <input type="text" name="code" class="dbm-sec-code" inputmode="numeric" maxlength="6"
                           placeholder="6 位数字" required>
                    <button type="submit" class="small green">确认启用</button>
                </div>
            </div>
        </form>
        <div class="dbm-note">
            <a href="<?= dbm_url(['act' => 'security', 'totp_new' => 1]) ?>">重新生成一个密钥</a>
        </div>
    <?php endif; ?>

    <?php if (!empty($_SESSION['dbm_new_backup_codes'])): ?>
        <div class="msg warn">
            <strong>备用恢复码（只显示这一次，请立刻抄到安全的地方）</strong>
            <div style="font-family:Consolas,monospace; font-size:14px; margin-top:6px; line-height:1.9">
                <?php foreach ($_SESSION['dbm_new_backup_codes'] as $bkCode): ?>
                    <div><?= xclean((string)$bkCode) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="dbm-note">每个只能用一次。手机丢失时用它登录，登录后请立即重新绑定。</div>
            <a href="<?= dbm_url(['act' => 'security', 'clear_codes' => 1]) ?>" class="btn small gray">我已抄好，隐藏这些码</a>
        </div>
    <?php endif; ?>

    <h2 class="mt16">验证有效期</h2>
    <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" class="mb8">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="ttl">
        <label>通过验证后保持多久：</label>
        <select name="ttl">
            <?php foreach (dbm_guard_ttl_options() as $sec => $label): ?>
                <option value="<?= (int)$sec ?>" <?= (int)$sec === dbm_guard_ttl() ? 'selected' : '' ?>><?= xclean($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">保存</button>
        <span class="dbm-note" style="margin-left:8px">改小会影响正在进行的操作节奏，改大则凭证留存更久，按需选择。</span>
    </form>

    <h2 class="mt16">修改安全码</h2>
    <div class="msg info">修改后旧安全码立即失效，下次验证请使用新安全码。</div>
    <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" autocomplete="off"
          onsubmit="return checkRecode(this)">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="recode">
        <div class="form-row">
            <label>登录密码</label>
            <div class="ctrl"><input type="password" name="password" maxlength="64" required></div>
        </div>
        <div class="form-row">
            <label>新安全码</label>
            <div class="ctrl"><input type="password" name="code" class="dbm-sec-code" inputmode="numeric" maxlength="6" placeholder="6 位数字" required></div>
        </div>
        <div class="form-row">
            <label>确认安全码</label>
            <div class="ctrl"><input type="password" name="code2" class="dbm-sec-code" inputmode="numeric" maxlength="6" placeholder="再输一次" required></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">修改安全码</button></div>
        </div>
    </form>

    <h2 class="mt16">信任设备（<?= dbm_trust_count() ?> 台）</h2>
    <div class="msg info">
        验证时勾选「信任此设备」，该浏览器在 <?= DBM_TRUST_DAYS ?> 天内免二次验证——
        适合自己常用的电脑，省去反复输密码。
        令牌以 <strong>哈希</strong>形式存放在 <code>db/dbm_trust.json</code>，并绑定浏览器标识，换浏览器立即失效。
        <br><strong>它免不掉的：</strong>危险 SQL、批量删除、数据回滚、修改安全设置仍要求在 5 分钟内真实验证过。
    </div>
    <?php $trustList = dbm_trust_list(); ?>
    <?php if (!$trustList): ?>
        <div class="dbm-note">当前没有已信任的设备。</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:170px">授权时间</th><th>来源 IP</th><th style="width:170px">到期时间</th></tr>
            <?php foreach ($trustList as $tr): ?>
                <tr>
                    <td class="dbm-note"><?= xclean(date('Y-m-d H:i:s', (int)$tr['at'])) ?></td>
                    <td class="dbm-act"><?= xclean((string)($tr['ip'] ?? '')) ?></td>
                    <td class="dbm-note"><?= xclean(date('Y-m-d H:i:s', (int)$tr['exp'])) ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <form method="post" action="<?= site_url('admin/db_admin_sec_do.php') ?>" class="mt8"
              onsubmit="return confirm('吊销后所有设备都需要重新验证，确认继续？');">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="trust_revoke">
            <button type="submit" class="small red">吊销全部信任设备</button>
        </form>
    <?php endif; ?>

    <h2 class="mt16" id="mail">邮件通知（已独立成页）</h2>
    <div class="msg info">
        发信通道（SMTP Hub 接口 + 本地 SMTP 容灾）、业务通知开关、发信日志已移到独立页面维护，
        避免和数据库安全设置混在一起：
        <a class="btn small" href="<?= site_url('admin/mail.php') ?>">打开「邮件通知」</a>
        <br>本页只保留与数据库本身相关的安全设置（动态口令、信任设备、告警触发条件等）。
    </div>

    <h2 class="mt16">告警触发条件</h2>
    <?php $acfg = dbm_alert_config(); ?>
    <form method="post" action="<?= site_url('admin/db_admin_sec_do.php') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="alert_save">
        <div class="form-row">
            <label>告警开关</label>
            <div class="ctrl">
                <label class="dbm-ck2"><input type="checkbox" name="alert_on" value="1" <?= !empty($acfg['on']) ? 'checked' : '' ?>> 发生下列事件时发邮件</label>
            </div>
        </div>
        <div class="form-row">
            <label>连续失败阈值</label>
            <div class="ctrl">
                <input type="text" name="threshold" value="<?= (int)$acfg['threshold'] ?>" style="width:70px">
                <span class="dbm-note">次（1–5，默认 3；达到即发一封）</span>
            </div>
        </div>
        <div class="form-row">
            <label>同类事件限流</label>
            <div class="ctrl">
                <input type="text" name="interval" value="<?= (int)$acfg['interval'] ?>" style="width:90px">
                <span class="dbm-note">秒（默认 1800 = 30 分钟，避免连错时把邮箱刷爆）</span>
            </div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit" class="small">保存告警设置</button></div>
        </div>
    </form>
    <div class="dbm-note">
        会触发告警的事件：<strong>二次验证连续失败</strong>、<strong>浏览器环境变更</strong>、
        <strong>执行危险 SQL</strong>（DROP / 无 WHERE 的 DELETE、UPDATE 等）、<strong>数据回滚</strong>。
    </div>

    <h2 class="mt16">忘记<?= $useTotpSec ? '动态口令' : '安全码' ?> / 重置方式</h2>
    <div class="msg warn">
        不提供网页端自助找回（否则第二重验证形同虚设）。确需重置时，由服务器管理员直接操作数据库文件：
        <br>1）用任意 SQLite 客户端打开 <code>db/badminton.db</code>；
        <br>2）删除 <code>web_setting</code> 表中 <code>skey = '<?= $useTotpSec ? 'dbm_totp_secret' : 'dbm_sec_code' ?>'</code> 的那一行<?= $useTotpSec ? '（要连备用恢复码一并作废，再删 <code>dbm_totp_codes</code>）' : '' ?>；
        <br>3）重新打开数据库管理，即回到「首次设置安全码」流程。
    </div>

    <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>"
          onsubmit="return confirm('确认立即锁定？锁定后需要重新验证才能进入数据库管理。');">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="lock">
        <button type="submit" class="small gray">立即锁定（结束本次验证）</button>
    </form>
</div>
<script>
function checkRecode(f) {
    if (!f.password.value) { alert('请输入管理员登录密码'); return false; }
    if (!/^\d{6}$/.test(f.code.value)) { alert('安全码必须是 6 位数字'); return false; }
    if (f.code.value !== f.code2.value) { alert('两次输入的安全码不一致'); return false; }
    return true;
}
</script>
<?php endif; ?>

<script>
// 二维码折叠开关（安全设置页：已启用动态口令时按需展示绑定二维码）
// 首次展开时才向 db_admin_qr.php 取图（懒加载）：生成一张二维码约 140ms，
// 而这里默认折叠，没必要每次打开页面都白算一遍。
function dbmQrToggle(id, btn) {
    var el = document.getElementById(id);
    if (!el) return;
    var show = (el.style.display === 'none' || el.style.display === '');
    el.style.display = show ? 'block' : 'none';
    if (show && el.getAttribute('data-src') && !el.getAttribute('data-loaded')) {
        el.setAttribute('data-loaded', '1');
        var img = document.createElement('img');
        img.alt = '动态口令绑定二维码';
        img.width = 200;
        img.height = 200;
        img.src = el.getAttribute('data-src');
        el.insertBefore(img, el.firstChild);   // 插在说明文字之前，保持「先图后说明」
    }
    if (btn && btn.tagName === 'BUTTON') {
        btn.innerText = show ? '收起绑定二维码' : '显示绑定二维码';
    }
}

// 二次验证剩余时间倒计时 + 到点锁死页面
// 安全要求：验证一旦失效，立即禁用本页所有数据操作（按钮/表单/链接），
// 并跳转到验证页重新认证 —— 不允许"看着已失效却还能操控数据"。
(function () {
    var el = document.getElementById('dbmLeft');
    if (!el) return;
    var left = parseInt(el.getAttribute('data-left') || '0', 10);
    var verifyUrl = <?= json_encode(dbm_guard_verify_url('timeout'), JSON_UNESCAPED_SLASHES) ?>;
    var locked = false;

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    // 锁定整个页面：禁用所有按钮/输入/表单，并阻止链接跳转
    function lockPage() {
        if (locked) return;
        locked = true;
        el.textContent = '已失效 · 已锁定';
        el.style.color = '#c62828';

        // 禁用按钮与表单控件
        var controls = document.querySelectorAll('button, input, select, textarea');
        for (var i = 0; i < controls.length; i++) {
            // 保留"重新验证"相关按钮可用（如果页面里有），其余全部禁用
            controls[i].disabled = true;
        }
        // 拦截所有点击事件（链接点了直接跳验证页）
        document.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            window.location.href = verifyUrl;
        }, true);

        // 遮罩提示
        var mask = document.createElement('div');
        mask.setAttribute('style',
            'position:fixed;top:0;left:0;right:0;bottom:0;z-index:99999;background:rgba(0,0,0,.55);' +
            'display:flex;align-items:center;justify-content:center;');
        mask.innerHTML =
            '<div style="background:#fff;border-radius:12px;padding:32px 40px;max-width:420px;text-align:center;' +
            'box-shadow:0 12px 40px rgba(0,0,0,.3)">' +
            
            '<h2 style="margin:12px 0 8px;font-size:20px">二次验证已失效</h2>' +
            '<p style="color:#646a73;font-size:14px;line-height:1.7;margin:0 0 20px">' +
            '为保障数据安全，数据库操作已全部锁定。<br>请重新验证后继续。</p>' +
            '<a href="' + verifyUrl + '" style="display:inline-block;padding:10px 22px;background:#1565c0;' +
            'color:#fff;border-radius:6px;text-decoration:none;font-size:14px">重新验证</a>' +
            '</div>';
        document.body.appendChild(mask);

        // 3 秒后自动跳转验证页（用户也可点上面的按钮立即跳）
        setTimeout(function () { window.location.href = verifyUrl; }, 3000);
    }

    function tick() {
        if (left <= 0) { lockPage(); return; }
        el.textContent = pad(Math.floor(left / 60)) + ':' + pad(left % 60);
        left--;
        setTimeout(tick, 1000);
    }
    tick();

    // 服务端下发的剩余时间为 0（例如信任设备放行、或刚好多到点）→ 立即锁定
    if (left <= 0) lockPage();
})();
</script>

<?php require __DIR__ . '/footer.php'; ?>
