<?php declare(strict_types=1);

namespace Shopproof\Compliance\Notes;

/**
 * Sales tactics check (decision 0055, rules EU-UC-01 and EU-UC-02): names the shop's active
 * plugins and apps whose main job is a countdown, a stock or limited-time claim, a recent sales
 * pop up or imported reviews, as worth checking. Never a verdict: a timer with a real end, a real
 * stock count, pop ups from real orders and reviews with a clear note on how they are checked are
 * all fine, and only the merchant knows.
 *
 * Pure: the caller passes the active plugins. The lists (sales-tactics.json) are built from
 * packages/widgets/data/sales-tactics.json. The Shopify app and the WooCommerce plugin have the
 * same logic and run the same test cases (packages/widgets/test/sales-tactics-cases.json).
 */
final class SalesTactics
{
    public const KINDS = ['urgency', 'social_proof', 'reviews'];

    /** @var array<string, array{name: string, kind: string}> */
    private array $plugins = [];

    /** @var array<string, string> */
    private array $patterns = [];

    public function __construct(string $file)
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        $this->load(\is_array($data) ? $data : []);
    }

    /**
     * @param array<mixed> $data
     */
    private function load(array $data): void
    {
        foreach (\is_array($data['woocommerce'] ?? null) ? $data['woocommerce'] : [] as $p) {
            if (\is_array($p) && \is_string($p['slug'] ?? null) && \is_string($p['name'] ?? null) && \in_array($p['kind'] ?? null, self::KINDS, true)) {
                $this->plugins[$p['slug']] = ['name' => $p['name'], 'kind' => (string) $p['kind']];
            }
        }
        $names = \is_array($data['name_patterns'] ?? null) ? $data['name_patterns'] : [];
        foreach (self::KINDS as $kind) {
            $parts = [];
            foreach (\is_array($names[$kind] ?? null) ? $names[$kind] : [] as $phrase) {
                if (\is_string($phrase) && trim($phrase) !== '') {
                    $parts[] = str_replace(['\\-', ' '], '[\\s-]?', preg_quote(self::nfc($phrase), '/'));
                }
            }
            if ($parts !== []) {
                $this->patterns[$kind] = '/(?<![\\p{L}\\p{N}])(?:' . implode('|', $parts) . ')(?![\\p{L}\\p{N}])/iu';
            }
        }
    }

    /** Whether the lists were read; when not, the check says "Not checked". */
    public function ready(): bool
    {
        return $this->patterns !== [];
    }

    private static function nfc(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (\is_string($n)) {
                return $n;
            }
        }

        return $text;
    }

    /** The kind a plugin name or label suggests, or null. */
    public function kindFromName(mixed $name): ?string
    {
        $text = self::nfc(\is_string($name) ? $name : '');
        foreach ($this->patterns as $kind => $re) {
            if (preg_match($re, $text) === 1) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Known plugins among the given ones: the listed slugs first, then the names and labels.
     *
     * @param array<mixed> $plugins list of array{slug?: string, name?: string}
     *
     * @return list<array{id: string, name: string, kind: string}>
     */
    public function find(array $plugins): array
    {
        $found = [];
        foreach ($plugins as $p) {
            if (!\is_array($p)) {
                continue;
            }
            $slug = \is_string($p['slug'] ?? null) ? strtolower($p['slug']) : '';
            $name = \is_string($p['name'] ?? null) ? $p['name'] : '';
            if ($slug !== '' && isset($this->plugins[$slug])) {
                $found[] = ['id' => $slug, 'name' => $this->plugins[$slug]['name'], 'kind' => $this->plugins[$slug]['kind']];
                continue;
            }
            $kind = $this->kindFromName($name);
            if ($kind !== null) {
                $found[] = ['id' => $slug !== '' ? $slug : $name, 'name' => $name, 'kind' => $kind];
            }
        }

        return $found;
    }

    /**
     * Plugins found, from rows of technical name and label. The label is read first, then the
     * technical name ("SwagCountdownTimer" says what the plugin does as well as its label).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array{checked: int, found: list<array{id: string, name: string, kind: string}>}
     */
    public function fromRows(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            $name = \is_string($row['name'] ?? null) ? $row['name'] : '';
            $label = \is_string($row['label'] ?? null) && trim($row['label']) !== '' ? trim($row['label']) : $name;
            $hit = $this->find([['name' => $label]]) ?: $this->find([['name' => self::words($name)]]);
            if ($hit !== []) {
                $found[] = ['id' => $name, 'name' => $label, 'kind' => $hit[0]['kind']];
            }
        }

        return ['checked' => \count($rows), 'found' => $found];
    }

    /** A technical name as words: "SwagCountdownTimer" as "Swag Countdown Timer". */
    public static function words(string $name): string
    {
        return trim((string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/[_]+/'], [' ', ' '], $name));
    }
}
