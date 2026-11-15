<?php

namespace App\Filament\Resources\Vacancies;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Vacancies\Pages\ManageVacancies;
use App\Filament\Resources\Vacancies\Pages\ViewVacancy;
use App\Filament\Resources\Vacancies\RelationManagers\ApplicationsRelationManager;
use App\Modules\Identity\Models\Admin;
use App\Modules\Jobs\Actions\ModerateVacancy;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Exceptions\ApiException;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The job vacancy review queue (JOB01, OPS02). Moderators see ContentGuard's flags,
 * then approve, reject or hide with a reason the employer sees; every decision is
 * audited through ModerateVacancy.
 */
class VacancyResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'moderation.review';

    protected static ?string $model = Vacancy::class;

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
        $pending = Vacancy::where('status', VacancyStatus::PendingReview)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('title'),
                TextEntry::make('company_name')->label('Company'),
                TextEntry::make('employment_type')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('moderation_flags')
                    ->label('ContentGuard flags')
                    ->badge()
                    ->color('warning')
                    ->placeholder('None'),
                TextEntry::make('description')->columnSpanFull(),
                TextEntry::make('requirements')->placeholder('-')->columnSpanFull(),
                TextEntry::make('experience')->placeholder('-'),
                TextEntry::make('salary')
                    ->label('Salary range')
                    ->state(fn (Vacancy $record) => self::formatSalary($record))
                    ->placeholder('Not stated'),
                TextEntry::make('deadline_at')->label('Application deadline')->dateTime(),
                TextEntry::make('category.slug')->label('Category'),
                TextEntry::make('location.name')->label('Location'),
                TextEntry::make('employer.name')->label('Employer account'),
                TextEntry::make('status_reason')->label('Reason given to employer')->placeholder('-'),
                TextEntry::make('submitted_at')->dateTime()->placeholder('-'),
                TextEntry::make('published_at')->dateTime()->placeholder('-'),
                TextEntry::make('expires_at')->dateTime()->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->modifyQueryUsing(fn ($query) => $query->with(['employer', 'category', 'location'])->withCount('applications'))
            ->columns([
                TextColumn::make('title')->searchable()->limit(40),
                TextColumn::make('company_name')->label('Company')->searchable()->limit(28),
                TextColumn::make('employment_type')->label('Type')->badge(),
                TextColumn::make('employer.name')->label('Employer')->searchable(['first_name', 'last_name']),
                TextColumn::make('applications_count')->label('Applicants')->numeric(),
                TextColumn::make('status')->badge(),
                TextColumn::make('moderation_flags')->label('Flags')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('deadline_at')->label('Deadline')->date()->sortable(),
                TextColumn::make('submitted_at')->label('Submitted')->since()->sortable(),
            ])
            ->filters([
                Filter::make('waiting')
                    ->label('Waiting for review')
                    ->default()
                    ->query(fn (Builder $query) => $query->where('status', VacancyStatus::PendingReview)),
                SelectFilter::make('status')
                    ->options(collect(VacancyStatus::cases())->mapWithKeys(fn (VacancyStatus $s) => [$s->value => str($s->value)->replace('_', ' ')->ucfirst()->toString()])->all()),
                SelectFilter::make('employment_type')
                    ->options(collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $t) => [$t->value => str($t->value)->replace('_', ' ')->ucfirst()->toString()])->all()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('approve')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Vacancy $record) => $record->status === VacancyStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateVacancy $m, Vacancy $r, Admin $a) => $m->approve($r, $a), 'Vacancy published')),
                Action::make('reject')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Vacancy $record) => $record->status === VacancyStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateVacancy $m, Vacancy $r, Admin $a, array $data) => $m->reject($r, $a, $data['reason']), 'Vacancy rejected')),
                Action::make('hide')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Vacancy $record) => in_array($record->status, [VacancyStatus::Published, VacancyStatus::PendingReview], true))
                    ->action(self::moderate(fn (ModerateVacancy $m, Vacancy $r, Admin $a, array $data) => $m->hide($r, $a, $data['reason']), 'Vacancy hidden')),
                Action::make('restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()
                    ->visible(fn (Vacancy $record) => $record->status === VacancyStatus::Hidden)
                    ->action(self::moderate(fn (ModerateVacancy $m, Vacancy $r, Admin $a) => $m->restore($r, $a), 'Vacancy restored')),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ApplicationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageVacancies::route('/'),
            'view' => ViewVacancy::route('/{record}'),
        ];
    }

    private static function formatSalary(Vacancy $record): ?string
    {
        if ($record->salary_min_kobo === null && $record->salary_max_kobo === null) {
            return null;
        }
        $min = $record->salary_min_kobo !== null ? '₦'.number_format($record->salary_min_kobo / 100) : null;
        $max = $record->salary_max_kobo !== null ? '₦'.number_format($record->salary_max_kobo / 100) : null;
        if ($min && $max && $min !== $max) {
            return "$min – $max";
        }

        return $min ?? $max;
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('Reason (shown to the employer)')
            ->required()
            ->maxLength(500);
    }

    private static function moderate(Closure $decision, string $done): Closure
    {
        return function (Vacancy $record, array $data = []) use ($decision, $done): void {
            try {
                $decision(app(ModerateVacancy::class), $record, auth('admin')->user(), $data);
                Notification::make()->title($done)->success()->send();
            } catch (ApiException $e) {
                Notification::make()
                    ->title($e->errorCode === 'job_entitlement_required'
                        ? 'This employer no longer has an available job entitlement.'
                        : 'This vacancy changed meanwhile. Refresh and check it again.')
                    ->danger()
                    ->send();
            }
        };
    }
}
