<?php declare(strict_types=1);

namespace Shopproof\Compliance\Withdrawal;

use Shopware\Core\Framework\Event\BusinessEventCollector;
use Shopware\Core\Framework\Event\BusinessEventCollectorEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Lists the four withdrawal events (WithdrawalFlowEvent) as triggers in the Flow Builder, under
 * "Shopproof" (decision 0058).
 */
final class WithdrawalFlowSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly BusinessEventCollector $collector)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [BusinessEventCollectorEvent::NAME => ['onCollect', 1000]];
    }

    public function onCollect(BusinessEventCollectorEvent $event): void
    {
        $collection = $event->getCollection();
        foreach (WithdrawalFlowEvent::NAMES as $name) {
            $definition = $this->collector->define(WithdrawalFlowEvent::class, $name);
            if ($definition !== null) {
                $collection->set($name, $definition);
            }
        }
    }
}
