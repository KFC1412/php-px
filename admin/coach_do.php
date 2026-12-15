<?php
// 教练管理操作处理 - 新增/编辑/删除
require_once __DIR__ . '/../auth.php';
require_admin_login();

// act 优先取 GET，其次 POST（与原来 $_GET['act'] ?? $_POST['act'] ?? '' 等价）
$act = isset($_GET['act']) ? v_get('act', '', false) : v_post('act', '', false);
$pdo = db();

// 删除（GET快速操作）
if ($act === 'del') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $id = v_get_int('id');
    if ($id > 0) {
        // 校验：该教练是否被排课引用（含CSV多值列），被引用则软标记停用而非物理删除
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE coach_id=? OR (',' || coach_ids || ',') LIKE ?");
        $cnt->execute([$id, '%,' . $id . ',%']);
        if ((int)$cnt->fetchColumn() > 0) {
            // 仅改为停用状态
            $pdo->prepare("UPDATE coach SET status=0 WHERE id=?")->execute([$id]);
            log_operation('教练停用', '教练ID=' . $id . ' 已被排课引用，仅停用');
        } else {
            // 无引用可物理删除
            $row = $pdo->query("SELECT avatar FROM coach WHERE id=" . $id)->fetch();
            if ($row && $row['avatar'] && is_file(__DIR__ . '/../' . $row['avatar'])) {
                @unlink(__DIR__ . '/../' . $row['avatar']);
            }
            $pdo->prepare("DELETE FROM coach WHERE id=?")->execute([$id]);
            log_operation('教练删除', '教练ID=' . $id);
        }
        header('Location: ' . site_url('admin/coach.php?msg=ok'));
    }
    exit;
}

// 新增/编辑统一走POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/coach.php'));
    exit;
}
csrf_check();

$id = v_post_int('id');
$name = v_post('name');
$skill = v_post('skill');
$phone = v_post('phone');
$intro = v_post('intro');
$status = v_post_int('status', 1);
$canSignAgreement = v_post_int('can_sign_agreement', 0) === 1 ? 1 : 0;   // 是否可签署合作协议（管理员授权）
// 容错：老库尚未升级（缺 can_sign_agreement 列）时，跳过该字段，保证教练信息仍能保存。
// 正常情况下 config.php 的 SCHEMA_VER 自愈会补上该列，这里是双保险。
try {
    $coachCols = array_column($pdo->query("PRAGMA table_info(coach)")->fetchAll(), 'name');
    $hasAuthCol = in_array('can_sign_agreement', $coachCols, true);
} catch (Throwable $e) { $hasAuthCol = false; }
$hourRate = round(v_post_float('hour_rate'), 2);   // 课时费单价（元/课时）
$oldAvatar = v_post('old_avatar', '', false);
$loginPwd  = v_post('login_pwd');   // 教练登录密码（可选）
// 电子邮箱：空=不接收通知邮件；非空必须合法
$email     = email_norm(v_post('email', '', false));

// 档案字段（性别/出生日期/级别/任职类型）
// ⚠️ 取值规则与 admin/student_do.php 一致：**整块缺失按「未设置/留空」处理**
//    （老表单、脚本调用不带这几个控件也得能用），但只要传了就必须合法，非法值直接拒绝。
$gRaw     = v_post('gender', '', false);
$birthday = trim(v_post('birthday', '', false));
$level    = trim(v_post('level', '', false));
$jRaw     = v_post('job_type', '', false);
$profileOk = ($gRaw === '' || v_in($gRaw, ['0', '1', '2']))
          && ($jRaw === '' || v_in($jRaw, ['0', '1', '2']))
          && profile_birthday_ok($birthday)
          && mb_strlen($level, 'UTF-8') <= LEVEL_MAX_LEN;
$gender   = $gRaw === '' ? GENDER_UNKNOWN : (int)$gRaw;
$jobType  = $jRaw === '' ? JOB_UNSET     : (int)$jRaw;

