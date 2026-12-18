<?php declare(strict_types=1);

namespace TaxApiAliexpress\WordPress;

use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;

/**
 * What the connection keeps: app key and secret, and the tokens of the account's grant, all sealed in the modeller's vault
 * (D-951; key and secret may come from wp-config.php, D-944). Only the ends of the tokens and the account name stand in a
 * plain option, so the tab can say how long the grant holds without opening the vault.
 */
final class Connection
{
    private const TIMES = 'taxmod_aliexpress_token_times';

    public function app(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_aliexpress_app_key', 'aliexpress', 'TAXALIEXPRESS_APP_KEY'),
            new StoredSecret('taxmod_aliexpress_app_secret', 'aliexpress', 'TAXALIEXPRESS_APP_SECRET'),
        );
    }

    /** Both tokens in one sealed JSON text: they are only ever used together. */
    private function sealed(): StoredSecret
    {
        return new StoredSecret('taxmod_aliexpress_tokens', 'aliexpress');
    }

    /** @return array{access: string, refresh: string, access_ends: int, refresh_ends: int, account: string}|null */
    public function tokens(): ?array
    {
        $tokens = json_decode((string) $this->sealed()->value(), true);

        if (! is_array($tokens) || ! is_string($tokens['access'] ?? null) || $tokens['access'] === '') {
            return null;
        }

        return ['access' => $tokens['access'], 'refresh' => is_string($tokens['refresh'] ?? null) ? $tokens['refresh'] : ''] + $this->times();
    }

    /** @return array{access_ends: int, refresh_ends: int, account: string} */
    public function times(): array
    {
        $times = get_option(self::TIMES, []);
        $times = is_array($times) ? $times : [];

        return ['access_ends' => (int) ($times['access_ends'] ?? 0), 'refresh_ends' => (int) ($times['refresh_ends'] ?? 0), 'account' => (string) ($times['account'] ?? '')];
    }

    /** @param array{access: string, refresh: string, access_ends: int, refresh_ends: int, account: string} $tokens */
    public function keep(#[\SensitiveParameter] array $tokens): void
    {
        $this->sealed()->save((string) json_encode(['access' => $tokens['access'], 'refresh' => $tokens['refresh']]));
        $account = $tokens['account'] !== '' ? $tokens['account'] : $this->times()['account'];
        update_option(self::TIMES, ['access_ends' => $tokens['access_ends'], 'refresh_ends' => $tokens['refresh_ends'], 'account' => $account], false);
    }

    public function isConnected(): bool
    {
        return $this->sealed()->slot()->isStored();
    }

    /** Drops the grant (the app keys stay). */
    public function disconnect(): void
    {
        $this->sealed()->forget();
        delete_option(self::TIMES);
    }
}
