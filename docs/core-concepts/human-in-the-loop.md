# Human-in-the-Loop

Some tools are too consequential to run automatically — deleting files, sending
money, emailing customers. Prism gives you two ways to keep a human (or your
own application logic) between the model and the action:

- **Client-executed tools** — the model can call the tool, but *your
  application* executes it.
- **Approval-required tools** — execution pauses until an explicit approval
  decision is supplied. **Deny-by-default**: a tool call that never receives an
  approval is refused, never executed.

Use these controls with providers that support custom tools. Approval and
client-executed streaming are supported by Anthropic, Azure, DeepSeek, Gemini,
Groq, Mistral, Ollama, OpenAI, OpenRouter, Qwen, Requesty, Vertex, xAI and Z.

## Client-executed tools

Mark a tool with `clientExecuted()` instead of giving it a handler:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

$searchTool = Tool::as('search_crm')
    ->for('Search the CRM for a customer')
    ->withStringParameter('query', 'The search query')
    ->clientExecuted();

$response = Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools([$searchTool])
    ->withMaxSteps(3)
    ->withPrompt('Find the customer named Acme Corp')
    ->asText();
```

When the model calls `search_crm`, the request loop **stops** and the response
comes back with `FinishReason::ToolCalls`. Execute the tool yourself, then
resume by appending your results to the conversation:

```php
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

$pendingCall = $response->toolCalls[0];

$results = new ToolResultMessage([
    new ToolResult(
        toolCallId: $pendingCall->id,
        toolName: $pendingCall->name,
        args: $pendingCall->arguments(),
        result: MyCrm::search($pendingCall->arguments()['query']),
        toolCallResultId: $pendingCall->resultId,
    ),
]);

$final = Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools([$searchTool])
    ->withMessages([...$response->messages, $results])
    ->asText();
```

## Approval-required tools

Keep the handler, but gate it behind `requiresApproval()`:

```php
$deleteTool = Tool::as('delete_file')
    ->for('Delete a file')
    ->withStringParameter('path', 'File path to delete')
    ->using(fn (string $path): string => Storage::delete($path) ? "Deleted {$path}" : "Failed")
    ->requiresApproval();
```

Approval can also be conditional on the arguments:

```php
$transferTool = Tool::as('transfer')
    ->for('Transfer money')
    ->withNumberParameter('amount', 'Amount in dollars')
    ->using(fn (int $amount): string => Bank::transfer($amount))
    ->requiresApproval(fn (array $args): bool => ($args['amount'] ?? 0) > 100);
```

When approval is needed, the loop stops and the pending requests surface on the
assistant message and the step:

```php
$step = $response->steps->last();

foreach ($step->toolApprovalRequests as $request) {
    // $request->approvalId — correlate the decision
    // $request->toolCallId — which tool call it belongs to
}
```

Before you ask a person about a call, show them `$toolCall->arguments()`, the
value your tool receives. `$toolCall->arguments` can hold the text as it came:
it can name a key twice.

Resume with the decisions — approved calls execute, denied calls produce a
denial result the model sees:

An unanswered approval produces `No approval response provided`. An explicit denial without a reason produces `User denied tool execution`; a supplied reason replaces that default, but is not always passed on (see Known limits in the package's README). When an approval for the call is stored before the denial and the call has no stored result, the model reads `Tool call has no stored result, it may have run`, followed by your reason. Once a later step follows, the reason can be missing. Each tool call is paired with its own approval through its call id, so a step in which two calls share an id (or two approval requests name one call id, or two approval requests share one approval id) is denied: none of its gated calls run, whatever was decided. Each receives `Tool call was not run because another call in this step has the same id`, except in the known limit below. A single call that two approval requests name receives the reasons given with the denials instead, or `Not run: this call has more than one question, so it is not clear which answer belongs to it.` when there are none. Approval decisions and the pending call's arguments must be stored and correlated by your application.

```php
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

$decisions = new ToolResultMessage([], [
    new ToolApprovalResponse($request->approvalId, approved: true),
    // or: new ToolApprovalResponse($id, approved: false, reason: 'Too risky'),
]);

$final = Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools([$deleteTool])
    ->withMessages([...$response->messages, $decisions])
    ->asText();
