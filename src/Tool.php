<?php

declare(strict_types=1);

namespace Prism\Prism;

use ArgumentCountError;
use Closure;
use Error;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Prism\Prism\Concerns\CopiesWithProviderOptions;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\EnumSchema;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\JsonMap;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\ToolErrorHandler;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use stdClass;
use Throwable;
use TypeError;

class Tool
{
    use CopiesWithProviderOptions;
    use HasProviderOptions;

    protected string $name = '';

    protected string $description;

    /** @var array<string,Schema> */
    protected array $parameters = [];

    /** @var array <int, string> */
    protected array $requiredParameters = [];

    /** @var Closure():mixed|callable():mixed|null */
    protected $fn;

    /** @var null|false|Closure(Throwable,array<int|string,mixed>):string */
    protected null|false|Closure $failedHandler = null;

    protected bool $concurrent = false;

    protected bool $clientExecuted = false;

    protected bool $withholdsOtherCalls = false;

    /** @var bool|Closure(array<string,mixed>):bool */
    protected bool|Closure $requiresApproval = false;

    public function __construct()
    {
        //
    }

    /**
     * @throws InvalidArgumentException for a name that is empty or made only
     *                                  of invisible characters: no call could name it
     */
    public function as(string $name): self
    {
        self::assertNamed($name);
        $this->name = $name;

        return $this;
    }

