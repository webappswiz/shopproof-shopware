<?php declare(strict_types=1);

namespace Shopproof\Compliance\Setup;

use Shopproof\Compliance\Rules\RulesUpdater;
use Shopproof\Compliance\ScheduledTask\RefreshRulesTaskHandler;
use Shopproof\Compliance\Withdrawal\SetupFacts;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * "Get your shop ready" (decision 0057, as the WooCommerce plugin): until a new shop is set up,
 * the Overview shows one card and one press, "Switch on the essentials". The press switches on
 * Shopware's own withdrawal button, the switches the shop's facts call for (Recommended) and the
 * daily rule check, each named on the card first. The card says the rule check sends no shop,
 * customer or order data, so the press is the consent for it. Nothing happens on install or in the
 * background. One Undo puts back only what the press changed.
 */
final class Essentials
{
    /** The last press: time, what it switched on and the values from before, for Undo. */
    public const CONFIG = 'ShopproofCompliance.essentials';

    public function __construct(
        private readonly Recommended $recommended,
        private readonly SystemConfigService $config,
        private readonly RulesUpdater $rules,
    ) {
    }

    /**
     * What the shop has now. Read only.
     *
     * @return array{button: bool, rules: bool, recommended: list<string>}
     */
    public function facts(): array
    {
        return [
            // Shopware's withdrawal button exists from 6.7.3; before that Shopproof cannot switch it on.
            'button' => class_exists(SetupFacts::EVENT_CLASS) && !$this->config->getBool(SetupFacts::BUTTON),
            'rules' => !$this->config->getBool(RefreshRulesTaskHandler::SETTING),
            'recommended' => Recommended::plan($this->recommended->facts()),
        ];
    }

    /**
     * What one press would switch on, in the order the card lists it. Pure, so it is unit tested alone.
     *
     * @param array{button?: bool, rules?: bool, recommended?: list<string>} $facts
     *
     * @return list<string>
     */
    public static function plan(array $facts): array
    {
        $plan = !empty($facts['button']) ? ['button'] : [];
        foreach ($facts['recommended'] ?? [] as $key) {
            if (isset(Recommended::SWITCHES[$key])) {
                $plan[] = $key;
            }
        }
        if (!empty($facts['rules'])) {
            $plan[] = 'rules';
        }

        return $plan;
    }

    /**
     * Which Overview the owner sees: "full" once setup is done or when asked for, "next" after the
     * press (only what is left for a person), otherwise "first" (one card).
     */
    public static function mode(bool $setupDone, bool $pressed, bool $all = false): string
    {
        if ($all || $setupDone) {
            return 'full';
        }

        return $pressed ? 'next' : 'first';
    }

    /**
     * The press. The facts are read again here, never taken from the request. A press with
     * nothing left to switch on still counts, so the Overview moves on to what is left.
     *
     * @return list<string> what was switched on
     */
    public function apply(int $now): array
    {
        $facts = $this->facts();
        $plan = self::plan($facts);
        $before = [];
        $keys = [];
        if (\in_array('button', $plan, true)) {
            $before['button'] = $this->config->get(SetupFacts::BUTTON);
            $this->config->set(SetupFacts::BUTTON, true);
            $keys[] = 'button';
        }
        $switched = $this->recommended->apply($facts['recommended'], $now);
        foreach ($switched as $key) {
            $keys[] = $key;
        }
        if (\in_array('rules', $plan, true)) {
            $before['rules'] = $this->config->get(RefreshRulesTaskHandler::SETTING);
            $this->config->set(RefreshRulesTaskHandler::SETTING, true);
            $keys[] = 'rules';
            try {
                // The first check now, as "Keep rules up to date" does; a failure shows on the rules card.
                $this->rules->refresh();
            } catch (\Throwable) {
            }
        }
        $this->config->set(self::CONFIG, ['time' => $now, 'keys' => $keys, 'before' => $before, 'recommended' => $switched !== []]);

        return $keys;
    }

    /**
     * Puts back what the last press changed and shows the first card again. Settings the shop
     * changed elsewhere stay as they are. One Undo only.
     */
    public function undo(): bool
    {
        $stored = $this->config->get(self::CONFIG);
        if (self::read($stored) === null || !\is_array($stored)) {
            return false;
        }
        if (($stored['recommended'] ?? false) === true) {
            $this->recommended->undo();
        }
        $before = \is_array($stored['before'] ?? null) ? $stored['before'] : [];
        $settings = ['button' => SetupFacts::BUTTON, 'rules' => RefreshRulesTaskHandler::SETTING];
        foreach ($settings as $key => $setting) {
            if (\array_key_exists($key, $before)) {
                // null removes the value, so the setting is back to its default.
                $this->config->set($setting, \is_bool($before[$key]) ? $before[$key] : null);
            }
        }
        $this->config->set(self::CONFIG, null);

        return true;
    }

    /**
     * The last press, or null before the first one.
     *
     * @return array{time: int, keys: list<string>}|null
     */
    public function last(): ?array
    {
        return self::read($this->config->get(self::CONFIG));
    }

    /**
     * @return array{time: int, keys: list<string>}|null
     */
    public static function read(mixed $stored): ?array
    {
        if (!\is_array($stored) || !\is_int($stored['time'] ?? null) || !\is_array($stored['keys'] ?? null)) {
            return null;
        }

        return [
            'time' => $stored['time'],
            'keys' => array_values(array_filter($stored['keys'], static fn (mixed $key): bool => \is_string($key))),
        ];
    }
}
