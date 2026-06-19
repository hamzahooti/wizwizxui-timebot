/* GRB Admin Panel — JS */
(function() {
    'use strict';

    // ── شمارنده اعداد انیمیشن‌دار ──
    function animateCounter(el) {
        var target = parseFloat(el.dataset.target) || 0;
        var isFloat = target !== Math.floor(target);
        var duration = 900;
        var start = null;

        function step(ts) {
            if (!start) start = ts;
            var progress = Math.min((ts - start) / duration, 1);
            var ease = 1 - Math.pow(1 - progress, 3);
            var val = target * ease;
            el.textContent = isFloat
                ? val.toLocaleString('fa-IR', {minimumFractionDigits: 0, maximumFractionDigits: 1})
                : Math.floor(val).toLocaleString('fa-IR');
            if (progress < 1) requestAnimationFrame(step);
            else el.textContent = isFloat
                ? target.toLocaleString('fa-IR', {minimumFractionDigits: 0, maximumFractionDigits: 1})
                : target.toLocaleString('fa-IR');
        }
        requestAnimationFrame(step);
    }

    // ── اجرا بعد از لود ──
    document.addEventListener('DOMContentLoaded', function() {
        // اعداد آماری
        document.querySelectorAll('.grb-stat-value[data-target]').forEach(function(el) {
            // IntersectionObserver برای شروع انیمیشن هنگام دید
            if ('IntersectionObserver' in window) {
                var obs = new IntersectionObserver(function(entries) {
                    entries.forEach(function(e) {
                        if (e.isIntersecting) {
                            animateCounter(el);
                            obs.disconnect();
                        }
                    });
                }, { threshold: 0.3 });
                obs.observe(el);
            } else {
                animateCounter(el);
            }
        });

        // ── تب‌های سفارشی ──
        document.querySelectorAll('.grb-tabs').forEach(function(tabsEl) {
            var btns    = tabsEl.querySelectorAll('.grb-tab-btn');
            var panelId = tabsEl.dataset.target;
            if (!panelId) return;
            var container = document.getElementById(panelId);
            if (!container) return;
            var panes = container.querySelectorAll('.grb-tab-pane');

            btns.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    btns.forEach(function(b) { b.classList.remove('active'); });
                    btn.classList.add('active');
                    var target = btn.dataset.tab;
                    panes.forEach(function(p) {
                        p.style.display = p.dataset.pane === target ? 'block' : 'none';
                    });
                    // ذخیره تب فعال در localStorage
                    if (panelId) localStorage.setItem('grb_tab_' + panelId, target);
                });
            });

            // بازیابی تب آخر — اول از URL، بعد localStorage
            var urlTab = new URLSearchParams(window.location.search).get('tab');
            var saved = urlTab || localStorage.getItem('grb_tab_' + panelId);
            if (saved) {
                var savedBtn = tabsEl.querySelector('[data-tab="' + saved + '"]');
                if (savedBtn) savedBtn.click();
                else if (btns[0]) btns[0].click();
            } else if (btns[0]) {
                btns[0].click();
            }
        });

        // ── کپی به کلیپبورد ──
        document.querySelectorAll('[data-copy]').forEach(function(el) {
            el.style.cursor = 'pointer';
            el.title = 'کپی';
            el.addEventListener('click', function() {
                var text = el.dataset.copy || el.textContent;
                navigator.clipboard && navigator.clipboard.writeText(text).then(function() {
                    var orig = el.textContent;
                    el.textContent = '✓ کپی شد';
                    setTimeout(function() { el.textContent = orig; }, 1500);
                });
            });
        });

        // ── confirm برای دکمه‌های خطرناک ──
        document.querySelectorAll('[data-confirm]').forEach(function(el) {
            el.addEventListener('click', function(e) {
                if (!confirm(el.dataset.confirm || 'آیا مطمئنید؟')) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            });
        });

        // ── Smooth reveal برای کارت‌ها ──
        if ('IntersectionObserver' in window) {
            var cards = document.querySelectorAll('.grb-stat-card, .grb-panel');
            cards.forEach(function(c) {
                c.style.opacity = '0';
                c.style.transform = 'translateY(12px)';
                c.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
            });
            var revealObs = new IntersectionObserver(function(entries) {
                entries.forEach(function(e, i) {
                    if (e.isIntersecting) {
                        setTimeout(function() {
                            e.target.style.opacity = '1';
                            e.target.style.transform = 'translateY(0)';
                        }, 60);
                        revealObs.unobserve(e.target);
                    }
                });
            }, { threshold: 0.1 });
            cards.forEach(function(c) { revealObs.observe(c); });
        }
    });
})();