// 邮箱单独判，给一条明确的提示（混进 err 里看不出是邮箱写错了）
if (!email_ok($email)) {
    header('Location: ' . site_url('admin/coach.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=emailbad'));
    exit;
}

// 后端校验（规则见 lib/validator.php）
// 逐项判断并返回具体错误码，避免只提示"请检查输入"让用户无法定位问题字段。
$backEdit = 'admin/coach.php?act=' . ($id > 0 ? 'edit' : 'add') . '&id=' . $id . '&msg=';
if (!v_name($name)) {
    header('Location: ' . site_url($backEdit . 'badname')); exit;
}
if (!v_len($skill, 2, 100)) {
    header('Location: ' . site_url($backEdit . 'badskill')); exit;
}
if (!v_len($intro, 5, 500)) {
    header('Location: ' . site_url($backEdit . 'badintro')); exit;
}
if (!v_len($phone, 0, 20)) {
    header('Location: ' . site_url($backEdit . 'badphone')); exit;
}
if (!v_between($hourRate, 0, 99999)) {
    header('Location: ' . site_url($backEdit . 'badrate')); exit;
}
if (!v_in($status, [0, 1, 2])) {
    header('Location: ' . site_url($backEdit . 'badstatus')); exit;
}
if (!$profileOk) {
    header('Location: ' . site_url($backEdit . 'badprofile')); exit;
}

// 处理头像：若勾选删除旧头像或上传新头像
$avatar = $oldAvatar;
if (isset($_POST['del_avatar']) && $_POST['del_avatar'] === '1') {
    if ($oldAvatar && is_file(__DIR__ . '/../' . $oldAvatar)) @unlink(__DIR__ . '/../' . $oldAvatar);
    $avatar = '';
}
if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] !== UPLOAD_ERR_NO_FILE) {
    // ⚠️ 不能只在 error===UPLOAD_ERR_OK 时才处理：图片超过 upload_max_filesize(本机 2M) 时
    //    PHP 把 error 置为 UPLOAD_ERR_INI_SIZE，前端若不处理就会「选了图但没反应、也没提示」。
    $backAct = $id > 0 ? 'edit' : 'add';
    $upErr   = (int)$_FILES['avatar']['error'];
    if ($upErr === UPLOAD_ERR_INI_SIZE || $upErr === UPLOAD_ERR_FORM_SIZE) {
        header('Location: ' . site_url('admin/coach.php?act=' . $backAct . '&id=' . $id . '&msg=imgbig'));
        exit;
    }
    if ($upErr !== UPLOAD_ERR_OK) {
        header('Location: ' . site_url('admin/coach.php?act=' . $backAct . '&id=' . $id . '&msg=imgerr'));
        exit;
    }
    try {
        $avatar = save_image('avatar');
        // 替换新头像时删除旧头像
        if ($oldAvatar && $oldAvatar !== $avatar && is_file(__DIR__ . '/../' . $oldAvatar)) {
            @unlink(__DIR__ . '/../' . $oldAvatar);
        }
    } catch (RuntimeException $e) {
        $code = (mb_strpos($e->getMessage(), '过大') !== false || mb_strpos($e->getMessage(), '超过') !== false) ? 'imgbig' : 'imgerr';
        header('Location: ' . site_url('admin/coach.php?act=' . $backAct . '&id=' . $id . '&msg=' . $code));
        exit;
    }
}

// 头像已经落盘，但后面的校验/写库还可能失败。失败时这个新文件就没人引用了，
// 会一直堆在 upload/ 里变成孤儿文件，所以统一用它把"本次新存的"头像清掉（旧头像不动）。
$dropNewAvatar = function () use ($avatar, $oldAvatar) {
    if ($avatar && $avatar !== $oldAvatar && is_file(__DIR__ . '/../' . $avatar)) {
        @unlink(__DIR__ . '/../' . $avatar);
    }
};

