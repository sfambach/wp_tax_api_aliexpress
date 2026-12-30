<?php declare(strict_types=1);

namespace TaxApiAliexpress\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressOrder;

/** The fixture follows the documented answer of aliexpress.trade.ds.order.get (synthetic). */
final class AliExpressOrderTest extends TestCase
{
    private const NUMBER = '3066724283617970';

    public function testTheOrderIsAskedByItsNumber(): void
    {
        self::assertTrue(AliExpressOrder::isNumber(' ' . self::NUMBER . ' '));
        self::assertFalse(AliExpressOrder::isNumber('W2026092101021667'));
        self::assertSame(['single_order_query' => '{"order_id":"' . self::NUMBER . '"}'], AliExpressOrder::query(self::NUMBER));
    }

    public function testAFetchedOrderBecomesAProposalWithItsStatus(): void
    {
        $proposal = $this->order()->proposal();

        self::assertSame(['AliExpress', self::NUMBER, ProposalKind::Shipped, '2026-12-01', 'EUR', '4.47', 'Synthetic Electronic Store', ['LP00123456789012'], 'AliExpress Standard Shipping'],
            [$proposal->platform, $proposal->orderNumber, $proposal->kind, $proposal->orderDate, $proposal->currency, $proposal->total, $proposal->counterparty, $proposal->trackingNumbers, $proposal->shipper]);
        self::assertSame([['10 Stück NE555 DIP-8 Timer IC', 2.0, '1.29', '1005001234567890'], ['DIP-8 IC Sockel Präzision 20 Stück', 1.0, '1.89', '1005009876543210']],
            array_map(static fn (ProposalLine $l): array => [$l->title, $l->quantity, $l->unitPrice, $l->articleNumber], $proposal->lines));
    }

    public function testTheSummaryNamesFieldPathsButNoValuesOutsideTheReadOnes(): void
    {
        $answer = $this->answer();
        $answer['aliexpress_trade_ds_order_get_response']['result']['receipt_address'] = ['contact_person' => 'Secret Name', 'detail_address' => 'Secret Street 1'];
        $summary = AliExpressOrder::fromAnswer(self::NUMBER, $answer)->summary();

        self::assertSame(['WAIT_BUYER_ACCEPT_GOODS', 'shipped', '4.47', 'EUR', ['LP00123456789012']], [$summary['status'], $summary['kind'], $summary['total'], $summary['currency'], $summary['tracking']]);
        self::assertContains('child_order_list.aeop_child_order_info[].product_price.amount', $summary['fields']);
        self::assertContains('receipt_address.contact_person', $summary['fields']);
        self::assertStringNotContainsString('Secret', (string) json_encode($summary));
    }

    public function testTheStatusNamesTheKind(): void
    {
        $answer = $this->answer();
        $kind   = function (string $status, string $logistics = '', bool $parcel = false) use ($answer): ProposalKind {
            $answer['aliexpress_trade_ds_order_get_response']['result']['order_status']     = $status;
            $answer['aliexpress_trade_ds_order_get_response']['result']['logistics_status'] = $logistics;

            if (! $parcel) {
                unset($answer['aliexpress_trade_ds_order_get_response']['result']['logistics_info_list']);
            }

            return AliExpressOrder::fromAnswer(self::NUMBER, $answer)->kind();
        };

        self::assertSame([ProposalKind::Ordered, ProposalKind::Shipped, ProposalKind::Delivered, ProposalKind::Delivered, ProposalKind::Cancelled],
            [$kind('WAIT_SELLER_SEND_GOODS'), $kind('WAIT_SELLER_SEND_GOODS', '', true), $kind('FINISH'), $kind('WAIT_BUYER_ACCEPT_GOODS', 'BUYER_ACCEPT_GOODS'), $kind('IN_CANCEL')]);
    }

    public function testAMailProposalGetsTheApisPricesShopAndTracking(): void
    {
        // As the mail reader brings it: titles from the mail, the total only, no unit price.
        $mail = new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Ordered, '2026-12-01', 'EUR', [
            new ProposalLine('DIP-8 IC Sockel Präzision', 1.0, null, null, 'https://ae01.alicdn.com/kf/S2.jpg'),
            new ProposalLine('NE555 DIP-8 Timer IC', 2.0),
        ], total: '4.47');
        $done = $this->order()->complete($mail);

