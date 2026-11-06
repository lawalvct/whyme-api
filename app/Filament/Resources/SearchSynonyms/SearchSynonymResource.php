<?php

namespace App\Filament\Resources\SearchSynonyms;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\SearchSynonyms\Pages\ManageSearchSynonyms;
use App\Modules\Discovery\Models\SearchSynonym;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Words that mean the same thing to buyers, in English, Pidgin and Igbo
 * (docs/01 §10). A search for any word in a group finds listings using any other.
 */
class SearchSynonymResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'taxonomy.manage';

    protected static ?string $model = SearchSynonym::class;

    protected static ?string $modelLabel = 'synonym group';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Search';

    /**
     * Synonym groups point at nothing else, so they can be deleted.
     */
    public static function canDelete(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TagsInput::make('terms')
                    ->label('Words and phrases that mean the same')
                    ->helperText('Press Enter after each one, e.g. ac, air conditioner, aircon. Stored lowercase without accents.')
                    ->splitKeys(['Enter', ','])
                    ->required()
                    ->rules(['array', 'min:2', 'max:20'])
                    ->nestedRecursiveRules(['string', 'max:60'])
                    ->columnSpanFull(),
                TextInput::make('note')
                    ->maxLength(200)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('terms')->badge()->searchable(),
                TextColumn::make('note')->placeholder('-')->limit(60),
                TextColumn::make('updated_at')->label('Updated')->since(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSearchSynonyms::route('/'),
        ];
    }
}
