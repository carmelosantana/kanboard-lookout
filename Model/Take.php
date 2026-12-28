<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Model;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/** Takes what somebody sent, cleaned, or says what is wrong with it. */
final class Take
{
    public static function whole(mixed $value, string $name): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value) && strlen($value) < 10)) {
            throw new InvalidArgumentException($name . ' is a whole number.');
        }

        return max(0, (int) $value);
    }

    /** One line without control characters. */
    public static function line(mixed $value, int $most, string $wrong): string
    {
        $line = is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)) : '';
        if ($line === '' || mb_strlen($line) > $most) {
            throw new InvalidArgumentException($wrong);
        }

        return $line;
    }

    public static function text(mixed $value, int $most, bool $mayBeEmpty = false): string
    {
        $text = is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r\n", "\n", $value))) : '';
        if ($text === '' && !$mayBeEmpty) {
            throw new InvalidArgumentException(e('Write something first.'));
        }
        if (mb_strlen($text) > $most) {
            throw new InvalidArgumentException(e('Keep it under %d characters.', $most));
        }

        return $text;
    }

    /** Seconds since 1970, or a time that names its zone. */
    public static function time(mixed $value, string $name): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) < 11)) {
            return (int) $value;
        }
        try {
            if (is_string($value) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:?\d\d)\z/', $value) === 1) {
                return (new DateTimeImmutable($value))->getTimestamp();
            }
        } catch (Throwable) { // the 31st of February
        }
        throw new InvalidArgumentException($name . ' is a time such as 2027-01-18T05:00:00Z.');
    }

    public static function iso(mixed $at): ?string
    {
        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $at);
    }
}
