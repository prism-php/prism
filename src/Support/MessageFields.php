<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * @internal A message's own data, as a provider mapping passes it on: never a
 * key that names a field the mapping writes itself, in any spelling.
 */
class MessageFields
{
    /**
     * The keys that decide what a message is, or which call it answers, on
     * the APIs Prism maps to. A message's own data never sets one of them,
     * whether or not the mapping writes it.
     */
    public const RESERVED = ['role', 'content', 'type', 'tool_calls', 'tool_call_id'];

    /**
     * The keys that name a call, what it is given or what it returned. A user
     * message's own attributes never set one of them either.
     */
    public const OF_A_CALL = ['call_id', 'tool_use_id', 'function', 'arguments', 'input', 'output'];

    /**
     * The C0 and C1 controls and DEL, the characters that change the direction
     * text is shown in, and the line and paragraph separators.
     */
    public const CONTROLS = '\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}';

    /**
     * Whether a key of `$data` holds one of CONTROLS, or is one of `$fields`
     * only to a reader: without the characters that show as nothing, the
     * spaces at its ends and look-alike letters of another case. A field in
     * plain letters, in any casing, is not disguised. A key that is not valid
     * UTF-8 is left to the writing of the request, which refuses it.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $fields  lower case
     */
    public static function disguises(array $data, array $fields): bool
    {
        foreach (array_keys($data) as $key) {
            if (! is_string($key)) {
                continue;
            }

            if (! mb_check_encoding($key, 'UTF-8')) {
                continue;
            }

            if (preg_match('/['.self::CONTROLS.']/u', $key) === 1) {
                return true;
            }

            $read = (string) preg_replace('/(?!\p{Z})['.ToolCallIdText::ENDS.']/u', '', $key);
            $read = (string) preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $read);
            $read = mb_convert_case($read, MB_CASE_FOLD_SIMPLE, 'UTF-8');

            if (in_array($read, $fields, true) && ! in_array(strtolower($key), $fields, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<array-key>  $owned  the fields the mapping writes; the reserved keys are always added
     * @return array<array-key, mixed>
     */
    public static function without(array $data, array $owned): array
    {
        return array_filter(
            $data,
            fn (int|string $key): bool => ! is_string($key) || ! in_array(strtolower($key), array_map(fn (int|string $field): string => strtolower((string) $field), [...$owned, ...self::RESERVED]), true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Whether `$data` lacks one of `$fields`, or holds nothing (null) there,
     * and has a key that differs from it only in case, spaces, separators or
     * characters outside ASCII.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $fields
     */
    public static function hidesField(array $data, array $fields): bool
    {
        $missing = array_map(self::plain(...), array_filter($fields, fn (string $field): bool => ! isset($data[$field])));

        foreach ($missing === [] ? [] : array_keys($data) as $key) {
            if (is_string($key) && ! in_array($key, $fields, true) && in_array(self::plain($key), $missing, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$value` is one of `$words` in another spelling, or has a
     * character outside printable ASCII. A word that is really unknown is not.
     *
     * @param  list<string>  $words
     */
    public static function misspells(mixed $value, array $words): bool
    {
        return is_string($value) && ! in_array($value, $words, true)
            && (preg_match('/[^\x20-\x7E]/', $value) === 1 || in_array(self::plain($value), array_map(self::plain(...), $words), true));
    }

    /**
     * Whether a key of `$data` has a character outside printable ASCII: it can
     * look like a field and be none.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function hasForeignKey(array $data): bool
    {
        foreach (array_keys($data) as $key) {
            if (is_string($key) && preg_match('/[^\x20-\x7E]/', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$data` spells one of `$fields` a second way: a key that is the
     * field in another casing.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $fields  lower case
     */
    public static function respells(array $data, array $fields): bool
    {
        foreach (array_keys($data) as $key) {
            if (is_string($key) && $key !== strtolower($key) && in_array(strtolower($key), $fields, true)) {
                return true;
            }
        }

        return false;
    }

    protected static function plain(string $word): string
    {
        return strtolower((string) preg_replace('/[^\x21-\x7E]|[_.-]/', '', $word));
    }
}
