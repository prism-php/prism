<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * Property tests for approval pairing on resume.
 *
 * Generated steps (1-6 calls, ids from a small pool so repeats and empty ids
 * are common, gated and ungated tools, prior results, shuffled / missing /
 * duplicated approval requests, approve / deny / no decision) are resumed
 * through Prism::text(), Prism::structured() and asStream() over faked HTTP,
 * then resumed again over the resulting history. What ran is compared with a
 * small independent model of the rules:
 *
 * - a step whose call ids repeat (empty ids count), or whose approval requests
 *   repeat a call id, runs none of its gated calls, and each gets the
 *   repeated-id denial, or, where one call has more than one request, the
 *   reasons of the denials, or that it has more than one question;
 * - a call whose approval a reply already followed is not run, and gets the
 *   answer that it may have run;
 * - a yes and then a no to the one question of a call: the no counts, and the
 *   call gets the answer that it may have run, with the reason of the no;
 * - a denial stored after the newest step for the same call of an earlier step
 *   stops the call too. It is passed over only where that earlier question was
 *   answered after its own step and before the newest one and a result that
 *   tells an outcome is stored behind that step, or later where it can only be
 *   of that call, or where the call's result is this same denial, already
 *   carried out. Every call made here has a second id of its own. So never
 *   drawn are a result with one id, a later step that uses both ids of a call
 *   again, one result for the same call in two steps, a late result of a call
 *   with such an earlier question, and a denial stored as a result:
 *   EarlierNoIsReadTest holds those;
 * - a question of the newest step that names no call of the chat could mean any
 *   call of its step: none of them runs, whatever was answered, unless a
 *   question of an earlier step had its approval id. Its reason is not read;
 * - otherwise a gated call runs only if its own request got an approve; no
 *   decision is a denial;
 * - a result answers only calls of the step it is recorded after (its
 *   segment): the call with the same id, name and arguments first, then one
 *   with the same id and name, then one with the same id; a call so answered
 *   is done and never runs again;
 * - but a result under both ids of an earlier call answers that call, and no
 *   other, when a step between the two uses the call's id again. One outcome is
 *   allowed beside this: where the call already has an output, a further result
 *   under its ids is read for the later call, which then does not run. No
 *   history made here holds one;
 * - every gated call of an earlier step left unanswered is denied as replaced,
 *   or, where an approval of it is stored, or a result stored after a later
 *   step fits it and no later call, gets the answer that it may have run. One
 *   whose own result, under both its ids, stands after a later step gets that
 *   answer or none, and is never said not to have run;
 * - an ungated call runs in the provider step, never on resume.
 *
 * Three shapes are read with one expectation less, each for one call only (see
 * g392pOpenShapes()): the text of that call can be missing or come again. What
 * runs is checked in them like everywhere. In two more shapes a call has no
 * outcome at all (see g392pWithoutOutcome()): these are counted too, and a call
 * without one in any other shape turns the test red.
 *
 * Every argument set is `{token}`, so the stored-arguments refusal (one string
 * under `raw` or `input`) never applies, and every request is marked as sent.
 *
 * Env: PRISM_PROPERTY_EXAMPLES (examples per property, default small),
 * PRISM_PROPERTY_BASE_SEED (base seed, default fixed), PRISM_PROPERTY_SEED
 * (replay exactly one seed). A failure prints the seed and the shrunk case.
 */

final class G392PropertyRng
{
    private int $state;

    public function __construct(int $seed)
    {
        // splitmix32-style scramble so neighbouring seeds diverge.
        $z = ($seed + 0x9E3779B9) & 0xFFFFFFFF;
        $z = (($z ^ ($z >> 16)) * 0x85EBCA6B) & 0xFFFFFFFF;
        $z = (($z ^ ($z >> 13)) * 0xC2B2AE35) & 0xFFFFFFFF;
        $this->state = ($z ^ ($z >> 16)) ?: 0x392;
    }

    public function next(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->state = $x & 0xFFFFFFFF;
    }

    public function int(int $min, int $max): int
    {
        return $min + ($this->next() % ($max - $min + 1));
    }

    public function chance(float $p): bool
    {
        return ($this->next() / 4294967296) < $p;
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[$this->int(0, count($items) - 1)];
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->int(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }

        return $items;
    }
}

const G392P_GATED = ['gate_x', 'gate_y'];
const G392P_UNGATED = ['free_x'];
const G392P_REPEATED = 'Tool call was not run because another call in this step has the same id';
const G392P_NO_DECISION = 'No approval response provided';
const G392P_DENIED = 'User denied tool execution';
const G392P_LATER_STEP = 'Tool call was not run because a later step replaced it';
const G392P_NO_RESULT = 'Tool call has no stored result, it may have run';
const G392P_MORE_QUESTIONS = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';
const G392P_NAMES_NO_CALL = 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.';
const G392P_TEXTS = [G392P_NO_DECISION, G392P_LATER_STEP, G392P_NO_RESULT, G392P_REPEATED, G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL];

/**
 * An integer setting from the environment. Unset means the default; a value
 * that is set but is not a whole number at least $min is an error, never a
 * silent fallback, so a typo cannot turn a long run into the short one.
 */
function g392pIntEnv(string $name, int $min, int $default): int
{
    $value = getenv($name);

    if ($value === false) {
        return $default;
    }

    if (preg_match('/^\d{1,10}$/', $value) !== 1 || (int) $value < $min || (int) $value > 0x7FFFFFFF) {
        throw new InvalidArgumentException(sprintf('%s must be a whole number from %d to %d, got %s.', $name, $min, 0x7FFFFFFF, json_encode($value)));
    }

    return (int) $value;
}

function g392pExamples(): int
{
    return g392pIntEnv('PRISM_PROPERTY_EXAMPLES', 1, 40);
}

/**
 * @return list<int>
 */
function g392pSeeds(int $salt): array
{
    if (getenv('PRISM_PROPERTY_SEED') !== false) {
        return [g392pIntEnv('PRISM_PROPERTY_SEED', 0, 0)];
    }

    $base = g392pIntEnv('PRISM_PROPERTY_BASE_SEED', 0, 392);

    return array_map(fn (int $i): int => ($base + $salt * 1_000_003 + $i * 7919) & 0x7FFFFFFF, range(0, g392pExamples() - 1));
}

function g392pIsGated(string $tool): bool
{
    return in_array($tool, G392P_GATED, true);
}

/**
 * A direct-history case: a step that stopped for approval, as a caller stores it.
 *
 * @return array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>, split: bool, repeat: string}
 */
function g392pGenerate(G392PropertyRng $rng, int $seed = 0): array
{
    $pool = ['a', 'b', 'c', ''];

    if ($rng->chance(0.5)) {
        $pool = [...$pool, 'd', 'e', 'f', 'g', 'h'];
    }

    $calls = [];
    $n = $rng->int(1, 6);

    for ($i = 0; $i < $n; $i++) {
        $tool = $rng->chance(0.65) ? $rng->pick(G392P_GATED) : $rng->pick(G392P_UNGATED);
        $calls[] = ['id' => $rng->pick($pool), 'tool' => $tool, 'token' => "t{$i}"];
    }

    // Prior results are given PER CALL, never per id: a result belongs to one
    // call, so calls sharing an id can differ, e.g. an ungated call that ran in
    // the provider step beside a gated call with the same id that did not.
    // Giving them per id group once hid exactly that shape.
    $prior = [];

    foreach ($calls as $call) {
        if ($rng->chance(g392pIsGated($call['tool']) ? 0.25 : 0.8)) {
            $prior[] = $call['token'];
        }
    }

    $requests = [];

    foreach ($calls as $i => $call) {
        if (g392pIsGated($call['tool']) && $rng->chance(0.85)) {
            $requests[] = ['approvalId' => "apr_{$i}", 'toolCallId' => $call['id']];
        }
    }

    $gated = array_values(array_filter($calls, fn (array $call): bool => g392pIsGated($call['tool'])));

    if ($gated !== [] && $rng->chance(0.2)) {
        $requests[] = ['approvalId' => 'apr_dup', 'toolCallId' => $rng->pick($gated)['id']];
    }

    if ($rng->chance(0.1)) {
        $requests[] = ['approvalId' => 'apr_stray', 'toolCallId' => 'zz'];
    }

    // Two requests carrying one approval id: one decision would answer both.
    if (count($requests) >= 2 && $rng->chance(0.15)) {
        $requests[1]['approvalId'] = $requests[0]['approvalId'];
    }

    $requests = $rng->shuffle($requests);

    return [
        'calls' => $calls,
        'prior' => $prior,
        'requests' => $requests,
        'responses' => g392pDecide($rng, $requests),
        'split' => $rng->chance(0.5),
        'repeat' => $rng->pick(['again', 'approve-all']),
        'earlier' => $rng->chance(0.35) ? g392pEarlier($rng, $pool) : null,
        'refusal' => g392pRefusal(new G392PropertyRng($seed ^ 0x398398), $pool),
        'forms' => g392pForms(new G392PropertyRng($seed ^ 0x399399)),
        // Its own stream, so adding it changed no other dimension's draws.
        'inserts' => $inserts = g392pInserts(new G392PropertyRng($seed ^ 0x397397), $calls, $prior),
        'rows' => $rows = g392pRows($rng),
        // Gemini takes no system row in the messages, so a case with one is
        // resumed through OpenAI (Responses); otherwise either provider.
        'provider' => in_array('system', [...array_column($rows, 'kind'), ...array_column($inserts, 'kind')], true) ? 'openai' : $rng->pick(['gemini', 'openai']),
        'values' => g392pValues(new G392PropertyRng($seed ^ 0x39A39A), $calls, $prior),
        'spread' => g392pSpread(new G392PropertyRng($seed ^ 0x39B39B), count($prior)),
        'reuse' => g392pReuse(new G392PropertyRng($seed ^ 0x39C39C)),
    ];
}

/**
 * Whether the resumed step's first request reuses the approval id of the
 * earlier step's first request, and whether that decision is sent again after
 * the resumed step. An approval id names one request across the
 * conversation: the call such a request names is not run, whatever was
 * decided, wherever the decision sits.
 *
 * `decision` places an approve for that id: in the earlier step's segment
 * (before the resumed step), after the resumed step, or nowhere.
 *
 * @return array{resend: bool, decision: string}|null
 */
function g392pReuse(G392PropertyRng $rng): ?array
{
    return $rng->chance(0.8) ? ['resend' => $rng->chance(0.5), 'decision' => $rng->pick(['before', 'after', 'none'])] : null;
}

/**
 * Whether the parked step's prior results are recorded one per row instead of
 * together, and for each (in order) whether its row comes before or after the
 * decision row and where it sits among the others. Rows of one segment are
 * read together: a later row's result with the same id must not displace an
 * earlier row's result of another call.
 *
 * @return list<array{when: string, order: int}>|null
 */
function g392pSpread(G392PropertyRng $rng, int $count): ?array
{
    if ($count < 1 || $rng->chance(0.5)) {
        return null;
    }

    $spread = [];

    for ($i = 0; $i < $count; $i++) {
        $spread[] = ['when' => $rng->pick(['before', 'after']), 'order' => $rng->int(0, 99)];
    }

    return $spread;
}

/**
 * The argument VALUE of each call, and the arguments its stored results
 * carry. Calls are keyed by a unique token, but their arguments need not be
 * unique: a call can repeat another call's arguments exactly, in its own step
 * or another one. A stored result can carry arguments that differ from its
 * call's (stored lossily or redacted). Neither may change which call a
 * result answers inside its segment, or let a call run twice.
 *
 * @param  list<array{id: string, tool: string, token: string}>  $calls
 * @param  list<string>  $prior
 * @return array{arg: array<string, string>, lossy: array<string, array<string, mixed>>}
 */
function g392pValues(G392PropertyRng $rng, array $calls, array $prior): array
{
    $arg = [];

    foreach ($calls as $i => $call) {
        $arg[$call['token']] = $i > 0 && $rng->chance(0.2) ? $arg[$calls[$rng->int(0, $i - 1)]['token']] : $call['token'];
    }

    $mainArgs = array_values($arg);

    foreach (['e0', 'e1', 'e2', 'l0', 'l1', 'l2', 'l3'] as $token) {
        $arg[$token] = $rng->chance(0.3) ? $rng->pick($mainArgs) : $token;
    }

    $lossy = [];

    foreach (['t0', 't1', 't2', 't3', 't4', 't5', 'e0', 'e1', 'e2'] as $token) {
        if ($rng->chance(0.25)) {
            $lossy[$token] = $rng->pick([['token' => 'redacted'], [], ['token' => ($arg[$token] ?? $token).'-stored']]);
        }
    }

    return ['arg' => $arg, 'lossy' => $lossy];
}

/**
 * A call's arguments.
 *
 * @param  array<string, mixed>  $case
 * @return array<string, string>
 */
function g392pCallArgs(array $case, string $token): array
{
    return ['token' => $case['values']['arg'][$token] ?? $token];
}

/**
 * The arguments a stored result for this call carries.
 *
 * @param  array<string, mixed>  $case
 * @return array<string, mixed>
 */
function g392pResultArgs(array $case, string $token): array
{
    return $case['values']['lossy'][$token] ?? g392pCallArgs($case, $token);
}

/**
 * An earlier tool-call step, parked before the step being resumed. Its calls
 * share the id pool with the later step (Gemini reuses function names across
 * steps), some have results of their own, and its requests may be decided,
 * in its own segment or alongside the later step's decisions. Only the later
 * step is resumed: every gated call of this one without a result of its own
 * is denied, once, whatever was decided.
 *
 * @param  list<string>  $pool
 * @return array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>, decisionsAt: string, gap: bool}
 */
function g392pEarlier(G392PropertyRng $rng, array $pool): array
{
    $calls = [];
    $prior = [];
    $requests = [];

    for ($i = 0, $n = $rng->int(1, 3); $i < $n; $i++) {
        $tool = $rng->chance(0.7) ? $rng->pick(G392P_GATED) : $rng->pick(G392P_UNGATED);
        $calls[] = $call = ['id' => $rng->pick($pool), 'tool' => $tool, 'token' => "e{$i}"];

        if ($rng->chance(g392pIsGated($tool) ? 0.3 : 0.8)) {
            $prior[] = $call['token'];
        }

        if (g392pIsGated($tool) && $rng->chance(0.85)) {
            $requests[] = ['approvalId' => "apr_e{$i}", 'toolCallId' => $call['id']];
        }
    }

    return [
        'calls' => $calls,
        'prior' => $prior,
        'requests' => $requests,
        'responses' => g392pDecide($rng, $requests),
        'decisionsAt' => $rng->pick(['segment', 'final']),
        'gap' => $rng->chance(0.5),
    ];
}

/**
 * A refused stored call in the resumed step: arguments in the stored form
 * (one string under `raw`), already answered by a refusal, which is recorded
 * without arguments. Usually an earlier step parked before it holds an open
 * call with the same id and name and no arguments. The refusal answers the
 * resumed step's call only; the earlier call gets the answer that it may have
 * run when the refusal fits it and no later call, else that it was replaced; the
 * refused call is never decided again, even when its request is approved.
 *
 * @param  list<string>  $pool
 * @return array{id: string, tool: string, raw: string, approved: bool, earlierArgless: bool}|null
 */
