<?php declare(strict_types=1);

namespace Shopproof\Compliance\ScheduledTask;

use Psr\Log\LoggerInterface;
use Shopproof\Compliance\Setup\QuietEmailSender;
use Shopproof\Compliance\Withdrawal\WithdrawalFlow;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The daily quiet email check, and the Flow Builder deadline events (decision 0058).
 */
#[AsMessageHandler(handles: QuietEmailTask::class)]
final class QuietEmailTaskHandler extends ScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly QuietEmailSender $sender,
        private readonly ?WithdrawalFlow $flow = null,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        try {
            $this->sender->run();
        } finally {
            // Runs even when the email step fails; it logs its own failures and never throws.
            $this->flow?->deadlines();
        }
    }
}
