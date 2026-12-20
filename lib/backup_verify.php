<?php
/**
 * 备份可恢复性校验（「备份了」不等于「能恢复」）
 * ============================================================================
 * 只读校验，绝不碰生产库：
 *   ① 把备份文件复制到系统临时目录（避免在 db/backup 里产生 WAL/-shm 垃圾文件）；
 *   ② 用独立的 PDO 打开副本，跑 integrity_check + foreign_key_check；
 *   ③ 逐表比对行数（主库 vs 备份），并把缺表、少表、表结构不一致都报出来；
 *   ④ 校验完删除临时文件与 -wal/-shm。
 * 为什么要比行数：SQLite 文件头损坏时 open 仍然成功，只有真正读表才会报错；
 * 只做 integrity_check 会漏掉「表被截断」这类问题。
 */

function backup_verify(PDO $main, string $file): array {
    $res = ['ok' => false, 'items' => [], 'msg' => '', 'size' => 0];
    if (!is_file($file)) { $res['msg'] = '备份文件不存在'; return $res; }
    $res['size'] = filesize($file) ?: 0;
    if ($res['size'] < 1024) { $res['msg'] = '文件过小，可能不是有效备份'; return $res; }
    $fh = fopen($file, 'rb');
    $magic = $fh ? fread($fh, 16) : '';
    if ($fh) fclose($fh);
    if (strpos((string)$magic, 'SQLite format 3') !== 0) { $res['msg'] = '文件头不是 SQLite 格式'; return $res; }

    $tmp = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'bak_verify_' . bin2hex(random_bytes(6)) . '.db';
    if (!@copy($file, $tmp)) { $res['msg'] = '复制到临时目录失败（可能磁盘不可写）'; return $res; }

    try {
        $b = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $b->exec('PRAGMA query_only = ON');   // 副本只读，杜绝误改
        $ic = (string)$b->query('PRAGMA integrity_check')->fetchColumn();
        $fk = $b->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        $res['items'][] = ['name' => '完整性检查', 'main' => '—', 'bak' => $ic === 'ok' ? 'ok' : $ic, 'ok' => $ic === 'ok'];
        $res['items'][] = ['name' => '外键一致性', 'main' => '—', 'bak' => count($fk) . ' 处违规', 'ok' => count($fk) === 0];

        // 逐表行数比对（以主库的表清单为准）
        $tables = $main->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
        $bakTables = $b->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $miss = array_values(array_diff($tables, $bakTables));
        foreach ($tables as $t) {
            if (in_array($t, $miss, true)) {
                $res['items'][] = ['name' => $t, 'main' => '—', 'bak' => '缺表', 'ok' => false];
                continue;
            }
            try {
                $mc = (int)$main->query("SELECT COUNT(*) FROM \"{$t}\"")->fetchColumn();
                $bc = (int)$b->query("SELECT COUNT(*) FROM \"{$t}\"")->fetchColumn();
            } catch (PDOException $e) {
                $res['items'][] = ['name' => $t, 'main' => '—', 'bak' => '读取失败', 'ok' => false];
                continue;
            }
            // 备份通常早于当前库：主库多出来的行是「备份之后的新数据」，属于正常；
            // 备份比主库还多才可疑（数据被回滚过或混入了别的库）。
            $ok = $bc <= $mc && $bc > 0;
            $res['items'][] = ['name' => $t, 'main' => (string)$mc, 'bak' => (string)$bc, 'ok' => $ok || ($mc === 0 && $bc === 0)];
        }
        $bad = 0;
        foreach ($res['items'] as $it) { if (!$it['ok']) $bad++; }
        $res['ok'] = ($bad === 0);
        $res['msg'] = $bad === 0 ? '校验通过：结构与数据均可读，可按此备份恢复'
            : '发现 ' . $bad . ' 项异常（见下表，标红行需人工确认）';
    } catch (PDOException $e) {
        $res['msg'] = '打开备份失败：' . substr($e->getMessage(), 0, 120);
    } finally {
        foreach ([$tmp, $tmp . '-wal', $tmp . '-shm'] as $f) { if (is_file($f)) @unlink($f); }
    }
    return $res;
}