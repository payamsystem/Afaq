# Deployment secrets / اسرار تنظیمات استقرار

## فارسی

- فایل‌های واقعی `config.local.php` و `private/database.php` نباید در Git نگهداری شوند.
- `config.local.example.php` فقط نمونه و فاقد اعتبارنامه واقعی است.
- فایل تنظیمات عملیاتی باید خارج از مخزن و خارج از Document Root قرار بگیرد.
- در ساختار cPanel این پروژه، مسیر پیش‌فرض به‌صورت خودکار از مسیر اصلی برنامه تشخیص داده می‌شود: پوشه `afaq-private/config.local.php` در کنار پوشه برنامه. بنابراین در چیدمان استاندارد نیازی به تنظیم متغیر محیطی نیست.
- در صورت استفاده از مسیر دیگری، متغیر محیطی `APP_CONFIG_FILE` را با مسیر مطلق فایل تنظیمات تنظیم کنید. این مسیر باید خارج از پوشه اصلی برنامه باشد.
- قبل از حذف فایل ردیابی‌شده از checkout سرور، وجود فایل خارجی، دسترسی کاربر PHP به آن و اتصال دیتابیس را در یک محیط نگهداری کنترل‌شده تأیید کنید.
- اعتبارنامه‌های قبلاً منتشرشده را افشاشده فرض کنید: رمز دیتابیس و SMTP را تعویض کنید و هر سرویس/کلیدی را که در تاریخچه Git قرار گرفته بررسی و در صورت لزوم باطل کنید.
- حذف فایل در این commit، نسخه‌های قبلی را از تاریخچه Git پاک نمی‌کند. پاک‌سازی تاریخچه باید جداگانه و هماهنگ با همه cloneها انجام شود.
- این تغییر به‌تنهایی نباید روی production مستقر شود؛ ابتدا تنظیمات خارج از مخزن آماده و آزموده شود.

## English

- Real `config.local.php` and `private/database.php` files must never be stored in Git.
- `config.local.example.php` is a placeholder template and contains no real credentials.
- The live configuration must be stored outside both the repository and the document root.
- In this project's cPanel layout, the default path is resolved automatically as `afaq-private/config.local.php`, in a sibling directory next to the application directory. No environment variable is needed for this standard layout.
- If a different location is used, set `APP_CONFIG_FILE` to the absolute path of the external configuration file. The resolved file must remain outside the application root.
- Before the tracked file is removed from the server checkout, verify the external file exists, is readable by the PHP process, and the database connection works in a controlled maintenance window.
- Treat previously published credentials as exposed: rotate database and SMTP passwords, and review/revoke any other credentials found in Git history.
- Deleting a file in this commit does not erase older copies from Git history. History cleanup must be coordinated separately with all clones.
- Do not deploy this change by itself; prepare and verify the external configuration first.
