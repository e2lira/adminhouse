<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Validation\Validator;

/**
 * Text that the database would refuse or that does not belong in it: a control character (NUL, bell, a line break) or
 * bytes that are not UTF-8 would be an error from the database, not a field error.
 *
 * The rule is `noControl`; the controllers translate it for the forms.
 */
trait RefusesControlCharactersTrait
{
    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @param list<string> $fields Text fields.
     * @param bool $multiline Whether the fields hold several lines, so line breaks (CR, LF) are accepted.
     * @return void
     */
    private function refuseControlCharacters(Validator $validator, array $fields, bool $multiline = false): void
    {
        $pattern = $multiline ? '/(?![\r\n])\p{Cc}/u' : '/\p{Cc}/u';
        foreach ($fields as $field) {
            $validator->add($field, 'noControl', [
                'rule' => fn(mixed $value): bool => !is_string($value)
                    || (mb_check_encoding($value, 'UTF-8') && preg_match($pattern, $value) !== 1),
                'message' => 'The value contains characters that are not allowed.',
            ]);
        }
    }
}
