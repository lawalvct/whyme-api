<?php

namespace App\Filament\Resources\Payouts;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Payouts\Pages\ListPayouts;
use App\Modules\Identity\Models\Admin;
use App\Modules\Payouts\Actions\ApproveRelease;
use App\Modules\Payouts\Actions\CheckPayout;
use App\Modules\Payouts\Actions\RetryPayout;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Platform\Exceptions\ApiException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Every payout to a seller (FIN05, FIN06): in progress, paid, and the ones finance must act on
 * (failed, short of funds, reversed, unclear). Retrying uses the same transfer reference,
 * so it can never pay twice.
 */
class PayoutResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'payouts.approve';

    protected static ?string $model = Payout::class;

    protected static ?string $navigationLabel = 'Payouts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpRight;

    protected static string|UnitEnum|null $navigationGroup = 'Money';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** Payouts finance must act on. */
    public static function getNavigationBadge(): ?string
    {
        $count = Payout::whereIn('state', [PayoutState::Failed, PayoutState::NeedsFunding, PayoutState::Reversed, PayoutState::ReconciliationRequired])->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order', 'seller', 'approver', 'secondApprover']))
            ->columns([
                TextColumn::make('id')->label('Reference')->copyable()->limit(12),
                TextColumn::make('order.number')
                    ->label('Order')
                    ->url(fn (Payout $record) => OrderResource::canViewAny() ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
                TextColumn::make('seller.name')->label('Seller')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('account')
                    ->label('To')
                    ->state(fn (Payout $record) => ($record->account_snapshot['bank_name'] ?? '').' ••'.($record->account_snapshot['account_last4'] ?? ''))
                    ->description(fn (Payout $record) => $record->account_snapshot['account_name'] ?? null),
                TextColumn::make('amount_kobo')->label('Amount')->money('NGN', divideBy: 100),
                TextColumn::make('state')
                    ->badge()
                    ->color(fn (Payout $record) => match ($record->state) {
                        PayoutState::Succeeded => 'success',
                        PayoutState::Failed, PayoutState::Reversed, PayoutState::ReconciliationRequired, PayoutState::NeedsFunding => 'danger',
                        PayoutState::Cancelled => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (Payout $record) => $record->failure_reason),
                TextColumn::make('fees_kobo')->label('Transfer fee')->money('NGN', divideBy: 100)->placeholder('-'),
                TextColumn::make('approver.name')
                    ->label('Approved by')
                    ->description(fn (Payout $record) => $record->secondApprover ? 'and '.$record->secondApprover->name : null),
                TextColumn::make('completed_at')->label('Paid')->dateTime('j M Y, H:i')->placeholder('-'),
            ])
            ->filters([
                Filter::make('needs_finance')
                    ->label('Needs finance')
                    ->query(fn (Builder $query) => $query->whereIn('state', [PayoutState::Failed, PayoutState::NeedsFunding, PayoutState::Reversed, PayoutState::ReconciliationRequired])),
                SelectFilter::make('state')
                    ->options(collect(PayoutState::cases())->mapWithKeys(fn (PayoutState $s) => [$s->value => $s->value])->all()),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check with Paystack')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (Payout $record) => in_array($record->state, [PayoutState::Processing, PayoutState::ReconciliationRequired, PayoutState::Succeeded], true))
                    ->action(function (Payout $record) {
                        $fresh = app(CheckPayout::class)->handle($record, 'staff');
                        Notification::make()->title('Payout: '.$fresh->state->value)->success()->send();
                    }),
                Action::make('retry')
                    ->label('Send again')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('warning')
                    ->visible(fn (Payout $record) => $record->state->canRetry())
                    ->requiresConfirmation()
                    ->modalDescription('Same transfer reference, so it can never pay twice. Fix the cause first (balance, transfer OTP, the seller\'s account).')
                    ->action(function (Payout $record) {
                        $fresh = app(RetryPayout::class)->handle($record, self::staff());
                        Notification::make()->title('Payout: '.$fresh->fresh()->state->value)->success()->send();
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('gray')
                    ->visible(fn (Payout $record) => in_array($record->state, [PayoutState::PendingApproval, PayoutState::Queued, PayoutState::Failed, PayoutState::NeedsFunding, PayoutState::Reversed], true))
                    ->modalDescription('Withdraws the release before any money left. The order goes back to the release queue.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(255)])
                    ->action(function (Payout $record, array $data) {
                        try {
                            app(ApproveRelease::class)->cancel($record, self::staff(), $data['reason']);
                            Notification::make()->title('Release cancelled')->success()->send();
                        } catch (ApiException $e) {
                            Notification::make()->title(__('errors.'.$e->errorCode))->danger()->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayouts::route('/'),
        ];
    }

    private static function staff(): Admin
    {
        /** @var Admin $admin */
        $admin = auth('admin')->user();

        return $admin;
    }
}
