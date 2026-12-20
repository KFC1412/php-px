<?php
/**
 * 双向同步引擎（本地 SQLite ⇄ Supabase PostgreSQL）
 * ============================================================================
 *
 * 【设计取舍 —— 为什么没有改那 20 张业务表】
 * 双向同步的教科书做法是给每张表加 _uid / _rev / _deleted / _updated_at 四列，
 * 再用触发器维护变更队列。但本项目有铁律「改库结构必须四处同步」，且线上正在跑，
 * 给 20 张表各加 4 列 + 几十个触发器，改动面和回归风险都太大。
 *
 * 因此这里改用「集合差 + 行哈希」：
 *   · 增/改：按主键 id 逐行比对，谁的时间新谁赢（时间相同比行哈希）
 *   · 删  ：**本地不存在的行 = 删除信号**，把云端对应行置 _deleted=true；
 *          反之云端 _deleted=true 的行，把本地对应行物理删除
 *   · 删 除 保 护：单次删除占比超过阈值（默认 30%）时中止并要求显式确认，
 *          防止「本地库被清空/换库」这类事故把云端数据一起带走
 * 这样业务表零改动，全部同步状态集中在 3 张辅助表里（sync_meta / sync_log / sync_conflict）。
 *
 * 【时间轴】
 * 本地 SQLite 的 created_at/updated_at 是文本（北京时间 'Y-m-d H:i:s'），
 * 云端的 _updated_at 是 TIMESTAMPTZ（UTC）。所有比较都在「北京时间字符串」上做，
 * 由 sync_cloud_to_local_row() 统一转换，避免 UTC/本地时区混比导致误判新旧。
 */

require_once __DIR__ . '/supabase.php';

// ============================================================================
// 一、配置
// ============================================================================

/** 同步相关的默认配置项（存在 web_setting 表里，前缀 sync_） */
function sync_default_config(): array
{
    return [
        'enabled'       => 0,                       // 总开关
        'url'           => '',                      // https://xxxx.supabase.co
        'service_key'   => '',                      // 服务端写权限钥匙（绝不外泄）
        'anon_key'      => '',                      // 桌面端只读钥匙（下发给易语言）
        'bucket'        => 'badminton-backup',      // 存放整库快照的 Storage 桶
        'snapshot_keep' => 30,                      // 快照保留份数
        'timeout'       => 20,                      // 单次请求超时（秒）
        'delete_guard'  => 30,                      // 单次同步删除占比上限（%），超过则中止
        'guard_mode'    => 'warn',                  // 操作前比对发现不一致时：warn=仅记录 / block=拒绝操作 / cloud=以云端为准
        // ---- 差异实时推送 ----
        'autopush'           => 0,                  // 每个请求收尾自动推送本次变更（默认关，改由定时/手动触发）
        'autopush_max'       => 200,                // 单次自动推送最多处理多少条队列项
        'autopush_skip_over' => 500,                // 队列积压超过此数就跳过自动推送（避免个别请求被拖慢）
        'auto_del_limit'     => 100,                // 单次推送中单表删除条数上限，超过需显式强制（防误删批量传播）
    ];
}

/** 读取配置（并入默认值，老配置缺项也能用） */
function sync_config(): array
{
    $cfg = sync_default_config();
    try {
        $rows = db()->query("SELECT skey, sval FROM web_setting WHERE skey LIKE 'sync_%'")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as $k => $v) {
            $key = substr($k, 5);
            if (array_key_exists($key, $cfg)) $cfg[$key] = $v;
        }
    } catch (Throwable $e) {
        // 表还没建好时静默降级为默认值
    }
    // 数值项回归整数
    foreach (['enabled', 'snapshot_keep', 'timeout', 'delete_guard',
              'autopush', 'autopush_max', 'autopush_skip_over', 'auto_del_limit'] as $k) {
        $cfg[$k] = (int)$cfg[$k];
    }
    return $cfg;
}

/** 保存配置（只写 sync_ 前缀的键） */
function sync_save_config(array $patch): void
{
    $now = date('Y-m-d H:i:s');
    $st  = db()->prepare(
        "INSERT INTO web_setting(skey, sval, remark, updated_at) VALUES(?,?,?,?)
         ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval, updated_at = excluded.updated_at"
    );
    $remark = [
        'enabled'       => 'Supabase 同步总开关',
        'url'           => 'Supabase 项目 URL',
        'service_key'   => 'Supabase service_role key（服务端专用，切勿外泄）',
        'anon_key'      => 'Supabase anon key（可下发给桌面端只读使用）',
        'bucket'        => '整库快照存放的 Storage 桶名',
        'snapshot_keep' => '快照保留份数',
        'timeout'       => '请求超时（秒）',
        'delete_guard'  => '单次同步删除占比上限（%）',
        'guard_mode'    => '操作前比对不一致的处理方式 warn/block/cloud',
        'autopush'           => '差异实时推送：每个请求收尾自动把本次变更推到云端',
        'autopush_max'       => '单次自动推送最多处理多少条变更',
        'autopush_skip_over' => '队列积压超过该条数时跳过自动推送（交给定时任务）',
        'auto_del_limit'     => '单次推送中单表删除条数上限（超过需强制确认）',
    ];
    foreach ($patch as $k => $v) {
        if (!array_key_exists($k, sync_default_config())) continue;
        $st->execute(['sync_' . $k, (string)$v, $remark[$k] ?? '', $now]);
    }
}

/** 构造客户端；$write=true 用 service_role（可写），false 用 anon（只读） */
function sync_client(bool $write = true): ?Supabase
{
    $cfg = sync_config();
    $key = $write ? $cfg['service_key'] : ($cfg['anon_key'] ?: $cfg['service_key']);
    if ($cfg['url'] === '' || $key === '') return null;
    return new Supabase($cfg['url'], $key, $cfg['timeout'] ?: 20);
}

// ============================================================================
// 二、表清单与同步模式
// ============================================================================

/**
 * 本地表 → 云端表 的映射，以及同步模式。
 *  row   = 逐行同步（业务关键表：增删改都要精确同步，操作前要做行级校验）
 *  count = 只比总量（日志/流水类：只校验行数与最新时间，不逐行搬运，避免大表拖慢）
 *
 * ⚠️ 增表删表时这里和 db/supabase_schema.sql 要一起改。
 */
function sync_table_modes(): array
{
    return [
        // ---- 逐行同步（业务关键表）----
        'student'           => 'row',
        'coach'             => 'row',
        'court'             => 'row',
        'course'            => 'row',
        'schedule'          => 'row',
        'leave_apply'       => 'row',
        'notice_user'       => 'row',
        'trial_book'        => 'row',
        'web_content'       => 'row',
        'web_file'          => 'row',
        'web_setting'       => 'row',
        'coach_settle'      => 'row',
        'schedule_template' => 'row',
        'attendance'        => 'row',
        'users'             => 'row',
        'message'           => 'row',
        // ---- 只比总量（流水/日志类）----
        'lesson_log'        => 'count',
        'finance'           => 'count',
        'operation_log'     => 'count',
        'att_code_try'      => 'count',
    ];
}

