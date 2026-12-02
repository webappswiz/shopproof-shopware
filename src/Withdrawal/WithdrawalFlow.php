<?php declare(strict_types=1);

namespace Shopproof\Compliance\Withdrawal;

use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Sends the four withdrawal events to Shopware's Flow Builder (decision 0058), as the Shopify app
 * sends them to Shopify Flow: received, return arrived, refund deadline soon and refund overdue.
 *
 * - Only withdrawals matched to an order are sent: every event carries the order.
 * - Each event goes once. Received happens once by itself; the others are claimed first with a
 *   conditional update (WithdrawalStore::claimFlow), so two runs cannot both send one.
 * - The deadline events use the same refund clock as the Shopproof page and the quiet email. A
 *   refund that waits for the goods to come back is not overdue, and an overdue refund is sent only
 *   within OVERDUE_DAYS after its deadline, so the first run after an update does not start a flow
 *   for every old withdrawal.
 * - A failure is logged and never changes the withdrawal, the emails or the shopper's answer.
 */
class WithdrawalFlow
{
    public const OVERDUE_DAYS = 30;

    private const CONFIG = 'ShopproofCompliance.config.';

    public function __construct(
        private readonly WithdrawalStore $store,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly SystemConfigService $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Which deadline event a refund clock calls for: 'soon' within WithdrawalClock::SOON days (or
     * today), 'overdue' after the deadline (up to OVERDUE_DAYS later), else null.
     *
     * @param array<string, mixed>|null $clock from WithdrawalClock::forRecord
     *
     * @return 'soon'|'overdue'|null
     */
    public static function deadlineKind(?array $clock): ?string
    {
        $refund = \is_array($clock) && \is_string($clock['refund'] ?? null) ? $clock['refund'] : '';
        $left = \is_array($clock) && \is_int($clock['daysLeft'] ?? null) ? $clock['daysLeft'] : null;
        if ($refund === 'overdue' && $left !== null && $left >= -self::OVERDUE_DAYS) {
            return 'overdue';
        }
        if ($refund === 'today' || ($refund === 'due' && $left !== null && $left <= WithdrawalClock::SOON)) {
            return 'soon';
        }

        return null;
    }

    /**
     * The values the flow gets besides the order. No name or email: the order holds the customer.
     *
     * @return array{withdrawalId: string, withdrawnItems: string, wholeOrder: bool, refundDeadline: string}
     */
    public static function values(string $id, string $items, string $refundDeadline = ''): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $items) ?: []), static fn (string $l): bool => $l !== ''));
        $line = mb_substr(implode('; ', $lines), 0, 1000);

        return [
            'withdrawalId' => $id,
            'withdrawnItems' => $line,
            'wholeOrder' => $line === '',
            'refundDeadline' => WithdrawalClock::cleanDate($refundDeadline),
        ];
    }

    /**
     * "Withdrawal received", right after the record is kept.
     */
    public function received(string $id, ?Context $context = null): bool
    {
        return $this->send(WithdrawalFlowEvent::RECEIVED, $id, '', $context);
    }

    /**
     * "Return arrived", once per withdrawal, after the status moved there.
     */
    public function returnArrived(string $id): bool
    {
        try {
            if (!$this->store->claimFlow($id, 'flow_return_at')) {
                return false;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Shopproof could not claim the Flow Builder return event: ' . $e->getMessage());

            return false;
        }

        return $this->send(WithdrawalFlowEvent::RETURN_ARRIVED, $id);
    }

    /**
     * The daily check: "refund deadline soon" and "refund overdue", once each per withdrawal.
     *
     * @return array{soon: int, overdue: int}
     */
    public function deadlines(?\DateTimeZone $zone = null): array
    {
        $out = ['soon' => 0, 'overdue' => 0];
        $zone ??= new \DateTimeZone(date_default_timezone_get());
        try {
            $days = OrderEmailLine::period($this->config->getInt(self::CONFIG . 'withdrawalDays'));
            $ids = $this->store->flowOpen();
        } catch (\Throwable $e) {
            $this->logger->error('Shopproof could not read withdrawals for Flow Builder: ' . $e->getMessage());

            return $out;
        }
        foreach ($ids as $id) {
            try {
                $item = $this->store->list(1, 1, '', $zone, $days, $id)['items'][0] ?? null;
                /** @var array<string, mixed>|null $clock */
                $clock = \is_array($item) && \is_array($item['clock'] ?? null) ? $item['clock'] : null;
                $kind = self::deadlineKind($clock);
                if ($kind === null || $clock === null || !$this->store->claimFlow($id, $kind === 'soon' ? 'flow_soon_at' : 'flow_overdue_at')) {
                    continue;
                }
                $due = \is_string($clock['refundDue'] ?? null) ? $clock['refundDue'] : '';
                if ($kind === 'soon' && $this->send(WithdrawalFlowEvent::REFUND_SOON, $id, $due)) {
                    ++$out['soon'];
                } elseif ($kind === 'overdue' && $this->send(WithdrawalFlowEvent::REFUND_OVERDUE, $id, $due)) {
                    ++$out['overdue'];
                }
            } catch (\Throwable $e) {
                $this->logger->error('Shopproof could not check a withdrawal deadline for Flow Builder: ' . $e->getMessage());
            }
        }

        return $out;
    }

    private function send(string $name, string $id, string $refundDeadline = '', ?Context $context = null): bool
    {
        try {
            $record = $this->store->find($id);
            if ($record === null || !Uuid::isValid($record['orderId']) || !Uuid::isValid($record['salesChannelId'])) {
                return false;
            }
            $language = Uuid::isValid($record['languageId']) ? $record['languageId'] : Defaults::LANGUAGE_SYSTEM;
            $context ??= new Context(new SystemSource(), [], Defaults::CURRENCY, array_values(array_unique([$language, Defaults::LANGUAGE_SYSTEM])));
            $recipients = filter_var($record['email'], \FILTER_VALIDATE_EMAIL) !== false
                ? [$record['email'] => trim($record['firstName'] . ' ' . $record['lastName'])]
                : [];
            $this->dispatcher->dispatch(new WithdrawalFlowEvent(
                $name,
                $record['orderId'],
                $record['salesChannelId'],
                $context,
                self::values($record['id'], $record['items'], $refundDeadline),
                $recipients,
            ), $name);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Shopproof could not start the Flow Builder event ' . $name . ': ' . $e->getMessage());

            return false;
        }
    }
}
