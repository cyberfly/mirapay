<?php

namespace App\Http\Controllers;

use App\Reports\ReportRange;
use App\Reports\Reports;
use App\Support\Money;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function __invoke(Request $request, string $report, Reports $reports): StreamedResponse
    {
        $range = ReportRange::make($request->query('from'), $request->query('to'));
        $group = Reports::group($request->query('group'));

        [$header, $rows] = match ($report) {
            'sales' => [
                ['Tempoh', 'Hasil (RM)', 'Bil. pesanan', 'Purata (RM)'],
                array_map(fn ($r) => [$r['period'], Money::toInput($r['revenue']), $r['orders'], Money::toInput($r['average'])], $reports->salesByPeriod($range, $group)),
            ],
            'products' => [
                ['Produk', 'Kategori', 'Kuantiti', 'Hasil (RM)'],
                $reports->products($range)->map(fn ($r) => [$r['product'], $r['category'], $r['quantity'], Money::toInput($r['revenue'])])->all(),
            ],
            'categories' => [
                ['Kategori', 'Kuantiti', 'Hasil (RM)'],
                $reports->categories($range)->map(fn ($r) => [$r['category'], $r['quantity'], Money::toInput($r['revenue'])])->all(),
            ],
            'coupons' => [
                ['Kupon', 'Penggunaan', 'Diskaun diberi (RM)', 'Hasil (RM)'],
                $reports->coupons($range)->map(fn ($r) => [$r['code'], $r['uses'], Money::toInput($r['discount']), Money::toInput($r['revenue'])])->all(),
            ],
            'customers' => [
                ['Nama', 'Emel', 'Bil. pesanan', 'Belanja (RM)'],
                $reports->customerRows($range)->map(fn ($r) => [$r['name'], $r['email'], $r['orders'], Money::toInput($r['spend'])])->all(),
            ],
            'statuses' => [
                ['Status', 'Bil. pesanan', 'Jumlah (RM)'],
                array_map(fn ($r) => [$r['status']->label(), $r['orders'], Money::toInput($r['total'])], $reports->statuses($range)),
            ],
            default => abort(404),
        };

        $filename = sprintf('laporan-%s-%s-%s.csv', $report, $range->from->toDateString(), $range->to->toDateString());

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $row) {
                // Guard against spreadsheet formula injection from customer-supplied text.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
