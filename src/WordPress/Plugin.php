<?php declare(strict_types=1);

namespace TaxApiAliexpress\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use TaxApiAliexpress\Core\AliExpressApi;
use TaxApiAliexpress\Core\AliExpressApiError;
use TaxApiAliexpress\Core\AliExpressDropOrder;

/**
 * The boundary: AliExpress offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6)
 * from the AliExpress Open Platform for dropshippers, and the part «API» of the tab «AliExpress» under Logistik ›
 * Einstellungen › Module: app key and secret, the account's grant (OAuth) and a test search. The tab joins the mail part
 * of Taxmod Mail Readers, which reads AliExpress's mails since D-1591; the mail reader that lived here moved there.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.0.13';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     * StoredSecrets, the limited port (D-1713), the shared button with `action` (D-1661) and the module tabs (D-1741).
     */
    public const MIN_MODELLER = '0.2.406';
    public const TAB          = 'aliexpress';
    private const CONNECT     = 'taxapialiexpress_connect';
    private const RETURN      = 'taxapialiexpress_return';
    private const STATE       = 'taxapialiexpress_state_';
    /** The delivery address and «pay at once» for orders over the API (not secret; kept as a plain option). */
    public const ORDER_OPTION = 'taxmod_aliexpress_order';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapialiexpress', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-aliexpress.php')) . '/languages');

            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod AliExpress:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapialiexpress'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 2);
            // Stefan 18.12. «automatisch bestellen aus Einkaufsliste»: Taxmod Stock asks first with a dry run, places on his click.
            add_filter('taxmod_supplier_order', [self::class, 'order'], 10, 4);
            // Stufe 2 (Stefan 18.12. «ja vor 1.0»): completes the mail readers' AliExpress proposals and fetches one order on
            // request. No duty row: the platform lists no orders, so new ones still come from the mails (D-965 needs a list).
            add_filter('taxmod_import_sources', static fn (array $sources): array => [...$sources, new AliExpressSource()]);
            // Stefan 18.12. «ja»: the order read over MCP, without the inbox.
            add_action('wp_abilities_api_init', static fn () => (new OrderAbility())->register());
            // After Mail Readers, which registers the same tab at 30, so the API part joins its mail part.
            add_filter('taxmod_config_tabs', [self::class, 'tab'], 31);
            add_action('admin_post_' . self::CONNECT, ListPage::acting(static fn (): string => self::connect()));
            add_action('admin_post_' . self::RETURN, ListPage::acting(static fn (): string => self::comeBack()));
        });
    }

    /**
     * @param array<string, mixed> $tabs
     * @return array<string, mixed>
     */
    public static function tab(mixed $tabs): array
    {
        $tabs  = is_array($tabs) ? $tabs : [];
        $there = is_array($tabs[self::TAB] ?? null) ? $tabs[self::TAB] : [];
        $mail  = isset($there['guide']) && is_callable($there['guide']) ? $there['guide'] : null;
        $tabs[self::TAB] = [
            ...$there,
            'title'   => 'AliExpress',
            'version' => self::VERSION,
            'guide'   => static fn (): string => self::guide() . ($mail === null ? '' : (string) $mail()),
            'render'  => static fn (): string => self::render(),
            'save'    => static fn (array $post): bool|string => self::save($post),
        ];

        return $tabs;
    }

    /**
     * AliExpress's offers appended to those of other suppliers; without keys or grant there are none, on a refusal the
     * reason goes along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query): array
    {
        $offers     = is_array($offers) ? $offers : [];
        $connection = new Connection();

        if ($connection->app()->values() === null || ! $connection->isConnected()) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new AliExpressClient($connection))->search($query)];
        } catch (AliExpressApiError $e) {
            $offers['errors'][AliExpressApi::MERCHANT] = self::message($e);
        }

        return $offers;
    }

    /**
     * `taxmod_supplier_order`: the rows of a shopping list of «AliExpress» as one order. `$dry` answers what would be sent
     * (items, address, paid or not) and sends nothing; otherwise the order is placed and its numbers come back. Another
     * merchant's list passes through untouched.
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return mixed null (not AliExpress) or array{dry: bool, items?: list<array<string, mixed>>, address?: string, pay?: bool, numbers?: list<string>, errors: list<string>}
     */
    public static function order(mixed $answer, string $merchant, array $rows, bool $dry = true, string $reference = ''): mixed
    {
        if (strcasecmp(trim($merchant), AliExpressApi::MERCHANT) !== 0 && stripos($merchant, 'aliexpress') === false) {
            return $answer;
        }

        $settings = self::orderSettings();

        try {
            $items   = AliExpressDropOrder::items($rows);
            $address = AliExpressDropOrder::address($settings['address']);

            if ($dry) {
                return ['dry' => true, 'items' => $items, 'address' => implode(', ', array_filter([$address['contact_person'], $address['address'], $address['zip'] . ' ' . $address['city'], $address['country']])), 'pay' => $settings['pay'], 'errors' => []];
            }

            return ['dry' => false, 'numbers' => (new AliExpressClient(new Connection()))->placeOrder($rows, $address, $reference, $settings['pay']), 'errors' => []];
        } catch (AliExpressApiError $e) {
            return ['dry' => $dry, 'errors' => [self::message($e)]];
        }
    }

    /** @return array{address: array<string, string>, pay: bool} */
    public static function orderSettings(): array
    {
        $kept    = get_option(self::ORDER_OPTION, []);
        $kept    = is_array($kept) ? $kept : [];
        $address = [];

        foreach (AliExpressDropOrder::ADDRESS_FIELDS as $field) {
            $address[$field] = trim((string) ($kept['address'][$field] ?? ''));
        }

        return ['address' => $address, 'pay' => ! empty($kept['pay'])];
    }

    /** The delivery address of API orders, one row per field, and «pay at once». */
    private static function orderRows(): array
    {
        $settings = self::orderSettings();
        $names    = ['contact_person' => __('Name', 'taxapialiexpress'), 'address' => __('Street and number', 'taxapialiexpress'), 'address2' => __('Address line 2', 'taxapialiexpress'),
            'city' => __('City', 'taxapialiexpress'), 'province' => __('State', 'taxapialiexpress'), 'zip' => __('Postcode', 'taxapialiexpress'), 'country' => __('Country (DE)', 'taxapialiexpress'),
            'phone_country' => __('Phone country code (+49)', 'taxapialiexpress'), 'mobile_no' => __('Mobile number', 'taxapialiexpress')];
        $rows     = [];

        foreach ($names as $field => $label) {
            $id     = 'taxapialiexpress_address_' . $field;
            $rows[] = ['label' => $label, 'control' => ListPage::field(InputKind::Line, 'taxapialiexpress_address[' . $field . ']', $settings['address'][$field], ['id' => $id, 'size' => 30]), 'for' => $id];
        }

        $rows[] = ['label' => __('Pay at once', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Flag, 'taxapialiexpress_pay', $settings['pay'] ? '1' : ''),
            'hint' => __('Off: the order is placed unpaid and paid in the AliExpress app. Orders are only placed from «Order via API» on the purchasing page, after its preview.', 'taxapialiexpress')];

        return $rows;
    }

    /** The keys (never shown again once stored), the grant and a test search, which writes nothing. */
    private static function render(): string
    {
        $connection = new Connection();
        $app        = $connection->app();
        $html       = '<h3>' . esc_html__('API', 'taxapialiexpress') . '</h3>';

        if ($app->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored keys no longer open — the salts in wp-config.php changed. Enter them again.', 'taxapialiexpress') . '</p></div>';
        }

        $placeholder = $app->isStored() ? __('stored — leave empty to keep it', 'taxapialiexpress') : '';
        $rows        = $app->fromConstant()
            ? [['label' => __('App key', 'taxapialiexpress'), 'control' => esc_html__('from TAXALIEXPRESS_APP_KEY and TAXALIEXPRESS_APP_SECRET in wp-config.php', 'taxapialiexpress')]]
            : [
                ['label' => __('App key', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Secret, 'taxapialiexpress_key', '', ['id' => 'taxapialiexpress_key', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapialiexpress_key'],
                ['label' => __('App secret', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Secret, 'taxapialiexpress_secret', '', ['id' => 'taxapialiexpress_secret', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapialiexpress_secret', 'hint' => __('From openservice.aliexpress.com › App Console › your app: App Key and App Secret. Both are stored encrypted.', 'taxapialiexpress')],
                ...($app->isStored() ? [['label' => __('Delete the stored keys', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Flag, 'taxapialiexpress_forget')]] : []),
            ];

        $times = $connection->times();
        $grant = $connection->isConnected()
            ? sprintf(
                /* translators: 1: AliExpress account, 2: date the grant ends */
                __('Granted by %1$s, until %2$s.', 'taxapialiexpress'),
                $times['account'] !== '' ? $times['account'] : __('the account', 'taxapialiexpress'),
                $times['refresh_ends'] > 0 ? wp_date((string) get_option('date_format'), $times['refresh_ends']) : wp_date((string) get_option('date_format'), $times['access_ends'])
            )
            : __('No account has granted access yet.', 'taxapialiexpress');

        $rows[] = ['label' => __('Access', 'taxapialiexpress'), 'control' => esc_html($grant) . ($app->values() === null ? '' : ' ' . ListPage::button(
            $connection->isConnected() ? __('Grant again', 'taxapialiexpress') : __('Grant access', 'taxapialiexpress'),
            wp_nonce_url(admin_url('admin-post.php?action=' . self::CONNECT), self::CONNECT),
            icon: 'admin-network'
        ))];
        $rows[] = ['label' => __('Callback URL', 'taxapialiexpress'), 'control' => '<code>' . esc_html(self::returnUrl()) . '</code>', 'hint' => __('Enter this address as the callback URL of the app; AliExpress sends the grant back to it.', 'taxapialiexpress')];
        $rows[] = ['label' => __('Authorization code', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Secret, 'taxapialiexpress_code', '', ['id' => 'taxapialiexpress_code', 'size' => 40]), 'for' => 'taxapialiexpress_code', 'hint' => __('Only when the way back does not work: the «code» from the address AliExpress opened after the grant.', 'taxapialiexpress')];

        if ($connection->isConnected()) {
            $rows[] = ['label' => __('Withdraw the grant', 'taxapialiexpress'), 'control' => ListPage::field(InputKind::Flag, 'taxapialiexpress_disconnect')];
        }

        $html .= ListPage::settings($rows);
        $html .= '<h3>' . esc_html__('Orders via the API', 'taxapialiexpress') . '</h3>' . ListPage::settings(self::orderRows());
        $failed = get_option(AliExpressSource::ERROR_OPTION);

        if (is_array($failed) && isset($failed['order'], $failed['message'])) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
                /* translators: 1: time, 2: order number, 3: the reason */
                __('Last completion failed (%1$s, order %2$s): %3$s', 'taxapialiexpress'),
                (string) ($failed['at'] ?? ''),
                (string) $failed['order'],
                (string) $failed['message']
            )) . '</p></div>';
        }

        $query = isset($_GET['taxapialiexpress_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapialiexpress_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapialiexpress') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'NE555 DIP-8' : $query, ['id' => 'taxapialiexpress_test', 'placeholder' => 'NE555 DIP-8 / 1005006123456789']) . ' '
            . ListPage::button(__('Search', 'taxapialiexpress'), action: 'taxapialiexpress-test') . '</p>';
        // D-1661: the button's act is the page again with the words (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapialiexpress-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-aliexpress.php'), [], self::VERSION, true);

        if ($query === '' || $app->values() === null) {
            return $html;
        }

        try {
            $offers = (new AliExpressClient($connection))->search($query);
        } catch (AliExpressApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 10) as $offer) {
            $rows[] = [\Taxmod\WordPress\Admin\Link::to($offer['url'], $offer['number']), esc_html($offer['description']),
                esc_html($offer['stock'] === null ? '—' : (string) $offer['stock']), esc_html($offer['breaks'][0][1] . ' ' . $offer['currency'])];
        }

        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('Product id', 'taxapialiexpress')], [__('Description', 'taxapialiexpress')],
            [__('In stock', 'taxapialiexpress')], [__('Price', 'taxapialiexpress')]], $rows, __('Nothing found.', 'taxapialiexpress'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the values are sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool|string
    {
        $connection = new Connection();
        $app        = $connection->app();
        $text       = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';

        if (! empty($post['taxapialiexpress_disconnect'])) {
            $connection->disconnect();
        }

        if (! $app->fromConstant()) {
            if (! empty($post['taxapialiexpress_forget'])) {
                $app->forget();
                $connection->disconnect();

                return true;
            }

            $app->save([$text('taxapialiexpress_key'), $text('taxapialiexpress_secret')]);
        }

        if (is_array($post['taxapialiexpress_address'] ?? null)) {
            $address = [];

            foreach (AliExpressDropOrder::ADDRESS_FIELDS as $field) {
                $address[$field] = is_string($post['taxapialiexpress_address'][$field] ?? null) ? trim(sanitize_text_field($post['taxapialiexpress_address'][$field])) : '';
            }

            update_option(self::ORDER_OPTION, ['address' => $address, 'pay' => ! empty($post['taxapialiexpress_pay'])], false);
        }

        $code = $text('taxapialiexpress_code');

        if ($code !== '') {
            try {
                (new AliExpressClient($connection))->connect($code);
            } catch (AliExpressApiError $e) {
                return self::message($e);
            }
        }

        return $app->values() !== null;
    }

    /** Off to AliExpress, where the account owner grants the app access; the state stands in for the nonce on the way back. */
    private static function connect(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('You may not change the AliExpress connection.', 'taxapialiexpress'));
        }

        check_admin_referer(self::CONNECT);
        [$key] = (new Connection())->app()->values() ?? ListPage::fail(self::message(AliExpressApiError::noKey()));
        $state = wp_generate_password(32, false);
        set_transient(self::STATE . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS);

        // AliExpress's own host, which wp_safe_redirect would refuse.
        wp_redirect(AliExpressApi::authorizeUrl($key, self::returnUrl(), $state));
        exit;
    }

    /** AliExpress sends the owner back here with `code` and `state`. */
    private static function comeBack(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('You may not change the AliExpress connection.', 'taxapialiexpress'));
        }

        $key      = self::STATE . get_current_user_id();
        $expected = (string) get_transient($key);
        delete_transient($key);
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash((string) $_GET['state'])) : '';
        $code  = isset($_GET['code']) ? sanitize_text_field(wp_unslash((string) $_GET['code'])) : '';

        if ($expected === '' || ! hash_equals($expected, $state)) {
            ListPage::fail(__('This answer from AliExpress does not belong to a grant you started. Please grant access again.', 'taxapialiexpress'), self::settingsUrl());
        }

        if ($code === '') {
            ListPage::fail(__('AliExpress sent no code — the grant was declined or cancelled.', 'taxapialiexpress'), self::settingsUrl());
        }

        try {
            (new AliExpressClient(new Connection()))->connect($code);
        } catch (AliExpressApiError $e) {
            ListPage::fail(self::message($e), self::settingsUrl());
        }

        return self::settingsUrl();
    }

    private static function returnUrl(): string
    {
        return admin_url('admin-post.php?action=' . self::RETURN);
    }

    private static function settingsUrl(): string
    {
        return \Taxmod\WordPress\Admin\SettingsScreen::tabUrl(self::TAB);
    }

    public static function message(AliExpressApiError $e): string
    {
        return match ($e->reason) {
            'no_key'        => __('No AliExpress app key stored.', 'taxapialiexpress'),
            'not_connected' => __('No AliExpress account has granted access, or the grant ran out: grant access again.', 'taxapialiexpress'),
            'empty_query'   => __('Nothing to search for.', 'taxapialiexpress'),
            'busy'          => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapialiexpress'),
            /* translators: %s: the calls allowed per day */
            'day_used'      => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapialiexpress'), $e->detail),
            /* translators: %s: AliExpress's message */
            'refused'       => sprintf(__('AliExpress refused: %s', 'taxapialiexpress'), $e->detail),
            /* translators: %s: the transport error */
            default         => sprintf(__('AliExpress not reachable: %s', 'taxapialiexpress'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('At openservice.aliexpress.com, sign in with the AliExpress account, create an app of the kind «Dropshipping» and enter the callback URL shown under «API».', 'taxapialiexpress') . '</li><li>'
            . esc_html__('Enter its app key and app secret under «API» and save.', 'taxapialiexpress') . '</li><li>'
            . esc_html__('Click «Grant access» and allow the app on AliExpress’s page; you come back here.', 'taxapialiexpress') . '</li><li>'
            . esc_html__('Try the test search, with words or an AliExpress product id.', 'taxapialiexpress') . '</li></ol><p>'
            . esc_html__('In the inbox, AliExpress proposals from the mails get unit prices, shop and tracking numbers from the API; «Fetch this order» brings one order by its number with its status.', 'taxapialiexpress') . '</p><p>'
            . esc_html__('The purchasing page of Taxmod Stock then shows AliExpress offers per position: price per variant in euro for Germany, shipping not included. A search is kept for an hour. Nothing is ordered through the API.', 'taxapialiexpress') . '</p>';
    }
}
