<?php
// 管理员教练管理 - 列表+新增/编辑表单+授课统计
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

$statusMap = [1=>'在职', 2=>'休假', 0=>'停用'];

if ($act === 'add' || $act === 'edit') {
    // 显示新增/编辑表单
    $coach = ['name'=>'','avatar'=>'','intro'=>'','skill'=>'','phone'=>'','status'=>1,'hour_rate'=>0];
    if ($act === 'edit' && $id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM coach WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) { echo msg_raw('教练不存在', 'err'); require __DIR__ . '/footer.php'; exit; }
        $coach = $row;
    }
    ?>
    <div class="card">
        <h2><?= $act === 'add' ? '新增教练' : '编辑教练：' . xclean($coach['name']) ?></h2>
<?= msg_html('admin.coach.form') ?>
        <form action="<?= site_url('admin/coach_do.php') ?>" method="post" enctype="multipart/form-data" onsubmit="return checkCoach()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= $act ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="old_avatar" value="<?= xclean($coach['avatar']) ?>">
            <div class="form-row">
                <label>姓名</label>
                <div class="ctrl"><input type="text" name="name" id="name" maxlength="20" required value="<?= xclean($coach['name']) ?>"></div>
            </div>
            <div class="form-row">
                <label>头像</label>
                <div class="ctrl">
                    <input type="file" name="avatar" id="avatarInput" accept="image/jpeg,image/png,image/webp,image/gif">
                    <?php if ($coach['avatar']): ?>
                        <img src="<?= site_url($coach['avatar']) ?>" style="width:60px;height:60px;border:1px solid #ddd;vertical-align:middle">
                        <label><input type="checkbox" name="del_avatar" value="1"> 删除头像</label>
                    <?php endif; ?>
                    <div id="avatarTip" class="hint">支持 jpg/png/webp/gif。选择后会在浏览器里自动压缩到 20KB 以内再上传，可直接选手机原图。</div>
                    <div id="avatarPrev" style="margin-top:6px"></div>
                </div>
            </div>
            <div class="form-row">
                <label>擅长项目</label>
                <div class="ctrl"><input type="text" name="skill" id="skill" maxlength="100" required value="<?= xclean($coach['skill']) ?>"></div>
            </div>
<?= profile_fields_html($coach, true) ?>
            <div class="form-row">
                <label>课时费单价</label>
                <div class="ctrl"><input type="number" step="0.01" min="0" max="99999" name="hour_rate" id="hour_rate" value="<?= xclean((float)$coach['hour_rate'] > 0 ? $coach['hour_rate'] : '') ?>" placeholder="元 / 课时，留空或 0 表示未设置">
                <div class="hint">用于「课酬结算」：应发金额 = 当月已完成课时数 × 此单价。留空则结算页会提示未设置单价。</div></div>
            </div>
            <div class="form-row">
                <label>联系电话</label>
                <div class="ctrl"><input type="tel" name="phone" id="phone" maxlength="11" required value="<?= xclean($coach['phone']) ?>" placeholder="11位手机号，作为教练登录账号">
                <div class="hint">手机号将作为教练登录账号，必须 11 位手机号且不与其他教练重复</div></div>
            </div>
