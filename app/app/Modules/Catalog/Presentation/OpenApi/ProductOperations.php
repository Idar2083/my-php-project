<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Get(
    path: '/api/products',
    operationId: 'listProducts',
    description: 'Returns 30 products per page. Default ordering is by relevance for search and by ID when the search query is empty. The total counts all matches. Up to 333 pages are accessible.',
    summary: 'List products',
    security: [],
    tags: ['Catalog'],
    parameters: [
        new OA\Parameter(
            name: 'page',
            description: 'Page number. Defaults to 1.',
            in: 'query',
            required: false,
            schema: new OA\Schema(type: 'integer', default: 1, maximum: 333, minimum: 1),
            example: 1,
        ),
        new OA\Parameter(name: 'q', description: 'Search name and description using up to eight whitespace-separated terms. An empty query lists the SQL catalog.', in: 'query', schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 2)),
        new OA\Parameter(name: 'category', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pizza', 'drink', 'snack', 'dessert'])),
        new OA\Parameter(name: 'sort', in: 'query', schema: new OA\Schema(type: 'string', enum: ['default', 'price-asc', 'price-desc'])),
    ],
    responses: [
        new OA\Response(
            response: 200,
            description: 'Paginated products, including an empty catalog or a page beyond the last page.',
            content: new OA\JsonContent(
                ref: '#/components/schemas/ProductPage',
                examples: [
                    new OA\Examples(
                        example: 'singleProduct',
                        summary: 'First page with one product',
                        description: 'Pagination URLs are shown without the dynamic request origin; the API returns absolute URLs.',
                        value: [
                            'data' => [[
                                'id' => 1,
                                'name' => 'Pepperoni',
                                'price' => 500,
                                'category' => 'pizza',
                                'description' => 'Test product',
                                'weight' => '0.550',
                                'weight_g' => null,
                                'volume_ml' => null,
                                'image_url' => null,
                            ]],
                            'links' => [
                                'first' => '/api/products?page=1',
                                'last' => '/api/products?page=1',
                                'prev' => null,
                                'next' => null,
                            ],
                            'meta' => [
                                'current_page' => 1,
                                'from' => 1,
                                'last_page' => 1,
                                'links' => [
                                    ['url' => null, 'label' => '&laquo; Previous', 'page' => null, 'active' => false],
                                    ['url' => '/api/products?page=1', 'label' => '1', 'page' => 1, 'active' => true],
                                    ['url' => null, 'label' => 'Next &raquo;', 'page' => null, 'active' => false],
                                ],
                                'path' => '/api/products',
                                'per_page' => 30,
                                'to' => 1,
                                'total' => 1,
                            ],
                        ],
                    ),
                    new OA\Examples(
                        example: 'emptyCatalog',
                        summary: 'Empty catalog',
                        description: 'Pagination URLs are shown without the dynamic request origin; the API returns absolute URLs.',
                        value: [
                            'data' => [],
                            'links' => [
                                'first' => '/api/products?page=1',
                                'last' => '/api/products?page=1',
                                'prev' => null,
                                'next' => null,
                            ],
                            'meta' => [
                                'current_page' => 1,
                                'from' => null,
                                'last_page' => 1,
                                'links' => [
                                    ['url' => null, 'label' => '&laquo; Previous', 'page' => null, 'active' => false],
                                    ['url' => '/api/products?page=1', 'label' => '1', 'page' => 1, 'active' => true],
                                    ['url' => null, 'label' => 'Next &raquo;', 'page' => null, 'active' => false],
                                ],
                                'path' => '/api/products',
                                'per_page' => 30,
                                'to' => null,
                                'total' => 0,
                            ],
                        ],
                    ),
                ],
            ),
        ),
        new OA\Response(response: 422, description: 'Invalid search or pagination parameters.'),
        new OA\Response(response: 503, description: 'Product search temporarily unavailable.'),
    ],
)]
#[OA\Get(
    path: '/api/products/{product}/image/{version}',
    operationId: 'getProductImage',
    tags: ['Catalog'],
    parameters: [
        new OA\Parameter(name: 'product', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
        new OA\Parameter(name: 'version', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[a-f0-9]{16}$')),
    ],
    responses: [
        new OA\Response(response: 200, description: 'Product image.', content: [
            new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
            new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
            new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
        ]),
        new OA\Response(response: 404, description: 'Product, version or image is missing.'),
        new OA\Response(response: 503, description: 'Storage read failed.'),
    ],
)]
final class ProductOperations
{
}
