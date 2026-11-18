<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Models\Admin;
use App\Modules\Platform\Support\Decisions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The owner's decisions (MON06): money rules, plan limits, support and app versions.
 * Super-admin only, because these change what everyone pays and receives. Changes apply
 * at once without a release, are audited one by one, and never rewrite orders already
 * placed (each order keeps the commission it was placed with).
 *
 * On/off features (protected checkout, auto-release…) are under Feature switches.
 */
class PlatformDecisions extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Platform decisions';

    protected static ?string $title = 'Platform decisions';

    protected static ?string $slug = 'platform-decisions';

    protected static ?int $navigationSort = -1;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->hasRole('super-admin');
    }

    public function mount(): void
    {
        $this->form->fill(app(Decisions::class)->current());
    }

    public function getSubheading(): ?string
    {
        return 'Decisions only the owner (super-admin) can change. They apply straight away and every change is recorded in the audit log. On/off features are under Feature switches.';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Money')
                    ->description('Commission, release approvals and payout safety (MON07, DEC09, DEC15, docs/01 §8.3).')
                    ->columns(2)
                    ->schema([
                        TextInput::make('commission_percent')
                            ->label('Commission on each sale (%)')
                            ->helperText('What WHY ME keeps from the seller\'s share. Applies to orders placed from now on; earlier orders keep theirs. 0 = none.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(50)
                            ->step(0.01)
                            ->suffix('%')
                            ->required(),
                        TextInput::make('second_approval_above_naira')
                            ->label('Second approver needed above (₦)')
                            ->helperText('Releases larger than this need a second person with high-value approval.')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('₦')
                            ->required(),
                        TextInput::make('daily_second_approval_above_naira')
                            ->label('Second approver needed above, per seller in 24 hours (₦)')
                            ->helperText('Counts all releases to one seller in any 24 hours, so splitting a deal into smaller orders cannot avoid the second approver.')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('₦')
                            ->required(),
                        TextInput::make('cooling_off_hours')
                            ->label('Wait after a seller changes bank account (hours)')
                            ->helperText('No payouts to a changed account until this has passed. Protects sellers if someone else changed it.')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(720)
                            ->required(),
                        TextInput::make('confirm_window_days')
                            ->label('Days the buyer has to confirm delivery')
                            ->helperText('After the seller says it was delivered, the buyer sees this deadline. When it passes with no confirmation and no reported problem, the order goes to the staff queue "Buyer has not responded". Nothing is released automatically (DEC07).')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(30)
                            ->required(),
                        Toggle::make('notification_sms')
                            ->label('Send text messages for essential notices')
                            ->helperText('New paid order (to the seller), "please confirm delivery" (to the buyer), and refund or payout problems. Each text costs money through Termii. Everything is in the in-app notifications either way, and people can turn texts off.'),
                        Toggle::make('require_verified_seller')
                            ->label('Release only to verified sellers')
                            ->helperText('Sellers whose documents WHY ME has verified (STA02). Turn off only while verification isn\'t running yet.'),
                    ]),
                Section::make('Free plan limits')
                    ->description('What sellers get on the free plans (PRD §12, DEC12).')
                    ->columns(2)
                    ->schema([
                        TextInput::make('listing_cap_product')->label('Active product listings')->integer()->minValue(0)->maxValue(1000)->required(),
                        TextInput::make('listing_cap_service')->label('Active service listings')->integer()->minValue(0)->maxValue(1000)->required(),
                        TextInput::make('listing_max_photos')->label('Photos per listing')->integer()->minValue(1)->maxValue(20)->required(),
                        TextInput::make('profile_max_photos')->label('Photos per business or provider page')->integer()->minValue(1)->maxValue(30)->required(),
                    ]),
                Section::make('Pro plans and digital feature prices')
                    ->description('Pro limits and website Plans & promotion prices (MON01–MON06, DEC10–DEC13). Earlier purchases keep the price they were bought with.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('listing_cap_pro_product')->label('Pro active product listings')->integer()->minValue(1)->maxValue(5000)->required(),
                        TextInput::make('listing_cap_pro_service')->label('Pro active service listings')->integer()->minValue(1)->maxValue(5000)->required(),
                        TextInput::make('listing_max_photos_pro')->label('Pro photos per listing')->integer()->minValue(1)->maxValue(30)->required(),
                        TextInput::make('profile_max_photos_pro')->label('Pro photos per business or provider page')->integer()->minValue(1)->maxValue(50)->required(),
                        TextInput::make('price_vendor_pro_naira')->label('Seller Pro 30 days (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                        TextInput::make('price_provider_pro_naira')->label('Service provider Pro 30 days (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                        TextInput::make('price_featured_7d_naira')->label('Featured listing 7 days (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                        TextInput::make('price_featured_30d_naira')->label('Featured listing 30 days (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                        TextInput::make('price_job_standard_naira')->label('Standard job post 30 days (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                        TextInput::make('price_job_featured_naira')->label('Featured job post 30 days total (₦)')->numeric()->minValue(0)->prefix('₦')->required(),
                    ]),
                Section::make('Support and apps')
                    ->columns(2)
                    ->schema([
                        TextInput::make('support_contact')
                            ->label('How users reach WHY ME support')
                            ->helperText('Shown in the apps (DEC22), e.g. a support email or WhatsApp Business number.')
                            ->maxLength(200)
                            ->columnSpanFull(),
                        TextInput::make('min_version_android')
                            ->label('Oldest Android app allowed')
                            ->helperText('Older apps are asked to update; their saved work is kept.')
                            ->regex('/^\d+\.\d+\.\d+$/')
                            ->required(),
                        TextInput::make('min_version_ios')
                            ->label('Oldest iOS app allowed')
                            ->regex('/^\d+\.\d+\.\d+$/')
                            ->required(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save decisions')->submit('save')->keyBindings(['mod+s']),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var Admin $owner */
        $owner = auth('admin')->user();
        $changed = app(Decisions::class)->save($this->form->getState(), $owner);

        Notification::make()
            ->title($changed === [] ? 'Nothing changed' : 'Saved '.count($changed).' '.(count($changed) === 1 ? 'decision' : 'decisions'))
            ->body($changed === [] ? null : implode(', ', $changed))
            ->success()
            ->send();
    }
}
