<?php declare(strict_types=1);

namespace Shopproof\Compliance\Assistant;

/**
 * Setup plan and tool call record for the AI assistant (decision 0060). Port of the WooCommerce
 * plugin's Shopproof_Assistant_Plan and the Shopify app's plan.js.
 *
 * plan_setup gives the assistant a short numbered plan built from the shop's own state: the owner
 * confirms it in the chat, then the assistant works through it one previewed change at a time. The
 * plan is kept, so after a failed step the owner and the assistant resume from that step instead
 * of starting over: a step whose change is now in place shows done, a step whose last try failed
 * shows failed with the reason.
 *
 * The call record keeps tool name, outcome, error, duration and time of the latest calls, never
 * the arguments. Everything here is pure, so it is unit tested alone.
 *
 * @phpstan-type Kept array{id: string, steps: list<string>, failures: array<string, string>, codes: array<string, string>}
 * @phpstan-type Todo array{area: string, title: string, why: string, tool: string, args: array<string, mixed>, owner: bool, where: string}
 */
final class AssistantPlan
{
    public const CALLS_KEPT = 200;

    private const HOW_TO_USE = 'Show the owner this plan in a short numbered list and ask for a yes before step 1. Then go step by step: call the step\'s tool with its args; for preview_change show the lines and call apply_change only after a clear yes. If a step fails, tell the owner why and go on with the next one. Call plan_setup again at any time to see where you are; finished steps show done, so nothing is done twice. Steps marked needs_owner are done by the owner where the step says. Technical help, not legal advice; never call the shop compliant.';

    /** Setup steps of the Shopproof page the owner does there, in plain words. */
    public const OWNER_STEPS = [
        'button' => 'Choose the page with the withdrawal request form in Settings > Basic information (Online revocation request page)',
        'placement' => 'Check where the withdrawal button shows in the storefront (Shopproof page, step "Placement")',
        'safety' => 'Add the product safety details (Shopproof page, step "Product safety")',
        'guarantee' => 'Confirm the legal guarantee notice (Shopproof page, step "Guarantee")',
        'registrations' => 'Add your registration numbers (Shopproof page, optional)',
    ];

    /**
     * The kept plan from whatever is stored, or null.
     *
     * @return Kept|null
     */
    public static function read(mixed $stored): ?array
    {
        if (!\is_array($stored) || !\is_string($stored['id'] ?? null) || !\is_array($stored['steps'] ?? null) || !\is_array($stored['failures'] ?? null)) {
            return null;
        }

        return [
            'id' => $stored['id'],
            'steps' => array_values(array_filter($stored['steps'], 'is_string')),
            'failures' => self::strings($stored['failures']),
            'codes' => \is_array($stored['codes'] ?? null) ? self::strings($stored['codes']) : [],
        ];
    }

    /**
     * The steps of today's shop, by step id.
     *
     * @param list<array{key: string, title: string, where: string, why: string}> $recommended
     * @param list<array{key: string, done: bool, optional: bool}>               $steps
     *
     * @return array<string, Todo>
     */
    public static function todo(string $button, array $recommended, array $steps, bool $fit): array
    {
        $todo = [];
        if ($button === 'off') {
            $todo['withdrawal_page'] = self::step('withdrawal', 'Switch on Shopware\'s withdrawal button, which links to the page with the withdrawal request form', 'EU shops must let customers withdraw online.', 'preview_change', ['create_withdrawal_page' => true]);
        }
        foreach ($recommended as $item) {
            $todo['switch_on:' . $item['key']] = self::step('shop_notes', 'Switch on: ' . $item['title'] . ($item['where'] !== '' ? ' (' . $item['where'] . ')' : ''), $item['why'], 'preview_change', ['switch_on' => [$item['key']]]);
        }
        foreach ($steps as $step) {
            if ($step['done'] || ($step['key'] === 'button' && $button === 'off') || !isset(self::OWNER_STEPS[$step['key']])) {
                continue;
            }
            $todo['owner:' . $step['key']] = self::step('owner', self::OWNER_STEPS[$step['key']], $step['key'] === 'button'
                ? 'Shopware keeps the withdrawal page itself, so the owner chooses or makes it; then Shopproof can switch on the button.'
                : 'Done on the Shopproof page (Extensions > Shopproof), where the owner confirms it.', '', [], true, 'Extensions > Shopproof');
        }
        if ($fit) {
            $todo['fit:profile'] = self::step('placement_and_look', 'Read where Shopproof parts sit and how nearby links look', 'So every part fits the shop\'s own design.', 'get_fit_profile', []);
            $todo['fit:propose'] = self::step('placement_and_look', 'Propose a fit and show the preview; the owner presses Apply in the admin', 'Placement changes are confirmed on the owner\'s own screen.', 'propose_fit', [], true);
        }

        return $todo;
    }

