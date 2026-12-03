<?php
/**
 * تبدیل تاریخ میلادی ↔ شمسی (نسخه اصلاح‌شده و پایدار)
 */

function gregorian_to_jalali($gy, $gm, $gd) {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    
    $gy = (int)$gy;
    $gm = (int)$gm;
    $gd = (int)$gd;
    
    $jy = ($gy <= 1600) ? 0 : 979;
    $gy -= ($gy <= 1600) ? 621 : 1600;
    
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = (365 * $gy) + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100) 
          + (int)(($gy2 + 399) / 400) - 80 + $gd + $g_d_m[$gm - 1];
    
    $jy += 33 * (int)($days / 12053);
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;
    
    $jy += (int)(($days - 1) / 365);
    if ($days > 365) $days = ($days - 1) % 365;
    
    if ($days < 186) {
        $jm = 1 + (int)($days / 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days - 186) % 30);
    }
    
    return [$jy, $jm, $jd];
}

function jalali_to_gregorian($jy, $jm, $jd) {
    $jy = (int)$jy;
    $jm = (int)$jm;
    $jd = (int)$jd;
    
    $gy = ($jy <= 979) ? 621 : 1600;
    $jy -= ($jy <= 979) ? 0 : 979;
    
    $days = (365 * $jy) + ((int)($jy / 33) * 8) + (int)((($jy % 33) + 3) / 4) 
          + 78 + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    
    $gy += 400 * (int)($days / 146097);
    $days %= 146097;
    
    if ($days > 36524) {
        $gy += 100 * (int)(--$days / 36524);
        $days %= 36524;
        if ($days >= 365) $days++;
    }
    
    $gy += 4 * (int)($days / 1461);
    $days %= 1461;
    
    if ($days > 365) {
        $gy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }
    
    $gd = $days + 1;
    
    $sal_a = [0, 31, (($gy % 4 == 0 && $gy % 100 != 0) || ($gy % 400 == 0)) ? 29 : 28,
              31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    
    for ($gm = 1; $gm <= 12 && $gd > $sal_a[$gm]; $gm++) {
        $gd -= $sal_a[$gm];
    }
    
    return [$gy, $gm, $gd];
}

function jdate($format = 'Y/m/d', $timestamp = null) {
    if ($timestamp === null) {
        $timestamp = time();
    }
    
    $date = getdate($timestamp);
    list($jy, $jm, $jd) = gregorian_to_jalali($date['year'], $date['mon'], $date['mday']);

    $month_names = [
        1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد',
        4 => 'تیر', 5 => 'مرداد', 6 => 'شهریور',
        7 => 'مهر', 8 => 'آبان', 9 => 'آذر',
        10 => 'دی', 11 => 'بهمن', 12 => 'اسفند'
    ];
    
    $day_names = [
        'Sunday'    => 'یکشنبه',
        'Monday'    => 'دوشنبه',
        'Tuesday'   => 'سه‌شنبه',
        'Wednesday' => 'چهارشنبه',
        'Thursday'  => 'پنج‌شنبه',
        'Friday'    => 'جمعه',
        'Saturday'  => 'شنبه'
    ];

    $result = $format;
    $result = str_replace('Y', $jy, $result);
    $result = str_replace('y', substr((string)$jy, -2), $result);
    $result = str_replace('m', str_pad($jm, 2, '0', STR_PAD_LEFT), $result);
    $result = str_replace('n', $jm, $result);
    $result = str_replace('d', str_pad($jd, 2, '0', STR_PAD_LEFT), $result);
    $result = str_replace('j', $jd, $result);
    $result = str_replace('F', $month_names[$jm] ?? '', $result);
    $result = str_replace('l', $day_names[date('l', $timestamp)] ?? '', $result);
    $result = str_replace('H', date('H', $timestamp), $result);
    $result = str_replace('i', date('i', $timestamp), $result);
    $result = str_replace('s', date('s', $timestamp), $result);
    
    return $result;
}