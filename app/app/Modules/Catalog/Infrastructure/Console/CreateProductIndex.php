<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Console;

use App\Modules\Catalog\Infrastructure\Search\ProductIndex;
use Illuminate\Console\Command;

final class CreateProductIndex extends Command
{
    protected $signature = 'catalog:create-product-index';

    protected $description = 'Create or verify the Elasticsearch products index';

    public function handle(ProductIndex $index): int
    {
        $index->create(config()->string('elasticsearch.index'));
        $this->info('Products index is ready.');

        return self::SUCCESS;
    }
}
