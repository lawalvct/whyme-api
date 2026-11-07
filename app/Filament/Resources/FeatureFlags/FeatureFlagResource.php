<?php

namespace App\Filament\Resources\FeatureFlags;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\FeatureFlags\Pages\ManageFeatureFlags;
use App\Modules\Platform\Models\FeatureFlag;
use App\Modules\Platform\Services\Audit;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Platform on/off switches (MON06), e.g. sign-up codes by email or listing
 * review. The switches themselves come from the code (FeatureFlagSeeder);
 * here they are only turned on or off. Every change is audited.
 */
class FeatureFlagResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'settings.manage';

    protected static ?string $model = FeatureFlag::class;

    protected static ?string $modelLabel = 'feature switch';

    protected static ?string $navigationLabel = 'Feature switches';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('key')
            ->paginated(false)
            ->columns([
                TextColumn::make('description')
                    ->label('Switch')
                    ->description(fn (FeatureFlag $record) => $record->key)
                    ->wrap()
                    ->searchable(['key', 'description']),
                ToggleColumn::make('enabled')
                    ->label('On')
                    ->afterStateUpdated(function (FeatureFlag $record, bool $state) {
                        Audit::record('feature_flag.changed', $record, old: ['enabled' => ! $state], new: ['enabled' => $state], actor: auth('admin')->user());
                    }),
                IconColumn::make('is_public')
                    ->label('Apps see it')
                    ->boolean()
                    ->tooltip('Sent to the website and apps in /config, e.g. to show or hide a button.'),
                TextColumn::make('updated_at')->label('Changed')->since(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageFeatureFlags::route('/'),
        ];
    }
}
