<?php declare(strict_types=1);

namespace TaxApiAliexpress\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use TaxApiAliexpress\Core\AliExpressApi;
use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressDropOrder;
use TaxApiAliexpress\Core\AliExpressOrder;

/**
 * The calls to AliExpress over the modeller's limited port (D-1713): the token from the grant's code, its renewal shortly
 * before it runs out, and the searches, each answer kept for an hour per query.
 */
final class AliExpressClient
{
    private const CACHE = 3600;
    private const ORDER_CACHE = 600;
    /** Renew the access token this long before its end. */
    private const EARLY = 600;

    private readonly HttpTransport $transport;

    public function __construct(private readonly Connection $connection, ?HttpTransport $transport = null)
    {
        // D-1713: the platform's limits on the modeller's port; no brake of the module's own.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => AliExpressApiError::unreachable($reason),
            CallLimit::perSecond('aliexpress', 1, 500),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? AliExpressApiError::dayUsed($limit->perDay) : AliExpressApiError::busy(),
            timeout: 15,
        );
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see AliExpressApi::offers()}
     */
    public function search(string $query): array
    {
        [$api, $parameters] = AliExpressApi::query($query);
        $cache              = 'taxali_s_' . md5($api . serialize($parameters));
        $kept               = get_transient($cache);

        if (is_array($kept)) {
            return AliExpressApi::offers($api, $kept);
        }

        $answer = $this->call($api, $parameters, $this->session());
        $offers = AliExpressApi::offers($api, $answer);
        set_transient($cache, $answer, self::CACHE);

        return $offers;
    }

    /**
     * One order, as the platform tells it, with each item's chosen variant named from its product; kept ten minutes, so
     * the inbox's search and completion ask once. A product that cannot be read leaves its items without variant.
     */
    public function order(string $number): AliExpressOrder
    {
        $cache = 'taxali_o_' . md5(trim($number));
        $kept  = get_transient($cache);
        $answer = is_array($kept) ? $kept : $this->call(AliExpressOrder::API, AliExpressOrder::query($number), $this->session());
        $order  = AliExpressOrder::fromAnswer($number, $answer);
        set_transient($cache, $answer, self::ORDER_CACHE);
        $variants = [];

        foreach ($order->productsWithVariants() as $product) {
            try {
                $variants[$product] = AliExpressApi::variants($this->product($product));
            } catch (AliExpressApiError) {
                $variants[$product] = [];
            }
        }

        return $variants === [] ? $order : $order->withVariants($variants);
    }

    /**
     * One product's answer, kept an hour under the same key as its search by product id.
     *
     * @return array<string, mixed>
     */
    private function product(string $id): array
    {
        [$api, $parameters] = AliExpressApi::query($id);
        $cache              = 'taxali_s_' . md5($api . serialize($parameters));
        $kept               = get_transient($cache);

        if (is_array($kept)) {
            return $kept;
        }

        $answer = $this->call($api, $parameters, $this->session());
        set_transient($cache, $answer, self::CACHE);

        return $answer;
    }

    /**
     * Stefan 18.12. (ds.order.create): places one order — only from his click on the purchasing page, after its dry run.
     *
     * @param list<array{number: string, quantity: float|int|string}> $rows
     * @param array<string, mixed>                                     $address
     * @return list<string> AliExpress's order numbers
     */
    public function placeOrder(array $rows, array $address, string $reference, bool $pay): array
    {
        $parameters = AliExpressDropOrder::parameters($rows, $address, $reference, $pay);

        return AliExpressDropOrder::numbers($this->call(AliExpressDropOrder::API, $parameters, $this->session()));
    }

    /** Turns the code of a grant into tokens and keeps them sealed; returns the account name AliExpress gives, if any. */
    public function connect(#[\SensitiveParameter] string $code): string
    {
        $tokens = AliExpressApi::tokens($this->call(AliExpressApi::CREATE, ['code' => $code]), time());
        $this->connection->keep($tokens);

        return $tokens['account'];
    }

    private function session(): string
    {
        $tokens = $this->connection->tokens() ?? throw AliExpressApiError::notConnected();

        if ($tokens['access_ends'] - self::EARLY > time()) {
            return $tokens['access'];
        }

        if ($tokens['refresh'] === '' || ($tokens['refresh_ends'] > 0 && $tokens['refresh_ends'] <= time())) {
            throw AliExpressApiError::notConnected();
        }

        $renewed = AliExpressApi::tokens($this->call(AliExpressApi::REFRESH, ['refresh_token' => $tokens['refresh']]), time());
        $renewed['refresh'] = $renewed['refresh'] !== '' ? $renewed['refresh'] : $tokens['refresh'];
        $this->connection->keep($renewed);

        return $renewed['access'];
    }

    /**
     * @param array<string, string> $parameters
     * @return array<string, mixed>
     */
    private function call(string $api, array $parameters, #[\SensitiveParameter] string $session = ''): array
    {
        [$key, $secret] = $this->connection->app()->values() ?? throw AliExpressApiError::noKey();
        $body           = http_build_query(AliExpressApi::signed($api, $parameters, $key, $secret, (int) floor(microtime(true) * 1000), $session), '', '&', PHP_QUERY_RFC3986);

        return self::decoded($this->transport->send(new HttpRequest('POST', AliExpressApi::url($api), ['Content-Type' => 'application/x-www-form-urlencoded;charset=utf-8', 'Accept' => 'application/json'], $body)));
    }

    /** @return array<string, mixed> */
    private static function decoded(HttpResponse $response): array
    {
        $answer = $response->json();

        if ($answer === []) {
            throw AliExpressApiError::unreachable('HTTP ' . $response->status);
        }

        if ($response->status >= 400) {
            throw AliExpressApiError::refused(AliExpressApi::errorText($answer) ?? 'HTTP ' . $response->status);
        }

        return $answer;
    }
}
