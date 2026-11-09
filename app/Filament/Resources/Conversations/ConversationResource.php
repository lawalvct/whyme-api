<?php

namespace App\Filament\Resources\Conversations;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Conversations\Pages\ListConversations;
use App\Filament\Resources\Conversations\Pages\ViewConversation;
use App\Filament\Resources\Conversations\RelationManagers\MessagesRelationManager;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Actions\ModerateConversation;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Services\ConversationPresenter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Private buyer–seller chats, for when staff need them: a report, a dispute,
 * abuse (COM*, SAF*). Needs `chats.review` (the super-admin has it; nobody
 * else by default). Opening a chat asks for a reason and is audited; so is
 * removing a message or closing a chat.
 */
class ConversationResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'chats.review';

    protected static ?string $model = Conversation::class;

    protected static ?string $modelLabel = 'chat';

    protected static ?string $navigationLabel = 'Chats';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('about')
                    ->label('About')
                    ->state(fn (Conversation $record) => self::subjectLabel($record)),
                TextEntry::make('buyer')
                    ->label('Buyer')
                    ->state(fn (Conversation $record) => self::person($record->buyer)),
                TextEntry::make('seller')
                    ->label('Seller')
                    ->state(fn (Conversation $record) => self::person($record->seller)),
                TextEntry::make('created_at')->label('Started')->dateTime(),
                TextEntry::make('last_message_at')->label('Last message')->dateTime()->placeholder('-'),
                TextEntry::make('closed_reason')
                    ->label('Closed by WHY ME')
                    ->badge()
                    ->color('danger')
                    ->visible(fn (Conversation $record) => $record->isClosed()),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_message_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['buyer', 'seller', 'subject'])
                ->withCount(['messages', 'messages as held_count' => fn (Builder $m) => $m->where('status', MessageStatus::Held)]))
            ->columns([
                TextColumn::make('about')
                    ->label('About')
                    ->state(fn (Conversation $record) => self::subjectLabel($record))
                    ->limit(50),
                TextColumn::make('buyer.name')->label('Buyer')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('seller.name')->label('Seller')->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('messages_count')->label('Messages'),
                TextColumn::make('held_count')
                    ->label('Held')
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'warning' : 'gray'),
                TextColumn::make('closed_at')
                    ->label('Closed')
                    ->since()
                    ->placeholder('Open')
                    ->color(fn ($state) => $state ? 'danger' : null),
                TextColumn::make('last_message_at')->label('Last message')->since()->sortable()->placeholder('-'),
            ])
            ->filters([
                TernaryFilter::make('closed')
                    ->label('Closed')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('closed_at'),
                        false: fn (Builder $query) => $query->whereNull('closed_at'),
                    ),
                Filter::make('has_held')
                    ->label('Has held messages')
                    ->query(fn (Builder $query) => $query->whereHas('messages', fn (Builder $m) => $m->where('status', MessageStatus::Held))),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Read')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading('Why are you reading this chat?')
                    ->modalDescription('Chats are private. Your name, the time and this reason are recorded in the audit log.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason')
                            ->placeholder('e.g. Buyer reported the seller asking for payment outside WHY ME')
                            ->required()
                            ->minLength(10)
                            ->maxLength(300),
                    ])
                    ->action(function (Conversation $record, array $data) {
                        app(ModerateConversation::class)->recordAccess($record, auth('admin')->user(), $data['reason']);
                        session()->put(ViewConversation::accessKey($record), $data['reason']);

                        return redirect(static::getUrl('view', ['record' => $record]));
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            MessagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConversations::route('/'),
            'view' => ViewConversation::route('/{record}'),
        ];
    }

    private static function subjectLabel(Conversation $conversation): string
    {
        $subject = (new ConversationPresenter)->subject($conversation);

        return ucfirst($subject['type']).': '.($subject['title'] !== '' ? $subject['title'] : '(deleted)');
    }

    private static function person(User $user): string
    {
        return "{$user->name} ({$user->phone})";
    }
}
