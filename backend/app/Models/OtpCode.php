<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One login code sent by SMS (stage 9-4). Only OtpService creates and reads these rows;
 * the code itself is never stored, only its keyed hash.
 *
 * @property int $id
 * @property string $phone
 * @property string $code_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class OtpCode extends Model
{
    use MassPrunable;

    protected $guarded = ['*'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /** Phone numbers and IPs are not kept longer than the limits need them. */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(max(2, (int) config('otp.keep_days'))));
    }
}
