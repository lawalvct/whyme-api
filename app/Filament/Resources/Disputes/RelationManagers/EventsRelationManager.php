<?php

namespace App\Filament\Resources\Disputes\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every state change on the case: who, from what, to what, and why.
 */
class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'History';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('j M Y, H:i:s'),
                TextColumn::make('from_state')->label('From')->placeholder('-'),
                TextColumn::make('to_state')->label('To')->badge(),
                TextColumn::make('actor_type')->label('By'),
                TextColumn::make('reason')->label('Reason')->wrap()->placeholder('-'),
            ]);
    }
}