function g392pRefusal(G392PropertyRng $rng, array $pool): ?array
{
    if ($rng->chance(0.7)) {
        return null;
    }

    return [
        'id' => $rng->pick($pool),
        'tool' => $rng->pick(G392P_GATED),
        'raw' => 'r0',
        'approved' => $rng->chance(0.6),
        'earlierArgless' => $rng->chance(0.75),
    ];
}

/**
 * How each call's arguments are stored: a parsed map, the JSON text a
 * provider streams, or that text spaced out. A no-argument call is stored as
 * [], '' or '{}'. Results always carry parsed arguments, so attribution must
 * compare like with like whatever the call holds.
 *
 * @return array<string, string>
 */
function g392pForms(G392PropertyRng $rng): array
{
    $forms = [];

    foreach (['t0', 't1', 't2', 't3', 't4', 't5', 'e0', 'e1', 'e2', 'l0', 'l1', 'l2', 'l3', 'raw', 'none'] as $key) {
        $forms[$key] = $key === 'none' ? $rng->pick(['array', 'empty', 'object']) : $rng->pick(['array', 'string', 'spaced']);
    }

    return $forms;
}

/**
 * A call's arguments in the stored form the case chose for it.
 *
 * @param  array<string, mixed>  $arguments
 * @return string|array<string, mixed>
 */
function g392pStored(array $case, string $key, array $arguments): string|array
{
    return match ($case['forms'][$key] ?? 'array') {
        'string' => (string) json_encode($arguments),
        'spaced' => str_replace([':', ','], [' : ', ' , '], '{ '.substr((string) json_encode($arguments), 1, -1).' }'),
        'empty' => '',
        'object' => '{}',
        default => $arguments,
    };
}

/**
 * Rows recorded around the decision, the shape the harness property suites
 * use: `{kind, when, call}`. `when` is before or after the decision message.
 *
 * - assistant_text, user, system (weighted x2), tool_empty: not steps; core
 *   still resumes the parked step across them, except across an assistant
 *   text after a yes: a call without a result is not run then.
 *   Core has no run ids, so whether a host-recorded user row supersedes the
 *   step is decided in the harness, not here.
 * - assistant_call: a later step with one call (tool `tool`, token `l<n>`)
 *   that reuses the id of call `call` (Gemini reuses function names), or,
 *   when `reuse` is false, has an id of its own. It supersedes the parked
 *   step: a gated call there without an outcome gets the no-result answer
 *   when the parked step holds a yes for it or a result stored later fits it
 *   and no later call, and is denied as replaced otherwise. The decisions
 *   run no call of it.
 * - tool_result: a forged result for call `call`, a gated call with no
 *   result, recorded in the parked step's segment or after a later step. It
 *   has both ids of the parked call: after a later step that reuses the call's
 *   id it answers the parked call and no later one. After any other later step
 *   the parked call gets the no-result answer, or none where the result is
 *   sent beside it.
 *
 * @param  list<array{id: string, tool: string, token: string}>  $calls
 * @param  list<string>  $prior
 * @return list<array{kind: string, when: string, call: int, tool: string}>
 */
function g392pInserts(G392PropertyRng $rng, array $calls, array $prior): array
{
    if ($rng->chance(0.3)) {
        return [];
    }

    $open = array_keys(array_filter($calls, fn (array $call): bool => g392pIsGated($call['tool']) && ! in_array($call['token'], $prior, true)));
    $inserts = [];

    for ($i = 0, $n = $rng->int(1, 4); $i < $n; $i++) {
        $inserts[] = [
            'kind' => $rng->pick(['assistant_text', 'assistant_call', 'user', 'system', 'system', 'tool_empty', 'tool_result']),
            'when' => $rng->pick(['before_decision', 'after_decision']),
            'call' => $rng->int(0, count($calls) - 1),
            'tool' => $rng->chance(0.7) ? $rng->pick(G392P_GATED) : $rng->pick(G392P_UNGATED),
            'reuse' => $rng->chance(0.5),
        ];

        // Often a forged result right after a later step, in its segment.
        if ($inserts[$i]['kind'] === 'assistant_call' && $rng->chance(0.5)) {
            $inserts[] = ['kind' => 'tool_result', 'when' => $inserts[$i]['when'], 'call' => 0, 'tool' => 'free_x', 'reuse' => true, 'prefer' => $inserts[$i]['call']];
            $i++;
            $n++;
        }
    }

    $forged = [];
    $kept = [];

    foreach ($inserts as $insert) {
        if ($insert['kind'] === 'tool_result') {
            $free = array_values(array_diff($open, $forged));
            if ($free === []) {
                continue;
            }

            // Sometimes the call whose id the later step just reused.
            $insert['call'] = isset($insert['prefer']) && in_array($insert['prefer'], $free, true) && $rng->chance(0.6) ? $insert['prefer'] : $rng->pick($free);
            unset($insert['prefer']);
            $forged[] = $insert['call'];
        }

        $kept[] = $insert;
    }

    // In the order they are recorded: before the decision, then after it.
    usort($kept, fn (array $a, array $b): int => ($a['when'] === 'after_decision') <=> ($b['when'] === 'after_decision'));

    return $kept;
}

/**
 * The message an insert records.
 *
 * @param  array{kind: string, when: string, call: int, tool: string}  $insert
 * @param  list<array{id: string, tool: string, token: string}>  $calls
 */
function g392pInsertMessage(array $insert, array $calls, int $n, array $case = []): mixed
{
    $target = $calls[$insert['call']];

    return match ($insert['kind']) {
        'assistant_text' => new AssistantMessage('Still waiting for your approval.'),
        'assistant_call' => new AssistantMessage('', [new ToolCall(($insert['reuse'] ?? true) ? $target['id'] : "later{$n}", $insert['tool'], g392pStored($case, "l{$n}", isset($case['values']) ? g392pCallArgs($case, "l{$n}") : ['token' => "l{$n}"]), "call_l{$n}")]),
        'user' => new UserMessage('Hurry, please.'),
        'system' => new SystemMessage('Answer briefly.'),
        'tool_empty' => new ToolResultMessage([], []),
        default => new ToolResultMessage([new ToolResult($target['id'], $target['tool'], isset($case['values']) ? g392pResultArgs($case, $target['token']) : ['token' => $target['token']], "forged:{$target['token']}", "call_{$target['token']}")], []),
    };
}

/**
 * Rows a host can record between the parked step and the decision: an
 * assistant text row ("waiting for your approval"), a user row, a system row
 * or an empty tool row. None of them is a step, so none may change which step
 * the decisions apply to. `at` 0 is right after the step, 1 right before the
 * decisions.
 *
 * @return list<array{kind: string, at: int}>
 */
function g392pRows(G392PropertyRng $rng): array
{
    if ($rng->chance(0.4)) {
        return [];
    }

    $rows = [];

    for ($i = 0, $n = $rng->int(1, 3); $i < $n; $i++) {
        $rows[] = ['kind' => $rng->pick(['assistant', 'user', 'system', 'tool']), 'at' => $rng->int(0, 1)];
    }

    return $rows;
}

/**
 * @param  array{kind: string, at: int}  $row
 */
function g392pRowMessage(array $row): mixed
{
    return match ($row['kind']) {
        'assistant' => new AssistantMessage('Waiting for your approval.'),
        'user' => new UserMessage('Any news?'),
        'system' => new SystemMessage('Be brief.'),
        default => new ToolResultMessage([], []),
    };
}

/**
 * @param  list<array{approvalId: string, toolCallId: string}>  $requests
 * @return list<array{approvalId: string, approved: bool, reason: ?string}>
 */
function g392pDecide(G392PropertyRng $rng, array $requests): array
{
    $responses = [];

    foreach ($requests as $request) {
        $choice = $rng->pick(['approve', 'approve', 'deny', 'none']);

        if ($choice !== 'none') {
            $responses[] = [
                'approvalId' => $request['approvalId'],
                'approved' => $choice === 'approve',
                'reason' => $choice === 'deny' && $rng->chance(0.3) ? 'not this one' : null,
            ];
        }
    }

    if ($rng->chance(0.1)) {
        $responses[] = ['approvalId' => 'apr_unknown', 'approved' => true, 'reason' => null];
    }

    return $rng->shuffle($responses);
}

/**
 * The model for one provider step (the Gemini source): calls with unique
 * tokens, prior results for the ungated calls that ran in the step, and the
 * requests the step issued. Expected runs and the outcome of every gated
 * call, by token. (Direct histories are checked by g392pPredict instead.)
 *
 * @param  array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>}  $case
 * @return array{runs: list<string>, outcomes: array<string, string>, approvals: array<string, string>, repeated: bool}
 */
function g392pOracle(array $case): array
{
    $callIds = array_column($case['calls'], 'id');
    $requestIds = array_column($case['requests'], 'toolCallId');
    $approvalIds = array_column($case['requests'], 'approvalId');
    $repeated = count($callIds) !== count(array_unique($callIds))
        || count($requestIds) !== count(array_unique($requestIds))
        || count($approvalIds) !== count(array_unique($approvalIds));
    $runs = [];
    $outcomes = [];
    $approvals = [];

    foreach ($case['calls'] as $call) {
        if (! g392pIsGated($call['tool'])) {
            continue;
        }

        if (in_array($call['token'], $case['prior'], true)) {
            $outcomes[$call['token']] = "prior:{$call['token']}";

            continue;
        }

        if ($repeated) {
            $outcomes[$call['token']] = G392P_REPEATED;

            continue;
        }

        $request = null;

        foreach ($case['requests'] as $candidate) {
            if ($candidate['toolCallId'] === $call['id']) {
                $request = $candidate;
            }
        }

        $response = null;

        foreach ($case['responses'] as $candidate) {
            if ($request !== null && $candidate['approvalId'] === $request['approvalId']) {
                $response = $candidate;

                break;
            }
        }

        if ($response === null) {
            $outcomes[$call['token']] = G392P_NO_DECISION;
        } elseif ($response['approved']) {
            $runs[] = $call['token'];
            $outcomes[$call['token']] = "ran:{$call['token']}";
            $approvals[$call['token']] = $response['approvalId'];
        } else {
            $outcomes[$call['token']] = $response['reason'] ?? G392P_DENIED;
        }
    }

    return ['runs' => $runs, 'outcomes' => $outcomes, 'approvals' => $approvals, 'repeated' => $repeated];
}

/**
 * @param  list<string>  $ran
 * @return list<\Prism\Prism\Tool>
 */
function g392pTools(array &$ran): array
{
    $tools = [];

    foreach ([...G392P_GATED, ...G392P_UNGATED] as $name) {
        $tool = Tool::as($name)->for("Tool {$name}")->withStringParameter('token', 'Which call this is')
            ->using(function (string $token) use (&$ran): string {
                $ran[] = $token;

                return "ran:{$token}";
            });

        $tools[] = g392pIsGated($name) ? $tool->requiresApproval() : $tool;
    }

    return $tools;
}

function g392pSchema(): ObjectSchema
{
    return new ObjectSchema('answer', 'The answer', [new StringSchema('answer', 'The answer')], ['answer']);
}

/**
 * The queued Gemini step responses for the current example. One fake is
 * registered per test (a second Http::fake() would sit behind the first, which
 * always answers), and each example sets its own queue here.
 */
final class G392PropertyFake
{
    /** @var list<array<string, mixed>> */
    public static array $queue = [];

    /**
     * Which kinds of case the generator reached, so a generator that drifted
     * into only trivial cases fails instead of passing vacuously.
     *
     * @var array<string, true>
     */
    public static array $seen = [];

    /**
     * The seeds of the cases drawn in one of the open shapes.
     *
     * @var array<string, list<int>>
     */
    public static array $open = [];

    /** The seed of the case that is judged. */
    public static int $seed = 0;

    /**
     * @return array<string, mixed>
     */
    public static function text(string $value): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => $value]], 'role' => 'model'], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
            'modelVersion' => 'test-model',
        ];
    }

    /**
     * Queued step responses first, then a final text answer (JSON, so the
     * structured path parses it too). Streams get one SSE text chunk.
     */
    public static function register(): void
    {
        self::$queue = [];

        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), 'streamGenerateContent')) {
                return Http::response('data: '.json_encode(self::text('{"answer":"done"}'))."\n\n", 200, ['Content-Type' => 'text/event-stream']);
            }

            if (str_contains($request->url(), '/responses')) {
                if (($request->data()['stream'] ?? false) === true) {
                    return Http::response((string) file_get_contents(__DIR__.'/../Fixtures/openai/stream-basic-text-responses-1.json'), 200, ['Content-Type' => 'text/event-stream']);
                }

                return Http::response([
                    'id' => 'resp_g392p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'test-model',
                    'output' => [['id' => 'msg_g392p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"answer":"done"}', 'annotations' => []]]]],
                    'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
                ]);
            }

            return Http::response(self::$queue !== [] ? array_shift(self::$queue) : self::text('{"answer":"done"}'));
        });
    }
}

/**
 * Resume over a history on one path; returns every tool result recorded after
 * the step's assistant message, and the history a caller would keep.
 *
 * @param  list<mixed>  $history
 * @param  list<string>  $ran
 * @return array{results: list<ToolResult>, history: list<mixed>, events: list<ToolResultEvent>}
 */
function g392pResume(string $path, array $history, array &$ran, string $provider = 'gemini'): array
{
    $tools = g392pTools($ran);

    if ($path === 'stream') {
        $events = [];

        foreach (Prism::text()->using($provider, 'test-model')->withTools($tools)->withMaxSteps(3)->withMessages($history)->asStream() as $event) {
            if ($event instanceof ToolResultEvent) {
                $events[] = $event;
            }
        }

        // What a streaming caller stores: the history up to the step, its
        // prior results plus the results the stream reported, then the answer.
        $assistantAt = g392pLastToolStep($history);
        $kept = array_slice($history, 0, $assistantAt + 1);
        $prior = [];
        $responses = [];

        foreach (array_slice($history, $assistantAt + 1) as $message) {
            if ($message instanceof ToolResultMessage) {
                $prior = [...$prior, ...$message->toolResults];
                $responses = [...$responses, ...$message->toolApprovalResponses];
            } else {
                $kept[] = $message;
            }
        }

        // An event for a call of an earlier step goes back into that step's
        // segment, where core puts it on a non-streamed resume.
        $earlierCalls = [];

        foreach (array_slice($history, 0, $assistantAt) as $message) {
            if ($message instanceof AssistantMessage) {
                $earlierCalls = [...$earlierCalls, ...$message->toolCalls];
            }
        }

        $results = $prior;

        foreach ($events as $event) {
            if (array_filter($earlierCalls, fn (ToolCall $call): bool => g392pNames($call, $event->toolResult)) !== []) {
                $kept = g392pIntoEarlierSegment($kept, $event->toolResult);
            } else {
                $results[] = $event->toolResult;
            }
        }

        $kept[] = new ToolResultMessage($results, $responses);
        $kept[] = new AssistantMessage('{"answer":"done"}');

        return ['results' => $results, 'history' => $kept, 'events' => $events, 'all' => g392pAllResults($kept), 'sent' => $kept];
    }

    $response = $path === 'structured'
        ? Prism::structured()->using($provider, 'test-model')->withSchema(g392pSchema())->withTools($tools)->withMaxSteps(3)->withMessages($history)->asStructured()
        : Prism::text()->using($provider, 'test-model')->withTools($tools)->withMaxSteps(3)->withMessages($history)->asText();

    $sent = $response->steps->first()->messages;
    $results = [];

    foreach (array_slice($sent, g392pLastToolStep($sent) + 1) as $message) {
        if ($message instanceof ToolResultMessage) {
            $results = [...$results, ...$message->toolResults];
        }
    }

    $kept = $path === 'text' ? $response->messages->all() : [...$sent, new AssistantMessage($response->text)];

    return ['results' => $results, 'history' => array_values($kept), 'events' => [], 'all' => g392pAllResults($sent), 'sent' => array_values($sent)];
}

