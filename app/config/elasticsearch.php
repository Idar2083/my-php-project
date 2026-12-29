<?php

declare(strict_types=1);

return [
    'host' => env('ELASTICSEARCH_HOST', 'http://elasticsearch:9200'),
    'username' => env('ELASTICSEARCH_USERNAME'),
    'user_password' => env('ELASTICSEARCH_USER_PASSWORD'),
    'api_key' => env('ELASTICSEARCH_API_KEY'),
    'index' => env('ELASTICSEARCH_PRODUCTS_INDEX', 'products-v1'),
    'write_alias' => env('ELASTICSEARCH_WRITE_ALIAS', 'products-write'),
    'search_fields' => ['name^3', 'description'],
];