<?= email_field_html($coach) ?>
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl"><input type="text" name="login_pwd" id="login_pwd" maxlength="20" <?= $act==='add'?'required':'' ?> placeholder="<?= $act==='add' ? '必填，6-20位' : '留空则不修改，填则更新' ?>">
                <div class="hint">教练用此密码+手机号登录教练端查看排课与学员信息</div></div>
            </div>
            <div class="form-row">
                <label>个人简介</label>
                <div class="ctrl"><textarea name="intro" id="intro" maxlength="500" required><?= xclean($coach['intro']) ?></textarea></div>
            </div>
            <div class="form-row">
                <label>状态</label>
                <div class="ctrl"><select name="status" id="status">
                    <?php foreach ($statusMap as $k => $v): ?>
                        <option value="<?= $k ?>" <?= (int)$coach['status']===$k?'selected':'' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>账号权限</label>
                <div class="ctrl">
                    <input type="hidden" name="can_sign_agreement" value="0">
                    <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                        <input type="checkbox" name="can_sign_agreement" value="1"
                               <?= (int)($coach['can_sign_agreement'] ?? 0) === 1 ? 'checked' : '' ?>>
                        可签署合作协议
                    </label>
                    <div style="color:#8a9099;font-size:12px;margin-top:4px">勾选后，该教练可在教练端查看并签署合作协议；未勾选则无权访问签署入口。</div>
                </div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/coach.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script src="<?= site_url('static/js/profile.js') ?>"></script>
    <script>
    // 头像「选图即压缩」：手机原图动辄 3~8MB，而服务器 upload_max_filesize 只有 2M，
    // 超限的上传会被 PHP 直接丢弃（$_FILES.error=1），表现为"选了图却什么都没发生"。
    // 所以先在浏览器里用 canvas 压到 20KB 以内（自动缩放+降质量），再作为真正上传的文件提交。
    // 若浏览器不支持 canvas/DataTransfer，则静默退回原图 —— 服务端 save_image() 仍会再压一次。
    (function () {
        var LIMIT = <?= (int)UPLOAD_IMG_MAX_BYTES ?>;
        var MAXW = 800, MINW = 160, MINQ = 0.2;
        var input = document.getElementById('avatarInput');
        var tip   = document.getElementById('avatarTip');
        var prev  = document.getElementById('avatarPrev');
        if (!input || !tip || !document.createElement('canvas').getContext) return;

        function kb(n) { return (n / 1024).toFixed(1) + 'KB'; }

        input.addEventListener('change', function () {
            var f = input.files && input.files[0];
            if (!f) return;
            if (f.type && f.type.indexOf('image/') !== 0) return;
            window.__avatarBusy = 1;
            tip.textContent = '正在压缩…（原图 ' + kb(f.size) + '）';
            compress(f).then(function (r) {
                var replaced = false;
                try {
                    var out = (typeof File !== 'undefined') ? new File([r.blob], r.name, {type: 'image/jpeg'}) : r.blob;
                    var dt = new DataTransfer();
                    dt.items.add(out);
                    input.files = dt.files;      // 用压缩结果替换待上传文件
                    replaced = true;
                } catch (e) { /* 老浏览器不支持替换，交由服务端压缩 */ }
                tip.textContent = '已压缩：' + kb(r.orig) + ' → ' + kb(r.size) +
                    '（' + r.w + '×' + r.h + '，' + (replaced ? '将上传压缩后的图片' : '此浏览器无法替换文件，将按原图上传') + '）';
                prev.innerHTML = '';
                var im = new Image();
                im.src = URL.createObjectURL(r.blob);
                im.style.cssText = 'width:60px;height:60px;border:1px solid #ddd;object-fit:cover;vertical-align:middle';
                prev.appendChild(im);
                window.__avatarBusy = 0;
            }).catch(function () {
                tip.textContent = '本地压缩不可用，将按原图上传（服务端仍会压缩到 20KB 以内）';
                window.__avatarBusy = 0;
            });
        });

        // 压缩核心：先在最大宽度下从高质量往低试，仍超标就按 0.8 缩小尺寸重来（与后端同一套策略）
        function compress(file) {
            return new Promise(function (resolve, reject) {
                var url = URL.createObjectURL(file), img = new Image();
                img.onload = function () {
                    URL.revokeObjectURL(url);
                    var w = img.naturalWidth, h = img.naturalHeight;
                    if (!w || !h) { reject(new Error('bad image')); return; }
                    var cv = document.createElement('canvas');
                    var ctx = cv.getContext('2d');
                    var floorW = Math.min(MINW, w);
                    var best = null, curW = 0, curH = 0;

                    function draw(mw) {
                        curW = mw;
                        curH = Math.max(1, Math.round(h * mw / w));
                        cv.width = curW; cv.height = curH;
                        ctx.fillStyle = '#fff';                    // 透明区铺白，与后端一致
                        ctx.fillRect(0, 0, curW, curH);
                        ctx.drawImage(img, 0, 0, curW, curH);
                    }
                    function finish() {
                        if (!best) { reject(new Error('encode failed')); return; }
                        resolve({blob: best, size: best.size, orig: file.size, w: curW, h: curH,
                                 name: (file.name || 'avatar').replace(/\.[^.]+$/, '') + '.jpg'});
                    }
                    function tryQuality(mw, q) {
                        draw(mw);
                        cv.toBlob(function (b) {
                            if (!b) { reject(new Error('toBlob failed')); return; }
                            best = b;
                            if (b.size <= LIMIT) { finish(); return; }
                            if (q > MINQ) { tryQuality(mw, Math.max(MINQ, q - 0.1)); return; }
                            if (mw <= floorW) { finish(); return; }   // 已到最小宽度，取最小结果
                            tryQuality(Math.max(floorW, Math.round(mw * 0.8)), 0.85);
                        }, 'image/jpeg', q);
                    }
                    tryQuality(Math.min(MAXW, w), 0.85);
                };
                img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode failed')); };
                img.src = url;
            });
        }
    })();

    function checkCoach() {
        // 图片还在压缩时提交会绕过压缩，直接拦住
        if (window.__avatarBusy) { alert('头像正在压缩，请稍候一两秒再点保存'); return false; }
        var n = document.getElementById('name').value.trim();
        var s = document.getElementById('skill').value.trim();
        var i = document.getElementById('intro').value.trim();
        var p = document.getElementById('phone').value.trim();
        var pw = document.getElementById('login_pwd').value;
        var isAdd = <?= $act==='add' ? 'true' : 'false' ?>;
        if (n.length < 2) { alert('姓名至少2个字'); return false; }
        if (s.length < 2) { alert('请填写擅长项目'); return false; }
        if (i.length < 5) { alert('简介至少5个字'); return false; }
        if (!/^1[3-9]\d{9}$/.test(p)) { alert('请填写正确的11位手机号（作为教练登录账号）'); return false; }
        if (isAdd && (pw.length < 6 || pw.length > 20)) { alert('登录密码必填，且长度需6-20位'); return false; }
        if (!isAdd && pw.length > 0 && (pw.length < 6 || pw.length > 20)) { alert('登录密码长度需6-20位'); return false; }
        return true;
    }
    </script>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}

