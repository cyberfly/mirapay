<?php

use App\Reports\ReportRange;
use App\Reports\Reports;
use App\Support\Money;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Laporan')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $group = 'day';

    public function mount(): void
    {
        $this->authorize('admin');

        $range = ReportRange::make($this->from ?: null, $this->to ?: null);
        $this->from = $range->from->toDateString();
        $this->to = $range->to->toDateString();
        $this->updatedGroup();
    }

    public function updatedGroup(): void
    {
        $this->group = Reports::group($this->group);
    }

    #[Computed]
    public function reports(): Reports
    {
        return app(Reports::class);
    }

    #[Computed]
    public function range(): ReportRange
    {
        return ReportRange::make($this->from ?: null, $this->to ?: null);
    }

    #[Computed]
    public function periods(): array
    {
        return $this->reports->salesByPeriod($this->range, $this->group);
    }

    #[Computed]
    public function summary(): array
    {
        return $this->reports->salesSummary($this->range);
    }

    #[Computed]
    public function series(): array
    {
        return $this->reports->series($this->periods);
    }

    #[Computed]
    public function allProducts()
    {
        return $this->reports->products($this->range);
    }

    #[Computed]
    public function categories()
    {
        return $this->reports->categories($this->range, $this->allProducts);
    }

    #[Computed]
    public function coupons()
    {
        return $this->reports->coupons($this->range);
    }

    #[Computed]
    public function customers(): array
    {
        return $this->reports->customers($this->range);
    }

    #[Computed]
    public function statuses(): array
    {
        return $this->reports->statuses($this->range);
    }

    public function exportUrl(string $report): string
    {
        return route('admin.reports.export', ['report' => $report, 'from' => $this->range->from->toDateString(), 'to' => $this->range->to->toDateString(), 'group' => $this->group]);
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading size="xl" level="1">Laporan</flux:heading>
    <flux:text>Hasil dikira mengikut tarikh bayaran, daripada pesanan Dibayar dan Dihantar (selepas diskaun, termasuk penghantaran). Pelanggan dikenal pasti melalui emel.</flux:text>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input type="date" wire:model.live.debounce.500ms="from" label="Dari" />
        <flux:input type="date" wire:model.live.debounce.500ms="to" label="Hingga" />
        <flux:select wire:model.live="group" label="Kumpul mengikut" class="sm:w-40">
            <flux:select.option value="day">Hari</flux:select.option>
            <flux:select.option value="week">Minggu</flux:select.option>
            <flux:select.option value="month">Bulan</flux:select.option>
        </flux:select>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        @foreach ([
            ['Jumlah jualan', Money::format($this->summary['revenue'])],
            ['Pesanan dibayar', $this->summary['orders']],
            ['Purata nilai pesanan', Money::format($this->summary['average'])],
        ] as [$label, $value])
            <x-report.card :title="$label">
                <div class="text-2xl font-bold text-sky-700 dark:text-sky-400">{{ $value }}</div>
            </x-report.card>
        @endforeach
    </div>

    <x-report.card title="Trend jualan">
        <div class="h-72" wire:key="report-chart-{{ $from }}-{{ $to }}-{{ $group }}" wire:ignore x-data="salesChart(@js($this->series))">
            <canvas x-ref="canvas"></canvas>
        </div>
    </x-report.card>

    <x-report.card title="Laporan jualan" :export="$this->exportUrl('sales')">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>Tempoh</flux:table.column>
                <flux:table.column>Hasil</flux:table.column>
                <flux:table.column>Pesanan</flux:table.column>
                <flux:table.column>Purata</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->periods as $row)
                    <flux:table.row :key="$row['period']">
                        <flux:table.cell>{{ $row['period'] }}</flux:table.cell>
                        <flux:table.cell>{{ Money::format($row['revenue']) }}</flux:table.cell>
                        <flux:table.cell>{{ $row['orders'] }}</flux:table.cell>
                        <flux:table.cell>{{ Money::format($row['average']) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row><flux:table.cell colspan="4">Tiada jualan dalam tempoh ini.</flux:table.cell></flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </x-report.card>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-report.card title="Produk terlaris" :export="$this->exportUrl('products')">
            @forelse ($this->allProducts->take(10) as $row)
                <x-report.row :amount="Money::format($row['revenue'])">{{ $row['product'] }} <span class="text-zinc-500">&times; {{ $row['quantity'] }}</span></x-report.row>
            @empty
                <flux:text>Tiada data.</flux:text>
            @endforelse
        </x-report.card>

        <x-report.card title="Kategori" :export="$this->exportUrl('categories')">
            @forelse ($this->categories as $row)
                <x-report.row :amount="Money::format($row['revenue'])">{{ $row['category'] }} <span class="text-zinc-500">&times; {{ $row['quantity'] }}</span></x-report.row>
            @empty
                <flux:text>Tiada data.</flux:text>
            @endforelse
        </x-report.card>

        <x-report.card title="Kupon" :export="$this->exportUrl('coupons')">
            @forelse ($this->coupons as $row)
                <x-report.row :amount="'-'.Money::format($row['discount'])"><span class="font-mono">{{ $row['code'] }}</span> <span class="text-zinc-500">&times; {{ $row['uses'] }}</span></x-report.row>
            @empty
                <flux:text>Tiada kupon digunakan.</flux:text>
            @endforelse
        </x-report.card>

        <x-report.card title="Status pesanan" :export="$this->exportUrl('statuses')">
            @foreach ($this->statuses as $row)
                <x-report.row :amount="$row['orders'].' · '.Money::format($row['total'])"><flux:badge :color="$row['status']->color()">{{ $row['status']->label() }}</flux:badge></x-report.row>
            @endforeach
        </x-report.card>
    </div>

    <x-report.card title="Pelanggan" :export="$this->exportUrl('customers')">
        <div class="mb-4 grid gap-4 sm:grid-cols-3">
            <div><flux:text>Pelanggan baru</flux:text><div class="text-xl font-bold">{{ $this->customers['new_customers'] }}</div></div>
            <div><flux:text>Pelanggan aktif</flux:text><div class="text-xl font-bold">{{ $this->customers['customers'] }}</div></div>
            <div><flux:text>Kadar pembelian berulang</flux:text><div class="text-xl font-bold">{{ $this->customers['repeat_rate'] }}%</div></div>
        </div>
        @forelse ($this->customers['top'] as $row)
            <x-report.row :amount="Money::format($row['spend'])">{{ $row['name'] }} <span class="text-zinc-500">{{ $row['email'] }} &middot; {{ $row['orders'] }} pesanan</span></x-report.row>
        @empty
            <flux:text>Tiada data.</flux:text>
        @endforelse
    </x-report.card>
</section>
