<?php

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Each signed-in user listens only on their own channel: "a message arrived" (MessageDelivered).
Broadcast::channel('users.{id}', fn (User $user, string $id) => $user->getKey() === $id);