```

Only `true`, `1` and `"1"` approve a call. `false`, `0` and `"0"` deny it, with your reason if you give one. Any other stored value also denies it, whatever the reason says, and the model reads `Not approved: the stored answer was not a clear yes.` Convert the value of a form or a database column to `true` or `false` before you build the response.

Store an answer under the approval id exactly as the request gave it. A denial under a different id may not stop the call.

A structured response has no `messages` list. Resume it from the last step,
whose messages end with the assistant's tool calls and their approval requests:

```php
$step = $response->steps->last();

$final = Prism::structured()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withSchema($schema)
    ->withTools([$deleteTool])
    ->withMessages([...$step->messages, $decisions])
    ->asStructured();
```

### Which step a decision applies to

Decisions start calls in one step only: the newest assistant message with tool
calls in the conversation, the resumed step. Messages recorded after it, such as
an assistant note, a user message, a system message or another tool result
message, do not change which step is resumed.

A no to an earlier question, stored after the later step, stops the same call in
that step: the same call id, tool and arguments. It is passed over in these two
cases, and in two more under Known limits in the package's README:

1. The question was answered after its own step and before the later step, and a
   result stored behind its own step, or stored later where it can only be of
   that call, so that Prism sends it beside it, fits that call and no other call
   of that step. Prism's own texts that tell no outcome, such as
   `No approval response provided` or
   `Tool call has no stored result, it may have run`, are no such result.
2. The stored result of the earlier call is this same no, already carried out:
   its reason, or `User denied tool execution` where it has none, and not one of
   Prism's own texts that tell no outcome. When the reason of a denial follows
   `Tool call has no stored result, it may have run`, that text counts as a
   result for case 1.

Use each approval id for one request; an answer under an id used twice can count
for the other request. Store each answer directly behind its own step, before
the next one.

An assistant reply stored after an approval ends the wait for that call. If the call has no stored result, it is not run; the model reads `Tool call has no stored result, it may have run`, and the conversation goes on. To run the approved call instead, leave the reply out of the messages. A user message after the approval, an assistant message stored before it, and an assistant message that holds nothing but another approval request do not count as a reply.

An approval id may appear in one approval request only, across the whole
conversation. A call of the resumed step whose request carries an approval id
that a request of an earlier step already used is not run, whatever was
decided, and receives `Tool call was not run because another call in this step
has the same id`. The earlier step's call keeps the result it already has, or
is denied as replaced (below).

A tool result belongs to one call of the step it is recorded after: the call
with the same call id, tool name and arguments, otherwise one with the same
call id and tool name, otherwise one with the same call id. So when calls share
an id each one can still get its own result, and a result recorded after a later
step answers that later step's call when it fits it. A result that fits only an
earlier call is sent beside that call when the conversation shows which call it
belongs to. When the call was denied and never approved, the result stays
where you stored it. Every approval-required call gets a result, except in the
known limit below. A call whose result is stored does not run. Only calls of the
newest step can still start.
If a later assistant message with tool calls follows a step that was
waiting for approval, the earlier step can no longer be resumed: each of its
approval-required calls that has no result is denied once, whatever was decided
for it. The text is `Tool call was not run because a later step replaced it` or
`Tool call has no stored result, it may have run`; it is always the second one
when the call was approved. If two calls of different steps share an id and the
first has no result, a result stored later can be read as the answer to the
second. Store each result directly after its call.

Known limit: where calls of one step share an id, a stored result cannot always
be matched to its call. A call can then be left without a result or get a second
one, so that Gemini, Vertex AI, Ollama and OpenAI can get fewer outputs than
calls, and a provider can refuse such a request. A later approved call can also
be refused. Give each call of a step an id of its own. Where you cannot, store
each result directly behind its own step, with the `toolCallId`, the
`toolCallResultId` and the arguments of its own call.

### Each send runs approved calls

Prism treats an approval response in the messages as authorising its call on
every send, as long as the messages hold no result for that call.

Store the call's result beside the decision, and keep both.

Before you record a decision, check that the call has no result yet. Once a
result is stored for it, `No approval response provided` included, a later
approval changes nothing: the call does not run, and Prism does not tell you
so. Store everything a reply gives you, tool results included. Without the
stored result, a later approval still runs the call. Send back the results Prism
gives you. Prism alone can't know what your application leaves out.

We recommend one request at a time for each conversation, with its results
stored before the next one starts. Prism does not check this. Requests that
overlap do not see each other's results: an approved call can run twice, and
one request can store that nobody decided while the other stores the call's
result.

Prism checks the messages and the stored provider content of a resume before
any approved call runs. A resume that this check refuses runs nothing. The same
holds when your own code resolves the decisions with `CallsTools`: they are
checked for the request's provider, and a request whose provider cannot be
determined is refused with [`unresolved_provider`](/advanced/error-handling) before any approved call runs.
A custom provider owns its stored-content checks.

If your own request class changes what `messages()` returns, an approved call runs only when `messages()` shows the stored call unchanged, its approval request and the approval, all under one approval id. Without the request or the approval, the call is denied with `No approval response provided`. What `messages()` leaves out still counts: a stored denial or a stored result keeps the call from running.

### Storing approval requests

Store each `ToolApprovalRequest` with `toArray()` and read it back with
`ToolApprovalRequest::fromArray()`. The array includes `arguments_format`, which
records that the call's arguments were stored exactly as the model sent them.
When you build a request from a stream event, use `$event->approvalRequest()`.
Prism sets the marker only on the requests and events it issues. Do not add it
yourself to a request you rebuild from a stored row that does not have it.

If your application builds requests with `new ToolApprovalRequest($approvalId,
$toolCallId)`, they have no marker. Change it to keep the requests Prism
returns, or to store them with `toArray()` and read them back with
`fromArray()`. Otherwise, on a tool with a parameter named `input` or `raw`,
every approval of a call with only that one string argument expires.

A request without `arguments_format` expires instead of running when the tool
has a parameter named `input` or `raw` and the stored call has only that one
string argument. Earlier versions stored arguments they could not parse in that
same form, so such a call cannot be told apart from a real one. The call does
not run, and its result tells the model that the approval expired. If the model
calls the tool again, the new call needs a new approval.

::: warning
Approval responses are trusted input from **your application** — Prism
verifies correlation ids, not who clicked the button. Authenticate and
authorize the approving user in your app before sending an approval.
:::

## Streaming

On a supported provider's stream, a pending approval emits a
`ToolApprovalRequestEvent` (`tool_approval_request`) carrying the
`approvalId`, the tool call, and its arguments — then the stream ends with
`FinishReason::ToolCalls`. The event is broadcastable
(`ToolApprovalRequestBroadcast`), so an approval prompt can be pushed to a UI
over websockets in real time.

In PHP, read the call through `$event->toolCall`, including `name` and `arguments()`. Its SSE payload uses `approval_id`, `tool_id`, `tool_name`, `arguments` and `message_id`, alongside the event ID and timestamp.

The following Anthropic example pauses after one generation step and retains the approval correlation for a later request. It uses the `$deleteTool` defined above:

```php
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

