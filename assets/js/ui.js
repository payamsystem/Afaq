/**
 * UI System - Toast Notifications + Helpers
 */
(function() {
    'use strict';

    // ═══════════════════════════════════════════════════════════
    // Toast Container
    // ═══════════════════════════════════════════════════════════
    function getToastContainer() {
        let container = document.getElementById('toastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'toastContainer';
            container.className = 'toast-container';
            document.body.appendChild(container);
        }
        return container;
    }

    // ═══════════════════════════════════════════════════════════
    // Icon map
    // ═══════════════════════════════════════════════════════════
    const icons = {
        success: 'bi-check-circle-fill',
        error:   'bi-x-circle-fill',
        warning: 'bi-exclamation-triangle-fill',
        info:    'bi-info-circle-fill',
    };

    const titles = {
        success: 'موفق',
        error:   'خطا',
        warning: 'هشدار',
        info:    'اطلاع',
    };

    // ═══════════════════════════════════════════════════════════
    // Show Toast
    // ═══════════════════════════════════════════════════════════
    function showToast(message, type = 'info', options = {}) {
        const duration = options.duration ?? 4000;
        const container = getToastContainer();

        const toast = document.createElement('div');
        toast.className = `ui-toast ui-toast-${type}`;
        toast.setAttribute('role', 'alert');

        toast.innerHTML = `
            <div class="ui-toast-icon">
                <i class="bi ${icons[type] || icons.info}"></i>
            </div>
            <div class="ui-toast-body">
                <div class="ui-toast-title">${titles[type] || titles.info}</div>
                <div class="ui-toast-message">${escapeHtml(message)}</div>
            </div>
            <button type="button" class="ui-toast-close" aria-label="بستن">
                <i class="bi bi-x-lg"></i>
            </button>
            <div class="ui-toast-progress" style="animation-duration: ${duration}ms;"></div>
        `;

        container.appendChild(toast);

        // Trigger animation
        requestAnimationFrame(() => {
            toast.classList.add('show');
        });

        let dismissed = false;
        const dismiss = () => {
            if (dismissed) return;
            dismissed = true;
            toast.classList.remove('show');
            toast.classList.add('hide');
            setTimeout(() => toast.remove(), 300);
        };

        // Close button
        toast.querySelector('.ui-toast-close').addEventListener('click', dismiss);

        // Auto dismiss
        if (duration > 0) {
            const timer = setTimeout(dismiss, duration);
            toast.addEventListener('mouseenter', () => {
                clearTimeout(timer);
                const progress = toast.querySelector('.ui-toast-progress');
                if (progress) progress.style.animationPlayState = 'paused';
            });
            toast.addEventListener('mouseleave', () => {
                setTimeout(dismiss, 1000);
                const progress = toast.querySelector('.ui-toast-progress');
                if (progress) progress.style.animationPlayState = 'running';
            });
        }

        return toast;
    }

    // ═══════════════════════════════════════════════════════════
    // Escape HTML
    // ═══════════════════════════════════════════════════════════
    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // ═══════════════════════════════════════════════════════════
    // Expose global API
    // ═══════════════════════════════════════════════════════════
    window.toast = {
        show:    (msg, opts = {}) => showToast(msg, 'info', opts),
        success: (msg, opts = {}) => showToast(msg, 'success', opts),
        error:   (msg, opts = {}) => showToast(msg, 'error', opts),
        warning: (msg, opts = {}) => showToast(msg, 'warning', opts),
        info:    (msg, opts = {}) => showToast(msg, 'info', opts),
    };

    // ═══════════════════════════════════════════════════════════
    // Auto-convert alerts to toasts
    // ═══════════════════════════════════════════════════════════
    document.addEventListener('DOMContentLoaded', function() {
        // تبدیل alert های موجود به toast
        const alerts = document.querySelectorAll('.alert');
        alerts.forEach((alert, index) => {
            // فقط alert های dismissible
            if (!alert.classList.contains('alert-dismissible')) return;
            if (alert.dataset.noToast) return;

            let type = 'info';
            if (alert.classList.contains('alert-success')) type = 'success';
            else if (alert.classList.contains('alert-danger'))  type = 'error';
            else if (alert.classList.contains('alert-warning')) type = 'warning';

            const text = alert.textContent.trim();

            // Hide original
            alert.style.display = 'none';

            // Show toast after small delay
            setTimeout(() => {
                showToast(text, type);
            }, 100 + index * 150);
        });
    });

    // ═══════════════════════════════════════════════════════════
    // Page transitions
    // ═══════════════════════════════════════════════════════════
    document.addEventListener('DOMContentLoaded', function() {
        document.body.classList.add('page-loaded');
    });

    // ═══════════════════════════════════════════════════════════
    // Confirm dialog (nicer than native confirm)
    // ═══════════════════════════════════════════════════════════
    window.uiConfirm = function(message, onConfirm, options = {}) {
        const title = options.title || 'تأیید';
        const confirmText = options.confirmText || 'تأیید';
        const cancelText = options.cancelText || 'انصراف';
        const danger = options.danger !== false;

        const modal = document.createElement('div');
        modal.className = 'ui-confirm-backdrop';
        modal.innerHTML = `
            <div class="ui-confirm-dialog">
                <div class="ui-confirm-icon ${danger ? 'danger' : 'info'}">
                    <i class="bi ${danger ? 'bi-exclamation-triangle-fill' : 'bi-question-circle-fill'}"></i>
                </div>
                <h5 class="ui-confirm-title">${escapeHtml(title)}</h5>
                <p class="ui-confirm-message">${escapeHtml(message)}</p>
                <div class="ui-confirm-actions">
                    <button type="button" class="ui-confirm-cancel">${escapeHtml(cancelText)}</button>
                    <button type="button" class="ui-confirm-ok ${danger ? 'danger' : 'primary'}">${escapeHtml(confirmText)}</button>
                </div>
            </div>
        `;

        document.body.appendChild(modal);
        requestAnimationFrame(() => modal.classList.add('show'));

        const close = () => {
            modal.classList.remove('show');
            setTimeout(() => modal.remove(), 250);
        };

        modal.querySelector('.ui-confirm-cancel').addEventListener('click', close);
        modal.querySelector('.ui-confirm-ok').addEventListener('click', () => {
            close();
            if (typeof onConfirm === 'function') onConfirm();
        });
        modal.addEventListener('click', (e) => {
            if (e.target === modal) close();
        });
    };

})();