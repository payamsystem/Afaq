<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('contacts');

$current_page = 'contacts';
$page_title = 'ورود مخاطبین';
$uid = (int) currentUserId();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function ci_normalize_phone(string $value): string
{
    $value = trim($value);
    $value = strtr($value, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    return preg_replace('/[^0-9+]/u', '', $value) ?? '';
}

function ci_substr(string $value, int $start, int $length): string
{
    if (function_exists('mb_substr')) return mb_substr($value, $start, $length, 'UTF-8');
    $parts = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if ($parts === false) return substr($value, $start, $length);
    return implode('', array_slice($parts, $start, $length));
}

function ci_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function ci_clean_text(?string $value): string
{
    $value = (string) $value;
    $value = str_replace(["\r", "\0"], ['', ''], $value);
    return trim($value);
}

function ci_unescape_vcard(string $value): string
{
    $value = str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $value);
    return trim($value);
}

function ci_parse_vcards(string $content): array
{
    $content = preg_replace("/\r\n[ \t]/", '', $content) ?? $content;
    $content = preg_replace("/\n[ \t]/", '', $content) ?? $content;
    $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
    $cards = [];
    $current = null;

    foreach ($lines as $line) {
        $line = trim($line);
        if (strcasecmp($line, 'BEGIN:VCARD') === 0) {
            $current = ['phones'=>[], 'emails'=>[], 'addresses'=>[], 'links'=>[], 'custom'=>[], 'raw'=>[]];
            continue;
        }
        if ($current === null) continue;
        if (strcasecmp($line, 'END:VCARD') === 0) {
            $cards[] = $current;
            $current = null;
            continue;
        }
        $current['raw'][] = $line;
        if ($line === '' || !str_contains($line, ':')) continue;

        [$left, $value] = explode(':', $line, 2);
        $parts = explode(';', $left);
        $property = strtoupper(array_shift($parts) ?? '');
        $params = [];
        foreach ($parts as $part) {
            if (str_contains($part, '=')) {
                [$k, $v] = explode('=', $part, 2);
                $params[strtoupper($k)] = trim($v, '"');
            } else {
                $params['TYPE'] = ($params['TYPE'] ?? '') . ',' . $part;
            }
        }

        if (($params['ENCODING'] ?? '') === 'QUOTED-PRINTABLE') {
            $value = quoted_printable_decode($value);
            $charset = $params['CHARSET'] ?? '';
            if ($charset && function_exists('iconv')) {
                $converted = @iconv($charset, 'UTF-8//IGNORE', $value);
                if ($converted !== false) $value = $converted;
            }
        }
        $value = ci_unescape_vcard($value);
        $types = strtolower($params['TYPE'] ?? 'other');

        switch ($property) {
            case 'FN':
                $current['name'] = $value;
                break;
            case 'N':
                $n = array_map('ci_unescape_vcard', explode(';', $value));
                $current['last_name'] = $n[0] ?? '';
                $current['first_name'] = $n[1] ?? '';
                $current['middle_name'] = $n[2] ?? '';
                $current['prefix'] = $n[3] ?? '';
                $current['suffix'] = $n[4] ?? '';
                break;
            case 'NICKNAME':
                $current['nickname'] = $value;
                break;
            case 'TEL':
                if ($value !== '') $current['phones'][] = ['value'=>$value, 'label'=>$types];
                break;
            case 'EMAIL':
                if ($value !== '') $current['emails'][] = ['value'=>$value, 'label'=>$types];
                break;
            case 'ORG':
                $current['company'] = str_replace(';', ' / ', $value);
                break;
            case 'TITLE':
                $current['job_title'] = $value;
                break;
            case 'BDAY':
                $current['birthday'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
                break;
            case 'URL':
                if ($value !== '') $current['website'] = $value;
                break;
            case 'NOTE':
                $current['notes'] = trim(($current['notes'] ?? '') . "\n" . $value);
                break;
            case 'ADR':
                $a = array_map('ci_unescape_vcard', explode(';', $value));
                $current['addresses'][] = [
                    'label'=>$types, 'po_box'=>$a[0] ?? '', 'extended_address'=>$a[1] ?? '',
                    'street'=>$a[2] ?? '', 'locality'=>$a[3] ?? '', 'region'=>$a[4] ?? '',
                    'postal_code'=>$a[5] ?? '', 'country'=>$a[6] ?? ''
                ];
                break;
            case 'IMPP':
                if ($value !== '') $current['links'][] = ['platform'=>'impp', 'url'=>$value, 'label'=>$types];
                break;
            case 'X-SOCIALPROFILE':
                $platform = strtolower($params['TYPE'] ?? 'social');
                if ($value !== '') $current['links'][] = ['platform'=>$platform, 'url'=>$value, 'label'=>$platform];
                break;
            case 'UID':
                $current['vcard_uid'] = $value;
                break;
        }
    }

    foreach ($cards as &$card) {
        $card['name'] = ci_clean_text($card['name'] ?? '');
        if ($card['name'] === '') {
            $card['name'] = trim(($card['first_name'] ?? '') . ' ' . ($card['middle_name'] ?? '') . ' ' . ($card['last_name'] ?? ''));
        }
        $card['name'] = $card['name'] !== '' ? $card['name'] : 'مخاطب بدون نام';
        $card['notes'] = trim($card['notes'] ?? '');
        $card['raw'] = implode("\r\n", $card['raw']);
    }
    unset($card);
    return $cards;
}

function ci_csv_value(array $row, array $aliases): string
{
    foreach ($aliases as $alias) {
        foreach ($row as $key => $value) {
            if (ci_lower(trim((string)$key)) === ci_lower($alias)) {
                return ci_clean_text((string)$value);
            }
        }
    }
    return '';
}

function ci_count_csv_records(string $content, int $limit): int
{
    $first = strtok($content, "\r\n") ?: '';
    $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) return $limit + 1;
    fwrite($stream, $content);
    rewind($stream);
    if (fgetcsv($stream, 0, $delimiter, '"', '\\') === false) {
        fclose($stream);
        return 0;
    }
    $count = 0;
    while (($values = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
        if (count(array_filter($values, static fn($value) => trim((string) $value) !== '')) === 0) continue;
        if (++$count > $limit) break;
    }
    fclose($stream);
    return $count;
}

function ci_count_vcards(string $content, int $limit): int
{
    $count = 0;
    $offset = 0;
    while (preg_match('/^BEGIN:VCARD\s*$/mi', $content, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
        if (++$count > $limit) break;
        $offset = $match[0][1] + strlen($match[0][0]);
    }
    return $count;
}

function ci_parse_csv(string $content): array
{
    $first = strtok($content, "\r\n") ?: '';
    $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $content);
    rewind($stream);
    $headers = fgetcsv($stream, 0, $delimiter, '"', '\\');
    if (!$headers || count($headers) < 2) {
        fclose($stream);
        throw new RuntimeException('ساختار CSV معتبر نیست؛ فایل باید سطر عنوان ستون‌ها داشته باشد.');
    }
    $headers = array_map(static function ($h) {
        $h = preg_replace('/^\xEF\xBB\xBF/', '', (string)$h) ?? (string)$h;
        return trim($h);
    }, $headers);

    $records = [];
    while (($values = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
        if (count(array_filter($values, static fn($v) => trim((string)$v) !== '')) === 0) continue;
        $row = [];
        foreach ($headers as $i => $header) $row[$header] = $values[$i] ?? '';
        $name = ci_csv_value($row, ['name','full name','display name','نام','نام کامل','نام و نام خانوادگی']);
        if ($name === '') {
            $firstName = ci_csv_value($row, ['first name','given name','نام کوچک']);
            $lastName = ci_csv_value($row, ['last name','family name','نام خانوادگی']);
            $name = trim($firstName . ' ' . $lastName);
        }
        $phone = ci_csv_value($row, ['phone','mobile','telephone','شماره','تلفن','موبایل','شماره موبایل']);
        $email = ci_csv_value($row, ['email','e-mail','ایمیل']);
        $records[] = [
            'name'=>$name !== '' ? $name : 'مخاطب بدون نام',
            'first_name'=>ci_csv_value($row, ['first name','given name','نام کوچک']),
            'last_name'=>ci_csv_value($row, ['last name','family name','نام خانوادگی']),
            'nickname'=>ci_csv_value($row, ['nickname','نام مستعار']),
            'company'=>ci_csv_value($row, ['organization','company','شرکت','سازمان']),
            'job_title'=>ci_csv_value($row, ['title','job title','سمت','عنوان شغلی']),
            'birthday'=>'',
            'website'=>ci_csv_value($row, ['website','url','وب‌سایت','وب سایت']),
            'notes'=>ci_csv_value($row, ['notes','note','یادداشت']),
            'phones'=>$phone !== '' ? [['value'=>$phone,'label'=>'mobile']] : [],
            'emails'=>$email !== '' ? [['value'=>$email,'label'=>'other']] : [],
            'addresses'=>[], 'links'=>[], 'custom'=>[], 'vcard_uid'=>'', 'raw'=>''
        ];
    }
    fclose($stream);
    return $records;
}

function ci_contact_exists(PDO $pdo, int $uid, array $record): bool
{
    $phones = [];
    foreach (($record['phones'] ?? []) as $phone) {
        $normalized = ci_normalize_phone((string)($phone['value'] ?? ''));
        if ($normalized !== '') $phones[] = $normalized;
    }
    $emails = [];
    foreach (($record['emails'] ?? []) as $email) {
        $normalized = strtolower(trim((string)($email['value'] ?? '')));
        if ($normalized !== '') $emails[] = $normalized;
    }

    foreach ($phones as $phone) {
        $stmt = $pdo->prepare("SELECT 1 FROM contact_phones WHERE user_id=? AND normalized_phone=? LIMIT 1");
        $stmt->execute([$uid, $phone]);
        if ($stmt->fetchColumn()) return true;
        $stmt = $pdo->prepare("SELECT 1 FROM contacts WHERE user_id=? AND REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'(',''),')','')=? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$uid, $phone]);
        if ($stmt->fetchColumn()) return true;
    }
    foreach ($emails as $email) {
        $stmt = $pdo->prepare("SELECT 1 FROM contact_emails WHERE user_id=? AND normalized_email=? LIMIT 1");
        $stmt->execute([$uid, $email]);
        if ($stmt->fetchColumn()) return true;
        $stmt = $pdo->prepare("SELECT 1 FROM contacts WHERE user_id=? AND LOWER(email)=? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$uid, $email]);
        if ($stmt->fetchColumn()) return true;
    }
    return false;
}

function ci_mark_duplicates(PDO $pdo, int $uid, array &$records): void
{
    $phones = [];
    $emails = [];
    foreach ($records as $record) {
        foreach (($record['phones'] ?? []) as $phone) {
            $value = ci_normalize_phone((string) ($phone['value'] ?? ''));
            if ($value !== '') $phones[$value] = true;
        }
        foreach (($record['emails'] ?? []) as $email) {
            $value = strtolower(trim((string) ($email['value'] ?? '')));
            if ($value !== '') $emails[$value] = true;
        }
    }

    $existingPhones = [];
    $phoneValues = array_keys($phones);
    if ($phoneValues) {
        $marks = implode(',', array_fill(0, count($phoneValues), '?'));
        $stmt = $pdo->prepare("SELECT normalized_phone FROM contact_phones WHERE user_id=? AND normalized_phone IN ($marks)");
        $stmt->execute(array_merge([$uid], $phoneValues));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) $existingPhones[(string) $value] = true;

        $legacyExpr = "REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'(',''),')','')";
        $stmt = $pdo->prepare("SELECT $legacyExpr AS normalized_phone FROM contacts WHERE user_id=? AND deleted_at IS NULL AND phone IS NOT NULL AND $legacyExpr IN ($marks)");
        $stmt->execute(array_merge([$uid], $phoneValues));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) $existingPhones[(string) $value] = true;
    }

    $existingEmails = [];
    $emailValues = array_keys($emails);
    if ($emailValues) {
        $marks = implode(',', array_fill(0, count($emailValues), '?'));
        $stmt = $pdo->prepare("SELECT normalized_email FROM contact_emails WHERE user_id=? AND normalized_email IN ($marks)");
        $stmt->execute(array_merge([$uid], $emailValues));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) $existingEmails[(string) $value] = true;

        $stmt = $pdo->prepare("SELECT LOWER(email) AS normalized_email FROM contacts WHERE user_id=? AND deleted_at IS NULL AND email IS NOT NULL AND LOWER(email) IN ($marks)");
        $stmt->execute(array_merge([$uid], $emailValues));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) $existingEmails[(string) $value] = true;
    }

    // Also detect duplicates within the uploaded file, not only in saved contacts.
    $seenPhones = [];
    $seenEmails = [];

    foreach ($records as &$record) {
        $duplicate = false;

        foreach (($record['phones'] ?? []) as $phone) {
            $value = ci_normalize_phone((string) ($phone['value'] ?? ''));
            if ($value === '') continue;
            if (isset($existingPhones[$value]) || isset($seenPhones[$value])) {
                $duplicate = true;
            }
            $seenPhones[$value] = true;
        }

        foreach (($record['emails'] ?? []) as $email) {
            $value = strtolower(trim((string) ($email['value'] ?? '')));
            if ($value === '') continue;
            if (isset($existingEmails[$value]) || isset($seenEmails[$value])) {
                $duplicate = true;
            }
            $seenEmails[$value] = true;
        }

        $record['duplicate'] = $duplicate;
    }
    unset($record);
}

