<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Controllers;

use App\Modules\Order\Application\Services\YooKassaWebhookService;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

final class YooKassaWebhookController
{
    public function __invoke(Request $request, YooKassaWebhookService $webhook): Response
    {
        $body = json_decode($request->getContent(), true);
        $event = data_get($body, 'event');
        $id = data_get($body, 'object.id');

        if (
            !$request->isJson() || data_get($body, 'type') !== 'notification'
            || !is_string($event) || !is_string($id)
            || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id) !== 1
        ) {
            return response('', 400);
        }

        if (
            !in_array($event, ['payment.succeeded', 'payment.canceled', 'payment.waiting_for_capture'], true)
        ) {
            return response('', 200);
        }

        try {
            $webhook->handle($id, $event);
        } catch (TranslatableException|\PDOException) {
            Log::warning('YooKassa notification verification could not be completed.');

            return response('', 503);
        }

        return response('', 200);
    }
}
