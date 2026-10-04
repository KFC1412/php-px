<?php
// 教练课酬结算 - 写操作处理（保存单价 / 生成结算单 / 标记发放 / 撤销发放）
require_once __DIR__ . '/../auth.php';
require_admin_login();

$pdo = db();
$back = 'admin/coach_settle.php';

// 只接受 POST（写操作；GET 入口统一跳回列表页，避免误触发）
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url($back));
    exit;
}
csrf_check();

require_once __DIR__ . '/coach_settle_lib.php';

$act     = v_post('act', '', false);
$month   = v_post('month', date('Y-m'), false);
$coachId = v_post_int('coach_id');

if (!v_ym($month)) { $month = date('Y-m'); }

/** 统一跳回：带上月份与提示码 */
function cst_redirect(string $month, string $msg): void {
    header('Location: ' . site_url('admin/coach_settle.php?month=' . urlencode($month) . '&msg=' . urlencode($msg)));
    exit;
}

try {
    switch ($act) {
        // ---------- 保存课时费单价 ----------
        case 'rate': {
            if ($coachId <= 0) cst_redirect($month, 'nocoach');
            $rate = round(v_post_float('hour_rate'), 2);
            if ($rate < 0 || $rate > 99999) cst_redirect($month, 'err');

            $st = $pdo->prepare("SELECT name FROM coach WHERE id=?");
            $st->execute([$coachId]);
            $name = $st->fetchColumn();
            if ($name === false) cst_redirect($month, 'nocoach');

            $pdo->prepare("UPDATE coach SET hour_rate=?, updated_at=? WHERE id=?")
                ->execute([$rate, date('Y-m-d H:i:s'), $coachId]);
            log_operation('教练课酬单价', '教练ID=' . $coachId . ' ' . $name . ' 单价设为 ¥' . number_format($rate, 2));
            cst_redirect($month, 'rateok');
        }

        // ---------- 生成 / 重新生成单份结算单 ----------
        case 'gen': {
            if ($coachId <= 0) cst_redirect($month, 'nocoach');
            $res = cst_gen_one($pdo, $coachId, $month);
            if ($res === 'genok') {
                log_operation('课酬结算生成', $month . ' 教练ID=' . $coachId);
            }
            cst_redirect($month, $res);
        }

        // ---------- 一键生成全部 ----------
        case 'gen_all': {
            $ok = 0; $skip = 0; $noRate = 0;
            foreach (cst_build($pdo, $month) as $r) {
                if ($r['lesson_cnt'] <= 0 && $r['row']) continue;   // 无课时且已有单据，不动
                $res = cst_gen_one($pdo, (int)$r['coach_id'], $month);
                if ($res === 'genok')       $ok++;
                elseif ($res === 'norate') { $noRate++; }
                else                        { $skip++; }
            }
            log_operation('课酬结算批量生成', $month . ' 成功 ' . $ok . ' 份，跳过 ' . $skip . ' 份，缺单价 ' . $noRate . ' 位');
            if ($ok === 0 && $noRate > 0) cst_redirect($month, 'norate');
            if ($ok === 0 && $skip > 0)   cst_redirect($month, 'locked');
            cst_redirect($month, 'genok');
        }

        // ---------- 标记已发放 ----------
        case 'pay': {
            if ($coachId <= 0) cst_redirect($month, 'nocoach');
            $note = v_post('pay_note');
            if (mb_strlen($note) > 100) $note = mb_substr($note, 0, 100);

            $st = $pdo->prepare("SELECT id, amount FROM coach_settle WHERE coach_id=? AND month=?");
            $st->execute([$coachId, $month]);
            $row = $st->fetch();
            if (!$row) cst_redirect($month, 'err');   // 必须先生成结算单再发放

            $admin = current_admin();
            $pdo->prepare("UPDATE coach_settle SET status=1, pay_note=?, settle_by=?, updated_at=? WHERE id=?")
                ->execute([$note, $admin['username'] ?? 'system', date('Y-m-d H:i:s'), (int)$row['id']]);
            log_operation('课酬发放', $month . ' 教练ID=' . $coachId . ' 金额 ¥' . number_format((float)$row['amount'], 2) . ($note !== '' ? ' 说明:' . $note : ''));
            cst_redirect($month, 'payok');
        }

        // ---------- 撤销发放 ----------
        case 'unpay': {
            if ($coachId <= 0) cst_redirect($month, 'nocoach');
            $st = $pdo->prepare("SELECT id FROM coach_settle WHERE coach_id=? AND month=?");
            $st->execute([$coachId, $month]);
            $sid = (int)$st->fetchColumn();
            if ($sid <= 0) cst_redirect($month, 'err');

            $pdo->prepare("UPDATE coach_settle SET status=0, updated_at=? WHERE id=?")
                ->execute([date('Y-m-d H:i:s'), $sid]);
            log_operation('课酬撤销发放', $month . ' 教练ID=' . $coachId . ' 结算单ID=' . $sid);
            cst_redirect($month, 'unpayok');
        }

        default:
            cst_redirect($month, 'err');
    }
} catch (PDOException $e) {
    cst_redirect($month, 'err');
}
