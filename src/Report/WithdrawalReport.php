<?php declare(strict_types=1);

namespace Shopproof\Compliance\Report;

use Shopproof\Compliance\Setup\ShopDetails;
use Shopproof\Compliance\Withdrawal\OrderEmailLine;
use Shopproof\Compliance\Withdrawal\WithdrawalClock;
use Shopproof\Compliance\Withdrawal\WithdrawalStore;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The free withdrawal report PDF (decision 0059), as in the WooCommerce plugin and the Shopify app:
 * every withdrawal received in a period, with when it arrived, when the goods came back, when the
 * refund was due and when it went out. Made on request from the stored records and not kept.
 * Customer names and email addresses only when the merchant ticks the box. The hash-chained proof
 * pack stays in Shopproof Pro; the PDF carries no advert, since shops send it to others.
 *
 * Shopware sends the confirmation email to the customer itself and Shopproof keeps no record of
 * it, so this report has no receipt email column and the guide says why. Texts in the admin's
 * language (withdrawal-report.json); the built-in PDF writer covers Polish letters too.
 */
class WithdrawalReport
{
    public const DEFAULT_DAYS = 90;

    public const MAX_DAYS = 731;

    private const PAGE = 100;

    /** @var array<string, array<string, string|list<string>>>|null */
    private static ?array $texts = null;

    public function __construct(
        private readonly WithdrawalStore $store,
        private readonly ShopDetails $shop,
        private readonly SystemConfigService $config,
    ) {
    }

    /**
     * The report as a PDF for a period (days in the zone, both included).
     */
    public function pdf(string $from, string $to, bool $people, string $lang, \DateTimeZone $zone, ?int $now = null): string
    {
        $now ??= time();
        $days = OrderEmailLine::period($this->config->getInt('ShopproofCompliance.config.withdrawalDays'));
        $items = [];
        $page = 1;
        do {
            // Newest first: stop at the first page that reaches back before the period.
            $list = $this->store->list($page, self::PAGE, '', $zone, $days);
            $older = false;
            foreach ($list['items'] as $item) {
                $day = self::day(\is_string($item['submittedAt'] ?? null) ? $item['submittedAt'] : '', $zone);
                if ($day !== '' && $day < $from) {
                    $older = true;
                    continue;
                }
                if ($day === '' || $day <= $to) {
                    $items[] = $item;
                }
            }
            ++$page;
        } while (!$older && \count($list['items']) === self::PAGE);

        return self::build($this->shop->get(null), $from, $to, $people, $lang, $zone, array_reverse($items), $days, $now);
    }

    /**
     * The admin's language for the report texts, English when there are none.
     */
    public static function lang(string $locale): string
    {
        $lang = strtolower(substr($locale, 0, 2));

        return isset(self::texts()[$lang]) ? $lang : 'en';
    }

    /**
     * A Y-m-d day, or '' when it is not a real day.
     */
    public static function validDay(mixed $day): string
    {
        return WithdrawalClock::cleanDate($day);
    }

