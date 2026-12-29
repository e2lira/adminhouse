<?php
declare(strict_types=1);

namespace App\Database;

/**
 * Makes free text safe to send as a query parameter, for input that is looked up or recorded rather than validated.
 *
 * PostgreSQL answers bytes that are not UTF-8 with an error, and the PDO driver cuts a parameter at its first NUL
 * byte, which would turn `name\0anything` into `name`. Each becomes U+FFFD, which no name created by the application
 * holds, so the text never turns into the name of a user.
 */
final class StorableText
{
    /**
     * @param string $text Text as submitted.
     * @return string Valid UTF-8 without NUL bytes; unchanged when it already was.
     */
    public static function clean(string $text): string
    {
        // `mb_scrub` follows mbstring.substitute_character, and with `none` it would delete the bytes.
        $before = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return str_replace("\0", "\u{FFFD}", mb_scrub($text, 'UTF-8'));
        } finally {
            mb_substitute_character($before);
        }
    }
}
