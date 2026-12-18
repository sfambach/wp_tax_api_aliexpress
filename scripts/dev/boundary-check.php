<?php declare(strict_types=1);

/**
 * Drives the boundary with the modeller's real vault and limited port, WordPress's storage and HTTP replaced by arrays:
 * keys saved sealed, a grant's code turned into sealed tokens, a search through the filter `taxmod_supplier_offers`, a
 * renewal when the access token runs out, and a refusal reaching the page as `errors`. Every call AliExpress gets is
 * checked for its signature. No network, no database: `php scripts/dev/boundary-check.php`.
 */

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);

$options = [];
$sent    = [];
$answers = [];

function get_option(string $name, mixed $default = false): mixed { global $options; return $options[$name] ?? $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool { global $options; $options[$name] = $value; return true; }
function add_option(string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null): bool { return update_option($name, $value); }
function delete_option(string $name): bool { global $options; unset($options[$name]); return true; }
function get_transient(string $name): mixed { return get_option('_t_' . $name); }
function set_transient(string $name, mixed $value, int $expires = 0): bool { return update_option('_t_' . $name, $value); }
function delete_transient(string $name): bool { return delete_option('_t_' . $name); }
function wp_salt(string $scheme = 'auth'): string { return str_repeat('s', 64); }
function sanitize_text_field(string $text): string { return trim(strip_tags($text)); }
function __(string $text, string $domain = 'default'): string { return $text; }
function esc_html__(string $text, string $domain = 'default'): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text); }
function current_time(string $type): int|string { return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s'); }
function wp_cache_get(string $key, string $group = ''): mixed { return false; }
function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool { return true; }
function wp_cache_delete(string $key, string $group = ''): bool { return true; }
function sanitize_key(string $key): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $key)); }
function wp_date(string $format, ?int $time = null): string { return gmdate($format, $time ?? time()); }
function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }
class WP_Error { public function __construct(public string $code = '', public string $message = '') {} }
function wp_remote_request(string $url, array $args): array
{
    global $sent, $answers;
    $sent[] = ['url' => $url] + $args;

    return array_shift($answers) ?? ['response' => ['code' => 500], 'body' => ''];
}
function wp_remote_retrieve_response_code(array $answer): int { return (int) $answer['response']['code']; }
function wp_remote_retrieve_body(array $answer): string { return (string) $answer['body']; }
function wp_remote_retrieve_header(array $answer, string $name): string { return ''; }

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use TaxApiAliexpress\Core\AliExpressApi;
use TaxApiAliexpress\WordPress\AliExpressClient;
use TaxApiAliexpress\WordPress\Connection;
use TaxApiAliexpress\WordPress\AliExpressSource;
use TaxApiAliexpress\WordPress\Plugin;
use TaxApiAliexpress\WordPress\OrderAbility;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;

$failed = 0;
$check  = static function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
};
$answer = static fn (array $json): array => ['response' => ['code' => 200], 'body' => (string) json_encode($json)];
$signed = static function (array $call, string $api): bool {
    parse_str((string) $call['body'], $fields);

    return isset($fields['sign']) && hash_equals(AliExpressApi::sign($api, $fields, 'app-secret'), (string) $fields['sign']);
};
$fixture = static fn (string $name): array => json_decode((string) file_get_contents($root . '/tests/Core/fixtures/' . $name), true);

$connection = new Connection();
$connection->app()->save(['app-key', 'app-secret']);
$check('app key and secret are kept sealed, not as typed', $connection->app()->values() === ['app-key', 'app-secret'] && ! str_contains(serialize($options), 'app-secret'));
$check('without a grant the purchasing page gets nothing from AliExpress', Plugin::offers(['list' => [['merchant' => 'TME']]], 'NE555') === ['list' => [['merchant' => 'TME']]]);

$answers = [$answer(['code' => '0', 'access_token' => 'acc-1', 'refresh_token' => 'ref-1', 'expire_time' => (time() + 86400) * 1000, 'refresh_token_valid_time' => (time() + 30 * 86400) * 1000, 'account' => 'buyer'])];
$account = (new AliExpressClient($connection))->connect('grant-code');
$check('the code becomes tokens', $account === 'buyer' && $connection->tokens()['access'] === 'acc-1' && $connection->isConnected());
$check('the token call goes to /rest/auth/token/create, signed with the path', $sent[0]['url'] === 'https://api-sg.aliexpress.com/rest/auth/token/create' && $signed($sent[0], AliExpressApi::CREATE));
$check('tokens are sealed in the vault', ! str_contains(serialize($options), 'acc-1') && ! str_contains(serialize($options), 'ref-1'));

