<?php

namespace App\Services\Reports;

use App\Enums\OrderPaymentState;
use App\Enums\OrderStatus;
use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Support\Formatting\PersianDate;
use App\Support\Profit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The numbers of the reports page, read-only. Sales, average and sold items count only orders
 * that are paid and not cancelled (OrderPaymentState::Paid); every number respects the filters.
 */
final class SalesReport
{
    /** Longer ranges are shown by month unless days are asked for. */
    public const DAILY_UP_TO = 92;

    /** An open or huge range is cut to the days that have sales. */
    private const MAX_EMPTY_DAYS = 731;

    public function __construct(private readonly ReportFilters $filters) {}

    /**
     * @return array{sales: int, shipping: int, paid: int, orders: int, cancelled: int, refund_due: int, average: int, items: int}
     */
    public function summary(): array
    {
        $cancelled = [OrderStatus::Cancelled->value];

        $row = $this->filters->orders()->toBase()
            ->selectRaw('COUNT(*) AS orders_count')
            ->selectRaw('COALESCE(SUM(status = ?), 0) AS cancelled', $cancelled)
            ->selectRaw('COALESCE(SUM(status = ? AND paid_at IS NOT NULL), 0) AS refund_due', $cancelled)
            ->first();
        $paid = $this->paidOrders()->toBase()
            ->selectRaw('COUNT(*) AS orders_count, COALESCE(SUM(grand_total), 0) AS sales, COALESCE(SUM(shipping_total), 0) AS shipping')
            ->first();

        return [
            'sales' => (int) $paid->sales,
            'shipping' => (int) $paid->shipping,
            'paid' => (int) $paid->orders_count,
            'orders' => (int) $row->orders_count,
            'cancelled' => (int) $row->cancelled,
            'refund_due' => (int) $row->refund_due,
            'average' => $paid->orders_count > 0 ? (int) round($paid->sales / $paid->orders_count) : 0,
            'items' => (int) $this->soldItems()->sum('quantity'),
        ];
    }

    /**
     * Profit on the goods of paid orders, without shipping. Only orders whose every line has a
     * cost count; the others are reported as "unknown" instead of looking like pure profit.
     *
     * @return array{profit: Profit, orders: int, unknown: int}
     */
    public function profit(): array
    {
        $known = fn () => $this->paidOrders()->has('items')->whereDoesntHave('items', fn (Builder $items) => $items->whereNull('unit_cost'));

        $row = $known()->toBase()
            ->selectRaw('COUNT(*) AS orders_count, COALESCE(SUM(subtotal), 0) AS subtotal, COALESCE(SUM(discount_total), 0) AS discount')
            ->first();
        $orders = (int) $row->orders_count;
        $cost = (int) OrderItem::query()->whereIn('order_id', $known()->select('id'))->sum(DB::raw('unit_cost * quantity'));

        return [
            'profit' => new Profit((int) $row->subtotal - (int) $row->discount, $orders === 0 ? null : $cost),
            'orders' => $orders,
            'unknown' => $this->paidOrders()->count() - $orders,
        ];
    }

    /**
     * Sales per Persian day or month, with zeros for the days in between.
     *
     * @param  ?string  $unit  day, month, or null to choose by the length of the range
     * @return array{unit: string, labels: list<string>, sales: list<int>, orders: list<int>}
     */
    public function trend(?string $unit = null): array
    {
        $days = $this->paidOrders()->toBase()
            ->selectRaw('DATE(placed_at) AS day, SUM(grand_total) AS sales, COUNT(*) AS orders_count')
            ->groupBy('day')->orderBy('day')
            ->get()->keyBy('day');

        if ($days->isEmpty()) {
            return ['unit' => $unit ?? 'day', 'labels' => [], 'sales' => [], 'orders' => []];
        }

        $day = fn (string $value) => Carbon::createFromFormat('!Y-m-d', $value, PersianDate::TIMEZONE);
        [$first, $last] = [$day($days->keys()->first()), $day($days->keys()->last())];
        $start = $this->filters->from?->copy() ?? $first;
        $end = ($this->filters->until?->copy() ?? Carbon::now(PersianDate::TIMEZONE))->startOfDay()->max($last);
        if ($start->diffInDays($end) > self::MAX_EMPTY_DAYS) {
            [$start, $end] = [$first, $last];
        }

        $unit ??= $start->diffInDays($end) >= self::DAILY_UP_TO ? 'month' : 'day';

        $points = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $label = $unit === 'month' ? PersianDate::month($date) : PersianDate::short($date, false);
            $row = $days->get($date->format('Y-m-d'));
            $points[$label] ??= [0, 0];
            $points[$label][0] += (int) ($row->sales ?? 0);
            $points[$label][1] += (int) ($row->orders_count ?? 0);
        }

