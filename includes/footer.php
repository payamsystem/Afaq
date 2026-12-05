<?php if (isLoggedIn()): ?>
    </div><!-- end container -->
</main><!-- end main-wrapper -->
<?php endif; ?>

<!-- Local Vendor JS -->
<script src="<?= $base ?? '' ?>assets/vendor/bootstrap.bundle.min.js?v=5.3.3"></script>

<!-- Jalali Datepicker -->
<link rel="stylesheet" href="<?= $base ?? '' ?>assets/vendor/jalalidatepicker.min.css?v=0.9.5">
<script src="<?= $base ?? '' ?>assets/vendor/jalalidatepicker.min.js?v=0.9.5"></script>

<!-- UI System -->
<script src="<?= $base ?? '' ?>assets/js/ui.js"></script>
<script src="<?= $base ?? '' ?>assets/js/transitions.js?v=<?= @filemtime(__DIR__ . '/../assets/js/transitions.js') ?: time() ?>"></script>

<?php 
// Auto-load page-specific JS
$pageJs = __DIR__ . '/../assets/js/pages/' . ($current_page ?? '') . '.js';
if (!empty($current_page) && file_exists($pageJs)): 
?>
<script src="<?= $base ?? '' ?>assets/js/pages/<?= e($current_page) ?>.js"></script>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Global Scripts
═══════════════════════════════════════════════════════════ -->
<script>
// Confirm delete helper
function confirmDelete(msg = 'آیا مطمئن هستید؟') {
    return confirm(msg);
}

// ═══════════════════════════════════════════════════════════
// Dark Mode
// ═══════════════════════════════════════════════════════════
(function() {
    const html = document.documentElement;
    const toggle = document.getElementById('themeToggle');
    const saved = localStorage.getItem('theme') || 'light';
    html.setAttribute('data-bs-theme', saved);
    updateIcon(saved);

    if (toggle) {
        toggle.addEventListener('click', function() {
            const current = html.getAttribute('data-bs-theme');
            const next = current === 'dark' ? 'light' : 'dark';
            html.setAttribute('data-bs-theme', next);
            localStorage.setItem('theme', next);
            updateIcon(next);
        });
    }

    function updateIcon(theme) {
        if (!toggle) return;
        toggle.innerHTML = theme === 'dark'
            ? '<i class="bi bi-sun"></i>'
            : '<i class="bi bi-moon-stars"></i>';
    }
})();

// ═══════════════════════════════════════════════════════════
// Jalali Datepicker
// ═══════════════════════════════════════════════════════════
document.addEventListener('DOMContentLoaded', function() {
    if (typeof jalaliDatepicker !== 'undefined') {
        jalaliDatepicker.startWatch({
            selector: '.jalali-datepicker',
            time: false,
            date: true,
            hideAfterChange: true,
            autoHide: true,
            showTodayBtn: true,
            showEmptyBtn: true,
            topSpace: 10,
            bottomSpace: 30,
            overflowSpace: 10,
            zIndex: 9999,
            container: 'body'
        });

        jalaliDatepicker.startWatch({
            selector: '.jalali-datepicker-time',
            time: true,
            date: true,
            hasSecond: false,
            hideAfterChange: true,
            autoHide: true,
            showTodayBtn: true,
            zIndex: 9999,
            container: 'body'
        });
    }
});

// Re-init datepicker when a modal opens (important!)
document.addEventListener('shown.bs.modal', function() {
    if (typeof jalaliDatepicker !== 'undefined') {
        // Delay to ensure modal is fully rendered
        setTimeout(function() {
            jalaliDatepicker.startWatch({
                selector: '.jalali-datepicker',
                time: false,
                date: true,
                hideAfterChange: true,
                autoHide: true,
                showTodayBtn: true,
                showEmptyBtn: true,
                zIndex: 99999,
                container: 'body'
            });

            jalaliDatepicker.startWatch({
                selector: '.jalali-datepicker-time',
                time: true,
                date: true,
                hasSecond: false,
                hideAfterChange: true,
                autoHide: true,
                showTodayBtn: true,
                zIndex: 99999,
                container: 'body'
            });
        }, 50);
    }
});

