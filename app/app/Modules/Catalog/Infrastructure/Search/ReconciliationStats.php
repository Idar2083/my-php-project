<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

final class ReconciliationStats
{
    public int $checked = 0;

    public int $restored = 0;

    public int $deleted = 0;
}
