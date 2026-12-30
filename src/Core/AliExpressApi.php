<?php declare(strict_types=1);

namespace TaxApiAliexpress\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * The AliExpress Open Platform for dropshippers: an app (app key + app secret) that the buyer account grants access by
 * OAuth (code → access token + refresh token), signed calls (HMAC-SHA256 over the sorted parameters, for system calls with
 * the path in front), and the two reads the purchasing page needs: a word search (`aliexpress.ds.text.search`) and one
 * product with its variants (`aliexpress.ds.product.get`), read into offers for the filter `taxmod_supplier_offers`
 * (D-1027 E6). Nothing here orders: Stefan sends orders himself (Einkauf rule 06./12.12.).
 *
 * ```mermaid
 * flowchart LR
 *   A["oauth/authorize"] --> C["code"] --> T["/auth/token/create"] --> K["access + refresh token"]
 *   K --> S["ds.text.search (words)"] --> O["Angebote"]
 *   K --> P["ds.product.get (product id)"] --> O
 * ```
 *
 * The answer fields are read with their documented names and the camel-case names the search uses; an answer that
 * carries neither gives no offer rather than a wrong one.
 *
 * @see https://openservice.aliexpress.com/doc/doc.htm
 */
final class AliExpressApi
{
    public const MERCHANT  = 'AliExpress';
    public const BASE      = 'https://api-sg.aliexpress.com';
    public const SYNC      = '/sync';
    public const REST      = '/rest';
    public const AUTHORIZE = '/oauth/authorize';
    public const CREATE    = '/auth/token/create';
    public const REFRESH   = '/auth/token/refresh';
    public const SEARCH    = 'aliexpress.ds.text.search';
    public const PRODUCT   = 'aliexpress.ds.product.get';

    /** Offers per search; the purchasing page shows the cheapest few anyway. */
    private const RECORDS = 10;

    /** Germany, euro, German texts: what the purchasing page compares (D-064 keeps the currency as AliExpress says it). */
    private const COUNTRY  = 'DE';
    private const CURRENCY = 'EUR';
    private const LANGUAGE = 'DE';

