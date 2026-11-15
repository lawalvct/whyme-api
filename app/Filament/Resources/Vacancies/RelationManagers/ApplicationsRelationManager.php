<?php

namespace App\Filament\Resources\Vacancies\RelationManagers;

use App\Modules\Jobs\Models\Application;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Read-only view of applications submitted to a vacancy (JOB03).
 */
class ApplicationsRelationManager extends RelationManager
{
    protected static string $relationship = 'applications';

    protected static ?string $title = 'Applications';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 'all'])
            ->modifyQueryUsing(fn ($query) => $query->with('applicant'))
            ->columns([
                TextColumn::make('number')
                    ->label('Number')
                    ->copyable(),
                TextColumn::make('applicant.name')
                    ->label('Applicant')
                    ->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('cv_title')
                    ->label('CV')
                    ->state(fn (Application $record) => is_array($record->cv_snapshot) ? ($record->cv_snapshot['title'] ?? '-') : '-'),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('moderation_flags')
                    ->label('Flags')
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('cover_note')
                    ->label('Cover note')
                    ->limit(60)
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('status_note')
                    ->label('Employer note')
                    ->limit(60)
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('submitted_at')
                    ->label('Submitted')
                    ->dateTime('j M Y, H:i'),
                TextColumn::make('decided_at')
                    ->label('Decided')
                    ->dateTime('j M Y, H:i')
                    ->placeholder('-'),
            ]);
    }
}
