<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('contacts');

$uid = (int) currentUserId();
$format = strtolower(trim((string)($_GET['format'] ?? '')));
$favoriteOnly = isset($_GET['favorites']) && (string)$_GET['favorites'] === '1';
$groupId = filter_var($_GET['group_id'] ?? null, FILTER_VALIDATE_INT);
if ($groupId === false || $groupId === null || $groupId < 0) {
    $groupId = 0;
}

function ce_text($value): string
{
    return trim((string)($value ?? ''));
}

function ce_vcard_escape(string $value): string
{
    $value = str_replace(["\\", ";", ",", "\r\n", "\r", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $value);
    return $value;
}

/** Fold a vCard content line at no more than 75 UTF-8 octets per physical line. */
function ce_vcard_fold(string $line): string
{
    $out = '';
    $current = '';
    $limit = 75;
    $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        $chars = str_split($line);
    }
    foreach ($chars as $char) {
        if ($current !== '' && strlen($current . $char) > $limit) {
            $out .= $current . "\r\n";
            $current = ' ' . $char;
            $limit = 75;
        } else {
            $current .= $char;
        }
    }
    return $out . $current . "\r\n";
}

function ce_prop(string $name, string $value, array $params = []): string
{
    if ($value === '') {
        return '';
    }
    $suffix = '';
    foreach ($params as $key => $param) {
        $param = strtoupper((string)$param);
        $param = preg_replace('/[^A-Z0-9-]/', '', $param) ?? '';
        if ($param !== '') {
            $suffix .= ';' . strtoupper($key) . '=' . $param;
        }
    }
    return ce_vcard_fold($name . $suffix . ':' . ce_vcard_escape($value));
}

function ce_date_to_vcard($value): string
{
    $value = ce_text($value);
    if ($value === '') return '';
    $dt = DateTime::createFromFormat('!Y-m-d', substr($value, 0, 10));
    return $dt ? $dt->format('Y-m-d') : '';
}

function ce_csv_join(array $rows, string $key, string $separator = ' | '): string
{
    $values = [];
    foreach ($rows as $row) {
        $v = ce_text($row[$key] ?? '');
        if ($v !== '') $values[] = $v;
    }
    return implode($separator, $values);
}

/**
 * Prevent spreadsheet applications from evaluating untrusted CSV cells as formulas.
 * Prefixes formula-leading values (including those preceded by control/space bytes)
 * with an apostrophe while leaving ordinary contact data unchanged.
 */
function ce_csv_safe_cell($value): string
{
    $value = (string)($value ?? '');

    // A UTF-8 BOM before a formula must not bypass spreadsheet protection.
    if (strncmp($value, "\xEF\xBB\xBF", 3) === 0) {
        $value = substr($value, 3);
    }

    if (
        $value !== '' &&
        (
            preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1 ||
            preg_match('/^[\t\r\n]/', $value) === 1
        )
    ) {
        return "'" . $value;
    }

    return $value;
}

