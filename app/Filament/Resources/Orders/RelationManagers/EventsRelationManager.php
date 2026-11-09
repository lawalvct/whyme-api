<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every state change on the order, oldest first: who, from what, to what, and why.
 */
class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'History';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated([25, 50, 'all'])
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('j M Y, H:i:s'),
                TextColumn::make('domain')->badge(),
                TextColumn::make('from_state')->label('From')->placeholder('-'),
                TextColumn::make('to_state')->label('To')->badge()->color('success'),
                TextColumn::make('actor_type')->label('By'),
                TextColumn::make('reason')->label('Reason or note')->wrap()->placeholder('-'),
            ]);
    }
}
