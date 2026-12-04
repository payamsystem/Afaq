<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('contacts');

$current_page = 'contacts';
$page_title = 'مخاطبین';
$uid = (int) currentUserId();
$errors = [];
$notice = '';

function ct_text($v, int $max = 500): string {
    $s = trim((string)$v);
    $s = str_replace("\0", '', $s);
    if (function_exists('mb_substr')) return mb_substr($s, 0, $max, 'UTF-8');
    $a = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return $a === false ? substr($s, 0, $max) : implode('', array_slice($a, 0, $max));
}
function ct_phone_norm(string $s): string {
    $s = strtr(trim($s), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    return preg_replace('/[^0-9+]/u', '', $s) ?? '';
}
function ct_lines(string $s): array {
    $out = [];
    foreach (preg_split('/[\r\n,;]+/u', $s) ?: [] as $v) { $v = trim($v); if ($v !== '') $out[] = $v; }
    return array_values(array_unique($out));
}
function ct_valid_url(string $url): bool {
    $url = trim($url);
    if ($url === '' || preg_match('/[\\x00-\\x20\\x7f]/', $url)) return false;
    if (filter_var($url, FILTER_VALIDATE_URL) === false) return false;

    $parts = parse_url($url);
    return is_array($parts)
        && !empty($parts['host'])
        && isset($parts['scheme'])
        && !isset($parts['user'])
        && !isset($parts['pass'])
        && in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!function_exists('verifyCsrf') || !verifyCsrf()) {
        $errors[] = 'درخواست نامعتبر است. صفحه را تازه‌سازی کنید.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        try {
            if ($action === 'save') {
                $name = ct_text($_POST['name'] ?? '', 200);
                if ($name === '') throw new RuntimeException('نام مخاطب الزامی است.');
                $first = ct_text($_POST['first_name'] ?? '', 100);
                $last = ct_text($_POST['last_name'] ?? '', 100);
                $phoneList = ct_lines((string)($_POST['phones'] ?? ''));
                $emailList = ct_lines((string)($_POST['emails'] ?? ''));
                $phone = $phoneList[0] ?? '';
                $email = $emailList[0] ?? '';
                foreach ($emailList as $em) if (!filter_var($em, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('یکی از ایمیل‌ها معتبر نیست: ' . $em);
                $website = trim((string)($_POST['website'] ?? ''));
                if ($website !== '' && !ct_valid_url($website)) throw new RuntimeException('وب‌سایت باید با http:// یا https:// شروع شود.');
                $fields = [
                    $uid, $name, $first ?: null, $last ?: null,
                    ct_text($_POST['nickname'] ?? '', 100) ?: null,
                    ct_text($_POST['company'] ?? '', 150) ?: null,
                    ct_text($_POST['job_title'] ?? '', 150) ?: null,
                    ct_text($_POST['department'] ?? '', 150) ?: null,
                    ct_text($_POST['birthday'] ?? '', 10) ?: null,
                    $website ?: null,
                    ct_text($_POST['notes'] ?? '', 5000) ?: null,
                    $phone ?: null, $email ?: null
                ];
                $pdo->beginTransaction();
                if ($id > 0) {
                    $check = $pdo->prepare('SELECT id FROM contacts WHERE id=? AND user_id=? AND deleted_at IS NULL LIMIT 1');
                    $check->execute([$id,$uid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('مخاطب پیدا نشد یا دسترسی ندارید.');
                    $sql = "UPDATE contacts SET name=?, first_name=?, last_name=?, nickname=?, company=?, job_title=?, department=?, birthday=?, website=?, notes=?, phone=?, email=? WHERE id=? AND user_id=?";
                    $p = array_slice($fields,1); $p[]=$id; $p[]=$uid;
                    $pdo->prepare($sql)->execute($p);
                    $contactId = $id;
                    $pdo->prepare('DELETE FROM contact_phones WHERE contact_id=? AND user_id=?')->execute([$id,$uid]);
                    $pdo->prepare('DELETE FROM contact_emails WHERE contact_id=? AND user_id=?')->execute([$id,$uid]);
                } else {
                    $sql = "INSERT INTO contacts (user_id,name,first_name,last_name,nickname,company,job_title,department,birthday,website,notes,phone,email) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)";
                    $pdo->prepare($sql)->execute($fields);
                    $contactId = (int)$pdo->lastInsertId();
                }
                $insP = $pdo->prepare('INSERT INTO contact_phones (user_id,contact_id,label,phone,normalized_phone,is_primary,sort_order) VALUES (?,?,?,?,?,?,?)');
                foreach ($phoneList as $i=>$v) $insP->execute([$uid,$contactId,$i===0?'mobile':'other',$v,ct_phone_norm($v),$i===0?1:0,$i]);
                $insE = $pdo->prepare('INSERT INTO contact_emails (user_id,contact_id,label,email,normalized_email,is_primary,sort_order) VALUES (?,?,?,?,?,?,?)');
                foreach ($emailList as $i=>$v) $insE->execute([$uid,$contactId,$i===0?'other':'other',$v,strtolower($v),$i===0?1:0,$i]);
                $pdo->commit();
                header('Location: contacts.php?saved=1'); exit;
            }
            if ($action === 'favorite' && $id > 0) {
                $pdo->prepare('UPDATE contacts SET is_favorite=1-is_favorite WHERE id=? AND user_id=? AND deleted_at IS NULL')->execute([$id,$uid]);
                header('Location: contacts.php'); exit;
            }
            if ($action === 'trash' && $id > 0) {
                $pdo->prepare('UPDATE contacts SET deleted_at=NOW() WHERE id=? AND user_id=? AND deleted_at IS NULL')->execute([$id,$uid]);
                header('Location: contacts.php?filter=trash'); exit;
            }
            if ($action === 'restore' && $id > 0) {
                $pdo->prepare('UPDATE contacts SET deleted_at=NULL WHERE id=? AND user_id=? AND deleted_at IS NOT NULL')->execute([$id,$uid]);
                header('Location: contacts.php?filter=trash'); exit;
            }
            if ($action === 'delete' && $id > 0) {
                $pdo->beginTransaction();
                foreach (['contact_phones','contact_emails','contact_addresses','contact_links','contact_custom_fields','contact_group_members'] as $table) {
                    $pdo->prepare("DELETE FROM `$table` WHERE contact_id=? AND user_id=?")->execute([$id,$uid]);
                }
                $pdo->prepare('DELETE FROM contacts WHERE id=? AND user_id=? AND deleted_at IS NOT NULL')->execute([$id,$uid]);
                $pdo->commit();
                header('Location: contacts.php?filter=trash'); exit;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'عملیات انجام نشد. اطلاعات خطا در گزارش سرور ثبت شد.';
            if (!($e instanceof RuntimeException)) error_log('Contacts manager: '.$e->getMessage());
        }
    }
}
if (isset($_GET['saved'])) $notice = 'مخاطب با موفقیت ذخیره شد.';

$filter = (string)($_GET['filter'] ?? 'active');
if (!in_array($filter,['active','favorites','trash','all'],true)) $filter='active';
$q = ct_text($_GET['q'] ?? '', 150);
$where = ['c.user_id=?']; $params=[$uid];
if ($filter==='trash') $where[]='c.deleted_at IS NOT NULL';
elseif ($filter==='active') $where[]='c.deleted_at IS NULL';
elseif ($filter==='favorites') { $where[]='c.deleted_at IS NULL'; $where[]='c.is_favorite=1'; }
else $where[]='c.deleted_at IS NULL';
if ($q!=='') {
    $where[] = "(c.name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR c.company LIKE ? OR c.phone LIKE ? OR c.email LIKE ? OR c.notes LIKE ? OR EXISTS (SELECT 1 FROM contact_phones p WHERE p.contact_id=c.id AND p.user_id=c.user_id AND p.phone LIKE ?) OR EXISTS (SELECT 1 FROM contact_emails m WHERE m.contact_id=c.id AND m.user_id=c.user_id AND m.email LIKE ?))";
    $like='%'.$q.'%'; for($i=0;$i<9;$i++) $params[]=$like;
}
$stmt=$pdo->prepare('SELECT c.* FROM contacts c WHERE '.implode(' AND ',$where).' ORDER BY c.is_favorite DESC, c.name ASC, c.id DESC');
$stmt->execute($params); $contacts=$stmt->fetchAll(PDO::FETCH_ASSOC);
$editContact=null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $s=$pdo->prepare('SELECT * FROM contacts WHERE id=? AND user_id=? AND deleted_at IS NULL LIMIT 1'); $s->execute([(int)$_GET['edit'],$uid]); $editContact=$s->fetch(PDO::FETCH_ASSOC) ?: null;
}
$editPhones=[]; $editEmails=[];
if ($editContact) {
    $s=$pdo->prepare('SELECT phone FROM contact_phones WHERE contact_id=? AND user_id=? ORDER BY is_primary DESC,sort_order,id'); $s->execute([$editContact['id'],$uid]); $editPhones=array_column($s->fetchAll(PDO::FETCH_ASSOC),'phone');
    $s=$pdo->prepare('SELECT email FROM contact_emails WHERE contact_id=? AND user_id=? ORDER BY is_primary DESC,sort_order,id'); $s->execute([$editContact['id'],$uid]); $editEmails=array_column($s->fetchAll(PDO::FETCH_ASSOC),'email');
    if (!$editPhones && !empty($editContact['phone'])) $editPhones=[$editContact['phone']];
    if (!$editEmails && !empty($editContact['email'])) $editEmails=[$editContact['email']];
}
$counts=[];
foreach (['active'=>"deleted_at IS NULL",'favorites'=>"deleted_at IS NULL AND is_favorite=1",'trash'=>"deleted_at IS NOT NULL"] as $k=>$cond) {
    $s=$pdo->prepare("SELECT COUNT(*) FROM contacts WHERE user_id=? AND $cond"); $s->execute([$uid]); $counts[$k]=(int)$s->fetchColumn();
}
require_once __DIR__ . '/includes/header.php';
?>
<div class="container-fluid py-3">
 <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
  <div><h4 class="mb-1"><i class="bi bi-person-lines-fill me-2"></i>مخاطبین</h4><div class="text-muted small">دفترچه مخاطبین یکپارچه و قابل انتقال</div></div>
  <div class="d-flex gap-2 flex-wrap"><a class="btn btn-outline-primary" href="contacts_import.php"><i class="bi bi-upload me-1"></i>ورود</a><a class="btn btn-outline-success" href="contacts_export.php"><i class="bi bi-download me-1"></i>خروجی</a><a class="btn btn-outline-secondary" href="contact_groups.php"><i class="bi bi-people me-1"></i>گروه‌ها</a><a class="btn btn-primary" href="contacts.php?add=1"><i class="bi bi-plus-lg me-1"></i>مخاطب جدید</a></div>
 </div>
 <?php if($notice): ?><div class="alert alert-success"><?=e($notice)?></div><?php endif; ?>
 <?php foreach($errors as $err): ?><div class="alert alert-danger"><?=e($err)?></div><?php endforeach; ?>
 <div class="row g-2 mb-3">
  <div class="col-4"><a class="card text-center text-decoration-none h-100 <?= $filter==='active'?'border-primary':'' ?>" href="?filter=active"><div class="card-body py-3"><div class="fs-4 fw-bold"><?=number_format($counts['active'])?></div><small class="text-muted">همه مخاطبین</small></div></a></div>
  <div class="col-4"><a class="card text-center text-decoration-none h-100 <?= $filter==='favorites'?'border-warning':'' ?>" href="?filter=favorites"><div class="card-body py-3"><div class="fs-4 fw-bold text-warning"><?=number_format($counts['favorites'])?></div><small class="text-muted">علاقه‌مندی‌ها</small></div></a></div>
  <div class="col-4"><a class="card text-center text-decoration-none h-100 <?= $filter==='trash'?'border-danger':'' ?>" href="?filter=trash"><div class="card-body py-3"><div class="fs-4 fw-bold text-danger"><?=number_format($counts['trash'])?></div><small class="text-muted">سطل زباله</small></div></a></div>
 </div>
 <form method="get" class="card card-body mb-3"><input type="hidden" name="filter" value="<?=e($filter)?>"><div class="input-group"><span class="input-group-text"><i class="bi bi-search"></i></span><input class="form-control" name="q" value="<?=e($q)?>" placeholder="جستجو نام، شماره، ایمیل، شرکت و یادداشت..."><button class="btn btn-outline-primary">جستجو</button><?php if($q!==''): ?><a class="btn btn-outline-secondary" href="?filter=<?=e($filter)?>">پاک کردن</a><?php endif; ?></div></form>
 <?php if($editContact || isset($_GET['add'])): $v=$editContact ?: []; ?>
 <div class="card shadow-sm mb-4"><div class="card-header d-flex justify-content-between"><strong><?= $editContact?'ویرایش مخاطب':'مخاطب جدید' ?></strong><a href="contacts.php" class="btn-close"></a></div><div class="card-body">
 <form method="post"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($v['id']??0) ?>"><?=csrfField()?>
 <div class="row g-3">
  <div class="col-md-4"><label class="form-label">نام نمایشی *</label><input required name="name" class="form-control" value="<?=e($v['name']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">نام</label><input name="first_name" class="form-control" value="<?=e($v['first_name']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">نام خانوادگی</label><input name="last_name" class="form-control" value="<?=e($v['last_name']??'')?>"></div>
  <div class="col-md-6"><label class="form-label">شماره‌ها</label><textarea name="phones" class="form-control" rows="2" placeholder="هر شماره در یک خط"><?=e(implode("\n",$editPhones ?: (!empty($v['phone'])?[$v['phone']]:[])))?></textarea></div>
  <div class="col-md-6"><label class="form-label">ایمیل‌ها</label><textarea name="emails" class="form-control" rows="2" placeholder="هر ایمیل در یک خط"><?=e(implode("\n",$editEmails ?: (!empty($v['email'])?[$v['email']]:[])))?></textarea></div>
  <div class="col-md-4"><label class="form-label">نام مستعار</label><input name="nickname" class="form-control" value="<?=e($v['nickname']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">شرکت / سازمان</label><input name="company" class="form-control" value="<?=e($v['company']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">سمت شغلی</label><input name="job_title" class="form-control" value="<?=e($v['job_title']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">واحد</label><input name="department" class="form-control" value="<?=e($v['department']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">تاریخ تولد (میلادی YYYY-MM-DD)</label><input type="date" name="birthday" class="form-control" value="<?=e($v['birthday']??'')?>"></div>
  <div class="col-md-4"><label class="form-label">وب‌سایت</label><input type="url" name="website" class="form-control" value="<?=e($v['website']??'')?>" placeholder="https://"></div>
  <div class="col-12"><label class="form-label">یادداشت</label><textarea name="notes" class="form-control" rows="3"><?=e($v['notes']??'')?></textarea></div>
 </div><div class="d-flex gap-2 mt-3"><button class="btn btn-primary">ذخیره مخاطب</button><a href="contacts.php" class="btn btn-light">انصراف</a></div>
 </form></div></div>
 <?php endif; ?>
 <?php if(!$contacts): ?><div class="card"><div class="card-body text-center py-5"><i class="bi bi-person-plus fs-1 text-muted"></i><h5 class="mt-2">مخاطبی پیدا نشد</h5><p class="text-muted mb-0">می‌توانی مخاطب جدید اضافه کنی یا فایل VCF گوشی را وارد کنی.</p></div></div><?php else: ?>
 <div class="row g-3"><?php foreach($contacts as $c):
  $s=$pdo->prepare('SELECT phone FROM contact_phones WHERE contact_id=? AND user_id=? ORDER BY is_primary DESC,sort_order,id'); $s->execute([$c['id'],$uid]); $phones=array_column($s->fetchAll(PDO::FETCH_ASSOC),'phone'); if(!$phones && $c['phone']) $phones=[$c['phone']];
  $s=$pdo->prepare('SELECT email FROM contact_emails WHERE contact_id=? AND user_id=? ORDER BY is_primary DESC,sort_order,id'); $s->execute([$c['id'],$uid]); $emails=array_column($s->fetchAll(PDO::FETCH_ASSOC),'email'); if(!$emails && $c['email']) $emails=[$c['email']];
  $primaryPhone=$phones[0]??''; $digits=ct_phone_norm($primaryPhone); $initial=function_exists('mb_substr')?mb_substr($c['name'],0,1,'UTF-8'):substr($c['name'],0,1);
 ?>
 <div class="col-12 col-md-6 col-xl-4"><div class="card h-100 shadow-sm"><div class="card-body">
  <div class="d-flex align-items-start gap-3"><div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center fw-bold" style="width:48px;height:48px;font-size:20px;flex-shrink:0"><?=e($initial)?></div><div class="flex-grow-1 min-w-0"><div class="fw-bold text-truncate"><a class="text-decoration-none" href="contact_view.php?id=<?=(int)$c['id']?>"><?=e($c['name'])?></a> <?php if((int)$c['is_favorite']===1): ?><i class="bi bi-star-fill text-warning"></i><?php endif; ?></div><div class="text-muted small"><?=e(trim(($c['company']??'').' '.($c['job_title']??'')))?></div></div><div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button><ul class="dropdown-menu dropdown-menu-end"><?php if($filter==='trash'): ?><li><form method="post"><?=csrfField()?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?=(int)$c['id']?>"><button class="dropdown-item"><i class="bi bi-arrow-counterclockwise me-2"></i>بازیابی</button></form></li><li><form method="post" onsubmit="return confirm('حذف دائمی قابل بازگشت نیست. ادامه می‌دهید؟')"><?=csrfField()?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=(int)$c['id']?>"><button class="dropdown-item text-danger"><i class="bi bi-x-circle me-2"></i>حذف دائمی</button></form></li><?php else: ?><li><a class="dropdown-item" href="contact_view.php?id=<?=(int)$c['id']?>"><i class="bi bi-person-vcard me-2"></i>مشاهده پرونده</a></li><li><a class="dropdown-item" href="?edit=<?=(int)$c['id']?>"><i class="bi bi-pencil me-2"></i>ویرایش</a></li><li><form method="post"><?=csrfField()?><input type="hidden" name="action" value="favorite"><input type="hidden" name="id" value="<?=(int)$c['id']?>"><button class="dropdown-item"><i class="bi bi-star me-2"></i><?=((int)$c['is_favorite']===1)?'حذف از علاقه‌مندی':'افزودن به علاقه‌مندی'?></button></form></li><li><hr class="dropdown-divider"></li><li><form method="post" onsubmit="return confirm('این مخاطب به سطل زباله منتقل شود؟')"><?=csrfField()?><input type="hidden" name="action" value="trash"><input type="hidden" name="id" value="<?=(int)$c['id']?>"><button class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i>انتقال به زباله</button></form></li><?php endif; ?></ul></div></div>
  <div class="mt-3 small"><?php foreach($phones as $ph): ?><div class="d-flex align-items-center justify-content-between gap-2 mb-1"><span dir="ltr"><i class="bi bi-telephone me-1 text-muted"></i><?=e($ph)?></span><span class="d-flex gap-1"><a class="btn btn-sm btn-outline-success py-0" href="tel:<?=e(preg_replace('/[^0-9+]/','',$ph))?>" title="تماس"><i class="bi bi-telephone"></i></a><a class="btn btn-sm btn-outline-primary py-0" href="sms:<?=e(preg_replace('/[^0-9+]/','',$ph))?>" title="پیامک"><i class="bi bi-chat"></i></a><?php if($digits!==''): ?><a class="btn btn-sm btn-outline-success py-0" target="_blank" rel="noopener" href="https://wa.me/<?=e(ltrim($digits,'+'))?>" title="واتساپ"><i class="bi bi-whatsapp"></i></a><?php endif; ?></span></div><?php endforeach; ?>
  <?php foreach($emails as $em): ?><div class="text-truncate"><i class="bi bi-envelope me-1 text-muted"></i><a href="mailto:<?=e($em)?>"><?=e($em)?></a></div><?php endforeach; ?>
  <?php if(!empty($c['website']) && ct_valid_url((string)$c['website'])): ?><div class="text-truncate"><i class="bi bi-globe me-1 text-muted"></i><a href="<?=e($c['website'])?>" target="_blank" rel="noopener">وب‌سایت</a></div><?php endif; ?>
  </div>
  <?php if(!empty($c['notes'])): ?><div class="text-muted small mt-2" style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden"><?=e($c['notes'])?></div><?php endif; ?>
 </div></div></div><?php endforeach; ?></div>
 <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
