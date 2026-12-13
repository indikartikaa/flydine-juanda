<?php

namespace Database\Seeders;

use App\Models\DeliveryLocation;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class AugDecDummySeeder extends Seeder
{
    /**
     * Seed realistic dummy orders across all active tenants from 2026-08-01 to 2026-12-13
     * and populate daily_tenant_summaries via ETL.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('ERROR: AugDecDummySeeder tidak diizinkan di production!');
            return;
        }

        $this->command?->info('Membersihkan data dummy lama...');
        DummyOrderSeeder::clean();
        $oldIds = DB::table('orders')->where('order_code', 'like', 'ORD-FD26%')->pluck('id');
        if ($oldIds->isNotEmpty()) {
            DB::table('complaints')->whereIn('order_id', $oldIds)->delete();
            DB::table('order_items')->whereIn('order_id', $oldIds)->delete();
            DB::table('orders')->whereIn('id', $oldIds)->delete();
        }
        DB::table('complaints')->where('complaint_code', 'like', 'CMP-FD%')->delete();
        DB::table('activity_logs')->where('ip_address', '103.24.18.10')->delete();
        DB::table('daily_tenant_summaries')->truncate();

        // 1. Siapkan 30 customer uji (prefix 089999 agar mudah dibersihkan)
        $testCustomerNames = [
            'Aditya Pratama', 'Bima Sakti', 'Citra Lestari', 'Dedi Kurniawan', 'Eka Putri',
            'Fajar Ramadhan', 'Gita Permata', 'Hadi Wijaya', 'Indah Kusuma', 'Joko Susilo',
            'Kartika Sari', 'Lukman Hakim', 'Maya Anggraini', 'Nanda Saputra', 'Olivia Tan',
            'Panji Wibowo', 'Qori Amelia', 'Rian Hidayat', 'Siti Rahma', 'Taufik Ismail',
            'Utami Dewi', 'Vicky Prasetyo', 'Wahyu Setiawan', 'Xavier Putra', 'Yuliana Nur',
            'Zainal Abidin', 'Aris Munandar', 'Bela Safitri', 'Cahyo Utomo', 'Dian Anggraini',
        ];

        foreach ($testCustomerNames as $idx => $name) {
            DB::table('customers')->insert([
                'name' => $name,
                'phone_number' => sprintf('089999000%02d', $idx + 1),
                'first_order_at' => Carbon::parse('2026-08-01 07:00:00'),
                'last_order_at' => Carbon::parse('2026-12-13 18:00:00'),
                'total_orders' => 0,
                'is_blocked' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $allCustomerIds = DB::table('customers')->pluck('id')->all();

        // 2. Ambil semua tenant aktif yang memiliki produk tersedia
        $tenants = Tenant::where('is_active', true)
            ->whereHas('products', fn ($q) => $q->where('is_available', true))
            ->with(['products' => fn ($q) => $q->where('is_available', true)])
            ->get();

        if ($tenants->isEmpty()) {
            $this->command?->error('Tidak ditemukan tenant aktif yang memiliki produk.');
            return;
        }

        $deliveryLocations = DeliveryLocation::where('is_active', true)->get();
        $adminOpsUser = User::where('role', 'admin_ops')->first();

        $flights = ['GA-312', 'GA-320', 'JT-690', 'JT-714', 'QG-445', 'QG-882', 'ID-721', 'SJ-182', 'QZ-804', 'IU-512'];
        $gates = ['Gate 1', 'Gate 2', 'Gate 3', 'Gate 4', 'Gate 5', 'Gate 6', 'Gate 7', 'Gate 8', 'Gate 9', 'Gate 10', 'Gate 11', 'Gate 12'];

        // 5 bulan: Agustus - Desember 2026
        $monthRanges = [
            ['2026-08-01', '2026-08-31'],
            ['2026-09-01', '2026-09-30'],
            ['2026-10-01', '2026-10-31'],
            ['2026-11-01', '2026-11-30'],
            ['2026-12-01', '2026-12-13'],
        ];

        $busyTenantIds = [1, 2, 8, 23]; // A&W, Starbucks, Solaria, Marugame Udon (jika ada)
        $orderIndex = 1;
        $selesaiOrders = [];

        $this->command?->info("Membuat pesanan dummy Agt-Des 2026 untuk {$tenants->count()} tenant...");

        foreach ($tenants as $tenant) {
            $isBusy = in_array($tenant->id, $busyTenantIds, true);

            // Setiap tenant mendapat minimal 2-3 pesanan per bulan (10-18 pesanan per tenant; tenant ramai lebih banyak)
            foreach ($monthRanges as $mIdx => [$mStart, $mEnd]) {
                $ordersInMonth = $isBusy ? rand(4, 6) : rand(2, 3);
                $startTs = Carbon::parse($mStart, 'Asia/Jakarta')->startOfDay()->timestamp;
                $endTs = Carbon::parse($mEnd, 'Asia/Jakarta')->endOfDay()->timestamp;

                for ($k = 0; $k < $ordersInMonth; $k++) {
                    $dayTs = rand($startTs, $endTs);
                    $dateStr = Carbon::createFromTimestamp($dayTs, 'Asia/Jakarta')->format('Y-m-d');

                    // Tentukan jam realistis
                    $hourRand = rand(1, 100);
                    if ($hourRand <= 40) {
                        $hour = rand(11, 13);
                    } elseif ($hourRand <= 70) {
                        $hour = rand(6, 10);
                    } elseif ($hourRand <= 92) {
                        $hour = rand(14, 19);
                    } else {
                        $hour = rand(20, 22);
                    }
                    $orderedAt = Carbon::parse($dateStr, 'Asia/Jakarta')->setTime($hour, rand(0, 59), rand(0, 59));
                    if ($orderedAt->gt(Carbon::parse('2026-12-13 18:15:00', 'Asia/Jakarta'))) {
                        $orderedAt = Carbon::parse('2026-12-13', 'Asia/Jakarta')->setTime(rand(6, 17), rand(0, 59), rand(0, 59));
                    }

                    // Untuk Desember tanggal 12-13, sisipkan sedikit status aktif agar dashboard tenant hidup
                    $isRecent = ($mIdx === 4 && $orderedAt->day >= 12);
                    if ($isRecent && rand(1, 100) <= 45) {
                        $statusPool = ['menunggu', 'diproses', 'siap'];
                        $status = $statusPool[array_rand($statusPool)];
                    } else {
                        $status = (rand(1, 100) <= 90) ? 'selesai' : 'dibatalkan';
                    }

                    $customerId = $allCustomerIds[array_rand($allCustomerIds)];
                    $customer = DB::table('customers')->find($customerId);
                    $customerName = $customer->name ?? 'Penumpang Juanda';

                    $isPassenger = (rand(1, 100) <= 72);
                    $flightNumber = $isPassenger ? $flights[array_rand($flights)] : null;
                    $gate = $isPassenger ? $gates[array_rand($gates)] : null;
                    $boardingTime = $isPassenger ? (clone $orderedAt)->addMinutes(rand(50, 120)) : null;
                    $autoCancelAt = (clone $orderedAt)->addMinutes(15);

                    $isDelivery = (rand(1, 100) <= 38 && $deliveryLocations->isNotEmpty());
                    $pickupMethod = $isDelivery ? 'diantar' : 'ambil_sendiri';
                    $deliveryLocationId = $isDelivery ? $deliveryLocations->random()->id : null;
                    $deliveryFee = $isDelivery ? (float) ($tenant->delivery_fee ?? 10000) : 0.0;

                    $readyAt = null;
                    $completedAt = null;
                    if (in_array($status, ['siap', 'selesai'], true)) {
                        $slaMinutes = (rand(1, 100) <= 82) ? rand(6, 15) : rand(16, 22);
                        $readyAt = (clone $orderedAt)->addMinutes($slaMinutes);
                        if ($status === 'selesai') {
                            $completedAt = (clone $readyAt)->addMinutes(rand(2, 10));
                        }
                    }

                    $isPaid = ($status !== 'dibatalkan');
                    $paymentMethod = $isPaid ? (rand(1, 100) <= 75 ? 'qris' : 'transfer_bca') : 'qris';

                    // Pilih 1-3 produk milik tenant
                    $products = $tenant->products;
                    $pickCount = min($products->count(), rand(1, 3));
                    $pickedProducts = $products->random($pickCount);

                    $itemsSubtotal = 0;
                    $itemsToInsert = [];
                    foreach ($pickedProducts as $prod) {
                        $qty = rand(1, 2);
                        $sub = (float) $prod->price * $qty;
                        $itemsSubtotal += $sub;
                        $itemsToInsert[] = [
                            'product_id' => $prod->id,
                            'product_name_snapshot' => $prod->name,
                            'quantity' => $qty,
                            'unit_price' => (float) $prod->price,
                            'subtotal' => $sub,
                        ];
                    }

                    $orderCode = sprintf('ORD-FD26%04d', $orderIndex++);
                    $orderId = DB::table('orders')->insertGetId([
                        'order_code' => $orderCode,
                        'tenant_id' => $tenant->id,
                        'customer_id' => $customerId,
                        'customer_name' => $customerName,
                        'flight_number' => $flightNumber,
                        'gate' => $gate,
                        'boarding_time' => $boardingTime,
                        'status' => $status,
                        'is_paid' => $isPaid,
                        'payment_method' => $paymentMethod,
                        'pickup_method' => $pickupMethod,
                        'delivery_location_id' => $deliveryLocationId,
                        'delivery_fee' => $isDelivery ? $deliveryFee : null,
                        'auto_cancel_at' => $autoCancelAt,
                        'total_amount' => $itemsSubtotal + $deliveryFee,
                        'ordered_at' => $orderedAt,
                        'ready_at' => $readyAt,
                        'completed_at' => $completedAt,
                        'created_at' => $orderedAt,
                        'updated_at' => $completedAt ?? $readyAt ?? $orderedAt,
                    ]);

                    foreach ($itemsToInsert as $item) {
                        DB::table('order_items')->insert([
                            'order_id' => $orderId,
                            'product_id' => $item['product_id'],
                            'product_name_snapshot' => $item['product_name_snapshot'],
                            'quantity' => $item['quantity'],
                            'unit_price' => $item['unit_price'],
                            'subtotal' => $item['subtotal'],
                            'created_at' => $orderedAt,
                        ]);
                    }

                    if ($status === 'selesai' && count($selesaiOrders) < 12) {
                        $selesaiOrders[] = [
                            'order_id' => $orderId,
                            'customer_name' => $customerName,
                            'phone_number' => $customer->phone_number ?? '081234567890',
                            'ordered_at' => $orderedAt,
                        ];
                    }
                }
            }
        }

        // 3. Buat 10 Komplain Dummy tersebar
        $complaintTemplates = [
            ['cat' => 'pesanan_salah', 'desc' => 'Minuman tertukar: memesan Caffe Latte panas tetapi yang diterima es kopi manis.', 'status' => 'resolved'],
            ['cat' => 'pesanan_salah', 'desc' => 'Jumlah pesanan kurang 1 porsi dari struk yang tertera.', 'status' => 'closed'],
            ['cat' => 'status_tidak_update', 'desc' => 'Status di tracking masih menunjukkan Sedang Dimasak padahal makanan sudah diambil di konter.', 'status' => 'resolved'],
            ['cat' => 'status_tidak_update', 'desc' => 'Notifikasi pesanan siap terlambat muncul setelah pesanan diserahkan.', 'status' => 'in_progress'],
            ['cat' => 'lainnya', 'desc' => 'Kemasan take-away sedikit sobek saat serah terima di boarding lounge.', 'status' => 'open'],
            ['cat' => 'pesanan_salah', 'desc' => 'Tambahan saus sambal tidak sesuai catatan pesanan.', 'status' => 'in_progress'],
            ['cat' => 'lainnya', 'desc' => 'Sendok dan tisu tidak disertakan dalam kantong makanan.', 'status' => 'closed'],
            ['cat' => 'status_tidak_update', 'desc' => 'Layar pelacakan sempat terlambat update saat jam sibuk.', 'status' => 'open'],
            ['cat' => 'lainnya', 'desc' => 'Waktu antar oleh porter sedikit melebihi estimasi awal karena antrean di security gate.', 'status' => 'resolved'],
            ['cat' => 'pesanan_salah', 'desc' => 'Ukuran minuman yang diberikan reguler, padahal di pesanan memilih ukuran besar.', 'status' => 'open'],
        ];

        foreach ($complaintTemplates as $i => $tmpl) {
            $ref = $selesaiOrders[$i] ?? null;
            $baseTime = $ref['ordered_at'] ?? now();
            $resolvedAt = in_array($tmpl['status'], ['resolved', 'closed'], true)
                ? (clone $baseTime)->addHours(rand(1, 4))
                : null;

            DB::table('complaints')->insert([
                'complaint_code' => sprintf('CMP-FD%03d', $i + 1),
                'order_id' => $ref['order_id'] ?? null,
                'reporter_name' => $ref['customer_name'] ?? 'Pelanggan Juanda',
                'reporter_contact' => $ref['phone_number'] ?? '081234567890',
                'category' => $tmpl['cat'],
                'description' => $tmpl['desc'],
                'status' => $tmpl['status'],
                'handled_by_user_id' => in_array($tmpl['status'], ['in_progress', 'resolved', 'closed'], true) ? $adminOpsUser?->id : null,
                'resolved_at' => $resolvedAt,
                'created_at' => $baseTime,
                'updated_at' => $resolvedAt ?? $baseTime,
            ]);
        }

        // 4. Data Fraud Monitoring (4 Customer Terblokir + Log Audit Fraud)
        $blockedProfiles = [
            [
                'idx' => 26,
                'reason' => 'Otomatis diblokir: 5 kali pembatalan pesanan dalam 24 jam terakhir',
                'days_ago' => 1,
                'cancels' => 5,
            ],
            [
                'idx' => 27,
                'reason' => 'Otomatis diblokir: Indikasi spam pesanan tanpa pembayaran berulang',
                'days_ago' => 2,
                'cancels' => 6,
            ],
            [
                'idx' => 28,
                'reason' => 'Otomatis diblokir: Melampaui batas pembatalan harian (high cancel rate)',
                'days_ago' => 4,
                'cancels' => 3,
            ],
            [
                'idx' => 29,
                'reason' => 'Diblokir sementara: Percobaan hoarder stok pesanan belum dibayar',
                'days_ago' => 10,
                'cancels' => 2,
            ],
        ];

        $sampleTenant = $tenants->first();
        $fraudLogEntries = [];

        foreach ($blockedProfiles as $bp) {
            $phone = sprintf('089999000%02d', $bp['idx'] + 1);
            $cust = DB::table('customers')->where('phone_number', $phone)->first();
            if (!$cust) {
                continue;
            }

            $blockedAt = Carbon::parse('2026-12-13 14:00:00', 'Asia/Jakarta')->subDays($bp['days_ago']);
            DB::table('customers')->where('id', $cust->id)->update([
                'is_blocked' => true,
                'blocked_reason' => $bp['reason'],
                'blocked_at' => $blockedAt,
                'updated_at' => $blockedAt,
            ]);

            // Buat riwayat pesanan dibatalkan untuk customer ini
            for ($c = 0; $c < $bp['cancels']; $c++) {
                $cancelTime = (clone $blockedAt)->subMinutes(($bp['cancels'] - $c) * 18);
                $cancelCode = sprintf('ORD-FD26%04d', $orderIndex++);
                $prod = $sampleTenant->products->first();
                $price = $prod ? (float) $prod->price : 35000;

                $cOrderId = DB::table('orders')->insertGetId([
                    'order_code' => $cancelCode,
                    'tenant_id' => $sampleTenant->id,
                    'customer_id' => $cust->id,
                    'customer_name' => $cust->name,
                    'flight_number' => 'JT-690',
                    'gate' => 'Gate 4',
                    'boarding_time' => (clone $cancelTime)->addMinutes(60),
                    'status' => 'dibatalkan',
                    'is_paid' => false,
                    'payment_method' => 'qris',
                    'pickup_method' => 'ambil_sendiri',
                    'auto_cancel_at' => (clone $cancelTime)->addMinutes(15),
                    'total_amount' => $price,
                    'ordered_at' => $cancelTime,
                    'created_at' => $cancelTime,
                    'updated_at' => $cancelTime,
                ]);

                if ($prod) {
                    DB::table('order_items')->insert([
                        'order_id' => $cOrderId,
                        'product_id' => $prod->id,
                        'product_name_snapshot' => $prod->name,
                        'quantity' => 1,
                        'unit_price' => $price,
                        'subtotal' => $price,
                        'created_at' => $cancelTime,
                    ]);
                }
            }

            $fraudLogEntries[] = [
                'user_id' => null,
                'role' => 'customer',
                'action' => 'CUSTOMER_BLOCKED',
                'table_name' => 'customers',
                'record_id' => $cust->id,
                'description' => "Pelanggan {$cust->name} ({$cust->phone_number}) diblokir otomatis: {$bp['reason']}",
                'ip_address' => '103.24.18.10',
                'user_agent' => 'Mozilla/5.0 (Linux; Android 13) Mobile Safari/537.36',
                'created_at' => $blockedAt,
                'updated_at' => $blockedAt,
            ];
        }

        // Tambah beberapa log audit fraud tambahan (pembatalan, batas pesanan aktif, dan unblock oleh admin)
        $extraLogs = [
            [
                'user_id' => null,
                'role' => 'customer',
                'action' => 'ACTIVE_ORDER_LIMIT_REACHED',
                'table_name' => 'orders',
                'record_id' => null,
                'description' => 'Pelanggan dengan nomor 08999900028 mencoba membuat pesanan baru saat masih memiliki 3 pesanan belum dibayar.',
                'time' => Carbon::parse('2026-12-12 15:10:00', 'Asia/Jakarta'),
            ],
            [
                'user_id' => null,
                'role' => 'customer',
                'action' => 'ORDER_CANCELLED',
                'table_name' => 'orders',
                'record_id' => null,
                'description' => 'Pembatalan berulang terdeteksi pada nomor 08999900027 (pembatalan ke-5 dalam 24 jam).',
                'time' => Carbon::parse('2026-12-12 13:45:00', 'Asia/Jakarta'),
            ],
            [
                'user_id' => $adminOpsUser?->id,
                'role' => 'admin_ops',
                'action' => 'CUSTOMER_UNBLOCKED',
                'table_name' => 'customers',
                'record_id' => null,
                'description' => 'Admin membuka blokir pelanggan Aris Munandar (08999900027) setelah verifikasi di konter informasi.',
                'time' => Carbon::parse('2026-12-10 10:20:00', 'Asia/Jakarta'),
            ],
        ];

        foreach ($extraLogs as $el) {
            $fraudLogEntries[] = [
                'user_id' => $el['user_id'],
                'role' => $el['role'],
                'action' => $el['action'],
                'table_name' => $el['table_name'],
                'record_id' => $el['record_id'],
                'description' => $el['description'],
                'ip_address' => '103.24.18.10',
                'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0',
                'created_at' => $el['time'],
                'updated_at' => $el['time'],
            ];
        }

        if (!empty($fraudLogEntries)) {
            DB::table('activity_logs')->insert($fraudLogEntries);
        }

        // 5. Sinkronkan statistik customer
        DummyOrderSeeder::syncCustomerOrderStats();

        // 5. Jalankan ETL harian untuk Agustus - Desember 2026
        $this->command?->info('Menjalankan ETL harian (2026-08-01 s.d. 2026-12-13)...');
        Artisan::call('report:etl-daily', [
            '--from' => '2026-08-01',
            '--to' => '2026-12-13',
        ]);

        $totalDummy = $orderIndex - 1;
        $this->command?->info("Selesai! {$totalDummy} pesanan dummy (Agt-Des 2026) & 10 komplain siap digunakan.");
    }
}
