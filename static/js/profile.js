/* ============================================================================
 * 人员档案：出生日期 → 年龄「即时显示」
 * ----------------------------------------------------------------------------
 * 用法（页面侧）：给日期输入框加 data-age-tip，值是一个选择器，指向要显示年龄的元素：
 *     <input type="date" name="birthday" data-age-tip="#ageTip">
 *     <span id="ageTip"></span>
 * 本脚本在 DOM 就绪后自动绑定所有带 data-age-tip 的输入框（含 input/change 事件），
 * 不依赖任何框架、不请求任何外部资源。
 *
 * ⚠️ 周岁口径必须与后端 lib/profile.php:age_from_birthday() 一致：
 *    今年生日已过（或就是今天）记整岁，未到则减 1。
 *    前端只是「让填的人立刻看到结果」，真正落库的值以服务端再算一次为准 ——
 *    不要把年龄提交给后端（后端根本不收 age 字段，只收出生日期）。
 * ============================================================================ */
(function () {
    'use strict';

    function ageOf(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v);
        if (!m) return { err: '日期格式不正确' };
        var y = +m[1], mo = +m[2], da = +m[3];
        // 用 Date 反查一次，挡住 2 月 30 日这类「格式对但日子不存在」的输入
        var d = new Date(y, mo - 1, da);
        if (d.getFullYear() !== y || d.getMonth() !== mo - 1 || d.getDate() !== da) {
            return { err: '日期不存在' };
        }
        if (y < 1900) return { err: '日期过早' };
        var now = new Date();
        var age = now.getFullYear() - y;
        if (now.getMonth() < mo - 1 || (now.getMonth() === mo - 1 && now.getDate() < da)) age--;
        if (age < 0) return { err: '日期不能晚于今天' };
        return { age: age };
    }

    function bind(inp) {
        var tip = document.querySelector(inp.getAttribute('data-age-tip'));
        if (!tip) return;
        function upd() {
            var v = (inp.value || '').trim();
            if (v === '') { tip.textContent = '未填写'; return; }
            var r = ageOf(v);
            tip.textContent = r.err ? r.err : (r.age + ' 岁');
        }
        inp.addEventListener('change', upd);
        inp.addEventListener('input', upd);
        upd();   // 编辑既有记录时进页面就把当前年龄显示出来
    }

    function init() {
        var list = document.querySelectorAll('input[data-age-tip]');
        for (var i = 0; i < list.length; i++) bind(list[i]);
        bindGuardian();
    }

    /* ------------------------------------------------------------------------
     * 监护人区块：按出生日期自动显示/隐藏（未成年才需要）
     * 用法：<div id="guardianBox">…</div> + <input id="birthday"> + <span id="guardianTip">
     * 口径同后端 student_is_minor()：生日为空或非法 → 按未成年处理（保守兜底）。
     * ---------------------------------------------------------------------- */
    function bindGuardian() {
        var box = document.getElementById('guardianBox');
        var bd = document.getElementById('birthday');
        if (!box || !bd) return;
        var tip = document.getElementById('guardianTip');
        var name = document.getElementById('guardian_name');
        var phone = document.getElementById('guardian_phone');

        function sync() {
            var v = (bd.value || '').trim();
            var minor = true, txt = '';
            if (v === '') {
                txt = '（生日未填，按未成年人处理）';
            } else {
                var r = ageOf(v);
                if (r.err) {
                    txt = '（' + r.err + '，暂按未成年人处理）';
                } else if (r.age < 18) {
                    minor = true;
                    txt = '（' + r.age + ' 岁，未成年）';
                } else {
                    minor = false;
                    txt = '（' + r.age + ' 岁，已成年，无需监护人）';
                }
            }
            box.style.display = minor ? '' : 'none';
            if (tip) tip.textContent = txt;
            // 成年后这几个输入框不参与提交，避免把旧值带进来又存回去
            if (name) name.disabled = !minor;
            if (phone) phone.disabled = !minor;
        }
        bd.addEventListener('change', sync);
        bd.addEventListener('input', sync);
        sync();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
