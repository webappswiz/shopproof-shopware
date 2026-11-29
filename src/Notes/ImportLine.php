<?php declare(strict_types=1);

namespace Shopproof\Compliance\Notes;

use Shopproof\Compliance\Setup\NonEuChecklist;

/**
 * Import charges line (decision 0054, rule EU-NE-04): shops that ship from outside the EU say
 * before the order whether import VAT and customs are included in the price or may be due on
 * delivery (Art. 6(1)(e) of Directive 2011/83/EU, with Art. 8(2) for the order page). One line in
 * the storefront language below the price, above the Go to checkout button in the cart and at the
 * top of the checkout page. Same wording as the Shopify app and the WooCommerce plugin.
 *
 * Shopware knows the shopper's country once they sign in or enter an address. A shopper whose
 * country is not known yet sees the line, because it is true for every buyer; a shopper known to
 * be outside the EU and EEA does not. Off by default. Pure, unit tested alone.
 */
final class ImportLine
{
    public const CONFIG = 'importNote';

    public const CHOICES = ['checkout', 'delivery'];

    private function __construct()
    {
    }

    /**
     * The shop's choice: '', 'checkout' or 'delivery'.
     */
    public static function choice(mixed $value): string
    {
        return \is_string($value) && \in_array($value, self::CHOICES, true) ? $value : '';
    }

    /**
     * The line, or '' when it is off or the shopper is known to be outside the EU and EEA.
     *
     * @param string|null $country The shopper's country code, or null while it is not known.
     */
    public static function text(mixed $choice, ?string $country, NotesTexts $texts, string $lang): string
    {
        $choice = self::choice($choice);
        if ($choice === '') {
            return '';
        }
        if ($country !== null && $country !== '' && !\in_array(strtoupper($country), NonEuChecklist::EEA, true)) {
            return '';
        }

        return $texts->text($choice === 'checkout' ? 'notices.importCheckout' : 'notices.importDelivery', $lang);
    }
}