/**
 * Puts a result into the segment of the earlier step that holds its call:
 * the tool message right after that step, or a new one there.
 *
 * @param  list<mixed>  $history
 * @return list<mixed>
 */
function g392pIntoEarlierSegment(array $history, ToolResult $result): array
{
    foreach ($history as $i => $message) {
        if (! $message instanceof AssistantMessage) {
            continue;
        }
        if (array_filter($message->toolCalls, fn (ToolCall $call): bool => g392pNames($call, $result)) === []) {
            continue;
        }
        $next = $history[$i + 1] ?? null;

        if ($next instanceof ToolResultMessage) {
            $history[$i + 1] = new ToolResultMessage([...$next->toolResults, $result], $next->toolApprovalResponses);
        } else {
            array_splice($history, $i + 1, 0, [new ToolResultMessage([$result], [])]);
        }

        return array_values($history);
    }

    return $history;
}

/**
 * Whether a result names this call: its id, tool and arguments.
 */
function g392pNames(ToolCall $call, ToolResult $result): bool
{
    return $result->toolCallId === $call->id && $result->toolName === $call->name && $result->args == $call->arguments();
}

/**
 * The steps of a history: each assistant message with tool calls, with the
 * results and decisions recorded after it up to the next such message (its
 * segment).
 *
 * @param  array<int, mixed>  $messages
 * @return list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>
 */
function g392pSteps(array $messages): array
{
    $steps = [];

    foreach (array_values($messages) as $message) {
        if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
            $steps[] = ['calls' => array_values($message->toolCalls), 'requests' => array_values($message->toolApprovalRequests), 'results' => [], 'responses' => []];
        } elseif ($message instanceof ToolResultMessage && $steps !== []) {
            $last = count($steps) - 1;
            $steps[$last]['results'] = [...$steps[$last]['results'], ...$message->toolResults];
            $steps[$last]['responses'] = [...$steps[$last]['responses'], ...$message->toolApprovalResponses];
        }
    }

    return $steps;
}

/**
 * @param  array<mixed>  $arguments
 * @return array<mixed>
 */
function g392pSorted(array $arguments): array
{
    ksort($arguments);

    return array_map(fn (mixed $v): mixed => is_array($v) ? g392pSorted($v) : $v, $arguments);
}

/**
 * Whether a call's arguments are in the stored form earlier versions gave
 * arguments they could not parse: one string under `raw` or `input`.
 */
function g392pWrapped(ToolCall $call): bool
{
    $arguments = $call->arguments();

    return count($arguments) === 1 && in_array(array_key_first($arguments), ['raw', 'input'], true) && is_string(reset($arguments));
}

/**
 * Which result of a segment answers which call of its step: a text that tells
 * no outcome is of the call with both its ids, so that of two equal calls each
 * keeps its own text. Then the same id, name and arguments, then a result
 * without arguments for a call in the stored form, then the same id and name, then the same id. Each result
 * answers one call; the calls are taken in order.
 *
 * @param  list<ToolCall>  $calls
 * @param  list<ToolResult>  $results
 * @return array<int, int> call index => result index
 */
function g392pAnswers(array $calls, array $results): array
{
    $passes = [
        fn (ToolCall $c, ToolResult $r): bool => in_array($r->result, G392P_TEXTS, true) && $c->resultId !== null && $r->toolCallResultId === $c->resultId && $r->toolCallId === $c->id && $r->toolName === $c->name,
        fn (ToolCall $c, ToolResult $r): bool => $r->toolCallId === $c->id && $r->toolName === $c->name && g392pSorted($r->args) === g392pSorted($c->arguments()),
        fn (ToolCall $c, ToolResult $r): bool => $r->args === [] && $r->toolCallId === $c->id && $r->toolName === $c->name && g392pWrapped($c),
        fn (ToolCall $c, ToolResult $r): bool => $r->toolCallId === $c->id && $r->toolName === $c->name,
        fn (ToolCall $c, ToolResult $r): bool => $r->toolCallId === $c->id,
    ];
    $answers = [];
    $taken = [];

    foreach ($passes as $matches) {
        foreach ($calls as $i => $call) {
            if (isset($answers[$i])) {
                continue;
            }

            foreach ($results as $j => $result) {
                if (! isset($taken[$j]) && $matches($call, $result)) {
                    $answers[$i] = $j;
                    $taken[$j] = true;

                    break;
                }
            }
        }
    }

    return $answers;
}

/**
 * A result as the model compares it: id, name, sorted arguments and content;
 * a refusal's message is not predicted, only that it is one.
 */
function g392pKey(string $id, string $name, array $arguments, string $content): string
{
    if ($arguments === [] && str_starts_with($content, 'Tool call arguments')) {
        $content = '*refused*';
    }

    return json_encode([$id, $name, g392pSorted($arguments)]).'|'.$content;
}

/**
 * The steps with each result among those of the step whose call it answers:
 * a result under both ids of an earlier call is of that call when a step
 * between the two uses the call's id again, and never of another. Any other
 * stays where it is, under its number.
 *
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>  $steps
 * @return list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: array<int, ToolResult>, responses: list<ToolApprovalResponse>}>
 */
function g392pBelonging(array $steps): array
{
    foreach ($steps as $k => $step) {
        foreach ($step['results'] as $j => $result) {
            $of = array_key_last(array_filter(array_slice($steps, 0, $k + 1), fn (array $one): bool => array_filter($one['calls'], fn (ToolCall $c): bool => $c->id === $result->toolCallId && $c->resultId === $result->toolCallResultId) !== []));
            $isUsedAgain = $of !== null && array_filter(array_merge(...array_column(array_slice($steps, $of + 1, $k - $of), 'calls')), fn (ToolCall $c): bool => $c->id === $result->toolCallId) !== [];

            if ($isUsedAgain) {
                unset($steps[$k]['results'][$j]);
                $steps[$of]['results'][] = $result;
            }
        }
    }

    return $steps;
}

/**
 * The calls of a history for which one expectation is left out, by their step
 * and their place in it. Read from the stored rows alone. In each of these
 * shapes calls of one step share their id:
 *
 * - D: behind a later step that uses the id again stands a result with both ids
 *   of a call, and its arguments give it to another call of the step. Once the
 *   call has its text, each resume can write that text one more time, also under
 *   the second id of an equal call, whose own text is read as this call's;
 * - E: calls alike in id, name and arguments, and the result of the first of
 *   them stands behind a later step without the id. The text of another one can
 *   be read as the first one's, and be written one more time;
 * - F: the same as D in the newest step, with the result directly behind it. The
 *   text of the call can be missing.
 *
 * D directly behind its own, earlier step is none of them, nor is D behind a
 * later step without the id: everything is asked there.
 *
 * @param  array<int, mixed>  $messages
 * @return array<string, string> the letter by "step/call"
 */
function g392pOpenShapes(array $messages): array
{
    $raw = g392pSteps($messages);
    $steps = g392pBelonging($raw);
    $isText = fn (ToolResult $r): bool => in_array($r->result, [G392P_NO_DECISION, G392P_LATER_STEP, G392P_NO_RESULT, G392P_REPEATED, G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL], true);
    $isOf = fn (ToolResult $r, ToolCall $c): bool => $r->toolCallId === $c->id && $r->toolCallResultId === $c->resultId;
    $open = [];

    foreach ($steps as $k => $step) {
        $told = g392pAnswers($step['calls'], array_filter($step['results'], fn (ToolResult $r): bool => ! $isText($r)));
        $late = array_merge([], ...array_column(array_slice($steps, $k + 1), 'results'));

        foreach ($step['calls'] as $i => $call) {
            if (! g392pIsGated($call->name)) {
                continue;
            }

            $isOwn = fn (ToolResult $r): bool => $isOf($r, $call) && ! $isText($r);
            $given = g392pAnswers($step['calls'], array_filter($step['results'], fn (ToolResult $r): bool => ! $isOf($r, $call) || ! $isText($r)));

            // Its own result is there, and is read as another call's.
            if (array_filter($step['results'], $isOwn) !== [] && ! isset($given[$i])) {
                if ($k === count($steps) - 1) {
                    $open["{$k}/{$i}"] = 'F';
                } elseif (array_filter($raw[$k]['results'], $isOwn) === []) {
                    $open["{$k}/{$i}"] = 'D';
                }

                continue;
            }

            // The first of the calls alike has its result later, and none has one here.
            $alike = array_keys(array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $call->id && $c->name === $call->name && g392pSorted($c->arguments()) === g392pSorted($call->arguments())));
            $ofFirst = array_filter($late, fn (ToolResult $r): bool => $isOf($r, $step['calls'][$alike[0]]) && ! $isText($r) && $r->toolName === $call->name && g392pSorted($r->args) === g392pSorted($call->arguments()));

            if ($alike[0] !== $i && $ofFirst !== [] && array_intersect_key($told, array_flip($alike)) === []) {
                $open["{$k}/{$i}"] = 'E';
            }
        }
    }

    return $open;
}

/**
 * Which result answers which call of an earlier step where its results stand on
 * both sides of a later use of the id: one that belongs here from behind that
 * use, and one from before it that is stored behind another step, under both
 * ids and with the arguments of its call. Both can be read beside their calls,
 * so each answers one. Empty for any other step. Prism can also leave the second
 * where it stands, as when its call was denied: so this only adds that a call
 * may get nothing.
 *
 * @param  list<ToolResult>  $stored  the results stored directly behind the step
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: array<int, ToolResult>, responses: list<ToolApprovalResponse>}>  $steps  the step and those after it
 * @return array<int, ToolResult> by the place of the call
 */
function g392pAnswersOfBoth(array $stored, array $steps): array
{
    $step = $steps[0];
    $later = array_merge([], ...array_column(array_slice($steps, 1), 'results'));
    $isOutput = fn (ToolResult $r): bool => ! in_array($r->result, G392P_TEXTS, true);
    $answers = [];

    foreach (array_unique(array_map(fn (ToolCall $c): string => $c->id, $step['calls'])) as $id) {
        $calls = array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $id);
        $moved = array_filter($step['results'], fn (ToolResult $r): bool => $r->toolCallId === $id && $isOutput($r) && ! in_array($r, $stored, true));
        $others = [];

        foreach ($calls as $call) {
            if (g392pNamedByBothIds([$step], $call)) {
                continue;
            }

            $others = [...$others, ...array_slice(array_filter($later, fn (ToolResult $r): bool => $isOutput($r) && $r->toolCallResultId === $call->resultId && g392pNames($call, $r)), 0, 1)];
        }
        if ($moved === []) {
            continue;
        }
        if ($others === []) {
            continue;
        }

        $results = [...array_values($step['results']), ...$others];

        foreach (g392pAnswers($calls, $results) as $i => $j) {
            $answers[$i] = $results[$j];
        }
    }

    return $answers;
}

/**
 * Why a gated call has no outcome at all, or null where nothing known explains
 * it. In both shapes the call shares its id and its tool with another call of
 * the step, and the stored result of that other call is read as this one's:
 *
 * - G: the arguments of that result fit no call of the step with this id and
 *   tool, so the first one without a result takes it;
 * - H: they fit several of them, which are equal, so the first of these takes
 *   it.
 *
 * @param  array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: array<int, ToolResult>, responses: list<ToolApprovalResponse>}  $step
 */
function g392pWithoutOutcome(array $step, ToolCall $call): ?string
{
    $sharing = array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $call->id && $c->name === $call->name);
    $shapes = [];

    foreach ($step['results'] as $result) {
        $isOfAnother = array_filter($sharing, fn (ToolCall $c): bool => $c !== $call && $c->id === $result->toolCallId && $c->name === $result->toolName && $c->resultId === $result->toolCallResultId) !== [];

        if (! $isOfAnother) {
            continue;
        }
        if (in_array($result->result, G392P_TEXTS, true)) {
            continue;
        }

        $fitting = array_filter($sharing, fn (ToolCall $c): bool => g392pSorted($c->arguments()) === g392pSorted($result->args));

        if ($fitting === []) {
            $shapes['G'] = true;
        } elseif (count($fitting) > 1 && in_array($call, $fitting, true)) {
            $shapes['H'] = true;
        }
    }

    return array_key_first($shapes);
}

/**
 * How many cases of a run may have this shape. In 15,000 drawn cases F came up
 * 47 times, D and E once each. The rates here are the highest that still fit
 * that count, and five times the spread is added, so that a run goes red when
 * the generator has changed and not by chance. The rates of G and H are set in
 * the same way: in 124,800 drawn cases G came up 1,456 times and H 432 times.
 */
function g392pOpenLimit(string $shape, int $cases): int
{
    $mean = $cases * match ($shape) {
        'F' => 0.0042,
        'G' => 0.013,
        'H' => 0.0039,
        default => 0.00037,
    };

    return (int) floor($mean + 5 * sqrt($mean) + 2);
}

/**
 * What one resume over this history must do, by the rules: the values of the
 * calls that run, and the results added to each step's segment.
 * `either` holds the calls the rules leave more than one outcome: what may be
 * added for each, null where it may get nothing.
 * `again` holds the texts that an open shape can bring one more time.
 *
 * @param  array<int, mixed>  $messages
 * @return array{runs: list<string>, added: array<int, list<string>>, either: list<array{step: int, keys: list<?string>}>, again: array<int, list<string>>, repeated: bool, answeredBefore: bool, replied: bool, yesBefore: bool, resultLater: bool}
 */
