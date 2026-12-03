/* ═══════════════════════════════════════════════════════════
   Profile Page Scripts - Password strength + match check
   ═══════════════════════════════════════════════════════════ */

(function() {
    const input = document.getElementById('newPassword');
    const segs = document.querySelectorAll('.pf-strength-seg');
    const text = document.getElementById('strengthText');

    if (!input) return;

    input.addEventListener('input', function() {
        const val = this.value;
        let score = 0;

        if (val.length >= 8) score++;
        if (val.length >= 12) score++;
        if (/[a-z]/.test(val) && /[A-Z]/.test(val)) score++;
        if (/\d/.test(val) && /[^a-zA-Z0-9]/.test(val)) score++;
        if (val.length >= 16) score = Math.min(4, score + 1);

        const colors = ['#dc3545', '#fd7e14', '#ffc107', '#198754'];
        const labels = ['ضعیف', 'متوسط', 'خوب', 'قوی'];

        segs.forEach((seg, i) => {
            seg.style.background = i < score ? colors[score - 1] : 'var(--ds-border)';
        });

        if (val.length === 0) {
            text.textContent = '';
            text.style.color = '';
        } else {
            text.textContent = labels[Math.max(0, score - 1)];
            text.style.color = colors[Math.max(0, score - 1)];
        }
    });
})();

(function() {
    const pwd = document.getElementById('newPassword');
    const confirm = document.getElementById('confirmPassword');
    const error = document.getElementById('matchError');

    if (!pwd || !confirm || !error) return;

    function check() {
        if (confirm.value === '') {
            error.classList.add('d-none');
            confirm.style.borderColor = '';
            return;
        }
        if (pwd.value !== confirm.value) {
            error.classList.remove('d-none');
            confirm.style.borderColor = '#dc3545';
        } else {
            error.classList.add('d-none');
            confirm.style.borderColor = '#198754';
        }
    }

    pwd.addEventListener('input', check);
    confirm.addEventListener('input', check);
})();