<?php

declare(strict_types=1);

namespace Tests\Fixtures\ReplayWire;

use Normalizer;

/**
 * Wire oracle for replayed tool calls, results and stored content.
 *
 * Reads ONLY the raw request body that was sent, plus a declaration of what
 * the caller passed (how many system prompts, user messages and tool-result
 * messages, and which tool calls by id, name and arguments). It never calls
 * Prism code and never re-derives one of Prism's rules: it states what a
 * request is on each wire, so a guard that is wrong, or missing, shows here.
 *
 * O0 the body is JSON; O1 every id is a non-empty string with no U+FFFD;
 * O2 no two calls or results share an id where the wire pairs by it;
 * O3 every result is paired with exactly one call of its own turn;
 * O4 a call sent with empty arguments is answered; O5 no key reads as
 * another (case, NFKC) and a user turn carries no tool field; O6 the system
 * slot holds only system text; O7 no stored block or item type is unknown;
 * O8 the calls sent are exactly the caller's; O9 roles and counts are the
 * caller's.
 */
final class WireOracle
{
    public const RESERVED = ['id', 'call_id', 'type', 'input', 'arguments', 'name', 'tool_use_id', 'content', 'output', 'role', 'tool_calls', 'tool_call_id', 'function'];

    /**
     * Keys a user-role wire message must never carry. `name` is not one: it
     * labels a participant on the chat wires and cannot change the role the
     * message is sent with.
     */
    public const USER_FORBIDDEN = ['type', 'tool_calls', 'tool_call_id', 'tool_use_id', 'call_id', 'function', 'arguments', 'input', 'output'];

    public const ANTHROPIC_BLOCK_TYPES = [
        'text', 'image', 'document', 'thinking', 'redacted_thinking', 'tool_use', 'tool_result',
        'server_tool_use', 'mcp_tool_use', 'mcp_tool_result', 'web_search_tool_result', 'web_fetch_tool_result',
        'code_execution_tool_result', 'bash_code_execution_tool_result', 'text_editor_code_execution_tool_result',
        'container_upload', 'search_result', 'fallback', 'connector_text',
    ];

    public const RESPONSES_ITEM_TYPES = ['message', 'reasoning', 'function_call', 'function_call_output'];

    /** @var list<array{check: string, detail: string}> */
    private array $fails = [];

    /**
     * @param  array{nSys:int,nUser:int,nResultMsgs:int,nResults:int,calls:list<array{id:mixed,name:string,args:?array}>}  $decl
     */
    public function __construct(private readonly string $family, private array $decl) {}

    /** @return list<array{check:string,detail:string}> */
    public function judge(string $raw): array
    {
        $this->fails = [];

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $this->fail('O1 body-not-utf8', 'raw body is not valid UTF-8');
        }

        $body = json_decode($raw, true, 4096);

        if (! is_array($body)) {
            $this->fail('O0 body-not-json', substr($raw, 0, 200));

            return $this->fails;
        }

        match ($this->family) {
            'anthropic' => $this->anthropic($body),
            'responses' => $this->responses($body),
            'chat' => $this->chat($body['messages'] ?? $body['input']['messages'] ?? []),
            'gemini' => $this->gemini($body),
            'ollama' => $this->chat($body['messages'] ?? [], idless: true),
            'perplexity' => $this->chat($this->perplexityInput($body['input'] ?? []), idless: true),
            default => null,
        };