function g392pPredict(array $messages): array
{
    $raw = g392pSteps($messages);
    $steps = g392pBelonging($raw);
    $open = g392pOpenShapes($messages);
    $added = array_fill(0, count($steps), []);
    $either = $again = [];
    $runs = [];
    $answeredBefore = false;
    $repeated = $replied = false;
    $yesBefore = $resultLater = false;

    foreach ($steps as $k => $step) {
        $answers = g392pAnswers($step['calls'], $step['results']);

        foreach ($step['calls'] as $i => $call) {
            if (isset($answers[$i]) && g392pIsGated($call->name)) {
                $answeredBefore = true;
            }
        }

        $newest = $k === count($steps) - 1;

        if (! $newest) {
            $ofBoth = g392pAnswersOfBoth($raw[$k]['results'], array_slice($steps, $k));

            foreach ($step['calls'] as $i => $call) {
                $resultLater = $resultLater || (g392pIsGated($call->name) && g392pNamedByBothIds(array_slice($raw, $k + 1), $call));
                // Its text is stored, and can come one more time.
                if (in_array($open["{$k}/{$i}"] ?? null, ['D', 'E'], true) && g392pNamedByBothIds([$raw[$k]], $call)) {
                    $again[$k][] = $text = g392pKey($call->id, $call->name, $call->arguments(), G392P_NO_RESULT);
                    $either[] = ['step' => $k, 'keys' => [null, $text]];

                    continue;
                }

                if (! isset($answers[$i]) && g392pIsGated($call->name)) {
                    $key = fn (string $text): string => g392pKey($call->id, $call->name, $call->arguments(), $text);
                    $after = array_slice($steps, $k + 1);
                    $isApproved = g392pHoldsYes(array_slice($steps, $k), $call);
                    $isLater = g392pNamedByBothIds($after, $call);
                    $isOfAnother = array_filter($step['calls'], fn (ToolCall $other): bool => $other !== $call && $other->id === $call->id && g392pNamedByBothIds($after, $other)) !== [];
                    $fits = g392pResultLater($after, $call);
                    $yesBefore = $yesBefore || $isApproved;

                    if ($isLater) {
                        $either[] = ['step' => $k, 'keys' => [null, $key(G392P_NO_RESULT)]];

                        continue;
                    }

                    $texts = $fits && $isOfAnother && ! $isApproved // that one may be sent beside the other call
                        ? [$key(G392P_NO_RESULT), $key(G392P_LATER_STEP)]
                        : [$key($isApproved || $fits || g392pNamedByBothIds([$step], $call) ? G392P_NO_RESULT : G392P_LATER_STEP)];

                    if (isset($ofBoth[$i])) {
                        $either[] = ['step' => $k, 'keys' => [null, ...$texts]];
                    } elseif (count($texts) > 1) {
                        $either[] = ['step' => $k, 'keys' => $texts];
                    } else {
                        $added[$k][] = $texts[0];
                    }
                }
            }

            continue;
        }

        if (array_filter($step['calls'], fn (ToolCall $c): bool => g392pIsGated($c->name)) === []) {
            continue;
        }

        $unique = fn (array $values): bool => count($values) === count(array_unique($values));
        $repeated = ! $unique(array_map(fn (ToolCall $c): string => $c->id, $step['calls']))
            || ! $unique(array_map(fn (ToolApprovalRequest $r): string => $r->toolCallId, $step['requests']))
            || ! $unique(array_map(fn (ToolApprovalRequest $r): string => $r->approvalId, $step['requests']));
        $requestFor = [];

        foreach ($step['requests'] as $request) {
            $requestFor[$request->toolCallId] = $request;
        }

        // An approval id names one request across the conversation.
        $otherApprovalIds = [];

        foreach (array_slice($steps, 0, $k) as $other) {
            foreach ($other['requests'] as $request) {
                $otherApprovalIds[$request->approvalId] = true;
            }
        }

        foreach ($step['calls'] as $i => $call) {
            if (isset($answers[$i])) {
                continue;
            }
            if (! g392pIsGated($call->name)) {
                continue;
            }
            // The careful text where a reply already followed a yes for the call.
            $repliedTo = array_filter($step['requests'], fn (ToolApprovalRequest $r): bool => $r->toolCallId === $call->id && g392pReplyAfterYes($messages, $r->approvalId)) !== [];

            $request = $requestFor[$call->id] ?? null;

            // A second question about the one call with this id: another request
            // of the step, or a no stored after this step to the same call of an
            // earlier step that is not passed over. The reasons of every no, or
            // that it has more.
            $asks = array_filter($step['requests'], fn (ToolApprovalRequest $r): bool => $r->toolCallId === $call->id);
            $noBefore = $request === null || count(array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $call->id)) > 1 ? null : g392pNoBefore($steps, $k, $call);
            // A question that names no call could mean any of this step, unless
            // a question of an earlier step had its approval id.
            $strays = array_filter($step['requests'], fn (ToolApprovalRequest $r): bool => $r->toolCallId !== '' && ! isset($otherApprovalIds[$r->approvalId])
                && array_filter(array_merge(...array_column(array_slice($steps, 0, $k + 1), 'calls')), fn (ToolCall $c): bool => $c->id === $r->toolCallId) === []);
            $stopped = null;

            if ($request !== null && count(array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $call->id)) === 1 && ($noBefore !== null || count($asks) > 1 || $strays !== [])) {
                $reasons = [];

                foreach ($asks as $asked) {
                    foreach ($step['responses'] as $answer) {
                        if ($answer->approvalId === $asked->approvalId && ! $answer->approved && ! in_array($answer->reason, [null, ''], true)) {
                            $reasons[] = $answer->reason;
                        }
                    }
                }

                $stopped = implode('; ', array_unique([...$reasons, ...$noBefore ?? []])) ?: ($noBefore !== null || count($asks) > 1 ? G392P_MORE_QUESTIONS : G392P_NAMES_NO_CALL);
            }

            if ($repeated) {
                $text = g392pKey($call->id, $call->name, $call->arguments(), $repliedTo ? G392P_NO_RESULT : $stopped ?? G392P_REPEATED);

                if (isset($open["{$k}/{$i}"])) {
                    $either[] = ['step' => $k, 'keys' => [null, $text]];
                } else {
                    $added[$k][] = $text;
                }

                continue;
            }

            if ($request !== null && isset($otherApprovalIds[$request->approvalId])) {
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), $repliedTo ? G392P_NO_RESULT : $stopped ?? G392P_REPEATED);

                continue;
            }

            $response = null;
            $isNoAfterYes = false;

            // The first answer counts, but a no after a yes counts before it.
            foreach ($step['responses'] as $candidate) {
                if ($request !== null && $candidate->approvalId === $request->approvalId && ($response === null || ($response->approved && ! $candidate->approved))) {
                    $isNoAfterYes = $response !== null;
                    $response = $candidate;
                }
            }

            if (! $response instanceof ToolApprovalResponse) {
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), $stopped ?? G392P_NO_DECISION);
            } elseif ($isNoAfterYes) {
                $reason = in_array($stopped, [null, G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL], true) ? (string) $response->reason : $stopped;
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), $reason === '' ? G392P_NO_RESULT : G392P_NO_RESULT.'. '.$reason);
            } elseif (! $response->approved) {
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), $stopped === null ? $response->reason ?? G392P_DENIED : (in_array($stopped, [G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL], true) ? G392P_DENIED : $stopped));
            } elseif ($repliedTo) {
                $replied = true;
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), G392P_NO_RESULT);
            } elseif ($stopped !== null) {
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), $stopped);
            } elseif (g392pWrapped($call)) {
                $added[$k][] = g392pKey($call->id, $call->name, [], 'Tool call arguments');
            } else {
                $runs[] = (string) $call->arguments()['token'];
                $added[$k][] = g392pKey($call->id, $call->name, $call->arguments(), 'ran:'.$call->arguments()['token']);
            }
        }
    }

    return ['runs' => $runs, 'added' => $added, 'either' => $either, 'again' => $again, 'repeated' => $repeated, 'answeredBefore' => $answeredBefore, 'replied' => $replied, 'yesBefore' => $yesBefore, 'resultLater' => $resultLater];
}

/**
 * Whether the first decision stored after a step, in its own rows or later,
 * is a yes for the last request of the step that names this call.
 *
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>  $steps  the step and those after it
 */
function g392pHoldsYes(array $steps, ToolCall $call): bool
{
    $requests = array_values(array_filter($steps[0]['requests'], fn (ToolApprovalRequest $request): bool => $request->toolCallId === $call->id));

    if ($requests === []) {
        return false;
    }

    $approvalId = $requests[count($requests) - 1]->approvalId;
    $responses = array_values(array_filter(array_merge(...array_column($steps, 'responses')), fn (ToolApprovalResponse $response): bool => $response->approvalId === $approvalId));

    return ($responses[0] ?? null)?->approved === true;
}

/**
 * Whether the steps after a call's own hold more results with its id, name
 * and arguments than calls with them: one of them can only be its result.
 *
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>  $later  the steps after the call's step
 */
function g392pResultLater(array $later, ToolCall $call): bool
{
    $arguments = g392pSorted($call->arguments());
    $results = array_filter(array_merge(...array_column($later, 'results')), fn (ToolResult $r): bool => $r->toolCallId === $call->id && $r->toolName === $call->name && g392pSorted($r->args) === $arguments);
    $calls = array_filter(array_merge(...array_column($later, 'calls')), fn (ToolCall $c): bool => $c->id === $call->id && $c->name === $call->name && g392pSorted($c->arguments()) === $arguments);

    return count($results) > count($calls);
}

/**
 * Whether one of these steps holds a result with both ids of this call.
 *
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>  $steps
 */
function g392pNamedByBothIds(array $steps, ToolCall $call): bool
{
    return array_filter(array_merge(...array_column($steps, 'results')), fn (ToolResult $r): bool => $r->toolCallId === $call->id && $r->toolCallResultId === $call->resultId) !== [];
}

/**
 * The results a resume had to add, once it is known which it did add: for a
 * call with more than one outcome the one it got, else the first of them.
 *
 * @param  array{added: array<int, list<string>>, either: list<array{step: int, keys: list<?string>}>}  $predicted
 * @param  array<array-key, string>  $got
 * @return array<int, list<string>>
 */
function g392pSettled(array $predicted, array $got): array
{
    $added = $predicted['added'];
    $take = function (string $key) use (&$got): void {
        $at = array_search($key, $got, true);

        if ($at !== false) {
            unset($got[$at]);
        }
    };

    foreach (array_merge(...$added) as $key) {
        $take($key);
    }

    foreach ($predicted['either'] as ['step' => $k, 'keys' => $keys]) {
        $given = array_values(array_intersect($got, array_filter($keys)))[0] ?? $keys[0];

        if ($given === null) {
            continue;
        }

        $added[$k][] = $given;
        $take($given);
    }

    return $added;
}

/**
 * Whether the first decision after the newest step on this approval id is a
 * yes, and an assistant message that holds more than a question stands after
 * it.
 *
 * @param  array<int, mixed>  $messages
 */
function g392pReplyAfterYes(array $messages, string $approvalId): bool
{
    $messages = array_values($messages);
    $decision = null;

    foreach (array_slice($messages, g392pLastToolStep($messages) + 1) as $message) {
        if ($decision === true && $message instanceof AssistantMessage && ($message->content !== '' || $message->toolCalls !== [] || $message->toolApprovalRequests === [])) {
            return true;
        }

        foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
            if ($response->approvalId === $approvalId) {
                $decision ??= $response->approved;
            }
        }
    }

    return false;
}

/**
 * The reasons of every no stored after step $k that stops this call: one to a
 * question of an earlier step about the same id, name and arguments. A result
 * under both ids of that call, behind its step or later, passes a no over where
 * the question was answered between the two steps, or where the result is this
 * very no; the texts that tell no outcome never do. Null when no such no is
 * stored there.
 *
 * @param  list<array{calls: list<ToolCall>, requests: list<ToolApprovalRequest>, results: list<ToolResult>, responses: list<ToolApprovalResponse>}>  $steps
 * @return ?list<string>
 */
function g392pNoBefore(array $steps, int $k, ToolCall $call): ?array
{
    $texts = [G392P_NO_DECISION, G392P_LATER_STEP, G392P_NO_RESULT, G392P_REPEATED, G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL];
    $isSame = fn (string $name, array $arguments): bool => $name === $call->name && g392pSorted($arguments) === g392pSorted($call->arguments());
    $responses = array_merge(...array_column(array_slice($steps, $k), 'responses'));
    $reasons = null;

    foreach (array_slice($steps, 0, $k) as $j => $step) {
        $same = array_filter($step['calls'], fn (ToolCall $c): bool => $c->id === $call->id && $isSame($c->name, $c->arguments()));
        $told = array_filter(array_merge(...array_column(array_slice($steps, $j), 'results')), fn (ToolResult $r): bool => $isSame($r->toolName, $r->args) && ! in_array($r->result, $texts, true));
        $between = array_column(array_merge(...array_column(array_slice($steps, $j, $k - $j), 'responses')), 'approvalId');

        foreach ($step['requests'] as $request) {
            foreach ($request->toolCallId === $call->id ? $responses : [] as $response) {
                if ($response->approvalId !== $request->approvalId) {
                    continue;
                }

                if ($response->approved) {
                    continue;
                }

                $passes = fn (ToolResult $r): bool => in_array($request->approvalId, $between, true) || $r->result === ($response->reason ?? G392P_DENIED);
                $open = array_filter($same, fn (ToolCall $c): bool => array_filter($told, fn (ToolResult $r): bool => $r->toolCallId === $c->id && $r->toolCallResultId === $c->resultId && $passes($r)) === []);

                if ($open !== []) {
                    $reasons = [...$reasons ?? [], ...in_array($response->reason, [null, ''], true) ? [] : [$response->reason]];
                }
            }
        }
    }

    return $reasons;
}

/**
 * The results added to each step's segment between two histories, and
 * whether any result was lost.
 *
 * @param  array<int, mixed>  $before
 * @param  array<int, mixed>  $after
 * @return array{added: array<int, list<string>>, addedAt: array<int, list<int>>, lost: bool, steps: int}
 */
function g392pAdded(array $before, array $after): array
{
    $old = g392pSteps($before);
    $new = g392pSteps($after);
    $added = [];
    $addedAt = [];
    $lost = count($old) !== count($new);

    foreach ($new as $k => $step) {
        $remaining = array_map(fn (ToolResult $r): string => g392pKey($r->toolCallId, $r->toolName, $r->args, (string) $r->result), $old[$k]['results'] ?? []);
        $added[$k] = [];
        $addedAt[$k] = [];

        foreach ($step['results'] as $j => $result) {
            $key = g392pKey($result->toolCallId, $result->toolName, $result->args, (string) $result->result);
            $at = array_search($key, $remaining, true);

            if ($at === false) {
                $added[$k][] = $key;
                $addedAt[$k][] = $j;
            } else {
                unset($remaining[$at]);
            }
        }

        $lost = $lost || $remaining !== [];
    }

    return ['added' => $added, 'addedAt' => $addedAt, 'lost' => $lost, 'steps' => count($new)];
}

/**
 * Whether the Responses request a resume over $history would send repeats a
 * key: two calls of one message under one call_id or item id, or two outputs
 * of the request under one call_id, counting the results the model says the
 * resume adds. The Responses API takes one output per call_id.
 *
 * @param  list<mixed>  $history
 * @param  array<int, list<string>>  $added
 */
function g392pResponsesRepeats(array $history, array $added): bool
{
    $repeats = fn (array $keys): bool => count($keys) !== count(array_unique($keys));
    $outputs = [];

    foreach (g392pSteps($history) as $k => $step) {
        if ($repeats(array_map(fn (ToolCall $c): string => $c->resultId ?? $c->id, $step['calls']))
            || $repeats(array_map(fn (ToolCall $c): string => $c->id, $step['calls']))) {
            return true;
        }

        $callIdOf = [];

        foreach ($step['calls'] as $call) {
            $callIdOf[$call->id] = $call->resultId ?? $call->id;
        }

        foreach ($step['results'] as $result) {
            $outputs[] = (string) ($result->toolCallResultId ?? $result->toolCallId);
        }

        foreach ($added[$k] ?? [] as $key) {
            $id = json_decode(strstr($key, '|', true) ?: '[]', true)[0] ?? '';
            $outputs[] = $callIdOf[$id] ?? $id;
        }
    }

    return $repeats(array_filter($outputs, fn (string $o): bool => $o !== ''));
}

/**
 * Whether Gemini's wire would credit a result of $history to a call that is
 * not its own, or to none. Gemini sends a result under its tool name alone,
 * and the results after a message of calls answer that message's calls of
 * the name in order: the n-th result under a name answers the n-th call of
 * it. A message that makes no call (a reply in text) leaves those calls
 * answerable; a user turn between a call and a result separates them. A result whose id names a call is that call's; one whose id names no
 * call, or that has none, may answer any call of its name, unless two calls
 * of that name have no id, which nothing on the wire tells apart. Read from
 * the wire format, not from the code that checks it.
 *
 * @param  list<mixed>  $history
 */
