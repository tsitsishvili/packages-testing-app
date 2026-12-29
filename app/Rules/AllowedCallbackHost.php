<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts a URL only when its host is one this deployment lets order callbacks
 * reach (`services.order_events.callback_hosts`).
 *
 * A callback URL is supplied by the API caller and then requested by the
 * server, so an unrestricted value would let any authenticated user aim
 * server-side requests at internal hosts. An empty allow-list rejects every
 * URL, and credentials in the URL are refused so the host that is checked is
 * unambiguously the host that is called.
 */
class AllowedCallbackHost implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        $hasCredentials = is_array($parts) && (isset($parts['user']) || isset($parts['pass']));

        $allowedHosts = array_map(
            strtolower(...),
            (array) config('services.order_events.callback_hosts', []),
        );

        if ($host === null || $hasCredentials || ! in_array(strtolower($host), $allowedHosts, true)) {
            $fail('The :attribute host is not an allowed callback destination.');
        }
    }
}
