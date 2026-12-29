<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use Illuminate\Http\JsonResponse;

final class SearchUnavailable extends \RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Поиск временно недоступен.'], 503);
    }
}
