<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('contacts');

$current_page = 'contacts';
$page_title = 'پرونده مخاطب';
$uid = (int) currentUserId();

function cv_h($v): string { return e((string)($v ?? '')); }
function cv_safe_http_url($value): string {
    $url = trim((string) ($value ?? ''));
    if ($url === '' || preg_match('/[\\x00-\\x20\\x7f]/', $url)) return '';
    if (filter_var($url, FILTER_VALIDATE_URL) === false) return '';

    $parts = parse_url($url);
    if (
        !is_array($parts) ||
        empty($parts['host']) ||
        empty($parts['scheme']) ||
        isset($parts['user']) ||
        isset($parts['pass'])
    ) {
        return '';
    }

    return in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true) ? $url : '';
}
function cv_first(array $row, array $keys): string {
    foreach ($keys as $key) if (isset($row[$key]) && trim((string)$row[$key]) !== '') return trim((string)$row[$key]);
    return '';
}
function cv_table_rows(PDO $pdo, string $table, int $uid, int $contactId): array {
    $allowed = ['contact_phones','contact_emails','contact_addresses','contact_links','contact_custom_fields'];
    if (!in_array($table, $allowed, true)) return [];
    $st = $pdo->prepare("SELECT * FROM `$table` WHERE user_id=? AND contact_id=? ORDER BY id ASC");
    $st->execute([$uid, $contactId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

$id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(404); exit('مخاطب معتبر نیست.'); }
$st = $pdo->prepare('SELECT * FROM contacts WHERE id=? AND user_id=? AND deleted_at IS NULL LIMIT 1');
$st->execute([$id, $uid]);
$contact = $st->fetch(PDO::FETCH_ASSOC);
if (!$contact) { http_response_code(404); exit('مخاطب پیدا نشد یا دسترسی ندارید.'); }

$phones = cv_table_rows($pdo, 'contact_phones', $uid, (int)$id);
$emails = cv_table_rows($pdo, 'contact_emails', $uid, (int)$id);
$addresses = cv_table_rows($pdo, 'contact_addresses', $uid, (int)$id);
$links = cv_table_rows($pdo, 'contact_links', $uid, (int)$id);
$custom = cv_table_rows($pdo, 'contact_custom_fields', $uid, (int)$id);
if (!$phones && !empty($contact['phone'])) $phones[] = ['phone'=>$contact['phone'],'label'=>'mobile','is_primary'=>1];
if (!$emails && !empty($contact['email'])) $emails[] = ['email'=>$contact['email'],'label'=>'other','is_primary'=>1];

$groups = [];
try {
    $g = $pdo->prepare('SELECT cg.* FROM contact_groups cg INNER JOIN contact_group_members cgm ON cgm.group_id=cg.id WHERE cgm.user_id=? AND cgm.contact_id=? ORDER BY cg.id');
    $g->execute([$uid, (int)$id]); $groups = $g->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { error_log('Contact groups view: '.$e->getMessage()); }

require_once __DIR__ . '/includes/header.php';
?>
<div class="container-fluid py-3">
 <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><a href="contacts.php" class="text-decoration-none small"><i class="bi bi-arrow-right me-1"></i>بازگشت به مخاطبین</a><h4 class="mt-2 mb-0">پرونده مخاطب</h4></div>
  <a class="btn btn-primary" href="contacts.php?edit=<?=(int)$id?>"><i class="bi bi-pencil me-1"></i>ویرایش مخاطب</a>
 </div>
 <div class="card shadow-sm mb-3"><div class="card-body">
  <div class="d-flex align-items-center gap-3"><div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center fw-bold" style="width:64px;height:64px;font-size:26px"><?=cv_h(function_exists('mb_substr')?mb_substr((string)$contact['name'],0,1,'UTF-8'):substr((string)$contact['name'],0,1))?></div><div><h4 class="mb-1"><?=cv_h($contact['name'])?> <?php if((int)($contact['is_favorite']??0)===1): ?><i class="bi bi-star-fill text-warning"></i><?php endif; ?></h4><div class="text-muted"><?=cv_h(trim(($contact['company']??'').' '.($contact['job_title']??'')))?></div></div></div>
  <hr><div class="row g-3 small">
   <?php foreach ([['نام','first_name'],['نام خانوادگی','last_name'],['نام مستعار','nickname'],['شرکت','company'],['سمت','job_title'],['واحد','department'],['تاریخ تولد','birthday'],['سالگرد','anniversary'],['وب‌سایت','website']] as [$label,$key]): if(!empty($contact[$key])): ?><div class="col-6 col-md-4"><div class="text-muted"><?=cv_h($label)?></div><?php if($key==='website'): $websiteUrl=cv_safe_http_url($contact[$key]); ?><?php if($websiteUrl!==''): ?><a href="<?=cv_h($websiteUrl)?>" target="_blank" rel="noopener"><?=cv_h($contact[$key])?></a><?php else: ?><div class="fw-semibold"><?=cv_h($contact[$key])?></div><?php endif; ?><?php else: ?><div class="fw-semibold"><?=cv_h($contact[$key])?></div><?php endif; ?></div><?php endif; endforeach; ?>
  </div>
 </div></div>
 <div class="row g-3">
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-telephone me-2"></i>شماره‌های تماس</div><div class="card-body">
   <?php if(!$phones): ?><span class="text-muted">شماره‌ای ثبت نشده است.</span><?php else: foreach($phones as $p): $num=cv_first($p,['phone','number','value']); $digits=preg_replace('/[^0-9+]/','',$num)??''; ?><div class="d-flex justify-content-between align-items-center gap-2 border-bottom py-2"><div><div dir="ltr" class="fw-semibold"><?=cv_h($num)?></div><small class="text-muted"><?=cv_h(cv_first($p,['label','type']) ?: 'شماره')?><?=!empty($p['is_primary'])?' · اصلی':''?></small></div><div class="d-flex gap-1"><a class="btn btn-sm btn-outline-success" href="tel:<?=cv_h($digits)?>"><i class="bi bi-telephone"></i></a><a class="btn btn-sm btn-outline-primary" href="sms:<?=cv_h($digits)?>"><i class="bi bi-chat"></i></a><?php if($digits!==''): ?><a class="btn btn-sm btn-outline-success" target="_blank" rel="noopener" href="https://wa.me/<?=cv_h(ltrim($digits,'+'))?>"><i class="bi bi-whatsapp"></i></a><?php endif; ?></div></div><?php endforeach; endif; ?>
  </div></div></div>
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-envelope me-2"></i>ایمیل‌ها</div><div class="card-body">
   <?php if(!$emails): ?><span class="text-muted">ایمیلی ثبت نشده است.</span><?php else: foreach($emails as $em): $addr=cv_first($em,['email','address','value']); ?><div class="py-2 border-bottom"><a href="mailto:<?=cv_h($addr)?>"><?=cv_h($addr)?></a><small class="text-muted ms-2"><?=cv_h(cv_first($em,['label','type']))?></small></div><?php endforeach; endif; ?>
  </div></div></div>
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-geo-alt me-2"></i>نشانی‌ها</div><div class="card-body">
   <?php if(!$addresses): ?><span class="text-muted">نشانی‌ای ثبت نشده است.</span><?php else: foreach($addresses as $a): $addr=cv_first($a,['formatted_address','address','street','street_address','value']); $extra=implode('،',array_filter([cv_first($a,['city']),cv_first($a,['region','state']),cv_first($a,['postal_code']),cv_first($a,['country'])])); ?><div class="py-2 border-bottom"><div class="fw-semibold"><?=cv_h(cv_first($a,['label','type']) ?: 'نشانی')?></div><div><?=cv_h($addr)?></div><small class="text-muted"><?=cv_h($extra)?></small></div><?php endforeach; endif; ?>
  </div></div></div>
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-link-45deg me-2"></i>پیوندها و شبکه‌های اجتماعی</div><div class="card-body">
   <?php if(!$links): ?><span class="text-muted">پیوندی ثبت نشده است.</span><?php else: foreach($links as $l): $url=cv_first($l,['url','link_url','profile_url']); $label=cv_first($l,['label','link_type','type','platform']) ?: 'پیوند'; ?><div class="py-2 border-bottom"><span class="text-muted small"><?=cv_h($label)?></span><div><?php $safeUrl=cv_safe_http_url($url); if($safeUrl!==''): ?><a href="<?=cv_h($safeUrl)?>" target="_blank" rel="noopener"><?=cv_h($url)?></a><?php elseif($url!==''): ?><?=cv_h($url)?><?php else: ?><?=cv_h(cv_first($l,['username','value']))?><?php endif; ?></div></div><?php endforeach; endif; ?>
  </div></div></div>
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-people me-2"></i>گروه‌ها</div><div class="card-body"><?php if(!$groups): ?><span class="text-muted">عضو گروهی نیست.</span><?php else: ?><div class="d-flex flex-wrap gap-2"><?php foreach($groups as $gr): ?><span class="badge bg-light text-dark border"><?=cv_h(cv_first($gr,['name','title','group_name']))?></span><?php endforeach; ?></div><?php endif; ?></div></div></div>
  <div class="col-12 col-lg-6"><div class="card h-100"><div class="card-header fw-bold"><i class="bi bi-card-text me-2"></i>فیلدهای سفارشی</div><div class="card-body"><?php if(!$custom): ?><span class="text-muted">فیلد سفارشی ثبت نشده است.</span><?php else: foreach($custom as $f): ?><div class="py-1"><span class="text-muted"><?=cv_h(cv_first($f,['field_name','name','label','field_key']))?>:</span> <?=cv_h(cv_first($f,['field_value','value','content']))?></div><?php endforeach; endif; ?></div></div></div>
 </div>
 <?php if(!empty($contact['notes'])): ?><div class="card mt-3"><div class="card-header fw-bold"><i class="bi bi-sticky me-2"></i>یادداشت‌ها</div><div class="card-body" style="white-space:pre-wrap"><?=cv_h($contact['notes'])?></div></div><?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
