/* ═══════════════════════════════════════════════════════════
   Calendar Page Scripts
   ═══════════════════════════════════════════════════════════ */

/**
 * Day details modal
 */
function openDayModal(cell, jy, jm, jd) {
    const dateStr = jy + '/' + String(jm).padStart(2, '0') + '/' + String(jd).padStart(2, '0');
    document.getElementById('detailsDayLabel').textContent = dateStr;

    const items = JSON.parse(cell.dataset.items || '[]');
    const content = document.getElementById('dayDetailsContent');

    if (items.length === 0) {
        content.innerHTML = '<div class="cal-empty"><i class="bi bi-calendar-x"></i>برای این روز برنامه‌ای ثبت نشده.</div>';
    } else {
        content.innerHTML = '';
        items.forEach(function(item) {
            let url = '#';
            if (item.type === 'note')              url = 'notes.php?edit=' + item.id;
            else if (item.type === 'habit')        url = 'habits.php';
            else if (item.type === 'transaction')  url = 'finance.php?edit=' + item.id;
            else                                   url = '?jy=' + jy + '&jm=' + jm + '&' + item.type + '=' + item.id;

            const row = document.createElement('a');
            row.href = url;
            row.className = 'd-flex justify-content-between align-items-center py-2 border-bottom text-decoration-none text-body';

            const left = document.createElement('span');
            left.textContent = item.title;

            const badge = document.createElement('span');
            const colors = {
                event: 'bg-info text-dark',
                todo: 'bg-primary',
                reminder: 'bg-warning text-dark',
                note: 'bg-secondary',
                habit: 'bg-success',
                transaction: 'bg-success',
            };
            const labels = {
                event: 'رویداد',
                todo: 'کار',
                reminder: 'یادآور',
                note: 'یادداشت',
                habit: 'عادت',
                transaction: 'مالی',
            };
            badge.className = 'badge ' + (colors[item.type] || 'bg-secondary');
            badge.textContent = labels[item.type] || '';

            row.appendChild(left);
            row.appendChild(badge);
            content.appendChild(row);
        });
    }

    document.getElementById('addFromDetailsBtn').onclick = function() {
        bootstrap.Modal.getInstance(document.getElementById('dayDetailsModal')).hide();
        openAddModal(jy, jm, jd);
    };

    new bootstrap.Modal(document.getElementById('dayDetailsModal')).show();
}

/**
 * Add-from-day modal
 */
function openAddModal(jy, jm, jd) {
    const dateStr = jy + '/' + String(jm).padStart(2, '0') + '/' + String(jd).padStart(2, '0');

    document.getElementById('selectedDayLabel').textContent = dateStr;
    document.getElementById('addTodoDate').value = dateStr;
    document.getElementById('addEventDate2').value = dateStr;
    document.getElementById('addReminderDate').value = dateStr;

    const firstTab = document.querySelector('#addDayModal .nav-link');
    if (firstTab && typeof bootstrap !== 'undefined') {
        new bootstrap.Tab(firstTab).show();
    }

    new bootstrap.Modal(document.getElementById('addDayModal')).show();
}