// 列表：本月授课次数+学员数量
// 筛选（姓名/性别/级别/任职类型/状态）—— ⚠️ 性别与任职类型的「未设置」也是合法筛选值（'0'），
// 所以判定一律写 !==''，不能写成 if ($x)（那样选「未设置」会被当成没选）。
$kwFilter     = trim($_GET['kw'] ?? '');
$genderFilter = trim((string)($_GET['gender'] ?? ''));
if (!v_in($genderFilter, ['0', '1', '2'])) { $genderFilter = ''; }
$jobFilter    = trim((string)($_GET['job_type'] ?? ''));
if (!v_in($jobFilter, ['0', '1', '2'])) { $jobFilter = ''; }
$levelFilter  = trim($_GET['level'] ?? '');
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!v_in($statusFilter, ['0', '1', '2'])) { $statusFilter = ''; }

$csql = "SELECT * FROM coach WHERE IFNULL(deleted_at,'') = ''";
$cparams = [];
if ($kwFilter !== '') { $csql .= " AND (name LIKE ? OR phone LIKE ? OR skill LIKE ?)";
    $cparams[] = '%' . $kwFilter . '%'; $cparams[] = '%' . $kwFilter . '%'; $cparams[] = '%' . $kwFilter . '%'; }
if ($genderFilter !== '') { $csql .= " AND gender=?";   $cparams[] = (int)$genderFilter; }
if ($jobFilter !== '')    { $csql .= " AND job_type=?"; $cparams[] = (int)$jobFilter; }
if ($levelFilter !== '')  { $csql .= " AND level LIKE ?"; $cparams[] = '%' . $levelFilter . '%'; }
if ($statusFilter !== '') { $csql .= " AND status=?";   $cparams[] = (int)$statusFilter; }
$csql .= " ORDER BY status ASC, id ASC";
$cst = $pdo->prepare($csql);
$cst->execute($cparams);
$coaches = $cst->fetchAll();