$answers = [$answer($fixture('text-search-ne555.json'))];
$offers  = Plugin::offers(['list' => [['merchant' => 'TME']]], 'NE555 DIP-8');
parse_str((string) $sent[1]['body'], $call);
$check('a search adds AliExpress offers to those of others', count($offers['list']) === 4 && $offers['list'][1]['merchant'] === 'AliExpress' && $offers['list'][1]['currency'] === 'EUR' && ! isset($offers['errors']));
$check('the search is a signed business call with the session', $sent[1]['url'] === 'https://api-sg.aliexpress.com/sync' && $call['method'] === AliExpressApi::SEARCH && $call['session'] === 'acc-1' && $signed($sent[1], AliExpressApi::SEARCH));
$before = count($sent);
Plugin::offers([], 'NE555 DIP-8');
$check('the same search within the hour asks AliExpress nothing', count($sent) === $before);

$times = get_option('taxmod_aliexpress_token_times');
update_option('taxmod_aliexpress_token_times', ['access_ends' => time() + 60] + $times);
$answers = [$answer(['code' => '0', 'access_token' => 'acc-2', 'expires_in' => 86400]), $answer($fixture('product-get.json'))];
$offers  = Plugin::offers([], '1005001234567890');
parse_str((string) end($sent)['body'], $call);
$check('a running-out token is renewed first, the refresh token kept', $connection->tokens()['access'] === 'acc-2' && $connection->tokens()['refresh'] === 'ref-1' && str_ends_with($sent[count($sent) - 2]['url'], '/auth/token/refresh'));
$check('a product id asks for that product with the new session', $call['method'] === AliExpressApi::PRODUCT && $call['session'] === 'acc-2' && count($offers['list']) === 2);

$answers = [$answer(['error_response' => ['code' => '27', 'msg' => 'Invalid session']])];
$offers  = Plugin::offers(['list' => []], 'LM317 TO-220');
$check('a refusal reaches the page under errors', ($offers['errors']['AliExpress'] ?? '') === 'AliExpress refused: Invalid session (27)', (string) json_encode($offers));

// Stufe 2: the inbox's search brings one order, its completion fills a mail's proposal; both ask the platform once.
$number  = '3066724283617970';
$answers = [$answer($fixture('order-get.json'))];
$source  = new AliExpressSource();
$batch   = $source->search(' ' . $number . ' ');
parse_str((string) end($sent)['body'], $call);
$check('«Fetch this order» brings the order with its status, signed, with the session', count($batch->proposals) === 1 && $batch->proposals[0]->proposal->kind === ProposalKind::Shipped
    && $call['method'] === 'aliexpress.trade.ds.order.get' && $call['session'] === 'acc-2' && $signed(end($sent), 'aliexpress.trade.ds.order.get'));
$before = count($sent);
$done   = $source->enrich(new OrderProposal('AliExpress', $number, ProposalKind::Ordered, null, 'EUR', [new ProposalLine('NE555 DIP-8 Timer IC', 2.0), new ProposalLine('DIP-8 IC Sockel Präzision', 1.0)], total: '4.47'));
$check('the completion of the mail proposal comes from the kept answer and adds prices and tracking', count($sent) === $before && $done !== null
    && array_map(static fn (ProposalLine $l): ?string => $l->unitPrice, $done->lines) === ['1.29', '1.89'] && $done->trackingNumbers === ['LP00123456789012']);
$answers = [$answer(['error_response' => ['code' => '27', 'msg' => 'Invalid session']])];
$check('a failed completion leaves the proposal and is shown in the tab', $source->enrich(new OrderProposal('AliExpress', '3066724283617971', ProposalKind::Ordered)) === null
    && (get_option(AliExpressSource::ERROR_OPTION)['order'] ?? '') === '3066724283617971');
try {
    $source->search('W2026');
    $check('a search for something that is no AliExpress number is refused', false);
} catch (\InvalidArgumentException) {
    $check('a search for something that is no AliExpress number is refused', true);
}

// The read ability (MCP): the order from the kept answer, no address values, a bad number answers its own error.
$before = count($sent);
$read   = (new OrderAbility())->run(['orders' => [$number, '12345']]);
$check('the read ability gives status, tracking and lines from the kept answer, a bad number its error', count($sent) === $before && is_array($read)
    && $read['orders'][$number]['tracking'] === ['LP00123456789012'] && count($read['orders'][$number]['items']) === 2 && isset($read['orders']['12345']['error']), (string) json_encode($read));

$connection->disconnect();
$check('without a grant the read ability refuses as a whole', (new OrderAbility())->run(['orders' => [$number]]) instanceof WP_Error);
$check('withdrawing the grant drops the tokens, the app keys stay', ! $connection->isConnected() && $connection->tokens() === null && $connection->app()->values() !== null);

echo $failed === 0 ? "boundary-check: green\n" : "boundary-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