        self::assertNotNull($done);
        self::assertSame([['1.89', '1005009876543210', 'https://ae01.alicdn.com/kf/S2.jpg'], ['1.29', '1005001234567890', null]],
            array_map(static fn (ProposalLine $l): array => [$l->unitPrice, $l->articleNumber, $l->imageUrl], $done->lines));
        self::assertSame([ProposalKind::Ordered, 'EUR', ['LP00123456789012'], 'Synthetic Electronic Store'], [$done->kind, $done->currency, $done->trackingNumbers, $done->counterparty]);
        self::assertNull($this->order()->complete($done), 'a completed proposal has nothing more to add');
        self::assertNull($this->order()->complete(new OrderProposal('AliExpress', '1111111111111111', ProposalKind::Ordered)), 'another order is not touched');
    }

    public function testMailEurosAreNotMixedWithApiPricesOfAnotherCurrency(): void
    {
        $answer = $this->answer();
        $answer['aliexpress_trade_ds_order_get_response']['result']['order_amount'] = ['amount' => '4.90', 'currency_code' => 'USD'];
        $answer['aliexpress_trade_ds_order_get_response']['result']['child_order_list']['aeop_child_order_info'][0]['product_price']['currency_code'] = 'USD';
        $answer['aliexpress_trade_ds_order_get_response']['result']['child_order_list']['aeop_child_order_info'][1]['product_price']['currency_code'] = 'USD';
        $mail = new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Ordered, null, 'EUR', [new ProposalLine('NE555 DIP-8 Timer IC', 2.0, '1.20'), new ProposalLine('unknown thing', 1.0, '0.50')], total: '2.90');
        $done = AliExpressOrder::fromAnswer(self::NUMBER, $answer)->complete($mail);

        self::assertNotNull($done);
        self::assertSame(['EUR', '2.90', ['1.20', '0.50']], [$done->currency, $done->total, array_map(static fn (ProposalLine $l): ?string => $l->unitPrice, $done->lines)]);
        self::assertSame(['LP00123456789012'], $done->trackingNumbers);
    }

    public function testAMailWithFewerLinesThanTheOrderKeepsItsMoney(): void
    {
        // Earth e2e 18.12.: one mail line in CNY, total 30.00; the order has two items — 4.47 EUR would not fit the line.
        $mail = new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Ordered, null, 'CNY', [new ProposalLine('NE555 DIP-8 Timer IC', 2.0, '15.00')], total: '30.00');
        $done = $this->order()->complete($mail);

        self::assertNotNull($done);
        self::assertSame(['CNY', '30.00', ['15.00']], [$done->currency, $done->total, array_map(static fn (ProposalLine $l): ?string => $l->unitPrice, $done->lines)]);
        self::assertSame(['LP00123456789012'], $done->trackingNumbers);

        // Without any money it gets the unit price it can, but no total of the whole order.
        $bare = $this->order()->complete(new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Shipped, null, 'EUR', [new ProposalLine('NE555 DIP-8 Timer IC', 2.0)]));
        self::assertNotNull($bare);
        self::assertSame([['1.29'], null], [array_map(static fn (ProposalLine $l): ?string => $l->unitPrice, $bare->lines), $bare->total]);
    }

    public function testAMailWithoutItemsTakesTheOrdersItems(): void
    {
        // The confirmation since 2026-12 names the order and its sum only (2026-12-21).
        $mail = new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Ordered, '2026-12-01', 'EUR', [], total: '4.47', source: 'mail', externalId: '<m@aliexpress>');
        $done = $this->order()->complete($mail);

        self::assertNotNull($done);
        self::assertSame([['10 Stück NE555 DIP-8 Timer IC', 2.0, '1.29', '1005001234567890'], ['DIP-8 IC Sockel Präzision 20 Stück', 1.0, '1.89', '1005009876543210']],
            array_map(static fn (ProposalLine $l): array => [$l->title, $l->quantity, $l->unitPrice, $l->articleNumber], $done->lines));
        self::assertSame([ProposalKind::Ordered, 'EUR', '4.47', '2026-12-01', 'Synthetic Electronic Store', ['LP00123456789012'], 'mail', '<m@aliexpress>'],
            [$done->kind, $done->currency, $done->total, $done->orderDate, $done->counterparty, $done->trackingNumbers, $done->source, $done->externalId]);
        self::assertNull($this->order()->complete($done), 'a completed proposal has nothing more to add');

        // A status mail of the same order without items is filled the same way and keeps its kind.
        $shipped = $this->order()->complete(new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Shipped, null, 'EUR', []));
        self::assertNotNull($shipped);
        self::assertSame([ProposalKind::Shipped, 2], [$shipped->kind, count($shipped->lines)]);
    }

    public function testAnUnknownOrderIsARefusal(): void
    {
        $this->expectException(AliExpressApiError::class);
        $this->expectExceptionMessage('order not found');
        AliExpressOrder::fromAnswer(self::NUMBER, ['aliexpress_trade_ds_order_get_response' => ['rsp_code' => 404, 'rsp_msg' => 'order not found']]);
    }

    public function testTheChosenVariantFollowsTheTitle(): void
    {
        $answer = $this->answer();
        $answer['aliexpress_trade_ds_order_get_response']['result']['child_order_list']['aeop_child_order_info'][0]['sku_id'] = '12000002';
        $order  = AliExpressOrder::fromAnswer(self::NUMBER, $answer);

        self::assertSame(['1005001234567890'], $order->productsWithVariants());

        $named = $order->withVariants(['1005001234567890' => ['12000002' => '50 Stück']]);

        self::assertSame(['10 Stück NE555 DIP-8 Timer IC · 50 Stück', 'DIP-8 IC Sockel Präzision 20 Stück'], array_map(static fn (ProposalLine $l): string => $l->title, $named->proposal()->lines));
        self::assertSame(['50 Stück', '12000002'], [$named->summary()['items'][0]['variant'], $named->summary()['items'][0]['sku']]);
        // A mail without items takes the order's items, variant included.
        $mail = new OrderProposal('AliExpress', self::NUMBER, ProposalKind::Ordered, null, 'EUR', []);
        self::assertSame('10 Stück NE555 DIP-8 Timer IC · 50 Stück', $named->complete($mail)?->lines[0]->title);
        // An unknown sku leaves the title as it is.
        self::assertSame('10 Stück NE555 DIP-8 Timer IC', $order->withVariants(['1005001234567890' => []])->proposal()->lines[0]->title);
    }

    private function order(): AliExpressOrder
    {
        return AliExpressOrder::fromAnswer(self::NUMBER, $this->answer());
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/order-get.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
