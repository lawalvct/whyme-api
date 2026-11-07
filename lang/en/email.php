<?php

// Transactional email text. Igbo versions go in lang/ig/email.php; missing keys fall back to English.

return [
    'otp_subject' => 'Your WHY ME code is :code',
    'otp_heading' => 'Your WHY ME code',
    'otp_intro_register' => 'Use this code to confirm your email and finish creating your WHY ME account.',
    'otp_intro_new_device' => 'Use this code to sign in to WHY ME on a new phone or browser.',
    'otp_intro_reset_password' => 'Use this code to reset your WHY ME password.',
    'otp_intro_verify_phone' => 'Use this code to confirm your phone number on WHY ME.',
    'otp_expiry' => 'It expires in :minutes minutes. Never share this code with anyone, including WHY ME staff.',
    'not_you' => "If you didn't ask for this, you can ignore this email. Nothing changes on your account.",
    'sign_off' => 'The WHY ME team',

    'already_registered_subject' => 'You already have a WHY ME account',
    'already_registered_body' => 'Someone tried to create a WHY ME account with this email and a phone number that already has an account. If that was you, sign in instead, or use "Forgot password" to reset your password.',
    'email_in_use_subject' => 'This email is already on WHY ME',
    'email_in_use_body' => 'Someone tried to create a new WHY ME account with this email address, but it already belongs to an account. If that was you, sign in instead.',
];
