<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Modules\Ledger\Models\LedgerEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The ledger lines for this order (FIN02): debits positive, credits negative.
 * Append-only; a correction appears as a new, reversing transaction.
 */
class LedgerEntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'ledgerEntries';

    protected static ?string $title = 'Ledger';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('transaction'))
            ->columns([
                TextColumn::make('created_at')->label('Posted')->dateTime('j M Y, H:i'),
                TextColumn::make('transaction.kind')->label('Transaction')->badge(),
                TextColumn::make('account'),
                TextColumn::make('debit')
                    ->state(fn (LedgerEntry $record) => $record->amount_kobo > 0 ? $record->amount_kobo : null)
                    ->money('NGN', divideBy: 100)
                    ->placeholder(''),
                TextColumn::make('credit')
                    ->state(fn (LedgerEntry $record) => $record->amount_kobo < 0 ? -$record->amount_kobo : null)
                    ->money('NGN', divideBy: 100)
                    ->placeholder(''),
                TextColumn::make('transaction.memo')->label('Memo')->wrap(),
            ]);
    }
}
