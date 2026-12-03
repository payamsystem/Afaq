<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('contacts');

$current_page = 'contacts';
$page_title = 'گروه‌های مخاطبین';
$uid = (int) currentUserId();
$errors = [];
$notice = '';

function cg_text($value, int $max): string {
    $value = trim(str_replace("\0", '', (string)$value));
    if (function_exists('mb_substr')) return mb_substr($value, 0, $max, 'UTF-8');
    $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    return $chars === false ? substr($value, 0, $max) : implode('', array_slice($chars, 0, $max));
}
function cg_color(string $color): string {
    return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#0d6efd';
}

$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
$selectedGroupId = filter_var($_GET['group'] ?? 0, FILTER_VALIDATE_INT) ?: 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!function_exists('verifyCsrf') || !verifyCsrf()) {
        $errors[] = 'درخواست نامعتبر است. صفحه را تازه‌سازی کنید.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        try {
            if ($action === 'save_group') {
                $name = cg_text($_POST['name'] ?? '', 100);
                $description = cg_text($_POST['description'] ?? '', 500);
                $color = cg_color((string)($_POST['color'] ?? '#0d6efd'));
                if ($name === '') throw new RuntimeException('نام گروه الزامی است.');
                if ($id > 0) {
                    $check = $pdo->prepare('SELECT id FROM contact_groups WHERE id=? AND user_id=? LIMIT 1');
                    $check->execute([$id, $uid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('گروه موردنظر پیدا نشد.');
                    $stmt = $pdo->prepare('UPDATE contact_groups SET name=?, description=?, color=? WHERE id=? AND user_id=?');
                    $stmt->execute([$name, $description ?: null, $color, $id, $uid]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO contact_groups (user_id,name,description,color) VALUES (?,?,?,?)');
                    $stmt->execute([$uid, $name, $description ?: null, $color]);
                    $id = (int)$pdo->lastInsertId();
                }
                header('Location: contact_groups.php?group=' . $id . '&saved=1'); exit;
            }
            if ($action === 'save_members') {
                if ($id <= 0) throw new RuntimeException('گروه معتبر نیست.');
                $check = $pdo->prepare('SELECT id FROM contact_groups WHERE id=? AND user_id=? LIMIT 1');
                $check->execute([$id, $uid]);
                if (!$check->fetchColumn()) throw new RuntimeException('گروه موردنظر پیدا نشد.');
                $raw = $_POST['contacts'] ?? [];
                if (!is_array($raw)) $raw = [];
                $contactIds = array_values(array_unique(array_filter(array_map(static function($v) {
                    return filter_var($v, FILTER_VALIDATE_INT) ?: 0;
                }, $raw), static fn($v) => $v > 0)));
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM contact_group_members WHERE user_id=? AND group_id=?')->execute([$uid, $id]);
                if ($contactIds) {
                    $marks = implode(',', array_fill(0, count($contactIds), '?'));
                    $validStmt = $pdo->prepare("SELECT id FROM contacts WHERE user_id=? AND deleted_at IS NULL AND id IN ($marks)");
                    $validStmt->execute(array_merge([$uid], $contactIds));
                    $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
                    $insert = $pdo->prepare('INSERT INTO contact_group_members (user_id,group_id,contact_id) VALUES (?,?,?)');
                    foreach ($validIds as $contactId) $insert->execute([$uid, $id, $contactId]);
                }
                $pdo->commit();
                header('Location: contact_groups.php?group=' . $id . '&members_saved=1'); exit;
            }
            if ($action === 'delete_group' && $id > 0) {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM contact_group_members WHERE user_id=? AND group_id=?')->execute([$uid, $id]);
                $stmt = $pdo->prepare('DELETE FROM contact_groups WHERE id=? AND user_id=?');
                $stmt->execute([$id, $uid]);
                if ($stmt->rowCount() < 1) throw new RuntimeException('گروه پیدا نشد یا قبلاً حذف شده است.');
                $pdo->commit();
                header('Location: contact_groups.php?deleted=1'); exit;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') $errors[] = 'گروهی با این نام از قبل وجود دارد.';
            else { error_log('Contact groups: ' . $e->getMessage()); $errors[] = 'ذخیره‌سازی انجام نشد. گزارش خطا ثبت شد.'; }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'عملیات انجام نشد.';
            if (!($e instanceof RuntimeException)) error_log('Contact groups: ' . $e->getMessage());
        }
    }
}

if (isset($_GET['saved'])) $notice = 'گروه با موفقیت ذخیره شد.';
if (isset($_GET['members_saved'])) $notice = 'اعضای گروه به‌روزرسانی شدند.';
if (isset($_GET['deleted'])) $notice = 'گروه حذف شد.';

$groupsStmt = $pdo->prepare('SELECT g.*, COUNT(m.contact_id) AS member_count FROM contact_groups g LEFT JOIN contact_group_members m ON m.group_id=g.id AND m.user_id=g.user_id WHERE g.user_id=? GROUP BY g.id ORDER BY g.name');
$groupsStmt->execute([$uid]);
$groups = $groupsStmt->fetchAll(PDO::FETCH_ASSOC);
$editGroup = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM contact_groups WHERE id=? AND user_id=? LIMIT 1');
    $stmt->execute([$editId, $uid]);
    $editGroup = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
$selectedGroup = null;
$assignedIds = [];
$contacts = [];
if ($selectedGroupId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM contact_groups WHERE id=? AND user_id=? LIMIT 1');
    $stmt->execute([$selectedGroupId, $uid]);
    $selectedGroup = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($selectedGroup) {
        $stmt = $pdo->prepare('SELECT contact_id FROM contact_group_members WHERE user_id=? AND group_id=?');
        $stmt->execute([$uid, $selectedGroupId]);
        $assignedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt = $pdo->prepare('SELECT id,name,company,phone FROM contacts WHERE user_id=? AND deleted_at IS NULL ORDER BY name,id');
        $stmt->execute([$uid]);
        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
require_once __DIR__ . '/includes/header.php';
?>
<div class="container-fluid py-3">
 <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
  <div><h4 class="mb-1"><i class="bi bi-people me-2"></i>گروه‌های مخاطبین</h4><div class="text-muted small">دسته‌بندی مخاطبین شخصی؛ مستقل از گروه‌های دسترسی سیستم</div></div>
  <div class="d-flex gap-2"><a href="contacts.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-right me-1"></i>مخاطبین</a><a href="contact_groups.php?new=1" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>گروه جدید</a></div>
 </div>
 <?php if ($notice): ?><div class="alert alert-success"><?=e($notice)?></div><?php endif; ?>
 <?php foreach ($errors as $error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endforeach; ?>
 <?php if ($editGroup || isset($_GET['new'])): $g = $editGroup ?: []; ?>
 <div class="card mb-4"><div class="card-header fw-bold"><?= $editGroup ? 'ویرایش گروه' : 'ایجاد گروه' ?></div><div class="card-body">
  <form method="post"><input type="hidden" name="action" value="save_group"><input type="hidden" name="id" value="<?=(int)($g['id'] ?? 0)?>"><?=csrfField()?>
   <div class="row g-3"><div class="col-md-4"><label class="form-label">نام گروه *</label><input class="form-control" name="name" maxlength="100" required value="<?=e($g['name'] ?? '')?>" placeholder="مثلاً خانواده، دوستان، همکاران"></div>
   <div class="col-md-5"><label class="form-label">توضیحات</label><input class="form-control" name="description" maxlength="500" value="<?=e($g['description'] ?? '')?>"></div>
   <div class="col-md-3"><label class="form-label">رنگ گروه</label><input class="form-control form-control-color w-100" type="color" name="color" value="<?=e($g['color'] ?? '#0d6efd')?>"></div></div>
   <div class="mt-3 d-flex gap-2"><button class="btn btn-primary">ذخیره گروه</button><a href="contact_groups.php" class="btn btn-light">انصراف</a></div>
  </form>
 </div></div>
 <?php endif; ?>
 <div class="row g-3">
  <div class="col-lg-5"><div class="card h-100"><div class="card-header fw-bold">فهرست گروه‌ها</div><div class="list-group list-group-flush">
   <?php if (!$groups): ?><div class="p-4 text-center text-muted">هنوز گروهی نساخته‌ای.</div><?php endif; ?>
   <?php foreach ($groups as $g): ?><div class="list-group-item d-flex align-items-center gap-2 <?=($selectedGroupId===(int)$g['id'])?'bg-body-tertiary':''?>">
    <span class="rounded-circle" style="width:13px;height:13px;background:<?=e(cg_color((string)$g['color']))?>;flex-shrink:0"></span>
    <div class="flex-grow-1"><a class="fw-semibold text-decoration-none" href="?group=<?=(int)$g['id']?>"><?=e($g['name'])?></a><div class="small text-muted"><?=number_format((int)$g['member_count'])?> مخاطب<?=!empty($g['description'])?' · '.e($g['description']):''?></div></div>
    <a class="btn btn-sm btn-outline-secondary" href="?edit=<?=(int)$g['id']?>" title="ویرایش"><i class="bi bi-pencil"></i></a>
    <form method="post" onsubmit="return confirm('گروه حذف شود؟ مخاطبین حذف نمی‌شوند.')"><?=csrfField()?><input type="hidden" name="action" value="delete_group"><input type="hidden" name="id" value="<?=(int)$g['id']?>"><button class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash"></i></button></form>
   </div><?php endforeach; ?>
  </div></div></div>
  <div class="col-lg-7">
   <?php if ($selectedGroup): ?><div class="card"><div class="card-header d-flex justify-content-between align-items-center"><div class="fw-bold"><span class="d-inline-block rounded-circle me-2" style="width:12px;height:12px;background:<?=e(cg_color((string)$selectedGroup['color']))?>"></span><?=e($selectedGroup['name'])?></div><span class="badge bg-secondary"><?=count($assignedIds)?> عضو</span></div>
    <div class="card-body"><p class="text-muted small">اعضای این گروه را انتخاب کن. با ذخیره، فهرست اعضا دقیقاً مطابق انتخاب فعلی می‌شود.</p>
     <form method="post"><input type="hidden" name="action" value="save_members"><input type="hidden" name="id" value="<?=$selectedGroupId?>"><?=csrfField()?>
      <?php if (!$contacts): ?><div class="alert alert-info">هنوز مخاطب فعالی برای افزودن وجود ندارد.</div><?php else: ?>
       <div class="d-flex gap-2 mb-2"><button type="button" class="btn btn-sm btn-outline-primary" id="cgSelectAll">انتخاب همه</button><button type="button" class="btn btn-sm btn-outline-secondary" id="cgClearAll">پاک‌کردن انتخاب</button><input class="form-control form-control-sm" id="cgSearch" placeholder="جستجوی مخاطب..." style="max-width:220px"></div>
       <div class="border rounded p-2" style="max-height:420px;overflow:auto" id="cgContactList">
        <?php foreach ($contacts as $c): ?><label class="d-flex align-items-center gap-2 py-2 border-bottom cg-contact-row"><input class="form-check-input mt-0 cg-check" type="checkbox" name="contacts[]" value="<?=(int)$c['id']?>" <?=in_array((int)$c['id'],$assignedIds,true)?'checked':''?>><span class="flex-grow-1"><span class="d-block fw-semibold"><?=e($c['name'])?></span><span class="small text-muted"><?=e(trim(($c['company'] ?? '').' '.($c['phone'] ?? '')))?></span></span></label><?php endforeach; ?>
       </div>
      <?php endif; ?>
      <button class="btn btn-primary mt-3" <?=!$contacts?'disabled':''?>><i class="bi bi-check2 me-1"></i>ذخیره اعضای گروه</button>
     </form>
    </div></div>
   <?php else: ?><div class="card h-100"><div class="card-body text-center py-5"><i class="bi bi-people fs-1 text-muted"></i><h5 class="mt-3">یک گروه را انتخاب کن</h5><p class="text-muted mb-0">از فهرست سمت راست/چپ، گروهی را باز کن تا اعضایش را مدیریت کنی.</p></div></div><?php endif; ?>
  </div>
 </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
 const all = document.getElementById('cgSelectAll');
 const clear = document.getElementById('cgClearAll');
 const search = document.getElementById('cgSearch');
 const checks = () => Array.from(document.querySelectorAll('.cg-check'));
 if (all) all.addEventListener('click', () => checks().forEach(x => { if (x.closest('.cg-contact-row').style.display !== 'none') x.checked = true; }));
 if (clear) clear.addEventListener('click', () => checks().forEach(x => x.checked = false));
 if (search) search.addEventListener('input', () => {
   const q = search.value.trim().toLocaleLowerCase();
   document.querySelectorAll('.cg-contact-row').forEach(row => { row.style.display = row.innerText.toLocaleLowerCase().includes(q) ? '' : 'none'; });
 });
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