try {
    $where = ['c.user_id = ?', 'c.deleted_at IS NULL'];
    $params = [$uid];
    if ($favoriteOnly) {
        $where[] = 'c.is_favorite = 1';
    }
    if ($groupId > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM contact_group_members gm WHERE gm.user_id = c.user_id AND gm.contact_id = c.id AND gm.group_id = ?)';
        $params[] = $groupId;
        $groupCheck = $pdo->prepare('SELECT id FROM contact_groups WHERE id = ? AND user_id = ? LIMIT 1');
        $groupCheck->execute([$groupId, $uid]);
        if (!$groupCheck->fetchColumn()) {
            http_response_code(404);
            exit('گروه مخاطبین پیدا نشد.');
        }
    }

    $sql = 'SELECT c.* FROM contacts c WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(NULLIF(c.first_name, ""), NULLIF(c.name, ""), c.last_name), c.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$contacts) {
        http_response_code(404);
        exit('مخاطبی برای خروجی گرفتن پیدا نشد.');
    }

    $ids = array_map(static fn($c) => (int)$c['id'], $contacts);
    $in = implode(',', array_fill(0, count($ids), '?'));

    $loadRows = static function (string $table, array $columns) use ($pdo, $uid, $in, $ids): array {
        $sql = 'SELECT ' . implode(',', $columns) . ' FROM ' . $table . ' WHERE user_id = ? AND contact_id IN (' . $in . ') ORDER BY contact_id, is_primary DESC, sort_order, id';
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$uid], $ids));
        $result = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $result[(int)$row['contact_id']][] = $row;
        }
        return $result;
    };

    $phones = $loadRows('contact_phones', ['id','contact_id','label','phone','is_primary','sort_order']);
    $emails = $loadRows('contact_emails', ['id','contact_id','label','email','is_primary','sort_order']);
    $addresses = $loadRows('contact_addresses', ['id','contact_id','label','po_box','extended_address','street','locality','region','postal_code','country','formatted_address','is_primary']);
    $links = $loadRows('contact_links', ['id','contact_id','platform','label','username','url','is_primary']);

    // Include legacy phone/email values if a contact has not yet been copied into the multi-value tables.
    foreach ($contacts as $c) {
        $id = (int)$c['id'];
        if (empty($phones[$id]) && ce_text($c['phone'] ?? '') !== '') {
            $phones[$id] = [['contact_id'=>$id,'label'=>'other','phone'=>$c['phone'],'is_primary'=>1]];
        }
        if (empty($emails[$id]) && ce_text($c['email'] ?? '') !== '') {
            $emails[$id] = [['contact_id'=>$id,'label'=>'other','email'=>$c['email'],'is_primary'=>1]];
        }
    }

    if ($format === 'csv') {
        $filename = 'fcs-contacts-' . date('Ymd-His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        $headers = ['First name','Middle name','Last name','Full name','Nickname','Company','Job title','Department','Birthday','Anniversary','Phones','Emails','Addresses','Website','Links','Notes','Favorite'];
        fputcsv($out, $headers);
        foreach ($contacts as $c) {
            $id = (int)$c['id'];
            $name = trim(implode(' ', array_filter([ce_text($c['prefix'] ?? ''), ce_text($c['first_name'] ?? ''), ce_text($c['middle_name'] ?? ''), ce_text($c['last_name'] ?? ''), ce_text($c['suffix'] ?? '')])));
            if ($name === '') $name = ce_text($c['name'] ?? '');
            $phoneRows = $phones[$id] ?? [];
            $emailRows = $emails[$id] ?? [];
            $addressValues = [];
            foreach ($addresses[$id] ?? [] as $a) {
                $addressValues[] = ce_text($a['formatted_address'] ?? '') ?: implode(', ', array_filter([ce_text($a['street'] ?? ''), ce_text($a['locality'] ?? ''), ce_text($a['region'] ?? ''), ce_text($a['postal_code'] ?? ''), ce_text($a['country'] ?? '')]));
            }
            $linkValues = [];
            foreach ($links[$id] ?? [] as $l) $linkValues[] = ce_text($l['platform'] ?? 'other') . ': ' . ce_text($l['url'] ?? '');
            $csvRow = [
                ce_text($c['first_name'] ?? ''), ce_text($c['middle_name'] ?? ''), ce_text($c['last_name'] ?? ''), $name,
                ce_text($c['nickname'] ?? ''), ce_text($c['company'] ?? ''), ce_text($c['job_title'] ?? ''), ce_text($c['department'] ?? ''),
                ce_text($c['birthday'] ?? ''), ce_text($c['anniversary'] ?? ''), ce_csv_join($phoneRows, 'phone'), ce_csv_join($emailRows, 'email'),
                implode(' | ', array_filter($addressValues)), ce_text($c['website'] ?? ''), implode(' | ', array_filter($linkValues)),
                ce_text($c['notes'] ?? ''), !empty($c['is_favorite']) ? 'Yes' : 'No'
            ];
            fputcsv($out, array_map('ce_csv_safe_cell', $csvRow));
        }
        fclose($out);
        exit;
    }

    if ($format === 'vcf' || $format === 'vcard') {
        $filename = 'fcs-contacts-' . date('Ymd-His') . '.vcf';
        header('Content-Type: text/vcard; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        foreach ($contacts as $c) {
            $id = (int)$c['id'];
            $first = ce_text($c['first_name'] ?? '');
            $middle = ce_text($c['middle_name'] ?? '');
            $last = ce_text($c['last_name'] ?? '');
            $prefix = ce_text($c['prefix'] ?? '');
            $suffix = ce_text($c['suffix'] ?? '');
            $full = trim(implode(' ', array_filter([$prefix, $first, $middle, $last, $suffix])));
            if ($full === '') $full = ce_text($c['name'] ?? '');
            if ($first === '' && $middle === '' && $last === '') $first = $full;

            echo "BEGIN:VCARD\r\nVERSION:4.0\r\n";
            echo ce_prop('UID', ce_text($c['vcard_uid'] ?? '') ?: ('urn:fcs-contact:' . $uid . ':' . $id));
            echo ce_prop('FN', $full !== '' ? $full : ('Contact ' . $id));
            echo ce_vcard_fold('N:' . implode(';', array_map('ce_vcard_escape', [$last,$first,$middle,$prefix,$suffix])));
            echo ce_prop('NICKNAME', ce_text($c['nickname'] ?? ''));
            echo ce_prop('X-PHONETIC-FIRST-NAME', ce_text($c['phonetic_name'] ?? ''));
            echo ce_prop('ORG', ce_text($c['company'] ?? '') . (ce_text($c['department'] ?? '') !== '' ? ';' . ce_vcard_escape(ce_text($c['department'])) : ''));
            echo ce_prop('TITLE', ce_text($c['job_title'] ?? ''));
            $birthday = ce_date_to_vcard($c['birthday'] ?? '');
            if ($birthday !== '') echo ce_prop('BDAY', $birthday);
            $anniversary = ce_date_to_vcard($c['anniversary'] ?? '');
            if ($anniversary !== '') echo ce_prop('ANNIVERSARY', $anniversary);
            echo ce_prop('URL', ce_text($c['website'] ?? ''));
            $photo = ce_text($c['photo_url'] ?? '');
            if ($photo !== '' && preg_match('~^https?://~i', $photo)) echo ce_prop('PHOTO', $photo, ['VALUE'=>'uri']);

            foreach ($phones[$id] ?? [] as $p) {
                $label = strtolower(ce_text($p['label'] ?? 'other'));
                $type = in_array($label, ['cell','mobile','home','work','main','fax','pager'], true) ? ($label === 'mobile' ? 'cell' : $label) : 'text';
                echo ce_prop('TEL', ce_text($p['phone'] ?? ''), ['TYPE'=>$type]);
            }
            foreach ($emails[$id] ?? [] as $e) {
                $label = strtolower(ce_text($e['label'] ?? 'other'));
                $type = in_array($label, ['home','work'], true) ? $label : 'other';
                echo ce_prop('EMAIL', ce_text($e['email'] ?? ''), ['TYPE'=>$type]);
            }
            foreach ($addresses[$id] ?? [] as $a) {
                $parts = [ce_text($a['po_box'] ?? ''), ce_text($a['extended_address'] ?? ''), ce_text($a['street'] ?? ''), ce_text($a['locality'] ?? ''), ce_text($a['region'] ?? ''), ce_text($a['postal_code'] ?? ''), ce_text($a['country'] ?? '')];
                if (implode('', $parts) !== '') {
                    echo ce_vcard_fold('ADR;TYPE=' . (preg_match('/^[A-Za-z-]+$/', ce_text($a['label'] ?? 'other')) ? strtoupper($a['label']) : 'OTHER') . ':' . implode(';', array_map('ce_vcard_escape', $parts)));
                } elseif (ce_text($a['formatted_address'] ?? '') !== '') {
                    echo ce_prop('LABEL', ce_text($a['formatted_address']));
                }
            }
            foreach ($links[$id] ?? [] as $l) {
                $url = ce_text($l['url'] ?? '');
                if ($url === '') continue;
                $platform = strtolower(ce_text($l['platform'] ?? 'other'));
                $allowed = ['http','https','mailto','xmpp','im'];
                if (!preg_match('~^(https?://|mailto:|xmpp:|im:)~i', $url)) {
                    // Preserve non-URL service identifiers as an extension property, not as a clickable URL.
                    echo ce_prop('X-SOCIALPROFILE', $url, ['TYPE'=>preg_match('/^[a-z0-9-]+$/i', $platform) ? $platform : 'other']);
                } else {
                    echo ce_prop('X-SOCIALPROFILE', $url, ['TYPE'=>preg_match('/^[a-z0-9-]+$/i', $platform) ? $platform : 'other']);
                }
            }
            echo ce_prop('NOTE', ce_text($c['notes'] ?? ''));
            if (!empty($c['is_favorite'])) echo ce_prop('CATEGORIES', 'Favorite');
            echo "END:VCARD\r\n";
        }
        exit;
    }

    // No format selected: show a small download chooser.
    $query = [];
    if ($favoriteOnly) $query['favorites'] = '1';
    if ($groupId > 0) $query['group_id'] = (string)$groupId;
    $base = http_build_query($query);
    $vcfUrl = 'contacts_export.php?' . ($base !== '' ? $base . '&' : '') . 'format=vcf';
    $csvUrl = 'contacts_export.php?' . ($base !== '' ? $base . '&' : '') . 'format=csv';
    $count = count($contacts);
    ?>
    <!doctype html>
    <html lang="fa" dir="rtl">
    <head>
      <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
      <title>خروجی مخاطبین</title>
      <style>
        body{font-family:Tahoma,Arial,sans-serif;background:#f4f6f9;color:#263238;margin:0;padding:24px}
        .wrap{max-width:680px;margin:5vh auto;background:#fff;border-radius:16px;padding:28px;box-shadow:0 8px 30px #172b4d12}
        h2{margin-top:0}.muted{color:#64748b;line-height:1.9}.actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:22px}
        a{display:inline-block;text-decoration:none;padding:13px 20px;border-radius:10px;color:#fff;font-weight:bold}
        .vcf{background:#198754}.csv{background:#0d6efd}.back{background:#64748b}
      </style>
      <link rel="stylesheet" href="assets/css/afaq-global-theme.css?v=<?= @filemtime(__DIR__ . '/assets/css/afaq-global-theme.css') ?: time() ?>">
    </head>
    <body class="afaq-global-theme">
      <canvas id="network-bg" aria-hidden="true"></canvas>
      <main class="wrap">
      <h2>خروجی گرفتن از مخاطبین</h2>
      <p class="muted">تعداد <strong><?= number_format($count) ?></strong> مخاطب فعال آماده خروجی است. اطلاعات چند شماره، ایمیل، آدرس و پیوندهای ثبت‌شده نیز در خروجی قرار می‌گیرند.</p>
      <div class="actions">
        <a class="vcf" href="<?= htmlspecialchars($vcfUrl, ENT_QUOTES, 'UTF-8') ?>">دانلود vCard 4.0 (برای گوشی)</a>
        <a class="csv" href="<?= htmlspecialchars($csvUrl, ENT_QUOTES, 'UTF-8') ?>">دانلود CSV (برای Excel)</a>
        <a class="back" href="contacts.php">بازگشت به مخاطبین</a>
      </div>
    </main><script src="auth-network.js?v=3" defer></script></body></html>
    <?php
} catch (Throwable $e) {
    error_log('Contacts export error: ' . $e->getMessage());
    http_response_code(500);
    exit('در تهیه خروجی مخاطبین خطایی رخ داد. گزارش خطا در لاگ سرور ثبت شد.');
}