        return [
            'unit' => $unit,
            'labels' => array_keys($points),
            'sales' => array_column($points, 0),
            'orders' => array_column($points, 1),
        ];
    }

    /**
     * Products by sold quantity, all their variants together, under their current name. The
     * amount is what was paid for the goods, without shipping. The profit covers only the units
     * sold with a known cost (costed): its sales are theirs, not the whole total.
     *
     * @return list<array{id: int, name: string, quantity: int, total: int, costed: int, profit: Profit}>
     */
    public function topProducts(?int $limit = null): array
    {
        return $this->soldItems()->toBase()
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->selectRaw('products.id, products.name, SUM(order_items.quantity) AS quantity, SUM(order_items.line_total) AS total')
            ->selectRaw('SUM(IF(order_items.unit_cost IS NULL, 0, order_items.quantity)) AS costed')
            ->selectRaw('SUM(IF(order_items.unit_cost IS NULL, 0, order_items.line_total)) AS costed_total')
            ->selectRaw('SUM(order_items.unit_cost * order_items.quantity) AS cost')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('quantity')->orderByDesc('total')->orderBy('products.id')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get()
            ->map(fn (object $row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'quantity' => (int) $row->quantity,
                'total' => (int) $row->total,
                'costed' => (int) $row->costed,
                'profit' => new Profit((int) $row->costed_total, $row->cost === null ? null : (int) $row->cost),
            ])->all();
    }

    /**
     * Orders by zone (the same Tehran rule as checkout) and shipping method, each zone followed
     * by its total. Only rows with orders; «ثبت نشده» are orders from before shipping methods.
     *
     * @return list<array{zone: string, method: string, orders: int, paid: int, sales: int, is_total: bool}>
     */
    public function shipping(): array
    {
        $groups = [];
        $count = function (Builder $query, bool $paid) use (&$groups): void {
            $rows = $query->toBase()
                ->selectRaw('province, city, shipping_method, COUNT(*) AS orders_count, SUM(grand_total) AS sales')
                ->groupBy('province', 'city', 'shipping_method')
                ->get();

            foreach ($rows as $row) {
                $zone = ShippingZone::of($row->province, $row->city)->value;
                foreach ([$row->shipping_method ?? '', 'total'] as $key) {
                    $groups[$zone][$key] ??= ['orders' => 0, 'paid' => 0, 'sales' => 0];
                    $groups[$zone][$key][$paid ? 'paid' : 'orders'] += (int) $row->orders_count;
                    $groups[$zone][$key]['sales'] += $paid ? (int) $row->sales : 0;
                }
            }
        };
        $count($this->filters->orders(), false);
        $count($this->paidOrders(), true);

        $rows = [];
        foreach (ShippingZone::cases() as $zone) {
            $name = $zone === ShippingZone::Tehran ? 'شهر تهران' : 'شهرهای دیگر';
            foreach (ShippingMethod::cases() as $method) {
                if (isset($groups[$zone->value][$method->value])) {
                    $rows[] = ['zone' => $name, 'method' => self::methodName($method), ...$groups[$zone->value][$method->value], 'is_total' => false];
                }
            }
            if (isset($groups[$zone->value][''])) {
                $rows[] = ['zone' => $name, 'method' => 'ثبت نشده (سفارش قدیمی)', ...$groups[$zone->value][''], 'is_total' => false];
            }
            if (isset($groups[$zone->value])) {
                $rows[] = ['zone' => $name, 'method' => 'جمع '.$name, ...$groups[$zone->value]['total'], 'is_total' => true];
            }
        }

        return $rows;
    }

    /** «پیک فوری (پس‌کرایه)», as on the order. */
    public static function methodName(ShippingMethod $method): string
    {
        return $method->label().($method->isCollect() ? ' (پس‌کرایه)' : '');
    }

    /**
     * Variants on sale now that are sold out or nearly so, whatever the filters say.
     *
     * @return Builder<ProductVariant>
     */
    public static function lowStock(): Builder
    {
        return ProductVariant::query()
            ->with(['product', 'tireSpec'])
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $product) => $product->where('is_active', true))
            ->where('stock_quantity', '<=', (int) config('catalog.low_stock_threshold'));
    }

    /**
     * Every order of the filters, newest first, read in chunks.
     *
     * @return LazyCollection<int, Order>
     */
    public function ordersForExport(): LazyCollection
    {
        return $this->filters->orders()
            ->with('items')
            ->lazyByIdDesc(500);
    }

    /** @return Builder<Order> */
    private function paidOrders(): Builder
    {
        return OrderPaymentState::Paid->apply($this->filters->orders());
    }

    /** @return Builder<OrderItem> */
    private function soldItems(): Builder
    {
        return OrderItem::query()->whereIn('order_id', $this->paidOrders()->select('id'));
    }
}
