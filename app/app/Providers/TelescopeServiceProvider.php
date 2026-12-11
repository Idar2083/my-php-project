<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Catalog\Presentation\Controllers\ProductController;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\ServiceProvider;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

final class TelescopeServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        Telescope::filter($this->filterEntry(...));
        Telescope::filterBatch(
            static fn (Collection $entries): bool => $entries->contains(
                static fn (IncomingEntry $entry): bool => $entry->isRequest(),
            ),
        );
    }

    private function filterEntry(IncomingEntry $entry): bool
    {
        $request = request();

        if ($request->getRealMethod() !== 'GET'
            || !$request->isMethod('GET')
            || $request->path() !== 'api/products'
            || $request->route()?->getActionName() !== ProductController::class . '@index'
        ) {
            return false;
        }

        $content = match (true) {
            $entry->isRequest() => Arr::only($entry->content, [
                'method', 'controller_action', 'response_status', 'duration', 'memory',
            ]) + [
                'uri' => '/api/products',
                'headers' => [],
                'payload' => [],
                'session' => [],
                'response_headers' => [],
                'response' => null,
            ],
            $entry->isQuery() => Arr::only($entry->content, [
                'connection', 'driver', 'sql', 'time', 'slow', 'file', 'line', 'hash',
            ]) + ['bindings' => []],
            $entry->isException() => Arr::only($entry->content, ['class', 'file', 'line', 'trace']) + [
                'message' => 'Exception message omitted',
                'context' => null,
                'line_preview' => [],
            ],
            $entry->isCache() && $this->isCatalogCacheKey($entry->content['key'] ?? null)
                => Arr::only($entry->content, ['type', 'key', 'expiration']),
            default => null,
        };

        if ($content === null) {
            return false;
        }

        $entry->content = $content;
        $entry->user = null;
        $entry->tags = $entry->isSlowQuery() ? ['slow'] : [];

        return true;
    }

    private function isCatalogCacheKey(mixed $key): bool
    {
        return is_string($key)
            && ($key === 'products.version' || preg_match('/\Aproducts\.attributes\.v\d+\.page\.\d+\z/', $key) === 1);
    }
}
