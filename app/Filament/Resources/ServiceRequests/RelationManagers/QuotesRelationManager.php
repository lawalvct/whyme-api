<?php

namespace App\Filament\Resources\ServiceRequests\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every quote version on a service request (ORD05), oldest first.
 */
class QuotesRelationManager extends RelationManager
{
    protected static string $relationship = 'quotes';

    protected static ?string $title = 'Quotes';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('version')
            ->paginated([25, 50, 'all'])
            ->columns([
                TextColumn::make('version')
                    ->label('Version')
                    ->formatStateUsing(fn ($state) => "v{$state}"),
                TextColumn::make('amount_kobo')
                    ->label('Amount')
                    ->money('NGN', divideBy: 100),
                TextColumn::make('estimated_days')
                    ->label('Est. days')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('scope')
                    ->label('Scope / details')
                    ->wrap(),
                TextColumn::make('rejection_note')
                    ->label('Customer note')
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('sent_at')
                    ->label('Sent')
                    ->dateTime('j M Y, H:i'),
                TextColumn::make('accepted_at')
                    ->label('Accepted')
                    ->dateTime('j M Y, H:i')
                    ->placeholder('-'),
            ]);
    }
}
