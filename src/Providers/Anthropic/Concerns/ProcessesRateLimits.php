<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Prism\Prism\ValueObjects\ProviderRateLimit;

trait ProcessesRateLimits
{
    /**
     * @return array<int, ProviderRateLimit>
     */
    protected function processRateLimits(Response $response): array
    {
        $rate_limits = [];

        foreach (array_change_key_case($response->getHeaders()) as $headerName => $headerValues) {
            if (Str::startsWith($headerName, 'anthropic-ratelimit-') === false) {
                continue;
            }

            $limit_name = Str::of($headerName)->after('anthropic-ratelimit-')->beforeLast('-')->toString();
            $field_name = Str::of($headerName)->afterLast('-')->toString();
            $rate_limits[$limit_name][$field_name] = $headerValues[0];
        }

        return array_values(Arr::map($rate_limits, fn ($fields, $limit_name): ProviderRateLimit => new ProviderRateLimit(
            name: $limit_name,
            limit: data_get($fields, 'limit') !== null
                ? (int) data_get($fields, 'limit')
                : null,
            remaining: data_get($fields, 'remaining') !== null
                ? (int) data_get($fields, 'remaining')
                : null,
            resetsAt: $this->parseResetsAt(data_get($fields, 'reset'))
        )));
    }

    /**
     * The reset time only describes the response, so one that can't be read is
     * null instead of an exception that loses the response.
     */
    protected function parseResetsAt(?string $resetsAt): ?Carbon
    {
        if ($resetsAt === null || $resetsAt === '') {
            return null;
        }

        try {
            return is_numeric($resetsAt)
                ? Carbon::createFromTimestamp((int) $resetsAt)
                : new Carbon($resetsAt);
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