$history = [new UserMessage('Delete reports/draft.txt.')];
$events = iterator_to_array(Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools([$deleteTool])
    ->withMaxSteps(1)
    ->withMessages($history)
    ->asStream(), false);

$approvalEvents = array_values(array_filter($events,
    fn ($event): bool => $event instanceof ToolApprovalRequestEvent));
$end = collect($events)->last(fn ($event): bool => $event instanceof StreamEndEvent);

if ($approvalEvents === [] || $end?->finishReason !== FinishReason::ToolCalls) {
    throw new RuntimeException('Handle the completed or failed turn separately.');
}

$generated = StreamedMessages::fromEvents($events)->map(function ($message) use ($approvalEvents) {
    if (! $message instanceof AssistantMessage) {
        return $message;
    }

    $requests = [];
    foreach ($approvalEvents as $event) {
        foreach ($message->toolCalls as $call) {
            if ($call->id === $event->toolCall->id) {
                $requests[] = $event->approvalRequest();
            }
        }
    }

    return new AssistantMessage(
        content: $message->content,
        toolCalls: $message->toolCalls,
        additionalContent: $message->additionalContent,
        toolApprovalRequests: $requests,
    );
});

$history = [...$history, ...$generated];
// Persist $history and $approvalEvents server-side, then show the pending calls.
```

`StreamedMessages::fromEvents()` currently retains Anthropic's completed tool step and replay metadata but does not add approval requests to its messages. The example attaches those requests explicitly. Do not rebuild messages from text alone or discard the approval IDs.

After authenticating the user and authorizing the decision, reload that history and resume:

```php
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

// $approvedByUser is the authorized application decision, not model output.
$decisions = new ToolResultMessage([], [
    new ToolApprovalResponse($approvalEvents[0]->approvalId, approved: $approvedByUser),
]);

$stream = Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools([$deleteTool])
    ->withMessages([...$history, $decisions])
    ->withMaxSteps(2)
    ->asStream();
```

Collect and present a decision for every pending approval your application intends to resolve. An omitted decision is denied by default.
