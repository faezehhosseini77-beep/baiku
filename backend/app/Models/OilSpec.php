<?php

namespace App\Models;

use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use Database\Factories\OilSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['product_id', 'engine_type', 'viscosity', 'api_grade', 'jaso_grade', 'base_type'])]
class OilSpec extends Model
{
    /** @use HasFactory<OilSpecFactory> */
    use HasFactory;

    protected $primaryKey = 'product_id';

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
            'engine_type' => OilEngineType::class,
            'base_type' => OilBaseType::class,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
