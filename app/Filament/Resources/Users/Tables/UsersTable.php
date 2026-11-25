<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\Actions\UserStatusActions;
use App\Filament\Resources\Users\RelationManagers\CapabilitiesRelationManager;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('capabilities'))
            ->columns([
                TextColumn::make('name')
                    ->searchable(['first_name', 'last_name']),
                TextColumn::make('phone')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (UserStatus $state): string => $state === UserStatus::Active ? 'success' : 'danger'),
                TextColumn::make('roles')
                    ->label('Sells / hires')
                    ->badge()
                    ->state(fn (User $record): array => $record->capabilities
                        ->reject(fn (UserCapability $c) => $c->capability === Capability::JobSeeker)
                        ->map(fn (UserCapability $c) => CapabilitiesRelationManager::label($c->capability).($c->verification_state === VerificationState::Verified ? ' ✓' : ''))
                        ->values()
                        ->all())
                    ->color(fn (string $state): string => str_ends_with($state, '✓') ? 'success' : 'warning')
                    ->tooltip('✓ = verified by WHY ME')
                    ->placeholder('-'),
                TextColumn::make('locale')
                    ->label('Language'),
                TextColumn::make('last_login_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Joined')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        UserStatus::Active->value => 'Active',
                        UserStatus::Suspended->value => 'Suspended',
                    ]),
                Filter::make('not_verified')
                    ->label('Sellers, providers or employers not verified yet')
                    ->query(fn ($query) => $query->whereHas('capabilities', fn ($c) => $c
                        ->whereIn('capability', [Capability::Vendor, Capability::Provider, Capability::Employer])
                        ->where('verification_state', '!=', VerificationState::Verified))),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                ...UserStatusActions::make(),
            ]);
    }
}