/**
 * 判断某个 web_setting 键是否属于「绝不允许上云」的机密项。
 *
 * 为什么必须做：web_setting 是键值对表，里面既有站点名称这类公开配置，
 * 也有 SMTP 授权码、Supabase 自身的 service_role key 这类东西。
 * 而云端 px_web_setting 是可以通过 PostgREST 直接用 anon key 访问的（哪怕我们收紧了 RLS，
 * 也不能把机密押在「策略没配错」上）—— 唯一稳妥的做法是**根本不让它上云**。
 * 因此同步时按黑名单过滤，云端只会拿到非敏感的展示类配置。
 */
function sync_setting_is_secret(string $skey): bool
{
    $k = strtolower(trim($skey));
    if ($k === '') return false;
    if (strpos($k, 'sync_') === 0) return true;          // 同步自身的配置（含 service_role key）
    if ($k === 'dbm_mail_config') return true;           // SMTP 授权码（JSON）
    foreach (['smtp', 'mail_pass', 'password', 'passwd', 'secret',
              'token', 'api_key', 'apikey', 'service_key', 'private'] as $p) {
        if (strpos($k, $p) !== false) return true;
    }
    return false;
}

/**
 * 行级过滤：返回 true 表示这行允许参与同步。
 * 目前只对 web_setting 生效（过滤机密键），其它表一律放行。
 */
function sync_row_allowed(string $tbl, array $row): bool
{
    if ($tbl === 'web_setting') {
        return !sync_setting_is_secret((string)($row['skey'] ?? ''));
    }
    return true;
}

/** 需要逐行同步的表 */
function sync_row_tables(): array
{
    return array_keys(array_filter(sync_table_modes(), fn($m) => $m === 'row'));
}

/** 本地表名 → 云端表名 */
function sync_cloud_table(string $tbl): string
{
    return 'px_' . $tbl;
}

/**
 * 各表的主键列（用于行匹配）。
 * 目前全部是 id，单独抽出来是为了将来出现复合主键时只改这一处。
 */
function sync_pk(string $tbl): array
{
    return ['id'];
}

/**
 * upsert 的冲突键。
 * web_setting 云端 id 从 1000000000 起、本地从 1 起，两侧同 skey 的 id 不同；
 * 若按 id 冲突就会插入新行并撞云端 UNIQUE(skey) → 409 duplicate key。
 * 这类「业务唯一键」表改按该键 upsert，其余表仍按 id。
 */
function sync_upsert_conflict(string $tbl): string
{
    $map = [
        'web_setting' => 'skey',
    ];
    return $map[$tbl] ?? 'id';
}

// ============================================================================
// 三、行哈希（判断「两侧内容是否一致」的唯一依据）
// ============================================================================

/**
 * 计算一行业务数据的指纹。
 * 规则：剔除同步元数据列（_ 前缀）与主键，其余字段按列名排序后拼串取 md5。
 * 为什么剔除主键：主键是匹配键，不参与内容比较（它不同就不是同一行）。
 * 为什么要排序：SQLite 与 Postgres 返回的列顺序不保证一致。
 */
function sync_row_hash(array $row): string
{
    $parts = [];
    foreach ($row as $k => $v) {
        if ($k === '' || $k[0] === '_') continue;      // 同步元数据列
        if ($k === 'id') continue;                     // 主键
        if (is_float($v)) {
            // 浮点统一格式化，避免 0.1 在两端被表示为 0.10000000000000001 / 0.1
            $v = rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');
        }
        $parts[$k] = ($v === null) ? "\0NULL" : (string)$v;
    }
    ksort($parts);
    $buf = '';
    foreach ($parts as $k => $v) $buf .= $k . "\x1f" . $v . "\x1e";
    return md5($buf);
}

/** 一批行的整体校验和（顺序无关） */
function sync_rows_checksum(array $rows): string
{
    $hashes = [];
    foreach ($rows as $r) $hashes[] = sync_row_hash($r);
    sort($hashes);
    return md5(implode(',', $hashes));
}

// ============================================================================
// 四、时间轴统一
// ============================================================================

/**
 * 把云端的 TIMESTAMPTZ（UTC，形如 2026-10-09T14:22:33.123456+00:00）
 * 转成本地风格的北京时间字符串 'Y-m-d H:i:s'。
 *
 * ⚠️ 这里必须显式指定 Asia/Shanghai，**不能**用「strtotime 后手动 +8 小时」那种写法：
 *    PHP 默认时区若是 Asia/Shanghai，date() 已经加过一次，再手动加就多出 8 小时
 *    （实测就是这么发现的：12:00 UTC 被算成了次日 04:00）。
 *    显式指定时区后，无论主机把 date.timezone 配成什么，结果都正确。
 */
function sync_cloud_time_to_local(?string $ts): string
{
    if (!$ts) return '';
    try {
        $dt = new DateTime($ts);          // ISO8601 自带偏移，解析后即为绝对时刻
        $dt->setTimezone(new DateTimeZone('Asia/Shanghai'));
        return $dt->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        // 极少数非标准格式（如 '2026-10-09 12:00:00' 无时区）兜底按 UTC 理解
        $t = strtotime($ts);
        return $t === false ? '' : gmdate('Y-m-d H:i:s', $t + 8 * 3600);
    }
}

/** 本地某行的时间轴（优先 updated_at，没有就用 created_at） */
function sync_local_time(array $row): string
{
    foreach (['updated_at', 'created_at', 'last_at', 'sign_at', 'audit_time'] as $f) {
        if (!empty($row[$f]) && is_string($row[$f])) return $row[$f];
    }
    return '';
}

// ============================================================================
// 五、本地读写
// ============================================================================

