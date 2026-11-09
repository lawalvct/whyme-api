<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Models\Admin;
use App\Modules\Ledger\Actions\RecordTopUp;
use App\Modules\Ledger\Models\LedgerTransaction;
use App\Modules\Ledger\Services\FundingCover;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Platform\Exceptions\ApiException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Does the money at each gateway cover what WHY ME owes through it? (G06, DEC09)
 *
 * WHY ME pays Paystack's checkout and transfer fees, so the gateway holds less than WHY ME
 * owes buyers and sellers until WHY ME tops it up from its own money. Releases stop while
 * there's a shortfall, so a payout is never paid with other buyers' money. Viewing needs
 * `payouts.approve`; recording a top-up needs `payouts.approve_high`.
 */
class Funding extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Funding';

    protected static ?string $title = 'Funding';

    protected static ?string $slug = 'funding';

    public static function canAccess(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->can('payouts.approve');
    }

    public static function getNavigationBadge(): ?string
    {
        $cover = app(FundingCover::class);
        $short = collect($cover->gateways())->filter(fn (string $g) => $cover->for($g)['cover_kobo'] < 0)->count();

        return $short > 0 ? 'Top-up needed' : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function getSubheading(): ?string
    {
        return 'WHY ME pays Paystack\'s fees, so it tops each gateway up from its own money. Releases stop while a gateway is short, so no seller is paid with another buyer\'s money.';
    }

    public function content(Schema $schema): Schema
    {
        $cover = app(FundingCover::class);
        $sections = [];
        foreach ($cover->gateways() as $gateway) {
            $c = $cover->for($gateway);
            $sections[] = Section::make(ucfirst($gateway))
                ->description('From the ledger. "Check the gateway\'s balance" compares it with what the gateway reports.')
                ->columns(3)
                ->schema([
                    TextEntry::make($gateway.'_at')->label('Money at the gateway')->state(self::naira($c['at_gateway_kobo'])),
                    TextEntry::make($gateway.'_buyers')->label('Owed to buyers (held)')->state(self::naira($c['owed_buyers_kobo'])),
                    TextEntry::make($gateway.'_sellers')->label('Owed to sellers (released, not yet paid)')->state(self::naira($c['owed_sellers_kobo'])),
                    TextEntry::make($gateway.'_cover')
                        ->label($c['cover_kobo'] < 0 ? 'Shortfall: top up at least' : 'Covered, with to spare')
                        ->state(self::naira(abs($c['cover_kobo'])))
                        ->badge()
                        ->color($c['cover_kobo'] < 0 ? 'danger' : 'success'),
                    TextEntry::make($gateway.'_fees')->label('Fees WHY ME has paid')->state(self::naira($c['fees_kobo'])),
                    TextEntry::make($gateway.'_commission')->label('Commission earned')->state(self::naira($c['commission_kobo'])),
                    TextEntry::make($gateway.'_topups')->label('Top-ups recorded')->state(self::naira($c['top_ups_kobo'])),
                ]);
        }

        $recent = LedgerTransaction::where('kind', 'top_up')->latest('created_at')->limit(10)->get();
        $sections[] = Section::make('Latest top-ups')
            ->schema([
                TextEntry::make('top_ups')
                    ->hiddenLabel()
                    ->state($recent->isEmpty() ? ['None yet'] : $recent->map(fn (LedgerTransaction $t) => $t->created_at?->format('j M Y, H:i').' · '.$t->memo)->all())
                    ->listWithLineBreaks(),
            ]);

        return $schema->components($sections);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')
                ->label('Check the gateway\'s balance')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(function () {
                    $cover = app(FundingCover::class);
                    $lines = [];
                    foreach ($cover->gateways() as $gateway) {
                        $ledger = $cover->for($gateway)['at_gateway_kobo'];
                        try {
                            $live = app(Gateways::class)->gateway($gateway)->balance();
                            $lines[] = ucfirst($gateway).' says '.self::naira($live).'; the ledger says '.self::naira($ledger).'; difference '.self::naira($live - $ledger).'.';
                        } catch (GatewayUnavailable|\InvalidArgumentException) {
                            $lines[] = ucfirst($gateway).' couldn\'t be reached. Try again shortly.';
                        }
                    }
                    Notification::make()->title('Gateway balances')->body(implode(' ', $lines))->info()->persistent()->send();
                }),
            Action::make('topUp')
                ->label('Record top-up')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->visible(fn () => auth('admin')->user()?->can('payouts.approve_high'))
                ->modalDescription('Record WHY ME\'s own money that has arrived in the gateway balance. Check the gateway\'s dashboard first: a top-up recorded before the money arrives lets releases through that can\'t be paid.')
                ->schema([
                    Select::make('gateway')->options(fn () => collect(app(FundingCover::class)->gateways())->mapWithKeys(fn (string $g) => [$g => ucfirst($g)])->all())->default('paystack')->required(),
                    TextInput::make('amount_naira')->label('Amount (₦)')->numeric()->minValue(1)->required(),
                    TextInput::make('reference')->label('Bank or gateway reference')->required()->maxLength(80),
                    Textarea::make('note')->label('Note (optional)')->maxLength(200),
                ])
                ->requiresConfirmation()
                ->action(function (array $data) {
                    try {
                        app(RecordTopUp::class)->handle(
                            $data['gateway'],
                            (int) round(((float) $data['amount_naira']) * 100),
                            (string) $data['reference'],
                            ($data['note'] ?? '') !== '' ? $data['note'] : null,
                            self::staff(),
                        );
                        Notification::make()->title('Top-up recorded')->success()->send();
                    } catch (ApiException $e) {
                        Notification::make()->title(__('errors.'.$e->errorCode))->danger()->send();
                    }
                }),
        ];
    }

    private static function naira(int $kobo): string
    {
        return ($kobo < 0 ? '−' : '').'₦'.number_format(abs($kobo) / 100, abs($kobo) % 100 === 0 ? 0 : 2);
    }

    private static function staff(): Admin
    {
        /** @var Admin $admin */
        $admin = auth('admin')->user();

        return $admin;
    }
}
