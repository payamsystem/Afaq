<?php
/**
 * هسته‌ی مرکزی: کار + رویداد + یادآور
 *
 * مدل:
 *   type  = task  (چیزی که انجام می‌شود و تیک می‌خورد)
 *           event (بلوک زمانی: جلسه، قرار)
 *           note  (یادداشت؛ تاریخ/ساعت/تکرار/هشدار اختیاری)
 *   start_at / end_at / all_day = زمان (اختیاری برای task و note)
 *   item_alerts = هشدار (یادآور دیگر «نوع» نیست، هشداری است که به هر مورد وصل می‌شود)
 *   تکرار: task -> با تیک‌خوردن نمونه‌ی بعدی ساخته می‌شود؛
 *          event و note -> نمونه‌ها در تقویم به‌صورت مجازی گسترش داده می‌شوند.
 *
 * همه‌ی تاریخ‌ها در دیتابیس میلادی (Y-m-d H:i:s) ذخیره می‌شوند.
 * تبدیل شمسی فقط در parseJalali / toJalali انجام می‌شود.
 *
 * وابسته به: includes/jdf.php (gregorian_to_jalali, jalali_to_gregorian)
 */
class ItemService
{
    public const TYPES      = ['task', 'event', 'note'];
    public const PRIORITIES = ['low', 'medium', 'high'];
    public const REPEATS    = ['none', 'hourly', 'daily', 'weekly', 'monthly', 'yearly'];
    public const REPEAT_END = ['never', 'after_count', 'on_date'];

    public function __construct(private PDO $db)
    {
    }

    // =================================================================
    // تاریخ شمسی
    // =================================================================

    public static function jalaliDaysInMonth(int $jy, int $jm): int
    {
        if ($jm <= 6) {
            return 31;
        }
        if ($jm <= 11) {
            return 30;
        }
        $leap = ((((($jy - 474) % 2820) + 474 + 38) * 682) % 2816) < 682;
        return $leap ? 30 : 29;
    }

