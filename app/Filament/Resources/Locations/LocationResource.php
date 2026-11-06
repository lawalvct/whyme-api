<?php

namespace App\Filament\Resources\Locations;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Modules\Platform\Services\Languages;
use App\Modules\Taxonomy\Enums\LocationType;
use App\Modules\Taxonomy\Models\Location;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * State → LGA → area (LOC01). Areas inside each LGA come from the owner (DEC03).
 */
class LocationResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'taxonomy.manage';

    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Reference data';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->options(self::typeOptions())
                    ->required(),
                Select::make('parent_id')
                    ->label('Inside')
                    ->relationship('parent', 'name')
                    ->searchable()
                    ->preload(),
                TextInput::make('name')
                    ->required()
                    ->maxLength(100),
                TextInput::make('slug')
                    ->helperText('Lowercase with dashes, e.g. oshimili-south.')
                    ->required()
                    ->alphaDash()
                    ->maxLength(100)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, $get) => $rule->where('parent_id', $get('parent_id'))),
                Select::make('suggested_locale')
                    ->label('Offer this language when chosen')
                    ->helperText('Optional (I18N10): the app offers this language once when a user picks this place. It never switches by itself.')
                    ->options(fn () => collect(app(Languages::class)->enabled())->mapWithKeys(fn (array $l) => [$l['code'] => $l['native_name']])->all()),
                TextInput::make('sort')
                    ->numeric()
                    ->default(0),
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('type')
                    ->badge(),
                TextColumn::make('parent.name')
                    ->label('Inside')
                    ->placeholder('-'),
                TextColumn::make('suggested_locale')
                    ->label('Offers')
                    ->placeholder('-'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(self::typeOptions()),
                SelectFilter::make('parent_id')
                    ->label('Inside')
                    ->relationship('parent', 'name'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLocations::route('/'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function typeOptions(): array
    {
        return [
            LocationType::State->value => 'State',
            LocationType::Lga->value => 'LGA',
            LocationType::Area->value => 'Area / neighbourhood',
        ];
    }
}
