<?php declare(strict_types=1);

namespace Shopproof\Compliance\Support;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * One optional question on the Shopproof page once setup is done: "How did you find Shopproof?",
 * the same as in the WooCommerce plugin and the Shopify app. The answer is one key from a short
 * fixed list. Nothing is sent until the merchant presses "Send answer"; then the shop's server
 * opens one page on shopproof.app, /found/shopware/<answer>/. The address holds only the platform
 * and the answer; the request carries no shop address, no cookies and no personal data. "Do not
 * ask" hides it for good. The state ('' or 'sent' or 'never') is one system config value
 * (CONFIG), kept by the controller and removed on uninstall with the plugin's other settings.
 */
final class FoundAsk
{
    public const CONFIG = 'ShopproofCompliance.foundAsk';
    public const ENDPOINT = 'https://shopproof.app/found/shopware/';

    /** Answer keys in the order shown; they match the pages on shopproof.app. */
    public const ANSWERS = ['listing', 'agency', 'deadline-page', 'community', 'press', 'mcp', 'other'];

    public function __construct(private readonly ClientInterface $client)
    {
    }

    public static function clean(mixed $stored): string
    {
        return \in_array($stored, ['sent', 'never'], true) ? $stored : '';
    }

    public static function url(string $answer): string
    {
        return \in_array($answer, self::ANSWERS, true) ? self::ENDPOINT . $answer . '/' : '';
    }

    /** Sends one answer. True when shopproof.app took it (HTTP 200). */
    public function send(string $answer): bool
    {
        $url = self::url($answer);
        if ($url === '') {
            return false;
        }
        try {
            $response = $this->client->request('GET', $url, [
                'timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => ['User-Agent' => 'Shopproof (Shopware plugin)'],
            ]);
        } catch (GuzzleException) {
            return false;
        }

        return $response->getStatusCode() === 200;
    }
}