    private static function normalizeDigits(string $s): string
    {
        return strtr($s, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    /**
     * "1405/08/15" یا "1405/08/15 09:30"  ->  ['2026-11-06', '09:30'|null]
     * اگر نامعتبر بود null برمی‌گرداند.
     */
    public static function parseJalali(?string $input): ?array
    {
        $input = trim(self::normalizeDigits((string)$input));
        if ($input === '') {
            return null;
        }

        $parts = preg_split('/\s+/', $input);
        $d = explode('/', $parts[0]);
        if (count($d) !== 3) {
            return null;
        }

        [$jy, $jm, $jd] = array_map('intval', $d);
        if ($jy < 1300 || $jy > 1600 || $jm < 1 || $jm > 12 || $jd < 1
            || $jd > self::jalaliDaysInMonth($jy, $jm)) {
            return null;
        }

        [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
        $date = sprintf('%04d-%02d-%02d', $gy, $gm, $gd);

        $time = null;
        if (isset($parts[1]) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $parts[1], $m)) {
            $time = sprintf('%02d:%s', (int)$m[1], $m[2]);
        }

        return [$date, $time];
    }

    /** "2026-11-06" یا "2026-11-06 09:30:00" -> "1405/08/15" */
    public static function toJalali(?string $sql, bool $withTime = false): string
    {
        if (!$sql) {
            return '';
        }
        $ts = strtotime($sql);
        if ($ts === false) {
            return '';
        }
        [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        $out = sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
        if ($withTime) {
            $out .= ' ' . date('H:i', $ts);
        }
        return $out;
    }

    /** n واحد به تاریخ اضافه می‌کند. ماه و سال بر اساس تقویم شمسی. */
    public static function addInterval(string $dt, string $type, int $n): string
    {
        $ts = strtotime($dt);
        switch ($type) {
            case 'hourly':
                return date('Y-m-d H:i:s', strtotime("+{$n} hours", $ts));
            case 'daily':
                return date('Y-m-d H:i:s', strtotime("+{$n} days", $ts));
            case 'weekly':
                return date('Y-m-d H:i:s', strtotime("+{$n} weeks", $ts));
        }

        [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));

        if ($type === 'monthly') {
            $jm += $n;
            $jy += intdiv($jm - 1, 12);
            $jm  = (($jm - 1) % 12) + 1;
        } else { // yearly
            $jy += $n;
        }
        $jd = min($jd, self::jalaliDaysInMonth($jy, $jm));

        [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
        return sprintf('%04d-%02d-%02d %s', $gy, $gm, $gd, date('H:i:s', $ts));
    }

    // =================================================================
    // تبدیل ورودی فرم -> داده‌ی استاندارد
    // =================================================================

    /**
     * فیلدهای فرم (همه اختیاری جز title):
     *   type, title, description, priority, category_id,
     *   date       شمسی (می‌تواند ساعت هم داشته باشد: "1405/08/15 09:30")
     *   time       "HH:MM"
     *   end_date   شمسی
     *   end_time   "HH:MM"
     *   repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_end_date(شمسی)
     *   alerts[]   دقیقه‌ی قبل از شروع (مثلاً 0, 10, 60)
     */
    public static function fromForm(array $p): array
    {
        $out = [
            'type'        => $p['type'] ?? 'task',
            'title'       => $p['title'] ?? '',
            'description' => $p['description'] ?? '',
            'priority'    => $p['priority'] ?? 'medium',
            'category_id' => $p['category_id'] ?? null,
            'tags'        => $p['tags'] ?? null,
            'is_pinned'   => !empty($p['is_pinned']) ? 1 : 0,
            'start_at'    => null,
            'end_at'      => null,
            'all_day'     => 1,
            'alerts'      => (isset($p['alerts']) && is_array($p['alerts'])) ? $p['alerts'] : [],
        ];

        $start = self::parseJalali($p['date'] ?? '');
        if ($start) {
            [$date, $time1] = $start;
            $time = $time1 ?? self::cleanTime($p['time'] ?? '');

            if ($time) {
                $out['start_at'] = "$date $time:00";
                $out['all_day']  = 0;
            } else {
                $out['start_at'] = "$date 00:00:00";
            }

            $endDate = self::parseJalali($p['end_date'] ?? '');
            $endDate = $endDate ? $endDate[0] : null;
            $endTime = self::cleanTime($p['end_time'] ?? '');

            if ($endTime) {
                $out['end_at'] = ($endDate ?? $date) . " $endTime:00";
            } elseif ($endDate && $endDate !== $date) {
                $out['end_at'] = "$endDate 23:59:59";
            }
        }

        foreach (['repeat_type', 'repeat_interval', 'repeat_end_type', 'repeat_end_count'] as $k) {
            if (isset($p[$k])) {
                $out[$k] = $p[$k];
            }
        }
        $red = self::parseJalali($p['repeat_end_date'] ?? '');
        if ($red) {
            $out['repeat_end_date'] = $red[0];
        }

        return $out;
    }

    private static function cleanTime($t): ?string
    {
        $t = trim(self::normalizeDigits((string)$t));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $t, $m)) {
            return sprintf('%02d:%s', (int)$m[1], $m[2]);
        }
        return null;
    }

    // =================================================================
    // اعتبارسنجی
    // =================================================================

    /** @throws InvalidArgumentException */
    private function normalize(int $userId, array $d): array
    {
        $type = in_array($d['type'] ?? 'task', self::TYPES, true) ? $d['type'] : 'task';

        $title = trim((string)($d['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('عنوان الزامی است.');
        }
        $title = mb_substr($title, 0, 255);

        $start = $d['start_at'] ?? null;
        $end   = $d['end_at'] ?? null;
        if ($type === 'event' && !$start) {
            throw new InvalidArgumentException('تاریخ رویداد الزامی است.');
        }
        if ($start && $end && $end < $start) {
            throw new InvalidArgumentException('زمان پایان نمی‌تواند قبل از شروع باشد.');
        }
        if (!$start) {
            $end = null;
        }

        $priority = in_array($d['priority'] ?? 'medium', self::PRIORITIES, true) ? $d['priority'] : 'medium';

        // دسته‌بندی باید مال همین کاربر باشد
        $categoryId = null;
        if (!empty($d['category_id'])) {
            $st = $this->db->prepare('SELECT id FROM categories WHERE id = ? AND user_id = ?');
            $st->execute([(int)$d['category_id'], $userId]);
            $categoryId = $st->fetchColumn() ?: null;
        }

        // تکرار فقط برای موردِ دارای تاریخ؛ تکرار ساعتی فقط برای کار
        $repeatType = in_array($d['repeat_type'] ?? 'none', self::REPEATS, true) ? $d['repeat_type'] : 'none';
        if (!$start) {
            $repeatType = 'none';
        }
        if ($type !== 'task' && $repeatType === 'hourly') {
            $repeatType = 'daily';
        }

        $tags = trim((string)($d['tags'] ?? ''));
        $tags = $tags !== '' ? mb_substr($tags, 0, 255) : null;
        $repeatEndType = in_array($d['repeat_end_type'] ?? 'never', self::REPEAT_END, true) ? $d['repeat_end_type'] : 'never';

        $alerts = [];
        foreach ((array)($d['alerts'] ?? []) as $a) {
            $a = (int)$a;
            if ($a >= 0 && $a <= 60 * 24 * 365) {
                $alerts[$a] = $a;
            }
        }

        return [
            'type'             => $type,
            'title'            => $title,
            'description'      => trim((string)($d['description'] ?? '')) ?: null,
            'start_at'         => $start ?: null,
            'end_at'           => $end ?: null,
            'all_day'          => empty($d['all_day']) ? 0 : 1,
            'priority'         => $priority,
            'category_id'      => $categoryId,
            'tags'             => $tags,
            'is_pinned'        => empty($d['is_pinned']) ? 0 : 1,
            'repeat_type'      => $repeatType,
            'repeat_interval'  => max(1, (int)($d['repeat_interval'] ?? 1)),
            'repeat_end_type'  => $repeatEndType,
            'repeat_end_count' => isset($d['repeat_end_count']) && $d['repeat_end_count'] !== '' ? max(1, (int)$d['repeat_end_count']) : null,
            'repeat_end_date'  => $d['repeat_end_date'] ?? null,
            'alerts'           => array_values($alerts),
        ];
    }

    // =================================================================
    // ساخت / ویرایش / حذف
    // =================================================================

    /** @throws InvalidArgumentException */
    public function create(int $userId, array $d): int
    {
        $d = $this->normalize($userId, $d);

        $st = $this->db->prepare(
            'INSERT INTO items
               (user_id, type, title, description, start_at, end_at, all_day, priority, category_id,
                repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_end_date, tags, is_pinned)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $userId, $d['type'], $d['title'], $d['description'], $d['start_at'], $d['end_at'],
            $d['all_day'], $d['priority'], $d['category_id'], $d['repeat_type'], $d['repeat_interval'],
            $d['repeat_end_type'], $d['repeat_end_count'], $d['repeat_end_date'], $d['tags'], $d['is_pinned'],
        ]);

        $id = (int)$this->db->lastInsertId();
        $this->syncAlerts($id, $d);
        return $id;
    }

    /** @throws InvalidArgumentException */
    public function update(int $id, int $userId, array $d): bool
    {
        if (!$this->find($id, $userId)) {
            return false;
        }
        $d = $this->normalize($userId, $d);

        $st = $this->db->prepare(
            'UPDATE items SET
               type=?, title=?, description=?, start_at=?, end_at=?, all_day=?, priority=?, category_id=?,
               repeat_type=?, repeat_interval=?, repeat_end_type=?, repeat_end_count=?, repeat_end_date=?,
               tags=?, is_pinned=?
             WHERE id=? AND user_id=?'
        );
        $st->execute([
            $d['type'], $d['title'], $d['description'], $d['start_at'], $d['end_at'], $d['all_day'],
            $d['priority'], $d['category_id'], $d['repeat_type'], $d['repeat_interval'],
            $d['repeat_end_type'], $d['repeat_end_count'], $d['repeat_end_date'],
            $d['tags'], $d['is_pinned'], $id, $userId,
        ]);

        $this->syncAlerts($id, $d);
        return true;
    }

    public function find(int $id, int $userId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM items WHERE id = ? AND user_id = ?');
        $st->execute([$id, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['alerts'] = $this->alertOffsets($id);
        return $row;
    }

    public function softDelete(int $id, int $userId): void
    {
        $this->db->prepare('UPDATE items SET deleted_at = ? WHERE id = ? AND user_id = ?')
            ->execute([date('Y-m-d H:i:s'), $id, $userId]);
    }

    public function restore(int $id, int $userId): void
    {
        $this->db->prepare('UPDATE items SET deleted_at = NULL WHERE id = ? AND user_id = ?')
            ->execute([$id, $userId]);
    }

    public function togglePin(int $id, int $userId): void
    {
        $this->db->prepare('UPDATE items SET is_pinned = 1 - is_pinned WHERE id = ? AND user_id = ?')
            ->execute([$id, $userId]);
    }

    public function setAttachment(int $id, int $userId, ?string $file): void
    {
        $this->db->prepare('UPDATE items SET attachment = ? WHERE id = ? AND user_id = ?')
            ->execute([$file, $id, $userId]);
    }

    /** حذف دائمی (هشدارها خودکار پاک می‌شوند) */
    public function purge(int $id, int $userId): void
    {
        $this->db->prepare('DELETE FROM items WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
    }

    // =================================================================
    // انجام شد / تکرار
    // =================================================================

    /**
     * وضعیت را برعکس می‌کند. اگر کار تکراری بود، نمونه‌ی بعدی را می‌سازد.
     * خروجی: ['status' => 'done'|'open', 'next_id' => int|null] یا null اگر پیدا نشد.
     */
    public function toggleDone(int $id, int $userId): ?array
    {
        $item = $this->find($id, $userId);
        if (!$item || $item['type'] !== 'task') {
            return null;
        }

        $now = date('Y-m-d H:i:s');

        if ($item['status'] === 'open') {
            $this->db->prepare("UPDATE items SET status='done', completed_at=? WHERE id=? AND user_id=?")
                ->execute([$now, $id, $userId]);

            $nextId = null;
            if ($item['repeat_type'] !== 'none' && $item['start_at']) {
                $nextId = $this->spawnNext($item);
            }
            return ['status' => 'done', 'next_id' => $nextId];
        }

        $this->db->prepare("UPDATE items SET status='open', completed_at=NULL WHERE id=? AND user_id=?")
            ->execute([$id, $userId]);
        return ['status' => 'open', 'next_id' => null];
    }

    private function spawnNext(array $item): ?int
    {
        $count = (int)$item['repeat_count'] + 1;

        if ($item['repeat_end_type'] === 'after_count'
            && $item['repeat_end_count'] !== null
            && $count >= (int)$item['repeat_end_count']) {
            return null;
        }

        $nextStart = self::addInterval($item['start_at'], $item['repeat_type'], max(1, (int)$item['repeat_interval']));

        if ($item['repeat_end_type'] === 'on_date'
            && $item['repeat_end_date']
            && substr($nextStart, 0, 10) > $item['repeat_end_date']) {
            return null;
        }

        $nextEnd = null;
        if ($item['end_at']) {
            $delta   = strtotime($item['end_at']) - strtotime($item['start_at']);
            $nextEnd = date('Y-m-d H:i:s', strtotime($nextStart) + $delta);
        }

        $st = $this->db->prepare(
            'INSERT INTO items
               (user_id, type, title, description, start_at, end_at, all_day, priority, category_id,
                repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_end_date, repeat_count)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $item['user_id'], $item['type'], $item['title'], $item['description'], $nextStart, $nextEnd,
            $item['all_day'], $item['priority'], $item['category_id'], $item['repeat_type'],
            $item['repeat_interval'], $item['repeat_end_type'], $item['repeat_end_count'],
            $item['repeat_end_date'], $count,
        ]);
        $newId = (int)$this->db->lastInsertId();

        $nd = $item;
        $nd['start_at'] = $nextStart;
        $this->syncAlerts($newId, $nd);

        // نمونه‌ی قبلی دیگر تکرار نمی‌سازد (جلوگیری از دوبل شدن با تیک زدن‌های پشت‌سرهم)
        $this->db->prepare("UPDATE items SET repeat_type='none' WHERE id=?")->execute([$item['id']]);

        return $newId;
    }

    // =================================================================
    // هشدارها
    // =================================================================

    public function alertOffsets(int $itemId): array
    {
        $st = $this->db->prepare('SELECT offset_min FROM item_alerts WHERE item_id = ? ORDER BY offset_min');
        $st->execute([$itemId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function alertTime(string $occ, bool $allDay, int $offsetMin): string
    {
        // مورد تمام‌روز: مبنای هشدار ساعت ۰۹:۰۰ همان روز
        $base = $allDay ? substr($occ, 0, 10) . ' 09:00:00' : $occ;
        return date('Y-m-d H:i:s', strtotime($base) - ($offsetMin * 60));
    }

    /** شروعِ نمونه‌ی k‌ام (k=0 خودِ مورد). اگر تکرار تمام شده باشد null. */
    private function occurrence(array $d, int $k): ?string
    {
        if ($k === 0) {
            return $d['start_at'];
        }
        if (($d['repeat_type'] ?? 'none') === 'none') {
            return null;
        }
        if (($d['repeat_end_type'] ?? 'never') === 'after_count'
            && $d['repeat_end_count'] !== null && $k >= (int)$d['repeat_end_count']) {
            return null;
        }
        $s = self::addInterval($d['start_at'], $d['repeat_type'], $k * max(1, (int)($d['repeat_interval'] ?? 1)));
        if (($d['repeat_end_type'] ?? 'never') === 'on_date'
            && !empty($d['repeat_end_date']) && substr($s, 0, 10) > $d['repeat_end_date']) {
            return null;
        }
        return $s;
    }

    private function nextOccurrenceAfter(array $d, string $after): ?string
    {
        for ($k = 0; $k < 5000; $k++) {
            $s = $this->occurrence($d, $k);
            if ($s === null) {
                return null;
            }
            if ($s > $after) {
                return $s;
            }
        }
        return null;
    }

    private function isVirtualRecurring(array $d): bool
    {
        return ($d['type'] ?? 'task') !== 'task' && ($d['repeat_type'] ?? 'none') !== 'none';
    }

    /**
     * $d کلیدها: start_at, all_day, type, repeat_*, alerts (آرایه‌ی دقیقه‌های قبل از شروع)
     */
    private function syncAlerts(int $itemId, array $d): void
    {
        $this->db->prepare('DELETE FROM item_alerts WHERE item_id = ?')->execute([$itemId]);

        $start   = $d['start_at'] ?? null;
        $offsets = $d['alerts'] ?? [];
        if (!$start || !$offsets) {
            return;
        }

        $allDay    = !empty($d['all_day']);
        $now       = date('Y-m-d H:i:s');
        $recurring = $this->isVirtualRecurring($d);

        $ins = $this->db->prepare(
            'INSERT INTO item_alerts (item_id, offset_min, remind_at, notified_at) VALUES (?,?,?,?)'
        );
        foreach ($offsets as $off) {
            $off = (int)$off;
            $at  = null;

            if ($recurring) {
                // اولین نمونه‌ای که هشدارش هنوز نرسیده
                for ($k = 0; $k < 5000; $k++) {
                    $occ = $this->occurrence($d, $k);
                    if ($occ === null) {
                        break;
                    }
                    $cand = self::alertTime($occ, $allDay, $off);
                    if ($cand > $now) {
                        $at = $cand;
                        break;
                    }
                }
            }
            if ($at === null) {
                $at = self::alertTime($start, $allDay, $off);
            }

            // هشدار گذشته اعلام‌شده حساب می‌شود تا یکباره اعلان قدیمی نیاید
            $ins->execute([$itemId, $off, $at, $at <= $now ? $now : null]);
        }
    }

    /**
     * هشدارهای رسیده و هنوز اعلام‌نشده. با فراخوانی، «اعلام‌شده» علامت می‌خورند
     * (پس هیچ هشداری دوبار نمی‌آید). هشدار رویدادها و یادداشت‌های تکراری
     * خودکار به نمونه‌ی بعدی منتقل می‌شود.
     */
    public function takeDueAlerts(int $userId, int $limit = 10): array
    {
        $now = date('Y-m-d H:i:s');
        $st = $this->db->prepare(
            "SELECT a.id AS alert_id, a.offset_min, a.remind_at,
                    i.id, i.title, i.description, i.type, i.start_at, i.all_day,
                    i.repeat_type, i.repeat_interval, i.repeat_end_type, i.repeat_end_count, i.repeat_end_date
               FROM item_alerts a
               JOIN items i ON i.id = a.item_id
              WHERE i.user_id = ? AND i.deleted_at IS NULL AND i.status = 'open'
                AND a.notified_at IS NULL AND a.remind_at <= ?
              ORDER BY a.remind_at
              LIMIT " . (int)$limit
        );
        $st->execute([$userId, $now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $plainIds = [];
        $roll = $this->db->prepare('UPDATE item_alerts SET remind_at = ?, notified_at = NULL WHERE id = ?');

        foreach ($rows as $r) {
            if (!$this->isVirtualRecurring($r)) {
                $plainIds[] = (int)$r['alert_id'];
                continue;
            }

            // نمونه‌ای که الان هشدارش آمد
            $firedBase = date('Y-m-d H:i:s', strtotime($r['remind_at']) + ((int)$r['offset_min'] * 60));
            $firedOcc  = $r['all_day'] ? substr($firedBase, 0, 10) . ' 00:00:00' : $firedBase;
            $next      = $this->nextOccurrenceAfter($r, max($firedOcc, $now));

            if ($next) {
                $roll->execute([self::alertTime($next, (bool)$r['all_day'], (int)$r['offset_min']), (int)$r['alert_id']]);
            } else {
                $plainIds[] = (int)$r['alert_id'];
            }
        }

        if ($plainIds) {
            $ids = implode(',', $plainIds);
            $this->db->prepare("UPDATE item_alerts SET notified_at = ? WHERE id IN ($ids)")->execute([$now]);
        }

        return array_map(function ($r) {
            return [
                'alert_id'    => (int)$r['alert_id'],
                'id'          => (int)$r['id'],
                'title'       => $r['title'],
                'description' => $r['description'],
                'remind_at'   => $r['remind_at'],
            ];
        }, $rows);
    }

    // =================================================================
    // خواندن (تقویم / لیست / جستجو)
    // =================================================================

    /**
     * مواردی که با بازه‌ی [from, to] (هر دو Y-m-d) هم‌پوشانی دارند.
     * رویداد چندروزه را می‌گیرد و نمونه‌های رویداد/یادداشتِ تکراری را گسترش می‌دهد
     * (در این نمونه‌ها is_occurrence=true و occurrence_index ست می‌شود).
     */
    public function between(int $userId, string $from, string $to): array
    {
        $fromTs = "$from 00:00:00";
        $toTs   = "$to 23:59:59";

        $st = $this->db->prepare(
            "SELECT * FROM items
              WHERE user_id = ? AND deleted_at IS NULL AND start_at IS NOT NULL
                AND start_at <= ? AND COALESCE(end_at, start_at) >= ?
                AND NOT (type <> 'task' AND repeat_type <> 'none')"
        );
        $st->execute([$userId, $toTs, $fromTs]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $this->db->prepare(
            "SELECT * FROM items
              WHERE user_id = ? AND deleted_at IS NULL AND start_at IS NOT NULL
                AND start_at <= ? AND type <> 'task' AND repeat_type <> 'none'"
        );
        $st->execute([$userId, $toTs]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($this->expand($row, $fromTs, $toTs) as $occ) {
                $rows[] = $occ;
            }
        }

        usort($rows, function ($a, $b) {
            return [(int)$b['all_day'], $a['start_at']] <=> [(int)$a['all_day'], $b['start_at']];
        });
        return $rows;
    }

    private function expand(array $row, string $fromTs, string $toTs): array
    {
        $out = [];
        $dur = $row['end_at'] ? strtotime($row['end_at']) - strtotime($row['start_at']) : null;

        for ($k = 0; $k < 5000; $k++) {
            $s = $this->occurrence($row, $k);
            if ($s === null || $s > $toTs) {
                break;
            }
            $e = $dur !== null ? date('Y-m-d H:i:s', strtotime($s) + $dur) : null;
            if (($e ?? $s) < $fromTs) {
                continue;
            }
            $r = $row;
            $r['start_at']         = $s;
            $r['end_at']           = $e;
            $r['is_occurrence']    = $k > 0;
            $r['occurrence_index'] = $k;
            $out[] = $r;
        }
        return $out;
    }

    public function onDay(int $userId, string $date): array
    {
        return $this->between($userId, $date, $date);
    }

    /** کارهای باز با تاریخ قبل از امروز */
    public function overdue(int $userId, ?string $today = null, int $limit = 20): array
    {
        $today = $today ?: date('Y-m-d');
        $st = $this->db->prepare(
            "SELECT * FROM items
              WHERE user_id = ? AND type = 'task' AND status = 'open' AND deleted_at IS NULL
                AND start_at IS NOT NULL AND start_at < ?
              ORDER BY start_at
              LIMIT " . (int)$limit
        );
        $st->execute([$userId, "$today 00:00:00"]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * لیست عمومی برای صفحه‌ی کارها.
     * $f: status(open|done), type, category_id, trash(bool), q, order(start|created|priority)
     */
    public function list(int $userId, array $f = []): array
    {
        $where  = ['user_id = ?'];
        $params = [$userId];

        $where[] = !empty($f['trash']) ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';

        if (!empty($f['status']) && in_array($f['status'], ['open', 'done'], true)) {
            $where[]  = 'status = ?';
            $params[] = $f['status'];
        }
        if (!empty($f['type']) && in_array($f['type'], self::TYPES, true)) {
            $where[]  = 'type = ?';
            $params[] = $f['type'];
        }
        if (!empty($f['category_id'])) {
            $where[]  = 'category_id = ?';
            $params[] = (int)$f['category_id'];
        }
        if (!empty($f['q'])) {
            $like     = '%' . str_replace(['%', '_'], ['\%', '\_'], trim($f['q'])) . '%';
            $where[]  = '(title LIKE ? OR description LIKE ? OR tags LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $order = match ($f['order'] ?? 'start') {
            'created'  => 'created_at DESC',
            'pinned'   => 'is_pinned DESC, updated_at DESC',
            'priority' => "FIELD(priority,'high','medium','low'), start_at IS NULL, start_at",
            default    => 'start_at IS NULL, start_at',
        };

        $limit = isset($f['limit']) ? (int)$f['limit'] : 500;

        $st = $this->db->prepare('SELECT * FROM items WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT $limit");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function search(int $userId, string $q, int $limit = 30): array
    {
        return $this->list($userId, ['q' => $q, 'limit' => $limit]);
    }
}
