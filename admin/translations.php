<?php if (empty($translations)): ?>
    <!-- حالت خالی -->
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bi bi-translate" style="font-size:4rem; color:#ddd;"></i>
            <h4 class="mt-3">هیچ ترجمه‌ای پیدا نشد</h4>
            <?php if ($search): ?>
                <p class="text-muted">برای «<?= e($search) ?>» چیزی پیدا نکردیم.</p>
                <a href="?lang=<?= urlencode($lang_code) ?>" class="btn btn-primary">
                    پاک کردن جستجو
                </a>
            <?php else: ?>
                <p class="text-muted">هنوز ترجمه‌ای ثبت نشده.</p>
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addModal">
                    <i class="bi bi-plus-lg"></i> افزودن اولین ترجمه
                </button>
            <?php endif; ?>
        </div>
    </div>

<?php else: ?>
    <form method="POST" id="transForm">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_all">

        <div class="card">
            <div class="card-body p-0">
                <?php foreach ($translations as $index => $t): ?>
                    <?php
                    // 🔒 محافظت: اگه $t آرایه نبود، رد شو
                    if (!is_array($t)) {
                        continue;
                    }
                    $isEmpty = trim($t['trans_value'] ?? '') === '';
                    ?>
                    <div class="d-flex align-items-center gap-3 p-3 <?= $index > 0 ? 'border-top' : '' ?> <?= $isEmpty ? 'bg-warning bg-opacity-10' : '' ?>"
                         data-original="<?= e($t['trans_value'] ?? '') ?>"
                         style="transition: background 0.2s;">

                        <div style="min-width: 200px; max-width: 250px; flex-shrink:0;">
                            <code style="font-size:12px; color:#0d6efd; background:#e7f1ff; padding:3px 8px; border-radius:4px; word-break:break-all; display:inline-block;">
                                <?= e($t['trans_key'] ?? '') ?>
                            </code>
                            <div class="mt-1">
                                <button type="submit"
                                        name="delete_key"
                                        value="<?= e($t['trans_key'] ?? '') ?>"
                                        class="btn btn-sm btn-outline-danger"
                                        style="padding:1px 6px; font-size:11px;"
                                        onclick="return confirm('حذف شود؟')">
                                    <i class="bi bi-trash"></i> حذف
                                </button>
                            </div>
                        </div>

                        <div style="flex: 1;">
                            <input type="text"
                                   name="trans[<?= e($t['trans_key'] ?? '') ?>]"
                                   value="<?= e($t['trans_value'] ?? '') ?>"
                                   class="form-control form-control-sm"
                                   placeholder="ترجمه...">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="mt-3 p-3 bg-primary text-white rounded d-flex justify-content-between align-items-center">
            <div>
                <i class="bi bi-info-circle"></i>
                <span id="changesInfo">همه‌چیز ذخیره شده</span>
            </div>
            <button type="submit" class="btn btn-light fw-bold">
                <i class="bi bi-save"></i> ذخیره تغییرات
            </button>
        </div>
    </form>
<?php endif; ?>