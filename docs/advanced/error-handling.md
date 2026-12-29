<script setup>
import ExceptionSupport from '../components/ExceptionSupport.vue'
</script>

# Error handling

Catch specific exception types for application decisions, with a fallback for `PrismException`. Transport failures and invalid application inputs can use other exception types.

## Exception types

The following classes live under `Prism\Prism\Exceptions`. All extend `PrismException` except `PrismServerException`, which extends PHP's `Exception` directly.

| Exception | When to handle it |
|---|---|
| `PrismException` | Invalid request state, unsupported actions, tool failures or generic provider failures |
| `PrismStructuredDecodingException` | A structured response cannot be decoded; its message includes the response text |
| `PrismStreamDecodeException` | Stream decoding fails; inspect the previous exception privately |
| `PrismInvalidStreamDeadlineException` | A `stream_deadline` option or `prism.stream_deadline` value is not a number of seconds from 0.001 to 86400, or 0; thrown before any request is sent |
| `PrismStreamDeadlineExceededException` | A streamed request did not finish within its [stream deadline](/core-concepts/streaming-output#stream-deadline); exposes `deadlineSeconds` and `elapsedSeconds` |
| `PrismUrlRefused` | An explicit guarded media fetch refuses a URL, redirect or size |
| `PrismStoredContentRefused` | An assistant message's stored provider content does not belong to it (see [diagnostics and codes](#diagnostics-and-codes)); thrown before the request carrying it is sent |
| `PrismUnresolvedToolResult` | A tool result answers no tool call made before it in the request (see [diagnostics and codes](#diagnostics-and-codes)); thrown before the request is sent |
| `PrismDuplicateToolCallId` | Two tool results would be sent under one `call_id` on OpenAI Responses, or under one tool name where the format pairs by name (see [diagnostics and codes](#diagnostics-and-codes)); thrown before the request is sent |
| `PrismUnknownMessageType` | A conversation with tool calls or tool results is sent to Perplexity, which has no field for them; its `code()` is `unknown_message_type`; thrown before the request is sent |
| `PrismReservedMessageAttribute` | A key among a user message's additional attributes reads like a field Prism writes, or holds a control character (see [OpenAI](/providers/openai#additional-message-attributes)); its `code()` is `reserved_message_attribute`; thrown before the request is sent |
| `PrismRateLimitedException` | A provider maps rate/quota exhaustion; exposes `rateLimits` and optional `retryAfter` seconds |
| `PrismProviderOverloadedException` | A provider maps temporary capacity exhaustion |
| `PrismRequestTooLargeException` | A provider maps an oversized request |
| `PrismBatchRequestLimitExceededException` | A local batch exceeds the integration's request count limit |
| `PrismBatchPayloadSizeExceededException` | A local batch exceeds its configured payload limit |
| `PrismRunException` | A Perplexity run is incomplete, failed or cancelled, even with HTTP 200 |
| `PrismRefusalException` | OpenAI Chat Completions supplies a nonempty refusal |
| `PrismServerException` | Server model resolution or message mapping fails |

A refusal can also be represented by a response's `FinishReason::Refusal`; it does not always throw. Inspect [finish reasons](/core-concepts/text-generation#why-generation-stopped) before treating returned text as a completed result. Streamed deltas are provisional until the stream completes successfully.

## Handling failures

This example records a transport failure without copying potentially sensitive exception messages:

```php
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;

try {
    $response = Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withPrompt('Explain database indexes.')
        ->asText();
} catch (PrismRateLimitedException $error) {
    // Your queue can reschedule using $error->retryAfter or rateLimits.
    throw $error;
} catch (PrismException $error) {
    Log::warning('Provider request failed', [
        'exception_type' => $error::class,
        'http_status' => $error->httpStatus,
    ]);
    throw $error;
} catch (ConnectionException $error) {
    Log::warning('Provider connection failed');
    throw $error;
}
```

Some audio operations and input validation can throw generic exceptions, `InvalidArgumentException` or native PHP errors. Keep a suitable application-level `Throwable` handler; do not assume every possible failure is a `PrismException`. Tool handlers normally return `ToolError` rather than throwing; see [tool error handling](/core-concepts/tools-function-calling#error-handling).

## Diagnostics and codes

`PrismException::$httpStatus` and `$responseBody` are nullable public fields. Integrations populate them selectively; `getCode()` is not a reliable cross-provider HTTP-status accessor. Exception messages, chained exceptions and response bodies can contain prompts, partial output, credentials or provider diagnostics. Do not return them directly to a browser or log them indiscriminately.

`PrismUrlRefused::code()` returns a stable string:

| Code | Meaning |
|---|---|
| `scheme_not_allowed` | Missing/invalid absolute HTTP(S) URL or a refused scheme |
| `private_address_refused` | Private, loopback, reserved or invalid address |
| `host_did_not_resolve` | No public address could be resolved |
| `redirect_refused` | A redirected destination was refused |
| `too_many_redirects` | The redirect limit was exceeded |
| `non_ascii_host_use_punycode` | A per-call url has a non-ASCII host; give an international name in its punycode (`xn--`) form |
| `media_too_large` | Declared or streamed content exceeded the byte limit |

Provider requests follow a redirect only when its target has the same scheme, host and port as the request. A provider endpoint that redirects anywhere else throws `PrismUrlRefused` with `redirect_refused`, and the redirect target receives no request. If your endpoint has moved, configure its new URL instead.

Do not substitute the unguarded fetch after a refusal. See [remote media](/input-modalities/images#fetching-remote-media) for limits and DNS-boundary details.

`PrismStreamDeadlineExceededException::code()` returns `stream_deadline_exceeded`. `PrismInvalidStreamDeadlineException::code()` returns `invalid_stream_deadline`.

`PrismRefusalException::code()` returns `response_refused`; `refusal()` exposes the provider's refusal text explicitly. `PrismRunException::code()` identifies `run_incomplete`, `run_failed` or `run_cancelled`. Its accessors include `status()`, `runId()`, `incompleteReason()`, `incompleteDetails()`, `output()`, `citations()`, `usage()` and `usageDetails()`. These diagnostics can contain partial answers and sensitive content. See [Perplexity run failures](/providers/perplexity#failures-arrive-as-http-200).

A refusal of stored provider content is a `PrismStoredContentRefused`, which extends `PrismException`; its `code()` returns `unreplayable_stored_content`. It means an assistant message carried stored provider content (Anthropic `content_blocks`, `thinking_blocks`, `provider_tool_calls` and `provider_tool_results`; OpenAI Responses `output_items`) that does not belong to it: a client tool call that is not one of the message's own tool calls (the same id, for Responses the `call_id`, the same tool name and the same arguments, each call held once), a turn whose tool calls repeat an id (for Responses, a `call_id`), a client tool result inside an assistant turn, a block other than `thinking` or `redacted_thinking` among `thinking_blocks`, a provider tool call whose type is not `server_tool_use` or `mcp_tool_use`, a provider tool result whose type is not a lower-case server tool name followed by `_tool_result`, a stored block whose type is not written the way the provider writes it, a stored message item that does not say it is the assistant's, or `citations` that are not a list of message parts with citations (an empty list is no citations). It is refused before the request carrying it is sent. A stored tool call that is accepted is sent with the message's own arguments for it, not the stored text. Server and MCP tool use and results have no record beside the stored content, so only their type is checked; a provider tool call stored without a `type` key is server tool use (an explicit `null` type is refused), and their ids, names, inputs and content are replayed as stored. A stored server tool call in `content_blocks` whose input was decoded as an object is replayed as stored. One whose input is still the text of a JSON object with values is refused with `malformed_tool_call_arguments`; decode it before you store it. Any other text is sent as an empty object. When you restore a stored conversation, restore each assistant message with its tool calls as well as its additional content.

A `PrismUnresolvedToolResult`, which extends `PrismException`, has a `code()` of `unresolved_tool_result`. Results are paired by the key each provider's wire format carries: the `call_id` in the OpenAI Responses format and the tool call's id in the other formats that pair by id. That id must name a tool call of an assistant message before the result. Gemini, Vertex AI and Ollama's native API pair by tool name and order, whatever ids the calls have, so a result must have the name of a call of the last assistant message with tool calls before it. When a result that names no earlier call refuses a conversation is described under "Stored results that do not match" below. An empty id is refused with the code `invalid_tool_call_id` on providers that pair by id. An id that appears only in an assistant message's stored provider content is not a call of the request. On the OpenAI Responses API, a stored tool call without a call id is sent under its own id, and so is its result. On the OpenAI Responses API, a stored tool result without a call id is sent under the call id of the one call before it that its id names. If its id names no such call or more than one, the request is refused with `invalid_tool_call_id`. A Responses request that continues a stored response with a non-empty `previous_response_id` may also carry outputs that name no call of the request; Prism cannot see the stored response, so only the provider checks that those answer its calls, and every other check still applies. The option relaxes nothing in any other format. Restore each assistant message with its tool calls.

A `PrismDuplicateToolCallId`, which extends `PrismException`, has a `code()` of `duplicate_tool_call_id`. It means that two results, or two calls a result could belong to, cannot be told apart. An id may be used again once every earlier call with it has its own result. A reply that uses the id of a call without a result is refused before any of its tools runs, on providers that pair by id. A stored conversation is refused as described here:

**Stored results that do not match.** When a stored tool result answers no call made before it, and an approved tool would run before the request is sent, Prism refuses the conversation and no tool runs. The code is `unresolved_tool_result`, or `duplicate_tool_call_id` where the result could belong to more than one call or its call already has a different one. On the OpenAI Responses API, two different results of one call are refused only when no assistant message stands between them. On the other providers, when an approved tool would run, two different results for one call are refused with `duplicate_tool_call_id` or `unresolved_tool_result` and no tool runs, also when a reply stands between them. Keep the one result the call returned. When no tool would run, the conversation is sent in the order it is stored, on Gemini, Vertex AI and Ollama with the results of one tool in a step in the order of its calls where each has one, and the provider decides. A result that stands before the first message with tool calls is always sent. The same result stored twice for one call is sent once. On the OpenAI Responses API, a conversation that uses a call id again before its first call has a result can be refused in either case. A result whose id and call id name two different calls is refused too, when neither call's tool needs an approval and one of the calls has no result of its own. If one of the tools needs an approval, the result is not sent, neither call runs, and the model reads `Tool call was interrupted, it may have run` for each of the two that has no result of its own.

To go on after such a refusal, store each result with the ids of its own call. If you do not want the approved tool to run, and the error says that you can store a denial for its call, store one and send the conversation again. A result whose id and call id name two different calls has to be stored again with the id and the call id of its own call.

These OpenAI Responses checks apply to the request format, so an openai-compatible provider configured with `api_format` set to `responses` is checked the same way.

A `PrismProviderUnresolved`, which extends `PrismException`, has a `code()` of `unresolved_provider`. Approval decisions resolved outside a provider's own handler (by a class of your application or of a package that uses `CallsTools`) are checked against the request's provider before any approved call runs, and this refusal means that provider could not be determined. Register the provider with `extend()`, or configure it, and name it on the request. A custom provider registered with `extend()` owns its stored-content checks, and nothing is checked for it before its approved calls run; one that extends a provider class of this package is checked as that provider.

A `PrismUnwritableRequest`, which extends `PrismException`, has a `code()` of `unwritable_request`. Requests are sent as JSON, which cannot hold text that is not valid UTF-8. When an approved tool would run, Prism first checks that the texts of the request can be written: its messages, system prompts, tools, schema and the options that are sent. If that fails, the request is refused and no approved tool runs. Correct the text and send the conversation again; the approval still counts. A custom provider that does not extend one of Prism's provider classes is not covered.

A `PrismUnsupportedOverride`, which extends `PrismException`, means that a class of your application extends one of Prism's stream handlers in a way that no longer works. Its `code()` is `removed_method_override` (the class defines a method Prism no longer calls; nothing was sent), `altered_tool_call` (an override of `captureOutputItem()` left out or changed a tool call; no tool of that step was run) or `unrecorded_tool_call` (an override of `handleToolUseComplete()` did not call its parent; no tool of that step was run). To check or stop tool calls, use [`withStepAdmission()`](/core-concepts/tools-function-calling#step-admission).

## Provider mappings

Exception mapping varies by integration. The table covers rate-limit, overload and request-size mappings; keep a fallback for generic failures.

<ExceptionSupport />

See [rate limits](/advanced/rate-limits) for quota buckets and retry guidance, and [Batch](/core-concepts/batch#job-metadata-and-limits) for local submission limits.
