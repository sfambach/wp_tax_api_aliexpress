<?php declare(strict_types=1);

namespace TaxApiAliexpress\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiAliexpress\Core\AliExpressApi;
use TaxApiAliexpress\Core\AliExpressApiError;

/** The fixtures follow the platform's documented answers (synthetic, cut to the fields the module reads). */
final class AliExpressApiTest extends TestCase
{
    public function testTheSignatureIsHmacSha256OverTheSortedParameters(): void
    {
        $text = 'app_key123method' . AliExpressApi::SEARCH . 'timestamp1700000000000';
        self::assertSame(strtoupper(hash_hmac('sha256', $text, 'sec')), AliExpressApi::sign(AliExpressApi::SEARCH, ['timestamp' => '1700000000000', 'method' => AliExpressApi::SEARCH, 'app_key' => '123', 'empty' => '', 'sign' => 'x'], 'sec'));
        // System calls carry their path in front.
        self::assertSame(strtoupper(hash_hmac('sha256', '/auth/token/createapp_key123codeabc', 'sec')), AliExpressApi::sign(AliExpressApi::CREATE, ['code' => 'abc', 'app_key' => '123'], 'sec'));
    }

    public function testSignedCallsAndTheirAddresses(): void
    {
        $call = AliExpressApi::signed(AliExpressApi::SEARCH, ['keyWord' => 'NE555'], 'k', 's', 1700000000000, 'tok');
        self::assertSame([AliExpressApi::SEARCH, 'tok', 'sha256', '1700000000000'], [$call['method'], $call['session'], $call['sign_method'], $call['timestamp']]);
        self::assertSame(AliExpressApi::sign(AliExpressApi::SEARCH, $call, 's'), $call['sign']);
        self::assertArrayNotHasKey('method', AliExpressApi::signed(AliExpressApi::CREATE, ['code' => 'c'], 'k', 's', 1));
        self::assertSame('https://api-sg.aliexpress.com/sync', AliExpressApi::url(AliExpressApi::SEARCH));
        self::assertSame('https://api-sg.aliexpress.com/rest/auth/token/create', AliExpressApi::url(AliExpressApi::CREATE));
        self::assertStringStartsWith('https://api-sg.aliexpress.com/oauth/authorize?response_type=code&force_auth=true&redirect_uri=https%3A%2F%2Fx.test%2Fback&state=st&client_id=k', AliExpressApi::authorizeUrl('k', 'https://x.test/back', 'st'));
    }

    public function testTokensWithTheirEnds(): void
    {
        $tokens = AliExpressApi::tokens(['code' => '0', 'access_token' => 'a', 'refresh_token' => 'r', 'expire_time' => 1700086400000, 'refresh_token_valid_time' => 1702592000000, 'account' => 'buyer@x'], 1700000000);
        self::assertSame(['access' => 'a', 'refresh' => 'r', 'access_ends' => 1700086400, 'refresh_ends' => 1702592000, 'account' => 'buyer@x'], $tokens);
        self::assertSame(1700000000 + 3600, AliExpressApi::tokens(['access_token' => 'a', 'expires_in' => 3600], 1700000000)['access_ends']);

        $this->expectException(AliExpressApiError::class);
        $this->expectExceptionMessage('invalid code (IncompleteSignature)');
        AliExpressApi::tokens(['code' => 'IncompleteSignature', 'message' => 'invalid code'], 1);
    }

    public function testDigitsAskForAProductWordsSearch(): void
    {
        self::assertSame(AliExpressApi::PRODUCT, AliExpressApi::query(' 1005001234567890 ')[0]);
        self::assertSame(['keyWord' => 'NE555 DIP-8', 'countryCode' => 'DE', 'currency' => 'EUR'], array_intersect_key(AliExpressApi::query('NE555 DIP-8')[1], ['keyWord' => 1, 'countryCode' => 1, 'currency' => 1]));

        $this->expectException(AliExpressApiError::class);
        AliExpressApi::query(' x ');
    }

    public function testASearchBecomesOffersInTheTargetCurrency(): void
    {
        $offers = AliExpressApi::offers(AliExpressApi::SEARCH, $this->fixture('text-search-ne555.json'));

        self::assertCount(3, $offers);
        self::assertSame(['AliExpress', '1005001234567890', '10 Stück NE555 DIP-8 Timer IC', null, [[1, '1.29']], 'EUR', 'https://de.aliexpress.com/item/1005001234567890.html'],
            [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['description'], $offers[0]['stock'], $offers[0]['breaks'], $offers[0]['currency'], $offers[0]['url']]);
        // Stefan 18.12. «ali api zeigt währung cny an»: the target amount goes with the target currency, never with salePriceCurrency.
        self::assertSame([[1, '2.1']], $offers[1]['breaks']);
        self::assertSame('EUR', $offers[1]['currency']);
        // Only the shop's own price: it stays in its own currency (the purchasing page converts by ECB rate).
        self::assertSame([[[1, '9.9']], 'CNY'], [$offers[2]['breaks'], $offers[2]['currency']]);
    }

    public function testAProductGivesOneOfferPerVariant(): void
    {
        $offers = AliExpressApi::offers(AliExpressApi::PRODUCT, $this->fixture('product-get.json'));

        self::assertSame(['NE555 DIP-8 Timer IC · 10pcs', 'NE555 DIP-8 Timer IC · 50 Stück'], array_column($offers, 'description'));
        self::assertSame([340, 0], array_column($offers, 'stock'));
        self::assertSame([[[1, '1.29']], [[1, '4.99']]], array_column($offers, 'breaks'));
        self::assertSame('1005001234567890', $offers[0]['number']);
    }

    public function testRefusalsCarryTheirMessage(): void
    {
        try {
            AliExpressApi::offers(AliExpressApi::SEARCH, ['error_response' => ['code' => '27', 'msg' => 'Invalid session', 'sub_msg' => 'Illegal session']]);
            self::fail('no refusal');
        } catch (AliExpressApiError $e) {
            self::assertSame(['refused', 'Illegal session (27)'], [$e->reason, $e->detail]);
        }

        $this->expectException(AliExpressApiError::class);
        $this->expectExceptionMessage('product not found');
        AliExpressApi::offers(AliExpressApi::PRODUCT, ['aliexpress_ds_product_get_response' => ['rsp_code' => 404, 'rsp_msg' => 'product not found']]);
    }

    /** @return array<string, mixed> */
    public function testTheVariantsOfAProductAreNamedBySkuId(): void
    {
        self::assertSame(['12000001' => '10pcs', '12000002' => '50 Stück'], AliExpressApi::variants($this->fixture('product-get.json')));
        self::assertSame([], AliExpressApi::variants(['error_response' => ['msg' => 'nope']]));
    }

    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/' . $name), true, 512, JSON_THROW_ON_ERROR);
    }
}
