/* ═══════════════════════════════════════════════════════════
   Admin Groups Page Scripts - Permission counter
   ═══════════════════════════════════════════════════════════ */

(function() {
    const selector = document.getElementById('permSelector');
    const counter = document.getElementById('permCount');
    if (!selector || !counter) return;

    function updateCount() {
        const checked = selector.querySelectorAll('input[type="checkbox"]:checked').length;
        counter.textContent = checked;
        counter.style.color = checked === 0 ? '#dc3545' : (checked === 1 ? '#b8860b' : '#198754');
    }

    selector.addEventListener('change', updateCount);
    updateCount();
})();