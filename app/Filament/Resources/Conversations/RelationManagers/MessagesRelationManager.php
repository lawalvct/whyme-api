<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Modules\Messaging\Actions\ModerateConversation;
use App\Modules\Messaging\Actions\ReviewMessage;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The whole conversation in order, including held, refused and removed
 * messages that one side never saw. Staff can decide held messages here and
 * take a delivered one down.
 */
class MessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'messages';

    protected static ?string $title = 'Messages';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        /** @var Conversation $conversation */
        $conversation = $this->getOwnerRecord();

        return $table
            ->defaultSort('created_at')
            ->paginated([50, 100, 'all'])
            ->modifyQueryUsing(fn (Builder $query) => $query->with('sender'))
            ->columns([
                TextColumn::make('created_at')->label('Sent')->dateTime('j M Y, H:i'),
                TextColumn::make('side')
                    ->label('From')
                    ->state(fn (Message $record) => $record->sender_id === $conversation->buyer_id ? 'Buyer' : 'Seller')
                    ->description(fn (Message $record) => $record->sender->name)
                    ->badge()
                    ->color(fn (string $state) => $state === 'Buyer' ? 'info' : 'success'),
                TextColumn::make('body')->label('Message')->wrap(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (Message $record) => match ($record->status) {
                        MessageStatus::Sent => 'success',
                        MessageStatus::Held => 'warning',
                        MessageStatus::Rejected, MessageStatus::Removed => 'danger',
                    }),
                TextColumn::make('moderation_reasons')->label('ContentGuard')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('staff_note')
                    ->label('Staff note')
                    ->state(fn (Message $record) => $record->removed_reason ?? $record->rejection_reason)
                    ->wrap()
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('deliver')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Message $record) => $record->status === MessageStatus::Held)
                    ->action(function (Message $record) {
                        app(ReviewMessage::class)->approve($record, auth('admin')->user());
                        Notification::make()->title('Message delivered')->success()->send();
                    }),
                Action::make('refuse')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (shown to the sender)')
                            ->default('Contact or payment details are not allowed in chat. Keep talking and paying on WHY ME.')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->visible(fn (Message $record) => $record->status === MessageStatus::Held)
                    ->action(function (Message $record, array $data) {
                        app(ReviewMessage::class)->reject($record, auth('admin')->user(), $data['reason']);
                        Notification::make()->title('Message refused')->success()->send();
                    }),
                Action::make('remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->modalDescription('Both people will see "This message was removed by WHY ME" instead of the text.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Internal note (staff only)')
                            ->placeholder('e.g. Shared a bank account number in words')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->visible(fn (Message $record) => $record->status === MessageStatus::Sent)
                    ->action(function (Message $record, array $data) {
                        app(ModerateConversation::class)->removeMessage($record, auth('admin')->user(), $data['reason']);
                        Notification::make()->title('Message removed')->success()->send();
                    }),
            ]);
    }
}