    /**
     * The signature: the parameters sorted by name, each name followed by its value, the API path in front for system
     * calls (those with a «/»), HMAC-SHA256 with the app secret, upper-case hex.
     *
     * @param array<string, string> $parameters all parameters but `sign`
     */
    public static function sign(string $api, array $parameters, #[\SensitiveParameter] string $secret): string
    {
        unset($parameters['sign']);
        ksort($parameters, SORT_STRING);
        $text = str_contains($api, '/') ? $api : '';

        foreach ($parameters as $name => $value) {
            if ($value !== '') {
                $text .= $name . $value;
            }
        }

        return strtoupper(hash_hmac('sha256', $text, $secret));
    }

    /**
     * The complete, signed parameters of a call.
     *
     * @param array<string, string> $parameters the call's own parameters
     * @param int                   $millis     milliseconds since 1970 (the platform wants them so)
     * @return array<string, string>
     */
    public static function signed(string $api, array $parameters, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $secret, int $millis, #[\SensitiveParameter] string $session = ''): array
    {
        $all = ['app_key' => $key, 'sign_method' => 'sha256', 'timestamp' => (string) $millis, 'format' => 'json', 'v' => '2.0'] + $parameters;

        if (! str_contains($api, '/')) {
            $all['method'] = $api;
        }

        if ($session !== '') {
            $all['session'] = $session;
        }

        $all['sign'] = self::sign($api, $all, $secret);

        return $all;
    }

    /** Where a call is sent: business calls to /sync, system calls (token) under /rest. */
    public static function url(string $api): string
    {
        return self::BASE . (str_contains($api, '/') ? self::REST . $api : self::SYNC);
    }

    /** The page on which the account owner grants the app access; AliExpress comes back to `$back` with `code` and `state`. */
    public static function authorizeUrl(#[\SensitiveParameter] string $key, string $back, string $state): string
    {
        return self::BASE . self::AUTHORIZE . '?' . http_build_query(['response_type' => 'code', 'force_auth' => 'true', 'redirect_uri' => $back, 'state' => $state, 'client_id' => $key], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The tokens of a /auth/token/create or /auth/token/refresh answer, with their ends as Unix times.
     *
     * @param array<string, mixed> $answer
     * @return array{access: string, refresh: string, access_ends: int, refresh_ends: int, account: string}
     */
    public static function tokens(array $answer, int $now): array
    {
        $access = trim((string) ($answer['access_token'] ?? ''));

        if ($access === '' || (string) ($answer['code'] ?? '0') !== '0') {
            throw AliExpressApiError::refused(self::errorText($answer) ?? 'no access token');
        }

        $ends = static function (string $at, string $in, int $fallback) use ($answer, $now): int {
            // «expire_time» is a Unix time in milliseconds, «expires_in» seconds from now; either may be missing.
            if (is_numeric($answer[$at] ?? null) && (int) $answer[$at] > 0) {
                return intdiv((int) $answer[$at], 1000);
            }

            return $now + (is_numeric($answer[$in] ?? null) ? (int) $answer[$in] : $fallback);
        };

        return [
            'access'       => $access,
            'refresh'      => trim((string) ($answer['refresh_token'] ?? '')),
            'access_ends'  => $ends('expire_time', 'expires_in', 86400),
            'refresh_ends' => $ends('refresh_token_valid_time', 'refresh_expires_in', 0),
            'account'      => trim((string) ($answer['account'] ?? $answer['user_nick'] ?? '')),
        ];
    }

    /**
     * The parameters of a search: a product id (digits only) asks for that product, else words.
     *
     * @return array{0: string, 1: array<string, string>} API name and its parameters
     */
    public static function query(string $query): array
    {
        $query = trim($query);

        if (preg_match('/^\d{8,20}$/', $query) === 1) {
            return [self::PRODUCT, ['product_id' => $query, 'ship_to_country' => self::COUNTRY, 'target_currency' => self::CURRENCY, 'target_language' => self::LANGUAGE]];
        }

        if (mb_strlen($query) < 2) {
            throw AliExpressApiError::emptyQuery();
        }

        return [self::SEARCH, ['keyWord' => mb_substr($query, 0, 80), 'local' => 'de_DE', 'countryCode' => self::COUNTRY, 'currency' => self::CURRENCY, 'pageSize' => (string) self::RECORDS, 'pageIndex' => '1']];
    }

    /**
     * The offers of an answer to {@see query()}.
     *
     * @param array<string, mixed> $answer
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int|null, breaks: list<array{0: int, 1: string}>, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(string $api, array $answer): array
    {
        return $api === self::PRODUCT ? self::productOffers($answer) : self::searchOffers($answer);
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function searchOffers(array $answer): array
    {
        $data  = self::body($answer, 'aliexpress_ds_text_search_response');
        $data  = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $items = $data['products']['selection_search_product'] ?? $data['products'] ?? [];
        $out   = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item) || count($out) >= self::RECORDS) {
                continue;
            }

            $id    = self::first($item, ['itemId', 'item_id', 'product_id', 'productId']);
            $price = self::searchPrice($item);

            if ($id === '' || $price === null) {
                continue;
            }

            $out[] = self::offer($id, self::first($item, ['title', 'subject', 'product_title']), null, $price[0], $price[1]);
        }

        return $out;
    }

    /**
     * A search hit's price with the currency it is really in. The hit carries the shop's own price in CNY (`salePrice`,
     * `salePriceCurrency`) and the one for the asked market (`targetSalePrice`), whose currency stands in
     * `targetOriginalPriceCurrency` or `originMinPrice.currencyCode` — 0.0.8 paired the target amount with
     * `salePriceCurrency` and showed euro amounts as CNY (Stefan 18.12.). Euro first, else US dollar, else what there is.
     *
     * @param array<string, mixed> $item
     * @return array{0: string, 1: string}|null
     */
    private static function searchPrice(array $item): ?array
    {
        // originMinPrice comes as an object or as its JSON text.
        $origin = $item['originMinPrice'] ?? [];
        $origin = is_string($origin) ? json_decode($origin, true) : $origin;
        $origin = is_array($origin) ? $origin : [];
        $pairs  = [];

        foreach ([
            [self::first($item, ['targetSalePrice', 'target_sale_price']), self::first($item, ['targetSalePriceCurrency', 'targetOriginalPriceCurrency', 'target_sale_price_currency']) ?: self::first($origin, ['currencyCode'])],
            [self::first($item, ['salePrice', 'sale_price']), self::first($item, ['salePriceCurrency', 'sale_price_currency'])],
        ] as [$text, $currency]) {
            $amount = self::amount($text);

            if ($amount !== null && $currency !== '') {
                $pairs[strtoupper($currency)] ??= $amount;
            }
        }

        foreach ([self::CURRENCY, 'USD'] as $wanted) {
            if (isset($pairs[$wanted])) {
                return [$pairs[$wanted], $wanted];
            }
        }

        return $pairs === [] ? null : [reset($pairs), (string) key($pairs)];
    }

    /**
     * One offer per variant (colour, value, pack size …): AliExpress prices each variant on its own.
     *
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function productOffers(array $answer): array
    {
        $result = self::body($answer, 'aliexpress_ds_product_get_response');
        $result = is_array($result['result'] ?? null) ? $result['result'] : $result;
        $base   = is_array($result['ae_item_base_info_dto'] ?? null) ? $result['ae_item_base_info_dto'] : [];
        $id     = self::first($base, ['product_id']);
        $title  = self::first($base, ['subject']);
        $skus   = $result['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o'] ?? [];
        $out    = [];

        if ($id === '') {
            return [];
        }

        foreach (is_array($skus) ? $skus : [] as $sku) {
            if (! is_array($sku)) {
                continue;
            }

            $price = self::amount(self::first($sku, ['offer_sale_price', 'sku_price']));

            if ($price === null) {
                continue;
            }

            $variant = [];

            foreach ((array) ($sku['ae_sku_property_dtos']['ae_sku_property_d_t_o'] ?? []) as $property) {
                $value = is_array($property) ? self::first($property, ['property_value_definition_name', 'sku_property_value']) : '';

                if ($value !== '') {
                    $variant[] = $value;
                }
            }

            $stock = $sku['sku_available_stock'] ?? null;
            $out[] = self::offer($id, trim($title . ($variant === [] ? '' : ' · ' . implode(' · ', $variant))), is_numeric($stock) ? (int) $stock : null, $price,
                self::first($sku, ['currency_code']) ?: self::CURRENCY);
        }

        return $out;
    }

    /**
     * The variant texts of a `ds.product.get` answer by their sku id («12000001» → «10pcs»), to name the variant an
     * order's item has chosen (the order answer carries only its `sku_id`). An answer that cannot be read gives none.
     *
     * @param array<string, mixed> $answer
     * @return array<string, string>
     */
    public static function variants(array $answer): array
    {
        try {
            $result = self::body($answer, 'aliexpress_ds_product_get_response');
        } catch (AliExpressApiError) {
            return [];
        }

        $result = is_array($result['result'] ?? null) ? $result['result'] : $result;
        $skus   = $result['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o'] ?? [];
        $out    = [];

        foreach (is_array($skus) ? $skus : [] as $sku) {
            if (! is_array($sku)) {
                continue;
            }

            $names = [];

            foreach ((array) ($sku['ae_sku_property_dtos']['ae_sku_property_d_t_o'] ?? []) as $property) {
                $value = is_array($property) ? self::first($property, ['property_value_definition_name', 'sku_property_value']) : '';

                if ($value !== '') {
                    $names[] = $value;
                }
            }

            foreach (array_unique(array_filter([self::first($sku, ['sku_id']), self::first($sku, ['id'])])) as $key) {
                if ($names !== []) {
                    $out[$key] = implode(' · ', $names);
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function offer(string $id, string $title, ?int $stock, string $price, string $currency): array
    {
        return [
            'merchant'     => self::MERCHANT,
            'number'       => $id,
            'maker'        => '',
            'maker_number' => '',
            'description'  => $title,
            'stock'        => $stock,
            'breaks'       => [[1, $price]],
            'currency'     => strtoupper($currency),
            'min'          => 1,
            'mult'         => 1,
            'url'          => 'https://de.aliexpress.com/item/' . rawurlencode($id) . '.html',
        ];
    }

    /**
     * The answer's body under its response key, after the error checks: an `error_response`, a code other than 0 or a
     * `rsp_code` other than 200 is a refusal.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function body(array $answer, string $key): array
    {
        if (isset($answer['error_response']) || ((string) ($answer['code'] ?? '0') !== '0' && ! isset($answer[$key]))) {
            throw AliExpressApiError::refused(self::errorText($answer) ?? 'error');
        }

        $body = is_array($answer[$key] ?? null) ? $answer[$key] : $answer;
        $rsp  = $body['rsp_code'] ?? $body['result']['rsp_code'] ?? $body['resp_code'] ?? null;

        if ($rsp !== null && ! in_array((string) $rsp, ['200', '0'], true)) {
            throw AliExpressApiError::refused(trim((string) ($body['rsp_msg'] ?? $body['result']['rsp_msg'] ?? $body['resp_msg'] ?? $rsp)));
        }

        return $body;
    }

    /** @param array<string, mixed> $answer */
    public static function errorText(array $answer): ?string
    {
        $error = is_array($answer['error_response'] ?? null) ? $answer['error_response'] : $answer;

        foreach (['sub_msg', 'msg', 'message', 'error_description', 'error'] as $key) {
            if (is_string($error[$key] ?? null) && trim($error[$key]) !== '') {
                return trim($error[$key]) . (is_scalar($error['code'] ?? null) && (string) $error['code'] !== '0' ? ' (' . $error['code'] . ')' : '');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private static function first(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (is_scalar($row[$key] ?? null) && trim((string) $row[$key]) !== '') {
                return trim((string) $row[$key]);
            }
        }

        return '';
    }

    /** «1.23», «EUR 1,23» or «1,234.50» as a stored decimal (D-1501, the modeller's one reader); nothing usable gives null. */
    private static function amount(string $text): ?string
    {
        $value = DecimalText::typed((string) preg_replace('/[^0-9.,]/', '', $text));

        return $value !== null && (float) $value > 0.0 ? $value : null;
    }
}