    public function for(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function using(Closure|callable $fn): self
    {
        if ($fn === $this) {
            return $this;
        }

        $this->fn = $fn;
        $this->clientExecuted = false;

        return $this;
    }

    /**
     * Mark this tool as client-executed (no server-side handler).
     *
     * Client-executed tools are sent to the AI model, but their execution is
     * handled by the consuming application: the request loop stops and the
     * pending tool calls are returned on the response instead of being run.
     */
    public function clientExecuted(): self
    {
        $this->clientExecuted = true;
        $this->fn = null;

        return $this;
    }

    public function isClientExecuted(): bool
    {
        return $this->clientExecuted;
    }

    /**
     * When the model calls this client-executed tool, run NOTHING else from
     * that step.
     *
     * By default a step that calls a client-executed tool still runs the
     * ordinary tools the model called beside it, so the caller can resume with
     * their results. A consumer that will never resume (Prism Server hands the
     * call to an HTTP client and the turn ends) would otherwise run those tools
     * for nobody: their side effects happen and their results are thrown away.
     * With this set, every other call in that step, including any that would
     * need approval, is held and the step ends unexecuted. It has no effect on a
     * tool that is not client-executed.
     */
    public function withholdOtherCalls(bool $withhold = true): self
    {
        $this->withholdsOtherCalls = $withhold;

        return $this;
    }

    public function withholdsOtherCalls(): bool
    {
        return $this->clientExecuted && $this->withholdsOtherCalls;
    }

    /**
     * Mark this tool as requiring approval before execution.
     *
     * When a closure is provided, it receives the tool call arguments and
     * should return true if approval is required for that specific call.
     *
     * @param  bool|Closure(array<string,mixed>):bool  $condition
     */
    public function requiresApproval(bool|Closure $condition = true): self
    {
        $this->requiresApproval = $condition;

        return $this;
    }

    /**
     * Whether this tool has approval configured (static true or dynamic
     * closure) — an early-exit check that never invokes the closure.
     */
    public function hasApprovalConfigured(): bool
    {
        return $this->requiresApproval === true || $this->requiresApproval instanceof Closure;
    }

    /**
     * @param  array<string,mixed>  $arguments
     */
    public function needsApproval(array $arguments = []): bool
    {
        if ($this->requiresApproval instanceof Closure) {
            return (bool) ($this->requiresApproval)($arguments);
        }

        return $this->requiresApproval;
    }

    /**
     * Whether this tool names a parameter, in its schema or as a named
     * parameter of its handler. A variadic handler names nothing.
     */
    public function namesParameter(string $name): bool
    {
        if (array_key_exists($name, $this->parameters)) {
            return true;
        }

        try {
            $reflection = new \ReflectionFunction(Closure::fromCallable($this->resolveHandler()));
        } catch (Throwable) {
            return false;
        }

        foreach ($reflection->getParameters() as $parameter) {
            if ($parameter->getName() === $name && ! $parameter->isVariadic()) {
                return true;
            }
        }

        return false;
    }

    public function make(string|object $tool): Tool
    {
        if (is_string($tool)) {
            $tool = Container::getInstance()->make($tool);
        }

        if ($tool instanceof Tool) {
            return $tool;
        }

        if ($tool instanceof \Laravel\Mcp\Server\Tool) {
            return new LaravelMcpTool($tool);
        }

        throw new InvalidArgumentException('Invalid tool provided: '.$tool::class);
    }

    /**
     * @param  Closure(Throwable,array<int|string,mixed>):string  $handler
     */
    public function failed(Closure $handler): self
    {
        $this->failedHandler = $handler;

        return $this;
    }

    public function withoutErrorHandling(): self
    {
        $this->failedHandler = false;

        return $this;
    }

    public function withErrorHandling(?Closure $handler = null): self
    {
        $this->failedHandler = $handler;

        return $this;
    }

    public function concurrent(bool $concurrent = true): self
    {
        $this->concurrent = $concurrent;

        return $this;
    }

    public function isConcurrent(): bool
    {
        return $this->concurrent;
    }

    public function withParameter(Schema $parameter, bool $required = true): self
    {
        $this->parameters[$parameter->name()] = $parameter;

        if ($required) {
            $this->requiredParameters[] = $parameter->name();
        }

        return $this;
    }

    public function withStringParameter(string $name, string $description, bool $required = true): self
    {
        $this->withParameter(new StringSchema($name, $description), $required);

        return $this;
    }

    public function withNumberParameter(string $name, string $description, bool $required = true): self
    {
        $this->withParameter(new NumberSchema($name, $description), $required);

        return $this;
    }

    public function withBooleanParameter(string $name, string $description, bool $required = true): self
    {
        $this->withParameter(new BooleanSchema($name, $description), $required);

        return $this;
    }

    public function withArrayParameter(
        string $name,
        string $description,
        Schema $items,
        bool $required = true,
    ): self {
        $this->withParameter(new ArraySchema($name, $description, $items), $required);

        return $this;
    }

    /**
     * @param  array<int, Schema>  $properties
     * @param  array<int, string>  $requiredFields
     */
    public function withObjectParameter(
        string $name,
        string $description,
        array $properties,
        array $requiredFields = [],
        bool $allowAdditionalProperties = false,
        bool $required = true,
    ): self {

        $this->withParameter(new ObjectSchema(
            $name,
            $description,
            $properties,
            $requiredFields,
            $allowAdditionalProperties,
        ), $required);

        return $this;
    }

    /**
     * @param  array<int, string|int|float>  $options
     */
    public function withEnumParameter(
        string $name,
        string $description,
        array $options,
        bool $required = true,
    ): self {
        $this->withParameter(new EnumSchema($name, $description, $options), $required);

        return $this;
    }

    /** @return array<int, string> */
    public function requiredParameters(): array
    {
        return $this->requiredParameters;
    }

    /**
     * @return array<string,Schema>
     */
    public function parameters(): array
    {
        return $this->parameters;
    }

    /**
     * @return array<string, array<string,mixed>>
     */
    public function parametersAsArray(): array
    {
        return Arr::mapWithKeys($this->parameters, fn (Schema $schema, string $name): array => [
            $name => $schema->toArray(),
        ]);
    }

    /**
     * The parameters as a JSON Schema `properties` OBJECT.
     *
     * `properties` is a map, and a tool with no parameters made it an empty
     * one — which PHP renders as `[]`, and which a provider validating the
     * schema rejects. Each tool map used to carry its own
     * `=== [] ? new \stdClass` guard, and the ones that forgot sent `[]`.
     */
    public function parametersAsObject(): stdClass
    {
        // Each VALUE is a JSON Schema, and a JSON Schema is an object by
        // definition — including the empty one, which means "any value" and
        // which a RawSchema built from an MCP server's `{}` would otherwise
        // send as a list. That is evidence from the field's own declaration,
        // not a guess about empty arrays in general: `required: []` sits
        // inside a property and is not touched.
        return JsonMap::ofMaps($this->parametersAsArray());
    }

    /**
     * The provider-facing root object. Nested caller schemas are unchanged.
     *
     * @return array<string, mixed>
     */
    public function parametersAsSchema(bool $requireAllProperties = false): array
    {
        $strict = (bool) $this->providerOptions('strict');
        if ($strict && $requireAllProperties) {
            $optional = array_values(array_diff(array_keys($this->parameters()), $this->requiredParameters()));
            if ($optional !== []) {
                throw new PrismException(sprintf(
                    'Strict tool [%s] has optional parameters [%s]. This provider requires every property to be required. Make them required (nullable if needed) or turn strict off.',
                    $this->name(),
                    implode(', ', $optional),
                ));
            }
        }

        return [
            'type' => 'object',
            'properties' => $this->parametersAsObject(),
            'required' => $this->requiredParameters(),
            ...($strict ? ['additionalProperties' => false] : []),
        ];
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * A tool is offered, and called, by its name, so it must have one. Any
     * name with a visible character in it is kept exactly as written.
     *
     * @throws InvalidArgumentException
     */
    public static function assertNamed(string $name): void
    {
        if (ToolCallIds::isEmpty($name)) {
            throw new InvalidArgumentException('A tool needs a name with a visible character in it.');
        }
    }

    public function description(): string
    {
        return $this->description;
    }

    public function hasParameters(): bool
    {
        return (bool) count($this->parameters);
    }

    /**
     * @return null|false|Closure(Throwable,array<int|string,mixed>):string
     */
    public function failedHandler(): null|false|Closure
    {
        return $this->failedHandler;
    }

    /**
     * @param  string|int|float  $args
     *
     * @throws PrismException|Throwable
     */
    public function handle(...$args): string|ToolOutput|ToolError
    {
        try {
            $callable = $this->resolveHandler();

            $value = call_user_func($callable, ...$this->coerceArguments($callable, $args));

            if (is_string($value)) {
                return $value;
            }

            if ($value instanceof ToolOutput) {
                return $value;
            }

            throw PrismException::invalidReturnTypeInTool(
                $this->name,
                new TypeError('Return value must be of type string or ToolOutput')
            );
        } catch (Throwable $e) {
            return $this->handleToolException($e, $args);
        }
    }

    /**
     * Coerce model-supplied string arguments into the scalar or BackedEnum
     * types declared by the handler's signature. Models routinely serialize
     * every argument as a JSON string (notably Llama models on Groq) even
     * when the schema declares boolean or number, and under strict types the
     * handler would otherwise fail with a TypeError. Arguments that don't
     * match a declared parameter pass through untouched so the existing
     * validation-error handling still reports them.
     *
     * A handler is called from inside PHP, which converts a value to the
     * declared type even where that changes it (1.9 to 1, "off" to true).
     * So a value that no declared type holds as it is fails here instead.
     *
     * @param  array<int|string, mixed>  $args
     * @return array<int|string, mixed>
     */
    protected function coerceArguments(callable $callable, array $args): array
    {
        if (array_is_list($args)) {
            return $args;
        }

        try {
            $reflection = new \ReflectionFunction(Closure::fromCallable($callable));
            $parameters = collect($reflection->getParameters())->keyBy(
                fn (\ReflectionParameter $parameter): string => $parameter->getName()
            );
        } catch (\ReflectionException) {
            $parameters = collect();
        }

        foreach ($args as $name => $value) {
            // A variadic parameter takes every name that no other one has.
            /** @var \ReflectionParameter|null $parameter */
            $parameter = $parameters->get($name) ?? $parameters->first(fn (\ReflectionParameter $one): bool => $one->isVariadic());
            $type = $parameter?->getType();

            $args[$name] = $this->exactValue((string) $name, $this->decodeJsonArgument((string) $name, $value, $type), $type);
        }

        return $args;
    }

    /**
     * An object- or array-typed argument that the model sent as a string of
     * JSON (seen from Haiku: a `schema` object argument arrived as a string)
     * is decoded, and used only if it decodes to exactly the declared JSON
     * type: an object for an ObjectSchema, a list for an ArraySchema.
     * Anything else -- invalid JSON, the wrong JSON type, a parameter the
     * schema types as anything but an object or array -- is passed through
     * unchanged, so it fails exactly as it did before. A handler that
     * declares the parameter as `string` gets the string: it asked for one.
     */
    protected function decodeJsonArgument(string $name, mixed $value, ?\ReflectionType $type): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $schema = $this->parameters[$name] ?? null;
        $wantsObject = $schema instanceof ObjectSchema;
        $wantsList = $schema instanceof ArraySchema;

        if ((! $wantsObject && ! $wantsList) || $this->acceptsString($type)) {
            return $value;
        }

        try {
            $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $value;
        }

        if ($wantsObject && ! $decoded instanceof stdClass) {
            return $value;
        }

        if ($wantsList && (! is_array($decoded) || ! array_is_list($decoded))) {
            return $value;
        }

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    protected function acceptsString(?\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return $type->getName() === 'string';
        }

        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof \ReflectionNamedType && $member->getName() === 'string') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The value as one of the declared types holds it, saying the same.
     *
     * @throws TypeError when none of them can
     */
    protected function exactValue(string $name, mixed $value, ?\ReflectionType $type): mixed
    {
        if (! $type instanceof \ReflectionType || ! is_scalar($value)) {
            return $value;
        }

        $declared = explode('|', ltrim((string) $type, '?'));
        $fits = fn (mixed $value): bool => ! is_scalar($value) || array_intersect($declared, ['mixed', 'callable', get_debug_type($value), $value === true ? 'true' : ($value === false ? 'false' : '')]) !== [];
        $types = [$type];

        if ($type instanceof \ReflectionUnionType) {
            if ($fits($value)) {
                return $value;
            }

            // The order in which PHP tries the types of a union.
            $types = collect($type->getTypes())->sortBy(fn (\ReflectionType $one): int => ['int' => 0, 'float' => 1, 'string' => 2, 'bool' => 3][(string) $one] ?? 4);
        }

        foreach ($types as $one) {
            $held = $one instanceof \ReflectionNamedType ? $this->coerceValue($value, $one) : $value;

            if ($fits($held)) {
                return $held;
            }
        }

        throw new TypeError(sprintf('Argument $%s must be of type %s, %s given', $name, $type, get_debug_type($value)));
    }

    /** The value in this type where it says the same there, otherwise as it is. */
    protected function coerceValue(mixed $value, \ReflectionNamedType $type): mixed
    {
        $typeName = $type->getName();

        if (is_a($typeName, \BackedEnum::class, true)) {
            $backingType = (new \ReflectionEnum($typeName))->getBackingType();

            $candidate = $backingType instanceof \ReflectionNamedType && $backingType->getName() === 'int'
                ? self::wholeNumber($value)
                : (is_string($value) ? $value : null);

            return $candidate === null ? $value : ($typeName::tryFrom($candidate) ?? $value);
        }

        if (! is_scalar($value)) {
            return $value;
        }

        // As the call writes it: a cast can leave digits of a float out.
        $text = is_float($value) && (float) (string) $value !== $value ? self::everyDigit($value) : (string) $value;

        return match ($typeName) {
            'int' => self::wholeNumber($value) ?? $value,
            'float' => is_numeric($value) && self::floatHolds($text) ? (float) $value : $value,
            'string' => is_bool($value) ? $value : $text,
            'bool' => filter_var($text, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            default => $value,
        };
    }

    /** Whether a float says the same as this number: not endless, not 0 for another number, and every digit of a whole one. */
    protected static function floatHolds(string $text): bool
    {
        $float = (float) $text;

        if ($float === 0.0 || ! is_finite($float)) {
            return $float === 0.0 && preg_match('/^[^e]*[1-9]/i', $text) !== 1;
        }

        return preg_match('/^\s*[+-]?0*(\d+)(\.0*)?\s*$/', $text, $whole) !== 1 || sprintf('%.0F', abs($float)) === $whole[1];
    }

    /** A float with every digit it needs to be read back as the same number. */
    protected static function everyDigit(float $value): string
    {
        return is_finite($value) ? strtoupper((string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION)) : (string) $value;
    }

    /** The whole number that a number or a text is, or null when it is none that an integer holds. */
    protected static function wholeNumber(mixed $value): ?int
    {
        $text = is_float($value) ? self::everyDigit($value) : $value;

        if (! is_string($text) || ! is_numeric($text)) {
            return is_int($value) ? $value : null;
        }

        // Read from the digits: a float in between could be another number.
        preg_match('/^\s*([+-]?)(\d*)\.?(\d*)(?:e([+-]?\d+))?\s*$/i', $text, $parts);
        $digits = ltrim($parts[2].$parts[3], '0');
        $short = rtrim($digits, '0');
        $zeros = (int) ($parts[4] ?? 0) - strlen($parts[3]) + strlen($digits) - strlen($short);
        $number = $short === '' ? 0 : ($zeros < 0 || $zeros > 18 ? false : filter_var($parts[1].$short.str_repeat('0', $zeros), FILTER_VALIDATE_INT));

        return is_int($number) ? $number : null;
    }

    /**
     * Resolve the callable handler for this tool.
     *
     * Priority: explicit $fn > invokable subclass (__invoke) > error.
     * Also unwraps SerializableClosure wrappers that break named arguments.
     */
    protected function resolveHandler(): callable
    {
        if ($this->clientExecuted) {
            throw new PrismException("Tool [{$this->name}] is client-executed and has no server handler.");
        }

        $fn = $this->fn;

        if ($fn === null && method_exists($this, '__invoke')) {
            $fn = $this;
        }

        if ($fn === null) {
            throw new PrismException("Tool handler not defined for tool: {$this->name}");
        }

        // After ProcessDriver deserialization, $fn may become a
        // SerializableClosure\Serializers\Native whose __invoke doesn't
        // forward PHP 8 named arguments. Unwrap via getClosure() to
        // recover the real Closure so named-arg spreading works.
        if (is_object($fn) && method_exists($fn, 'getClosure')) {
            return $fn->getClosure();
        }

        return $fn;
    }

    protected function shouldHandleErrors(): bool
    {
        return $this->failedHandler !== false;
    }

    protected function hasCustomErrorHandler(): bool
    {
        return $this->failedHandler instanceof Closure;
    }

    protected function shouldUseDefaultErrorHandling(): bool
    {
        return $this->shouldHandleErrors() && ! $this->hasCustomErrorHandler();
    }

    /**
     * @param  array<int|string,mixed>  $providedParams
     */
    protected function getDefaultFailedMessage(Throwable $e, array $providedParams): string
    {
        $errorType = $this->classifyToolError($e);

        return match ($errorType) {
            'validation' => $this->formatValidationError($e, $providedParams),
            'runtime' => $this->formatRuntimeError($e),
            default => $this->formatRuntimeError($e),
        };
    }

    protected function classifyToolError(Throwable $e): string
    {
        $isValidationError = $e instanceof TypeError
            || ($e instanceof Error && str_contains($e->getMessage(), 'Unknown named parameter'));

        return $isValidationError ? 'validation' : 'runtime';
    }

    /**
     * @param  array<int|string,mixed>  $providedParams
     */
    protected function formatValidationError(Throwable $e, array $providedParams): string
    {
        $errorType = $this->determineValidationErrorType($e);
        $expectedParams = $this->formatExpectedParameters();
        $receivedParams = $this->formatReceivedParameters($providedParams);

        return sprintf(
            'Parameter validation error: %s. Expected: [%s]. Received: %s. Please provide correct parameter types and names.',
            $errorType,
            $expectedParams,
            $receivedParams
        );
    }

    protected function formatRuntimeError(Throwable $e): string
    {
        return sprintf(
            'Tool execution error: %s. This error occurred during tool execution, not due to invalid parameters.',
            $e->getMessage()
        );
    }

    protected function determineValidationErrorType(Throwable $e): string
    {
        return match (true) {
            $e instanceof ArgumentCountError => 'Missing required parameters',
            $e instanceof TypeError && str_contains($e->getMessage(), 'must be of type') => 'Type mismatch',
            str_contains($e->getMessage(), 'Unknown named parameter') => 'Unknown parameters',
            default => 'Invalid parameters',
        };
    }

    protected function formatExpectedParameters(): string
    {
        return collect($this->parameters)
            ->map(fn (Schema $param): string => sprintf(
                '%s (%s%s)',
                $param->name(),
                class_basename($param),
                in_array($param->name(), $this->requiredParameters) ? ', required' : ''
            ))
            ->join(', ');
    }

    /**
     * @param  array<int|string,mixed>  $providedParams
     */
    protected function formatReceivedParameters(array $providedParams): string
    {
        return json_encode($providedParams) ?: '{}';
    }

    /**
     * @param  array<int|string,mixed>  $args
     * @return array<int|string,mixed>
     */
    protected function extractProvidedParams(array $args): array
    {
        // If args is already an associative array (from tool calls), return as is
        if (! array_is_list($args)) {
            return $args;
        }

        // Otherwise map positional args to parameter names
        $paramNames = array_keys($this->parameters);
        $result = [];

        foreach ($args as $index => $value) {
            if (isset($paramNames[$index])) {
                $result[$paramNames[$index]] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<int|string,mixed>  $args
     *
     * @throws PrismException|Throwable
     */
    protected function handleToolException(Throwable $e, array $args): string|ToolError
    {
        if ($this->hasCustomErrorHandler()) {
            $providedParams = $this->extractProvidedParams($args);

            /** @var Closure(Throwable,array<int|string,mixed>):string $handler */
            $handler = $this->failedHandler;

            return new ToolError($handler($e, $providedParams));
        }

        if (! $this->shouldHandleErrors()) {
            $this->throwMappedException($e);
        }

        if ($this->shouldUseDefaultErrorHandling()) {
            $providedParams = $this->extractProvidedParams($args);

            return new ToolError(ToolErrorHandler::message($e, $this, $providedParams)
                ?? $this->getDefaultFailedMessage($e, $providedParams));
        }

        throw $e;
    }

    /**
     * @throws PrismException|Throwable
     */
    protected function throwMappedException(Throwable $e): never
    {
        if ($e instanceof TypeError || $e instanceof InvalidArgumentException) {
            throw PrismException::invalidParameterInTool($this->name, $e);
        }

        if ($e::class === Error::class && ! str_starts_with($e->getMessage(), 'Unknown named parameter')) {
            throw $e;
        }

        if (str_starts_with($e->getMessage(), 'Unknown named parameter')) {
            throw PrismException::invalidParameterInTool($this->name, $e);
        }

        throw $e;
    }
}
