<?php declare(strict_types=1);

namespace Shopproof\Compliance\Installer;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRowEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Excel on Windows saves plain "CSV" (not "CSV UTF-8") in Windows-1252, not UTF-8. Shopware's import
 * writes those bytes into the product's custom fields as they are, and the product page then fails
 * with an error 500 because the custom fields cannot be read back. For our two safety profiles, a
 * value that is not valid UTF-8 is read as Windows-1252 and turned into UTF-8 before Shopware maps
 * the row. A file saved as "CSV UTF-8" is valid UTF-8 and stays as it is.
 *
 * Shops that imported such a file before 0.9.24 still have the unreadable bytes stored, so install
 * and update repair the Shopproof custom fields of products and manufacturers with plain SQL (the
 * DAL cannot read those rows).
 */
final class ImportEncoding implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [ImportExportBeforeImportRowEvent::class => 'onRow'];
    }

    public function onRow(ImportExportBeforeImportRowEvent $event): void
    {
        $profile = $event->getConfig()->get('profileName');
        if (self::applies(\is_string($profile) ? $profile : null)) {
            $event->setRow(self::row($event->getRow()));
        }
    }

    public static function applies(?string $profile): bool
    {
        return $profile !== null && \in_array($profile, ImportExportProfileInstaller::PROFILES, true);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function row(array $row): array
    {
        foreach ($row as $key => $value) {
            if (\is_string($value)) {
                $row[$key] = self::fix($value);
            }
        }

        return $row;
    }

    /** Valid UTF-8 sequences stay as they are; every other byte is read as Windows-1252. */
    public static function fix(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return (string) preg_replace_callback(self::UTF8_OR_BYTE, static function (array $m): string {
            // An unmatched last group is left out of $m, so only a stray byte has $m[1].
            if (!isset($m[1])) {
                return $m[0];
            }
            $char = mb_convert_encoding($m[1], 'UTF-8', 'Windows-1252');

            return $char !== '' && mb_check_encoding($char, 'UTF-8') ? $char : "\u{FFFD}";
        }, $value);
    }

    /** The repaired JSON of a stored custom fields value, or null when it is valid UTF-8 already. */
    public static function repairJson(string $json): ?string
    {
        return mb_check_encoding($json, 'UTF-8') ? null : self::fix($json);
    }

    private const UTF8_OR_BYTE = '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|([\x80-\xFF])/s';

    /** Tables with the Shopproof custom fields, and their primary key columns. */
    private const TABLES = [
        'product_translation' => ['product_id', 'product_version_id', 'language_id'],
        'product_manufacturer_translation' => ['product_manufacturer_id', 'product_manufacturer_version_id', 'language_id'],
    ];

    /**
     * Repairs stored Shopproof custom fields that are not valid UTF-8. Returns the rows repaired.
     * MySQL picks out the broken rows (converting them to utf8mb4 does not give the same bytes back),
     * so a shop with many filled-in products reads only those, a batch at a time.
     */
    public static function repairStored(Connection $connection, int $batchSize = 500): int
    {
        $repaired = 0;
        foreach (self::TABLES as $table => $keys) {
            $sql = \sprintf(
                "SELECT %s, CAST(custom_fields AS BINARY) AS cf FROM `%s` WHERE custom_fields LIKE '%%shopproof\\_%%'"
                . ' AND NOT (CAST(CONVERT(CAST(custom_fields AS BINARY) USING utf8mb4) AS BINARY) <=> CAST(custom_fields AS BINARY)) LIMIT ' . max(1, $batchSize),
                implode(', ', array_map(static fn (string $k): string => "`$k`", $keys)),
                $table,
            );
            // Each batch repairs its rows into valid UTF-8, which MySQL then no longer picks, so the
            // next batch finds the rest. A row MySQL sees as broken but PHP does not would come back
            // every time, so the loop stops at the first batch with such a row.
            while (true) {
                $rows = $connection->fetchAllAssociative($sql);
                $changed = 0;
                foreach ($rows as $row) {
                    $json = self::repairJson(\is_string($row['cf'] ?? null) ? $row['cf'] : '');
                    if ($json === null) {
                        continue;
                    }
                    $where = [];
                    foreach ($keys as $key) {
                        $where[$key] = $row[$key];
                    }
                    $connection->update($table, ['custom_fields' => $json], $where);
                    ++$changed;
                }
                $repaired += $changed;
                if (\count($rows) < $batchSize || $changed < \count($rows)) {
                    break;
                }
            }
        }

        return $repaired;
    }
}