$errors = [];
$notice = '';
$preview = $_SESSION['contacts_import_preview'] ?? null;
$previewToken = $_SESSION['contacts_import_token'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'preview') {
        unset($_SESSION['contacts_import_preview'], $_SESSION['contacts_import_token']);
        if (!isset($_FILES['contacts_file']) || $_FILES['contacts_file']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'بارگذاری فایل انجام نشد.';
        } elseif ((int)$_FILES['contacts_file']['size'] > 8 * 1024 * 1024) {
            $errors[] = 'حجم فایل نباید بیشتر از ۸ مگابایت باشد.';
        } else {
            $tmp = (string) $_FILES['contacts_file']['tmp_name'];
            $ext = strtolower(pathinfo((string)$_FILES['contacts_file']['name'], PATHINFO_EXTENSION));

            if (!is_uploaded_file($tmp)) {
                $errors[] = 'فایل بارگذاری‌شده معتبر نیست.';
            } else {
                $content = file_get_contents($tmp);
                if ($content === false) {
                    $errors[] = 'خواندن فایل ممکن نیست.';
                } elseif (!in_array($ext, ['vcf','vcard','csv'], true)) {
                    $errors[] = 'فقط فایل‌های VCF و CSV پذیرفته می‌شوند.';
                } else {
                    // Count logical records without building the parsed contact array.
                    // fgetcsv correctly handles quoted CSV fields containing embedded newlines.
                    $recordCount = $ext === 'csv'
                        ? ci_count_csv_records($content, 1000)
                        : ci_count_vcards($content, 1000);

                    if ($recordCount > 1000) {
                        $errors[] = 'در هر نوبت حداکثر ۱۰۰۰ مخاطب وارد کنید.';
                    } else {
                        try {
                            $records = $ext === 'csv' ? ci_parse_csv($content) : ci_parse_vcards($content);
                            if (!$records) throw new RuntimeException('هیچ مخاطبی در فایل پیدا نشد.');
                            if (count($records) > 1000) throw new RuntimeException('در هر نوبت حداکثر ۱۰۰۰ مخاطب وارد کنید.');

                            ci_mark_duplicates($pdo, $uid, $records);
                            foreach ($records as $i => &$record) {
                                $record['source_index'] = $i;
                            }
                            unset($record);

                            $_SESSION['contacts_import_preview'] = $records;
                            $_SESSION['contacts_import_token'] = bin2hex(random_bytes(24));
                            $preview = $records;
                            $previewToken = $_SESSION['contacts_import_token'];
                        } catch (Throwable $e) {
                            $errors[] = $e->getMessage();
                        }
                    }
                }
            }
        }
    } elseif ($action === 'import') {
        $saved = $_SESSION['contacts_import_preview'] ?? [];
        $token = (string)($_POST['preview_token'] ?? '');
        if (!$saved || !hash_equals((string)($_SESSION['contacts_import_token'] ?? ''), $token)) {
            $errors[] = 'پیش‌نمایش منقضی شده است؛ فایل را دوباره انتخاب کنید.';
        } else {
            $selected = $_POST['selected'] ?? [];
            $selected = array_values(array_unique(array_filter(array_map('intval', (array)$selected), static fn($i) => $i >= 0 && isset($saved[$i]))));
            $skipDuplicates = isset($_POST['skip_duplicates']);
            $inserted = 0;
            try {
                $pdo->beginTransaction();
                $insertContact = $pdo->prepare("
                    INSERT INTO contacts
                    (user_id,name,first_name,middle_name,last_name,nickname,company,job_title,birthday,website,notes,vcard_uid,vcard_data)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                ");
                $insertPhone = $pdo->prepare("INSERT INTO contact_phones (user_id,contact_id,label,phone,normalized_phone,is_primary,sort_order) VALUES (?,?,?,?,?,?,?)");
                $insertEmail = $pdo->prepare("INSERT INTO contact_emails (user_id,contact_id,label,email,normalized_email,is_primary,sort_order) VALUES (?,?,?,?,?,?,?)");
                $insertAddress = $pdo->prepare("INSERT INTO contact_addresses (user_id,contact_id,label,po_box,extended_address,street,locality,region,postal_code,country,is_primary) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                $insertLink = $pdo->prepare("INSERT INTO contact_links (user_id,contact_id,platform,label,username,url,is_primary) VALUES (?,?,?,?,?,?,?)");

                foreach ($selected as $index) {
                    $r = $saved[$index];
                    if ($skipDuplicates && ci_contact_exists($pdo, $uid, $r)) continue;

                    $name = trim((string)($r['name'] ?? ''));
                    if ($name === '') $name = 'مخاطب بدون نام';
                    $insertContact->execute([
                        $uid, ci_substr($name,0,100),
                        $r['first_name'] ?? null, $r['middle_name'] ?? null, $r['last_name'] ?? null,
                        $r['nickname'] ?? null, $r['company'] ?? null, $r['job_title'] ?? null,
                        !empty($r['birthday']) && preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$r['birthday']) ? $r['birthday'] : null,
                        $r['website'] ?? null, $r['notes'] ?? null, $r['vcard_uid'] ?? null,
                        $r['raw'] ?? null
                    ]);
                    $contactId = (int)$pdo->lastInsertId();

                    foreach (($r['phones'] ?? []) as $i => $phone) {
                        $value = trim((string)($phone['value'] ?? ''));
                        if ($value === '') continue;
                        $insertPhone->execute([$uid,$contactId,ci_substr((string)($phone['label'] ?? 'other'),0,40),ci_substr($value,0,50),ci_normalize_phone($value) ?: null,$i===0?1:0,$i]);
                    }
                    foreach (($r['emails'] ?? []) as $i => $email) {
                        $value = trim((string)($email['value'] ?? ''));
                        if ($value === '' || !filter_var($value,FILTER_VALIDATE_EMAIL)) continue;
                        $insertEmail->execute([$uid,$contactId,ci_substr((string)($email['label'] ?? 'other'),0,40),ci_substr($value,0,254),strtolower($value),$i===0?1:0,$i]);
                    }
                    foreach (($r['addresses'] ?? []) as $address) {
                        $insertAddress->execute([
                            $uid,$contactId,ci_substr((string)($address['label']??'other'),0,40),
                            $address['po_box']??null,$address['extended_address']??null,$address['street']??null,
                            $address['locality']??null,$address['region']??null,$address['postal_code']??null,
                            $address['country']??null,0
                        ]);
                    }
                    foreach (($r['links'] ?? []) as $link) {
                        $url = trim((string)($link['url'] ?? ''));
                        if ($url === '') continue;
                        $insertLink->execute([$uid,$contactId,ci_substr((string)($link['platform']??'other'),0,40),ci_substr((string)($link['label']??''),0,80),null,ci_substr($url,0,1000),0]);
                    }
                    $inserted++;
                }
                $pdo->commit();
                unset($_SESSION['contacts_import_preview'], $_SESSION['contacts_import_token']);
                $preview = null;
                $notice = $inserted . ' مخاطب با موفقیت وارد شد.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'ورود اطلاعات انجام نشد: ' . $e->getMessage();
            }
        }
    }
}

