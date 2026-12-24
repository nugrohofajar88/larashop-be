<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerCommission;
use App\Models\User;
use App\Models\WaMessage;
use App\Support\ApiData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AdminReportController extends Controller
{
    /** Status yang dihitung sebagai transaksi nyata (uangnya beneran masuk) - sama seperti AdminAccountingController. */
    private const PAID_STATUSES = ['paid', 'processing', 'shipped', 'completed'];

    /** Ambang stok menipis - sama seperti dipakai di halaman katalog admin. */
    private const LOW_STOCK_THRESHOLD = 12;

    private function resolveMonth(Request $request): Carbon
    {
        $month = trim((string) $request->query('month', ''));

        try {
            return $month !== '' ? Carbon::createFromFormat('Y-m', $month) : Carbon::now();
        } catch (\Throwable) {
            return Carbon::now();
        }
    }

    /** Laporan penjualan per produk/varian - buat keputusan restock & procurement. */
    public function products(Request $request): JsonResponse
    {
        $anchor = $this->resolveMonth($request);
        $data = $this->buildProductRows($anchor);
        $totalQty = collect($data)->sum('qty');
        $totalOmzetValue = collect($data)->sum('omzet_value');

        return response()->json([
            'data' => $data,
            'meta' => [
                'month' => $anchor->format('Y-m'),
                'month_label' => $anchor->translatedFormat('F Y'),
                'product_count' => count($data),
                'total_qty' => (int) $totalQty,
                'total_omzet' => ApiData::rupiah((int) $totalOmzetValue),
                'total_omzet_value' => (int) $totalOmzetValue,
            ],
        ]);
    }

    /** Excel dari data yang persis sama dgn halaman laporan penjualan per produk (bulan terpilih). */
    public function productsExport(Request $request): Response
    {
        $anchor = $this->resolveMonth($request);
        $data = $this->buildProductRows($anchor);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Penjualan Produk');

        $headers = ['#', 'Produk', 'Varian', 'Qty Terjual', 'Jumlah Order', 'Omzet'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);

        $rowNum = 2;
        foreach ($data as $i => $row) {
            $sheet->fromArray([
                $i + 1,
                $row['product_name'],
                $row['variant_label'] ?: '-',
                $row['qty'],
                $row['order_count'],
                $row['omzet_value'],
            ], null, "A{$rowNum}");
            $rowNum++;
        }

        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $filename = 'penjualan-produk-'.$anchor->format('Y-m').'.xlsx';

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /** @return array<int, array{product_name:string,variant_label:?string,qty:int,omzet:string,omzet_value:int,order_count:int}> */
    private function buildProductRows(Carbon $anchor): array
    {
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();
        $revenueDate = 'COALESCE(orders.paid_at, orders.created_at)';

        // Group dari SNAPSHOT nama produk/varian yang tersimpan di order_items
        // (bukan data produk live) - konsisten dgn cara order menyimpan data
        // historis, jadi tetap akurat walau nama produk berubah belakangan.
        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', self::PAID_STATUSES)
            ->whereRaw("$revenueDate BETWEEN ? AND ?", [$start, $end])
            ->selectRaw('order_items.product_name, order_items.variant_label, SUM(order_items.quantity) as qty, SUM(order_items.subtotal) as omzet, COUNT(DISTINCT order_items.order_id) as order_count')
            ->groupBy('order_items.product_name', 'order_items.variant_label')
            ->get();

        // Urutkan produk (bukan baris varian) berdasarkan total omzet gabungan semua
        // variannya, lalu varian di dalam tiap produk diurutkan omzet-nya sendiri -
        // supaya varian dari produk yang sama selalu berdekatan (tidak "loncat" jauh
        // gara-gara ke-interleave sama produk lain kalau sortnya cuma per baris varian).
        return $rows->groupBy('product_name')
            ->map(fn ($variants, $productName) => [
                'product_name' => $productName,
                'total_omzet_value' => (int) $variants->sum('omzet'),
                'variants' => $variants->sortByDesc('omzet')->values(),
            ])
            ->sortByDesc('total_omzet_value')
            ->values()
            ->flatMap(fn (array $product) => $product['variants']->map(fn ($r): array => [
                'product_name' => $r->product_name,
                'variant_label' => $r->variant_label,
                'qty' => (int) $r->qty,
                'omzet' => ApiData::rupiah((int) $r->omzet),
                'omzet_value' => (int) $r->omzet,
                'order_count' => (int) $r->order_count,
            ]))
            ->values()
            ->all();
    }

    /**
     * Laporan tren penjualan (harian/bulanan) - biar owner tahu ARAH bisnisnya
     * (naik/turun), bukan cuma snapshot sesaat. Titik yang tidak ada order-nya
     * tetap dimunculkan sbg 0 (bukan di-skip) supaya garis tren di grafik akurat.
     */
    public function trend(Request $request): JsonResponse
    {
        $granularity = $request->query('granularity', 'day') === 'month' ? 'month' : 'day';
        $revenueDate = 'COALESCE(paid_at, created_at)';

        if ($granularity === 'day') {
            $periods = 30;
            $start = now()->subDays($periods - 1)->startOfDay();
            $end = now()->endOfDay();
            $prevStart = $start->copy()->subDays($periods);
            $prevEnd = $start->copy()->subSecond();
            $format = '%Y-%m-%d';
            $keys = collect(range(0, $periods - 1))->map(fn (int $i) => $start->copy()->addDays($i)->format('Y-m-d'));
            $labelFor = fn (string $key) => Carbon::createFromFormat('Y-m-d', $key)->translatedFormat('d M');
        } else {
            $periods = 12;
            $start = now()->subMonths($periods - 1)->startOfMonth();
            $end = now()->endOfMonth();
            $prevStart = $start->copy()->subMonths($periods)->startOfMonth();
            $prevEnd = $start->copy()->subSecond();
            $format = '%Y-%m';
            $keys = collect(range(0, $periods - 1))->map(fn (int $i) => $start->copy()->addMonths($i)->format('Y-m'));
            $labelFor = fn (string $key) => Carbon::createFromFormat('Y-m', $key)->translatedFormat('M Y');
        }

        $rows = DB::table('orders')
            ->whereIn('status', self::PAID_STATUSES)
            ->whereRaw("$revenueDate BETWEEN ? AND ?", [$start, $end])
            ->selectRaw("DATE_FORMAT($revenueDate, '$format') as period_key, SUM(grand_total) as revenue, COUNT(*) as order_count")
            ->groupBy('period_key')
            ->get()
            ->keyBy('period_key');

        $data = $keys->map(function (string $key) use ($rows, $labelFor) {
            $row = $rows->get($key);

            return [
                'period_key' => $key,
                'period_label' => $labelFor($key),
                'revenue_value' => (int) ($row->revenue ?? 0),
                'revenue' => ApiData::rupiah((int) ($row->revenue ?? 0)),
                'order_count' => (int) ($row->order_count ?? 0),
            ];
        })->values()->all();

        $totalRevenue = (int) collect($data)->sum('revenue_value');
        $totalOrders = (int) collect($data)->sum('order_count');

        // Bandingkan ke periode SEBELUMNYA yang durasinya sama (mis. 30 hari
        // terakhir vs 30 hari sebelum itu) - sinyal naik/turun buat owner.
        $prevRevenue = (int) DB::table('orders')
            ->whereIn('status', self::PAID_STATUSES)
            ->whereRaw("$revenueDate BETWEEN ? AND ?", [$prevStart, $prevEnd])
            ->sum('grand_total');

        $growthPct = $prevRevenue > 0 ? round((($totalRevenue - $prevRevenue) / $prevRevenue) * 100, 1) : null;

        return response()->json([
            'data' => $data,
            'meta' => [
                'granularity' => $granularity,
                'total_revenue' => ApiData::rupiah($totalRevenue),
                'total_revenue_value' => $totalRevenue,
                'total_orders' => $totalOrders,
                'avg_revenue_per_period' => ApiData::rupiah($periods > 0 ? (int) round($totalRevenue / $periods) : 0),
                'growth_pct' => $growthPct,
                'prev_revenue_value' => $prevRevenue,
            ],
        ]);
    }

    /**
     * Laporan performa ekspedisi per kurir. Catatan keterbatasan data: kolom
     * shipment_note cuma nyimpen pesan TERAKHIR (bukan histori tiap percobaan
     * booking), jadi "gagal" di sini = order dalam periode yg SAAT INI masih
     * macet (belum ada AWB & catatannya mengandung kata gagal) - bukan total
     * historis semua percobaan gagal (termasuk yg akhirnya sukses di-retry).
     */
    public function shipping(Request $request): JsonResponse
    {
        $anchor = $this->resolveMonth($request);
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();
        $revenueDate = 'COALESCE(paid_at, created_at)';

        $orders = Order::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereRaw("$revenueDate BETWEEN ? AND ?", [$start, $end])
            ->get(['shipping_courier_code', 'shipping_service_name', 'shipping_total', 'shipping_cashback', 'awb', 'shipment_note', 'paid_at', 'created_at', 'shipped_at']);

        $rows = $orders->groupBy(fn (Order $o) => $o->shipping_courier_code ?: '-')
            ->map(function ($group, $courier): array {
                $count = $group->count();
                $failedNow = $group->filter(fn (Order $o): bool => trim((string) $o->awb) === ''
                    && str_contains(strtolower((string) $o->shipment_note), 'gagal')
                )->count();

                $durationsHours = $group->filter(fn (Order $o): bool => $o->shipped_at !== null)
                    ->map(fn (Order $o) => ($o->paid_at ?? $o->created_at)->diffInHours($o->shipped_at));

                return [
                    'courier' => $courier,
                    'service_names' => $group->pluck('shipping_service_name')->filter()->unique()->values()->all(),
                    'order_count' => $count,
                    'failed_now_count' => $failedNow,
                    'avg_shipping_cost' => ApiData::rupiah((int) round($group->avg('shipping_total') ?? 0)),
                    'avg_shipping_cost_value' => (int) round($group->avg('shipping_total') ?? 0),
                    'total_cashback' => ApiData::rupiah((int) $group->sum('shipping_cashback')),
                    'total_cashback_value' => (int) $group->sum('shipping_cashback'),
                    'avg_hours_to_ship' => $durationsHours->isNotEmpty() ? round($durationsHours->avg(), 1) : null,
                ];
            })
            ->values()
            ->sortByDesc('order_count')
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'month' => $anchor->format('Y-m'),
                'month_label' => $anchor->translatedFormat('F Y'),
                'total_orders' => $orders->count(),
            ],
        ]);
    }

    /** Laporan stok: produk menipis (perlu restock) & produk lama tidak terjual (slow-moving). */
    public function stock(): JsonResponse
    {
        $slowMovingDays = 60;
        $cutoff = Carbon::now()->subDays($slowMovingDays);

        $variants = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->where('product_variants.is_active', true)
            ->select([
                'product_variants.id',
                'products.name as product_name',
                'product_variants.label as variant_label',
                'product_variants.sku',
                'product_variants.stock',
            ])
            ->orderBy('product_variants.stock')
            ->get();

        // Tanggal terakhir laku per varian - dari order_items yg order-nya
        // berstatus "nyata" (uangnya beneran masuk), bukan semua order mentah.
        $lastSoldByVariant = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', self::PAID_STATUSES)
            ->whereNotNull('order_items.product_variant_id')
            ->selectRaw('order_items.product_variant_id, MAX(COALESCE(orders.paid_at, orders.created_at)) as last_sold_at')
            ->groupBy('order_items.product_variant_id')
            ->get()
            ->keyBy('product_variant_id');

        $lowStock = $variants->filter(fn ($v) => (int) $v->stock <= self::LOW_STOCK_THRESHOLD)
            ->map(fn ($v): array => [
                'product_name' => $v->product_name,
                'variant_label' => $v->variant_label,
                'sku' => $v->sku,
                'stock' => (int) $v->stock,
            ])->values()->all();

        $slowMoving = $variants->filter(function ($v) use ($lastSoldByVariant, $cutoff): bool {
            if ((int) $v->stock <= 0) {
                return false;
            }
            $lastSold = $lastSoldByVariant->get($v->id)?->last_sold_at;

            return $lastSold === null || Carbon::parse($lastSold)->lt($cutoff);
        })->map(function ($v) use ($lastSoldByVariant): array {
            $lastSold = $lastSoldByVariant->get($v->id)?->last_sold_at;

            return [
                'product_name' => $v->product_name,
                'variant_label' => $v->variant_label,
                'sku' => $v->sku,
                'stock' => (int) $v->stock,
                'last_sold' => $lastSold ? Carbon::parse($lastSold)->translatedFormat('d M Y') : 'Belum pernah terjual',
            ];
        })->values()->all();

        return response()->json([
            'data' => [
                'low_stock' => $lowStock,
                'slow_moving' => $slowMoving,
            ],
            'meta' => [
                'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
                'slow_moving_days' => $slowMovingDays,
                'low_stock_count' => count($lowStock),
                'slow_moving_count' => count($slowMoving),
            ],
        ]);
    }

    /** Laporan pelanggan: top customer & pembeda baru vs berulang, dalam periode terpilih. */
    public function customers(Request $request): JsonResponse
    {
        $anchor = $this->resolveMonth($request);
        $allTime = $request->query('range') === 'all';
        $data = $this->buildCustomerRows($anchor, $allTime);

        return response()->json([
            'data' => $data,
            'meta' => [
                'month' => $anchor->format('Y-m'),
                'month_label' => $allTime ? 'Semua Waktu' : $anchor->translatedFormat('F Y'),
                'range' => $allTime ? 'all' : 'month',
                'customer_count' => count($data),
                'repeat_count' => collect($data)->where('is_repeat', true)->count(),
                'new_count' => collect($data)->where('is_repeat', false)->count(),
            ],
        ]);
    }

    /**
     * Excel laporan pelanggan (bulan terpilih atau semua waktu) - BEDA dgn halaman
     * web (top 50): export ambil SELURUH pelanggan, tanpa limit.
     */
    public function customersExport(Request $request): Response
    {
        $anchor = $this->resolveMonth($request);
        $allTime = $request->query('range') === 'all';
        $data = $this->buildCustomerRows($anchor, $allTime, limit: null);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Pelanggan');

        $headers = ['#', 'Nama', 'Telepon', 'Alamat', 'Kelurahan/Desa', 'Kecamatan', 'Kota/Kabupaten', 'Provinsi', 'Kode Pos', 'Jumlah Order', 'Total Belanja', 'Tipe', 'Order Terakhir'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:M1')->getFont()->setBold(true);

        $rowNum = 2;
        foreach ($data as $i => $row) {
            $sheet->fromArray([
                $i + 1,
                $row['name'],
                $row['phone'],
                $row['address_line'],
                $row['subdistrict'],
                $row['district'],
                $row['city'],
                $row['province'],
                $row['postal_code'],
                $row['order_count'],
                $row['total_spent_value'],
                $row['is_repeat'] ? 'Berulang' : 'Baru',
                $row['last_order_at'],
            ], null, "A{$rowNum}");
            $rowNum++;
        }

        foreach (range('A', 'M') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $filename = 'pelanggan-'.($allTime ? 'semua-waktu' : $anchor->format('Y-m')).'.xlsx';

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /** @return array<int, array{name:string,phone:string,address_line:string,subdistrict:string,district:string,city:string,province:string,postal_code:string,order_count:int,total_spent:string,total_spent_value:int,is_repeat:bool,last_order_at:string}> */
    private function buildCustomerRows(Carbon $anchor, bool $allTime = false, ?int $limit = 50): array
    {
        $revenueDate = 'COALESCE(paid_at, created_at)';

        $query = Order::query()->whereIn('status', self::PAID_STATUSES);

        if (! $allTime) {
            $start = $anchor->copy()->startOfMonth();
            $end = $anchor->copy()->endOfMonth();
            $query->whereRaw("$revenueDate BETWEEN ? AND ?", [$start, $end]);
        }

        $query = $query
            ->selectRaw('user_id, COUNT(*) as order_count, SUM(grand_total) as total_spent')
            ->groupBy('user_id')
            ->orderByDesc('total_spent');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $rows = $query->get();

        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get(['id', 'name', 'phone'])->keyBy('id');

        // Alamat pengiriman utama (is_primary) per customer - kalau belum ada yang
        // ditandai primary, ambil alamat tersimpan paling lama sebagai fallback.
        $addresses = CustomerAddress::query()
            ->whereIn('user_id', $rows->pluck('user_id'))
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($group) => $group->first());

        // Order terakhir SEPANJANG WAKTU (bukan dibatasi bulan/rentang laporan) -
        // query terpisah, tetap scoped ke customer yang sudah kepilih di $rows.
        $lastOrders = Order::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereIn('user_id', $rows->pluck('user_id'))
            ->selectRaw("user_id, MAX($revenueDate) as last_order_at")
            ->groupBy('user_id')
            ->pluck('last_order_at', 'user_id');

        return $rows->map(function ($r) use ($users, $addresses, $lastOrders): array {
            $user = $users->get($r->user_id);
            $address = $addresses->get($r->user_id);
            $lastOrderAt = $lastOrders->get($r->user_id);

            return [
                'name' => $user->name ?? 'Customer #'.$r->user_id,
                'phone' => $user->phone ?? '-',
                'address_line' => $address->address_line ?? '-',
                'subdistrict' => $address->subdistrict ?? '-',
                'district' => $address->district ?? '-',
                'city' => $address->city ?? '-',
                'province' => $address->province ?? '-',
                'postal_code' => $address->postal_code ?? '-',
                'order_count' => (int) $r->order_count,
                'total_spent' => ApiData::rupiah((int) $r->total_spent),
                'total_spent_value' => (int) $r->total_spent,
                'is_repeat' => (int) $r->order_count > 1,
                'last_order_at' => $lastOrderAt ? Carbon::parse($lastOrderAt)->translatedFormat('d M Y') : '-',
            ];
        })->values()->all();
    }

    /** Laporan performa reseller - top reseller berdasarkan komisi dikonfirmasi pada bulan terpilih. */
    public function resellers(Request $request): JsonResponse
    {
        $anchor = $this->resolveMonth($request);
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();

        $rows = ResellerCommission::query()
            ->where('status', 'confirmed')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('reseller_id, COUNT(*) as order_count, SUM(amount) as total_commission')
            ->groupBy('reseller_id')
            ->orderByDesc('total_commission')
            ->limit(50)
            ->get();

        $resellerIds = $rows->pluck('reseller_id');
        $resellers = Reseller::query()->whereIn('id', $resellerIds)->with('user')->get()->keyBy('id');
        $referredCounts = User::query()
            ->whereIn('reseller_id', $resellerIds)
            ->selectRaw('reseller_id, COUNT(*) as c')
            ->groupBy('reseller_id')
            ->pluck('c', 'reseller_id');

        $data = $rows->map(fn ($r): array => [
            'reseller_id' => (int) $r->reseller_id,
            'name' => $resellers->get($r->reseller_id)?->user?->name ?? 'Reseller #'.$r->reseller_id,
            'referral_code' => $resellers->get($r->reseller_id)?->referral_code,
            'order_count' => (int) $r->order_count,
            'referred_count' => (int) ($referredCounts[$r->reseller_id] ?? 0),
            'total_commission' => ApiData::rupiah((int) $r->total_commission),
            'total_commission_value' => (int) $r->total_commission,
        ])->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'month' => $anchor->format('Y-m'),
                'month_label' => $anchor->translatedFormat('F Y'),
                'total_resellers_active' => Reseller::query()->where('status', 'active')->count(),
                'total_commission_confirmed_value' => (int) $rows->sum('total_commission'),
                'total_commission_confirmed' => ApiData::rupiah((int) $rows->sum('total_commission')),
            ],
        ]);
    }

    /**
     * Laporan penggunaan WhatsApp. Nomor WA bisnis juga dipakai pribadi, jadi
     * pesan MASUK pasti campur chat bisnis & pribadi - "business_messages_in_estimate"
     * adalah ESTIMASI (pesan masuk yang dapat balasan bot dalam 5 menit,
     * mengikuti perilaku bot sesungguhnya - lihat WaBotService::handle()),
     * BUKAN angka pasti. Pesan KELUAR aman dihitung utuh (cuma balasan bot,
     * chat pribadi manual dari HP itu tidak pernah lewat sistem ini).
     *
     * Order dari WhatsApp dideteksi dari kolom `channel` (diisi otomatis saat
     * order dibuat - lihat WaOrderService::createOrder() & Api\OrderController::store()).
     * Order LAMA (sebelum kolom ini ada, `channel` masih null) fallback ke cara
     * lama: cari kode order di transkrip pesan keluar WA (WaOrderService selalu
     * menyertakan kode order di pesan konfirmasi) - bisa under-detect utk order
     * yang pesan konfirmasinya kebetulan termasuk yang dulu belum tercatat.
     */
    public function whatsapp(Request $request): JsonResponse
    {
        $anchor = $this->resolveMonth($request);
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();
        $revenueDate = 'COALESCE(paid_at, created_at)';

        $messagesIn = WaMessage::query()
            ->where('direction', 'in')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $messagesOut = WaMessage::query()
            ->where('direction', 'out')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $businessMessagesInEstimate = WaMessage::query()
            ->from('wa_messages as m')
            ->where('m.direction', 'in')
            ->whereBetween('m.created_at', [$start, $end])
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('wa_messages as o')
                    ->whereColumn('o.phone', 'm.phone')
                    ->where('o.direction', 'out')
                    ->whereRaw('o.created_at BETWEEN m.created_at AND DATE_ADD(m.created_at, INTERVAL 5 MINUTE)');
            })
            ->count();

        $orders = Order::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereRaw("$revenueDate BETWEEN ? AND ?", [$start, $end])
            ->get(['id', 'code', 'channel', 'grand_total']);

        $whatsappOrders = $orders->filter(function (Order $order): bool {
            if ($order->channel !== null) {
                return $order->channel === 'whatsapp';
            }

            // Order lama (sebelum kolom channel ada) - fallback ke deteksi
            // kode order di transkrip pesan keluar WA.
            return WaMessage::query()
                ->where('direction', 'out')
                ->where('message', 'like', '%'.$order->code.'%')
                ->exists();
        });

        $whatsappOrderCount = $whatsappOrders->count();
        $whatsappRevenue = (int) $whatsappOrders->sum('grand_total');
        $totalOrderCount = $orders->count();
        $totalRevenue = (int) $orders->sum('grand_total');

        return response()->json([
            'data' => [
                'messages_in' => $messagesIn,
                'messages_out' => $messagesOut,
                'business_messages_in_estimate' => $businessMessagesInEstimate,
                'whatsapp_order_count' => $whatsappOrderCount,
                'whatsapp_revenue' => ApiData::rupiah($whatsappRevenue),
                'whatsapp_revenue_value' => $whatsappRevenue,
                'web_order_count' => $totalOrderCount - $whatsappOrderCount,
                'web_revenue' => ApiData::rupiah($totalRevenue - $whatsappRevenue),
                'web_revenue_value' => $totalRevenue - $whatsappRevenue,
            ],
            'meta' => [
                'month' => $anchor->format('Y-m'),
                'month_label' => $anchor->translatedFormat('F Y'),
                'total_order_count' => $totalOrderCount,
                'total_revenue' => ApiData::rupiah($totalRevenue),
                'total_revenue_value' => $totalRevenue,
            ],
        ]);
    }
}
