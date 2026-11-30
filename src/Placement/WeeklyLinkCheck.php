<?php declare(strict_types=1);

namespace Shopproof\Compliance\Placement;

use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Runs the weekly link check (see LinkCheck) on the home page and a product page of every active
 * storefront that has a withdrawal page. Opens only the shop's own storefront addresses.
 */
class WeeklyLinkCheck
{
    public function __construct(
        private readonly PlacementPages $pages,
        private readonly SystemConfigService $config,
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{time: int, found: int, missing: int, unchecked: int}|null null when no storefront has a withdrawal page yet
     */
    public function run(?int $now = null): ?array
    {
        $now ??= time();
        $collected = $this->pages->collect($now);
        $channels = array_values(array_filter($collected['channels'], static fn (array $c): bool => $c['paths'] !== []));
        if ($channels === []) {
            return null;
        }
        $result = self::tally($channels, $collected['labels'], $now, fn (string $url): ?string => StorefrontPage::get($this->client, $this->logger, $url));
        $this->config->set(LinkCheck::CONFIG, $result);

        return $result;
    }

    /**
     * Count the home and product pages of each storefront: a page that did not open or could not
     * be read is not checked, never missing. Pure apart from $open.
     *
     * @param list<array{paths: list<string>, pages: list<array{key: string, url: string}>}> $channels
     * @param list<string> $labels
     * @param callable(string): ?string $open the page HTML, or null when it did not open
     *
     * @return array{time: int, found: int, missing: int, unchecked: int}
     */
    public static function tally(array $channels, array $labels, int $now, callable $open): array
    {
        $result = ['time' => $now, 'found' => 0, 'missing' => 0, 'unchecked' => 0];
        foreach ($channels as $channel) {
            foreach ($channel['pages'] as $page) {
                if (!\in_array($page['key'], ['home', 'product'], true)) {
                    continue;
                }
                $html = $open($page['url']);
                $found = $html === null ? null : LinkCheck::hasLink($html, $channel['paths'], $labels, $page['url']);
                if ($found === null) {
                    ++$result['unchecked'];
                } elseif ($found) {
                    ++$result['found'];
                } else {
                    ++$result['missing'];
                }
            }
        }

        return $result;
    }
}