if ($preview === null) {
    $preview = $_SESSION['contacts_import_preview'] ?? null;
    $previewToken = (string)($_SESSION['contacts_import_token'] ?? '');
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h4 class="mb-1"><i class="bi bi-person-lines-fill me-2"></i>ورود مخاطبین</h4>
            <div class="text-muted small">انتقال مخاطبین از گوشی با فرمت استاندارد VCF یا CSV</div>
        </div>
        <a href="contacts.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-right"></i> بازگشت به مخاطبین</a>
    </div>

    <?php if ($notice): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endforeach; ?>

    <?php if (!$preview): ?>
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <h5 class="mb-3">۱. انتخاب فایل مخاطبین</h5>
                <form method="post" enctype="multipart/form-data">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="preview">
                    <input type="hidden" name="MAX_FILE_SIZE" value="8388608">
                    <div class="mb-3">
                        <input type="file" name="contacts_file" class="form-control form-control-lg" accept=".vcf,.vcard,.csv,text/vcard,text/csv" required>
                        <div class="form-text">حداکثر ۸ مگابایت و ۱۰۰۰ مخاطب در هر نوبت.</div>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-eye me-1"></i> بررسی و پیش‌نمایش</button>
                </form>
            </div>
        </div>
        <div class="card mt-3">
            <div class="card-body">
                <h6>چطور از گوشی خروجی بگیرم؟</h6>
                <ul class="mb-0">
                    <li><strong>اندروید:</strong> برنامه مخاطبین را باز کن، از مدیریت مخاطبین گزینه Export را بزن و فایل VCF را ذخیره کن.</li>
                    <li><strong>آیفون:</strong> از iCloud Contacts می‌توانی مخاطبین را به‌صورت vCard خروجی بگیری.</li>
                    <li><strong>CSV:</strong> فایل باید سطر عنوان ستون‌ها داشته باشد؛ نام ستون‌های فارسی و انگلیسی رایج پشتیبانی می‌شوند.</li>
                </ul>
            </div>
        </div>
    <?php else: ?>
        <?php
            $duplicateCount = count(array_filter($preview, static fn($r) => !empty($r['duplicate'])));
            $totalCount = count($preview);
        ?>
        <div class="row g-3 mb-3">
            <div class="col-6 col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">کل شناسایی‌شده</div><div class="fs-3 fw-bold"><?= $totalCount ?></div></div></div></div>
            <div class="col-6 col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">احتمالاً تکراری</div><div class="fs-3 fw-bold text-warning"><?= $duplicateCount ?></div></div></div></div>
            <div class="col-12 col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">مخاطب جدید احتمالی</div><div class="fs-3 fw-bold text-success"><?= $totalCount-$duplicateCount ?></div></div></div></div>
        </div>
        <form method="post" class="card shadow-sm">
            <div class="card-body">
                <h5 class="mb-3">۲. بازبینی قبل از ورود</h5>
                <div class="d-flex gap-2 flex-wrap mb-3">
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="document.querySelectorAll('.ci-select').forEach(x=>x.checked=true)">انتخاب همه</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.querySelectorAll('.ci-select').forEach(x=>x.checked=false)">لغو انتخاب</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead><tr><th></th><th>نام</th><th>شماره‌ها</th><th>ایمیل‌ها</th><th>وضعیت</th></tr></thead>
                        <tbody>
                        <?php foreach ($preview as $i => $r): ?>
                            <tr>
                                <td><input class="form-check-input ci-select" type="checkbox" name="selected[]" value="<?= $i ?>" checked></td>
                                <td><?= e($r['name'] ?? 'مخاطب بدون نام') ?></td>
                                <td dir="ltr"><?php foreach (($r['phones']??[]) as $p): ?><div><?= e($p['value']??'') ?></div><?php endforeach; ?></td>
                                <td dir="ltr"><?php foreach (($r['emails']??[]) as $m): ?><div><?= e($m['value']??'') ?></div><?php endforeach; ?></td>
                                <td><?php if (!empty($r['duplicate'])): ?><span class="badge bg-warning text-dark">تکراری احتمالی</span><?php else: ?><span class="badge bg-success">جدید</span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer d-flex flex-wrap justify-content-between gap-2">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="import">
                <input type="hidden" name="preview_token" value="<?= e($previewToken) ?>">
                <label class="form-check-label"><input class="form-check-input me-1" type="checkbox" name="skip_duplicates" value="1" checked> رد کردن موارد تکراری</label>
                <div class="d-flex gap-2">
                    <a href="contacts_import.php" class="btn btn-outline-secondary">لغو</a>
                    <button type="submit" class="btn btn-success"><i class="bi bi-cloud-upload me-1"></i> وارد کردن انتخاب‌شده‌ها</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
