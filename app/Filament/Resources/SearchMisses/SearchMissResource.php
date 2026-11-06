<?php

namespace App\Filament\Resources\SearchMisses;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\SearchMisses\Pages\ManageSearchMisses;
use App\Modules\Discovery\Models\SearchMiss;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * What buyers searched for and didn't find (docs/01 §10), most frequent first.
 * Fix one by adding a synonym group or a category, then remove it from the list.
 */
class SearchMissResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'taxonomy.manage';

    protected static ?string $model = SearchMiss::class;

    protected static ?string $modelLabel = 'search with no results';

    protected static ?string $pluralModelLabel = 'searches with no results';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlassMinus;

    protected static string|UnitEnum|null $navigationGroup = 'Search';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('misses', 'desc')
            ->columns([
                TextColumn::make('query')->searchable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('misses')->label('Times searched')->numeric()->sortable(),
                TextColumn::make('first_seen_at')->label('First')->since()->sortable(),
                TextColumn::make('last_seen_at')->label('Latest')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->options(['any' => 'Any', 'product' => 'Product', 'service' => 'Service']),
            ])
            ->recordActions([
                DeleteAction::make()->label('Done'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSearchMisses::route('/'),
        ];
    }
}