function g392pGeminiWireMispairs(array $history): bool
{
    $calls = null;
    $earlier = [];
    $seen = [];

    foreach ($history as $message) {
        if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
            foreach ($calls ?? [] as $call) {
                $earlier[$call->id] = true;
            }

            $calls = $message->toolCalls;
            $seen = [];

            continue;
        }

        // A user turn between a call and a result separates them on the wire.
        if ($message instanceof UserMessage) {
            foreach ($calls ?? [] as $call) {
                $earlier[$call->id] = true;
            }

            $calls = null;

            continue;
        }

        if (! $message instanceof ToolResultMessage) {
            continue;
        }

        foreach ($message->toolResults as $result) {
            $ofName = array_values(array_filter($calls ?? [], fn (ToolCall $c): bool => $c->name === $result->toolName));
            $n = $seen[$result->toolName] ?? 0;
            $seen[$result->toolName] = $n + 1;
            $lands = $ofName[$n] ?? null;
            $ownCall = $result->toolCallId !== '' && array_filter($calls ?? [], fn (ToolCall $c): bool => $c->id === $result->toolCallId) !== [];
            $withoutId = count(array_filter($ofName, fn (ToolCall $c): bool => $c->id === ''));

            if ($lands === null
                || ($ownCall && $lands->id !== $result->toolCallId)
                || (! $ownCall && $result->toolCallId !== '' && isset($earlier[$result->toolCallId]))
                || (! $ownCall && $withoutId > 1)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Whether the results of the newest step, with those a resume adds, would reach
 * another call on Gemini's wire. For each tool, gated or not:
 *
 * - directly behind the step, in the order of its calls, stand the added results,
 *   the ones stored there, and the ones stored behind a reply that are moved
 *   there;
 * - a result behind a reply is not moved where the first decision about its call
 *   is a no, or where its id is empty or that of another call too and its
 *   arguments are not the call's own;
 * - all of them are put in the order of the calls, unless one has an empty id and
 *   arguments that are not its call's own: that one does not tell its call.
 *
 * A result with an id must then stand at the place of its call. Two examples are
 * the seeds 324429207 (gated tool) and 657675969 (free tool).
 *
 * @param  list<mixed>  $history  one whose newest step repeats no call id
 */
function g392pGeminiPlacesMispair(array $history): bool
{
    $at = g392pLastToolStep($history);

    if ($at < 0) {
        return false;
    }

    $calls = $first = $behind = $results = [];
    $uses = array_count_values(array_map(fn (ToolCall $c): string => $c->id, array_merge(...array_column(g392pSteps($history), 'calls'))));
    $isBehind = false;

    foreach ($history as $message) {
        foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
            $first[] = $response;
        }
    }

    foreach ($history[$at]->toolCalls as $call) {
        $calls[$call->id] = $call;
    }

    foreach (array_slice($history, $at + 1) as $message) {
        $isBehind = $isBehind || ! $message instanceof ToolResultMessage;

        foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
            $results[$result->toolCallId] = $result;

            if ($isBehind) {
                $behind[$result->toolCallId] = true;
            }
        }
    }

    $fits = fn (string $id): bool => g392pSorted($calls[$id]->arguments()) === g392pSorted($results[$id]->args);
    $isDenied = function (string $id) use ($history, $at, $first, $results): bool {
        $asked = array_map(fn (ToolApprovalRequest $r): string => $r->approvalId, array_filter($history[$at]->toolApprovalRequests, fn (ToolApprovalRequest $r): bool => $r->toolCallId === $id));
        $decision = array_values(array_filter($first, fn (ToolApprovalResponse $r): bool => in_array($r->approvalId, $asked, true)))[0] ?? null;

        return $decision !== null && ! $decision->approved && $results[$id]->result !== ($decision->reason ?? G392P_DENIED);
    };

    foreach ([...G392P_GATED, ...G392P_UNGATED] as $tool) {
        $places = array_map(strval(...), array_keys(array_filter($calls, fn (ToolCall $c): bool => $c->name === $tool)));
        // A gated call without a result gets one, a free one does not.
        $order = array_values(array_filter($places, fn (string $id): bool => isset($results[$id]) || g392pIsGated($tool)));

        if (in_array('', $places, true) && isset($results['']) && ! $fits('')) {
            $isLeft = fn (string $id): bool => isset($behind[$id]) && ($isDenied($id) || (($id === '' || $uses[$id] > 1) && ! $fits($id)));
            $left = array_values(array_filter(array_map(strval(...), array_keys($behind)), fn (string $id): bool => in_array($id, $order, true) && $isLeft($id)));
            $order = [...array_values(array_diff($order, $left)), ...$left];
        }

        foreach ($order as $place => $id) {
            if ($id !== '' && $places[$place] !== $id) {
                return true;
            }
        }
    }

    return false;
}

/**
 * One resume over $history on $path, checked against the model: the calls
 * that ran, the results added to each segment (and, on a stream, the events),
 * and afterwards every gated call answered by exactly one result of its own
 * segment, every added result answering a call.
 *
 * @param  list<mixed>  $history
 * @param  list<string>  $ran
 * @return array{violation: ?string, history: list<mixed>, predicted: array{runs: list<string>, added: array<int, list<string>>, repeated: bool, answeredBefore: bool}}
 */
function g392pModelResume(string $path, array $history, array &$ran, string $provider, string $label): array
{
    $predicted = g392pPredict($history);
    $before = count($ran);
    $done = fn (?string $violation, array $kept, bool $refused = false): array => ['violation' => $violation === null ? null : "{$label}: {$violation}", 'history' => $kept, 'predicted' => $predicted, 'refused' => $refused];
    $sentBefore = count(Http::recorded());

    try {
        $resumed = g392pResume($path, $history, $ran, $provider);
    } catch (PrismDuplicateToolCallId|PrismUnresolvedToolResult $refusal) {
        // A refusal is acceptable only where the history, read as the wire
        // reads it, cannot be paired, and only when nothing went over the wire
        // and no tool ran.
        $expected = $provider === 'openai'
            ? $refusal instanceof PrismDuplicateToolCallId && g392pResponsesRepeats($history, g392pSettled($predicted, array_filter(array_merge([], ...array_column($predicted['either'], 'keys')))))
            : $provider === 'gemini' && (g392pGeminiWireMispairs($history) || ($predicted['runs'] !== [] && g392pGeminiPlacesMispair($history)));

        $sent = count(Http::recorded()) - $sentBefore;
        $runs = array_slice($ran, $before);

        if (! $expected) {
            return $done('refused where the model expects a request, with '.$refusal::class.", after sending {$sent} request(s) and running ".json_encode($runs), $history, true);
        }

        return $done($sent === 0 && $runs === [] ? null : "refused after sending {$sent} request(s) and running ".json_encode($runs), $history, true);
    }

    $gotRuns = array_slice($ran, $before);
    $wantRuns = $predicted['runs'];
    sort($gotRuns);
    sort($wantRuns);

    if (count(array_slice($ran, $before)) > count($wantRuns) && $wantRuns === []) {
        return $done('invariant 3 (nothing may run): ran '.json_encode($gotRuns), $resumed['history']);
    }

    if ($gotRuns !== $wantRuns) {
        return $done('invariants 1-4 (ran set differs): ran '.json_encode($gotRuns).', model '.json_encode($wantRuns), $resumed['history']);
    }

    if ($path === 'stream') {
        $got = array_map(fn (ToolResultEvent $e): string => g392pKey($e->toolResult->toolCallId, $e->toolResult->toolName, $e->toolResult->args, (string) $e->toolResult->result), $resumed['events']);
        $wanted = g392pSettled($predicted, $got);
        $want = array_merge(...$wanted);
        sort($got);
        sort($want);

        if ($got !== $want) {
            return $done('invariant 5/6 (stream results): '.json_encode($got).', model '.json_encode($want), $resumed['history']);
        }

        foreach ($resumed['events'] as $event) {
            if ($event->success !== str_starts_with((string) $event->toolResult->result, 'ran:')) {
                return $done('invariant 6 (stream event status): '.json_encode([$event->toolResult->result, $event->success]), $resumed['history']);
            }
        }

        $kept = g392pKeepStream($history, $resumed['events'], $wanted);
    } else {
        $kept = $resumed['history'];
        $actual = g392pAdded($history, $resumed['sent']);

        if ($actual['lost']) {
            return $done('invariant 5 (a recorded result was lost)', $kept);
        }

        foreach (g392pSettled($predicted, array_merge(...$actual['added'])) as $k => $want) {
            $got = $actual['added'][$k] ?? [];
            sort($got);
            sort($want);

            if ($got !== $want) {
                return $done("invariant 5/6 (step {$k} results): added ".json_encode($got).', model '.json_encode($want), $kept);
            }
        }
    }

    $final = $path === 'stream' ? $kept : $resumed['sent'];
    $added = g392pAdded($history, $final);

    $storedSteps = g392pSteps($final);
    $finalSteps = g392pBelonging($storedSteps);
    $open = g392pOpenShapes($history);

    foreach ($finalSteps as $k => $step) {
        $answers = g392pAnswers($step['calls'], $step['results']);
        $ofBoth = $k === count($finalSteps) - 1 ? [] : g392pAnswersOfBoth($storedSteps[$k]['results'], array_slice($finalSteps, $k));

        foreach ($step['calls'] as $i => $call) {
            // In these shapes what it has is there, under both its ids.
            $isThere = in_array($open["{$k}/{$i}"] ?? null, ['E', 'F'], true) && g392pNamedByBothIds([$step], $call);

            if (g392pIsGated($call->name) && ! isset($answers[$i]) && ! isset($ofBoth[$i]) && ! $isThere && ! g392pNamedByBothIds(array_slice($finalSteps, $k + 1), $call)) {
                return $done("invariant 5 (one outcome per gated call): step {$k} call {$i} ({$call->id}) has none", $kept);
            }

            // What is read as its result can be another call's, by the second id.
            $read = isset($answers[$i]) ? $step['results'][$answers[$i]] : $ofBoth[$i] ?? null;

            if (g392pIsGated($call->name) && $call->resultId !== null && $read instanceof ToolResult && $read->toolCallResultId !== $call->resultId && ! g392pNamedByBothIds($finalSteps, $call)) {
                $shape = g392pWithoutOutcome($step, $call);

                if ($shape === null) {
                    return $done("invariant 5 (one outcome per gated call): step {$k} call {$i} ({$call->id}) has only the result of another call", $kept);
                }

                if (! in_array(G392PropertyFake::$seed, G392PropertyFake::$open[$shape] ?? [], true)) {
                    G392PropertyFake::$open[$shape][] = G392PropertyFake::$seed;
                }
            }
        }

        foreach ($added['addedAt'][$k] ?? [] as $j) {
            if (! in_array($j, $answers, true)) {
                return $done("invariant 5 (one outcome per gated call): step {$k} holds an added result that answers no call", $kept);
            }
        }
    }

    return $done(null, $kept);
}

/**
 * What a streaming caller stores: each event's result put in the segment of
 * the step the model gave it to, then the answer. Calls of two steps can be the
 * same in id, tool, arguments and text: then each step gets the result that has
 * the second id of its own call.
 *
 * @param  list<mixed>  $history
 * @param  list<ToolResultEvent>  $events
 * @param  array<int, list<string>>  $added
 * @return list<mixed>
 */
function g392pKeepStream(array $history, array $events, array $added): array
{
    $history = array_values($history);
    $byKey = [];

    foreach ($events as $event) {
        $byKey[g392pKey($event->toolResult->toolCallId, $event->toolResult->toolName, $event->toolResult->args, (string) $event->toolResult->result)][] = $event->toolResult;
    }

    $stepAt = [];

    foreach ($history as $i => $message) {
        if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
            $stepAt[] = $i;
        }
    }

    // Last step first, so earlier positions stay valid.
    foreach (array_reverse(array_keys($stepAt)) as $k) {
        $results = [];

        $secondIds = array_map(fn (ToolCall $call): ?string => $call->resultId, $history[$stepAt[$k]]->toolCalls);

        foreach ($added[$k] ?? [] as $key) {
            $own = array_filter($byKey[$key] ?? [], fn (ToolResult $result): bool => in_array($result->toolCallResultId, $secondIds, true));
            $at = array_key_first($own) ?? array_key_first($byKey[$key] ?? []);
            $results[] = $byKey[$key][$at] ?? null;
            unset($byKey[$key][$at]);
        }

        $results = array_values(array_filter($results));

        if ($results === []) {
            continue;
        }

        $end = $stepAt[$k + 1] ?? count($history);
        $last = null;

        for ($i = $stepAt[$k] + 1; $i < $end; $i++) {
            if ($history[$i] instanceof ToolResultMessage) {
                $last = $i;
            }
        }

        if ($last !== null) {
            $history[$last] = new ToolResultMessage([...$history[$last]->toolResults, ...$results], $history[$last]->toolApprovalResponses);
        } else {
            array_splice($history, $end, 0, [new ToolResultMessage($results, [])]);
        }
    }

    return [...$history, new AssistantMessage('{"answer":"done"}')];
}

/**
 * Every tool result anywhere in a history.
 *
 * @param  array<int, mixed>  $messages
 * @return list<ToolResult>
 */
function g392pAllResults(array $messages): array
{
    $all = [];

    foreach ($messages as $message) {
        if ($message instanceof ToolResultMessage) {
            $all = [...$all, ...$message->toolResults];
        }
    }

    return $all;
}

/**
 * @param  list<mixed>  $messages
 */
function g392pLastToolStep(array $messages): int
{
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        if ($messages[$i] instanceof AssistantMessage && $messages[$i]->toolCalls !== []) {
            return $i;
        }
    }

    return -1;
}

/**
 * Builds the stored history for a direct case.
 *
 * @param  array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>, split: bool}  $case
 * @return list<mixed>
 */
