<?php

namespace App\Services\Payments;

use RuntimeException;

/** The gateway refused the request or could not be reached. The message is for logs only. */
class PaymentGatewayException extends RuntimeException {}
