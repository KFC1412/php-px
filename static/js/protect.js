// 全局防重复提交保护（基础动效一期 · 2026-12-18）
// 作用：任何表单提交瞬间禁用提交按钮、改文案「提交中…」并加转圈样式，杜绝双击/手抖/慢网重复 POST；
//      8 秒超时自动恢复，防止网络挂起把按钮永久锁死；页面从往返缓存恢复（后退）时复位表单。
// 不拦的场景：onchange="this.form.submit()" 的筛选表单（不触发 submit 事件，天然放行）；
//           各页面自己的 AJAX 按钮逻辑（不经过 submit 事件，按原样工作）。
// 后端兜底：本脚本失效（JS 被禁用）时，PRG 与状态守卫仍防刷新重复。
(function () {
    'use strict';

    var TIMEOUT_MS = 8000;              // 超时恢复：超过此时长仍未跳转，恢复按钮允许用户重试
    var busy = new WeakSet();           // 已在提交中的表单集合（防止同一表单二次进入处理）

    // 读/写按钮文案需区分 <button>（textContent）与 <input type=submit>（value）
    function btnGet(btn) { return btn.tagName === 'INPUT' ? btn.value : btn.textContent; }
    function btnSet(btn, t) { if (btn.tagName === 'INPUT') { btn.value = t; } else { btn.textContent = t; } }

    // 找到本次提交的按钮：优先 e.submitter（用户实际点的那个，老浏览器不支持则回退）
    function findBtn(form, submitter) {
        if (submitter && form.contains(submitter)) { return submitter; }
        return form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    }

    // 恢复表单与按钮到可提交状态（幂等：不在提交中则直接返回）
    function restore(form) {
        if (!form || !busy.has(form)) { return; }
        busy.delete(form);
        form.removeAttribute('data-busy');
        var btn = findBtn(form, null);
        if (btn && btn.dataset.protectOld !== undefined) {
            btnSet(btn, btn.dataset.protectOld);   // 还原原文案
            delete btn.dataset.protectOld;
            btn.disabled = false;
            btn.classList.remove('is-loading');
        }
    }

    // 提交拦截：事件委托到 document，覆盖所有表单（含运行中动态插入的）
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') { return; }
        if (busy.has(form)) { e.preventDefault(); return; }   // 已提交中：再次提交直接拦下
        busy.add(form);
        form.setAttribute('data-busy', '1');
        var btn = findBtn(form, e.submitter);
        if (btn && !btn.disabled) {
            btn.dataset.protectOld = btnGet(btn);             // 记住原文案，恢复时还原
            btnSet(btn, '提交中…');
            btn.disabled = true;
            btn.classList.add('is-loading');                  // 转圈样式见 common.css 的 .btn.is-loading
            setTimeout(function () { restore(form); }, TIMEOUT_MS);   // 网络挂起时的兜底恢复
        }
    }, false);

    // 浏览器往返缓存（后退回到已提交页面）时复位，避免按钮停在「提交中…」
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) { return; }
        var fs = document.querySelectorAll('form[data-busy]');
        for (var i = 0; i < fs.length; i++) { restore(fs[i]); }
    });
})();
