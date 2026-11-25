<?php

namespace App\Filament\Resources\ReleaseQueue;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReleaseQueue\Pages\ListReleases;
use App\Filament\Resources\Users\UserResource;
use App\Modules\Identity\Models\Admin;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Actions\ApproveRelease;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Services\PayoutBreakdown;
use App\Modules\Payouts\Services\ReleaseChecks;
use App\Modules\Platform\Exceptions\ApiException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * The release queue (docs/01 §8.3): orders whose buyer confirmed (or whose dispute WHY ME
 * decided) and whose money can go to the seller, plus large releases waiting for a second
 * approver. Sellers who asked to be paid ("Request payout") are marked. Every approval re-checks
 * everything under the order's lock, and its confirmation shows the breakdown: commission, the
 * Paystack fees WHY ME pays, and what the seller receives. Needs `payouts.approve`.
 */
class ReleaseQueueResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'payouts.approve';

    protected static ?string $model = Order::class;

    protected static ?string $slug = 'release-queue';

    protected static ?string $modelLabel = 'release';

    protected static ?string $navigationLabel = 'Release queue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Money';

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
        $count = static::getEloquentQuery()->count();

        return $count > 0 ? (string) $count : null;
    }

    /** Ready to release, or reserved by a release that waits for its second approval. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where(fn (Builder $q) => $q
            ->where('funds_state', FundsState::ReleaseEligible)
            ->orWhereIn('id', Payout::where('state', PayoutState::PendingApproval)->select('order_id')));
    }

    public static function table(Table $table): Table
    {
        $checks = app(ReleaseChecks::class);

        return $table
            ->defaultSort('updated_at')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['seller', 'buyer', 'latestPayout']))
            ->columns([
                TextColumn::make('number')
                    ->label('Order')
                    ->searchable()
                    ->url(fn (Order $record) => OrderResource::canViewAny() ? OrderResource::getUrl('view', ['record' => $record]) : null),
                TextColumn::make('title')->limit(30),
                // "seller not verified" is fixed on the seller's page: Verify, under Selling, services and hiring.
                TextColumn::make('seller.name')
                    ->label('Seller')
                    ->description(fn (Order $record) => $record->seller?->phone)
                    ->url(fn (Order $record) => $record->seller_id !== null && UserResource::canViewAny() ? UserResource::getUrl('view', ['record' => $record->seller_id]) : null),
                TextColumn::make('release')
                    ->label('To release')
                    ->state(fn (Order $record) => $checks->amount($record))
                    ->money('NGN', divideBy: 100),
                TextColumn::make('total_kobo')->label('Order total')->money('NGN', divideBy: 100),
                TextColumn::make('status')
                    ->label('Checks')
                    ->badge()
                    ->state(fn (Order $record) => self::status($record, $checks))
                    ->color(fn (string $state) => match (true) {
                        $state === 'Ready' => 'success',
                        str_starts_with($state, 'Needs second') => 'warning',
                        default => 'danger',
                    })
                    ->wrap(),
                TextColumn::make('requested')
                    ->label('Seller asked')
                    ->state(fn (Order $record) => self::request($record)?->requested_at)
                    ->since()
                    ->placeholder('No'),
                TextColumn::make('updated_at')->label('Confirmed')->since(),
            ])
            ->filters([
                Filter::make('requested')
                    ->label('Seller asked to be paid')
                    ->query(fn (Builder $query) => $query->whereIn('id', Payout::where('state', PayoutState::Requested)->select('order_id'))),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve release')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (Order $record) => $record->funds_state === FundsState::ReleaseEligible)
                    ->requiresConfirmation()
                    ->modalHeading(fn (Order $record) => 'Release '.self::naira($checks->amount($record)).' to '.$record->seller?->name.'?')
                    ->modalDescription(fn (Order $record) => self::breakdown($record))
                    ->action(fn (Order $record) => self::approve($record)),
                Action::make('decline')
                    ->label('Decline request')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('gray')
                    ->visible(fn (Order $record) => self::request($record) !== null)
                    ->modalDescription("The seller's request goes; the money stays held for the order and can still be released later.")
                    ->schema([Textarea::make('reason')->label('Reason (the seller sees this)')->required()->maxLength(255)])
                    ->action(function (Order $record, array $data) {
                        try {
                            app(ApproveRelease::class)->cancel(self::request($record), self::staff(), $data['reason']);
                            Notification::make()->title('Request declined')->success()->send();
                        } catch (ApiException $e) {
                            self::refused($e);
                        }
                    }),
                Action::make('second')
                    ->label('Second approval')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('warning')
                    ->visible(fn (Order $record) => self::pending($record) !== null && auth('admin')->user()?->can('payouts.approve_high'))
                    ->requiresConfirmation()
                    ->modalDescription('You must not be the person who gave the first approval.')
                    ->action(function (Order $record) {
                        try {
                            app(ApproveRelease::class)->approveSecond(self::pending($record), self::staff());
                            Notification::make()->title('Approved: the transfer is on its way')->success()->send();
                        } catch (ApiException $e) {
                            self::refused($e);
                        }
                    }),
                Action::make('cancel')
                    ->label('Cancel release')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('gray')
                    ->visible(fn (Order $record) => self::pending($record) !== null)
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(255)])
                    ->action(function (Order $record, array $data) {
                        app(ApproveRelease::class)->cancel(self::pending($record), self::staff(), $data['reason']);
                        Notification::make()->title('Release cancelled')->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('approveSelected')
                    ->label('Approve selected')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->requiresConfirmation()
                    ->modalDescription('Each order is checked again on its own; any that fail a check are skipped and listed.')
                    ->action(function (Collection $records) {
                        $done = 0;
                        $skipped = [];
                        foreach ($records as $order) {
                            try {
                                app(ApproveRelease::class)->approve($order, self::staff());
                                $done++;
                            } catch (ApiException $e) {
                                $skipped[] = $order->number.' ('.implode(', ', (array) ($e->data['checks'] ?? [$e->errorCode])).')';
                            }
                        }
                        Notification::make()
                            ->title("Approved $done")
                            ->body($skipped ? 'Skipped: '.implode('; ', $skipped) : null)
                            ->status($skipped ? 'warning' : 'success')
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReleases::route('/'),
        ];
    }

    private static function approve(Order $order): void
    {
        try {
            $payout = app(ApproveRelease::class)->approve($order, self::staff());
            Notification::make()
                ->title($payout->state === PayoutState::PendingApproval ? 'Approved: waiting for a second approver' : 'Approved: the transfer is on its way')
                ->success()
                ->send();
        } catch (ApiException $e) {
            self::refused($e);
        }
    }

    private static function refused(ApiException $e): void
    {
        $checks = (array) ($e->data['checks'] ?? []);
        Notification::make()
            ->title(__('errors.'.$e->errorCode))
            ->body($checks ? implode(', ', array_map(fn ($c) => self::label($c), $checks)) : null)
            ->danger()
            ->send();
    }

    private static function status(Order $order, ReleaseChecks $checks): string
    {
        if ($payout = self::pending($order)) {
            return 'Needs second approval (first: '.$payout->approver?->name.')';
        }
        $failures = $checks->failures($order);

        return $failures === [] ? 'Ready' : implode(', ', array_map(fn ($c) => self::label($c), $failures));
    }

    /** The seller's "Request payout", while staff haven't acted on it. */
    private static function request(Order $order): ?Payout
    {
        $payout = $order->relationLoaded('latestPayout') ? $order->latestPayout : $order->latestPayout()->first();

        return $payout?->state === PayoutState::Requested ? $payout : null;
    }

    /** The confirmation: what the seller receives, the commission, and the fees WHY ME pays. */
    private static function breakdown(Order $order): HtmlString
    {
        $b = app(PayoutBreakdown::class)->for($order);
        $rows = [
            ['Order total', self::naira($b['sale_kobo'])],
        ];
        if ($b['refunded_kobo'] > 0) {
            $rows[] = ['Refunded to the buyer', '−'.self::naira($b['refunded_kobo'])];
        }
        $rows[] = ['WHY ME commission ('.rtrim(rtrim(number_format($b['commission_bps'] / 100, 2), '0'), '.').'%)', '−'.self::naira($b['commission_kobo'])];
        $rows[] = ['<strong>Seller receives</strong>', '<strong>'.self::naira($b['you_receive_kobo']).'</strong>'];
        $bank = $b['bank'] === null ? 'no bank account' : e($b['bank']['bank_name'].' ••••'.$b['bank']['account_last4'].' ('.$b['bank']['account_name'].')');

        $html = '<table style="width:100%;text-align:left">';
        foreach ($rows as [$label, $value]) {
            $html .= '<tr><td>'.$label.'</td><td style="text-align:right">'.$value.'</td></tr>';
        }
        $html .= '</table>';
        $html .= '<p style="margin-top:.5rem">To '.$bank.'.</p>';
        $html .= '<p style="margin-top:.5rem">WHY ME pays Paystack, not the seller: checkout fee '.self::naira($b['processing_fee_kobo'])
            .', transfer fee about '.self::naira($b['transfer_fee_kobo']).'.</p>';
        if (self::request($order) !== null) {
            $html .= '<p style="margin-top:.5rem">The seller asked to be paid.</p>';
        }
        $short = app(ReleaseChecks::class)->fundingShortfall($order);
        if ($short > 0) {
            $html .= '<p style="margin-top:.5rem;font-weight:600">Not covered yet: WHY ME must top the gateway up by at least '.self::naira($short).' first (Money → Funding).</p>';
        }
        $checks = app(ReleaseChecks::class);
        $html .= '<p style="margin-top:.5rem">The checks run again now. Above '.self::naira($checks->secondApprovalAbove()).' for this order, or '
            .self::naira($checks->dailySecondApprovalAbove()).' to this seller in 24 hours, someone else with payouts.approve_high must approve too; otherwise the transfer goes out straight away.</p>';

        return new HtmlString($html);
    }

    private static function pending(Order $order): ?Payout
    {
        return Payout::where('order_id', $order->getKey())->where('state', PayoutState::PendingApproval)->with('approver')->first();
    }

    private static function label(string $check): string
    {
        return match ($check) {
            'not_release_eligible' => 'not eligible',
            'dispute_open' => 'problem reported',
            'refund_open' => 'refund in progress',
            'needs_staff' => 'flagged for staff',
            'seller_suspended' => 'seller suspended',
            'seller_not_verified' => 'seller not verified (open the seller to verify)',
            'no_payout_account' => 'no bank account',
            'payout_account_cooling_off' => 'bank account just changed',
            'nothing_to_release' => 'nothing to release',
            'funding_short' => 'WHY ME must top up the gateway first (Money → Funding)',
            default => $check,
        };
    }

    private static function naira(int $kobo): string
    {
        return '₦'.number_format($kobo / 100, $kobo % 100 === 0 ? 0 : 2);
    }

    private static function staff(): Admin
    {
        /** @var Admin $admin */
        $admin = auth('admin')->user();

        return $admin;
    }
}
