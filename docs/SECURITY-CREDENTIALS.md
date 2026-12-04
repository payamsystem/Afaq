# Deployment secrets / اسرار تنظیمات استقرار

## فارسی

- فایل‌های واقعی `config.local.php` و `private/database.php` نباید در Git نگهداری شوند.
- `config.local.php.example.php` فقط نمونه و فاقد اعتبارنامه واقعی است.
- پیش از استقرار این تغییر، فایل تنظیمات واقعی سرور را به مسیری خارج از مخزن و خارج از Document Root منتقل کنید.
- سپس متغیر محیطی `APP_CONFIG_FILE` را در محیط PHP به مسیر مطلق فایل منتقل‌شده تنظیم کنید. برنامه این متغیر را در `includes/database_connection.php` می‌خواند.
- قبل از حذف فایل ردیابی‌شده از checkout سرور، وجود فایل خارجی، دسترسی کاربر PHP به آن و اتصال دیتابیس را در یک محیط نگهداری کنترل‌شده تأیید کنید.
- اعتبارنامه‌های قبلاً منتشرشده را افشاشده فرض کنید: رمز دیتابیس و SMTP را تعویض کنید و هر سرویس/کلیدی را که در تاریخچه Git قرار گرفته بررسی و در صورت لزوم باطل کنید.
- حذف فایل در این commit، نسخه‌های قبلی را از تاریخچه Git پاک نمی‌کند. پاک‌سازی تاریخچه باید جداگانه و هماهنگ با همه cloneها انجام شود.
- این تغییر به‌تنهایی نباید روی production مستقر شود؛ ابتدا تنظیمات خارج از مخزن آماده و آزموده شود.

## English

- Real `config.local.php` and `private/database.php` files must never be stored in Git.
- `config.local.example.php` is a placeholder template and contains no real credentials.
- Before deploying this change, move the live configuration file to a location outside both the repository and the document root.
- Set the PHP environment variable `APP_CONFIG_FILE` to the absolute path of that external file. The application reads this variable in `includes/database_connection.php`.
- Before the tracked file is removed from the server checkout, verify the external file exists, is readable by the PHP process, and the database connection works in a controlled maintenance window.
- Treat previously published credentials as exposed: rotate database and SMTP passwords, and review/revoke any other credentials found in Git history.
- Deleting a file in this commit does not erase older copies from Git history. History cleanup must be coordinated separately with all clones.
- Do not deploy this change by itself; prepare and verify the external configuration first.
