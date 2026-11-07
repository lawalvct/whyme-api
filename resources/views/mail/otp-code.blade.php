<x-mail::message>
# {{ __('email.otp_heading') }}

{{ $intro }}

<x-mail::panel>
<span style="font-size: 28px; font-weight: 700; letter-spacing: 6px;">{{ $code }}</span>
</x-mail::panel>

{{ __('email.otp_expiry', ['minutes' => $minutes]) }}

{{ __('email.not_you') }}

{{ __('email.sign_off') }}
</x-mail::message>
