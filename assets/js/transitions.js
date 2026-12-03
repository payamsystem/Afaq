/* ═══════════════════════════════════════════════════════════
   Page Transitions & Interactions
   ═══════════════════════════════════════════════════════════ */

(function() {
    'use strict';

    // ═══════════════════════════════════════════════════════════
    // Loading bar
    // ═══════════════════════════════════════════════════════════
    function initLoadingBar() {
        const bar = document.createElement('div');
        bar.className = 'page-loading-bar';
        bar.id = 'pageLoadingBar';
        document.body.appendChild(bar);

        let active = false;

        // Show bar on link click
        document.addEventListener('click', function(e) {
            const link = e.target.closest('a');
            if (!link) return;
            if (link.target === '_blank') return;
            if (link.hasAttribute('download')) return;
            if (link.hasAttribute('data-bs-toggle')) return;
            if (link.hasAttribute('data-no-loading')) return;
            if (!link.href || link.href.startsWith('javascript:')) return;
            if (link.href.startsWith('#')) return;
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;

            try {
                const url = new URL(link.href);
                if (url.origin !== window.location.origin) return;
                if (url.href === window.location.href) return;
            } catch (err) {
                return;
            }

            if (active) return;
            active = true;
            bar.classList.add('active');
        });

        // Show bar on form submit (non-JS, non-AJAX)
        document.addEventListener('submit', function(e) {
            const form = e.target;
            if (form.hasAttribute('data-no-loading')) return;
            if (form.getAttribute('method')?.toLowerCase() === 'get') {
                // GET forms might be fine, but still show
            }
            if (active) return;
            active = true;
            bar.classList.add('active');
        });

        // Complete bar on page show (including back/forward)
        window.addEventListener('pageshow', function() {
            bar.classList.add('done');
            setTimeout(() => {
                bar.classList.remove('active', 'done');
                active = false;
            }, 400);
        });
    }

    // ═══════════════════════════════════════════════════════════
    // Button ripple
    // ═══════════════════════════════════════════════════════════
    function initRipple() {
        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.btn');
            if (!btn) return;
            if (btn.disabled) return;
            if (btn.classList.contains('btn-link')) return;
            if (btn.closest('form') && btn.type === 'submit') {
                // Let it submit
            }

            const rect = btn.getBoundingClientRect();
            const size = Math.max(rect.width, rect.height);
            const x = e.clientX - rect.left - size / 2;
            const y = e.clientY - rect.top - size / 2;

            const ripple = document.createElement('span');
            ripple.style.cssText = `
                position: absolute;
                width: ${size}px;
                height: ${size}px;
                left: ${x}px;
                top: ${y}px;
                background: rgba(255, 255, 255, 0.5);
                border-radius: 50%;
                transform: scale(0);
                pointer-events: none;
                animation: btnRipple 0.6s ease-out;
            `;
            ripple.className = 'btn-ripple-el';

            if (!btn.style.position || btn.style.position === 'static') {
                btn.style.position = 'relative';
            }
            if (!btn.style.overflow) {
                btn.style.overflow = 'hidden';
            }

            btn.appendChild(ripple);

            setTimeout(() => ripple.remove(), 600);
        });

        // Inject keyframes
        if (!document.getElementById('btnRippleStyle')) {
            const style = document.createElement('style');
            style.id = 'btnRippleStyle';
            style.textContent = `
                @keyframes btnRipple {
                    to { transform: scale(4); opacity: 0; }
                }
            `;
            document.head.appendChild(style);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // Scroll to top
    // ═══════════════════════════════════════════════════════════
    function initScrollTop() {
        const btn = document.createElement('button');
        btn.className = 'scroll-top-btn';
        btn.setAttribute('aria-label', 'بازگشت به بالا');
        btn.innerHTML = '<i class="bi bi-chevron-up"></i>';
        btn.onclick = function() {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        };
        document.body.appendChild(btn);

        let shown = false;
        window.addEventListener('scroll', function() {
            const shouldShow = window.scrollY > 400;
            if (shouldShow !== shown) {
                shown = shouldShow;
                btn.classList.toggle('show', shouldShow);
            }
        }, { passive: true });
    }

    // ═══════════════════════════════════════════════════════════
    // Card hover lift (add class to stat cards)
    // ═══════════════════════════════════════════════════════════
    function initCardHover() {
        const selectors = [
            '.td-stat .card',
            '.ev-stat .card',
            '.au-stat .card',
            '.stat-card',
        ];
        selectors.forEach(function(sel) {
            document.querySelectorAll(sel).forEach(function(card) {
                card.classList.add('card-hoverable');
            });
        });

        // Inject hover style
        if (!document.getElementById('cardHoverStyle')) {
            const style = document.createElement('style');
            style.id = 'cardHoverStyle';
            style.textContent = `
                .card-hoverable:hover {
                    transform: translateY(-3px);
                    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.10);
                }
            `;
            document.head.appendChild(style);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // Init all
    // ═══════════════════════════════════════════════════════════
    function init() {
        try {
            initLoadingBar();
            initRipple();
            initScrollTop();
            initCardHover();
        } catch (e) {
            console.error('Transitions init error:', e);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();