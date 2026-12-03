<?php

class ModuleRegistry
{
    private static array $modules = [
        'todos'     => 'کارها',
        'calendar'  => 'تقویم',
        'reminders' => 'یادآورها',
        'events'    => 'رویدادها',
        'contacts'  => 'مخاطبین',
        'notes'     => 'یادداشت‌ها',
        'habits'    => 'عادت‌ها',
    ];

    public static function all(): array
    {
        return self::$modules;
    }

    public static function exists(string $module): bool
    {
        return isset(self::$modules[$module]);
    }
}