$coaTips = [];
if ($kwFilter !== '')     { $coaTips[] = '关键词 ' . $kwFilter; }
if ($genderFilter !== '') { $coaTips[] = '性别 ' . gender_text((int)$genderFilter); }
if ($jobFilter !== '')    { $coaTips[] = '任职 ' . coach_job_text((int)$jobFilter); }
if ($levelFilter !== '')  { $coaTips[] = '级别 ' . $levelFilter; }
if ($statusFilter !== '') { $coaTips[] = '状态 ' . ($statusMap[(int)$statusFilter] ?? $statusFilter); }
$coaHasFilter = (bool)$coaTips;

// 联动：列表里的「性别 / 级别 / 任职类型」点一下就按该值筛选（再点一次取消），
// 并保留当前其它筛选条件（关键词/状态等），避免每次筛选都从头再填一遍。
// ⚠️ 一定要带上当前全部筛选参数再叠加本次条件，否则点「兼职」会把已选的关键词/状态冲掉。
$coaQ = $_GET;
unset($coaQ['act'], $coaQ['id']);   // 列表页不接受 view/edit 的 act/id
$coaFilterUrl = function (array $over) use ($coaQ): string {
    $qs = $coaQ;
    foreach ($over as $k => $v) {
        if ($v === null || $v === '') { unset($qs[$k]); } else { $qs[$k] = (string)$v; }
    }
    $q = http_build_query($qs);
    return site_url('admin/coach.php' . ($q !== '' ? '?' . $q : ''));
};

