<?php declare(strict_types=1);

namespace TaxApiAliexpress\Core;

/**
 * Stefan 18.12. «AliExpress-API komplett umsetzen, inkl. automatisch bestellen aus Einkaufsliste»: an order placed at
 * AliExpress for the dropshipper account (`aliexpress.ds.order.create`) — the rows of a shopping list, the delivery address
 * kept in the module's settings. Only on his click: the purchasing page asks first with a dry run that shows what would be
 * sent, and the order is placed unpaid unless the setting «pay at once» is on (he pays in the AliExpress app).
 *
 * A row's number is the product id, or `product id#sku attribute` for one variant of a product with several.
 *
 * @see https://openservice.aliexpress.com/doc/api.htm#/api?cid=21038&path=aliexpress.ds.order.create
 */
final class AliExpressDropOrder
{
    public const API = 'aliexpress.ds.order.create';

    /** The address fields the platform needs; the rest is optional. */
    public const ADDRESS = ['contact_person', 'address', 'city', 'zip', 'country', 'phone_country', 'mobile_no'];

    /** All address fields kept in the settings, in the platform's names. */
    public const ADDRESS_FIELDS = ['contact_person', 'address', 'address2', 'city', 'province', 'zip', 'country', 'phone_country', 'mobile_no'];

    /**
     * @param list<array{number: string, quantity: float|int|string}> $rows
     * @return list<array{product_id: string, product_count: int, sku_attr?: string}>
     */
    public static function items(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            [$product, $sku] = array_pad(explode('#', trim((string) ($row['number'] ?? '')), 2), 2, '');
            $count           = (int) ceil((float) ($row['quantity'] ?? 0));

            if (preg_match('/^\d{6,20}$/', $product) !== 1 || $count < 1) {
                throw AliExpressApiError::refused(sprintf('not an AliExpress product id: «%s»', (string) ($row['number'] ?? '')));
            }

            $items[] = ['product_id' => $product, 'product_count' => $count] + (trim($sku) === '' ? [] : ['sku_attr' => trim($sku)]);
        }

        if ($items === []) {
            throw AliExpressApiError::refused('nothing to order');
        }

        return $items;
    }

    /**
     * The address as the platform wants it; a missing required field is refused before anything is sent.
     *
     * @param array<string, mixed> $address
     * @return array<string, string>
     */
    public static function address(array $address): array
    {
        $out = [];

        foreach (self::ADDRESS_FIELDS as $field) {
            $value = trim((string) ($address[$field] ?? ''));

            if ($value !== '') {
                $out[$field] = $value;
            }
        }

        $missing = array_values(array_diff(self::ADDRESS, array_keys($out)));

        if ($missing !== []) {
            throw AliExpressApiError::refused('delivery address incomplete: ' . implode(', ', $missing));
        }

        $out['country'] = strtoupper($out['country']);

        return $out;
    }

    /**
     * The call's parameters: the order (address, items, our own reference) and whether to pay at once.
     *
     * @param list<array{number: string, quantity: float|int|string}> $rows
     * @param array<string, mixed>                                     $address
     * @return array<string, string>
     */
    public static function parameters(array $rows, array $address, string $reference, bool $pay): array
    {
        return [
            'param_place_order_request4_open_api_d_t_o' => (string) json_encode([
                'out_order_id'      => $reference,
                'logistics_address' => self::address($address),
                'product_items'     => self::items($rows),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ds_extend_request' => (string) json_encode(['payment' => ['pay_currency' => 'EUR', 'try_to_pay' => $pay ? 'true' : 'false']]),
        ];
    }

    /**
     * The order numbers of the answer; a refusal names the platform's reason.
     *
     * @param array<string, mixed> $answer
     * @return list<string>
     */
    public static function numbers(array $answer): array
    {
        $body   = is_array($answer['aliexpress_ds_order_create_response'] ?? null) ? $answer['aliexpress_ds_order_create_response'] : $answer;
        $result = is_array($body['result'] ?? null) ? $body['result'] : [];

        if (! in_array($result['is_success'] ?? false, [true, 'true', 1, '1'], true)) {
            throw AliExpressApiError::refused(trim((string) ($result['error_msg'] ?? $result['error_code'] ?? AliExpressApi::errorText($answer) ?? 'order not placed')));
        }

        $list = $result['order_list']['number'] ?? $result['order_list'] ?? [];
        $out  = [];

        foreach (is_array($list) ? $list : [$list] as $number) {
            if (is_scalar($number) && trim((string) $number) !== '') {
                $out[] = trim((string) $number);
            }
        }

        return $out;
    }
}
