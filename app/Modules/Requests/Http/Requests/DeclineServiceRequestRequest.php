<?php

namespace App\Modules\Requests\Http\Requests;

/**
 * Declining a service request needs a short reason the customer sees (REQ02).
 */
class DeclineServiceRequestRequest extends ServiceRequestActionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:5', 'max:300'],
        ];
    }
}