// 写入数据库
try {
    $now = date('Y-m-d H:i:s');
    if ($id > 0) {
        // 编辑：如果有传 login_pwd 则更新密码
        if ($loginPwd !== '') {
            if (!v_pwd($loginPwd, 6, 20)) {
                $dropNewAvatar();
                header('Location: ' . site_url('admin/coach.php?act=edit&id=' . $id . '&msg=pwderr'));
                exit;
            }
            $hash = password_hash($loginPwd, PASSWORD_DEFAULT);
            if ($hasAuthCol) {
                $stmt = $pdo->prepare("UPDATE coach SET name=?, avatar=?, intro=?, skill=?, phone=?, email=?, status=?, hour_rate=?, gender=?, birthday=?, level=?, job_type=?, password=?, can_sign_agreement=?, updated_at=? WHERE id=?");
                $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $status, $hourRate, $gender, $birthday, $level, $jobType, $hash, $canSignAgreement, $now, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE coach SET name=?, avatar=?, intro=?, skill=?, phone=?, email=?, status=?, hour_rate=?, gender=?, birthday=?, level=?, job_type=?, password=?, updated_at=? WHERE id=?");
                $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $status, $hourRate, $gender, $birthday, $level, $jobType, $hash, $now, $id]);
            }
            log_operation('教练编辑(含改密)', '教练ID=' . $id . ' ' . $name);
        } else {
            if ($hasAuthCol) {
                $stmt = $pdo->prepare("UPDATE coach SET name=?, avatar=?, intro=?, skill=?, phone=?, email=?, status=?, hour_rate=?, gender=?, birthday=?, level=?, job_type=?, can_sign_agreement=?, updated_at=? WHERE id=?");
                $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $status, $hourRate, $gender, $birthday, $level, $jobType, $canSignAgreement, $now, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE coach SET name=?, avatar=?, intro=?, skill=?, phone=?, email=?, status=?, hour_rate=?, gender=?, birthday=?, level=?, job_type=?, updated_at=? WHERE id=?");
                $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $status, $hourRate, $gender, $birthday, $level, $jobType, $now, $id]);
            }
            log_operation('教练编辑', '教练ID=' . $id . ' ' . $name);
        }
    } else {
        // 新增：手机号必填（作为登录账号），登录密码必填（否则教练无法登录教练端）
        if (!v_phone($phone)) {
            $dropNewAvatar();
            header('Location: ' . site_url('admin/coach.php?act=add&msg=phoneerr'));
            exit;
        }
        if (!v_pwd($loginPwd, 6, 20)) {
            $dropNewAvatar();
            header('Location: ' . site_url('admin/coach.php?act=add&msg=pwderr'));
            exit;
        }
        // 手机号唯一性校验
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM coach WHERE phone=?");
        $cnt->execute([$phone]);
        if ((int)$cnt->fetchColumn() > 0) {
            $dropNewAvatar();
            header('Location: ' . site_url('admin/coach.php?act=add&msg=dup'));
            exit;
        }
        $hash = password_hash($loginPwd, PASSWORD_DEFAULT);
        if ($hasAuthCol) {
            $stmt = $pdo->prepare("INSERT INTO coach(name,avatar,intro,skill,phone,email,password,status,hour_rate,gender,birthday,level,job_type,can_sign_agreement,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $hash, $status, $hourRate, $gender, $birthday, $level, $jobType, $canSignAgreement, $now, $now]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO coach(name,avatar,intro,skill,phone,email,password,status,hour_rate,gender,birthday,level,job_type,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$name, $avatar, $intro, $skill, $phone, $email, $hash, $status, $hourRate, $gender, $birthday, $level, $jobType, $now, $now]);
        }
        log_operation('教练新增', '教练 ' . $name . ' ID=' . $pdo->lastInsertId() . ($email !== '' ? ' 邮箱=' . $email : ''));
    }
    header('Location: ' . site_url('admin/coach.php?msg=ok'));
} catch (PDOException $e) {
    $dropNewAvatar();
    header('Location: ' . site_url('admin/coach.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
}
exit;

