<?php
// 教练合作协议管理 - 管理员发起/查看/作废
require_once __DIR__ . '/../auth.php';
require_admin_login();

$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '教练合作协议';
require_once __DIR__ . '/header.php';

$msg = $_GET['msg'] ?? '';
$statusMap = [0 => '待签署', 1 => '已签署', 3 => '已作废'];

// 列表（关联教练名）
$list = $pdo->query("SELECT a.*, c.name AS coach_name, c.phone AS coach_phone
                     FROM coach_agreement a LEFT JOIN coach c ON c.id=a.coach_id
                     ORDER BY a.id DESC LIMIT 100")->fetchAll();

// 发起表单用：列出所有教练（标注是否已授权）
$coaches = $pdo->query("SELECT id, name, phone, can_sign_agreement, status FROM coach ORDER BY id DESC")->fetchAll();

$selCoach = (int)($_GET['coach_id'] ?? 0);
?>
<style>
  .ca-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:22px 26px; margin-bottom:20px; }
  .ca-card h3 { margin:0 0 14px; font-size:17px; }
  .ca-form-row { display:flex; gap:14px; align-items:flex-start; flex-wrap:wrap; }
  .ca-form-row label { min-width:80px; font-weight:600; font-size:13px; padding-top:8px; }
  .ca-form-row select, .ca-form-row input, .ca-form-row textarea { flex:1; min-width:200px; padding:8px 10px; border:1px solid #d9dce0; border-radius:8px; font-size:13px; font-family:inherit; }
  .ca-form-row textarea { min-height:90px; resize:vertical; }
  .ca-table { width:100%; border-collapse:collapse; font-size:13px; }
  .ca-table th { text-align:left; padding:10px; border-bottom:2px solid #e5e8eb; color:#646a73; }
  .ca-table td { padding:10px; border-bottom:1px solid #f0f1f2; }
  .badge { display:inline-block; padding:3px 10px; border-radius:16px; font-size:12px; }
  .badge-green{background:#e8ffea;color:#0a8f2a}.badge-blue{background:#eaf2ff;color:#1769e0}.badge-gray{background:#f2f3f5;color:#8a9099}
  .ca-tip { background:#fff8e6; border:1px solid #ffe0a3; color:#8a5a00; padding:12px 16px; border-radius:10px; font-size:13px; line-height:1.7; margin-bottom:18px; }
  .link-btn { color:#1769e0; text-decoration:none; }
</style>

<?php if ($msg === 'ok'): ?><div class="alert alert-success">操作成功</div><?php endif; ?>
<?php if ($msg === 'err'): ?><div class="alert alert-danger">操作失败，请重试</div><?php endif; ?>
<?php if ($msg === 'noauth'): ?><div class="alert alert-danger">该教练未获授权签署合作协议，请先在教练管理中勾选「可签署合作协议」</div><?php endif; ?>

<div class="ca-tip">
  💡 只有勾选了「可签署合作协议」权限的教练才能签署。发起后，在教练端「合作协议」页用教练账号登录即可查看并手写签名签署。
</div>

<div class="ca-card">
  <h3>发起合作协议</h3>
  <form method="post" action="<?= site_url('admin/coach_agreement_do.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <div class="ca-form-row" style="margin-bottom:12px">
      <label>教练</label>
      <select name="coach_id" required>
        <option value="">请选择教练</option>
        <?php foreach ($coaches as $co):
          $auth = (int)($co['can_sign_agreement'] ?? 0) === 1; ?>
          <option value="<?= (int)$co['id'] ?>" <?= $selCoach === (int)$co['id'] ? 'selected' : '' ?>>
            <?= xclean($co['name']) ?>（<?= xclean($co['phone']) ?>）<?= $auth ? ' ✓已授权' : ' ✗未授权' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="ca-form-row" style="margin-bottom:12px">
      <label>协议标题</label>
      <input type="text" name="title" maxlength="100" required value="教练合作协议">
    </div>
    <div class="ca-form-row" style="margin-bottom:12px">
      <label>协议内容</label>
      <textarea name="content" required placeholder="填写合作协议条款，一段一行"><?= xclean("甲乙双方根据《中华人民共和国民法典》《中华人民共和国体育法》《中华人民共和国未成年人保护法》《中华人民共和国个人信息保护法》《青少年体育培训行为规范》及成都市体育类校外培训现行监管规定，就羽毛球教学合作事宜达成如下协议：\n1. 资质要求。乙方应持有下列证书之一：体育教练员职称证书；社会体育指导员技术等级证书；全国性单项体育协会颁发的体育技能等级证书；经人力资源和社会保障部确定的人才评价机构颁发的体育职业技能等级证书；教师资格证书。乙方应向甲方提供证书供核验、复印件留存，保证证书在有效期内；资质失效或者变更的，应当及时告知甲方。\n2. 背景审查。依据《中华人民共和国未成年人保护法》第六十二条和《青少年体育培训行为规范》第十六条，甲方在合作前查询乙方是否具有性侵害、虐待、拐卖、暴力伤害等违法犯罪记录，是否受到剥夺政治权利或者故意犯罪被判处有期徒刑以上刑事处罚；乙方应当配合查询并承诺不存在上述情形。乙方不得为中小学、幼儿园在职教师。\n3. 教学职责。乙方按排课安排准时到岗、完成授课，课前检查场地器材、组织热身，首节课完成场地须知、健康报备、课堂纪律、运动损伤与应急处置等安全教育；课中不得脱岗，不得体罚或者变相体罚、辱骂、歧视学员，不得向学员销售含酒精饮料、烟草制品或者私自收取任何费用。\n4. 安全义务。发现学员身体不适、场地器材存在隐患的，应当立即处置并报告甲方；发生伤害事故应当第一时间采取急救措施、通知家长并配合甲方处理，不得隐瞒或者延误；遇极端天气或者场地不安全时，乙方有权建议停训，甲方按熔断机制处理。\n5. 个人信息与保密。乙方仅可在教学必需范围内接触学员及家长信息，不得拍摄、复制、外传或者用于个人宣传；合作终止后应当删除留存的个人信息。保密义务在协议终止后继续有效。\n6. 肖像与作品。未经甲方书面同意，乙方不得将课堂影像、学员影像用于个人招生宣传；乙方在履职期间创作的教学资料，其著作权归甲方所有，乙方享有署名权。\n7. 课时费与结算。课时费标准、结算周期按双方另行确认的标准执行；乙方不得以任何名义向学员另行收费，不得引导学员转至其他机构或者个人处上课。\n8. 培训与档案。乙方应参加体育、教育行政部门组织的继续教育培训，并配合甲方每季度至少一次内部培训、年度累计不少于 90 学时的要求；甲方为乙方建立执教档案并向主管部门报送。\n9. 排他合作与商业秘密。双方可以另行书面约定排他合作范围及相应补偿；未作约定的，乙方不得将甲方学员名单、价格政策、教学体系提供或者泄露给其他机构。\n10. 违约责任。乙方违反第 3、4、5、6、7、9 条约定的，甲方有权立即解除协议并要求赔偿损失；因乙方故意或者重大过失造成学员人身损害的，乙方依法承担相应责任。\n11. 协议期限与解除。本协议自双方签署之日起生效，有效期见签署页；任何一方提前七日书面通知可以解除协议，已完成的课时照常结算。\n12. 争议解决。因本协议发生争议，双方协商解决；协商不成的，向合同履行地（培训场所所在地）人民法院提起诉讼。") ?></textarea>
    </div>
    <div class="ca-form-row" style="margin-bottom:12px">
      <label>有效期（天）</label>
      <input type="number" name="expire_days" min="1" max="365" value="30" style="max-width:140px">
    </div>
    <div class="ca-form-row">
      <label></label>
      <button type="submit">发起签署</button>
    </div>
  </form>
</div>

<div class="ca-card">
  <h3>协议列表（最近 100 条）</h3>
  <?php if (!$list): ?>
    <p style="color:#8a9099">暂无协议</p>
  <?php else: ?>
  <table class="ca-table">
    <thead><tr><th>编号</th><th>教练</th><th>标题</th><th>状态</th><th>签署人</th><th>签署时间</th><th>创建时间</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($list as $a):
        $st = (int)$a['status'];
        $bc = $st === 1 ? 'badge-green' : ($st === 3 ? 'badge-gray' : 'badge-blue');
      ?>
        <tr>
          <td><?= xclean($a['no']) ?></td>
          <td><?= xclean($a['coach_name'] ?: '—') ?></td>
          <td><?= xclean($a['title']) ?></td>
          <td><span class="badge <?= $bc ?>"><?= $statusMap[$st] ?? '未知' ?></span></td>
          <td><?= xclean($a['sign_name'] ?: '—') ?></td>
          <td><?= xclean($a['sign_time'] ?: '—') ?></td>
          <td><?= xclean($a['created_at']) ?></td>
          <td>
            <a class="link-btn" href="<?= site_url('admin/coach_agreement_view.php?id=' . (int)$a['id']) ?>">查看</a>
            <?php if ($st === 0): ?>
              <a class="link-btn" href="<?= site_url('admin/coach_agreement_do.php?act=void&id=' . (int)$a['id'] . '&csrf_token=' . csrf_token()) ?>"
                 onclick="return confirm('确认作废该协议？')">作废</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
