<?php
/**
 * Empty State Helper
 * 
 * @param string $type        یکی از: todos, notes, reminders, habits, contacts, search, calendar, everything, backup, general
 * @param string $title       عنوان اصلی
 * @param string $message     پیام توضیحی (اختیاری)
 * @param string $actionUrl   لینک دکمه (اختیاری)
 * @param string $actionText  متن دکمه (اختیاری)
 * @param string $accent      رنگ: primary, success, warning, info, danger, secondary
 * @param bool   $small       نسخه‌ی کوچیک (برای پنل‌ها)
 */
function renderEmptyState(
    string $type,
    string $title,
    string $message = '',
    string $actionUrl = '',
    string $actionText = '',
    string $accent = 'primary',
    bool $small = false
): string {

    $icons = [
        'todos'      => 'bi-check2-square',
        'notes'      => 'bi-journal-text',
        'reminders'  => 'bi-bell-slash',
        'habits'     => 'bi-fire',
        'contacts'   => 'bi-person-plus',
        'search'     => 'bi-search',
        'calendar'   => 'bi-calendar-x',
        'everything' => 'bi-inbox',
        'backup'     => 'bi-shield-check',
        'general'    => 'bi-box-seam',
    ];

    $icon = $icons[$type] ?? $icons['general'];

    $classes = 'empty-state';
    if ($small) $classes .= ' small';

    $html = '<div class="' . $classes . '">';
    $html .= '<div class="empty-icon-wrapper accent-' . e($accent) . '">';
    $html .= '<i class="bi ' . e($icon) . '"></i>';
    $html .= '<span class="empty-sparkle sp-1"></span>';
    $html .= '<span class="empty-sparkle sp-2"></span>';
    $html .= '<span class="empty-sparkle sp-3"></span>';
    $html .= '<span class="empty-sparkle sp-4"></span>';
    $html .= '</div>';

    $html .= '<h5 class="empty-title">' . e($title) . '</h5>';

    if ($message) {
        $html .= '<p class="empty-message">' . e($message) . '</p>';
    }

    if ($actionUrl && $actionText) {
        $iconBtn = $type === 'contacts' ? 'person-plus' : 'plus-lg';
        $html .= '<a href="' . e($actionUrl) . '" class="empty-btn accent-' . e($accent) . '">';
        $html .= '<i class="bi bi-' . $iconBtn . '"></i> ';
        $html .= e($actionText);
        $html .= '</a>';
    }

    $html .= '</div>';

    return $html;
}