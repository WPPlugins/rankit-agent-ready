/* Interface d'administration : actions déclaratives (data-rankagre-*), sans
   attributs onclick en ligne. Chargé avec wp_enqueue_script(). */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-rankagre-confirm],[data-rankagre-show],[data-rankagre-hide],[data-rankagre-select],[data-rankagre-stop],[data-rankagre-href],[data-rankagre-submit]') : null;
        if (!el) { return; }
        if (el.hasAttribute('data-rankagre-stop')) { e.stopPropagation(); }
        var msg = el.getAttribute('data-rankagre-confirm');
        if (msg !== null && !window.confirm(msg)) { e.preventDefault(); e.stopImmediatePropagation(); return; }
        var show = el.getAttribute('data-rankagre-show');
        if (show) { var s = document.getElementById(show); if (s) { s.style.display = 'flex'; } }
        var hide = el.getAttribute('data-rankagre-hide');
        if (hide) { var h = document.getElementById(hide); if (h) { h.style.display = 'none'; } }
        if (el.hasAttribute('data-rankagre-select') && el.select) { el.select(); }
        var href = el.getAttribute('data-rankagre-href');
        if (href) { window.location.href = href; }
        var submit = el.getAttribute('data-rankagre-submit');
        if (submit) { var f = document.getElementById(submit); if (f) { f.submit(); } }
    }, true);
})();
