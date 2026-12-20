<?php
// 学员批量导入（v14）
// ============================================================================
// 流程：粘贴/上传 CSV → 逐行校验并预览（标出哪一行不行、为什么）→ 确认导入。
// 校验规则与「开通学员账号」同源（lib/profile.php 的 v_name/v_phone/v_email/guardian_relations），
// 校验不通过的行不阻断其它行；手机号在库里已存在（或同批次重复）的行直接标为跳过。
// 不缓存、不引任何库，CSV 支持 UTF-8（带/不带 BOM）与 Excel 另存的 GBK。
$pageTitle = '学员批量导入';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/batch_guard.php';   // 长任务时间守卫（InfinityFree 10秒上限）
require_admin_login();
$pdo = db();
$admin = current_admin();

/**
 * 列定义（固定顺序，表头可省略）：
 * 姓名,手机号,性别(男/女/留空),出生日期(YYYY-MM-DD/留空),级别,监护人姓名,监护人关系,监护人电话,电子邮箱,来源渠道,初始密码
 */
$COLS = ['姓名', '手机号', '性别', '出生日期', '级别', '监护人姓名', '监护人关系', '监护人电话', '电子邮箱', '来源渠道', '初始密码'];

// 示例 CSV 下载（GET）：必须放在 require header.php 之前处理，否则页面 HTML 已经输出、响应头改不了
// 复用全站统一的 csv_out()（BOM、转义、防公式注入口径一致）
if (($_GET['dl'] ?? '') === 'sample') {
    require_once __DIR__ . '/../lib/export.php';
    csv_out('学员导入示例', $COLS, [
        ['张小明', '13800000001', '男', '2014-05-20', '初级', '张大明', '父亲', '13800000002', 'zhang@example.com', '老生转介绍', '123456'],
        ['李小红', '13800000003', '女', '2013-09-01', '中级', '李大明', '父亲', '13800000004', '', '地推活动', ''],
    ]);
}

require_once __DIR__ . '/header.php';
$MSG_SITE = 'admin.student.import';

/** 把 CSV 文本解析成二维数组（兼容 GBK / UTF-8 BOM） */
function imp_parse_csv(string $raw): array {
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $conv = @mb_convert_encoding($raw, 'UTF-8', 'GBK');
        if (is_string($conv) && $conv !== '') $raw = $conv;
    }
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);   // 去 BOM
    $lines = preg_split('/\n/', $raw);
    $out = [];
    foreach ($lines as $ln) {
        if (trim($ln) === '') continue;
        $cells = str_getcsv($ln, ',', '"', '\\');
        $out[] = array_map(function ($v) { return trim((string)$v); }, $cells);
    }
    return $out;
}

/** 校验一行，返回 [ok, data(或 null), 错误原因] */
function imp_check_row(array $c, PDO $pdo, array &$seenPhones, array $COLS): array {
    $c = array_pad($c, count($COLS), '');
    [$name, $phone, $g, $birthday, $level, $gName, $gRel, $gTel, $email, $source, $pwd] = $c;

    if (!v_name($name)) return [false, null, '姓名不合法（2~20 字）'];
    if (!v_phone($phone)) return [false, null, '手机号不是 11 位有效手机号'];
    if (isset($seenPhones[$phone])) return [false, null, '手机号与本批前面的行重复'];
    $chk = $pdo->prepare("SELECT COUNT(*) FROM student WHERE phone=?");
    $chk->execute([$phone]);
    if ((int)$chk->fetchColumn() > 0) return [false, null, '手机号已被现有学员占用'];

    $gender = GENDER_UNKNOWN;
    if ($g !== '') {
        if ($g === '男') $gender = 1;
        elseif ($g === '女') $gender = 2;
        else return [false, null, '性别只能填「男」或「女」（或留空）'];
    }
    if ($birthday !== '' && !profile_birthday_ok($birthday)) return [false, null, '出生日期格式应为 YYYY-MM-DD，且必须是真实存在的日期'];
    if (mb_strlen($level, 'UTF-8') > LEVEL_MAX_LEN) return [false, null, '级别文字过长（上限 ' . LEVEL_MAX_LEN . ' 字）'];

    // 监护人：成年学员不允许挂监护人（与编辑页一致）；未成年时三项要么都空、要么都合法
    $isMinor = student_is_minor(['birthday' => $birthday]);
    if (!$isMinor) { $gName = $gRel = $gTel = ''; }
    if ($gName === '' && $gTel === '' && $gRel === '') {
        // 允许暂不登记
    } else {
        if (!v_len($gName, 2, 20)) return [false, null, '监护人姓名需 2~20 字'];
        if (!v_in($gRel, guardian_relations())) return [false, null, '监护人关系不在可选范围内（' . implode('/', guardian_relations()) . '）'];
        if (!v_phone($gTel)) return [false, null, '监护人电话不是 11 位有效手机号'];
    }

    $email = email_norm($email);
    if ($email !== '' && !email_ok($email)) return [false, null, '电子邮箱格式不正确'];
    if ($source !== '' && !in_array($source, stu_sources(), true)) return [false, null, '来源渠道不在下拉选项内'];
    if ($pwd === '') $pwd = '123456';
    if (!v_pwd($pwd, 6, 20)) return [false, null, '初始密码需 6~20 位'];

    $seenPhones[$phone] = true;
    return [true, [
        'name' => $name, 'phone' => $phone, 'gender' => $gender, 'birthday' => $birthday, 'level' => $level,
        'guardian_name' => $gName, 'guardian_relation' => $gRel, 'guardian_phone' => $gTel,
        'email' => $email, 'source' => $source, 'password' => $pwd,
    ], ''];
}

