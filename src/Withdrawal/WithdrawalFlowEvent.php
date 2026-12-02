<?php declare(strict_types=1);

namespace Shopproof\Compliance\Withdrawal;

use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\EntityType;
use Shopware\Core\Framework\Event\EventData\EventDataCollection;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Event\EventData\ScalarValueType;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;
use Shopware\Core\Framework\Event\OrderAware;
use Shopware\Core\Framework\Event\SalesChannelAware;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * The four withdrawal triggers in Shopware's Flow Builder (decision 0058), the same events as the
 * Shopify Flow triggers: received, return arrived, refund deadline soon, refund overdue. One class
 * with four names, registered by WithdrawalFlowSubscriber. Each carries the order, so the merchant's
 * flow can tag it, change its state or email the team with Shopware's own actions; the customer is
 * the mail recipient for "Send email" when the flow chooses the default recipient.
 */
class WithdrawalFlowEvent extends Event implements FlowEventAware, OrderAware, SalesChannelAware, MailAware, ScalarValuesAware
{
    public const RECEIVED = 'shopproof.withdrawal.received';
    public const RETURN_ARRIVED = 'shopproof.withdrawal.return_arrived';
    public const REFUND_SOON = 'shopproof.withdrawal.refund_deadline_soon';
    public const REFUND_OVERDUE = 'shopproof.withdrawal.refund_overdue';
    public const NAMES = [self::RECEIVED, self::RETURN_ARRIVED, self::REFUND_SOON, self::REFUND_OVERDUE];

    /**
     * @param array{withdrawalId: string, withdrawnItems: string, wholeOrder: bool, refundDeadline: string} $values
     * @param array<string, string> $recipients email to name
     */
    public function __construct(
        private readonly string $name,
        private readonly string $orderId,
        private readonly string $salesChannelId,
        private readonly Context $context,
        private readonly array $values,
        private readonly array $recipients,
    ) {
    }

    public static function getAvailableData(): EventDataCollection
    {
        return (new EventDataCollection())
            ->add('order', new EntityType(OrderDefinition::class))
            ->add('withdrawalId', new ScalarValueType(ScalarValueType::TYPE_STRING))
            ->add('withdrawnItems', new ScalarValueType(ScalarValueType::TYPE_STRING))
            ->add('wholeOrder', new ScalarValueType(ScalarValueType::TYPE_BOOL))
            ->add('refundDeadline', new ScalarValueType(ScalarValueType::TYPE_STRING));
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function getOrderId(): string
    {
        return $this->orderId;
    }

    public function getSalesChannelId(): string
    {
        return $this->salesChannelId;
    }

    public function getMailStruct(): MailRecipientStruct
    {
        return new MailRecipientStruct($this->recipients);
    }

    /**
     * @return array{withdrawalId: string, withdrawnItems: string, wholeOrder: bool, refundDeadline: string}
     */
    public function getValues(): array
    {
        return $this->values;
    }
}
