<?php

namespace App\Services\Reports;

use App\Enums\ShippingMethod;
use App\Models\Order;
use App\Support\Formatting\PersianDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What a report covers: whole days by the order's date (Tehran time, as orders are stored), a
 * status and a shipping method. Null means no limit. Dates given the wrong way round are swapped.
 */
final readonly class ReportFilters
{
    public ?Carbon $from;

    public ?Carbon $until;

    public function __construct(
        ?Carbon $from = null,
        ?Carbon $until = null,
        public ?ReportStatus $status = null,
        public ?ShippingMethod $shipping = null,
    ) {
        if ($from !== null && $until !== null && $from->gt($until)) {
            [$from, $until] = [$until, $from];
        }

        $this->from = $from?->copy()->startOfDay();
        $this->until = $until?->copy()->endOfDay();
    }

    /**
     * From the page or a download link: {from, until: Y-m-d, status, shipping}. A value that is
     * not one of ours is ignored.
     *
     * @param  array<array-key, mixed>|null  $values
     */
    public static function fromArray(?array $values): self
    {
        $text = fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
        $day = fn (string $value): ?Carbon => Carbon::hasFormat($value, 'Y-m-d')
            ? Carbon::createFromFormat('!Y-m-d', $value, PersianDate::TIMEZONE) : null;

        return new self(
            $day($text('from')),
            $day($text('until')),
            ReportStatus::tryFrom($text('status')),
            ShippingMethod::tryFrom($text('shipping')),
        );
    }

    /**
     * @return array<string, string> only what is set, so it also makes a short download link
     */
    public function toArray(): array
    {
        return array_filter([
            'from' => $this->from?->format('Y-m-d'),
            'until' => $this->until?->format('Y-m-d'),
            'status' => $this->status?->value,
            'shipping' => $this->shipping?->value,
        ]);
    }

    /** @return Builder<Order> */
    public function orders(): Builder
    {
        return Order::query()
            ->when($this->from, fn (Builder $query, Carbon $from) => $query->where('placed_at', '>=', $from))
            ->when($this->until, fn (Builder $query, Carbon $until) => $query->where('placed_at', '<=', $until))
            ->when($this->status, fn (Builder $query, ReportStatus $status) => $status->apply($query))
            ->when($this->shipping, fn (Builder $query, ShippingMethod $method) => $query->where('shipping_method', $method->value));
    }

    /** از ۱۴۰۵/۰۹/۰۸ تا ۱۴۰۵/۱۰/۰۸ */
    public function rangeText(): string
    {
        return match (true) {
            $this->from === null && $this->until === null => 'کل زمان‌ها',
            $this->from === null => 'تا '.PersianDate::short($this->until, false),
            $this->until === null => 'از '.PersianDate::short($this->from, false),
            $this->from->isSameDay($this->until) => PersianDate::short($this->from, false),
            default => 'از '.PersianDate::short($this->from, false).' تا '.PersianDate::short($this->until, false),
        };
    }
}
