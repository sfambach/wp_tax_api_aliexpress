<?php declare(strict_types=1);

namespace TaxApiAliexpress\Core;

/**
 * Why an AliExpress call gave no answer; the boundary words it (code plus detail, no user text in the core).
 */
final class AliExpressApiError extends \RuntimeException
{
    private function __construct(public readonly string $reason, public readonly string $detail)
    {
        parent::__construct($reason . ': ' . $detail);
    }

    public static function emptyQuery(): self
    {
        return new self('empty_query', '');
    }

    public static function noKey(): self
    {
        return new self('no_key', '');
    }

    /** App key and secret are stored, but no AliExpress account has granted the app access yet (or the grant ran out). */
    public static function notConnected(): self
    {
        return new self('not_connected', '');
    }

    /** The calls of the day are used up (D-1713). */
    public static function dayUsed(int $perDay): self
    {
        return new self('day_used', (string) $perDay);
    }

    /** AliExpress answered «too many» a moment ago; it is left alone for a minute (D-1713). */
    public static function busy(): self
    {
        return new self('busy', '');
    }

    /** AliExpress answered with an error, or the app was refused. */
    public static function refused(string $message): self
    {
        return new self('refused', $message);
    }

    public static function unreachable(string $message): self
    {
        return new self('unreachable', $message);
    }
}
