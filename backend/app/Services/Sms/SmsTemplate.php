<?php

namespace App\Services\Sms;

/** The messages the shop sends. Each has its own approved template at the SMS provider (config/sms.php). */
enum SmsTemplate: string
{
    case Login = 'login';
    case Order = 'order';
    case AdminOrder = 'admin_order';
}