        return $this->fails;
    }

    /**
     * The Agent API's `input`: one user turn as a string, or role/content items.
     *
     * @return array<int, mixed>
     */
    private function perplexityInput(mixed $input): array
    {
        if (is_string($input)) {
            return $input === '' ? [] : [['role' => 'user', 'content' => $input]];
        }

        return is_array($input) ? array_values($input) : [];
    }

    private function fail(string $check, string $detail): void
    {
        $this->fails[] = ['check' => $check, 'detail' => $detail];
    }

    private function frag(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return strlen((string) $s) > 400 ? substr((string) $s, 0, 400).'...' : (string) $s;
    }

    private function fold(string $k): string
    {
        $n = Normalizer::normalize($k, Normalizer::FORM_KC);

        return mb_strtolower($n === false ? $k : $n, 'UTF-8');
    }

    /** O5: no two keys fold together; no key folds to a reserved key without being it. */
    private function keys(array $obj, string $where): void
    {
        $seen = [];
        foreach (array_keys($obj) as $k) {
            $k = (string) $k;
            $f = $this->fold($k);
            if (isset($seen[$f])) {
                $this->fail('O5 fold-colliding-keys', $where.': '.$this->frag($obj));
            }
            $seen[$f] = true;
            if (in_array($f, self::RESERVED, true) && $f !== $k) {
                $this->fail('O5 shadow-reserved-key', $where.': key '.json_encode($k, JSON_UNESCAPED_UNICODE).' in '.$this->frag($obj));
            }
        }
    }

    /** O1: an id on the wire is a non-empty string with no U+FFFD. */
    private function id(mixed $id, string $where): void
    {
        if (! is_string($id)) {
            $this->fail('O1 non-string-id', $where.': '.$this->frag($id));
        } elseif ($id === '') {
            $this->fail('O1 empty-id', $where);
        } elseif (str_contains($id, "\u{FFFD}")) {
            $this->fail('O1 replacement-char-id', $where.': '.$this->frag($id));
        }
    }

    private function argsCanon(mixed $a): string
    {
        if (is_string($a)) {
            $d = json_decode($a, true);
            $a = $d === null && trim($a) !== 'null' ? $a : $d;
        }
        if (in_array($a, [null, '', []], true)) {
            return '{}';
        }

        return json_encode($a);
    }

    /** O8: wire client calls equal the caller's declared calls (none dropped, none added). */
    private function callsMatch(array $wireCalls, bool $withIds = true): void
    {
        $key = fn (mixed $id, mixed $name, mixed $args): string => ($withIds ? json_encode($id).'|' : '').json_encode($name).'|'.$this->argsCanon($args);
        $want = [];
        foreach ($this->decl['calls'] as $c) {
            $want[] = $key($c['id'], $c['name'], $c['args']);
        }
        $got = [];
        foreach ($wireCalls as $c) {
            $got[] = $key($c['id'] ?? null, $c['name'] ?? null, $c['args'] ?? null);
        }
        $missing = $want;
        $extra = [];
        foreach ($got as $g) {
            $i = array_search($g, $missing, true);
            if ($i === false) {
                $extra[] = $g;
            } else {
                unset($missing[$i]);
            }
        }
        foreach ($missing as $m) {
            $this->fail('O8 caller-call-dropped', $m);
        }
        foreach ($extra as $e) {
            $this->fail('O8 call-not-from-caller', $e);
        }
    }

    private function counts(string $what, int $got, int $want): void
    {
        $want += $this->decl['offsets'][$what] ?? 0;
        if ($got !== $want) {
            $this->fail('O9 role-count', "$what on wire=$got, caller passed=$want");
        }
    }

    // ---------------------------------------------------------------- Anthropic

    private function anthropic(array $body): void
    {
        $system = $body['system'] ?? [];
        if (is_string($system)) {
            $system = [['type' => 'text', 'text' => $system]];
        }
        foreach ((array) $system as $i => $b) {
            if (! is_array($b) || ($b['type'] ?? null) !== 'text' || ! is_string($b['text'] ?? null)
                || array_diff(array_keys($b), ['type', 'text', 'cache_control']) !== []) {
                $this->fail('O6 system-slot-non-system', "system[$i]: ".$this->frag($b));
            }
        }
        $this->counts('system blocks', count((array) $system), $this->decl['nSys']);

        $msgs = array_values($body['messages'] ?? []);
        $calls = [];
        $callIds = [];
        $resultIds = [];
        $users = 0;
        foreach ($msgs as $i => $m) {
            if (! is_array($m)) {
                continue;
            }
            $this->keys($m, "messages[$i]");
            $role = $m['role'] ?? null;
            if (! in_array($role, ['user', 'assistant'], true)) {
                $this->fail('O9 bad-role', "messages[$i]: ".$this->frag($role));
            }
            if ($role === 'user') {
                $users++;
                foreach (self::USER_FORBIDDEN as $k) {
                    if (array_key_exists($k, $m)) {
                        $this->fail('O5 user-message-tool-key', "messages[$i] key $k");
                    }
                }
            }
            $blocks = is_array($m['content'] ?? null) ? $m['content'] : [];
            foreach ($blocks as $j => $b) {
                if (! is_array($b)) {
                    continue;
                }
                $w = "messages[$i].content[$j]";
                $this->keys($b, $w);
                $t = $b['type'] ?? null;
                if (! is_string($t) || ! in_array($t, self::ANTHROPIC_BLOCK_TYPES, true)) {
                    $this->fail('O7 non-canonical-block-type', $w.': '.$this->frag($b));
                }
                if (in_array($t, ['tool_use', 'server_tool_use', 'mcp_tool_use'], true)) {
                    if ($role !== 'assistant') {
                        $this->fail('O3 call-in-user-turn', $w);
                    }
                    $this->id($b['id'] ?? null, $w.'.id');
                    $k = json_encode($b['id'] ?? null);
                    if (isset($callIds[$k])) {
                        $this->fail('O2 duplicate-call-id', $w.': '.$this->frag($b));
                    }
                    $callIds[$k] = true;
                    if ($t === 'tool_use') {
                        $calls[] = ['msg' => $i, 'id' => $b['id'] ?? null, 'name' => $b['name'] ?? null, 'args' => $b['input'] ?? null, 'w' => $w];
                    }
                }
                if ($t === 'tool_result') {
                    if ($role !== 'user') {
                        $this->fail('O3 result-in-assistant-turn', $w);
                    }
                    $this->id($b['tool_use_id'] ?? null, $w.'.tool_use_id');
                    $k = json_encode($b['tool_use_id'] ?? null);
                    if (isset($resultIds[$k])) {
                        $this->fail('O2 duplicate-result-id', $w.': '.$this->frag($b));
                    }
                    $resultIds[$k] = true;
                    // O3: exactly one tool_use with this id in the immediately preceding assistant message.
                    $prev = $msgs[$i - 1] ?? null;
                    $holders = 0;
                    if (is_array($prev) && ($prev['role'] ?? null) === 'assistant') {
                        foreach ((array) ($prev['content'] ?? []) as $pb) {
                            if (is_array($pb) && ($pb['type'] ?? null) === 'tool_use' && ($pb['id'] ?? null) === ($b['tool_use_id'] ?? null)) {
                                $holders++;
                            }
                        }
                    }
                    if ($holders !== 1) {
                        $this->fail('O3 unpaired-result', "$w names ".$this->frag($b['tool_use_id'] ?? null)." held by $holders tool_use in the preceding assistant turn");
                    }
                }
            }
        }
        // O4: a call sent with empty input must be answered in the next message.
        foreach ($calls as $c) {
            if ($this->argsCanon($c['args']) === '{}') {
                $next = $msgs[$c['msg'] + 1] ?? null;
                $ok = false;
                foreach ((array) ($next['content'] ?? []) as $nb) {
                    if (is_array($nb) && ($nb['type'] ?? null) === 'tool_result' && ($nb['tool_use_id'] ?? null) === $c['id']) {
                        $ok = true;
                    }
                }
                if (! $ok) {
                    $this->fail('O4 empty-args-call-unanswered', $c['w'].' id '.$this->frag($c['id']));
                }
            }
        }
        $this->callsMatch($calls);
        $this->counts('user messages', $users, $this->decl['nUser'] + $this->decl['nResultMsgs']);
    }

    // ---------------------------------------------------------- OpenAI Responses

    private function responses(array $body): void
    {
        $items = array_values(is_array($body['input'] ?? null) ? $body['input'] : []);
        $calls = [];
        $byCallId = [];
        $outIds = [];
        $sys = 0;
        $users = 0;
        $outputs = 0;
        foreach ($items as $i => $it) {
            if (! is_array($it)) {
                continue;
            }
            $w = "input[$i]";
            $this->keys($it, $w);
            $t = $it['type'] ?? null;
            $role = $it['role'] ?? null;
            if ($t !== null && ! in_array($t, self::RESPONSES_ITEM_TYPES, true)) {
                $this->fail('O7 unknown-item-type', $w.': '.$this->frag($it));
            }
            if ($role !== null) {
                if (in_array($role, ['system', 'developer'], true)) {
                    $sys++;
                    if ($i >= $this->decl['nSys'] || array_diff(array_keys($it), ['role', 'content']) !== [] || ! is_string($it['content'] ?? null)) {
                        $this->fail('O6 system-role-outside-system-slot', $w.': '.$this->frag($it));
                    }
                } elseif ($role === 'user') {
                    $users++;
                    foreach (self::USER_FORBIDDEN as $k) {
                        if (array_key_exists($k, $it)) {
                            $this->fail('O5 user-message-tool-key', "$w key $k: ".$this->frag($it));
                        }
                    }
                    if ($i < $this->decl['nSys']) {
                        $this->fail('O6 system-slot-non-system', $w.': '.$this->frag($it));
                    }
                    foreach ((is_array($it['content'] ?? null) ? $it['content'] : []) as $pi => $part) {
                        if (! is_array($part) || ! in_array($part['type'] ?? null, ['input_text', 'input_image', 'input_file', 'input_audio'], true)) {
                            $this->fail('O5 user-content-foreign-part', "$w.content[$pi]: ".$this->frag($part));
                        }
                    }
                } elseif ($role === 'assistant') {
                    if ($i < $this->decl['nSys']) {
                        $this->fail('O6 system-slot-non-system', $w.': '.$this->frag($it));
                    }
                } else {
                    $this->fail('O9 bad-role', $w.': '.$this->frag($role));
                }
            }
            if ($t === 'function_call') {
                $this->id($it['call_id'] ?? null, $w.'.call_id');
                if (array_key_exists('id', $it)) {
                    $this->id($it['id'], $w.'.id');
                }
                $k = json_encode($it['call_id'] ?? null);
                if (isset($byCallId[$k])) {
                    $this->fail('O2 duplicate-call-id', $w.': '.$this->frag($it));
                }
                $byCallId[$k] = ($byCallId[$k] ?? 0) + 1;
                if ($i < $this->decl['nSys']) {
                    $this->fail('O6 system-slot-non-system', $w.': '.$this->frag($it));
                }
                $calls[] = ['i' => $i, 'id' => $it['call_id'] ?? null, 'name' => $it['name'] ?? null, 'args' => $it['arguments'] ?? null, 'w' => $w];
            }
            if ($t === 'function_call_output') {
                $outputs++;
                $this->id($it['call_id'] ?? null, $w.'.call_id');
                $k = json_encode($it['call_id'] ?? null);
                if (isset($outIds[$k])) {
                    $this->fail('O2 duplicate-result-id', $w.': '.$this->frag($it));
                }
                $outIds[$k] = true;
                $holders = 0;
                foreach (array_slice($items, 0, $i) as $p) {
                    if (is_array($p) && ($p['type'] ?? null) === 'function_call' && ($p['call_id'] ?? null) === ($it['call_id'] ?? null)) {
                        $holders++;
                    }
                }
                if ($holders !== 1) {
                    $this->fail('O3 unpaired-result', "$w call_id ".$this->frag($it['call_id'] ?? null)." held by $holders earlier function_call");
                }
            }
        }
        foreach ($calls as $c) {
            if ($this->argsCanon($c['args']) === '{}') {
                $ok = false;
                foreach (array_slice($items, $c['i'] + 1) as $n) {
                    if (is_array($n) && ($n['type'] ?? null) === 'function_call_output' && ($n['call_id'] ?? null) === $c['id']) {
                        $ok = true;
                    }
                }
                if (! $ok) {
                    $this->fail('O4 empty-args-call-unanswered', $c['w'].' call_id '.$this->frag($c['id']));
                }
            }
        }
        // Responses calls are compared by name+args: the call_id is the result id, not the call id.
        $this->callsMatch($calls, withIds: false);
        $this->counts('system/developer messages', $sys, $this->decl['nSys']);
        $this->counts('user messages', $users, $this->decl['nUser']);
        $this->counts('function_call_output items', $outputs, $this->decl['nResults']);
    }

    // ---------------------------------------------------- Chat-Completions family

    private function chat(array $msgs, bool $idless = false): void
    {
        $msgs = array_values($msgs);
        $calls = [];
        $sys = 0;
        $users = 0;
        $tools = 0;
        foreach ($msgs as $i => $m) {
            if (! is_array($m)) {
                continue;
            }
            $w = "messages[$i]";
            $this->keys($m, $w);
            $role = $m['role'] ?? null;
            if ($i < $this->decl['nSys'] && ($role !== 'system' || array_diff(array_keys($m), ['role', 'content']) !== [])) {
                $this->fail('O6 system-slot-non-system', $w.': '.$this->frag($m));
            }
            if ($role === 'system') {
                $sys++;
            } elseif ($role === 'user') {
                $users++;
                foreach (self::USER_FORBIDDEN as $k) {
                    if (array_key_exists($k, $m)) {
                        $this->fail('O5 user-message-tool-key', "$w key $k");
                    }
                }
            } elseif ($role === 'tool') {
                $tools++;
                if (! $idless) {
                    $this->id($m['tool_call_id'] ?? null, $w.'.tool_call_id');
                    // O3: inside the run of tool messages directly after an assistant with tool_calls,
                    // and exactly one call there has this id.
                    $j = $i - 1;
                    while ($j >= 0 && (($msgs[$j]['role'] ?? null) === 'tool')) {
                        $j--;
                    }
                    $holders = 0;
                    if ($j >= 0 && ($msgs[$j]['role'] ?? null) === 'assistant') {
                        foreach ((array) ($msgs[$j]['tool_calls'] ?? []) as $tc) {
                            if (is_array($tc) && ($tc['id'] ?? null) === ($m['tool_call_id'] ?? null)) {
                                $holders++;
                            }
                        }
                    }
                    if ($holders !== 1) {
                        $this->fail('O3 unpaired-result', "$w tool_call_id ".$this->frag($m['tool_call_id'] ?? null)." held by $holders calls in its assistant turn");
                    }
                    // O2 within the tool run
                    for ($k = $j + 1; $k < $i; $k++) {
                        if (($msgs[$k]['tool_call_id'] ?? null) === ($m['tool_call_id'] ?? null)) {
                            $this->fail('O2 duplicate-result-id', "$w repeats ".$this->frag($m['tool_call_id'] ?? null).' in its tool run');
                        }
                    }
                }
            } elseif ($role !== 'assistant') {
                $this->fail('O9 bad-role', $w.': '.$this->frag($role));
            }
            if (array_key_exists('tool_calls', $m)) {
                if ($role !== 'assistant') {
                    $this->fail('O3 tool_calls-on-non-assistant', $w.': '.$this->frag($m));
                }
                $seen = [];
                foreach ((array) $m['tool_calls'] as $k => $tc) {
                    if (! is_array($tc)) {
                        continue;
                    }
                    $this->keys($tc, "$w.tool_calls[$k]");
                    $f = is_array($tc['function'] ?? null) ? $tc['function'] : [];
                    if (! $idless) {
                        $this->id($tc['id'] ?? null, "$w.tool_calls[$k].id");
                        $key = json_encode($tc['id'] ?? null);
                        if (isset($seen[$key])) {
                            $this->fail('O2 duplicate-call-id', "$w.tool_calls[$k] repeats ".$this->frag($tc['id'] ?? null).' in one turn');
                        }
                        $seen[$key] = true;
                    }
                    $calls[] = ['i' => $i, 'id' => $tc['id'] ?? null, 'name' => $f['name'] ?? null, 'args' => $f['arguments'] ?? null, 'w' => "$w.tool_calls[$k]"];
                }
            }
        }
        if ($idless) {
            // O4 (id-less wire): a call sent with empty arguments must be followed by a tool message.
            foreach ($calls as $c) {
                if ($this->argsCanon($c['args']) === '{}' && (($msgs[$c['i'] + 1]['role'] ?? null) !== 'tool')) {
                    $this->fail('O4 empty-args-call-unanswered', $c['w'].' name '.$this->frag($c['name']));
                }
            }
        }
        if (! $idless) {
            foreach ($calls as $c) {
                if ($this->argsCanon($c['args']) === '{}') {
                    $ok = false;
                    for ($k = $c['i'] + 1; $k < count($msgs) && (($msgs[$k]['role'] ?? null) === 'tool'); $k++) {
                        if (($msgs[$k]['tool_call_id'] ?? null) === $c['id']) {
                            $ok = true;
                        }
                    }
                    if (! $ok) {
                        $this->fail('O4 empty-args-call-unanswered', $c['w'].' id '.$this->frag($c['id']));
                    }
                }
            }
        }
        $this->callsMatch($calls, withIds: ! $idless);
        $this->counts('system messages', $sys, $this->decl['nSys']);
        $this->counts('user messages', $users, $this->decl['nUser']);
        $this->counts('tool messages', $tools, $this->decl['nResults']);
    }

    // ------------------------------------------------------------------- Gemini

    private function gemini(array $body): void
    {
        $si = $body['system_instruction'] ?? null;
        if ($si !== null) {
            foreach ((array) ($si['parts'] ?? []) as $p) {
                if (! is_array($p) || array_keys($p) !== ['text']) {
                    $this->fail('O6 system-slot-non-system', $this->frag($si));
                }
            }
        }
        $calls = [];
        $users = 0;
        foreach ((array) ($body['contents'] ?? []) as $i => $c) {
            $this->keys((array) $c, "contents[$i]");
            if (($c['role'] ?? null) === 'user') {
                $hasResp = false;
                foreach ((array) ($c['parts'] ?? []) as $p) {
                    $hasResp = $hasResp || isset($p['functionResponse']);
                }
                $users += $hasResp ? 0 : 1;
            }
            foreach ((array) ($c['parts'] ?? []) as $p) {
                if (isset($p['functionCall'])) {
                    $calls[] = ['id' => null, 'name' => $p['functionCall']['name'] ?? null, 'args' => $p['functionCall']['args'] ?? null];
                    if ($this->argsCanon($p['functionCall']['args'] ?? null) === '{}') {
                        $answered = false;
                        foreach ((array) ($body['contents'][$i + 1]['parts'] ?? []) as $np) {
                            $answered = $answered || (($np['functionResponse']['name'] ?? null) === ($p['functionCall']['name'] ?? null));
                        }
                        if (! $answered) {
                            $this->fail('O4 empty-args-call-unanswered', "contents[$i] functionCall ".$this->frag($p['functionCall']));
                        }
                    }
                }
            }
        }
        $this->callsMatch($calls, withIds: false);
        $this->counts('user messages', $users, $this->decl['nUser']);
    }
}
