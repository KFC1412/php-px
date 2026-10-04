<?php
// 教练端 - 请假审核处理（通过 / 驳回）
// 注意：本文件**不能** require coach/header.php —— 它一输出 <!DOCTYPE html> 就再也不能发 Location 头了。
//       所以这里先用 auth.php 自行完成鉴权与动作处理，最后由浏览器跳转回列表页。
// 权限：只能审核「本人授课排课」上的请假（CSV 多值匹配），审核规则与后台共用 lib/leave_audit.php
require_once __DIR__ . '/../auth.php';
require_coach_login();
require_once __DIR__ . '/../lib/leave_audit.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

$act = v_get('act', '', false);
$id  = v_get_int('id');

// 回跳时保留原有筛选条件：审核完仍停在原来那批数据上（条件能带）
$back = [];
$bMonth = v_get('back_month');
$bStatus = v_get('back_status');
$bStu = v_get('back_student_id');
if ($bMonth !== '' && v_ym($bMonth))                       $back['month'] = $bMonth;
if (v_in($bStatus, ['0', '1', '2']))                       $back['status'] = $bStatus;
if (v_digit($bStu) && v_int($bStu) > 0)                    $back['student_id'] = v_int($bStu);
$qs = $back ? '&' . http_build_query($back) : '';
$go = function (string $msg) use ($qs) {
    header('Location: ' . site_url('coach/leave.php?msg=' . $msg . $qs));
    exit;
};

if (!v_all([v_in($act, ['pass', 'reject']), $id > 0])) $go('err');
csrf_check_get();   // GET 审核操作统一 CSRF 强校验

// 归属校验：这条请假对应的排课必须由当前教练授课，否则视为越权
$la = leave_load($pdo, $id);
if (!$la || !leave_belongs_coach($la, $coachId)) $go('noperm');
if ((int)$la['audit_status'] !== 0) $go('handled');

// 审核人写「教练:姓名」，与后台的管理员用户名区分开，审计记录里一眼能看出是谁审的
$r = leave_audit($pdo, $id, $act, '教练:' . $cch['name']);
if (!$r['ok']) $go($r['code'] === 'handled' ? 'handled' : 'err');

$go($act === 'pass' ? 'pass' : 'reject');
