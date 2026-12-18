<?php declare(strict_types=1);

namespace TaxApiAliexpress\WordPress;

use Taxmod\Core\Import\EnrichingSource;
use Taxmod\Core\Import\FetchBatch;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\SearchingSource;
use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressOrder;

/**
 * AliExpress as a source of the modeller's inbox (D-952): it completes the AliExpress proposals of the mail readers with
 * what the mails never name — unit prices, the shop, tracking numbers — and fetches one order on request («Fetch this
 * order», D-948) with its status. The platform has no list of a buyer's orders, so it brings none by itself; new orders
 * still come from the mails. A failed completion leaves the proposal as it is and shows in the tab.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/konzept.md
 */
final class AliExpressSource implements SearchingSource, EnrichingSource
{
    public const ERROR_OPTION = 'taxmod_aliexpress_last_enrich_error';

    public function key(): string
    {
        return Plugin::TAB;
    }

    public function label(): string
    {
        return __('AliExpress', 'taxapialiexpress');
    }

    public function search(string $text): FetchBatch
    {
        $number = trim($text);

        if (! AliExpressOrder::isNumber($number)) {
            throw new \InvalidArgumentException(__('An AliExpress order number has 14 to 20 digits.', 'taxapialiexpress'));
        }

        try {
            $order = (new AliExpressClient(new Connection()))->order($number);
        } catch (AliExpressApiError $e) {
            throw new \RuntimeException(Plugin::message($e), 0, $e);
        }

        return new FetchBatch([new IncomingProposal($order->proposal(), ['aliexpress_order' => $number, 'aliexpress_status' => $order->status])], null);
    }

    public function enriches(): array
    {
        return [AliExpressOrder::PLATFORM];
    }

    public function enrich(OrderProposal $proposal): ?OrderProposal
    {
        $connection = new Connection();

        if (! AliExpressOrder::isNumber($proposal->orderNumber) || $connection->app()->values() === null || ! $connection->isConnected()) {
            return null;
        }

        try {
            $completed = (new AliExpressClient($connection))->order($proposal->orderNumber)->complete($proposal);
            delete_option(self::ERROR_OPTION);

            return $completed;
        } catch (AliExpressApiError $e) {
            update_option(self::ERROR_OPTION, ['at' => current_time('mysql'), 'order' => $proposal->orderNumber, 'message' => Plugin::message($e)], false);

            return null;
        }
    }
}
