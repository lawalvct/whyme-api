<?php

namespace App\Filament\Resources\HeldApplications;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\HeldApplications\Pages\ManageHeldApplications;
use App\Modules\Identity\Models\Admin;
use App\Modules\Jobs\Actions\ReviewHeldApplication;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Models\Application;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Job applications whose cover note ContentGuard wasn't sure about (JOB03, SAF05). The employer
 * doesn't see them, and the applicant waits, until a moderator delivers them or refuses them
 * with a reason the applicant sees. Every decision is audited.
 */
class HeldApplicationResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'moderation.review';

    protected static ?string $model = Application::class;

    protected static ?string $modelLabel = 'held application';

    protected static ?string $navigationLabel = 'Held job applications';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $held = Application::where('status', ApplicationStatus::Held)->count();

        return $held > 0 ? (string) $held : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Waiting for a moderator';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['applicant', 'vacancy']))
            ->columns([
                TextColumn::make('cover_note')->label('Cover note')->wrap()->limit(400),
                TextColumn::make('moderation_flags')->label('Why it was held')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('vacancy.title')->label('Job')->description(fn (Application $record) => $record->number)->wrap(),
                TextColumn::make('applicant.name')->label('Applicant')->searchable(['first_name', 'last_name']),
                TextColumn::make('status')->badge()->color(fn (Application $record) => match ($record->status) {
                    ApplicationStatus::Held => 'warning',
                    ApplicationStatus::Refused => 'danger',
                    default => 'success',
                }),
                TextColumn::make('status_note')->label('Reason given')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('submitted_at')->label('Sent')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        ApplicationStatus::Held->value => 'Held',
                        ApplicationStatus::Refused->value => 'Refused',
                    ])
                    ->default(ApplicationStatus::Held->value),
            ])
            ->recordActions([
                Action::make('deliver')
                    ->label('Deliver to employer')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('The employer receives the application, its CV and the cover note, and is notified.')
                    ->visible(fn (Application $record) => $record->status === ApplicationStatus::Held)
                    ->action(function (Application $record) {
                        app(ReviewHeldApplication::class)->deliver($record, self::staff());
                        Notification::make()->title('Application delivered')->success()->send();
                    }),
                Action::make('refuse')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->modalDescription('The employer never sees it. The applicant sees your reason and can\'t apply to this job again.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (shown to the applicant)')
                            ->default('Contact details and requests to talk outside WHY ME are not allowed in a cover note. Keep talking to employers on WHY ME.')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (Application $record) => $record->status === ApplicationStatus::Held)
                    ->action(function (Application $record, array $data) {
                        app(ReviewHeldApplication::class)->refuse($record, self::staff(), $data['reason']);
                        Notification::make()->title('Application refused')->success()->send();
                    }),
            ]);
    }

    /** Only screening outcomes belong here: held, and those a moderator refused. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('status', [ApplicationStatus::Held, ApplicationStatus::Refused]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHeldApplications::route('/'),
        ];
    }

    private static function staff(): Admin
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof Admin, 403);

        return $admin;
    }
}
