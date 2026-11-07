<?php

namespace App\Modules\Identity\Http\Requests;

/**
 * First and last name are separate, so the header can greet people by first
 * name and buyers see "First L." for sellers without a page.
 */
final class NameRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'first_name' => [$presence, 'string', 'min:1', 'max:60'],
            'last_name' => [$presence, 'string', 'min:1', 'max:60'],
        ];
    }
}
