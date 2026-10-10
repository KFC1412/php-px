<?php
/**
 * 后台 —— Supabase 云端同步「动作处理」
 * ============================================================================
 * 约定与其它 *_do.php 一致：只接受 POST、强校验 CSRF、干完活重定向回去，
 * 结果通过 session flash 传递（避免刷新重复提交，也不怕 GET 参数被改）。
 *
 * 耗时提醒：一轮双向同步要跑 20 张表 × (拉+推) 次 HTTP，共享主机上可能几十秒，
 * 所以这里显式放宽 max_execution_time；同时每条错误都原样带回去，方便定位。
 */
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/sync.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/supabase.php'));
    exit;
}
csrf_check();
@set_time_limit(600);      // 同步是长任务，别被 30 秒默认值掐断

/** 把结果写进 flash，页面顶部渲染成一条提示 */
function sync_flash(string $text, string $cls = 'ok'): void
{
    $_SESSION['__sync_flash'] = ['text' => $text, 'cls' => $cls];
}

$act  = (string)($_POST['act'] ?? '');
$back = site_url('admin/supabase.php');

switch ($act) {

    // ------------------------------------------------------------------ 保存配置
    case 'save_config': {
        $old = sync_config();
        $patch = [
            'enabled'       => isset($_POST['enabled']) ? 1 : 0,
            'url'           => trim((string)($_POST['url'] ?? '')),
            'bucket'        => trim((string)($_POST['bucket'] ?? 'badminton-backup')) ?: 'badminton-backup',
            'snapshot_keep' => max(1, min(500, (int)($_POST['snapshot_keep'] ?? 30))),
            'timeout'       => max(5, min(120, (int)($_POST['timeout'] ?? 20))),
            'delete_guard'  => max(1, min(100, (int)($_POST['delete_guard'] ?? 30))),
            'guard_mode'    => in_array($_POST['guard_mode'] ?? '', ['warn','block','cloud'], true)
                               ? (string)$_POST['guard_mode'] : 'warn',
            // 差异实时推送
            'autopush'           => isset($_POST['autopush']) ? 1 : 0,
            'autopush_max'       => max(1, min(5000, (int)($_POST['autopush_max'] ?? 200))),
            'autopush_skip_over' => max(1, min(100000, (int)($_POST['autopush_skip_over'] ?? 500))),
            'auto_del_limit'     => max(0, min(100000, (int)($_POST['auto_del_limit'] ?? 100))),
        ];
        // 钥匙留空 = 不修改（界面上不回显明文，避免肩窥与浏览器缓存泄露）
        $sk = trim((string)($_POST['service_key'] ?? ''));
        $ak = trim((string)($_POST['anon_key'] ?? ''));
        if ($sk !== '') $patch['service_key'] = $sk;
        if ($ak !== '') $patch['anon_key']    = $ak;

        // URL 基本格式校验：填错了要当场说清楚，不然报错只有「请求失败」很难查
        if ($patch['url'] !== '' && !preg_match('#^https?://#i', $patch['url'])) {
            sync_flash('URL 必须以 http:// 或 https:// 开头', 'err');
            header('Location: ' . $back); exit;
        }
        if ($patch['url'] !== '' && stripos($patch['url'], '/rest/v1') !== false) {
            sync_flash('URL 只需填到项目根（如 https://xxx.supabase.co），不要带 /rest/v1', 'err');
            header('Location: ' . $back); exit;
        }

        sync_save_config($patch);
        $changed = [];
        foreach ($patch as $k => $v) {
            if (in_array($k, ['service_key','anon_key'], true)) {
                if ($v !== '') $changed[] = $k . ' 已更新';
                continue;
            }
            if ((string)$old[$k] !== (string)$v) $changed[] = $k;
        }
        sync_flash('配置已保存。' . ($changed ? '变更项：' . implode('、', $changed) : '（内容无变化）'));
        break;
    }

    // ------------------------------------------------------------------ 差异实时推送
    case 'flush': {
        // 清空队列：只在用户明确确认「这些变更不需要上云」时才用（按钮上有二次确认）
        if (!empty($_POST['clear'])) {
            $n = sync_queue_count();
            sync_queue_done(array_column(sync_queue_list(0), 'id'));
            sync_suppress_clear();
            sync_flash("已清空待推送队列：丢弃 {$n} 条变更（它们只留在本地，不会上传云端）。", 'warn');
            break;
        }

        $cb = sync_client(true);
        if (!$cb) { sync_flash('请先填写 Supabase URL 与 service_role key', 'err'); break; }

        $t0 = microtime(true);
        $r  = sync_flush_queue(['force' => !empty($_POST['force'])]);
        $ms = round(microtime(true) - $t0, 1);

        $txt = sprintf('差异推送完成：写入云端 %d 行（其中删除 %d 行）、跳过 %d 行、失败 %d 项，队列剩余 %d 条，耗时 %ss。',
            (int)$r['pushed'], (int)$r['deleted'], (int)$r['skipped'],
            count($r['errors']), (int)$r['queue_left'], $ms);
        if ($r['errors']) $txt .= ' ' . implode('；', array_slice($r['errors'], 0, 4));
        if (!empty($r['need_force'])) {
            $txt .= ' → 若确认这些删除无误，请改用「强制推送」。';
        }
        sync_flash($txt, !empty($r['errors']) ? (!empty($r['need_force']) ? 'warn' : 'err') : 'ok');
        break;
    }

    // ------------------------------------------------------------------ 测试连接
    case 'test': {
        $cb = sync_client(true);
        if (!$cb) { sync_flash('请先填写 Supabase URL 与 service_role key', 'err'); break; }

        $env = Supabase::envInfo();
        $r   = $cb->ping();
        $lines = [];
        $lines[] = '使用通道：' . $r['transport'] . '（curl：' . $env['curl_ext'] . '，allow_url_fopen：' . $env['allow_url_fopen'] . '）';
        foreach ($r['steps'] as $s) {
            $lines[] = ($s['ok'] ? '✔ ' : '✘ ') . $s['name'] . ' —— ' . $s['info'];
        }
        $ok = !empty($r['ok']);
        $lines[] = $ok ? '结论：连接正常，可以开始同步。'
                       : '结论：存在失败项，请按上面提示处理（最常见：表还没建 → 需要先在 SQL Editor 执行 db/supabase_schema.sql）。';
        sync_flash(implode('　｜　', $lines), $ok ? 'ok' : 'err');
        break;
    }

    // ------------------------------------------------------------------ 整库快照
    case 'snapshot': {
        $t0 = microtime(true);
        $r  = sync_snapshot();
        $ms = round(microtime(true) - $t0, 1);
        if (!$r['ok']) {
            sync_flash('快照上传失败：' . $r['err'], 'err');
        } else {
            sync_flash(sprintf('快照已上传：%s（%s KB，耗时 %ss）%s。',
                $r['name'], number_format($r['size'] / 1024, 1), $ms,
                $r['removed'] ? "，同时清理了 {$r['removed']} 份旧快照" : ''));
        }
        break;
    }

    // ------------------------------------------------------------------ 同步
    case 'sync': {
        $mode = (string)($_POST['mode'] ?? 'full');
        $force = !empty($_POST['force']);
        $t0 = microtime(true);

        if ($mode === 'push' || $mode === 'pull') {
            $tables = array_keys(sync_table_modes());
            $bid = sync_batch_start($mode);
            $sum = ['pushed' => 0, 'pulled' => 0, 'inserted' => 0, 'updated' => 0,
                    'deleted' => 0, 'conflicts' => 0, 'errors' => []];
            foreach ($tables as $t) {
                $r = ($mode === 'push') ? sync_push_table($t, $force) : sync_pull_table($t);
                if (empty($r['ok'])) {
                    $sum['errors'][] = "{$t}：" . ($r['err'] ?? '未知错误');
                    continue;
                }
                $sum['pushed']    += (int)($r['pushed'] ?? 0);
                $sum['deleted']   += (int)($r['deleted'] ?? 0);
                $sum['inserted']  += (int)($r['inserted'] ?? 0);
                $sum['updated']   += (int)($r['updated'] ?? 0);
                $sum['conflicts'] += (int)($r['conflicts'] ?? 0);
                $sum['pulled']    += (int)($r['pulled'] ?? 0);
            }
            $sum['ok'] = empty($sum['errors']);
            sync_batch_finish($bid, $sum);
            $mw = $mode === 'push' ? '推送' : '拉取';
            $txt = sprintf('%s完成：写入云端 %d 行，删除传播 %d 行，拉回本地 %d 行（新增 %d / 更新 %d），冲突 %d 条，耗时 %ss。',
                $mw, $sum['pushed'], $sum['deleted'], $sum['pulled'],
                $sum['inserted'], $sum['updated'], $sum['conflicts'], round(microtime(true) - $t0, 1));
            if ($sum['errors']) $txt .= ' 失败：' . implode('；', array_slice($sum['errors'], 0, 5));
            sync_flash($txt, $sum['errors'] ? 'err' : 'ok');
            break;
        }

        // 双向同步
        $r = sync_run(null, $force);
        $txt = sprintf('双向同步完成：拉回 %d 行（新增 %d / 更新 %d），写入云端 %d 行，删除传播 %d 行，冲突 %d 条，耗时 %ss。',
            (int)($r['inserted'] ?? 0) + (int)($r['updated'] ?? 0),
            (int)($r['inserted'] ?? 0), (int)($r['updated'] ?? 0),
            (int)($r['pushed'] ?? 0), (int)($r['deleted'] ?? 0),
            (int)($r['conflicts'] ?? 0), round(microtime(true) - $t0, 1));
        if (!empty($r['errors'])) {
            $txt .= ' 有 ' . count($r['errors']) . ' 张表出错：' . implode('；', array_slice($r['errors'], 0, 5));
            // 删除保护被触发时，把原因原样带给用户，并提示可以勾选「强制」
            foreach ($r['errors'] as $e) {
                if (strpos($e, '删除保护') !== false) $txt .= ' → 确认无误后请使用「仅推送」并勾选强制删除。';
            }
        }
        sync_flash($txt, empty($r['errors']) ? 'ok' : 'err');
        break;
    }

    // ------------------------------------------------------------------ 差异校验
    case 'verify': {
        $r = sync_verify_all();
        if (empty($r['ok']) && !empty($r['err'])) {
            sync_flash('校验失败：' . $r['err'], 'err');
            break;
        }
        $_SESSION['__sync_verify'] = $r;      // 结果留给页面渲染到「各表同步状态」里
        $lines = [];
        foreach ($r['tables'] as $t => $d) {
            if (($d['mode'] ?? '') === 'count') continue;
            if (!empty($d['diff_cnt'])) {
                $lines[] = sprintf('%s %d 处（本地独有 %d / 云端独有 %d / 内容不同 %d）',
                    $t, $d['diff_cnt'], count($d['diff']['local_only']),
                    count($d['diff']['cloud_only']), count($d['diff']['value_diff']));
            }
        }
        sync_flash($lines ? ('校验完成，共 ' . $r['diff_total'] . ' 处差异：' . implode('；', $lines) . '。差异仅展示，未改动任何数据。')
                          : '校验完成：本地与云端完全一致。', $lines ? 'warn' : 'ok');
        break;
    }

    // ------------------------------------------------------------------ 冲突裁决
    case 'resolve': {
        $cid = (int)($_POST['cid'] ?? 0);
        $how = (string)($_POST['how'] ?? '');
        if (!$cid || !in_array($how, ['local','cloud'], true)) {
            sync_flash('参数不合法', 'err');
            break;
        }
        $st = db()->prepare("SELECT * FROM sync_conflict WHERE id = ?");
        $st->execute([$cid]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) { sync_flash('冲突记录不存在', 'err'); break; }

        $cb = sync_client(true);
        if (!$cb) { sync_flash('未配置 Supabase', 'err'); break; }

        if ($how === 'local') {
            // 以本地为准：把本地快照推回云端
            $row = json_decode($c['local_json'], true) ?: [];
            $row['_src'] = 'server';
            unset($row['_rev'], $row['_updated_at']);
            $up = $cb->upsert(sync_cloud_table($c['tbl']), [$row], 'id');
            if (!$up['ok']) { sync_flash('回写云端失败：' . $up['err'], 'err'); break; }
            $msg = '已按「以本地为准」把这一行推回云端';
        } else {
            // 以云端为准：把云端快照写回本地
            $row = json_decode($c['cloud_json'], true) ?: [];
            $local = sync_cloud_to_local_row($row);
            if (!sync_update_local_row($c['tbl'], (int)$c['rid'], $local)) {
                sync_flash('回写本地失败（可能行已被删除）', 'err'); break;
            }
            $msg = '已按「以云端为准」把云端内容写回本地';
        }
        db()->prepare("UPDATE sync_conflict SET resolution = ?, resolved_at = ? WHERE id = ?")
            ->execute([$how === 'local' ? 'local_win' : 'cloud_win', date('Y-m-d H:i:s'), $cid]);
        sync_flash($msg . '（' . $c['tbl'] . ' #' . $c['rid'] . '）');
        break;
    }

    default:
        sync_flash('未知操作', 'err');
}

header('Location: ' . $back);
exit;