function g392pHistory(array $case): array
{
    $calls = array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['tool'], g392pStored($case, $call['token'], g392pCallArgs($case, $call['token'])), "call_{$call['token']}"), $case['calls']);
    $requests = array_map(fn (array $r): ToolApprovalRequest => new ToolApprovalRequest($r['approvalId'], $r['toolCallId'], ToolApprovalRequest::ARGUMENTS_AS_SENT), $case['requests']);
    $responses = array_map(fn (array $r): ToolApprovalResponse => new ToolApprovalResponse($r['approvalId'], $r['approved'], $r['reason']), $case['responses']);
    $prior = [];

    foreach ($case['calls'] as $call) {
        if (in_array($call['token'], $case['prior'], true)) {
            $prior[] = new ToolResult($call['id'], $call['tool'], g392pResultArgs($case, $call['token']), "prior:{$call['token']}", "call_{$call['token']}");
        }
    }

    $rows = $case['rows'] ?? [];
    $rowsAt = fn (int $at): array => array_map(g392pRowMessage(...), array_values(array_filter($rows, fn (array $row): bool => $row['at'] === $at)));
    $history = [new UserMessage('Do the things')];
    $earlier = $case['earlier'] ?? null;

    if ($earlier !== null) {
        $earlierResponses = array_map(fn (array $r): ToolApprovalResponse => new ToolApprovalResponse($r['approvalId'], $r['approved'], $r['reason']), $earlier['responses']);
        $earlierPrior = [];

        foreach ($earlier['calls'] as $call) {
            if (in_array($call['token'], $earlier['prior'], true)) {
                $earlierPrior[] = new ToolResult($call['id'], $call['tool'], g392pResultArgs($case, $call['token']), "prior:{$call['token']}", "call_{$call['token']}");
            }
        }

        $history[] = new AssistantMessage(
            '',
            array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['tool'], g392pStored($case, $call['token'], g392pCallArgs($case, $call['token'])), "call_{$call['token']}"), $earlier['calls']),
            [],
            array_map(fn (array $r): ToolApprovalRequest => new ToolApprovalRequest($r['approvalId'], $r['toolCallId'], ToolApprovalRequest::ARGUMENTS_AS_SENT), $earlier['requests']),
        );

        $segmentResponses = $earlier['decisionsAt'] === 'segment' ? $earlierResponses : [];

        if ($earlierPrior !== [] || $segmentResponses !== []) {
            $history[] = new ToolResultMessage($earlierPrior, $segmentResponses);
        }

        if ($earlier['gap']) {
            $history[] = new UserMessage('Something else, then.');
        }

        if ($earlier['decisionsAt'] === 'final') {
            $responses = [...$responses, ...$earlierResponses];
        }
    }

    $reusedApproval = g392pReusedApproval($case);

    if ($reusedApproval !== null && $requests !== []) {
        $requests[0] = new ToolApprovalRequest($reusedApproval, $requests[0]->toolCallId, ToolApprovalRequest::ARGUMENTS_AS_SENT);

        if ($case['reuse']['decision'] === 'before') {
            $history[] = new ToolResultMessage([], [new ToolApprovalResponse($reusedApproval, true)]);
        }

        if ($case['reuse']['decision'] === 'after' || $case['reuse']['resend']) {
            $responses[] = new ToolApprovalResponse($reusedApproval, true);
        }
    }

    $refusal = $case['refusal'] ?? null;

    if ($refusal !== null) {
        if ($refusal['earlierArgless']) {
            $history[] = new AssistantMessage('', [new ToolCall($refusal['id'], $refusal['tool'], g392pStored($case, 'none', []), 'call_none')]);
        }

        $calls[] = new ToolCall($refusal['id'], $refusal['tool'], g392pStored($case, 'raw', ['raw' => $refusal['raw']]), 'call_raw');
        $prior[] = new ToolResult($refusal['id'], $refusal['tool'], [], "refused:{$refusal['raw']}", 'call_raw');

        if ($refusal['approved']) {
            $requests[] = new ToolApprovalRequest('apr_r', $refusal['id'], ToolApprovalRequest::ARGUMENTS_AS_SENT);
            $responses[] = new ToolApprovalResponse('apr_r', true);
        }
    }

    $history = [...$history, new AssistantMessage('', $calls, [], $requests), ...$rowsAt(0)];
    $inserts = $case['inserts'] ?? [];
    $later = 0;
    $insertsAt = function (string $when) use ($inserts, $case, &$later): array {
        $out = [];

        foreach ($inserts as $insert) {
            if ($insert['when'] === $when) {
                $out[] = g392pInsertMessage($insert, $case['calls'], $insert['kind'] === 'assistant_call' ? $later++ : $later, $case);
            }
        }

        return $out;
    };
    // A later step before the decision would otherwise put the prior results
    // in its segment rather than the parked step's.
    $split = $case['split'] || array_filter($inserts, fn (array $i): bool => $i['kind'] === 'assistant_call' && $i['when'] === 'before_decision') !== [];

    $spread = $case['spread'] ?? null;

    if ($spread !== null && $prior !== []) {
        // One row per prior result, some before the decision row and some
        // after it, all in the parked step's segment.
        $rowsFor = function (string $when) use ($spread, $prior): array {
            $picked = [];

            foreach ($prior as $i => $result) {
                $at = $spread[$i] ?? ['when' => 'before', 'order' => $i];

                if ($at['when'] === $when) {
                    $picked[] = [$at['order'], $i, $result];
                }
            }

            usort($picked, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return array_map(fn (array $p): ToolResultMessage => new ToolResultMessage([$p[2]], []), $picked);
        };

        $history = [...$history, ...$rowsFor('before'), ...$rowsAt(1), ...$insertsAt('before_decision')];
        $history[] = new ToolResultMessage([], $responses);
        $history = [...$history, ...$rowsFor('after')];
    } elseif ($split && $prior !== []) {
        $history[] = new ToolResultMessage($prior, []);
        $history = [...$history, ...$rowsAt(1), ...$insertsAt('before_decision')];
        $history[] = new ToolResultMessage([], $responses);
    } else {
        $history = [...$history, ...$rowsAt(1), ...$insertsAt('before_decision')];
        $history[] = new ToolResultMessage($prior, $responses);
    }

    return [...$history, ...$insertsAt('after_decision')];
}

/**
 * Whether a gated and an ungated call share an id and only one of the two
 * already has a result. The per-id-group generator never produced this, and
 * that is how a gated call left with no outcome went unseen; the coverage
 * check requires it so the gap cannot come back silently.
 *
 * @param  array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>}  $case
 */
