<?php declare(strict_types=1);

namespace TaxApiAliexpress\WordPress;

use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressOrder;

/**
 * Stefan 18.12.2026 «ja»: AliExpress orders over MCP, read only — what «Fetch this order» would bring, for several
 * order numbers at once, so an order can be checked without the inbox. It writes nothing and files no proposal. The
 * address is never read out: besides the read fields it names only the paths of the answer's fields, not their values.
 */
final class OrderAbility
{
    public const NAME = 'taxmod-aliexpress/order';
    public const MAX  = 20;

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('AliExpress order', 'taxapialiexpress'),
            'description'         => __('Reads AliExpress orders (order numbers of 14 to 20 digits, up to 20) from the AliExpress API, as «Fetch this order» in the inbox does: status, kind, order date, total and currency, shop, tracking numbers, shipping service and the items with quantity, unit price and product id, plus the paths (not the values) of every field the answer carries. Writes nothing. An order the API does not know answers its error.', 'taxapialiexpress'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'orders' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^\d{14,20}$'], 'minItems' => 1, 'maxItems' => self::MAX],
                ],
                'required'             => ['orders'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): mixed => $this->run(is_array($input) ? $input : []),
            // The same right as the tab and its grant.
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::CONFIGURE),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    public function run(array $input): array|\WP_Error
    {
        $connection = new Connection();

        if ($connection->app()->values() === null || ! $connection->isConnected()) {
            return new \WP_Error('taxapialiexpress_not_connected', Plugin::message($connection->app()->values() === null ? AliExpressApiError::noKey() : AliExpressApiError::notConnected()));
        }

        $client = new AliExpressClient($connection);
        $orders = [];

        foreach (array_slice(array_unique(array_map('strval', (array) ($input['orders'] ?? []))), 0, self::MAX) as $number) {
            $number = trim($number);

            if (! AliExpressOrder::isNumber($number)) {
                $orders[$number] = ['error' => __('An AliExpress order number has 14 to 20 digits.', 'taxapialiexpress')];
                continue;
            }

            try {
                $orders[$number] = $client->order($number)->summary();
            } catch (AliExpressApiError $e) {
                $orders[$number] = ['error' => Plugin::message($e)];
            }
        }

        return ['orders' => $orders];
    }
}