$step = 'form';       // form | preview | done
$raw = '';
$rowsOut = [];
$okCount = 0; $badCount = 0;
$doneCount = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $step = v_post('step', 'form', false);
    $raw  = (string)v_post('raw', '', false);

    // 上传文件时以文件内容为准（文件优先）
    if ($step === 'form' && !empty($_FILES['file']['name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
        if ((int)$_FILES['file']['size'] > 512 * 1024) {
            $raw = '';
            $step = 'form';
            $uploadErr = '文件超过 512KB，请分批导入（每次建议不超过 500 行）';
        } else {
            $raw = (string)file_get_contents($_FILES['file']['tmp_name']);
        }
    }

    if ($step === 'form' || $step === 'preview') {
        $step = 'preview';
        $lines = imp_parse_csv($raw);
        // 首行若是表头（含「姓名」「手机」等字样）则跳过
        if ($lines && (mb_strpos(implode('', $lines[0]), '姓名') !== false || mb_strpos(implode('', $lines[0]), '手机') !== false)) {
            array_shift($lines);
        }
        if (count($lines) > 500) $lines = array_slice($lines, 0, 500);
        $seen = [];
        foreach ($lines as $i => $c) {
            [$ok, $data, $why] = imp_check_row($c, $pdo, $seen, $COLS);
            $rowsOut[] = ['no' => $i + 1, 'cells' => array_pad($c, count($COLS), ''), 'ok' => $ok, 'data' => $data, 'why' => $why];
            if ($ok) $okCount++; else $badCount++;
        }
    }

    if ($step === 'done') {
        // 确认导入：用预览时带回的 raw 重新校验一遍，防止页面停留期间数据已变
        $lines = imp_parse_csv($raw);
        if ($lines && (mb_strpos(implode('', $lines[0]), '姓名') !== false || mb_strpos(implode('', $lines[0]), '手机') !== false)) {
            array_shift($lines);
        }
        if (count($lines) > 500) $lines = array_slice($lines, 0, 500);
        $seen = [];
        $now = date('Y-m-d H:i:s');
        $siteName = site_config('site_name') ?: '羽毛球培训中心';
        $processed = 0; $timeUp = false;
        foreach ($lines as $c) {
            // 每 20 行检查执行时间：接近主机上限就优雅停止，剩余行提示分批
            if ((++$processed % 20) === 0 && batch_time_up(8.0)) { $timeUp = true; break; }
            [$ok, $d, $why] = imp_check_row($c, $pdo, $seen, $COLS);
            if (!$ok) { $badCount++; continue; }
            try {
                $pdo->prepare("INSERT INTO student(name,phone,email,password,remain_lesson,status,gender,birthday,level,guardian_name,guardian_relation,guardian_phone,created_at,updated_at,source) VALUES(?,?,?,?,0,1,?,?,?,?,?,?,?,?,?)")
                    ->execute([$d['name'], $d['phone'], $d['email'], password_hash($d['password'], PASSWORD_DEFAULT),
                               $d['gender'], $d['birthday'], $d['level'], $d['guardian_name'], $d['guardian_relation'],
                               $d['guardian_phone'], $now, $now, $d['source']]);
                $newId = (int)$pdo->lastInsertId();
                $doneCount++;
                notice_to_student($newId, '账号已开通', '欢迎您加入' . $siteName . '，初始密码：' . $d['password'] . '，请尽快登录后修改。', false);
            } catch (PDOException $e) {
                $badCount++;
            }
        }
        log_operation('学员批量导入', '导入成功 ' . $doneCount . ' 人，跳过 ' . $badCount . ' 行' . ($timeUp ? '（达执行时限，剩余未处理）' : ''));
        if ($timeUp) {
            $uploadErr = '本次已处理 ' . $processed . ' 行（成功 ' . $doneCount . '），接近服务器执行时限已自动停止；' .
                         '请将其余学员另存为 CSV 分批导入（每批建议不超过 200 行）。已导入的不会重复。';
        }
        $step = 'done';
    }
}

?>
<div class="card">
    <h2>学员批量导入</h2>
    <?= msg_html($MSG_SITE) ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/student.php') ?>">学员列表</a>
        <a href="<?= site_url('admin/people.php') ?>">人员管理</a>
    </div>
    <div class="msg info">
        <b>CSV 列顺序（固定，首行表头可省略）</b>：<?= xclean(implode(' , ', $COLS)) ?><br>
        · 性别填「男 / 女」或留空；出生日期 YYYY-MM-DD；未成年学员可带监护人三项（姓名/关系/电话，要么都填要么都空）；
        · 初始密码留空默认 <code>123456</code>；手机号已存在或重复的行会自动跳过并标红；
        · <a href="<?= site_url('admin/student_import.php?dl=sample') ?>">下载示例 CSV</a>（Excel 另存的 GBK CSV 也能识别，单次最多 500 行）。
    </div>
</div>

<?php if ($step === 'form'): ?>
<div class="card">
    <h2>第一步：粘贴或上传</h2>
    <?php if (!empty($uploadErr)): ?><div class="msg err"><?= xclean($uploadErr) ?></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data" action="<?= site_url('admin/student_import.php') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="form">
        <div class="form-row">
            <label>上传 CSV 文件</label>
            <div class="ctrl"><input type="file" name="file" accept=".csv,.txt,text/csv,text/plain">
                <div class="hint">选择文件后，下面文本框可留空（文件优先）</div></div>
        </div>
        <div class="form-row">
            <label>或直接粘贴</label>
            <div class="ctrl"><textarea name="raw" rows="8" placeholder="张小明,13800000001,男,2014-05-20,初级,张大明,父亲,13800000002,,老生转介绍,123456&#10;李小红,13800000003,女,2013-09-01,中级,,,&#10;……"></textarea></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">下一步：校验并预览</button>
                <a href="<?= site_url('admin/student.php') ?>" class="btn gray">返回学员列表</a></div>
        </div>
    </form>
</div>

<?php elseif ($step === 'preview'): ?>
<div class="card">
    <h2>第二步：校验预览（可导入 <?= $okCount ?> 行，有问题 <?= $badCount ?> 行）</h2>
    <?php if (!$rowsOut): ?>
        <div class="msg warn">没有解析到任何数据行，请检查粘贴内容或 CSV 文件。</div>
        <a href="<?= site_url('admin/student_import.php') ?>" class="btn gray">重新填写</a>
    <?php else: ?>
    <div class="table-wrap"><table class="grid">
        <tr><th>行号</th><th>状态</th><th>姓名</th><th>手机号</th><th>性别</th><th>出生日期</th><th>级别</th><th>监护人</th><th>邮箱</th><th>来源</th><th>问题</th></tr>
        <?php foreach ($rowsOut as $r): ?>
        <tr<?= $r['ok'] ? '' : ' style="background:#fff5f5"' ?>>
            <td><?= (int)$r['no'] ?></td>
            <td><?= $r['ok'] ? '<span class="badge green">通过</span>' : '<span class="badge red">跳过</span>' ?></td>
            <td><?= xclean((string)$r['cells'][0]) ?></td>
            <td><?= xclean((string)$r['cells'][1]) ?></td>
            <td><?= xclean((string)$r['cells'][2]) ?></td>
            <td><?= xclean((string)$r['cells'][3]) ?></td>
            <td><?= xclean((string)$r['cells'][4]) ?></td>
            <td style="font-size:12px"><?= xclean(trim(implode(' / ', array_slice($r['cells'], 5, 3)), ' /')) ?></td>
            <td style="font-size:12px"><?= xclean((string)$r['cells'][8]) ?></td>
            <td style="font-size:12px"><?= xclean((string)$r['cells'][9]) ?></td>
            <td style="font-size:12px;color:#c62828"><?= xclean($r['why']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <form method="post" action="<?= site_url('admin/student_import.php') ?>" style="margin-top:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="done">
        <textarea name="raw" style="display:none"><?= xclean($raw) ?></textarea>
        <?php if ($okCount > 0): ?>
            <button type="submit" onclick="return confirm('将向系统写入 <?= $okCount ?> 名学员账号，确定导入？')">确认导入 <?= $okCount ?> 名学员</button>
        <?php else: ?>
            <span style="color:#c62828">没有可导入的行，请修改后重试。</span>
        <?php endif; ?>
        <a href="<?= site_url('admin/student_import.php') ?>" class="btn gray">重新填写</a>
    </form>
    <?php endif; ?>
</div>

<?php else: /* done */ ?>
<div class="card">
    <h2>导入完成</h2>
    <div class="msg ok">成功导入 <b><?= $doneCount ?></b> 名学员<?= $badCount > 0 ? '，跳过 ' . $badCount . ' 行（手机号已占用/格式不合法/写入失败）' : '' ?>。初始密码均已按 CSV 中的值（留空为 123456）设置。</div>
    <div class="btnbar">
        <a href="<?= site_url('admin/student.php') ?>" class="btn">查看学员列表</a>
        <a href="<?= site_url('admin/student_import.php') ?>" class="btn gray">继续导入</a>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>