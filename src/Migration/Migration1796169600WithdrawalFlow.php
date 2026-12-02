<?php declare(strict_types=1);

namespace Shopproof\Compliance\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Flow Builder events (decision 0058, 0.9.12): when each withdrawal was sent to the Flow Builder
 * as "return arrived", "refund deadline soon" and "refund overdue", so each goes only once.
 */
class Migration1796169600WithdrawalFlow extends MigrationStep
{
    private const COLUMNS = [
        'flow_return_at' => 'DATETIME(3) NULL',
        'flow_soon_at' => 'DATETIME(3) NULL',
        'flow_overdue_at' => 'DATETIME(3) NULL',
    ];

    public function getCreationTimestamp(): int
    {
        return 1796169600;
    }

    public function update(Connection $connection): void
    {
        $existing = $connection->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            ['table' => 'shopproof_withdrawal_request']
        );
        foreach (self::COLUMNS as $column => $definition) {
            if (!\in_array($column, $existing, true)) {
                $connection->executeStatement(\sprintf('ALTER TABLE `shopproof_withdrawal_request` ADD COLUMN `%s` %s', $column, $definition));
            }
        }
    }
}
