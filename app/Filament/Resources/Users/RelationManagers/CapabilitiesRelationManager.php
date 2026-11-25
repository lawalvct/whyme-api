<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Users\UserResource;
use App\Modules\Identity\Actions\SetCapabilityVerification;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\UserCapability;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What the account can do (sell, offer services, hire, look for work) and whether WHY ME has
 * verified it. Staff with `verification.review` verify a seller, provider or employer after
 * checking them, which shows the badge and lets their money be released; or take it back.
 */
class CapabilitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'capabilities';

    protected static ?string $title = 'Selling, services and hiring';

    public static function label(Capability $capability): string
    {
        return match ($capability) {
            Capability::Vendor => 'Seller',
            Capability::Provider => 'Service provider',
            Capability::Employer => 'Employer',
            Capability::JobSeeker => 'Job seeker',
        };
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return UserResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(fn (UserCapability $record) => self::label($record->capability))
            ->columns([
                TextColumn::make('capability')->label('Role')->formatStateUsing(fn (Capability $state) => self::label($state)),
                TextColumn::make('status')->badge()->color(fn (UserCapability $record) => $record->status->value === 'active' ? 'success' : 'danger'),
                TextColumn::make('verification_state')
                    ->label('Verified by WHY ME')
                    ->badge()
                    ->formatStateUsing(fn (UserCapability $record) => $record->capability === Capability::JobSeeker ? 'Not needed' : match ($record->verification_state) {
                        VerificationState::Verified => 'Verified',
                        VerificationState::Pending => 'Waiting for review',
                        VerificationState::Rejected => 'Refused',
                        VerificationState::Unverified => 'Not verified',
                    })
                    ->color(fn (UserCapability $record) => match (true) {
                        $record->capability === Capability::JobSeeker => 'gray',
                        $record->verification_state === VerificationState::Verified => 'success',
                        default => 'warning',
                    })
                    ->description(fn (UserCapability $record) => match (true) {
                        $record->capability === Capability::JobSeeker => null,
                        $record->verification_state === VerificationState::Verified => 'Badge shown; money can be released.',
                        in_array($record->capability, [Capability::Vendor, Capability::Provider], true) => 'No badge; their money is held until verified.',
                        default => 'No verified badge on their jobs.',
                    }),
                TextColumn::make('activated_at')->label('Since')->dateTime('j M Y'),
            ])
            ->recordActions([
                Action::make('verify')
                    ->label('Verify')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->modalHeading(fn (UserCapability $record) => 'Verify this '.strtolower(self::label($record->capability)).'?')
                    ->modalDescription('They get the verified badge, and their money can be released once orders are confirmed. Only verify after checking who they are.')
                    ->schema([
                        Textarea::make('note')
                            ->label('What you checked (kept in the audit log, not shown to them)')
                            ->placeholder('E.g. Met at the shop on 20 Nov; CAC certificate RC 1234567 seen; ID matches the account name.')
                            ->required()
                            ->minLength(10)
                            ->maxLength(500),
                    ])
                    ->visible(fn (UserCapability $record) => $record->capability !== Capability::JobSeeker && $record->verification_state !== VerificationState::Verified && ! $this->getOwnerRecord()->trashed())
                    ->authorize(fn () => UserResource::staff()?->can('verification.review') ?? false)
                    ->action(function (UserCapability $record, array $data) {
                        app(SetCapabilityVerification::class)->handle($record, VerificationState::Verified, UserResource::staff(), $data['note']);
                        Notification::make()->title(self::label($record->capability).' verified')->success()->send();
                    }),
                Action::make('unverify')
                    ->label('Remove verification')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->modalDescription('The badge goes, and new releases of their money wait until they are verified again. Payouts already sent are not affected.')
                    ->schema([
                        Textarea::make('note')
                            ->label('Why (kept in the audit log, not shown to them)')
                            ->required()
                            ->minLength(10)
                            ->maxLength(500),
                    ])
                    ->visible(fn (UserCapability $record) => $record->capability !== Capability::JobSeeker && $record->verification_state === VerificationState::Verified)
                    ->authorize(fn () => UserResource::staff()?->can('verification.review') ?? false)
                    ->action(function (UserCapability $record, array $data) {
                        app(SetCapabilityVerification::class)->handle($record, VerificationState::Unverified, UserResource::staff(), $data['note']);
                        Notification::make()->title('Verification removed')->success()->send();
                    }),
            ]);
    }
}
