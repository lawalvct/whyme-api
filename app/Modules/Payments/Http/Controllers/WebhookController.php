<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Actions\HandleWebhook;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Platform\Exceptions\ApiException;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController
{
    /**
     * Gateway webhooks. Server-to-server only, so not part of the app API docs.
     * A 200 tells the gateway to stop resending; a bad signature gets 401.
     */
    #[ExcludeRouteFromDocs]
    public function __invoke(Request $request, string $gateway, HandleWebhook $handle): JsonResponse
    {
        try {
            $handle->handle($gateway, $request);
        } catch (InvalidWebhook) {
            throw new ApiException('webhook_signature_invalid', 401);
        }

        return response()->json(['received' => true]);
    }
}