function g392pSharedIdPartial(array $case): bool
{
    foreach ($case['calls'] as $gated) {
        foreach ($case['calls'] as $ungated) {
            if (g392pIsGated($gated['tool']) && ! g392pIsGated($ungated['tool']) && $gated['id'] === $ungated['id']
                && in_array($gated['token'], $case['prior'], true) !== in_array($ungated['token'], $case['prior'], true)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Where forged results sit relative to later steps: `forged-later-same-id`
 * when one sits in the segment of a later step whose call has the forged
 * call's id, `forged-later-other-id` when that later call has another id.
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function g392pForgedAfterLaterStep(array $case): array
{
    $calls = $case['calls'];
    $kinds = [];
    $laterId = null;
    $n = 0;

    foreach ($case['inserts'] ?? [] as $insert) {
        if ($insert['kind'] === 'assistant_call') {
            $laterId = ($insert['reuse'] ?? true) ? $calls[$insert['call']]['id'] : 'later'.$n++;
        } elseif ($insert['kind'] === 'tool_result' && $laterId !== null) {
            $kinds[] = $laterId === $calls[$insert['call']]['id'] ? 'forged-later-same-id' : 'forged-later-other-id';
        }
    }

    return $kinds;
}

/**
 * Which stored argument forms the case used: `args-string` and
 * `args-spaced` for text arguments, `args-string-reused-id` when a call
 * stored as text shares its id with a call of another step, and
 * `args-none-text` for a no-argument call stored as '' or '{}'.
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function g392pFormShapes(array $case): array
{
    $forms = $case['forms'] ?? [];
    $shapes = [];
    $byStep = ['main' => $case['calls'], 'earlier' => $case['earlier']['calls'] ?? []];
    $n = 0;

    foreach ($case['inserts'] ?? [] as $insert) {
        if ($insert['kind'] === 'assistant_call') {
            $id = ($insert['reuse'] ?? true) ? $case['calls'][$insert['call']]['id'] : "later{$n}";
            $byStep['later'.$n] = [['id' => $id, 'token' => 'l'.$n]];
            $n++;
        }
    }

    foreach ($byStep as $step => $calls) {
        foreach ($calls as $call) {
            $form = $forms[$call['token']] ?? 'array';

            if ($form === 'array') {
                continue;
            }

            $shapes[] = "args-{$form}";

            foreach ($byStep as $other => $otherCalls) {
                if ($other !== $step && in_array($call['id'], array_column($otherCalls, 'id'), true)) {
                    $shapes[] = 'args-string-reused-id';
                }
            }
        }
    }

    if (($case['refusal']['earlierArgless'] ?? false) && in_array($forms['none'] ?? 'array', ['empty', 'object'], true)) {
        $shapes[] = 'args-none-text';
    }

    return array_values(array_unique($shapes));
}

/**
 * The approval id the resumed step's first request takes from the earlier
 * step's first request, or null.
 *
 * @param  array<string, mixed>  $case
 */
function g392pReusedApproval(array $case): ?string
{
    if (($case['reuse'] ?? null) === null || ($case['earlier']['requests'] ?? []) === [] || $case['requests'] === []) {
        return null;
    }

    return $case['earlier']['requests'][0]['approvalId'];
}

/**
 * Whether the parked step repeats a call id, and its prior results for two
 * calls with that id, carrying different arguments, sit in separate rows of
 * its segment.
 *
 * @param  array<string, mixed>  $case
 */
function g392pRowsRepeatedId(array $case): bool
{
    if (($case['spread'] ?? null) === null) {
        return false;
    }

    $byId = [];

    foreach ($case['calls'] as $call) {
        if (in_array($call['token'], $case['prior'], true)) {
            $byId[$call['id']][] = json_encode(g392pSorted(g392pResultArgs($case, $call['token'])));
        }
    }

    foreach ($byId as $args) {
        if (count(array_unique($args)) >= 2) {
            return true;
        }
    }

    return false;
}

/**
 * Whether only the approval ids of the step's requests repeat: its call ids
 * and its requests' call ids are all distinct.
 *
 * @param  array{calls: list<array{id: string}>, requests: list<array{approvalId: string, toolCallId: string}>}  $case
 */
function g392pOnlyApprovalIdsRepeat(array $case): bool
{
    $distinct = fn (array $values): bool => count($values) === count(array_unique($values));

    return $distinct(array_column($case['calls'], 'id'))
        && $distinct(array_column($case['requests'], 'toolCallId'))
        && ! $distinct(array_column($case['requests'], 'approvalId'));
}

/**
 * Checks every invariant for one resume. Returns the first violation, or null.
 *
 * @param  array{calls: list<array{id: string, tool: string, token: string}>, prior: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>}  $case
 * @param  array{runs: list<string>, outcomes: array<string, string>, approvals: array<string, string>, repeated: bool}  $expected
 * @param  list<string>  $ran
 * @param  list<ToolResult>  $results
 * @param  list<ToolResultEvent>  $events
 */
function g392pViolation(array $case, array $expected, array $ran, array $results, array $events, string $path): ?string
{
    foreach ([
        'repeated' => $expected['repeated'] && $expected['outcomes'] !== [],
        'ran' => $expected['runs'] !== [],
        'denied' => array_intersect($expected['outcomes'], [G392P_DENIED, 'not this one']) !== [],
        'undecided' => in_array(G392P_NO_DECISION, $expected['outcomes'], true),
    ] as $kind => $hit) {
        if ($hit) {
            G392PropertyFake::$seen[$kind] = true;
        }
    }

    $byToken = [];

    foreach ($case['calls'] as $call) {
        $byToken[$call['token']] = $call;
    }

    $decision = [];

    foreach ($case['responses'] as $response) {
        $decision[$response['approvalId']] ??= $response;
    }

    // 3. a call runs at most once.
    if (count($ran) !== count(array_unique($ran))) {
        return 'invariant 3 (runs at most once): ran '.json_encode($ran);
    }

    foreach ($ran as $token) {
        $call = $byToken[$token] ?? null;

        if ($call === null || ! g392pIsGated($call['tool'])) {
            return "an ungated or unknown call ran on resume: {$token}";
        }

        // 4. a repeated-id step runs none of its gated calls.
        if ($expected['repeated']) {
            return "invariant 4 (repeated ids run nothing): {$token} ran";
        }

        // 1 + 2. the call's own request was approved, and that approve was
        // not used by another call.
        $own = array_values(array_filter($case['requests'], fn (array $r): bool => $r['toolCallId'] === $call['id']));

        if (count($own) !== 1) {
            return "invariant 2 (one decision, one call): {$token} ran with ".count($own).' requests for its id';
        }

        $response = $decision[$own[0]['approvalId']] ?? null;

        if ($response === null || ! $response['approved']) {
            return "invariant 1 (denied or undecided never runs): {$token} ran, decision ".json_encode($response);
        }
    }

    $usedApprovals = array_intersect_key($expected['approvals'], array_flip($ran));

    if (count($usedApprovals) !== count(array_unique($usedApprovals))) {
        return 'invariant 2 (one decision, one call): '.json_encode($usedApprovals);
    }

    // full equality with the model.
    $got = $ran;
    $want = $expected['runs'];
    sort($got);
    sort($want);

    if ($got !== $want) {
        return 'ran set differs: ran '.json_encode($got).', model '.json_encode($want);
    }

    // 5 + 6. every gated call has exactly one recorded outcome, and it says
    // what actually happened.
    $recorded = [];

    foreach ($results as $result) {
        $token = (string) ($result->args['token'] ?? '?');
        $recorded[$token][] = $result;
    }

    foreach ($expected['outcomes'] as $token => $outcome) {
        $mine = $recorded[$token] ?? [];

        if (count($mine) !== 1) {
            return "invariant 5 (one outcome per gated call): {$token} has ".count($mine).' results';
        }

        if ((string) $mine[0]->result !== $outcome) {
            return "invariant 6 (outcome matches): {$token} recorded ".json_encode($mine[0]->result).', model '.json_encode($outcome);
        }

        if ($mine[0]->toolCallId !== $byToken[$token]['id'] || $mine[0]->toolName !== $byToken[$token]['tool']) {
            return "invariant 6 (outcome names its call): {$token} recorded under {$mine[0]->toolName}#{$mine[0]->toolCallId}";
        }
    }

    if ($path === 'stream') {
        foreach ($events as $event) {
            $token = (string) ($event->toolResult->args['token'] ?? '?');

            if ($event->success !== in_array($token, $ran, true)) {
                return "invariant 6 (stream event status): {$token} success=".json_encode($event->success);
            }
        }
    }

    return null;
}

/**
 * Runs a direct case on one path, then resumes again over the resulting
 * history on the text and stream paths: the model is checked on each, and
 * the repeat resumes may run nothing and add nothing.
 *
 * @param  array<string, mixed>  $case
 */
function g392pCheckDirect(array $case, string $path): ?string
{
    G392PropertyFake::$queue = [];
    $ran = [];
    $history = g392pHistory($case);
    $first = g392pModelResume($path, $history, $ran, $case['provider'], 'first resume');
    g392pRecordShapes($case, $first['predicted']);

    if ($first['violation'] !== null || $first['refused']) {
        return $first['violation'];
    }

    return g392pCheckRepeat($case, $first['history'], $ran, $case['provider']);
}

/**
 * Resume again over a resolved history: nothing may run a second time and
 * nothing may be added, even when every request is now approved.
 *
 * @param  array<string, mixed>  $case
 * @param  list<mixed>  $history
 * @param  list<string>  $ran
 */
function g392pCheckRepeat(array $case, array $history, array $ran, string $provider = 'gemini'): ?string
{
    $before = $ran;
    $extra = $case['repeat'] === 'approve-all'
        ? new ToolResultMessage([], array_map(fn (array $r): ToolApprovalResponse => new ToolApprovalResponse($r['approvalId'], true), $case['requests']))
        : new UserMessage('And again?');

    foreach (['text', 'stream'] as $path) {
        $again = g392pModelResume($path, [...$history, $extra], $ran, $provider, "repeat resume on {$path}, {$case['repeat']}");

        if ($ran !== $before) {
            return "invariant 3 (repeat resume on {$path}, {$case['repeat']}): ran again ".json_encode(array_slice($ran, count($before)));
        }

        if ($again['predicted']['added'] !== array_fill(0, count($again['predicted']['added']), [])) {
            return "invariant 5 (repeat resume on {$path}): the model still had calls to answer ".json_encode($again['predicted']['added']);
        }

        if ($again['violation'] !== null) {
            return $again['violation'];
        }

        $added = g392pAdded([...$history, $extra], $again['history'])['added'];

        // What an open shape can bring one more time is taken out once.
        foreach ($again['predicted']['again'] as $k => $texts) {
            foreach ($texts as $text) {
                $added[$k] = array_diff_key($added[$k], array_flip(array_slice(array_keys($added[$k], $text, true), 0, 1)));
            }
        }

        if (array_filter($added) !== []) {
            return "invariant 5 (repeat resume on {$path}): a call got a result it did not get before";
        }
    }

    return null;
}

/**
 * The shapes this case reached, for the coverage check.
 *
 * @param  array<string, mixed>  $case
 * @param  array{runs: list<string>, added: array<int, list<string>>, repeated: bool, answeredBefore: bool}  $predicted
 */
function g392pRecordShapes(array $case, array $predicted): void
{
    $added = implode("\n", array_merge(...array_values($predicted['added']) ?: [[]]));
    $replaced = str_contains($added, G392P_LATER_STEP);
    $values = $case['values']['arg'] ?? [];
    $mainArgs = array_map(fn (array $c): string => $values[$c['token']] ?? $c['token'], $case['calls']);
    $otherArgs = [];

    foreach ($case['earlier']['calls'] ?? [] as $call) {
        $otherArgs[] = $values[$call['token']] ?? $call['token'];
    }

    $n = 0;

    foreach ($case['inserts'] ?? [] as $insert) {
        if ($insert['kind'] === 'assistant_call') {
            $otherArgs[] = $values['l'.$n++] ?? '';
        }
    }

    $lossyUsed = array_intersect_key($case['values']['lossy'] ?? [], array_flip([...$case['prior'], ...($case['earlier']['prior'] ?? []), ...array_map(fn (array $i): string => $case['calls'][$i['call']]['token'], array_filter($case['inserts'] ?? [], fn (array $i): bool => $i['kind'] === 'tool_result'))]));

    foreach ([
        'repeated' => $predicted['repeated'] && str_contains($added, G392P_REPEATED),
        'ran' => $predicted['runs'] !== [],
        'denied' => str_contains($added, G392P_DENIED) || str_contains($added, 'not this one'),
        'undecided' => str_contains($added, G392P_NO_DECISION),
        'prior' => $predicted['answeredBefore'],
        'shared-id-partial' => g392pSharedIdPartial($case),
        'row-assistant' => in_array('assistant', array_column($case['rows'] ?? [], 'kind'), true),
        'row-user' => in_array('user', array_column($case['rows'] ?? [], 'kind'), true),
        'row-system' => in_array('system', array_column($case['rows'] ?? [], 'kind'), true),
        'row-tool' => in_array('tool', array_column($case['rows'] ?? [], 'kind'), true),
        'rows-repeated' => ($case['rows'] ?? []) !== [] && $predicted['repeated'],
        'earlier-replaced' => $replaced,
        'earlier-approved' => $predicted['yesBefore'],
        'earlier-result-later' => $predicted['resultLater'],
        'text-after-yes' => $predicted['replied'],
        'repeated-approval-id' => g392pOnlyApprovalIdsRepeat($case),
        'refusal-earlier-argless' => ($case['refusal']['earlierArgless'] ?? false) === true,
        'refusal-repeated-id' => isset($case['refusal']) && in_array($case['refusal']['id'], array_column($case['calls'], 'id'), true),
        'args-identical-same-step' => count($mainArgs) !== count(array_unique($mainArgs)),
        'args-identical-across-steps' => array_intersect($mainArgs, $otherArgs) !== [],
        'result-args-diverge' => $lossyUsed !== [],
        'results-rows-repeated-id' => g392pRowsRepeatedId($case),
        'approval-reused-decided-after' => g392pReusedApproval($case) !== null && ($case['reuse']['resend'] || $case['reuse']['decision'] === 'after'),
        'approval-reused-decided-before' => g392pReusedApproval($case) !== null && $case['reuse']['decision'] === 'before',
        ...array_fill_keys(g392pFormShapes($case), true),
        ...array_fill_keys(array_map(fn (array $i): string => "insert-{$i['kind']}-{$i['when']}", $case['inserts'] ?? []), true),
        ...array_fill_keys(g392pForgedAfterLaterStep($case), true),
    ] as $kind => $hit) {
        if ($hit) {
            G392PropertyFake::$seen[$kind] = true;
        }
    }
}

/**
 * Drop calls, requests and responses while the case still fails.
 *
 * @param  array<string, mixed>  $case
 * @param  callable(array<string, mixed>): ?string  $check
 * @return array<string, mixed>
 */
function g392pShrink(array $case, callable $check): array
{
    // Keep the kind of failure while shrinking, so the minimal case shows the
    // same broken invariant rather than whichever one a smaller case trips.
    $kind = fn (?string $violation): ?string => $violation === null ? null
        : (preg_match('/invariant \d+|ran set differs|provider step|ungated/', $violation, $m) === 1 ? $m[0] : $violation);
    $wanted = $kind($check($case));
    // Less is asked in an open shape, so a smaller case may not come into one
    // that the drawn case is not in.
    $shapes = fn (array $one): array => array_unique(g392pOpenShapes(g392pHistory($one)));
    $drawn = $shapes($case);
    $isFit = fn (array $one): bool => $kind($check($one)) === $wanted && array_diff($shapes($one), $drawn) === [];
    $progress = true;

    while ($progress) {
        $progress = false;

        if (($case['earlier'] ?? null) !== null) {
            $candidate = [...$case, 'earlier' => null];

            if ($isFit($candidate)) {
                $case = $candidate;
                $progress = true;

                continue;
            }
        }

        foreach (['calls', 'requests', 'responses', 'rows', 'inserts'] as $key) {
            foreach (array_keys($case[$key]) as $i) {
                $candidate = $case;
                array_splice($candidate[$key], $i, 1);

                if ($key === 'calls') {
                    $candidate['prior'] = array_values(array_intersect($candidate['prior'], array_column($candidate['calls'], 'token')));
                    $candidate['inserts'] = array_values(array_map(
                        fn (array $insert): array => [...$insert, 'call' => $insert['call'] > $i ? $insert['call'] - 1 : $insert['call']],
                        array_filter($candidate['inserts'] ?? [], fn (array $insert): bool => $insert['call'] !== $i),
                    ));
                }

                if ($candidate['calls'] !== [] && $isFit($candidate)) {
                    $case = $candidate;
                    $progress = true;

                    break 2;
                }
            }
        }
    }

    return $case;
}

/**
 * Every shape the direct properties must reach: the decision kinds, each
 * row kind, and every insert kind with both whens.
 *
 * @return list<string>
 */
function g392pDirectShapes(): array
{
    $shapes = ['approval-reused-decided-after', 'approval-reused-decided-before', 'args-identical-across-steps', 'args-identical-same-step', 'args-none-text', 'args-spaced', 'args-string', 'args-string-reused-id', 'denied', 'earlier-approved', 'earlier-replaced', 'earlier-result-later', 'forged-later-other-id', 'forged-later-same-id', 'prior', 'ran', 'refusal-earlier-argless', 'refusal-repeated-id', 'repeated', 'repeated-approval-id', 'result-args-diverge', 'results-rows-repeated-id', 'row-assistant', 'row-system', 'row-tool', 'row-user', 'rows-repeated', 'shared-id-partial', 'text-after-yes', 'undecided'];

    foreach (['assistant_text', 'assistant_call', 'user', 'system', 'tool_empty', 'tool_result'] as $kind) {
        foreach (['before_decision', 'after_decision'] as $when) {
            $shapes[] = "insert-{$kind}-{$when}";
        }
    }

    sort($shapes);

    return $shapes;
}

/**
 * Cases that every run judges beside the drawn ones, by the same check: the
 * few fixed seeds can miss a rare shape. Each counts for its own shape only,
 * so it hides no other one that the drawn cases miss.
 *
 * @return array<string, array{shape: string, case: array<string, mixed>}>
 */
function g392pFixedCases(): array
{
    return [
        // The assistant wrote a text after the yes, and no result is stored: the
        // call is not run and gets the answer that it may have run.
        'a reply after a yes' => ['shape' => 'text-after-yes', 'case' => [
            'calls' => [['id' => 'a', 'tool' => 'gate_x', 'token' => 't0']],
            'prior' => [],
            'requests' => [['approvalId' => 'apr_0', 'toolCallId' => 'a']],
            'responses' => [['approvalId' => 'apr_0', 'approved' => true, 'reason' => null]],
            'inserts' => [['kind' => 'assistant_text', 'when' => 'after_decision', 'call' => 0, 'tool' => 'gate_x']],
            'split' => false,
            'repeat' => 'approve-all',
            'provider' => 'gemini',
        ]],
        // Two questions carry one approval id, so the one yes cannot say which
        // of the two calls it is for: neither is run.
        'one approval id for two calls' => ['shape' => 'repeated-approval-id', 'case' => [
            'calls' => [['id' => 'a', 'tool' => 'gate_x', 'token' => 't0'], ['id' => 'b', 'tool' => 'gate_y', 'token' => 't1']],
            'prior' => [],
            'requests' => [['approvalId' => 'apr_0', 'toolCallId' => 'a'], ['approvalId' => 'apr_0', 'toolCallId' => 'b']],
            'responses' => [['approvalId' => 'apr_0', 'approved' => true, 'reason' => null]],
            'inserts' => [],
            'split' => false,
            'repeat' => 'again',
            'provider' => 'gemini',
        ]],
    ];
}

/**
 * @param  callable(G392PropertyRng): array<string, mixed>  $generate
 * @param  callable(array<string, mixed>): ?string  $check
 * @param  list<string>  $mustSee  case kinds the fixed seed set at 40+ examples, or any run of 200+, must reach
 * @param  array<string, array{shape: string, case: array<string, mixed>}>  $fixed  cases judged in every run, whatever the seeds
 */
function g392pForAll(string $name, int $salt, callable $generate, callable $check, bool $shrinkable = true, ?array $mustSee = null, array $fixed = []): void
{
    $mustSee ??= g392pDirectShapes();
    $checked = 0;
    G392PropertyFake::$seen = [];
    $seeds = g392pSeeds($salt);

    foreach ($seeds as $seed) {
        $case = $generate(new G392PropertyRng($seed), $seed);
        $violation = $check($case);
        $checked++;

        if ($violation !== null) {
            $minimal = $shrinkable ? g392pShrink($case, $check) : $case;

            throw new RuntimeException(sprintf(
                "Property '%s' failed.\nseed: %d (replay: PRISM_PROPERTY_SEED=%d)\nviolation: %s\nminimal case: %s\nminimal violation: %s\nfull case: %s",
                $name, $seed, $seed, $violation, json_encode($minimal), (string) $check($minimal), json_encode($case),
            ));
        }
    }

    expect($checked)->toBe(count($seeds));

    foreach ($fixed as $which => ['shape' => $shape, 'case' => $case]) {
        $drawn = G392PropertyFake::$seen;
        G392PropertyFake::$seen = [];
        $violation = $check($case);
        fwrite(STDERR, sprintf("%s: fixed case '%s' judged once\n", $name, $which));

        if ($violation !== null) {
            throw new RuntimeException(sprintf(
                "Property '%s' failed.\nseed: none, fixed case '%s'\nviolation: %s\nminimal case: %s\nminimal violation: %s\nfull case: %s",
                $name, $which, $violation, json_encode($case), $violation, json_encode($case),
            ));
        }

        expect(G392PropertyFake::$seen)->toHaveKey($shape);
        G392PropertyFake::$seen = [...$drawn, $shape => true];
    }

    // Every shape must be reached on the fixed seed set at its default size
    // (40, what CI runs) or larger, and by any run of 200 or more examples. A
    // smaller or re-seeded local replay is not held to it, so it cannot fail
    // on coverage alone.
    $fixedSeeds = getenv('PRISM_PROPERTY_SEED') === false && getenv('PRISM_PROPERTY_BASE_SEED') === false;

    if (count($seeds) >= 200 || ($fixedSeeds && count($seeds) >= 40)) {
        $seen = array_keys(G392PropertyFake::$seen);
        sort($seen);

        expect($seen)->toBe($mustSee);
    }
}

/**
 * A step whose decided calls go out once, and then again after a later step,
 * without the results of the first send being stored. Nothing here predicts
 * a text: what ran in the first send is what the tools recorded.
 *
 * @return array{calls: list<array{id: string, token: string}>, stored: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>, open: bool}
 */
function g392pTwoSends(G392PropertyRng $rng): array
{
    $case = ['calls' => [], 'stored' => [], 'requests' => [], 'responses' => [], 'open' => $rng->chance(0.5)];

    for ($i = 0, $n = $rng->int(1, 4); $i < $n; $i++) {
        $id = "id_{$i}";
        $case['calls'][] = ['id' => $id, 'token' => "t{$i}"];

        if ($rng->chance(0.2)) {
            $case['stored'][] = "t{$i}";
        }

        if ($rng->chance(0.9)) {
            $case['requests'][] = ['approvalId' => "apr_{$i}", 'toolCallId' => $id];
        }

        if ($rng->chance(0.75)) {
            $case['responses'][] = ['approvalId' => "apr_{$i}", 'approved' => $rng->chance(0.7), 'reason' => $rng->chance(0.4) ? 'as discussed' : null];
        }
    }

    return $case;
}

/**
 * Checks what the tools recorded and what went over the wire, and nothing
 * else: no call of the earlier step runs in the second send, every call on
 * the wire has one result, and no call that ran is reported as not run.
 *
 * @param  array{calls: list<array{id: string, token: string}>, stored: list<string>, requests: list<array{approvalId: string, toolCallId: string}>, responses: list<array{approvalId: string, approved: bool, reason: ?string}>, open: bool}  $case
 */
function g392pCheckTwoSends(array $case, string $path): ?string
{
    $call = fn (string $id, string $token): ToolCall => new ToolCall($id, 'gate_x', ['token' => $token], "call_{$token}");
    $result = fn (string $id, string $token): ToolResult => new ToolResult($id, 'gate_x', ['token' => $token], "stored:{$token}", "call_{$token}");
    $history = [
        new UserMessage('Do the things'),
        new AssistantMessage('', array_map(fn (array $c): ToolCall => $call($c['id'], $c['token']), $case['calls']), [], array_map(fn (array $r): ToolApprovalRequest => new ToolApprovalRequest($r['approvalId'], $r['toolCallId'], ToolApprovalRequest::ARGUMENTS_AS_SENT), $case['requests'])),
        new ToolResultMessage(
            array_map(fn (array $c): ToolResult => $result($c['id'], $c['token']), array_values(array_filter($case['calls'], fn (array $c): bool => in_array($c['token'], $case['stored'], true)))),
            array_map(fn (array $r): ToolApprovalResponse => new ToolApprovalResponse($r['approvalId'], $r['approved'], $r['reason']), $case['responses']),
        ),
    ];

    $first = [];
    g392pResume($path, $history, $first, 'openai');

    $second = [];
    g392pResume($path, [
        ...$history,
        new AssistantMessage('', [$call('id_later', 'later')], [], $case['open'] ? [new ToolApprovalRequest('apr_later', 'id_later', ToolApprovalRequest::ARGUMENTS_AS_SENT)] : []),
        new ToolResultMessage($case['open'] ? [] : [$result('id_later', 'later')], $case['open'] ? [new ToolApprovalResponse('apr_later', true)] : []),
        new UserMessage('And now?'),
    ], $second, 'openai');

    if ($second !== ($case['open'] ? ['later'] : [])) {
        return 'the second send ran '.json_encode($second).' after the first ran '.json_encode($first);
    }

    $tokens = [];
    $outputs = [];

    foreach (Http::recorded()->last()[0]->data()['input'] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $tokens[$item['call_id']][] = json_decode((string) $item['arguments'], true)['token'];
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $outputs[$item['call_id']][] = $item['output'];
        }
    }

    if (count($tokens) !== count($case['calls']) + 1 || array_diff_key($tokens, $outputs) !== [] || array_diff_key($outputs, $tokens) !== []) {
        return 'calls and results on the wire differ: '.json_encode([$tokens, $outputs]);
    }

    foreach ($tokens as $id => $names) {
        if (count($names) !== 1 || count($outputs[$id]) !== 1) {
            return "one call, one result: {$id} has ".json_encode([$names, $outputs[$id]]);
        }

        $notRun = str_contains((string) $outputs[$id][0], 'not run');

        if ($notRun && in_array($names[0], $first, true)) {
            return "{$names[0]} ran, and its result says ".json_encode($outputs[$id][0]);
        }

        G392PropertyFake::$seen[$notRun ? 'not-run' : (in_array($names[0], $first, true) ? 'ran' : 'other')] = true;
    }

    return null;
}

/**
 * Two steps whose calls share their own ids and differ in the second one. Each
 * call of the first has an output, or one of Prism's texts, or such a text and
 * its output behind the second step. Each call of the second ran, or waits with
 * a yes or a no.
 *
 * @return array{provider: string, earlier: list<array{id: string, token: string, has: string, text: string}>, later: list<array{id: string, token: string, is: string}>, isLateFirst: bool}
 */
function g392pTextGivesWay(G392PropertyRng $rng): array
{
    $case = ['provider' => $rng->pick(['gemini', 'openai']), 'earlier' => [], 'later' => [], 'isLateFirst' => $rng->chance(0.5)];

    for ($i = 0, $n = $rng->int(1, 3); $i < $n; $i++) {
        $has = $rng->pick(['late', 'late', 'output', 'text']);
        $text = $rng->pick([G392P_LATER_STEP, G392P_NO_DECISION, G392P_REPEATED, G392P_NO_RESULT, G392P_MORE_QUESTIONS, G392P_NAMES_NO_CALL]);
        $case['earlier'][] = ['id' => "id_{$i}", 'token' => "a{$i}", 'has' => $has, 'text' => $text];

        if ($i === 0 || $has === 'late' || $rng->chance(0.5)) {
            $case['later'][] = ['id' => "id_{$i}", 'token' => $rng->chance(0.4) ? "a{$i}" : "b{$i}", 'is' => $rng->pick(['ran', 'yes', 'yes', 'no'])];
        }
    }

    return $case;
}

/**
 * Checks only what the tools recorded and what the request holds under which
 * call: each output of a call stands under that call, once, and under no other.
 * No rule of the pairing is repeated here.
 *
 * @param  array{provider: string, earlier: list<array{id: string, token: string, has: string, text: string}>, later: list<array{id: string, token: string, is: string}>, isLateFirst: bool}  $case
 */
function g392pCheckTextGivesWay(array $case, string $path): ?string
{
    $call = fn (array $c, string $step): ToolCall => new ToolCall($c['id'], 'gate_x', ['token' => $c['token']], "{$step}_{$c['id']}");
    $result = fn (array $c, string $step, string $text): ToolResult => new ToolResult($c['id'], 'gate_x', ['token' => $c['token']], $text, "{$step}_{$c['id']}");
    $late = array_map(fn (array $c): ToolResult => $result($c, 'earlier', "late:{$c['token']}"), array_values(array_filter($case['earlier'], fn (array $c): bool => $c['has'] === 'late')));
    $own = array_map(fn (array $c): ToolResult => $result($c, 'later', "paid:{$c['id']}"), array_values(array_filter($case['later'], fn (array $c): bool => $c['is'] === 'ran')));
    $messages = [
        new UserMessage('Do the things'),
        new AssistantMessage('', array_map(fn (array $c): ToolCall => $call($c, 'earlier'), $case['earlier'])),
        new ToolResultMessage(array_map(fn (array $c): ToolResult => $result($c, 'earlier', $c['has'] === 'output' ? "output:{$c['token']}" : $c['text']), $case['earlier'])),
        new UserMessage('Go on'),
        new AssistantMessage('', array_map(fn (array $c): ToolCall => $call($c, 'later'), $case['later']), [], array_map(fn (array $c): ToolApprovalRequest => new ToolApprovalRequest("apr_{$c['id']}", $c['id'], ToolApprovalRequest::ARGUMENTS_AS_SENT), $case['later'])),
        new ToolResultMessage($case['isLateFirst'] ? [...$late, ...$own] : [...$own, ...$late], array_map(fn (array $c): ToolApprovalResponse => new ToolApprovalResponse("apr_{$c['id']}", $c['is'] !== 'no'), $case['later'])),
    ];
    $want = [
        ...array_map(fn (array $c): array => [$c['token'], match ($c['has']) {
            'late' => "late:{$c['token']}",
            'output' => "output:{$c['token']}",
            default => $c['text'],
        }], $case['earlier']),
        ...array_map(fn (array $c): array => [$c['token'], match ($c['is']) {
            'ran' => "paid:{$c['id']}",
            'yes' => "ran:{$c['token']}",
            default => G392P_DENIED,
        }], $case['later']),
    ];
    $runs = array_column(array_filter($case['later'], fn (array $c): bool => $c['is'] === 'yes'), 'token');

    // What a streaming caller stores is not built here, so a stream is sent once.
    foreach ($path === 'stream' ? [$runs] : [$runs, []] as $send => $wanted) {
        $ran = [];
        $messages = [...g392pResume($path, $messages, $ran, $case['provider'])['history'], new UserMessage('And now?')];
        $read = g392pOutputsOnWire(Http::recorded()->last()[0]->data());

        if ($ran !== $wanted || $read !== $want) {
            return "send {$send} ran ".json_encode($ran).' and holds '.json_encode($read).', wanted '.json_encode([$wanted, $want]);
        }
    }

    $later = array_column($case['later'], 'is', 'id');

    foreach ($case['earlier'] as $c) {
        G392PropertyFake::$seen[$c['has'] === 'late' ? ($later[$c['id']] === 'ran' ? 'late-ran' : 'late-waits') : $c['has']] = true;
    }

    if (in_array('no', $later, true)) {
        G392PropertyFake::$seen['denied'] = true;
    }

    return null;
}

/**
 * Each call of a request in its order, with the outputs the provider reads for
 * it: by the call_id for OpenAI, by the place in its step for Gemini.
 *
 * @param  array<string, mixed>  $body
 * @return list<list<mixed>>
 */
function g392pOutputsOnWire(array $body): array
{
    $read = [];
    $open = [];

    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $read[$item['call_id']] = [json_decode((string) $item['arguments'], true)['token'], ...$read[$item['call_id']] ?? []];
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $read[$item['call_id']][] = $item['output'];
        }
    }

    foreach ($body['contents'] ?? [] as $content) {
        foreach ($content['parts'] as $part) {
            if (isset($part['functionCall'])) {
                $open[] = array_push($read, [((array) $part['functionCall']['args'])['token']]) - 1;
            } elseif (isset($part['functionResponse'])) {
                $read[array_shift($open) ?? 'no call'][] = json_decode((string) $part['functionResponse']['response']['content'], true);
            }
        }
    }

    return array_values($read);
}

beforeEach(function (): void {
    config()->set('prism.providers.gemini.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    G392PropertyFake::register();
});

dataset('g392p resume paths', [
    'text' => ['text', 1],
    'structured' => ['structured', 2],
    'stream' => ['stream', 3],
]);

it('pairs every approval with its own call on resume, and nothing runs twice', function (string $path, int $salt): void {
    G392PropertyFake::$open = ['D' => [], 'E' => [], 'F' => [], 'G' => [], 'H' => []];
    $size = count(g392pSeeds($salt));
    $generate = function (G392PropertyRng $rng, int $seed): array {
        $case = g392pGenerate($rng, $seed);
        G392PropertyFake::$seed = $seed;

        // Only Gemini cases are counted for D, E and F, as in the count their limits
        // rest on; the expectation is left out in OpenAI cases too. G and H are
        // counted for every provider, where a case is judged. A parallel run does not
        // show the printed line; the limits still turn the test red there, and
        // the nightly run shows it.
        foreach ($case['provider'] === 'gemini' ? array_unique(g392pOpenShapes(g392pHistory($case))) : [] as $shape) {
            G392PropertyFake::$open[$shape][] = $seed;
        }

        return $case;
    };

    try {
        g392pForAll("direct history, {$path}", $salt, $generate, fn (array $case): ?string => g392pCheckDirect($case, $path), fixed: g392pFixedCases());
    } finally {
        foreach (G392PropertyFake::$open as $shape => $seeds) {
            fwrite(STDERR, sprintf("direct history, %s: open shape %s met %d times in a run of %d, %s, limit %d, seeds: %s\n", $path, $shape, count($seeds), $size, in_array($shape, ['G', 'H'], true) ? 'all providers' : 'Gemini cases only', g392pOpenLimit($shape, $size), $seeds === [] ? 'none' : implode(', ', $seeds)));
        }
    }

    foreach (G392PropertyFake::$open as $shape => $seeds) {
        expect(count($seeds))->toBeLessThanOrEqual(g392pOpenLimit($shape, $size), "Open shape {$shape} came up more often than counted.");
    }
})->with('g392p resume paths');

it('pairs approvals for a Gemini step, each call with an id of its own, from the provider step to a repeat resume', function (): void {
    $generate = function (G392PropertyRng $rng): array {
        $parts = [];

        for ($i = 0, $n = $rng->int(1, 6); $i < $n; $i++) {
            $parts[] = ['tool' => $rng->chance(0.65) ? $rng->pick(G392P_GATED) : $rng->pick(G392P_UNGATED), 'token' => "t{$i}"];
        }

        return ['parts' => $parts, 'path' => $rng->pick(['text', 'structured', 'stream']), 'seed' => $rng->next(), 'repeat' => $rng->pick(['again', 'approve-all'])];
    };

    $check = function (array $case): ?string {
        G392PropertyFake::$queue = [[
            'candidates' => [['content' => ['parts' => array_map(fn (array $p): array => ['functionCall' => ['name' => $p['tool'], 'args' => ['token' => $p['token']]]], $case['parts']), 'role' => 'model'], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
            'modelVersion' => 'test-model',
        ]];
        $ran = [];

        $step = Prism::text()->using('gemini', 'test-model')->withTools(g392pTools($ran))->withMaxSteps(3)
            ->withPrompt('Do the things')->asText();

        // Each call is reported with an id of its own, whatever the provider
        // gave; the model pairs by those ids.
        $reported = array_map(fn (ToolCall $c): string => $c->id, $step->steps->first()->toolCalls);

        if (count($reported) !== count($case['parts']) || count(array_unique($reported)) !== count($reported)) {
            return 'provider step reported call ids '.json_encode($reported).' for '.count($case['parts']).' calls';
        }

        $calls = array_map(fn (array $p, string $id): array => ['id' => $id, 'tool' => $p['tool'], 'token' => $p['token']], $case['parts'], $reported);
        $gatedCalls = array_values(array_filter($calls, fn (array $c): bool => g392pIsGated($c['tool'])));
        $ungated = array_values(array_column(array_filter($calls, fn (array $c): bool => ! g392pIsGated($c['tool'])), 'token'));

        // The provider step runs ungated calls and asks about every gated one.
        $stepRan = $ran;
        sort($stepRan);

        if ($stepRan !== $ungated) {
            return 'provider step ran '.json_encode($stepRan).', model '.json_encode($ungated);
        }

        if ($gatedCalls === []) {
            return null;
        }

        $last = $step->steps->last();
        $requestIds = array_map(fn (ToolApprovalRequest $r): string => $r->toolCallId, $last->toolApprovalRequests);

        if ($requestIds !== array_column($gatedCalls, 'id')) {
            return 'provider step asked about '.json_encode($requestIds).', model '.json_encode(array_column($gatedCalls, 'id'));
        }

        $rng = new G392PropertyRng($case['seed']);
        $requests = array_map(fn (ToolApprovalRequest $r): array => ['approvalId' => $r->approvalId, 'toolCallId' => $r->toolCallId], $last->toolApprovalRequests);
        $model = ['calls' => $calls, 'prior' => $ungated, 'requests' => $requests, 'responses' => g392pDecide($rng, $requests), 'repeat' => $case['repeat']];
        $expected = g392pOracle($model);
        $responses = array_map(fn (array $r): ToolApprovalResponse => new ToolApprovalResponse($r['approvalId'], $r['approved'], $r['reason']), $model['responses']);

        $resumed = g392pResume($case['path'], [...$step->messages->all(), new ToolResultMessage([], $responses)], $ran);
        $resumeRan = array_slice($ran, count($stepRan));
        $violation = g392pViolation($model, $expected, $resumeRan, $resumed['results'], $resumed['events'], $case['path']);

        if ($violation !== null) {
            return "{$case['path']} resume: {$violation}; decisions ".json_encode($model['responses']);
        }

        return g392pCheckRepeat($model, $resumed['history'], $ran);
    };

    g392pForAll('gemini provider step', 4, $generate, $check, shrinkable: false, mustSee: ['denied', 'ran', 'undecided']);
});

it('gives every call one result on the wire that fits what the tools recorded', function (string $path, int $salt): void {
    g392pForAll("two sends, {$path}", $salt + 4, g392pTwoSends(...), fn (array $case): ?string => g392pCheckTwoSends($case, $path), shrinkable: false, mustSee: ['not-run', 'other', 'ran']);
})->with('g392p resume paths');

it('gives an output stored late to the call it is of, in place of a text, and never to a later call with the same id', function (string $path, int $salt): void {
    g392pForAll("a text gives way, {$path}", $salt + 7, g392pTextGivesWay(...), fn (array $case): ?string => g392pCheckTextGivesWay($case, $path), shrinkable: false, mustSee: ['denied', 'late-ran', 'late-waits', 'output', 'text']);
})->with('g392p resume paths');

it('runs an approved call once when a resume is retried after a failed send', function (): void {
    $ran = [];
    $history = g392pHistory([
        'calls' => [['id' => 'a', 'tool' => 'gate_x', 'token' => 't0']],
        'prior' => [],
        'requests' => [['approvalId' => 'apr_0', 'toolCallId' => 'a']],
        'responses' => [['approvalId' => 'apr_0', 'approved' => true, 'reason' => null]],
        'split' => false,
    ]);

    Http::fake(['*' => Http::response(['error' => ['code' => 500, 'message' => 'unavailable']], 500)]);

    try {
        Prism::text()->using('gemini', 'test-model')->withTools(g392pTools($ran))->withMaxSteps(3)->withMessages($history)->asText();
    } catch (Throwable) {
        // The send failed; the caller still holds the same history.
    }

    try {
        Prism::text()->using('gemini', 'test-model')->withTools(g392pTools($ran))->withMaxSteps(3)->withMessages($history)->asText();
    } catch (Throwable) {
    }

    expect($ran)->toBe(['t0']);
})->skip('G-398: approved tools run before the provider send; a retry after a failed send runs them again');
