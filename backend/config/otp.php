<?php

return [

    /*
    | Customer login codes (stage 9, decisions 3 and 4). Every limit can be changed in .env.
    |
    | A code is six digits, valid for ttl_seconds, voided after max_attempts wrong tries
    | and by the next code sent to the same number. A new code can be asked for
    | resend_seconds after the last one.
    |
    | The send limits are counted from the otp_codes table (rolling windows), so they hold
    | across cache clears and count real messages only. The per-IP limits are request
    | throttles on the API (stage 9-5).
    */

    'ttl_seconds' => (int) env('OTP_TTL_SECONDS', 120),
    'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
    'resend_seconds' => (int) env('OTP_RESEND_SECONDS', 60),

    'per_phone_hourly' => (int) env('OTP_PER_PHONE_HOURLY', 5),
    'per_phone_daily' => (int) env('OTP_PER_PHONE_DAILY', 10),
    'global_daily' => (int) env('OTP_GLOBAL_DAILY', 500),

    'send_per_ip_hourly' => (int) env('OTP_SEND_PER_IP_HOURLY', 10),
    'verify_per_ip_minute' => (int) env('OTP_VERIFY_PER_IP_MINUTE', 10),

    // Old codes (phone numbers and IPs) are deleted after this many days (model:prune).
    'keep_days' => (int) env('OTP_KEEP_DAYS', 7),

];
