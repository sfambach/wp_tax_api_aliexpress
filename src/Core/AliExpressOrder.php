<?php declare(strict_types=1);

namespace TaxApiAliexpress\Core;

use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;
use Taxmod\Core\Renderer\DecimalText;

/**
 * One AliExpress order as `aliexpress.trade.ds.order.get` tells it: status, items with their unit price, total, tracking
 * numbers. Read into a proposal for the inbox («Fetch this order», D-948) and into the completion of a mail's proposal
 * (prices, tracking — the mail has no unit price, only the order total). The API is the truth for the order (D-950).
 *
 * ```mermaid
 * flowchart LR
 *   Q["trade.ds.order.get"] --> O["AliExpressOrder"]
 *   O --> P["proposal (search)"]
 *   O --> C["completed mail proposal (enrich)"]
 * ```
 */
final class AliExpressOrder
{
    public const API      = 'aliexpress.trade.ds.order.get';
    public const PLATFORM = 'AliExpress';

    /**
     * @param list<array{title: string, quantity: float|null, price: string|null, currency: string, product: string, sku: string, variant: string}> $items
     * @param list<string>                                                                                           $tracking
     * @param list<string>                                                                                           $paths    the answer's field paths, without values
     */
    private function __construct(
        public readonly string $number,
        public readonly string $status,
        public readonly string $logistics,
        public readonly ?string $date,
        public readonly array $items,
        public readonly ?string $total,
        public readonly string $currency,
        public readonly array $tracking,
        public readonly ?string $shipper,
        public readonly ?string $store,
        public readonly array $paths = [],
    ) {
    }

    /** An AliExpress order number: 14 to 20 digits. */
    public static function isNumber(string $text): bool
    {
        return preg_match('/^\d{14,20}$/', trim($text)) === 1;
    }

    /** @return array<string, string> the call's parameters */
    public static function query(string $number): array
    {
        return ['single_order_query' => (string) json_encode(['order_id' => trim($number)])];
    }

    /** @param array<string, mixed> $answer */
    public static function fromAnswer(string $number, array $answer): self
    {
        if (isset($answer['error_response'])) {
            throw AliExpressApiError::refused(AliExpressApi::errorText($answer) ?? 'error');
        }

        $body   = is_array($answer['aliexpress_trade_ds_order_get_response'] ?? null) ? $answer['aliexpress_trade_ds_order_get_response'] : $answer;
        $result = is_array($body['result'] ?? null) ? $body['result'] : [];

        if ($result === [] || ! isset($result['order_status'])) {
            throw AliExpressApiError::refused(trim((string) ($body['rsp_msg'] ?? $body['msg'] ?? '')) ?: 'order not found');
        }

        $total    = is_array($result['order_amount'] ?? null) ? $result['order_amount'] : [];
        $currency = strtoupper(trim((string) ($total['currency_code'] ?? '')));
        $items    = [];

        foreach (self::list($result['child_order_list'] ?? null, 'aeop_child_order_info') as $child) {
            $price    = is_array($child['product_price'] ?? null) ? $child['product_price'] : [];
            $count    = $child['product_count'] ?? null;
            $items[]  = [
                'title'    => trim((string) ($child['product_name'] ?? '')),
                'quantity' => is_numeric($count) ? (float) $count : null,
                'price'    => self::amount($price['amount'] ?? null),
                'currency' => strtoupper(trim((string) ($price['currency_code'] ?? ''))) ?: $currency,
                'product'  => trim((string) ($child['product_id'] ?? '')),
                'sku'      => trim((string) ($child['sku_id'] ?? '')),
                'variant'  => '',
            ];
        }

        $tracking = [];
        $shipper  = null;

        foreach (self::list($result['logistics_info_list'] ?? null, 'aeop_order_logistics_info') as $parcel) {
            $no = trim((string) ($parcel['logistics_no'] ?? ''));

            if ($no !== '' && ! in_array($no, $tracking, true)) {
                $tracking[] = $no;
            }

            $shipper ??= trim((string) ($parcel['logistics_service'] ?? '')) ?: null;
        }

        $created = trim((string) ($result['gmt_create'] ?? ''));
        $store   = is_array($result['store_info'] ?? null) ? trim((string) ($result['store_info']['store_name'] ?? '')) : '';

        return new self(trim($number), strtoupper(trim((string) $result['order_status'])), strtoupper(trim((string) ($result['logistics_status'] ?? ''))),
            preg_match('/^(\d{4}-\d{2}-\d{2})/', $created, $m) === 1 ? $m[1] : null,
            $items, self::amount($total['amount'] ?? null), $currency !== '' ? $currency : ($items[0]['currency'] ?? ''), $tracking, $shipper, $store !== '' ? $store : null,
            self::paths($result));
    }