// 统计每位教练本月授课次数与不同学员数
$monthStart = date('Y-m-01 00:00:00');
$monthEnd = date('Y-m-t 23:59:59');
?>
<div class="card">
    <h2>教练管理</h2>
    <div class="btnbar"><a href="<?= site_url('admin/coach.php?act=add') ?>" class="btn">新增教练</a></div>
    <?php if ($coaHasFilter): ?>
        <div class="rel">
            <b>当前筛选：</b><?= xclean(implode(' / ', $coaTips)) ?>（共 <?= count($coaches) ?> 人）
            <a href="<?= site_url('admin/coach.php') ?>">清除筛选</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <input type="text" name="kw" placeholder="姓名/手机/擅长" value="<?= xclean($kwFilter) ?>" style="width:auto;display:inline-block">
        <input type="text" name="level" placeholder="级别" value="<?= xclean($levelFilter) ?>" style="width:auto;display:inline-block">
        <select name="gender" style="width:auto;display:inline-block">
            <option value="">全部性别</option>
            <?php foreach (gender_options() as $gk => $gv): ?>
                <option value="<?= $gk ?>" <?= $genderFilter === (string)$gk ? 'selected' : '' ?>><?= xclean($gv) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="job_type" style="width:auto;display:inline-block">
            <option value="">全部任职类型</option>
            <?php foreach (coach_job_options() as $jk => $jv): ?>
                <option value="<?= $jk ?>" <?= $jobFilter === (string)$jk ? 'selected' : '' ?>><?= xclean($jv) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <?php foreach ($statusMap as $k => $v): ?>
                <option value="<?= $k ?>" <?= $statusFilter === (string)$k ? 'selected' : '' ?>><?= xclean($v) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>ID</th><th>姓名</th><th>头像</th><th>性别</th><th>年龄</th><th>级别</th><th>任职类型</th><th>擅长</th><th>电话</th><th>邮箱</th>
            <th>本月授课</th><th>学员数</th><th>状态</th><th>签署权限</th><th>操作</th>
        </tr>
        <?php if (!$coaches): ?>
            <tr><td colspan="14" style="color:#999;text-align:center">暂无教练</td></tr>
        <?php else: foreach ($coaches as $k):
            $cid = (int)$k['id'];
            // 教练归属匹配（含CSV多值列）
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE (coach_id=? OR (',' || coach_ids || ',') LIKE ?) AND start_time BETWEEN ? AND ? AND status=1");
            $cnt->execute([$cid, '%,' . $cid . ',%', $monthStart, $monthEnd]);
            $teachCnt = (int)$cnt->fetchColumn();
            // 学员数：展开所有关联排课的学员（含CSV多值列）后去重
            $stuSet = [];
            $rows = $pdo->prepare("SELECT student_id, student_ids FROM schedule WHERE (coach_id=? OR (',' || coach_ids || ',') LIKE ?) AND status<>3");
            $rows->execute([$cid, '%,' . $cid . ',%']);
            foreach ($rows->fetchAll() as $rw) {
                foreach (sched_id_list($rw, 'student_ids', 'student_id') as $sid2) { $stuSet[$sid2] = true; }
            }
            $stuCnt = count($stuSet);
            $cls = [1=>'green', 2=>'orange', 0=>'gray'];
        ?>
            <tr>
                <td><?= $cid ?></td>
                <td><?= xclean($k['name']) ?></td>
                <td><?php if ($k['avatar']): ?><img src="<?= site_url($k['avatar']) ?>" style="width:40px;height:40px;border:1px solid #ddd"><?php else: ?>无图<?php endif; ?></td>
                <td><?php $gf = (string)(int)$k['gender']; ?><a href="<?= $coaFilterUrl(['gender' => $genderFilter === $gf ? null : $gf]) ?>" title="按此性别筛选（再点一次取消）" style="text-decoration:none"><?= gender_html($k['gender']) ?></a></td>
                <td><?= $k['birthday'] === '' ? '<span style="color:#999">—</span>' : '<span title="出生日期 ' . xclean($k['birthday']) . '">' . xclean(age_text($k['birthday'])) . '</span>' ?></td>
                <td><?php $lv = trim((string)$k['level']); ?><?php if ($lv !== ''): ?><a href="<?= $coaFilterUrl(['level' => $levelFilter === $lv ? null : $lv]) ?>" title="按此级别筛选（再点一次取消）"><?= level_html($k['level']) ?></a><?php else: ?><?= level_html($k['level']) ?><?php endif; ?></td>
                <td><?php $jf = (string)(int)$k['job_type']; ?><a href="<?= $coaFilterUrl(['job_type' => $jobFilter === $jf ? null : $jf]) ?>" title="按此任职类型筛选（再点一次取消）" style="text-decoration:none"><?= coach_job_html($k['job_type']) ?></a></td>
                <td><?= xclean($k['skill']) ?></td>
                <td><?= xclean($k['phone']) ?></td>
                <td><?php $em = trim((string)($k['email'] ?? '')); ?><?= $em === '' ? '<span style="color:#999" title="未登记邮箱，不会收到通知邮件">—</span>' : xclean($em) ?></td>
                <td><a href="<?= site_url('admin/schedule.php?coach_id=' . $cid . '&status=1') ?>" title="查看该教练本月已完成的排课"><?= $teachCnt ?></a></td>
                <td><a href="<?= site_url('admin/schedule.php?coach_id=' . $cid) ?>" title="查看该教练的全部排课（含学员名单）"><?= $stuCnt ?></a></td>
                <td><span class="badge <?= $cls[$k['status']] ?? 'gray' ?>"><?= $statusMap[$k['status']] ?? '未知' ?></span></td>
                <td><?php if ((int)($k['can_sign_agreement'] ?? 0) === 1): ?>
                      <span class="badge green" title="已在教练端开放合作协议签署入口">已授权</span>
                    <?php else: ?><span style="color:#999">未授权</span><?php endif; ?></td>
                <td>
                    <a href="<?= site_url('admin/schedule.php?coach_id=' . $cid) ?>" title="该教练的排课记录" class="btn small gray">排课</a>
                    <a href="<?= site_url('admin/coach.php?act=edit&id=' . $cid) ?>" class="btn small">编辑</a>
                    <a href="<?= site_url('admin/coach_do.php?act=del&id=' . $cid . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认删除该教练？相关排课记录会保留')" class="btn small red">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
