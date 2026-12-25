<?php declare(strict_types=1);

namespace Shopproof\Compliance\Withdrawal;

use Psr\Cache\CacheItemPoolInterface;
use Shopproof\Compliance\Cancel\CancelService;

/**
 * Limits for the item picker's lookups, as in the WooCommerce plugin since 0.42.2. A limit per
 * connection alone is not enough: anyone with many addresses (an IPv6 line, or a shop whose
 * trusted proxies let a made-up X-Forwarded-For through) could try order numbers in bulk against
 * a known email address. So lookups by order number also count per email address, whatever
 * connection they come from, and the shop stops lookups by number for the rest of the hour after
 * MISS_LIMIT of them found nothing. Signed links from the order emails are not limited this way.
 * Addresses and emails are kept only as keyed hashes in the shop's cache, until the hour is over.
 */
final class ItemLookupLimits
{
    /** Lookups per connection an hour (an IPv6 connection counts by its /64). */
    public const CONNECTION_LIMIT = 20;
    /** Lookups by order number for one email address an hour, from any connection. */
    public const EMAIL_LIMIT = 10;
    /** Lookups by order number that found nothing, across the shop, an hour. */
    public const MISS_LIMIT = 200;

    private const MISS_KEY = 'shopproof_items_miss';

    public function __construct(private readonly CacheItemPoolInterface $cache, private readonly string $secret)
    {
    }

    public function connection(string $ip, int $now): bool
    {
        return LookupLimit::allow($this->cache, 'shopproof_items_' . $this->hash(CancelService::visitor($ip)), $now, self::CONNECTION_LIMIT);
    }

    /**
     * Whether a lookup by order number for this email may run now. Counts the try for the email.
     */
    public function byNumber(string $email, int $now): bool
    {
        if (LookupLimit::used($this->cache, self::MISS_KEY, $now) >= self::MISS_LIMIT) {
            return false;
        }

        return LookupLimit::allow($this->cache, 'shopproof_items_email_' . $this->hash(self::email($email)), $now, self::EMAIL_LIMIT);
    }

    /**
     * Counts a lookup by order number that found no order.
     */
    public function miss(int $now): void
    {
        LookupLimit::allow($this->cache, self::MISS_KEY, $now, \PHP_INT_MAX);
    }

    /**
     * One address for the limit: trimmed, lower case, without a +tag.
     */
    public static function email(string $email): string
    {
        return (string) preg_replace('/\+[^@]*@/', '@', mb_strtolower(trim($email)));
    }

    private function hash(string $value): string
    {
        return substr(hash_hmac('sha256', $value, 'shopproof-items|' . $this->secret), 0, 32);
    }
}
