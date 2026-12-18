<?php

namespace App\Models;

use Database\Factories\OilVariantSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['variant_id', 'volume_ml'])]
class OilVariantSpec extends Model
{
    /** @use HasFactory<OilVariantSpecFactory> */
    use HasFactory;

    protected $primaryKey = 'variant_id';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'volume_ml' => 'integer',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * The opposite of displayVolume(): "1L" -> 1000, "1.3L" -> 1300; null when not in that format.
     */
    public static function parseVolume(string $volume): ?int
    {
        if (! preg_match('/^(\d+(?:\.\d+)?)L$/i', trim($volume), $match)) {
            return null;
        }

        return (int) round(((float) $match[1]) * 1000);
    }

    /**
     * Volume as shown in the store: 1000 -> "1L", 1300 -> "1.3L", 4000 -> "4L".
     */
    public function displayVolume(): string
    {
        return rtrim(rtrim(number_format($this->volume_ml / 1000, 3, '.', ''), '0'), '.').'L';
    }
}
