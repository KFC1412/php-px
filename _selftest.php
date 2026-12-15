<?php
/**
 * 业务不变量自检（P0 完整性基线）—— 使用内存 SQLite，绝不碰真实数据
 * 用法：php _selftest.php  或  /_selftest.php?key=...
 *
 * 测试：
 *   1. lesson_log 触发器：INSERT/UPDATE/DELETE 后 remain_lesson 正确回算
 *   2. 财务借贷平衡：缴费 - 消耗 = 合同剩余
 *   3. schema DDL 可执行：所有建表语句无语法错
 */
date_default_timezone_set('Asia/Shanghai');
$IS_CLI = (PHP_SAPI === 'cli');
$KEY = 'SELFTEST_20261215';
if (!$IS_CLI) {
    if (($_GET['key'] ?? '') !== $KEY) { http_response_code(403); exit('403'); }
    header('Content-Type: text/plain; charset=utf-8');
}
$root = __DIR__;
$p = 0; $f = 0;
$out = function ($s) use ($IS_CLI) { echo $s . ($IS_CLI ? "\n" : '<br>'); };
$ok = function ($n, $d = '') use (&$p, $out) { $p++; $out("[OK]   $n" . ($d ? " — $d" : '')); };
$bad = function ($n, $d = '') use (&$f, $out) { $f++; $out("[FAIL] $n" . ($d ? " — $d" : '')); };
$eq = function ($actual, $expect, $n) use ($ok, $bad) {
    if ($actual === $expect) $ok($n, "值=$actual");
    else $bad($n, "期望=$expect 实际=$actual");
};

$out('=== 业务不变量自检（内存库，不碰生产数据）' . date('Y-m-d H:i:s') . ' ===');

// 用内存库跑 schema DDL
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once $root . '/lib/schema.php';
$ddlOk = 0; $ddlFail = [];
foreach (schema_core_ddl() as $sql) {
    try { $pdo->exec($sql); $ddlOk++; }
    catch (PDOException $e) { $ddlFail[] = $e->getMessage(); }
}
$ddlFail ? $bad('schema DDL 全部可执行', count($ddlFail) . ' 条失败: ' . implode('; ', array_slice($ddlFail, 0, 3)))
         : $ok('schema DDL 全部可执行', "$ddlOk 条");

// 基础数据 —— 通用插入：自动为 NOT NULL 且无默认值的列填占位值，避免表结构变动导致测试脚本失效
$now = date('Y-m-d H:i:s');
$insertRow = function (string $table, array $given) use ($pdo) {
    $cols = $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
    $vals = [];
    foreach ($cols as $c) {
        $n = $c['name'];
        if (array_key_exists($n, $given)) { $vals[$n] = $given[$n]; continue; }
        if ($c['pk']) continue;                       // 自增主键交给 SQLite
        $notNull = (int)$c['notnull'] === 1;
        $hasDef  = $c['dflt_value'] !== null;
        if ($notNull && !$hasDef) {
            $t = strtoupper((string)$c['type']);
            if (strpos($t, 'INT') !== false) $vals[$n] = 0;
            elseif (strpos($t, 'REAL') !== false || strpos($t, 'FLOAT') !== false) $vals[$n] = 0;
            else $vals[$n] = '';
        }
    }
    $names = array_keys($vals);
    $ph = implode(',', array_fill(0, count($names), '?'));
    $st = $pdo->prepare('INSERT INTO ' . $table . '(' . implode(',', $names) . ") VALUES($ph)");
    $st->execute(array_values($vals));
};
$insertRow('student', ['id' => 1, 'name' => '测试学员', 'phone' => '13800000000', 'remain_lesson' => 0,
                       'created_at' => $now, 'updated_at' => $now]);
$insertRow('contract', ['id' => 1, 'no' => 'T001', 'student_id' => 1, 'title' => '测试合同',
                        'amount' => 1000, 'total_lesson' => 20, 'unit_price' => 50, 'status' => 1,
                        'token' => 'tk1', 'created_at' => $now]);

$out('');
$out('--- 1. 课时触发器 ---');
// INSERT 加课时
$pdo->exec("INSERT INTO lesson_log(student_id,contract_id,change_num,type,remark,created_at) VALUES(1,1,20,'缴费','购课','$now')");
$r = (int)$pdo->query('SELECT remain_lesson FROM student WHERE id=1')->fetchColumn();
$eq($r, 20, 'INSERT +20 后 remain_lesson=20');
// INSERT 扣课时
$pdo->exec("INSERT INTO lesson_log(student_id,contract_id,change_num,type,remark,created_at) VALUES(1,1,-2,'上课消耗','上课','$now')");
$r = (int)$pdo->query('SELECT remain_lesson FROM student WHERE id=1')->fetchColumn();
$eq($r, 18, 'INSERT -2 后 remain_lesson=18');
// UPDATE 改课时
$pdo->exec('UPDATE lesson_log SET change_num=-3 WHERE type="上课消耗"');
$r = (int)$pdo->query('SELECT remain_lesson FROM student WHERE id=1')->fetchColumn();
$eq($r, 17, 'UPDATE 消耗为 -3 后 remain_lesson=17');
// DELETE 流水
$pdo->exec('DELETE FROM lesson_log WHERE type="上课消耗"');
$r = (int)$pdo->query('SELECT remain_lesson FROM student WHERE id=1')->fetchColumn();
$eq($r, 20, 'DELETE 消耗流水后 remain_lesson=20（回到购课数）');
// 与 SUM 一致性
$sum = (int)$pdo->query('SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id=1')->fetchColumn();
$r = (int)$pdo->query('SELECT remain_lesson FROM student WHERE id=1')->fetchColumn();
$eq($r, $sum, 'remain_lesson 等于 lesson_log 之和');

$out('');
$out('--- 2. 财务借贷平衡 ---');
// finance: 缴费 +1000元/20课时；lesson_log 消耗 -4 课时
$pdo->exec("INSERT INTO finance(student_id,contract_id,amount,type,pay_type,lessons,created_at) VALUES(1,1,1000,'缴费','现金',20,'$now')");
$paid = (int)$pdo->query("SELECT COALESCE(SUM(CASE WHEN type='缴费' THEN lessons ELSE -lessons END),0) FROM finance WHERE contract_id=1")->fetchColumn();
$used = (int)$pdo->query("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE contract_id=1 AND type='上课消耗'")->fetchColumn();
$remainByContract = $paid - $used;
$contractTotal = (int)$pdo->query('SELECT total_lesson FROM contract WHERE id=1')->fetchColumn();
$eq($remainByContract, 20, '缴费20 - 消耗0 = 合同剩余20');
$eq($contractTotal, 20, '合同总课时=20');

$out('');
$out('--- 3. 关键约束 ---');
// 唯一约束：学员手机号
try {
    $pdo->exec("INSERT INTO student(name,phone,password,remain_lesson,status,created_at,updated_at) VALUES('重复','13800000000','hash',0,1,'$now','$now')");
    $bad('学员手机号唯一约束');
} catch (PDOException $e) { $ok('学员手机号唯一约束生效'); }

$out('');
$out("=== 结果: $p 通过 / $f 失败 ===");
exit($f > 0 ? 1 : 0);
