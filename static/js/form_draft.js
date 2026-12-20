/**
 * 表单草稿暂存（无需框架）
 * 用法：在 <form> 上加 data-draft="页面标识"，并引入本脚本。
 * 行为：
 *   - 输入后 400ms 自动把表单值存进 localStorage（排除 password / 隐藏 CSRF / file）；
 *   - 刷新/重进页面时若发现未过期草稿，自动恢复并顶部提示「已恢复上次未提交的内容」；
 *   - 表单成功提交后清除（submit 后延迟清除，若服务端校验失败跳回仍保留）；
 *   - 用户点「清除草稿」可手动丢弃。
 * 隐私：绝不存密码、令牌、文件；草稿仅存在本机浏览器，7 天自动过期。
 */
(function () {
  'use strict';
  var MAX_AGE = 7 * 24 * 3600 * 1000;
  function keyOf(form) { return 'px_draft:' + location.pathname + ':' + (form.getAttribute('data-draft') || 'form'); }
  function skip(el) {
    if (!el.name) return true;
    var t = (el.type || '').toLowerCase();
    if (t === 'password' || t === 'file' || t === 'hidden') return true;
    if (el.name === 'csrf_token' || el.name === 'confirm_pwd') return true;
    if (el.disabled) return true;
    return false;
  }
  function collect(form) {
    var out = {};
    var els = form.querySelectorAll('input,textarea,select');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (skip(el)) continue;
      out[el.name] = (el.type === 'checkbox' || el.type === 'radio') ? (el.checked ? el.value : '') : el.value;
    }
    return out;
  }
  function restore(form, data) {
    var els = form.querySelectorAll('input,textarea,select');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (skip(el) || !(el.name in data)) continue;
      if (el.type === 'checkbox' || el.type === 'radio') el.checked = (data[el.name] === el.value);
      else el.value = data[el.name];
    }
  }
  function notice(form, onClear) {
    var box = document.createElement('div');
    box.style.cssText = 'padding:8px 12px;margin-bottom:12px;background:#fff8e1;border:1px solid #ffe082;' +
      'border-radius:6px;font-size:13px;color:#795548;display:flex;gap:12px;align-items:center';
    box.innerHTML = '已恢复上次未提交的内容。<button type="button" style="padding:2px 10px;font-size:12px">清除草稿</button>';
    box.querySelector('button').onclick = onClear;
    form.parentNode.insertBefore(box, form);
  }

  var forms = document.querySelectorAll('form[data-draft]');
  for (var f = 0; f < forms.length; f++) {
    (function (form) {
      var key = keyOf(form);
      var saved = null;
      try {
        var raw = localStorage.getItem(key);
        if (raw) {
          var o = JSON.parse(raw);
          if (o && Date.now() - o.t < MAX_AGE) saved = o.d;
          else localStorage.removeItem(key);
        }
      } catch (e) { /* 隐私模式/配额满：静默跳过 */ }
      if (saved) {
        restore(form, saved);
        notice(form, function () { try { localStorage.removeItem(key); } catch (e) {} location.reload(); });
      }
      var timer = null;
      var onInput = function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
          try { localStorage.setItem(key, JSON.stringify({ t: Date.now(), d: collect(form) })); } catch (e) {}
        }, 400);
      };
      form.addEventListener('input', onInput);
      form.addEventListener('change', onInput);
      form.addEventListener('submit', function () {
        // 延迟清除：若服务端校验失败跳回页面，草稿还在
        setTimeout(function () { try { localStorage.removeItem(key); } catch (e) {} }, 1500);
      });
    })(forms[f]);
  }
})();