    /**
     * The period to report: the last 90 days by default, days swapped when given the wrong way
     * round, never after today and never longer than two years.
     *
     * @return array{from: string, to: string}
     */
    public static function period(mixed $from, mixed $to, string $today): array
    {
        $to = self::validDay($to);
        $to = $to === '' || $to > $today ? $today : $to;
        $from = self::validDay($from);
        $from = $from === '' ? WithdrawalClock::addDays($to, -(self::DEFAULT_DAYS - 1)) : $from;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $earliest = WithdrawalClock::addDays($to, -(self::MAX_DAYS - 1));
        if ($from < $earliest) {
            $from = $earliest;
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * What happened to the refund, by the same rule as the WooCommerce plugin, the Shopify app
     * and the proof log's on_time field (decision 0051). Refunded on or before the due day:
     * on_time. Refunded later: late when the clock counts from the order or the goods are back,
     * else check (the shop may wait for the goods or proof of sending, Art. 13(3), which
     * Shopproof cannot see). Not refunded: open (due later or today), waiting, overdue (due before today) or
     * no_clock. Unknown when there is no clock.
     *
     * @param array{refund: string, refundDue: string, refunded: string, basis: string, goodsBack: string}|null $clock
     */
    public static function result(?array $clock, string $refundDay = ''): string
    {
        if ($clock === null) {
            return $refundDay !== '' ? 'check' : 'unknown';
        }
        $refunded = $clock['refunded'] !== '' ? $clock['refunded'] : $refundDay;
        $due = $clock['refundDue'];
        if ($refunded !== '') {
            if ($due !== '' && $refunded <= $due) {
                return 'on_time';
            }

            return $due === '' || ($clock['basis'] !== 'order' && $clock['goodsBack'] === '') ? 'check' : 'late';
        }

        return match ($clock['refund']) {
            'due', 'today' => 'open',
            'waiting' => 'waiting',
            'overdue' => 'overdue',
            'none' => 'no_clock',
            default => 'unknown',
        };
    }

    /**
     * Counts for the summary: late counts late and check; open counts open, waiting and
     * overdue; other counts no_clock and unknown.
     *
     * @param list<string> $results
     *
     * @return array{total: int, onTime: int, late: int, open: int, overdue: int, other: int}
     */
    public static function tally(array $results): array
    {
        $out = ['total' => \count($results), 'onTime' => 0, 'late' => 0, 'open' => 0, 'overdue' => 0, 'other' => 0];
        foreach ($results as $result) {
            if ($result === 'on_time') {
                ++$out['onTime'];
            } elseif ($result === 'late' || $result === 'check') {
                ++$out['late'];
            } elseif (\in_array($result, ['open', 'waiting', 'overdue'], true)) {
                ++$out['open'];
                if ($result === 'overdue') {
                    ++$out['overdue'];
                }
            } else {
                ++$out['other'];
            }
        }

        return $out;
    }

    public static function resultText(string $result, string $window, string $lang): string
    {
        return self::t(match ($result) {
            'on_time' => 'Refunded on time',
            'late' => 'Refunded late',
            'check' => 'Refunded after the due day: check (goods not marked back)',
            'open' => 'Open',
            'waiting' => 'Open: waiting for the goods',
            'overdue' => 'Overdue',
            'no_clock' => $window === 'late' ? 'Withdrawal sent after the deadline' : 'Check: the right may not apply',
            default => 'Not known',
        }, $lang);
    }

    /**
     * The day of a stored time in a zone, '' when it cannot be read.
     */
    public static function day(string $time, \DateTimeZone $zone, string $format = 'Y-m-d'): string
    {
        if ($time === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($time))->setTimezone($zone)->format($format);
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * One withdrawal from WithdrawalStore::list() as a table row.
     *
     * @param array<string, mixed> $item
     *
     * @return array{cells: list<string>, result: string, period: int}
     */
    public static function row(array $item, bool $people, string $lang, \DateTimeZone $zone, int $defaultDays): array
    {
        $s = static fn (mixed $v): string => \is_scalar($v) ? trim((string) $v) : '';
        $clock = self::clock($item['clock'] ?? null);
        $refundSent = self::day($s($item['refundSentAt'] ?? ''), $zone);
        $result = self::result($clock, $refundSent);
        $refunded = $clock !== null && $clock['refunded'] !== '' ? $clock['refunded'] : $refundSent;
        $back = self::day($s($item['returnArrivedAt'] ?? ''), $zone);
        if ($back === '' && $clock !== null) {
            $back = $clock['goodsBack'];
        }
        $received = self::day($s($item['submittedAt'] ?? ''), $zone, 'Y-m-d H:i');
        $order = $s($item['orderNumber'] ?? '') !== '' ? $s($item['orderNumber']) : $s($item['contractNumber'] ?? '');
        $order = $order !== '' ? $order : '-';
        $items = trim((string) preg_replace('/\s*\n\s*/', ', ', $s($item['items'] ?? '')));
        $cells = [$received !== '' ? $received : '-', $items !== '' ? $order . ': ' . $items : $order];
        if ($people) {
            $cells[] = trim($s($item['firstName'] ?? '') . ' ' . $s($item['lastName'] ?? '') . ' ' . $s($item['email'] ?? ''));
        }
        $noClock = $clock === null || $result === 'no_clock' || $clock['refund'] === 'none';
        array_push(
            $cells,
            $back !== '' ? $back : '-',
            $noClock ? '-' : $clock['refundDue'],
            $refunded !== '' ? $refunded : '-',
            self::resultText($result, $clock['window'] ?? '', $lang)
        );
        $period = \is_int($item['periodDays'] ?? null) && $item['periodDays'] > 0 ? $item['periodDays'] : $defaultDays;

        return ['cells' => $cells, 'result' => $result, 'period' => max(WithdrawalClock::DAYS, $period)];
    }

    /**
     * The report as a PDF from the shop details and the withdrawals in the period, oldest first.
     *
     * @param array{name: string, street: string, zip: string, city: string, country: string, email: string, url: string} $shop
     * @param list<array<string, mixed>> $items
     */
    public static function build(array $shop, string $from, string $to, bool $people, string $lang, \DateTimeZone $zone, array $items, int $defaultDays, int $now): string
    {
        $t = static fn (string $text): string => self::t($text, $lang);
        $made = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d H:i');
        $name = trim($shop['name']);
        $site = $shop['url'] !== '' ? (string) (parse_url($shop['url'], \PHP_URL_HOST) ?: $shop['url']) : $name;
        $town = trim($shop['zip'] . ' ' . $shop['city']);
        $address = implode(', ', array_values(array_filter([trim($shop['street']), $town, trim($shop['country'])], static fn (string $v): bool => $v !== '')));

        $rows = [];
        $results = [];
        $periods = [];
        foreach ($items as $item) {
            $row = self::row($item, $people, $lang, $zone, $defaultDays);
            $rows[] = $row['cells'];
            $results[] = $row['result'];
            $periods[] = $row['period'];
        }
        $count = self::tally($results);
        $periods = array_values(array_unique($periods));
        sort($periods);
        if ($periods === []) {
            $periods = [max(WithdrawalClock::DAYS, $defaultDays)];
        }

        $pdf = new Pdf(
            \sprintf($t('Withdrawal report for %s'), $site !== '' ? $site : 'Shopware'),
            \sprintf($t('Withdrawal report, %1$s, made %2$s. Technical help, not legal advice.'), $site !== '' ? $site : 'Shopware', $made)
        );
        $pdf->title($t('Withdrawal report'));
        $pdf->space(6);
        $facts = [];
        if ($name !== '' || $shop['url'] !== '') {
            $facts[] = [$t('Shop'), $name !== '' && $shop['url'] !== '' ? $name . ' (' . $shop['url'] . ')' : ($name !== '' ? $name : $shop['url'])];
        }
        if ($address !== '') {
            $facts[] = [$t('Address'), $address];
        }
        $facts[] = [$t('Period'), \sprintf($t('%1$s to %2$s'), $from, $to)];
        $facts[] = [$t('Withdrawal period'), \sprintf($t('%s days'), implode(', ', $periods))];
        $facts[] = [$t('Time zone'), $zone->getName()];
        $facts[] = [$t('Made'), $made];
        $pdf->facts($facts);
        $pdf->space(12);
        $pdf->paragraph($t('This report lists every withdrawal the shop received through Shopproof in the period, and how each was handled: when it arrived, when the goods came back, when the refund was due and when it went out. The refund is due 14 days after the withdrawal arrived; the shop may wait until the goods are back or the customer shows they were sent (Directive 2011/83/EU, Article 13).'), 9.5, false, 0.0, Pdf::MUTED);

        $pdf->heading($t('Summary'));
        if ($count['total'] === 0) {
            $pdf->status($t('No withdrawals arrived in this period.'), true);
        } elseif ($count['overdue'] > 0) {
            $pdf->status(\sprintf(self::plural(['%d refund was overdue when this report was made.', '%d refunds were overdue when this report was made.'], $count['overdue'], $lang), $count['overdue']), false);
        } else {
            $pdf->status($t('No refund was overdue when this report was made.'), true);
        }
        $pdf->space(10);
        $pdf->tiles([
            [(string) $count['total'], $t('Withdrawals received')],
            [(string) $count['onTime'], $t('Refunded on time')],
            [(string) $count['late'], $t('Refunded late or to check')],
            [(string) $count['open'], $t('Still open')],
        ]);
        if ($count['other'] > 0) {
            $pdf->space(8);
            $pdf->paragraph(\sprintf(self::plural([
                '%d withdrawal has no refund clock: it was sent after the deadline, the right may not apply, or the record has no readable time. See the table.',
                '%d withdrawals have no refund clock: they were sent after the deadline, the right may not apply, or the record has no readable time. See the table.',
            ], $count['other'], $lang), $count['other']), 9.5);
        }

        $pdf->heading($t('Withdrawals'));
        $headers = [$t('Received'), $t('Order and items')];
        if ($people) {
            $headers[] = $t('Customer');
        }
        array_push($headers, $t('Goods back'), $t('Refund due'), $t('Refunded'), $t('Result'));
        // Days need 50 points; the last column takes what is left.
        $widths = $people ? [58.0, 100.0, 90.0, 52.0, 52.0, 52.0] : [58.0, 150.0, 56.0, 56.0, 56.0];
        $pdf->table($headers, $rows, $widths, [], [], $t('No withdrawals in this period.'));

        // The guide box does not split, so its heading moves to the next page with it.
        $pdf->keep(280.0);
        $pdf->heading($t('How to read this report'));
        $pdf->steps([
            $t('Received is the time the withdrawal arrived. Days and times use the time zone shown at the top.'),
            $t('Goods back and Refunded come from the status you set in Shopproof or from refunds on the Shopware order. A dash means nothing was recorded.'),
            $t('Refund due is 14 days after the withdrawal arrived, or the day the goods came back if that was later. "Check" means the refund went out after that day while the goods were not marked back: you may have waited for them or for proof they were sent, which Shopproof cannot see.'),
            $t('The email that confirms receipt to the customer is sent by Shopware itself. Shopproof keeps no record of it, so this report leaves it out.'),
        ]);
        $pdf->space(10);
        $pdf->note($t('Shopproof gives technical help, not legal advice. This report shows what the shop recorded; it does not decide whether a withdrawal was valid.'));

        return $pdf->output($now);
    }

    /**
     * The file name for a period.
     */
    public static function fileName(string $from, string $to): string
    {
        return 'shopproof-withdrawal-report-' . $from . '-to-' . $to . '.pdf';
    }

    /**
     * A text in a language, the English text when it has none.
     */
    public static function t(string $text, string $lang): string
    {
        $found = self::texts()[$lang][$text] ?? null;

        return \is_string($found) ? $found : $text;
    }

    /**
     * A text with a number in it, in the language's plural form.
     *
     * @param array{0: string, 1: string} $english singular and plural
     */
    public static function plural(array $english, int $n, string $lang): string
    {
        $forms = self::texts()[$lang][$english[0]] ?? null;
        if (!\is_array($forms) || $forms === []) {
            return $n === 1 ? $english[0] : $english[1];
        }
        $index = match ($lang) {
            'fr' => $n > 1 ? 1 : 0,
            'pl' => $n === 1 ? 0 : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? 1 : 2),
            default => $n === 1 ? 0 : 1,
        };

        return $forms[$index] ?? $forms[\count($forms) - 1];
    }

    /**
     * @return array{refund: string, refundDue: string, refunded: string, basis: string, goodsBack: string, window: string}|null
     */
    private static function clock(mixed $clock): ?array
    {
        if (!\is_array($clock)) {
            return null;
        }
        $s = static fn (mixed $v): string => \is_string($v) ? $v : '';

        return [
            'refund' => $s($clock['refund'] ?? null),
            'refundDue' => $s($clock['refundDue'] ?? null),
            'refunded' => $s($clock['refunded'] ?? null),
            'basis' => $s($clock['basis'] ?? null),
            'goodsBack' => $s($clock['goodsBack'] ?? null),
            'window' => $s($clock['window'] ?? null),
        ];
    }

    /**
     * @return array<string, array<string, string|list<string>>>
     */
    private static function texts(): array
    {
        if (self::$texts === null) {
            $json = file_get_contents(__DIR__ . '/../Resources/config/withdrawal-report.json');
            $data = \is_string($json) ? json_decode($json, true) : null;
            $languages = \is_array($data) && \is_array($data['languages'] ?? null) ? $data['languages'] : [];
            /** @var array<string, array<string, string|list<string>>> $languages */
            self::$texts = $languages;
        }

        return self::$texts;
    }
}
