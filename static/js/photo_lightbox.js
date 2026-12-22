/**
 * 课后点评照片点击弹窗大图预览（v18，零依赖）
 * 点击缩略图弹出遮罩层显示大图 + Exif 摘要，同一点评多张可左右切换；
 * 支持 Esc / 点击遮罩 / 关闭按钮关闭，移动端自适应。
 */
(function () {
  'use strict';
  var ui = null, items = [], cur = 0, prevOverflow = '';

  function ensureUI() {
    if (ui) return ui;
    var css = document.createElement('style');
    css.textContent = [
      '.rp-lb{position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;height:100%;width:100%}',
      '.rp-lb[hidden]{display:none!important}',
      '.rp-lb-mask{position:absolute;inset:0;background:rgba(0,0,0,.78)}',
      '.rp-lb-box{position:relative;z-index:1;display:flex;flex-direction:column;align-items:center;max-width:94vw;max-height:94vh}',
      '.rp-lb-img{display:block;max-width:92vw;max-height:78vh;object-fit:contain;background:#fff;border:2px solid #fff;border-radius:4px;box-shadow:0 12px 40px rgba(0,0,0,.5)}',
      '.rp-lb-cap{margin-top:10px;color:#fff;font:13px/1.6 system-ui,-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;text-align:center;max-width:92vw;word-break:break-all;display:flex;gap:10px;align-items:baseline;justify-content:center}',
      '.rp-lb-idx{color:#bbb;white-space:nowrap}',
      '.rp-lb-btn{position:absolute;border:0;background:rgba(0,0,0,.45);color:#fff;border-radius:50%;cursor:pointer;font:28px/1 system-ui;display:flex;align-items:center;justify-content:center;transition:background .15s}',
      '.rp-lb-btn:hover{background:rgba(0,0,0,.75)}',
      '.rp-lb-close{top:-14px;right:-14px;width:36px;height:36px;font-size:22px}',
      '.rp-lb-prev{left:-44px;top:38%;width:38px;height:50px;font-size:34px}',
      '.rp-lb-next{right:-44px;top:38%;width:38px;height:50px;font-size:34px}',
      '@media(max-width:640px){.rp-lb-prev{left:2px}.rp-lb-next{right:2px}.rp-lb-close{top:2px;right:2px}.rp-lb-img{max-height:70vh}}'
    ].join('');
    document.head.appendChild(css);

    var root = document.createElement('div');
    root.id = 'reviewPhotoLightbox';
    root.className = 'rp-lb';
    root.hidden = true;
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.innerHTML = '<div class="rp-lb-mask"></div><div class="rp-lb-box">'
      + '<button type="button" class="rp-lb-btn rp-lb-close" aria-label="关闭">×</button>'
      + '<button type="button" class="rp-lb-btn rp-lb-prev" aria-label="上一张">‹</button>'
      + '<img class="rp-lb-img" alt="点评照片大图">'
      + '<button type="button" class="rp-lb-btn rp-lb-next" aria-label="下一张">›</button>'
      + '<div class="rp-lb-cap"><span class="rp-lb-text"></span><span class="rp-lb-idx"></span></div>'
      + '</div>';
    document.body.appendChild(root);

    root.querySelector('.rp-lb-mask').addEventListener('click', close);
    root.querySelector('.rp-lb-close').addEventListener('click', close);
    root.querySelector('.rp-lb-prev').addEventListener('click', function () { step(-1); });
    root.querySelector('.rp-lb-next').addEventListener('click', function () { step(1); });
    ui = {
      root: root,
      img: root.querySelector('.rp-lb-img'),
      text: root.querySelector('.rp-lb-text'),
      idx: root.querySelector('.rp-lb-idx'),
      prev: root.querySelector('.rp-lb-prev'),
      next: root.querySelector('.rp-lb-next')
    };
    return ui;
  }

  function render() {
    var u = ensureUI(), it = items[cur];
    if (!it) return;
    u.img.src = it.full;
    u.text.textContent = it.caption || '';
    u.idx.textContent = items.length > 1 ? (cur + 1) + ' / ' + items.length : '';
    u.prev.style.display = items.length > 1 ? 'flex' : 'none';
    u.next.style.display = items.length > 1 ? 'flex' : 'none';
  }
  function step(d) {
    if (items.length < 2) return;
    cur = (cur + d + items.length) % items.length;
    render();
  }
  function open(list, index) {
    items = list; cur = index;
    var u = ensureUI();
    prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    u.root.hidden = false;
    render();
  }
  function close() {
    if (!ui || ui.root.hidden) return;
    ui.root.hidden = true;
    ui.img.removeAttribute('src');
    document.body.style.overflow = prevOverflow;
    items = [];
  }

  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-review-lightbox]') : null;
    if (!t) return;
    e.preventDefault();
    var group = t.getAttribute('data-group') || '';
    var all = group
      ? Array.prototype.slice.call(document.querySelectorAll('[data-review-lightbox][data-group="' + group.replace(/"/g, '') + '"]'))
      : [t];
    var list = all.map(function (a) {
      return { full: a.getAttribute('data-full') || a.getAttribute('href') || '', caption: a.getAttribute('data-caption') || '' };
    });
    var idx = Math.max(0, all.indexOf(t));
    open(list, idx);
  });
  document.addEventListener('keydown', function (e) {
    if (!ui || ui.root.hidden) return;
    if (e.key === 'Escape') close();
    else if (e.key === 'ArrowLeft') step(-1);
    else if (e.key === 'ArrowRight') step(1);
  });
})();
