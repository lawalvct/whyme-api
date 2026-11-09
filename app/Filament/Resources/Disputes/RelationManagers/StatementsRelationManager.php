<?php

namespace App\Filament\Resources\Disputes\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * What the buyer, the seller and staff wrote, oldest first. Both sides see all of it.
 */
class StatementsRelationManager extends RelationManager
{
    protected static string $relationship = 'statements';

    protected static ?string $title = 'Statements';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated([25, 50, 'all'])
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('j M Y, H:i'),
                TextColumn::make('author_type')
                    ->label('From')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'buyer' => 'info',
                        'seller' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('body')->label('Statement')->wrap(),
            ]);
    }
}
