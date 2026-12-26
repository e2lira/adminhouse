<?php
declare(strict_types=1);

namespace App\Database;

/**
 * Makes free text safe to send as a query parameter, for input that is looked up or recorded rather than validated.
 *
 * PostgreSQL answers bytes that are not UTF-8 with an error, and the PDO driver cuts a parameter at its first NUL
 * byte, which would turn `name\0anything` into `name`. Both are replaced, so the text never equals a stored name.
 */
final class StorableText
{
    /**
     * @param string $text Text as submitted.
     * @return string Valid UTF-8 without NUL bytes; unchanged when it already was.
     */
    public static function clean(string $text): string
    {
        return str_replace("\0", "\u{FFFD}", mb_scrub($text, 'UTF-8'));
    }
}
