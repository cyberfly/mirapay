<?php

namespace App\Reports;

use App\Enums\OrderStatus;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Sales reporting. Revenue basis: paid_at, summing orders.total
 * (after discount, including shipping) for Paid/Shipped orders.
 * Customers are identified by email.
 */
class Reports
{
    public const GROUPS = ['day', 'week', 'month'];

    /**
     * @return Builder<Order>
     */
    public function sales(ReportRange $range): Builder
    {
        return Order::query()
            ->revenue()
            ->whereBetween('paid_at', [$range->from, $range->to]);
    }

    public static function group(?string $group): string
    {
        return in_array($group, self::GROUPS, true) ? $group : 'day';
    }

    /**
     * @return list<array{period: string, revenue: int, orders: int, average: int}>
     */
    public function salesByPeriod(ReportRange $range, string $group = 'day'): array
    {
        $daily = $this->sales($range)
            ->selectRaw('date(paid_at) as day, sum(total) as revenue, count(*) as orders')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $buckets = [];

        foreach ($daily as $row) {
            $date = Carbon::parse($row->day);
            $key = match ($group) {
                'week' => $date->copy()->startOfWeek()->toDateString(),
                'month' => $date->format('Y-m'),
                default => $date->toDateString(),
            };

            $buckets[$key] ??= ['period' => $key, 'revenue' => 0, 'orders' => 0];
            $buckets[$key]['revenue'] += (int) $row->revenue;
            $buckets[$key]['orders'] += (int) $row->orders;
        }

        return array_values(array_map(
            fn (array $bucket) => [...$bucket, 'average' => intdiv($bucket['revenue'], $bucket['orders'])],
            $buckets,
        ));
    }

    /**
     * @return array{revenue: int, orders: int, average: int}
     */
    public function salesSummary(ReportRange $range): array
    {
        $row = $this->sales($range)->selectRaw('coalesce(sum(total), 0) as revenue, count(*) as orders')->first();
        $revenue = (int) $row->revenue;
        $orders = (int) $row->orders;

        return ['revenue' => $revenue, 'orders' => $orders, 'average' => $orders > 0 ? intdiv($revenue, $orders) : 0];
    }

    /**
     * @return Collection<int, array{product: string, category: string, quantity: int, revenue: int}>
     */
    public function products(ReportRange $range): Collection
    {
        $rows = $this->sales($range)
            ->selectRaw('product_id, sum(quantity) as quantity, sum(total) as revenue')
            ->groupBy('product_id')
            ->get();

        $products = Product::with('category')->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'product' => $products[$row->product_id]->name ?? '-',
            'category' => $products[$row->product_id]->category->name ?? 'Tiada kategori',
            'quantity' => (int) $row->quantity,
            'revenue' => (int) $row->revenue,
        ])->sortBy([['quantity', 'desc'], ['revenue', 'desc']])->values();
    }

    /**
     * @return Collection<int, array{category: string, quantity: int, revenue: int}>
     */
    public function categories(ReportRange $range, ?Collection $products = null): Collection
    {
        return ($products ?? $this->products($range))
            ->groupBy('category')
            ->map(fn ($items, $category) => [
                'category' => $category,
                'quantity' => $items->sum('quantity'),
                'revenue' => $items->sum('revenue'),
            ])
            ->sortByDesc('revenue')
            ->values();
    }

    /**
     * @return Collection<int, array{code: string, uses: int, discount: int, revenue: int}>
     */
    public function coupons(ReportRange $range): Collection
    {
        $rows = $this->sales($range)
            ->whereNotNull('coupon_id')
            ->selectRaw('coupon_id, max(coupon_code) as code, count(*) as uses, sum(discount) as discount, sum(total) as revenue')
            ->groupBy('coupon_id')
            ->orderByDesc('uses')
            ->get();

        return $rows->map(fn ($row) => [
            'code' => $row->code,
            'uses' => (int) $row->uses,
            'discount' => (int) $row->discount,
            'revenue' => (int) $row->revenue,
        ]);
    }

    /**
     * @return array{new_customers: int, customers: int, repeat_customers: int, repeat_rate: float, top: Collection<int, array{name: string, email: string, orders: int, spend: int}>}
     */
    public function customers(ReportRange $range, int $limit = 10): array
    {
        $inRange = $this->customerRows($range);

        $lifetime = Order::query()
            ->revenue()
            ->where('paid_at', '<=', $range->to)
            ->whereIn('email', $inRange->pluck('email'))
            ->selectRaw('email, min(paid_at) as first_paid, count(*) as lifetime')
            ->groupBy('email')
            ->get();

        $new = $lifetime->filter(fn ($row) => Carbon::parse($row->first_paid)->gte($range->from))->count();
        $repeat = $lifetime->filter(fn ($row) => (int) $row->lifetime > 1)->count();
        $customers = $inRange->count();

        return [
            'new_customers' => $new,
            'customers' => $customers,
            'repeat_customers' => $repeat,
            'repeat_rate' => $customers > 0 ? round($repeat / $customers * 100, 1) : 0.0,
            'top' => $inRange->take($limit)->values(),
        ];
    }

    /**
     * Every customer who bought in range, biggest spender first.
     *
     * @return Collection<int, array{name: string, email: string, orders: int, spend: int}>
     */
    public function customerRows(ReportRange $range): Collection
    {
        return $this->sales($range)
            ->selectRaw('email, max(customer_name) as name, count(*) as orders, sum(total) as spend')
            ->groupBy('email')
            ->orderByDesc('spend')
            ->get()
            ->map(fn ($row) => [
                'name' => $row->name,
                'email' => $row->email,
                'orders' => (int) $row->orders,
                'spend' => (int) $row->spend,
            ]);
    }

    /**
     * Status breakdown by order creation date.
     *
     * @return list<array{status: OrderStatus, orders: int, total: int}>
     */
    public function statuses(ReportRange $range): array
    {
        $rows = Order::query()
            ->whereBetween('created_at', [$range->from, $range->to])
            ->selectRaw('status, count(*) as orders, sum(total) as total')
            ->groupBy('status')
            ->get()
            ->keyBy(fn ($row) => $row->status->value);

        return array_map(fn (OrderStatus $status) => [
            'status' => $status,
            'orders' => (int) ($rows[$status->value]->orders ?? 0),
            'total' => (int) ($rows[$status->value]->total ?? 0),
        ], OrderStatus::cases());
    }

    /**
     * @param  list<array{period: string, revenue: int, orders: int, average: int}>  $rows  Output of salesByPeriod().
     * @return array{labels: list<string>, values: list<float>}
     */
    public function series(array $rows): array
    {
        return [
            'labels' => array_column($rows, 'period'),
            'values' => array_map(fn ($row) => $row['revenue'] / 100, $rows),
        ];
    }
}
