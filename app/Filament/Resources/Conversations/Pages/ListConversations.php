<?php

namespace App\Filament\Resources\Conversations\Pages;

use App\Filament\Resources\Conversations\ConversationResource;
use Filament\Resources\Pages\ListRecords;

class ListConversations extends ListRecords
{
    protected static string $resource = ConversationResource::class;

    protected ?string $subheading = 'Private chats between buyers and sellers. Search by name or phone. Reading one asks for a reason and is recorded.';
}
