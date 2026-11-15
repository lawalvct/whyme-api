<?php

namespace App\Filament\Resources\ServiceRequests;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\ServiceRequests\Pages\ListServiceRequests;
use App\Filament\Resources\ServiceRequests\Pages\ViewServiceRequest;
use App\Filament\Resources\ServiceRequests\RelationManagers\EventsRelationManager;
use App\Filament\Resources\ServiceRequests\RelationManagers\QuotesRelationManager;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Requests\Actions\ReviewServiceRequest;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\ServiceRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Customer service requests for staff (REQ01–REQ03, SAF05).
 *
 * Read-only for support (`orders.view`); moderators (`moderation.review`) can also
 * deliver or refuse requests ContentGuard held for review.
 */
class ServiceRequestResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'orders.view';

    protected static ?string $model = ServiceRequest::class;

    protected static ?string $modelLabel = 'service request';

    protected static ?string $navigationLabel = 'Service requests';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static string|UnitEnum|null $navigationGroup = 'Marketplace';

    public static function canViewAny(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && ($admin->can('orders.view') || $admin->can('moderation.review'));
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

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
        $held = ServiceRequest::where('status', RequestStatus::Held)->count();

        return $held > 0 ? (string) $held : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make('Request')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('number')->copyable(),
                        TextEntry::make('title'),
                        TextEntry::make('customer')->state(fn (ServiceRequest $record) => self::person($record->customer)),
                        TextEntry::make('provider')->state(fn (ServiceRequest $record) => self::person($record->provider)),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('moderation_flags')->label('Why it was held')->badge()->color('warning')->placeholder('-'),
                        TextEntry::make('rejection_reason')->label('Reason given')->placeholder('-'),
                        TextEntry::make('version'),
                        TextEntry::make('client_created_at')->label('Created on device')->dateTime()->placeholder('-'),
                        TextEntry::make('submitted_at')->label('Received by server')->dateTime(),
                        TextEntry::make('accepted_at')->label('Accepted')->dateTime()->placeholder('-'),
                        TextEntry::make('completed_at')->label('Completed')->dateTime()->placeholder('-'),
                    ]),
                Section::make('Details')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('category_label')
                            ->label('Category')
                            ->state(fn (ServiceRequest $record) => $record->category?->label() ?? '-'),
                        TextEntry::make('location.name')->label('Area')->placeholder('-'),
                        TextEntry::make('preferred_date')->label('Preferred date')->date()->placeholder('-'),
                        TextEntry::make('preferred_time')->label('Preferred time')->badge()->placeholder('-'),
                        TextEntry::make('budget_min_kobo')->label('Min budget')->money('NGN', divideBy: 100)->placeholder('-'),
                        TextEntry::make('budget_max_kobo')->label('Max budget')->money('NGN', divideBy: 100)->placeholder('-'),
                        TextEntry::make('agreed_amount_kobo')->label('Agreed amount')->money('NGN', divideBy: 100)->placeholder('-'),
                        TextEntry::make('quote_accepted_at')->label('Quote accepted')->dateTime()->placeholder('-'),
                        TextEntry::make('order.number')->label('Protected order')->placeholder('-'),
                        TextEntry::make('order.funds_state')->label('Funds state')->badge()->color('info')->placeholder('-'),
                        TextEntry::make('agreed_scope')->label('Agreed scope')->columnSpanFull()->placeholder('-'),
                        TextEntry::make('description')->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'provider', 'location']))
            ->columns([
                TextColumn::make('number')->searchable()->copyable(),
                TextColumn::make('title')->limit(40)->searchable(),
                TextColumn::make('customer.name')->label('Customer')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('provider.name')->label('Provider')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('location.name')->label('Area'),
                TextColumn::make('agreed_amount_kobo')->label('Agreed')->money('NGN', divideBy: 100)->placeholder('-'),
                TextColumn::make('status')->badge(),
                TextColumn::make('moderation_flags')->label('Flags')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('submitted_at')->label('Submitted')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(RequestStatus::cases())->mapWithKeys(fn (RequestStatus $s) => [$s->value => $s->value])->all()),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Deliver')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('The provider will now see this request.')
                    ->visible(fn (ServiceRequest $record) => $record->status === RequestStatus::Held && self::canModerate())
                    ->action(function (ServiceRequest $record) {
                        /** @var Admin $admin */
                        $admin = auth('admin')->user();
                        app(ReviewServiceRequest::class)->approve($record, $admin);
                        Notification::make()->title('Request delivered to provider')->success()->send();
                    }),
                Action::make('reject')
                    ->label('Refuse')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (shown to the customer)')
                            ->default('Contact or payment details are not allowed in requests. Keep talking and paying on WHY ME.')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->visible(fn (ServiceRequest $record) => $record->status === RequestStatus::Held && self::canModerate())
                    ->action(function (ServiceRequest $record, array $data) {
                        /** @var Admin $admin */
                        $admin = auth('admin')->user();
                        app(ReviewServiceRequest::class)->reject($record, $admin, $data['reason']);
                        Notification::make()->title('Request refused')->success()->send();
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            QuotesRelationManager::class,
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceRequests::route('/'),
            'view' => ViewServiceRequest::route('/{record}'),
        ];
    }

    private static function canModerate(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->can('moderation.review');
    }

    private static function person(User $user): string
    {
        return "{$user->name} ({$user->phone})";
    }
}