    /**
     * Builds the plan: keeps the order and the steps of the plan the owner agreed to and adds new
     * ones at the end.
     *
     * @param array<string, Todo>                       $todo
     * @param list<array{title: string, text: string}>  $needsOwner things only a person can check
     * @param Kept|null                                 $kept
     *
     * @return array{plan: Kept, answer: array{plan_id: string, summary: string, steps: list<array<string, mixed>>, next_step: int|null, how_to_use: string}}
     */
    public static function build(array $todo, bool $changes, array $needsOwner, ?array $kept, string $id): array
    {
        $plan = $kept ?? ['id' => $id, 'steps' => [], 'failures' => [], 'codes' => []];
        foreach (array_keys($todo) as $stepId) {
            if (!\in_array($stepId, $plan['steps'], true)) {
                $plan['steps'][] = $stepId;
            }
        }
        foreach (array_keys($plan['failures']) as $stepId) {
            if (!isset($todo[$stepId])) {
                unset($plan['failures'][$stepId]);
            }
        }

        $steps = [];
        $next = null;
        $n = 0;
        if (!$changes) {
            $steps[] = [
                'number' => ++$n,
                'id' => 'allow_changes',
                'area' => 'owner',
                'title' => 'Turn on "Allow changes" for the AI assistant',
                'status' => 'needs_owner',
                'where' => 'Extensions > Shopproof, card "AI assistant"',
            ];
            $next = 1;
        }
        foreach ($plan['steps'] as $stepId) {
            $row = ['number' => ++$n, 'id' => $stepId];
            if (!isset($todo[$stepId])) {
                $steps[] = $row + ['status' => 'done'];
                continue;
            }
            $step = $todo[$stepId];
            $status = $step['owner'] && $step['tool'] === '' ? 'needs_owner' : (isset($plan['failures'][$stepId]) ? 'failed' : 'todo');
            $row += ['area' => $step['area'], 'title' => $step['title'], 'why' => $step['why'], 'status' => $status];
            if ($step['tool'] !== '') {
                $row['tool'] = $step['tool'];
                $row['args'] = (object) $step['args'];
            }
            if ($step['where'] !== '') {
                $row['where'] = $step['where'];
            }
            if ($status === 'failed') {
                $row['error'] = $plan['failures'][$stepId];
            }
            if ($next === null && ($status === 'todo' || $status === 'failed')) {
                $next = $n;
            }
            $steps[] = $row;
        }
        foreach ($needsOwner as $item) {
            $steps[] = [
                'number' => ++$n,
                'id' => 'check:' . md5($item['title']),
                'area' => 'owner',
                'title' => $item['title'],
                'why' => $item['text'],
                'status' => 'needs_owner',
                'where' => 'Extensions > Shopproof',
            ];
        }
        $open = \count(array_filter($steps, static fn (array $s): bool => $s['status'] !== 'done'));

        return [
            'plan' => $plan,
            'answer' => [
                'plan_id' => $plan['id'],
                'summary' => $open === 0 ? 'Everything in the plan is done.' : $open . ' of ' . \count($steps) . ' steps open.',
                'steps' => $steps,
                'next_step' => $next,
                'how_to_use' => self::HOW_TO_USE,
            ],
        ];
    }