    /**
     * The order with each item's variant named («74HC257 · DIP-16»): the order answer carries only the chosen variant's
     * `sku_id`, its text stands in the product (`ds.product.get`). Without the variant, five lines of one offer
     * (74HC595/257/393/590 …) could not be told apart (Stefan 30.12.2026, order 3078915737587970).
     *
     * @param array<string, array<string, string>> $variants per product id: sku id → variant text
     */
    public function withVariants(array $variants): self
    {
        $items = array_map(static function (array $item) use ($variants): array {
            $item['variant'] = $item['sku'] !== '' ? trim((string) ($variants[$item['product']][$item['sku']] ?? '')) : '';

            return $item;
        }, $this->items);

        return new self($this->number, $this->status, $this->logistics, $this->date, $items, $this->total, $this->currency, $this->tracking, $this->shipper, $this->store, $this->paths);
    }

    /** @return list<string> the product ids of items with a chosen variant, each once */
    public function productsWithVariants(): array
    {
        return array_values(array_unique(array_map(static fn (array $item): string => $item['product'], array_filter($this->items, static fn (array $item): bool => $item['product'] !== '' && $item['sku'] !== ''))));
    }

    /** Where the order stands, as the inbox knows kinds: cancelled, delivered, shipped (with a parcel number) or ordered. */
    public function kind(): ProposalKind
    {
        return match (true) {
            str_contains($this->status, 'CANCEL') || str_contains($this->status, 'CLOSE') => ProposalKind::Cancelled,
            $this->status === 'FINISH' || str_contains($this->logistics, 'BUYER_ACCEPT') => ProposalKind::Delivered,
            $this->tracking !== [] || in_array($this->status, ['WAIT_BUYER_ACCEPT_GOODS', 'SELLER_PART_SEND_GOODS'], true) => ProposalKind::Shipped,
            default => ProposalKind::Ordered,
        };
    }

    /**
     * What the order says, for the read-only ability: the read fields and the answer's field paths (no values, so no
     * address leaves) to check the names the module reads against what the platform really sends.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'status'    => $this->status,
            'logistics' => $this->logistics,
            'kind'      => $this->kind()->value,
            'date'      => $this->date,
            'total'     => $this->total,
            'currency'  => $this->currency,
            'shop'      => $this->store,
            'tracking'  => $this->tracking,
            'shipper'   => $this->shipper,
            'items'     => array_map(static fn (array $item): array => ['title' => $item['title'], 'variant' => $item['variant'], 'sku' => $item['sku'], 'quantity' => $item['quantity'], 'price' => $item['price'], 'currency' => $item['currency'], 'product' => $item['product']], $this->items),
            'fields'    => $this->paths,
        ];
    }

    /** The order as a proposal of its own, for «Fetch this order». */
    public function proposal(): OrderProposal
    {
        $lines = array_map(fn (array $item): ProposalLine => new ProposalLine(self::titled($item['title'], $item['variant']), $item['quantity'], $this->priceIn($item), $item['product'] !== '' ? $item['product'] : null), $this->items);

        return new OrderProposal(self::PLATFORM, $this->number, $this->kind(), $this->date, $this->currency !== '' ? $this->currency : 'EUR', $lines,
            total: $this->total, counterparty: $this->store, trackingNumbers: $this->tracking, source: 'aliexpress', shipper: $this->shipper);
    }

    /**
     * A mail's proposal completed: unit prices of the lines found among the items (the API's, in the order's currency,
     * replace the mail's estimate), total, currency, order date, shop, tracking numbers and service. Lines stay as the
     * mail has them otherwise; the kind stays the mail's. Null when nothing changes.
     *
     * A mail without any item (the confirmation since 2026-12 shows pictures only, no titles) takes the order's items:
     * without lines the inbox never starts the order, and every later mail of it waits for an order that never comes
     * (2026-12-21).
     */
    public function complete(OrderProposal $proposal): ?OrderProposal
    {
        if (trim($proposal->orderNumber) !== $this->number) {
            return null;
        }

        if ($proposal->lines === [] && $this->items !== []) {
            return $this->filled($proposal);
        }

        $free  = $this->items;
        $lines = [];
        $found = 0;

        foreach ($proposal->lines as $line) {
            $at = self::match($line, $free, count($proposal->lines) === 1 && count($free) === 1);

            if ($at === null) {
                $lines[] = $line;
                continue;
            }

            $item = $free[$at];
            unset($free[$at]);
            $price   = $this->priceIn($item);
            $lines[] = new ProposalLine(self::titled($line->title, $item['variant']), $line->quantity ?? $item['quantity'], $price ?? $line->unitPrice, $line->articleNumber ?? ($item['product'] !== '' ? $item['product'] : null), $line->imageUrl);
            $found  += $price === null ? 0 : 1;
        }

        // The API's money only when mail and order are the same: every mail line got its price and no item is left over.
        // A mail with fewer lines than the order (e2e 18.12.: 1 line in CNY, order of 2 items) keeps its own money —
        // the order's total would not fit its lines, and mixing currencies would be wrong.
        $whole = $found > 0 && $found === count($proposal->lines) && $free === [];
        $row   = $proposal->toArray();

        if ($whole) {
            $row['lines']    = array_map(static fn (ProposalLine $l): array => $l->toArray(), $lines);
            $row['total']    = $this->total ?? $proposal->total;
            $row['currency'] = $this->currency !== '' ? $this->currency : $proposal->currency;
        } elseif ($found > 0 && ! self::hasMoney($proposal)) {
            // A mail without any money gets the unit prices it can, in the order's currency, but no total.
            $row['lines']    = array_map(static fn (ProposalLine $l): array => $l->toArray(), $lines);
            $row['currency'] = $this->currency !== '' ? $this->currency : $proposal->currency;
        }

        $row['order_date']   = $proposal->orderDate ?? $this->date;
        $row['counterparty'] = $proposal->counterparty ?? $this->store;
        $row['tracking']     = array_values(array_unique([...$proposal->trackingNumbers, ...$this->tracking]));
        $row['shipper']      = $proposal->shipper ?? $this->shipper;
        $completed           = OrderProposal::fromArray($row);

        return $completed->toArray() === $proposal->toArray() ? null : $completed;
    }