/** 读取本地整表（数据量为 0 也返回空数组） */
function sync_local_rows(string $tbl, string $where = '', array $bind = []): array
{
    $sql = "SELECT * FROM \"{$tbl}\"" . ($where !== '' ? " WHERE {$where}" : '');
    try {
        $st = db()->prepare($sql);
        $st->execute($bind);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** 单行读取 */
function sync_local_row(string $tbl, int $id): ?array
{
    $rows = sync_local_rows($tbl, 'id = ?', [$id]);
    return $rows[0] ?? null;
}

/** 本地行数 / 最大时间，用于「只比总量」的表 */
function sync_local_stat(string $tbl, string $timeCol): array
{
    $timeCol = preg_replace('/[^a-z_]/i', '', $timeCol);
    try {
        $r = db()->query("SELECT COUNT(*) AS c, COALESCE(MAX(\"{$timeCol}\"),'') AS m, COALESCE(MAX(id),0) AS i FROM \"{$tbl}\"")
                  ->fetch(PDO::FETCH_ASSOC);
        return ['cnt' => (int)$r['c'], 'max_time' => (string)$r['m'], 'max_id' => (int)$r['i']];
    } catch (Throwable $e) {
        return ['cnt' => 0, 'max_time' => '', 'max_id' => 0];
    }
}

// ============================================================================
// 六、行级转换
// ============================================================================

/**
 * 本地行 → 云端行。
 * 保留 id（两端主键一一对应），业务字段原样搬运，
 * 元数据列由这里显式给出：_src='server'（表示这次写入来自服务器）。
 */
/**
 * 云端表允许的业务字段白名单（从 db/supabase_schema.sql 解析，带缓存）。
 *
 * 为什么必须裁剪：PostgREST 批量 upsert 要求同一批里每一行的 key 集合**完全一致**，
 * 否则报 "All object keys must match"。本地表后来新增的字段（如 guardian_name / role /
 * perms / hour_rate）云端表并没有，直接把本地整行推过去就会触发这个错误。
 * 而且本地各行的 SELECT * 结果偶尔也会因 NULL/过滤而不一致 —— 统一按白名单输出，
 * 从根上保证每批的 key 集合一致。
 */
function sync_cloud_fields(string $tbl): array {
    static $cache = [];
    if (isset($cache[$tbl])) return $cache[$tbl];
    $ctbl = sync_cloud_table($tbl);
    $file = dirname(__DIR__) . '/db/supabase_schema.sql';
    $fields = [];
    if (is_file($file)) {
        $sql = (string)file_get_contents($file);
        if (preg_match('/CREATE TABLE IF NOT EXISTS ' . preg_quote($ctbl, '/') . '\s*\((.*?)\n\);/s', $sql, $m)) {
            foreach (explode("\n", $m[1]) as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, '--') === 0 || preg_match('/^(UNIQUE|PRIMARY|FOREIGN|CONSTRAINT|CHECK)\b/i', $line)) continue;
                if (preg_match('/^["`\[]?([\w]+)["`\]]?\s+(BIGINT|INTEGER|TEXT|UUID|BOOLEAN|TIMESTAMPTZ|TIMESTAMP|NUMERIC|REAL|VARCHAR)/i', $line, $mm)) {
                    $fields[] = $mm[1];
                }
            }
        }
    }
    // 兜底：解析不到就退回本地字段（保持旧行为），但加云端必需的元数据字段
    if (!$fields) $fields = array_keys(sync_local_row_sample($tbl));
    return $cache[$tbl] = $fields;
}
/** 取本地某表一行样本（仅用于字段兜底，不取数据内容） */
function sync_local_row_sample(string $tbl): array {
    try {
        $r = db()->query('SELECT * FROM ' . $tbl . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    } catch (Throwable $e) { return []; }
}

/** 云端 NOT NULL 且无默认值的列，本地为 null 时必须补值，否则 PostgREST 报 null value violates not-null */
function sync_cloud_notnull_default(string $col): string {
    // 这些是本项目里确实可能出现 null 的业务字段；按列语义给安全默认值
    $def = [
        'name' => '', 'coach_id' => 0, 'student_id' => 0, 'course_id' => 0,
        'phone' => '', 'skey' => '', 'title' => '', 'content' => '',
    ];
    return $def[$col] ?? '';
}

function sync_local_to_cloud_row(string $tbl, array $row): array
{
    // 只保留云端表存在的业务字段，且**每行 key 集合固定**（缺失的补 null，顺序按 schema）
    $out = [];
    foreach (sync_cloud_fields($tbl) as $k) {
        if (in_array($k, ['_uid', '_rev', '_updated_at'], true)) continue;  // 云端触发器/默认值负责
        if (array_key_exists($k, $row)) {
            $v = $row[$k];
            // 云端 NOT NULL 但本地为 null → 补安全默认值（name / coach_id 等）
            if ($v === null && in_array($k, ['name','coach_id','student_id','course_id','phone','skey'], true)) {
                $v = sync_cloud_notnull_default($k);
            }
            $out[$k] = $v;
        }
        // 本地没有的字段不输出：所有行都按同一白名单裁剪，key 集合天然一致；
        // 云端列若有 DEFAULT 会自动补上，若 NOT NULL 无默认值则说明 schema 本身不匹配（需迁移）。
    }
    $out['_src']     = 'server';
    $out['_deleted'] = false;
    return $out;
}

/** 云端行 → 本地行（剔掉 _ 前缀的元数据列） */
function sync_cloud_to_local_row(array $row): array
{
    $out = [];
    foreach ($row as $k => $v) {
        if ($k === '' || $k[0] === '_') continue;
        $out[$k] = $v;
    }
    return $out;
}

// ============================================================================
// 七、单表推送（本地 → 云端）
// ============================================================================

/**
 * 把本地一张表整体推到云端（幂等 upsert）。
 *
 * 删除传播：云端有、本地没有的行 → 置 _deleted=true（软删墓碑），
 *          这样易语言端按 _deleted=false 过滤就看不到，且不会真的丢数据。
 *
 * @param bool $allowDelete 是否允许本次执行删除传播（受 delete_guard 保护）
 */
function sync_push_table(string $tbl, bool $allowDelete = true): array
{
    $cb   = sync_client(true);
    if (!$cb) return ['ok' => false, 'err' => '未配置 Supabase（URL / service_role key 缺失）'];

    $ctbl = sync_cloud_table($tbl);
    $mode = sync_table_modes()[$tbl] ?? 'row';
    $cfg  = sync_config();

    // 行级过滤：web_setting 里的 SMTP 授权码、service_role key 等机密永不出服务器
    $local = array_values(array_filter(sync_local_rows($tbl), fn($r) => sync_row_allowed($tbl, $r)));
    $cloud = sync_fetch_cloud_rows($cb, $ctbl, $mode === 'row');
    if ($cloud === null) return ['ok' => false, 'err' => '拉取云端 ' . $ctbl . ' 失败：' . $cb->lastError()];

    $cloudById = [];
    foreach ($cloud as $r) $cloudById[(int)$r['id']] = $r;

    // ---- 1) 本地 → 云端：新增与修改 ----
    $push = [];
    foreach ($local as $row) {
        $id  = (int)$row['id'];
        $c   = $cloudById[$id] ?? null;
        if ($c !== null) {
            // 内容一致就跳过，减少无谓写入（也避免把云端的 _rev 无意义地抬高）
            if (sync_row_hash($row) === sync_row_hash(sync_cloud_to_local_row($c))) continue;
        }
        $push[] = sync_local_to_cloud_row($tbl, $row);
    }

    $res = ['ok' => true, 'pushed' => 0, 'deleted' => 0, 'err' => '', 'skipped' => count($local) - count($push)];
    if ($push) {
        $up = $cb->upsert($ctbl, $push, sync_upsert_conflict($tbl));
        if (!$up['ok']) return ['ok' => false, 'err' => '写入云端失败：' . $up['err']];
        $res['pushed'] = $up['sent'];
    }

    // ---- 2) 删除传播：云端有、本地无 ----
    if ($allowDelete && $mode === 'row') {
        $localIds = array_flip(array_map(fn($r) => (int)$r['id'], $local));
        $toDelete = [];
        foreach ($cloudById as $id => $c) {
            if (!isset($localIds[$id]) && empty($c['_deleted'])) $toDelete[] = $id;
        }
        if ($toDelete) {
            // 删除保护：单次删除量超过阈值就中止，防止本地库异常把云端数据带走
            $guard = (int)$cfg['delete_guard'];
            $limit = (int)floor(count($cloudById) * $guard / 100);
            if (count($toDelete) > $limit && count($cloudById) > 0) {
                return ['ok' => false, 'pushed' => $res['pushed'], 'deleted' => 0,
                        'err' => sprintf('删除保护触发：本次要删 %d 行，超过云端总行数 %d 的 %d%%（阈值 %d%%）。'
                                       . '若确认无误，请在页面勾选「强制」后重试。',
                                         count($toDelete), count($cloudById), $guard, $guard),
                        'need_force' => true];
            }
            $del = array_map(fn($id) => ['id' => $id, '_deleted' => true, '_src' => 'server'], $toDelete);
            $dr = $cb->upsert($ctbl, $del, 'id');
            if (!$dr['ok']) return ['ok' => false, 'err' => '删除传播失败：' . $dr['err']];
            $res['deleted'] = count($toDelete);
        }
    }

    sync_meta_write($tbl, [
        'last_push_at' => date('Y-m-d H:i:s'),
        'local_cnt'    => count($local),
        'cloud_cnt'    => count($cloudById),
        'checksum'     => sync_rows_checksum($local),
    ]);
    return $res;
}

/** 拉取云端某表全部行；$rowMode=false 时只取计数所需的少量列 */
function sync_fetch_cloud_rows(Supabase $cb, string $ctbl, bool $full = true, string $extraQuery = ''): ?array
{
    $sel = $full ? '*' : 'id,_deleted,_updated_at';
    $all = [];
    $page = 1000;
    for ($off = 0; $off < 100000; $off += $page) {
        $r = $cb->select($ctbl, [
            'select' => $sel,
            'order'  => 'id.asc',
            'limit'  => $page,
            'offset' => $off,
        ]);
        if (!$r['ok'] || !is_array($r['json'])) return null;
        $rows = $r['json'];
        $all  = array_merge($all, $rows);
        if (count($rows) < $page) break;
    }
    return $all;
}

// ============================================================================
// 八、单表拉取（云端 → 本地）
// ============================================================================

/**
 * 把云端的行拉回本地（双向同步的另一半）。
 *
 * 冲突规则（用户选择「双向同步」，这里按时间仲裁）：
 *   · 云端新  → 覆盖本地
 *   · 本地新  → 保留本地（下次推送会覆盖云端）
 *   · 时间相同但内容不同 → 记 sync_conflict，按 guard_mode 处理（默认只告警不覆盖）
 */
function sync_pull_table(string $tbl): array
{
    $cb = sync_client(true);
    if (!$cb) return ['ok' => false, 'err' => '未配置 Supabase'];
    $ctbl = sync_cloud_table($tbl);
    $mode = sync_table_modes()[$tbl] ?? 'row';

    $cloud = sync_fetch_cloud_rows($cb, $ctbl, $mode === 'row');
    if ($cloud === null) return ['ok' => false, 'err' => '拉取云端失败：' . $cb->lastError()];

    if ($mode !== 'row') {
        // 只比总量的表：只把云端计数记下来，供差异展示，不做行搬运
        $st = sync_local_stat($tbl, $tbl === 'lesson_log' ? 'created_at' : 'created_at');
        sync_meta_write($tbl, ['last_pull_at' => date('Y-m-d H:i:s'),
                               'local_cnt' => $st['cnt'], 'cloud_cnt' => count($cloud)]);
        return ['ok' => true, 'pulled' => 0, 'inserted' => 0, 'updated' => 0,
                'conflicts' => 0, 'cloud_cnt' => count($cloud), 'local_cnt' => $st['cnt']];
    }

    $local = sync_local_rows($tbl);
    $localById = [];
    foreach ($local as $r) $localById[(int)$r['id']] = $r;

    $ins = 0; $upd = 0; $conf = 0; $delLocal = 0;
    $insertRows = []; $updateRows = []; $deleteIds = [];

    foreach ($cloud as $c) {
        $id      = (int)$c['id'];
        $cloudTm = sync_cloud_time_to_local($c['_updated_at'] ?? '');
        $l       = $localById[$id] ?? null;

        // 云端墓碑 → 本地物理删除（本地没有就跳过）。先收集，稍后在抑制事务里统一删。
        if (!empty($c['_deleted'])) {
            if ($l !== null) { $deleteIds[] = $id; }
            continue;
        }
        if ($l === null) {                      // 云端新增
            $crow = sync_cloud_to_local_row($c);
            // 双保险：万一云端残留在敏感键（历史版本推上去的），也不让它落回本地
            if (sync_row_allowed($tbl, $crow)) $insertRows[] = $crow;
            continue;
        }
        // 两侧都有：先比内容，一致就什么都不做
        if (sync_row_hash($l) === sync_row_hash(sync_cloud_to_local_row($c))) continue;

        $localTm = sync_local_time($l);
        if ($cloudTm !== '' && ($localTm === '' || $cloudTm > $localTm)) {
            $crow = sync_cloud_to_local_row($c);
            if (sync_row_allowed($tbl, $crow)) {   // 云端新 → 覆盖（同样挡住敏感键）
                $updateRows[] = $crow;
                $upd++;
            }
        } elseif ($cloudTm !== '' && $cloudTm === $localTm) {
            // 同一时刻内容却不同 → 真冲突，记台账人工裁决
            sync_conflict_write($tbl, $id, $l, $c, $localTm, $cloudTm);
            $conf++;
        }
        // 否则本地新：保持本地，等推送时覆盖云端
    }

    // 回写本地：必须开事务并挂上抑制标记。
    // 为什么：这些 INSERT/UPDATE/DELETE 会触发变更捕获触发器，若不抑制就会把
    // 「刚从云端拉下来的数据」立刻又入队、又推回云端，轻则白跑一趟网络，重则来回覆盖。
    // 为什么事务是安全的：SQLite 是单写者模型，本事务持有写锁期间别的请求写不进来，
    // 等它们拿到锁时抑制标记已随提交消失 —— 所以不会误抑制其它请求的真实业务写入。
    // 而且一旦中途异常回滚，抑制标记也跟着回滚，不会残留（残留会让全表停止入队）。
    if ($insertRows || $updateRows || $deleteIds) {
        $pdo   = db();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            sync_suppress_push($tbl);
            if ($deleteIds) {
                foreach ($deleteIds as $did) { if (sync_delete_local_row($tbl, $did)) $delLocal++; }
            }
            if ($insertRows) {
                foreach (array_chunk($insertRows, 200) as $chunk) {
                    $ins += sync_insert_local_rows($tbl, $chunk);
                }
            }
            if ($updateRows) {
                foreach ($updateRows as $r) {
                    if (sync_update_local_row($tbl, (int)$r['id'], $r)) $upd++;
                }
            }
            sync_suppress_pop($tbl);
            if ($ownTx) $pdo->commit();
        } catch (Throwable $e) {
            try { sync_suppress_pop($tbl); } catch (Throwable $e2) { }
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'err' => '回写本地失败：' . $e->getMessage()];
        }
    }

    sync_meta_write($tbl, [
        'last_pull_at' => date('Y-m-d H:i:s'),
        'pulled_rows'  => $ins + $upd,
        'cloud_cnt'    => count($cloud),
        'local_cnt'    => count($local) + $ins - $delLocal,
    ]);

    return ['ok' => true, 'inserted' => $ins, 'updated' => $upd,
            'deleted_local' => $delLocal, 'conflicts' => $conf,
            'pulled' => $ins + $upd, 'cloud_cnt' => count($cloud), 'local_cnt' => count($local)];
}