// ═══════════════════════════════════════════════════════════
// Sidebar collapse toggle
// ═══════════════════════════════════════════════════════════
(function() {
    const sidebar = document.getElementById('mainSidebar');
    const toggle = document.getElementById('sbToggle');
    const body = document.body;

    if (!sidebar || !toggle) return;

    const collapsed = localStorage.getItem('sidebar_collapsed') === '1';
    if (collapsed && window.innerWidth > 991) {
        body.classList.add('sidebar-collapsed');
    }

    toggle.addEventListener('click', function() {
        body.classList.toggle('sidebar-collapsed');
        const isCollapsed = body.classList.contains('sidebar-collapsed');
        localStorage.setItem('sidebar_collapsed', isCollapsed ? '1' : '0');
    });
})();

// ═══════════════════════════════════════════════════════════
// Mobile drawer
// ═══════════════════════════════════════════════════════════
(function() {
    const sidebar = document.getElementById('mainSidebar');
    const toggle = document.getElementById('sbMobileToggle');
    const backdrop = document.getElementById('sbBackdrop');

    if (!sidebar || !toggle || !backdrop) return;

    toggle.addEventListener('click', function() {
        sidebar.classList.add('show-mobile');
        backdrop.classList.add('show');
    });

    backdrop.addEventListener('click', function() {
        sidebar.classList.remove('show-mobile');
        backdrop.classList.remove('show');
    });

    sidebar.querySelectorAll('.sb-link').forEach(function(link) {
        link.addEventListener('click', function() {
            sidebar.classList.remove('show-mobile');
            backdrop.classList.remove('show');
        });
    });
})();
</script>

<?php if (isLoggedIn()): ?>
<!-- ═══════════════════════════════════════════════════════════
     Reminders: Browser Notification
═══════════════════════════════════════════════════════════ -->
<script>
(function() {
    if (!("Notification" in window)) return;

    const isAdmin = window.location.pathname.includes('/admin/');
    const basePath = isAdmin ? '../' : '';

    if (Notification.permission === "default") {
        document.addEventListener("click", function ask() {
            Notification.requestPermission();
            document.removeEventListener("click", ask);
        }, { once: true });
    }

    const shownKey = 'shownReminders';
    let shown = new Set();
    try {
        const stored = JSON.parse(localStorage.getItem(shownKey) || '[]');
        shown = new Set(stored);
    } catch(e) {
        shown = new Set();
    }

    function saveShown() {
        const arr = Array.from(shown).slice(-200);
        shown = new Set(arr);
        localStorage.setItem(shownKey, JSON.stringify(arr));
    }

    function checkReminders() {
        if (Notification.permission !== "granted") return;

        fetch(basePath + "reminders_check.php", { credentials: 'same-origin' })
            .then(r => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(data => {
                if (!data || !Array.isArray(data.items)) return;

                data.items.forEach(function(rem) {
                    if (shown.has(rem.id)) return;
                    shown.add(rem.id);

                    try {
                        new Notification("یادآور: " + rem.title, {
                            body: rem.description || "زمان یادآوری فرا رسیده",
                            tag: 'reminder-' + rem.id
                        });
                    } catch(e) {
                        console.error('Notification failed:', e);
                    }
                });

                saveShown();
            })
            .catch(err => {});
    }

    setTimeout(checkReminders, 5000);
    setInterval(checkReminders, 60000);

    const lastCleanup = localStorage.getItem('remindersCleanup');
    const now = Date.now();
    if (!lastCleanup || now - parseInt(lastCleanup) > 86400000) {
        localStorage.setItem('remindersCleanup', now.toString());
    }
})();
</script>
<?php endif; ?>

<?php if (isset($GLOBALS['__query_count'])): ?>
<div style="position:fixed;bottom:10px;left:10px;background:#000;color:#0f0;padding:8px 12px;font-family:monospace;font-size:12px;border-radius:6px;z-index:99999;">
    <?= $GLOBALS['__query_count'] ?> queries · <?= round(microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'], 3) ?>s
</div>
<?php endif; ?>
<script src="<?= $base ?? '' ?>auth-network.js?v=3" defer></script>

</body>
</html>