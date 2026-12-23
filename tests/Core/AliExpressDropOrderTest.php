<?php declare(strict_types=1);

namespace TaxApiAliexpress\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressDropOrder;

final class AliExpressDropOrderTest extends TestCase
{
    private const ADDRESS = ['contact_person' => 'A B', 'address' => 'Street 1', 'city' => 'Town', 'zip' => '12345', 'country' => 'de', 'phone_country' => '+49', 'mobile_no' => '1701234567'];

    public function testItemsCarryProductCountAndVariant(): void
    {
        $items = AliExpressDropOrder::items([['number' => '1005006123456789', 'quantity' => '2.5'], ['number' => '1005001111111111#14:193', 'quantity' => 1]]);

        self::assertSame(['product_id' => '1005006123456789', 'product_count' => 3], $items[0]);
        self::assertSame('14:193', $items[1]['sku_attr']);
    }

    public function testANumberThatIsNoProductIdIsRefused(): void
    {
        $this->expectException(AliExpressApiError::class);
        AliExpressDropOrder::items([['number' => 'NE555', 'quantity' => 1]]);
    }

    public function testAnIncompleteAddressIsRefusedBeforeSending(): void
    {
        $this->expectException(AliExpressApiError::class);
        AliExpressDropOrder::address(['contact_person' => 'A B']);
    }

    public function testParametersOrderUnpaidByDefault(): void
    {
        $p     = AliExpressDropOrder::parameters([['number' => '1005006123456789', 'quantity' => 1]], self::ADDRESS, 'E-4711', false);
        $order = json_decode($p['param_place_order_request4_open_api_d_t_o'], true);

        self::assertSame('E-4711', $order['out_order_id']);
        self::assertSame('DE', $order['logistics_address']['country']);
        self::assertSame('false', json_decode($p['ds_extend_request'], true)['payment']['try_to_pay']);
    }

    public function testNumbersOfAPlacedOrder(): void
    {
        $answer = ['aliexpress_ds_order_create_response' => ['result' => ['is_success' => true, 'order_list' => ['number' => [8123456789012345]]]]];

        self::assertSame(['8123456789012345'], AliExpressDropOrder::numbers($answer));
    }

    public function testARefusalNamesTheReason(): void
    {
        $this->expectExceptionMessage('B_DROPSHIPPER_DELIVERY_ADDRESS_VALIDATE_FAIL');
        AliExpressDropOrder::numbers(['aliexpress_ds_order_create_response' => ['result' => ['is_success' => false, 'error_code' => 'B_DROPSHIPPER_DELIVERY_ADDRESS_VALIDATE_FAIL']]]);
    }
}
