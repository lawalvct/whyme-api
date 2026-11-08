<?php

namespace App\Filament\Resources\Conversations\Pages;

use App\Filament\Resources\Conversations\ConversationResource;
use App\Modules\Messaging\Actions\ModerateConversation;
use App\Modules\Messaging\Models\Conversation;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * One chat, read by staff. Reachable only through "Read" on the list, which
 * records the reason: opening the address directly sends you back there.
 */
class ViewConversation extends ViewRecord
{
    protected static string $resource = ConversationResource::class;

    public static function accessKey(Conversation $conversation): string
    {
        return 'chat-access.'.$conversation->getKey();
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // The reason is used once: reloading the page means giving it again.
        if (session()->pull(self::accessKey($this->getRecord())) === null) {
            Notification::make()->title('Give a reason to read a chat: use "Read" on the list.')->warning()->send();
            $this->redirect(ConversationResource::getUrl('index'));
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('close')
                ->label('Close chat')
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('danger')
                ->modalDescription('Both people can still read it, but nobody can send. They see the reason you give.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Reason (shown to both people)')
                        ->default('Closed for breaking WHY ME chat rules. Contact WHY ME support if you need help.')
                        ->required()
                        ->maxLength(300),
                ])
                ->visible(fn (Conversation $record) => ! $record->isClosed())
                ->action(function (Conversation $record, array $data) {
                    app(ModerateConversation::class)->close($record, auth('admin')->user(), $data['reason']);
                    Notification::make()->title('Chat closed')->success()->send();
                }),
            Action::make('reopen')
                ->label('Reopen chat')
                ->icon(Heroicon::OutlinedLockOpen)
                ->requiresConfirmation()
                ->visible(fn (Conversation $record) => $record->isClosed())
                ->action(function (Conversation $record) {
                    app(ModerateConversation::class)->reopen($record, auth('admin')->user());
                    Notification::make()->title('Chat reopened')->success()->send();
                }),
        ];
    }
}
