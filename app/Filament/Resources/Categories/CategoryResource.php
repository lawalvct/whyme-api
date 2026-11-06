<?php

namespace App\Filament\Resources\Categories;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Modules\Taxonomy\Enums\CategoryType;
use App\Modules\Taxonomy\Models\Category;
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
 * Product, service and job categories in English and Igbo (LST01, I18N04).
 */
class CategoryResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'taxonomy.manage';

    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Reference data';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->options(self::typeOptions())
                    ->required(),
                Select::make('parent_id')
                    ->label('Parent category')
                    ->relationship('parent', 'slug')
                    ->searchable()
                    ->preload(),
                TextInput::make('name.en')
                    ->label('Name (English)')
                    ->required()
                    ->maxLength(80),
                TextInput::make('name.ig')
                    ->label('Name (Igbo)')
                    ->helperText('Leave empty until the Igbo reviewer approves it. English shows meanwhile.')
                    ->maxLength(80),
                TextInput::make('slug')
                    ->helperText('Lowercase with dashes, e.g. phone-technician. Used in links; avoid changing it later.')
                    ->required()
                    ->alphaDash()
                    ->maxLength(80)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, $get) => $rule->where('type', $get('type'))),
                TextInput::make('icon')
                    ->maxLength(50),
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
                TextColumn::make('name.en')
                    ->label('Name')
                    ->searchable(),
                TextColumn::make('name.ig')
                    ->label('Igbo')
                    ->placeholder('Not translated yet'),
                TextColumn::make('type')
                    ->badge(),
                TextColumn::make('parent.slug')
                    ->label('Parent')
                    ->placeholder('-'),
                TextColumn::make('sort')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(self::typeOptions()),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategories::route('/'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function typeOptions(): array
    {
        return collect(CategoryType::cases())->mapWithKeys(fn (CategoryType $t) => [$t->value => ucfirst($t->value)])->all();
    }
}
