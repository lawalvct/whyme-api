<?php

namespace App\Filament\Resources\TermsVersions;

use App\Filament\Resources\TermsVersions\Pages\ManageTermsVersions;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsAcceptance;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Languages;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * The Platform, Buyer and Seller terms and the Privacy Policy (ACC07, SAF09, DEC17). Super-admin
 * only. A new wording is written as a draft, checked, then published. A published version is
 * never edited or deleted, because people accepted that exact text: publish a new version instead.
 * Publishing a new Platform Terms version asks every signed-in person to accept it.
 */
class TermsVersionResource extends Resource
{
    protected static ?string $model = TermsVersion::class;

    protected static ?string $modelLabel = 'terms version';

    protected static ?string $navigationLabel = 'Terms and policies';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    /** @var array<string, string> */
    public const TYPE_NAMES = [
        TermsVersion::TYPE_PLATFORM => 'Platform Terms',
        TermsVersion::TYPE_BUYER => 'Buyer Terms',
        TermsVersion::TYPE_SELLER => 'Seller Terms',
        TermsVersion::TYPE_PRIVACY => 'Privacy Policy',
    ];

    public static function canViewAny(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->hasRole('super-admin');
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    /** Drafts only: a published text is what people accepted. */
    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && $record instanceof TermsVersion && $record->published_at === null;
    }

    public static function canDelete(Model $record): bool
    {
        return static::canEdit($record);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->options(self::TYPE_NAMES)
                    ->required()
                    ->live(),
                Select::make('locale')
                    ->label('Language')
                    ->options(fn () => collect(app(Languages::class)->enabled())->mapWithKeys(fn (array $l) => [$l['code'] => $l['name']])->all() ?: ['en' => 'English'])
                    ->default('en')
                    ->required()
                    ->live()
                    ->helperText('An Igbo version uses the same version number as the English one, so nobody is asked to accept it again.'),
                TextInput::make('version')
                    ->required()
                    ->maxLength(30)
                    ->regex('/^\d+\.\d+$/')
                    ->placeholder('1.2')
                    ->helperText('For example 1.2. Use a higher number than the version people accepted.')
                    ->unique(
                        table: TermsVersion::class,
                        column: 'version',
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('type', $get('type'))->where('locale', $get('locale')),
                    )
                    ->validationMessages(['unique' => 'This version already exists for this document and language.', 'regex' => 'Use numbers like 1.2.']),
                TextInput::make('title')
                    ->required()
                    ->maxLength(120)
                    ->placeholder('WHY ME Platform Terms'),
                Textarea::make('body')
                    ->label('Text')
                    ->required()
                    ->rows(24)
                    ->minLength(200)
                    ->maxLength(100000)
                    ->helperText('Plain text. Sections: "1. TITLE IN CAPITALS". Clauses: "1.1 Text". Bullet points: start the line with "- ". The website builds headings and a contents list from these.')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('type')->formatStateUsing(fn (string $state) => self::TYPE_NAMES[$state] ?? $state)->badge(),
                TextColumn::make('version'),
                TextColumn::make('locale')->label('Language'),
                TextColumn::make('title')->limit(40),
                TextColumn::make('status')
                    ->state(fn (TermsVersion $record) => self::statusOf($record))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Current' => 'success',
                        'Draft' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('published_at')->label('Published')->dateTime()->placeholder('Not published'),
                TextColumn::make('accepted')
                    ->label('Accepted by')
                    ->state(fn (TermsVersion $record) => $record->type === TermsVersion::TYPE_PRIVACY ? null : TermsAcceptance::where('terms_version_id', $record->getKey())->distinct()->count('user_id'))
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('type')->options(self::TYPE_NAMES),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('publish')
                    ->label('Publish')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (TermsVersion $record) => static::canEdit($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (TermsVersion $record) => 'Publish '.(self::TYPE_NAMES[$record->type] ?? $record->type).' '.$record->version.'?')
                    ->modalDescription(fn (TermsVersion $record) => match ($record->type) {
                        TermsVersion::TYPE_PLATFORM => 'It shows on the website at once, and every signed-in person is asked to accept it. It cannot be edited or deleted afterwards. Has the lawyer approved this text?',
                        TermsVersion::TYPE_BUYER => 'It shows at once, and new orders record this version. It cannot be edited or deleted afterwards. Has the lawyer approved this text?',
                        TermsVersion::TYPE_SELLER => 'It shows at once, and people who start selling accept this version. It cannot be edited or deleted afterwards. Has the lawyer approved this text?',
                        default => 'It shows on the website at once. It cannot be edited or deleted afterwards. Has the lawyer approved this text?',
                    })
                    ->modalSubmitActionLabel('Publish now')
                    ->action(function (TermsVersion $record) {
                        $record->forceFill(['published_at' => now()])->save();
                        Audit::record('terms.published', $record, new: ['type' => $record->type, 'version' => $record->version, 'locale' => $record->locale], actor: auth('admin')->user());
                        Notification::make()->title('Published')->success()->send();
                    }),
                // Hidden (and so refused by the server) once published: people accepted that exact text.
                EditAction::make()
                    ->visible(fn (TermsVersion $record) => static::canEdit($record))
                    ->after(fn (TermsVersion $record) => Audit::record('terms.draft_updated', $record, new: ['type' => $record->type, 'version' => $record->version], actor: auth('admin')->user())),
                DeleteAction::make()
                    ->visible(fn (TermsVersion $record) => static::canDelete($record))
                    ->after(fn (TermsVersion $record) => Audit::record('terms.draft_deleted', $record, old: ['type' => $record->type, 'version' => $record->version], actor: auth('admin')->user())),
            ]);
    }

    /** "Current" is what people see now; older published ones are "Replaced". */
    public static function statusOf(TermsVersion $record): string
    {
        if ($record->published_at === null) {
            return 'Draft';
        }
        if ($record->published_at->isFuture()) {
            return 'Scheduled';
        }
        $newest = TermsVersion::published()
            ->where('type', $record->type)
            ->where('locale', $record->locale)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->value('id');

        return $newest === $record->getKey() ? 'Current' : 'Replaced';
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTermsVersions::route('/'),
        ];
    }
}
