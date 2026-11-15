<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\LedgerEntriesRelationManager;
use App\Filament\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\RefundsRelationManager;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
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
 * Protected orders for staff (OPS01): status, payments, ledger lines and history.
 * Read-only for now; refunds, disputes and the release queue add their own controlled
 * actions (never free editing of states or amounts). Needs `orders.view`.
 */
class OrderResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'orders.view';

    protected static ?string $model = Order::class;

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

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

    /** Orders waiting for staff (refund due, duplicate payment, stock short…), on the menu. */
    public static function getNavigationBadge(): ?string
    {
        $count = Order::whereNotNull('attention')->count();

        return $count > 0 ? (string) $count : null;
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
                Section::make('Order')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('number')->copyable(),
                        TextEntry::make('kind')->badge(),
                        TextEntry::make('serviceRequest.number')->label('Service request')->placeholder('-'),
                        TextEntry::make('title'),
                        TextEntry::make('buyer')->state(fn (Order $record) => self::person($record->buyer)),
                        TextEntry::make('seller')->state(fn (Order $record) => self::person($record->seller)),
                        TextEntry::make('fulfilment_state')->label('Fulfilment')->badge(),
                        TextEntry::make('funds_state')->label('Funds')->badge()->color('info'),
                        TextEntry::make('attention')->label('Needs staff')->badge()->color('warning')->placeholder('No'),
                        TextEntry::make('version'),
                        TextEntry::make('created_at')->label('Placed')->dateTime(),
                        TextEntry::make('paid_at')->label('Paid')->dateTime()->placeholder('-'),
                        TextEntry::make('cancelled_at')->label('Cancelled')->dateTime()->placeholder('-'),
                    ]),
                Section::make('Amounts')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('quantity'),
                        TextEntry::make('unit_price_kobo')->label('Unit price')->money('NGN', divideBy: 100),
                        TextEntry::make('subtotal_kobo')->label('Items')->money('NGN', divideBy: 100),
                        TextEntry::make('delivery_fee_kobo')->label('Delivery')->money('NGN', divideBy: 100),
                        TextEntry::make('buyer_fee_kobo')->label('Buyer fee')->money('NGN', divideBy: 100),
                        TextEntry::make('total_kobo')->label('Total paid')->money('NGN', divideBy: 100)->weight('bold'),
                        TextEntry::make('commission_kobo')->label('Commission')->money('NGN', divideBy: 100),
                        TextEntry::make('seller_net')->label('Seller is owed')->state(fn (Order $record) => $record->sellerNetKobo())->money('NGN', divideBy: 100),
                    ]),
                Section::make('Fulfilment')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextEntry::make('fulfilment_method')->label('Method'),
                        TextEntry::make('deliveryLocation.name')->label('Delivery area')->placeholder('-'),
                        TextEntry::make('delivery_address')
                            ->label('Address')
                            ->state(fn (Order $record) => $record->delivery_details['address'] ?? null)
                            ->placeholder('-'),
                        TextEntry::make('delivery_note')
                            ->label('Directions')
                            ->state(fn (Order $record) => $record->delivery_details['note'] ?? null)
                            ->placeholder('-'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['buyer', 'seller']))
            ->columns([
                TextColumn::make('number')->searchable()->copyable(),
                TextColumn::make('title')->limit(40)->searchable(),
                TextColumn::make('buyer.name')->label('Buyer')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('seller.name')->label('Seller')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('total_kobo')->label('Total')->money('NGN', divideBy: 100)->sortable(),
                TextColumn::make('fulfilment_state')->label('Fulfilment')->badge(),
                TextColumn::make('funds_state')->label('Funds')->badge()->color('info'),
                TextColumn::make('attention')->label('Needs staff')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('created_at')->label('Placed')->since()->sortable(),
            ])
            ->filters([
                Filter::make('needs_staff')
                    ->label('Needs staff')
                    ->query(fn (Builder $query) => $query->whereNotNull('attention')),
                SelectFilter::make('attention')
                    ->label('Why')
                    ->options([
                        'buyer_silent' => 'Buyer has not responded',
                        'refund_due' => 'Refund due',
                        'refund_failed' => 'Refund failed',
                        'refund_needs_details' => 'Refund needs bank details',
                        'duplicate_payment' => 'Paid twice',
                        'paid_after_cancel' => 'Paid after cancelling',
                        'stock_short' => 'Sold out after payment',
                        'payment_unresolved' => 'Payment still unresolved',
                        'payment_mismatch' => 'Paid amount does not match',
                        'payment_reversed' => 'Payment reversed',
                    ]),
                SelectFilter::make('fulfilment_state')
                    ->label('Fulfilment')
                    ->options(collect(FulfilmentState::cases())->mapWithKeys(fn (FulfilmentState $s) => [$s->value => $s->value])->all()),
                SelectFilter::make('funds_state')
                    ->label('Funds')
                    ->options(collect(FundsState::cases())->mapWithKeys(fn (FundsState $s) => [$s->value => $s->value])->all()),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            EventsRelationManager::class,
            PaymentsRelationManager::class,
            RefundsRelationManager::class,
            LedgerEntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }

    private static function person(User $user): string
    {
        return "{$user->name} ({$user->phone})";
    }
}