/** 只把本地表当查询结果用，绝不允许来自云端的行改动本地主键约束冲突 */
function sync_insert_local_rows(string $tbl, array $rows): int
{
    if (!$rows) return 0;
    $cols = array_keys($rows[0]);
    $ph   = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $sql  = "INSERT OR REPLACE INTO \"{$tbl}\" (\"" . implode('","', $cols) . "\") VALUES {$ph}";
    $st   = db()->prepare($sql);
    $n    = 0;
    foreach ($rows as $r) {
        try {
            $st->execute(array_values($r));
            $n++;
        } catch (Throwable $e) {
            // 单行失败（如唯一键冲突）不阻断整批，交由冲突台账体现
        }
    }
    return $n;
}

function sync_update_local_row(string $tbl, int $id, array $row): bool
{
    $set = [];
    $val = [];
    foreach ($row as $k => $v) {
        if ($k === 'id') continue;
        $set[] = "\"{$k}\" = ?";
        $val[] = $v;
    }
    if (!$set) return false;
    $val[] = $id;
    try {
        $st = db()->prepare("UPDATE \"{$tbl}\" SET " . implode(',', $set) . " WHERE id = ?");
        $st->execute($val);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function sync_delete_local_row(string $tbl, int $id): bool
{
    try {
        db()->prepare("DELETE FROM \"{$tbl}\" WHERE id = ?")->execute([$id]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

// ============================================================================
// 九、整体双向同步 + 整库快照
// ============================================================================

/**
 * 跑一轮双向同步：先拉后推。
 * 顺序很关键 —— 先把云端较新的改动拉下来，再整体推上去，
 * 否则推送会先把本地旧值写进云端，把云端的新改动冲掉。
 */
function sync_run(?array $tables = null, bool $forceDelete = false): array
{
    $tables = $tables ?: array_keys(sync_table_modes());
    $bid    = sync_batch_start('bidirectional');
    $tot    = ['tables' => [], 'inserted' => 0, 'updated' => 0, 'pushed' => 0,
               'deleted' => 0, 'conflicts' => 0, 'errors' => []];

    foreach ($tables as $t) {
        $pull = sync_pull_table($t);
        $push = sync_push_table($t, $forceDelete);
        $tot['tables'][$t] = ['pull' => $pull, 'push' => $push];
        $tot['inserted']  += (int)($pull['inserted'] ?? 0);
        $tot['updated']   += (int)($pull['updated'] ?? 0);
        $tot['conflicts'] += (int)($pull['conflicts'] ?? 0);
        $tot['pushed']    += (int)($push['pushed'] ?? 0);
        $tot['deleted']   += (int)($push['deleted'] ?? 0);
        if (empty($pull['ok']))  $tot['errors'][] = "{$t} 拉取：" . ($pull['err'] ?? '未知');
        if (empty($push['ok']))  $tot['errors'][] = "{$t} 推送：" . ($push['err'] ?? '未知');
    }

    $tot['ok'] = empty($tot['errors']);
    sync_batch_finish($bid, $tot);
    return $tot;
}

/** 整库快照：把 SQLite 文件传到 Storage（可按时间点回滚） */
function sync_snapshot(): array
{
    $cfg = sync_config();
    $cb  = sync_client(true);
    if (!$cb) return ['ok' => false, 'err' => '未配置 Supabase'];

    if (!defined('DB_FILE') || !is_file(DB_FILE)) {
        return ['ok' => false, 'err' => '找不到数据库文件'];
    }
    $bytes = @file_get_contents(DB_FILE);
    if ($bytes === false) return ['ok' => false, 'err' => '读取数据库文件失败'];

    // 先做一次一致性收尾，避免把 WAL 里的未落盘数据漏掉
    try { db()->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable $e) { }

    $name = 'snapshots/badminton-' . date('Ymd-His') . '.db';
    $up   = $cb->storageUpload($cfg['bucket'], $name, $bytes, 'application/x-sqlite3');
    if (!$up['ok']) {
        return ['ok' => false, 'err' => '上传失败：' . $up['err']
              . '（若提示 bucket 不存在，请到 Supabase → Storage 新建名为 '
              . $cfg['bucket'] . ' 的桶）'];
    }

    // 轮转：超出保留份数的旧快照删掉
    $keep    = max(1, (int)$cfg['snapshot_keep']);
    $removed = 0;
    $list    = $cb->storageList($cfg['bucket'], 'snapshots', 200);
    if (count($list) > $keep) {
        $old = array_slice(array_map(fn($x) => 'snapshots/' . $x['name'], $list), $keep);
        if ($old) {
            $rm = $cb->storageRemove($cfg['bucket'], $old);
            if ($rm['ok']) $removed = count($old);
        }
    }

    $bid = sync_batch_start('snapshot');
    sync_batch_finish($bid, ['ok' => true, 'pushed' => 0, 'inserted' => 0, 'updated' => 0,
                             'conflicts' => 0, 'errors' => []],
                      sprintf('快照 %s（%s 字节），清理旧快照 %d 个', $name, number_format(strlen($bytes)), $removed));

    return ['ok' => true, 'name' => $name, 'size' => strlen($bytes), 'removed' => $removed];
}

/** 列出已有快照 */
function sync_snapshots(): array
{
    $cfg = sync_config();
    $cb  = sync_client(true);
    if (!$cb) return [];
    return $cb->storageList($cfg['bucket'], 'snapshots', 100);
}

// ============================================================================
// 十、操作前校验（用户核心诉求：每步操作前先与云端对比）
// ============================================================================

/**
 * 对单行做「操作前对比」——写操作前调用它，确认本地这一行与云端一致。
 *
 * @param string     $tbl      本地表名
 * @param int        $id       行 id
 * @param array|null $localRow 本地行（不传则自动读取）
 * @return array ['ok'=>bool, 'state'=>'same|cloud_newer|local_newer|conflict|cloud_missing|cloud_deleted|cloud_error',
 *                'action'=>'allow|block|synced', 'msg'=>..., 'cloud'=>行, 'local'=>行]
 */
function sync_guard_check(string $tbl, int $id, ?array $localRow = null): array
{
    $cfg = sync_config();
    if (empty($cfg['enabled'])) {
        return ['ok' => true, 'state' => 'disabled', 'action' => 'allow', 'msg' => '同步未启用，跳过对比'];
    }
    if ((sync_table_modes()[$tbl] ?? 'row') !== 'row') {
        return ['ok' => true, 'state' => 'skipped', 'action' => 'allow', 'msg' => '该表只做总量校验，无需行级对比'];
    }
    $cb = sync_client(true);
    if (!$cb) return ['ok' => true, 'state' => 'cloud_error', 'action' => 'allow', 'msg' => '未配置 Supabase，放行'];

    $localRow = $localRow ?? sync_local_row($tbl, $id);
    $ctbl     = sync_cloud_table($tbl);
    $r = $cb->select($ctbl, ['select' => '*', 'id' => 'eq.' . $id, 'limit' => 1]);

    // 拿不到云端数据时的兜底：绝不能因为「云端抽风」就把业务全堵死
    if (!$r['ok']) {
        sync_guard_log($tbl, $id, 'cloud_error', '查询云端失败：' . $r['err']);
        return ['ok' => true, 'state' => 'cloud_error', 'action' => 'allow',
                'msg' => '云端不可达，已放行（原因：' . $r['err'] . '）'];
    }
    $cloud = $r['json'][0] ?? null;

    // 本地行已不存在（正在被删除）→ 无需比对
    if ($localRow === null) {
        return ['ok' => true, 'state' => 'local_missing', 'action' => 'allow', 'msg' => '本地无此行'];
    }
    if ($cloud === null) {
        return ['ok' => true, 'state' => 'cloud_missing', 'action' => 'allow',
                'msg' => '云端暂无此行（首次同步后会补齐）', 'local' => $localRow];
    }
    if (!empty($cloud['_deleted'])) {
        return ['ok' => true, 'state' => 'cloud_deleted', 'action' => 'allow',
                'msg' => '云端已标记删除此行', 'cloud' => $cloud, 'local' => $localRow];
    }

    $same = sync_row_hash($localRow) === sync_row_hash(sync_cloud_to_local_row($cloud));
    if ($same) {
        return ['ok' => true, 'state' => 'same', 'action' => 'allow',
                'msg' => '与云端一致', 'cloud' => $cloud, 'local' => $localRow];
    }

    $localTm = sync_local_time($localRow);
    $cloudTm = sync_cloud_time_to_local($cloud['_updated_at'] ?? '');
    if ($cloudTm > $localTm) {
        $state = 'cloud_newer';
        $msg   = "云端更新（云端 {$cloudTm} / 本地 {$localTm}），本地数据已过期";
    } elseif ($localTm > $cloudTm) {
        $state = 'local_newer';
        $msg   = "本地更新（本地 {$localTm} / 云端 {$cloudTm}），云端数据已过期";
    } else {
        $state = 'conflict';
        $msg   = "两端时间相同但内容不同，存在冲突（{$localTm}）";
    }

    $mode   = $cfg['guard_mode'] ?: 'warn';
    $action = 'allow';
    if ($mode === 'block') {
        $action = 'block';
    } elseif ($mode === 'cloud' && $state === 'cloud_newer') {
        // 以云端为准：把云端内容写回本地后再放行。
        // 回写同样要抑制入队，否则「刚按云端纠正回来的本地行」会被当成新变更又推回去。
        $pdo   = db();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            sync_suppress_push($tbl);
            sync_update_local_row($tbl, $id, sync_cloud_to_local_row($cloud));
            sync_suppress_pop($tbl);
            if ($ownTx) $pdo->commit();
        } catch (Throwable $e) {
            try { sync_suppress_pop($tbl); } catch (Throwable $e2) { }
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        }
        $action = 'synced';
        $msg   .= ' → 已按「以云端为准」回写本地';
    } else {
        $msg .= ' → 已记录（当前策略：仅告警）';
    }

    sync_guard_log($tbl, $id, $state, $msg);
    if ($state === 'conflict') {
        sync_conflict_write($tbl, $id, $localRow, $cloud, $localTm, $cloudTm);
    }

    return ['ok' => $action !== 'block', 'state' => $state, 'action' => $action,
            'msg' => $msg, 'cloud' => $cloud, 'local' => $localRow];
}

/**
 * 批量校验（页面/后台用）：返回所有不一致的行，不写冲突台账之外的任何数据。
 */
function sync_verify_all(?array $tables = null): array
{
    $tables = $tables ?: array_keys(sync_table_modes());
    $cb = sync_client(true);
    if (!$cb) return ['ok' => false, 'err' => '未配置 Supabase', 'tables' => []];

    $out = ['ok' => true, 'tables' => [], 'diff_total' => 0, 'err' => ''];
    foreach ($tables as $t) {
        $ctbl = sync_cloud_table($t);
        $mode = sync_table_modes()[$t] ?? 'row';

        if ($mode === 'count') {
            $l = sync_local_stat($t, 'created_at');
            $r = $cb->select($ctbl, ['select' => 'id', 'limit' => 1]);
            $st = ['mode' => 'count', 'local_cnt' => $l['cnt'], 'cloud_ok' => $r['ok']];
            $out['tables'][$t] = $st;
            continue;
        }

        $cloud = sync_fetch_cloud_rows($cb, $ctbl, true);
        if ($cloud === null) {
            $out['tables'][$t] = ['mode' => 'row', 'ok' => false, 'err' => $cb->lastError()];
            $out['ok'] = false;
            continue;
        }
        $local = sync_local_rows($t);
        $lb = []; foreach ($local as $x) $lb[(int)$x['id']] = $x;
        $cbk = []; foreach ($cloud as $x) $cbk[(int)$x['id']] = $x;

        $diff = ['local_only' => [], 'cloud_only' => [], 'value_diff' => [], 'cloud_deleted' => []];
        foreach ($lb as $id => $x) {
            if (!isset($cbk[$id])) { $diff['local_only'][] = $id; continue; }
            if (!empty($cbk[$id]['_deleted'])) { $diff['cloud_deleted'][] = $id; continue; }
            if (sync_row_hash($x) !== sync_row_hash(sync_cloud_to_local_row($cbk[$id]))) {
                $diff['value_diff'][] = $id;
            }
        }
        foreach ($cbk as $id => $x) {
            if (!isset($lb[$id]) && empty($x['_deleted'])) $diff['cloud_only'][] = $id;
        }
        $cnt = count($diff['local_only']) + count($diff['cloud_only'])
             + count($diff['value_diff']) + count($diff['cloud_deleted']);
        $out['diff_total'] += $cnt;
        $out['tables'][$t] = ['mode' => 'row', 'ok' => true, 'local' => count($lb),
                              'cloud' => count($cbk), 'diff_cnt' => $cnt, 'diff' => $diff];
    }
    return $out;
}

// ============================================================================
// 十一、辅助表读写
// ============================================================================

function sync_meta_write(string $tbl, array $data): void
{
    $data['updated_at'] = date('Y-m-d H:i:s');
    $keys = array_keys($data);
    $sql  = "INSERT INTO sync_meta(tbl," . implode(',', $keys) . ") VALUES(?" . str_repeat(',?', count($keys) - 1) . ")";
    $sql .= " ON CONFLICT(tbl) DO UPDATE SET " . implode(',', array_map(fn($k) => "{$k}=excluded.{$k}", $keys));
    try {
        db()->prepare($sql)->execute(array_merge([$tbl], array_values($data)));
    } catch (Throwable $e) { }
}

function sync_meta_all(): array
{
    try {
        return db()->query("SELECT * FROM sync_meta ORDER BY tbl")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function sync_batch_start(string $dir): int
{
    try {
        db()->prepare("INSERT INTO sync_log(direction, started_at) VALUES(?,?)")
            ->execute([$dir, date('Y-m-d H:i:s')]);
        return (int)db()->lastInsertId();
    } catch (Throwable $e) {
        return 0;
    }
}

function sync_batch_finish(int $id, array $r, string $detail = ''): void
{
    if (!$id) return;
    try {
        $d = $detail !== '' ? $detail : json_encode([
            'inserted' => $r['inserted'] ?? 0, 'updated' => $r['updated'] ?? 0,
            'pushed' => $r['pushed'] ?? 0, 'deleted' => $r['deleted'] ?? 0,
            'errors' => $r['errors'] ?? [],
        ], JSON_UNESCAPED_UNICODE);
        db()->prepare("UPDATE sync_log SET ended_at=?, ok=?, pushed=?, pulled=?, conflicts=?, detail=? WHERE id=?")
            ->execute([date('Y-m-d H:i:s'), !empty($r['ok']) ? 1 : 0,
                       (int)($r['pushed'] ?? 0), (int)(($r['inserted'] ?? 0) + ($r['updated'] ?? 0)),
                       (int)($r['conflicts'] ?? 0), $d, $id]);
    } catch (Throwable $e) { }
}

function sync_conflict_write(string $tbl, int $id, array $local, array $cloud, string $lt, string $ct): void
{
    try {
        db()->prepare(
            "INSERT INTO sync_conflict(tbl, rid, local_json, cloud_json, local_time, cloud_time, created_at)
             VALUES(?,?,?,?,?,?,?)
             ON CONFLICT(tbl, rid) DO UPDATE SET
               local_json=excluded.local_json, cloud_json=excluded.cloud_json,
               local_time=excluded.local_time, cloud_time=excluded.cloud_time"
        )->execute([$tbl, $id, json_encode($local, JSON_UNESCAPED_UNICODE),
                    json_encode($cloud, JSON_UNESCAPED_UNICODE), $lt, $ct, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) { }
}

function sync_guard_log(string $tbl, int $id, string $state, string $msg): void
{
    try {
        db()->prepare("INSERT INTO sync_log(direction, started_at, ended_at, ok, detail) VALUES('guard',?,?,1,?)")
            ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
                       "{$tbl}#{$id} {$state} {$msg}"]);
    } catch (Throwable $e) { }
}

function sync_conflicts(int $limit = 50): array
{
    try {
        $st = db()->prepare("SELECT * FROM sync_conflict ORDER BY id DESC LIMIT ?");
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function sync_logs(int $limit = 30): array
{
    try {
        $st = db()->prepare("SELECT * FROM sync_log ORDER BY id DESC LIMIT ?");
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

// ============================================================================
// 十二、差异实时推送（增量）
// ============================================================================
//
// 前面那些函数（sync_run / sync_push_table / sync_pull_table）都是「全量」思路：
// 拉整表 → 逐行比对 → 整表推。数据量小的时候够用，但有两个绕不过去的缺点：
//   ① 只能手动或定时触发 —— 改一条数据要等到下一轮才上云；
//   ② 每一轮都要把整表在两端各读一遍，白跑大量网络。
//
// 本节换成「增量」：SQLite 触发器已经把「哪张表、哪一行动过」记进了 sync_queue，
// 推送时只需处理这些行 —— 一两条就是一次轻量请求，于是有条件挂在每个请求的收尾上
// 自动执行（sync_autopush），做到「本地一改，云端几秒内可见」。

/**
 * 挂上「抑制入队」标记。
 *
 * 语义：sync_suppress 里存在 tbl='*' 或该表名的行时，这张表的变更捕获触发器不写 sync_queue。
 * 用途：把云端数据回写本地时，别让这些「本来就和云端一致」的写入又入队。
 *
 * ⚠️ 必须与 sync_suppress_pop() 成对，且在本连接的事务内调用。
 *    只在事务外 push 而不 pop，标记就永久留在表里，该表会**从此不再捕获任何变更**
 *    （静默漏同步，界面上完全看不出来）。sync_flush_queue() 开头有一道清理做兜底。
 */
function sync_suppress_push(string $tbl = '*'): void
{
    try {
        db()->prepare("INSERT OR REPLACE INTO sync_suppress(tbl, ts) VALUES(?, ?)")
            ->execute([$tbl, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) { }
}

/** 摘掉「抑制入队」标记 */
function sync_suppress_pop(string $tbl = '*'): void
{
    try {
        db()->prepare("DELETE FROM sync_suppress WHERE tbl = ?")->execute([$tbl]);
    } catch (Throwable $e) { }
}

/**
 * 清空所有抑制标记。
 * 兜底用：进程在 push 与 pop 之间被强杀（超时、重启）时，标记会残留，
 * 一旦残留该表就再也不入队了 —— 宁可冒着「同步期间被误捕获一次」的风险，也不能漏同步。
 */
function sync_suppress_clear(): void
{
    try { db()->exec("DELETE FROM sync_suppress"); } catch (Throwable $e) { }
}

/** 队列里的待推送条数 */
function sync_queue_count(): int
{
    try {
        return (int)db()->query("SELECT COUNT(*) FROM sync_queue")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** 队列明细（$limit=0 表示不限） */
function sync_queue_list(int $limit = 0): array
{
    try {
        $sql = "SELECT id, tbl, rid, op, created_at, tries, last_err FROM sync_queue ORDER BY id ASC";
        if ($limit > 0) $sql .= " LIMIT " . (int)$limit;
        return db()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** 队列按表分组统计（后台展示用） */
function sync_queue_stat(): array
{
    try {
        $rows = db()->query(
            "SELECT tbl, COUNT(*) AS cnt, MAX(created_at) AS last_at, MAX(tries) AS max_tries, MAX(last_err) AS last_err
               FROM sync_queue GROUP BY tbl ORDER BY cnt DESC, tbl ASC"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $total = 0;
        foreach ($rows as $r) $total += (int)$r['cnt'];
        return ['total' => $total, 'tables' => $rows];
    } catch (Throwable $e) {
        return ['total' => 0, 'tables' => []];
    }
}

/** 出队（推送成功或确认无需推送时调用） */
function sync_queue_done(array $ids): int
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return 0;
    try {
        return (int)db()->exec("DELETE FROM sync_queue WHERE id IN (" . implode(',', $ids) . ")");
    } catch (Throwable $e) {
        return 0;
    }
}

/** 推送失败：记一次重试，队列项保留等下次 */
function sync_queue_fail(array $ids, string $err): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return;
    try {
        db()->prepare("UPDATE sync_queue SET tries = tries + 1, last_err = ?
                        WHERE id IN (" . implode(',', $ids) . ")")
            ->execute([mb_substr($err, 0, 300)]);
    } catch (Throwable $e) { }
}

/**
 * 增量推送：把 sync_queue 里记录的差异推到云端。这就是「差异实时推送」的执行体。
 *
 * 与全量 sync_push_table() 的区别：只动「被改过的那些行」，不读整表、不做全表比对。
 *
 * 几个关键点：
 *   · 队列只记「哪一行动过」，具体值以**本地当前值**为准 —— 所以一秒钟改十次也只推一次，
 *     推的还是最终值，天然合并、天然幂等；
 *   · op='del' 的项推成云端墓碑（_deleted=true），不做物理删除（否则分不清「真删」与「没推上去」）；
 *   · 值已不在同步白名单的行（如 web_setting 里的 SMTP 授权码）直接出队 —— 机密永不出服务器；
 *
 * @param array $opt max=单次处理上限(0=不限)  force=忽略单表删除条数保护
 */
function sync_flush_queue(array $opt = []): array
{
    $res = ['ok' => true, 'pushed' => 0, 'deleted' => 0, 'skipped' => 0,
            'errors' => [], 'queue_left' => 0, 'need_force' => false];

    $cfg = sync_config();
    if (empty($cfg['enabled'])) {
        return array_merge($res, ['ok' => false, 'err' => '同步未启用']);
    }
    $cb = sync_client(true);
    if (!$cb) {
        return array_merge($res, ['ok' => false, 'err' => '未配置 Supabase（URL / service_role key 缺失）']);
    }

    // 兜底：清掉可能残留的抑制标记（残留会让全表停止入队，是静默故障）
    sync_suppress_clear();

    $rows = sync_queue_list((int)($opt['max'] ?? 0));
    if (!$rows) return $res;

    $force = !empty($opt['force']);

    // 自动推送（请求收尾触发）跳过「已连续失败多次」的项：
    // 这类失败通常是云端不可达或证书校验不通过，再试也是白等一个超时，
    // 而它若留在路径上，会让每一次页面访问都慢几秒。
    // 手动推送（后台按钮 / cron）传 auto=0，不受此限制。
    if (!empty($opt['auto'])) {
        $cap  = defined('SYNC_AUTO_MAX_TRIES') ? (int)SYNC_AUTO_MAX_TRIES : 5;
        $rows = array_values(array_filter($rows, fn($r) => (int)($r['tries'] ?? 0) < $cap));
        if (!$rows) {
            return array_merge($res, ['note' => '待重试项均已连续失败 ' . $cap . ' 次以上，自动推送跳过']);
        }
    }

    $modes = sync_table_modes();

    $byTbl = [];
    foreach ($rows as $r) $byTbl[$r['tbl']][] = $r;

    foreach ($byTbl as $tbl => $items) {
        $itemIds = array_column($items, 'id');

        // 表已不在同步清单（例如改名/下线）→ 直接出队，别让它永远堵着
        if (!isset($modes[$tbl])) {
            sync_queue_done($itemIds);
            $res['skipped'] += count($items);
            continue;
        }

        $ctbl   = sync_cloud_table($tbl);
        $setIds = []; $delIds = [];
        foreach ($items as $it) {
            if ($it['op'] === 'del') $delIds[] = (int)$it['rid'];
            else                     $setIds[] = (int)$it['rid'];
        }
        $setIds = array_values(array_unique($setIds));
        $delIds = array_values(array_unique($delIds));

        $upserts = []; $dropIds = [];

        // ---- op=set：按 id 读本地当前值 ----
        if ($setIds) {
            $ph  = implode(',', array_fill(0, count($setIds), '?'));
            $cur = [];
            foreach (sync_local_rows($tbl, "id IN ({$ph})", $setIds) as $r) $cur[(int)$r['id']] = $r;
            foreach ($setIds as $id) {
                $row = $cur[$id] ?? null;
                if ($row === null) { $delIds[] = $id; continue; }                 // 本地已经删了 → 按删除推
                if (!sync_row_allowed($tbl, $row)) { $dropIds[] = $id; continue; } // 敏感行：出队，不上云
                $upserts[] = sync_local_to_cloud_row($tbl, $row);
            }
        }
        $delIds = array_values(array_unique($delIds));

        // ---- 删除保护：单表单次要删太多，停下来让人确认 ----
        // （防的是「本地库被误清空」这类事故把云端数据一并带走；正常单次操作删不了这么多）
        $lim = (int)$cfg['auto_del_limit'];
        if ($lim > 0 && !$force && count($delIds) > $lim) {
            $res['ok']         = false;
            $res['need_force'] = true;
            $res['errors'][]   = sprintf('%s：本次要删 %d 行，超过单次上限 %d 行；确认无误后勾选「强制」再推。',
                                          $tbl, count($delIds), $lim);
            continue;                                  // 该表整体跳过，队列项保留
        }
        foreach ($delIds as $id) $upserts[] = ['id' => $id, '_deleted' => true, '_src' => 'server'];

        // ---- 真正提交 ----
        if ($upserts) {
            $up = $cb->upsert($ctbl, $upserts, sync_upsert_conflict($tbl));
            if (!$up['ok']) {
                $res['ok']       = false;
                $res['errors'][] = $tbl . '：' . $up['err'];
                sync_queue_fail($itemIds, $up['err']); // 保留队列项，下次重试
                // 连接层失败（curl/SSL/超时）说明整个云端都不通，后面的表必然同样失败，
                // 没必要再逐个表各挨一次网络超时 —— 直接收工。
                if (preg_match('/curl|SSL|证书|超时|timed out|refused|resolve/i', (string)$up['err'])) break;
                continue;
            }
            $res['pushed']  += count($upserts);
            $res['deleted'] += count($delIds);
        }
        // 成功（或整表无需推送）→ 出队。敏感行也一并出队，避免反复重试
        sync_queue_done($itemIds);
    }

    // 有实际推送或出错时记一条日志；纯空转不写，免得 sync_log 被高频小推送刷爆
    if ($res['pushed'] > 0 || $res['errors']) {
        $bid = sync_batch_start('flush');
        sync_batch_finish($bid, $res, sprintf('差异推送：成功 %d 行（含删除 %d）、跳过 %d 行、失败 %d 项',
            $res['pushed'], $res['deleted'], $res['skipped'], count($res['errors'])));
    }

    $res['queue_left'] = sync_queue_count();
    return $res;
}

/**
 * 请求收尾自动推送（由 config.php 注册的 shutdown 钩子调用）。
 *
 * 之所以敢这么做：只有 sync_queue 非空时才会走到这里 —— 绝大多数请求没有任何数据变更，
 * 于是连 lib/sync.php 都不会被加载，日常请求的开销接近于零。
 */
function sync_autopush(): array
{
    static $running = false;
    if ($running) return ['ok' => true, 'note' => '本次请求已在推送中'];
    $running = true;
    try {
        $cfg = sync_config();
        if (empty($cfg['enabled']) || empty($cfg['autopush'])) {
            return ['ok' => true, 'note' => '未开启自动推送'];
        }
        $n = sync_queue_count();
        if ($n <= 0) return ['ok' => true, 'note' => '队列为空'];

        // 队列积压过多时跳过：与其让某一个倒霉请求慢慢推完，不如交给定时任务/手动按钮
        $over = (int)$cfg['autopush_skip_over'];
        if ($over > 0 && $n > $over) {
            return ['ok' => true, 'note' => "队列积压 {$n} 条，跳过自动推送（请用定时任务或后台手动推送）"];
        }
        return sync_flush_queue(['max' => (int)$cfg['autopush_max'], 'auto' => true]);
    } catch (Throwable $e) {
        return ['ok' => false, 'err' => $e->getMessage()];
    } finally {
        $running = false;
    }
}
