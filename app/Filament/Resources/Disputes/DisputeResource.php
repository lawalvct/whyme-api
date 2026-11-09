<?php

namespace App\Filament\Resources\Disputes;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Disputes\Pages\ListDisputes;
use App\Filament\Resources\Disputes\Pages\ViewDispute;
use App\Filament\Resources\Disputes\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Disputes\RelationManagers\StatementsRelationManager;
use App\Filament\Resources\Orders\OrderResource;
use App\Modules\Disputes\Enums\DisputeCategory;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\User;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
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
 * Problems buyers reported on paid orders (DSP03, DSP04). While one is active the
 * order's money stays held. Staff with `disputes.resolve` take a case, ask for
 * evidence, and decide; every step is audited and both sides see the outcome.
 */
class DisputeResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'disputes.resolve';

    protected static ?string $model = Dispute::class;

    protected static ?string $navigationLabel = 'Disputes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Money';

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

    /** Active cases, on the menu. */
    public static function getNavigationBadge(): ?string
    {
        $count = Dispute::active()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make('Report')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('state')->badge()->color(fn (Dispute $record) => $record->state->isActive() ? 'warning' : 'gray'),
                        TextEntry::make('category')->badge(),
                        TextEntry::make('order.number')
                            ->label('Order')
                            ->url(fn (Dispute $record) => OrderResource::canViewAny() ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
                        TextEntry::make('amount_kobo')->label('Amount affected')->money('NGN', divideBy: 100),
                        TextEntry::make('order.total_kobo')->label('Order total')->money('NGN', divideBy: 100),
                        TextEntry::make('order.funds_state')->label('Order funds')->badge()->color('info'),
                        TextEntry::make('buyer')->state(fn (Dispute $record) => self::person($record->order->buyer)),
                        TextEntry::make('seller')->state(fn (Dispute $record) => self::person($record->order->seller)),
                        TextEntry::make('created_at')->label('Reported')->dateTime(),
                        TextEntry::make('assignee.name')->label('Handled by')->placeholder('Nobody yet'),
                        TextEntry::make('evidence_due_at')->label('Evidence due')->dateTime()->placeholder('-'),
                        TextEntry::make('description')->label("Buyer's report")->columnSpanFull(),
                    ]),
                Section::make('Outcome')
                    ->columns(2)
                    ->visible(fn (Dispute $record) => $record->outcome !== null)
                    ->schema([
                        TextEntry::make('outcome')->badge()->color('success'),
                        TextEntry::make('refund_kobo')->label('Refund')->money('NGN', divideBy: 100)->placeholder('-'),
                        TextEntry::make('resolved_at')->label('Decided')->dateTime(),
                        TextEntry::make('resolution_note')->label('Reason (shown to both)')->columnSpanFull()->placeholder('-'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order.buyer', 'order.seller', 'assignee']))
            ->columns([
                TextColumn::make('order.number')->label('Order')->searchable(),
                TextColumn::make('category')->badge(),
                TextColumn::make('order.buyer.name')->label('Buyer'),
                TextColumn::make('order.seller.name')->label('Seller'),
                TextColumn::make('amount_kobo')->label('Affected')->money('NGN', divideBy: 100),
                TextColumn::make('state')->badge()->color(fn (Dispute $record) => $record->state->isActive() ? 'warning' : 'gray'),
                TextColumn::make('assignee.name')->label('Handled by')->placeholder('-'),
                TextColumn::make('evidence_due_at')->label('Evidence due')->since()->placeholder('-'),
                TextColumn::make('created_at')->label('Reported')->since()->sortable(),
            ])
            ->filters([
                Filter::make('active')
                    ->label('Active')
                    ->default()
                    ->query(fn (Builder $query) => $query->whereNotNull('active_order_id')),
                Filter::make('mine')
                    ->label('Handled by me')
                    ->query(fn (Builder $query) => $query->where('assigned_to', auth('admin')->id())),
                SelectFilter::make('state')
                    ->options(collect(DisputeState::cases())->mapWithKeys(fn (DisputeState $s) => [$s->value => $s->value])->all()),
                SelectFilter::make('category')
                    ->options(collect(DisputeCategory::cases())->mapWithKeys(fn (DisputeCategory $c) => [$c->value => $c->value])->all()),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            StatementsRelationManager::class,
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDisputes::route('/'),
            'view' => ViewDispute::route('/{record}'),
        ];
    }

    private static function person(User $user): string
    {
        return "{$user->name} ({$user->phone})";
    }
}
