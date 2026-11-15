<?php

namespace App\Filament\Resources\BillingPurchases;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\BillingPurchases\Pages\ListBillingPurchases;
use App\Filament\Resources\BillingPurchases\Pages\ViewBillingPurchase;
use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Enums\BillingSku;
use App\Modules\Monetisation\Models\BillingPurchase;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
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
 * Digital feature purchases (Pro subscriptions, Featured placements, and Job posts)
 * for staff in Admin → Money → Feature purchases (MON01–MON06, OPS01). Read-only.
 */
class BillingPurchaseResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'orders.view';

    protected static ?string $model = BillingPurchase::class;

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Feature purchases';

    protected static ?string $pluralModelLabel = 'Feature purchases';

    protected static ?string $modelLabel = 'Feature purchase';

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

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make('Feature purchase')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('number')->copyable(),
                        TextEntry::make('sku')->formatStateUsing(fn (?BillingSku $state) => $state?->value)->badge(),
                        TextEntry::make('kind')->badge(),
                        TextEntry::make('title'),
                        TextEntry::make('user')->label('Buyer')->state(fn (BillingPurchase $record) => self::person($record->user)),
                        TextEntry::make('term_days')->label('Term (days)'),
                        TextEntry::make('target_type')->label('Target type')->placeholder('-'),
                        TextEntry::make('target_id')->label('Target ID')->copyable()->placeholder('-'),
                    ]),
                Section::make('Payment and status')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('amount_kobo')->label('Amount')->state(fn (BillingPurchase $r) => self::naira($r->amount_kobo))->weight('bold'),
                        TextEntry::make('status')->badge()->color(fn (string $state) => match ($state) {
                            'paid' => 'success',
                            'awaiting_payment' => 'gray',
                            'cancelled' => 'danger',
                            default => 'warning',
                        }),
                        TextEntry::make('created_at')->label('Created')->dateTime(),
                        TextEntry::make('paid_at')->label('Paid')->dateTime()->placeholder('Not paid'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $q) => $q->with(['user']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->copyable(),
                TextColumn::make('title')->limit(40)->searchable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('user')
                    ->label('Buyer')
                    ->state(fn (BillingPurchase $r) => self::person($r->user))
                    ->searchable(query: fn (Builder $q, string $s) => $q->whereHas('user', fn (Builder $u) => self::searchPerson($u, $s))),
                TextColumn::make('amount_kobo')->label('Amount')->state(fn (BillingPurchase $r) => self::naira($r->amount_kobo)),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'paid' => 'success',
                    'awaiting_payment' => 'gray',
                    'cancelled' => 'danger',
                    default => 'warning',
                }),
                TextColumn::make('paid_at')->label('Paid')->since()->placeholder('Unpaid'),
            ])
            ->filters([
                SelectFilter::make('kind')->options([
                    'subscription' => 'Subscription',
                    'featured_placement' => 'Featured placement',
                    'job_post' => 'Job post',
                ]),
                SelectFilter::make('status')->options([
                    'awaiting_payment' => 'Awaiting payment',
                    'paid' => 'Paid',
                    'cancelled' => 'Cancelled',
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBillingPurchases::route('/'),
            'view' => ViewBillingPurchase::route('/{record}'),
        ];
    }

    public static function naira(?int $kobo): string
    {
        return $kobo === null ? '—' : '₦'.number_format($kobo / 100, $kobo % 100 === 0 ? 0 : 2);
    }

    private static function person(?User $user): string
    {
        return $user ? trim($user->displayName().' · '.$user->phone) : '—';
    }

    /**
     * @param  Builder<User>  $query
     */
    private static function searchPerson(Builder $query, string $search): void
    {
        $like = '%'.$search.'%';
        $query->where(fn (Builder $q) => $q
            ->where('phone', 'like', $like)
            ->orWhere('first_name', 'like', $like)
            ->orWhere('last_name', 'like', $like));
    }
}
