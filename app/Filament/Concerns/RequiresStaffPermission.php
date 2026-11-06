<?php

namespace App\Filament\Concerns;

use App\Modules\Identity\Models\Admin;
use Illuminate\Database\Eloquent\Model;

/**
 * For resources managed under one staff permission. The resource declares
 * `protected static string $staffPermission`. Records are deactivated, never
 * deleted, because other records point at them.
 */
trait RequiresStaffPermission
{
    public static function canViewAny(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->can(static::$staffPermission);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}