    /**
     * Which plan step a preview or apply call belongs to, or ''.
     *
     * @param array<mixed>          $args
     * @param array<string, string> $codes preview code => step id
     */
    public static function stepOf(string $tool, array $args, array $codes): string
    {
        if ($tool === 'apply_change') {
            $code = \is_string($args['preview_code'] ?? null) ? $args['preview_code'] : '';

            return $codes[$code] ?? '';
        }
        if ($tool !== 'preview_change' || isset($args['settings'])) {
            return '';
        }
        $switch = \is_array($args['switch_on'] ?? null) ? array_values($args['switch_on']) : [];
        $page = !empty($args['create_withdrawal_page']);
        if ($page && $switch === []) {
            return 'withdrawal_page';
        }
        if (!$page && \count($switch) === 1 && \is_string($switch[0])) {
            return 'switch_on:' . $switch[0];
        }

        return '';
    }

    /**
     * The kept plan after a call: a failed step keeps its reason, a step that worked loses it, and
     * a preview code is remembered so its apply_change counts for the same step. Null when the
     * call does not touch the plan.
     *
     * @param Kept|null    $kept
     * @param array<mixed> $args
     * @param array<mixed> $result
     *
     * @return Kept|null
     */
    public static function afterCall(?array $kept, string $tool, array $args, array $result, string $error): ?array
    {
        if ($kept === null || !\in_array($tool, ['preview_change', 'apply_change'], true)) {
            return null;
        }
        $step = self::stepOf($tool, $args, $kept['codes']);
        if ($step === '') {
            return null;
        }
        if ($error !== '') {
            $kept['failures'][$step] = mb_substr($error, 0, 300);

            return $kept;
        }
        unset($kept['failures'][$step]);
        $data = \is_array($result['data'] ?? null) ? $result['data'] : [];
        if ($tool === 'preview_change' && \is_string($data['preview_code'] ?? null)) {
            $kept['codes'][$data['preview_code']] = $step;
            $kept['codes'] = \array_slice($kept['codes'], -20, null, true);
        }

        return $kept;
    }

    /**
     * An error text without anything the caller sent: every text value of the arguments (3
     * characters or more) and every number is cut out, so the record never keeps typed values
     * such as an email address.
     *
     * @param array<mixed> $args
     */
    public static function withoutArgs(string $error, array $args): string
    {
        $values = [];
        array_walk_recursive($args, static function (mixed $value) use (&$values): void {
            if (\is_string($value) && \strlen($value) >= 3) {
                $values[] = $value;
            } elseif (\is_int($value) || \is_float($value)) {
                $values[] = (string) $value;
            }
        });
        usort($values, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        foreach ($values as $value) {
            // A number is replaced only as a whole number, so days=3 leaves "30" alone (release review S4).
            $error = 1 === preg_match('/^-?[0-9.]+$/', $value)
                ? (string) preg_replace('/(?<![0-9.])' . preg_quote($value, '/') . '(?![0-9])/', '...', $error)
                : str_replace($value, '...', $error);
        }

        return $error;
    }

    /**
     * One entry of the call record: metadata only.
     *
     * @return array{time: int, tool: string, ok: bool, error: string, ms: int, client: string}
     */
    public static function entry(int $time, string $tool, string $error, int $ms, string $client): array
    {
        return [
            'time' => $time,
            'tool' => mb_substr($tool, 0, 40),
            'ok' => $error === '',
            'error' => mb_substr($error, 0, 160),
            'ms' => max(0, $ms),
            'client' => mb_substr($client, 0, 40),
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return Todo
     */
    private static function step(string $area, string $title, string $why, string $tool, array $args, bool $owner = false, string $where = ''): array
    {
        return ['area' => $area, 'title' => $title, 'why' => $why, 'tool' => $tool, 'args' => $args, 'owner' => $owner, 'where' => $where];
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<string, string>
     */
    private static function strings(array $value): array
    {
        $out = [];
        foreach ($value as $key => $text) {
            if (\is_string($key) && \is_string($text)) {
                $out[$key] = $text;
            }
        }

        return $out;
    }
}
