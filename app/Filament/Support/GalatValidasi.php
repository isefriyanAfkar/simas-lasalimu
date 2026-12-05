<?php

namespace App\Filament\Support;

use Illuminate\Validation\ValidationException;

/**
 * Service validation errors use plain keys (nama, tanggal_mulai); a Filament
 * form expects them under its state path: 'data' on a Create or Edit page,
 * 'mountedActions.{n}.data' in an action modal.
 *
 * A repeater keys its items by uuid in the form, but hands the service a
 * list (Repeater::dehydrateItems, array_values), so the service reports an
 * item's error as "slot.1.mulai". untukRepeater turns that index back into
 * the item's key ("slot.<uuid>.mulai"), in the same order, before prefix;
 * otherwise the error sits on no field and nothing shows.
 */
final class GalatValidasi
{
    public static function prefix(ValidationException $exception, string $statePath): ValidationException
    {
        $errors = [];

        foreach ($exception->errors() as $field => $messages) {
            $errors["{$statePath}.{$field}"] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    /**
     * @param  string  $repeater  the repeater's field name, as the service names it ("slot")
     * @param  list<int|string>  $kunciItem  the item keys of the repeater's state in the form, in order
     */
    public static function untukRepeater(ValidationException $exception, string $repeater, array $kunciItem): ValidationException
    {
        $errors = [];
        $pola = '/^'.preg_quote($repeater, '/').'\.(\d+)(\..+)?$/';

        foreach ($exception->errors() as $field => $messages) {
            if (preg_match($pola, $field, $cocok) === 1 && array_key_exists((int) $cocok[1], $kunciItem)) {
                $field = $repeater.'.'.$kunciItem[(int) $cocok[1]].($cocok[2] ?? '');
            }

            $errors[$field] = $messages;
        }

        return ValidationException::withMessages($errors);
    }
}
