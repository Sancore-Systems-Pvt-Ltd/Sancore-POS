<?php

namespace App\Shared\Support;

/**
 * FR-ADM-04 / NFR-09: audit details never carry credentials. Keys that look like secrets are
 * replaced before an event is written and again before one is displayed.
 */
final class AuditRedactor
{
    private const SECRET_KEY = '/(password|passcode|secret|token|api[_-]?key|remember|otp|two[_-]?factor|recovery[_-]?code|credential|\bpin\b)/i';

    public static function clean(array $details): array
    {
        $clean = [];
        foreach ($details as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $clean[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $clean[$key] = self::clean($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    public static function encode(array $details): string
    {
        return json_encode(self::clean($details), JSON_THROW_ON_ERROR);
    }
}
