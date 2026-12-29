<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Exception\ClientResponseException;

final readonly class ProductIndex
{
    public function __construct(private Client $client)
    {
    }

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        $text = [
            'type' => 'text',
            'analyzer' => 'russian',
            'fields' => [
                'normalized' => ['type' => 'keyword', 'normalizer' => 'lowercase', 'ignore_above' => 256],
                'partial' => ['type' => 'text', 'analyzer' => 'product_partial', 'search_analyzer' => 'product_words'],
                'fuzzy' => ['type' => 'text', 'analyzer' => 'product_words'],
            ],
        ];

        return [
            'settings' => [
                'number_of_shards' => '1',
                'number_of_replicas' => '0',
                'max_ngram_diff' => '18',
                'analysis' => [
                    'filter' => ['product_grams' => ['type' => 'ngram', 'min_gram' => '2', 'max_gram' => '20']],
                    'analyzer' => [
                        'product_partial' => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'product_grams']],
                        'product_words' => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase']],
                    ],
                ],
            ],
            'mappings' => [
                'dynamic' => 'strict',
                'properties' => [
                    'id' => ['type' => 'long'],
                    'name' => $text,
                    'description' => $text,
                    'category' => ['type' => 'keyword'],
                    'price' => ['type' => 'integer'], // Raw PostgreSQL value in kopecks.
                    'weight' => ['type' => 'scaled_float', 'scaling_factor' => 1_000.0],
                    'weight_g' => ['type' => 'integer'],
                    'volume_ml' => ['type' => 'integer'],
                    'created_at' => ['type' => 'date'],
                    'updated_at' => ['type' => 'date'],
                ],
            ],
        ];
    }

    public function create(string $index): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,254}$/D', $index)) {
            throw new \RuntimeException('Expected a concrete products index name.');
        }

        $definition = self::definition();
        try {
            $this->client->indices()->create(['index' => $index, 'body' => $definition])->asArray();
        } catch (ClientResponseException $exception) {
            $error = json_decode((string) $exception->getResponse()->getBody(), true);
            if (($error['error']['type'] ?? null) !== 'resource_already_exists_exception') {
                throw $exception;
            }
        }

        $this->verify($index);
    }

    public function verify(string $index): void
    {
        $definition = self::definition();
        $actual = $this->client->indices()->get(['index' => $index])->asArray()[$index] ?? [];
        $settings = $actual['settings']['index'] ?? [];
        if (self::ordered($actual['mappings'] ?? []) !== self::ordered($definition['mappings'])
            || self::ordered(array_intersect_key($settings, $definition['settings'])) !== self::ordered($definition['settings'])) {
            throw new \RuntimeException('Products index settings or mapping differ.');
        }
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function ordered(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $entry) {
            if (is_array($entry)) {
                $value[$key] = self::ordered($entry);
            }
        }

        return $value;
    }
}
