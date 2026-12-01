<?php

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Reports\ReportRange;
use App\Reports\Reports;
use Livewire\Livewire;

function reportRange(string $from = '2026-11-01', string $to = '2026-11-30'): ReportRange
{
    return ReportRange::make($from, $to);
}

it('forbids non-admins and guests', function () {
    $this->get(route('admin.reports.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('admin.reports.index'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('admin.reports.export', 'sales'))->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->get(route('admin.reports.index'))->assertOk()->assertSee('Laporan');
});

it('totals only paid and shipped orders inside the date range', function () {
    Order::factory()->paid()->create(['total' => 10000, 'paid_at' => '2026-11-05 10:00']);
    Order::factory()->shipped()->create(['total' => 5000, 'paid_at' => '2026-11-30 23:30']);
    Order::factory()->paid()->create(['total' => 9999, 'paid_at' => '2026-12-01 00:10']);
    Order::factory()->create(['total' => 9999]);
    Order::factory()->cancelled()->create(['total' => 9999, 'paid_at' => '2026-11-10']);

    expect(app(Reports::class)->salesSummary(reportRange()))
        ->toBe(['revenue' => 15000, 'orders' => 2, 'average' => 7500]);
});

it('groups sales by day, week and month', function () {
    Order::factory()->paid()->create(['total' => 1000, 'paid_at' => '2026-11-02 09:00']);
    Order::factory()->paid()->create(['total' => 3000, 'paid_at' => '2026-11-04 09:00']);
    Order::factory()->paid()->create(['total' => 2000, 'paid_at' => '2026-11-20 09:00']);
    $reports = app(Reports::class);

    expect($reports->salesByPeriod(reportRange(), 'day'))->toHaveCount(3)
        ->and($reports->salesByPeriod(reportRange(), 'week'))->toHaveCount(2)
        ->and($reports->salesByPeriod(reportRange(), 'month'))->toBe([
            ['period' => '2026-11', 'revenue' => 6000, 'orders' => 3, 'average' => 2000],
        ]);
});

it('ranks products and categories', function () {
    $books = Category::factory()->create(['name' => 'Buku']);
    $a = Product::factory()->create(['name' => 'A', 'category_id' => $books->id]);
    $b = Product::factory()->create(['name' => 'B', 'category_id' => null]);
    Order::factory()->paid()->create(['product_id' => $a->id, 'quantity' => 5, 'total' => 500, 'paid_at' => '2026-11-05']);
    Order::factory()->paid()->create(['product_id' => $b->id, 'quantity' => 1, 'total' => 900, 'paid_at' => '2026-11-05']);

    $reports = app(Reports::class);

    expect($reports->products(reportRange())->pluck('product')->all())->toBe(['A', 'B'])
        ->and($reports->categories(reportRange())->pluck('category')->all())->toBe(['Tiada kategori', 'Buku']);
});

it('reports coupon usage and discount given', function () {
    $coupon = Coupon::factory()->create();
    Order::factory()->paid()->withCoupon($coupon)->create(['discount' => 500, 'total' => 4500, 'paid_at' => '2026-11-05']);
    Order::factory()->paid()->withCoupon($coupon)->create(['discount' => 300, 'total' => 2000, 'paid_at' => '2026-11-06']);
    Order::factory()->paid()->create(['paid_at' => '2026-11-06']);

    expect(app(Reports::class)->coupons(reportRange())->all())->toBe([
        ['code' => $coupon->code, 'uses' => 2, 'discount' => 800, 'revenue' => 6500],
    ]);
});

it('reports new, top and repeat customers', function () {
    Order::factory()->paid()->create(['email' => 'old@x.co', 'total' => 1000, 'paid_at' => '2026-10-01']);
    Order::factory()->paid()->create(['email' => 'old@x.co', 'total' => 1000, 'paid_at' => '2026-11-05']);
    Order::factory()->paid()->create(['email' => 'new@x.co', 'total' => 9000, 'paid_at' => '2026-11-06']);

    $result = app(Reports::class)->customers(reportRange());

    expect($result['customers'])->toBe(2)
        ->and($result['new_customers'])->toBe(1)
        ->and($result['repeat_customers'])->toBe(1)
        ->and($result['repeat_rate'])->toBe(50.0)
        ->and($result['top'][0]['email'])->toBe('new@x.co');
});

it('breaks orders down by status', function () {
    Order::factory()->create(['total' => 100, 'created_at' => '2026-11-05']);
    Order::factory()->paid()->create(['total' => 200, 'created_at' => '2026-11-05']);
    Order::factory()->cancelled()->create(['total' => 300, 'created_at' => '2026-11-05']);

    $counts = collect(app(Reports::class)->statuses(reportRange()))->mapWithKeys(fn ($r) => [$r['status']->value => $r['orders']]);

    expect($counts->all())->toBe(['pending' => 1, 'paid' => 1, 'shipped' => 0, 'cancelled' => 1]);
});

it('filters the page by date range', function () {
    $this->actingAs(User::factory()->admin()->create());
    Order::factory()->paid()->create(['total' => 12300, 'paid_at' => '2026-11-05']);
    Order::factory()->paid()->create(['total' => 45600, 'paid_at' => '2026-10-05']);

    $component = Livewire::test('pages::admin.reports.index')->set('from', '2026-11-01')->set('to', '2026-11-30');

    expect($component->instance()->summary['revenue'])->toBe(12300);
    $component->set('from', '2026-10-01')->assertSee('RM456.00');
});

it('exports every report as csv', function (string $report, string $needle) {
    $this->actingAs(User::factory()->admin()->create());
    Order::factory()->paid()->withCoupon()->create(['customer_name' => '=HYPERLINK("x")', 'total' => 12345, 'paid_at' => '2026-11-05']);

    $response = $this->get(route('admin.reports.export', ['report' => $report, 'from' => '2026-11-01', 'to' => '2026-11-30']))
        ->assertOk()
        ->assertDownload("laporan-{$report}-2026-11-01-2026-11-30.csv");

    expect($response->streamedContent())->toContain($needle);
})->with([
    'sales' => ['sales', '123.45'],
    'products' => ['products', '123.45'],
    'categories' => ['categories', '123.45'],
    'coupons' => ['coupons', '123.45'],
    'customers' => ['customers', "'=HYPERLINK"],
    'statuses' => ['statuses', 'Dibayar'],
]);

it('404s unknown reports', function () {
    $this->actingAs(User::factory()->admin()->create())->get(route('admin.reports.export', 'nope'))->assertNotFound();
});
