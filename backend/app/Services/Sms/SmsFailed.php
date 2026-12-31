<?php

namespace App\Services\Sms;

use RuntimeException;

/** The provider did not accept a message. The text is safe to log: no API key, number or code. */
final class SmsFailed extends RuntimeException {}