    /** A mail proposal without lines, given the order's items, money, shop and tracking; kind, source and mail id stay. */
    private function filled(OrderProposal $proposal): OrderProposal
    {
        $row             = $proposal->toArray();
        $row['lines']    = array_map(fn (array $item): array => (new ProposalLine(self::titled($item['title'], $item['variant']), $item['quantity'], $this->priceIn($item), $item['product'] !== '' ? $item['product'] : null))->toArray(), $this->items);
        $row['total']    = $this->total ?? $proposal->total;
        $row['currency'] = $this->currency !== '' ? $this->currency : $proposal->currency;
        $row['order_date']   = $proposal->orderDate ?? $this->date;
        $row['counterparty'] = $proposal->counterparty ?? $this->store;
        $row['tracking']     = array_values(array_unique([...$proposal->trackingNumbers, ...$this->tracking]));
        $row['shipper']      = $proposal->shipper ?? $this->shipper;

        return OrderProposal::fromArray($row);
    }

    /**
     * A line's title with the chosen variant behind it, as the AliExpress export has it («Titel · Variante»), once: the
     * purchase text is where the variant lives (the material's description is not, 2026-11-15).
     */
    private static function titled(string $title, string $variant): string
    {
        return $variant === '' || mb_stripos($title, $variant) !== false ? $title : trim($title . ' · ' . $variant);
    }

    /** @param array{price: string|null, currency: string} $item */
    private function priceIn(array $item): ?string
    {
        return $item['price'] !== null && ($this->currency === '' || $item['currency'] === $this->currency) ? $item['price'] : null;
    }

    /**
     * The item a mail line stands for: one line and one item belong together; else the product id, else the item whose
     * title shares the most words with the line's (at least half of the shorter one).
     *
     * @param array<int, array{title: string, product: string}> $items
     */
    private static function match(ProposalLine $line, array $items, bool $only): ?int
    {
        if ($only) {
            return array_key_first($items);
        }

        foreach ($items as $at => $item) {
            if ($line->articleNumber !== null && $item['product'] !== '' && trim($line->articleNumber) === $item['product']) {
                return $at;
            }
        }

        $words = static fn (string $text): array => array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], static fn (string $w): bool => mb_strlen($w) > 1)));
        $mine  = $words($line->title);
        $best  = null;
        $score = 0.0;

        foreach ($items as $at => $item) {
            $theirs = $words($item['title']);
            $small  = min(count($mine), count($theirs));
            $share  = $small === 0 ? 0.0 : count(array_intersect($mine, $theirs)) / $small;

            if ($share >= 0.5 && $share > $score) {
                [$best, $score] = [$at, $share];
            }
        }

        return $best;
    }

    private static function hasMoney(OrderProposal $proposal): bool
    {
        foreach ($proposal->lines as $line) {
            if ($line->unitPrice !== null) {
                return true;
            }
        }

        return $proposal->total !== null || $proposal->shippingCost !== null;
    }

    /**
     * A list the platform wraps in an object of one key (`{"aeop_child_order_info": [...]}`), or a plain list.
     *
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $wrapped, string $key): array
    {
        $list = is_array($wrapped) && array_key_exists($key, $wrapped) ? $wrapped[$key] : $wrapped;

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * Every field path of an answer, lists collapsed to «[]» («child_order_list.aeop_child_order_info[].product_price.amount»).
     *
     * @param array<mixed> $tree
     * @return list<string>
     */
    private static function paths(array $tree, string $prefix = ''): array
    {
        $out = [];

        foreach ($tree as $key => $value) {
            $path = array_is_list($tree) ? $prefix . '[]' : ($prefix === '' ? (string) $key : $prefix . '.' . $key);

            if (is_array($value) && $value !== []) {
                $out = [...$out, ...self::paths($value, $path)];
            } else {
                $out[] = $path;
            }
        }

        return array_values(array_unique($out));
    }

    private static function amount(mixed $text): ?string
    {
        $value = is_scalar($text) ? DecimalText::typed((string) $text) : null;

        return $value !== null && (float) $value >= 0.0 ? $value : null;
    }
}
