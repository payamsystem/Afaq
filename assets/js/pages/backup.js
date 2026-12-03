/* ═══════════════════════════════════════════════════════════
   Backup Page Scripts - Upload zone interaction
   ═══════════════════════════════════════════════════════════ */

(function() {
    const zone = document.getElementById('uploadZone');
    const input = document.getElementById('backupFile');
    const fileName = document.getElementById('fileName');
    const uploadText = document.getElementById('uploadText');

    if (!zone || !input) return;

    // تغییر ظاهر با انتخاب فایل
    input.addEventListener('change', function() {
        if (this.files && this.files[0]) {
            zone.classList.add('has-file');
            fileName.textContent = '📎 ' + this.files[0].name;
            uploadText.textContent = 'آماده برای بازیابی';
        } else {
            zone.classList.remove('has-file');
            fileName.textContent = '';
            uploadText.textContent = 'کلیک کن یا فایل رو اینجا بکش';
        }
    });

    // Drag & drop
    zone.addEventListener('dragover', function(e) {
        e.preventDefault();
        zone.style.borderColor = 'rgba(255,255,255,.95)';
        zone.style.background = 'rgba(255,255,255,.15)';
    });

    zone.addEventListener('dragleave', function(e) {
        e.preventDefault();
        zone.style.borderColor = '';
        zone.style.background = '';
    });

    zone.addEventListener('drop', function(e) {
        e.preventDefault();
        zone.style.borderColor = '';
        zone.style.background = '';

        if (e.dataTransfer.files && e.dataTransfer.files[0]) {
            input.files = e.dataTransfer.files;
            input.dispatchEvent(new Event('change'));
        }
    });
})();