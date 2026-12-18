<?php

namespace App\Models;

use App\Enums\TirePosition;
use App\Enums\TubeType;
use Database\Factories\TireSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'variant_id',
    'size',
    'width',
    'aspect_ratio',
    'rim_diameter',
    'position',
    'tube_type',
    'load_index',
    'speed_rating',
])]
class TireSpec extends Model
{
    /** @use HasFactory<TireSpecFactory> */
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
            'width' => 'decimal:2',
            'aspect_ratio' => 'integer',
            'rim_diameter' => 'integer',
            'position' => TirePosition::class,
            'tube_type' => TubeType::class,
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * Inch sizes (e.g. 2.75-17) have no separate aspect ratio.
     */
    public function isInchSize(): bool
    {
        return $this->aspect_ratio === null;
    }

    /**
     * Width as printed on the tire: "90" for metric, "2.75" or "3.00" for inch sizes.
     */
    public function displayWidth(): string
    {
        return $this->isInchSize()
            ? number_format((float) $this->width, 2, '.', '')
            : (string) (int) round((float) $this->width);
    }
}
