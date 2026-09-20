<?php

declare(strict_types=1);

namespace App\Http\Requests\Notification;

use Illuminate\Foundation\Http\FormRequest;

final class RegisterPushToken extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /*
             * 512 matches the column. FCM tokens are currently around 163
             * characters, but Google has never published a maximum, so the
             * rule is a sanity bound rather than a format check — validating
             * the shape would break the day they change it.
             */
            'token' => ['required', 'string', 'max:512'],

            /*
             * Optional, because `X-Device-Type` already carries it on every
             * request. Sent explicitly by the web client, which registers a
             * token for a browser rather than for the request it is on.
             */
            'device_type' => ['nullable', 'string', 'in:android,ios,web'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
