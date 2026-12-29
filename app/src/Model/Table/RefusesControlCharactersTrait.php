<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Validation\Validator;

/**
 * Text fields refuse control characters and bytes that are not UTF-8, as a field error.
 *
 * PostgreSQL itself refuses only NUL (which the PDO driver would cut the value at) and invalid encoding. The other
 * control characters (bell, tab, line breaks, ...) are refused by choice, by the application only: the database
 * accepts them from any other writer.
 *
 * The rule is `noControl`; the controllers translate it for the forms.
 */
trait RefusesControlCharactersTrait
{
    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @param list<string> $fields Text fields.
     * @param bool $multiline Whether the fields hold several lines, so line breaks (CR, LF) and tabs are accepted.
     * @return void
     */
    private function refuseControlCharacters(Validator $validator, array $fields, bool $multiline = false): void
    {
        $pattern = $multiline ? '/(?![\t\r\n])\p{Cc}/u' : '/\p{Cc}/u';
        foreach ($fields as $field) {
            $validator->add($field, 'noControl', [
                'rule' => fn(mixed $value): bool => !is_string($value)
                    || (mb_check_encoding($value, 'UTF-8') && preg_match($pattern, $value) !== 1),
                'message' => 'The value contains characters that are not allowed.',
            ]);
        }
    }
}
