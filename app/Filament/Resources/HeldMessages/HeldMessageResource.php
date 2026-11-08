<?php

namespace App\Filament\Resources\HeldMessages;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\HeldMessages\Pages\ManageHeldMessages;
use App\Modules\Messaging\Actions\ReviewMessage;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Message;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Chat messages ContentGuard wasn't sure about (COM*, SAF05). Only the sender
 * sees them until a moderator delivers them or refuses them with a reason the
 * sender sees. Every decision is audited.
 */
class HeldMessageResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'moderation.review';

    protected static ?string $model = Message::class;

    protected static ?string $modelLabel = 'held message';

    protected static ?string $navigationLabel = 'Held messages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $held = Message::where('status', MessageStatus::Held)->count();

        return $held > 0 ? (string) $held : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['sender', 'conversation']))
            ->columns([
                TextColumn::make('body')->label('Message')->wrap()->limit(300),
                TextColumn::make('moderation_reasons')->label('Why it was held')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('sender.name')->label('From')->searchable(['first_name', 'last_name']),
                TextColumn::make('conversation.subject_type')->label('About')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('rejection_reason')->label('Reason given')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Sent')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        MessageStatus::Held->value => 'Held',
                        MessageStatus::Rejected->value => 'Rejected',
                        MessageStatus::Sent->value => 'Delivered',
                    ])
                    ->default(MessageStatus::Held->value),
            ])
            ->recordActions([
                Action::make('deliver')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('The other person will see this message.')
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
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHeldMessages::route('/'),
        ];
    }
}
