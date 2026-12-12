<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * DemoStatisticsSeeder — sinh dữ liệu mẫu "đúng và đầy đủ cấu trúc" cho toàn bộ
 * màn hình Thống kê doanh thu & Phân tích kinh doanh.
 *
 * Bao phủ mọi bảng mà StatisticsService đọc:
 *   orders, order_items, invoices, payments, shipper_earnings,
 *   promotions / promotion_usages, vouchers / voucher_usages,
 *   tables / table_sessions / reservations,
 *   users (khách hàng + user_role + loyalty_tiers + điểm),
 *   daily_stock_sheets / daily_stock_sheet_items,
 *   stock_imports / stock_import_items,
 *   inventory_transactions (giá vốn cho profit ledger).
 *
 * Chạy sau DatabaseSeeder:
 *   php artisan db:seed --class=DemoStatisticsSeeder
 *
 * Đặc điểm:
 *  - Trải 120 ngày gần nhất → mọi period (today, 7/30 ngày, tháng trước, quý, năm)
 *    đều có dữ liệu, và có cả kỳ trước để growth_pct không bị null.
 *  - Giờ cao điểm (11–13h, 17–20h), cuối tuần đông hơn → biểu đồ peak hours có hình.
 *  - Có đơn COMPLETED, CANCELLED, đơn đang mở; payment SUCCESS / REFUNDED / FAILED,
 *    nhiều phương thức thanh toán; đơn DINE_IN / TAKEAWAY / ONLINE.
 *  - Random có seed cố định → chạy lại ra cùng dữ liệu.
 *  - Dữ liệu mang tiền tố DEMO- / email demo.customer%@kspicy.com để dễ dọn.
 */
class DemoStatisticsSeeder extends Seeder
{
    private const TZ = 'Asia/Ho_Chi_Minh';
    private const DAYS_BACK = 365;
    private const CUSTOMER_COUNT = 32;

    /** @var array<int,array{id:int,name:string,phone:string}> */
    private array $customers = [];
    /** @var array<string,int> role code => user id */
    private array $staff = [];
    /** @var array<int,array{id:int,name:string,price:float,category:string}> */
    private array $menuItems = [];
    /** @var array<int,array{id:int,name:string,price:float,category:string}> */
    private array $noodles = [];
    /** @var array<int,array{id:int,name:string,price:float,category:string}> */
    private array $extras = [];
    /** @var array<int,array{id:int,code:string,capacity:int}> */
    private array $tables = [];
    /** @var array<int,array{ingredient_id:int,import_price:float,quantity_required:float}> */
    private array $costMap = [];
    /** @var array<int,int> customer user id => total spent (VND) */
    private array $spent = [];

    private int $orderSeq = 0;
    private int $invoiceSeq = 0;

    public function run(): void
    {
        if (!DB::table('menu_items')->exists() || !DB::table('roles')->exists()) {
            $this->command?->warn('DemoStatisticsSeeder: chạy DatabaseSeeder trước.');
            return;
        }

        mt_srand(46);
        $this->purgePreviousRun();
        $this->loadReferenceData();
        $this->seedCustomers();

        $promotions = $this->seedPromotions();
        $vouchers = DB::table('vouchers')->orderBy('id')->pluck('id')->all();

        $this->seedOrders($promotions, $vouchers);
        $this->seedReservations();
        $this->seedDailyStockSheets();
        $this->seedStockImports();
        $this->seedExpiryDemo();
        $this->seedLowStockDemo();
        $this->refreshCustomerTotals();

        $this->command?->info(sprintf(
            'DemoStatisticsSeeder: %d đơn hàng, %d khách hàng demo, %d promotion/voucher usage.',
            $this->orderSeq,
            count($this->customers),
            DB::table('promotion_usages')->whereIn('order_id', $this->demoOrderIds())->count()
                + DB::table('voucher_usages')->whereIn('order_id', $this->demoOrderIds())->count(),
        ));
    }

    /* ==================================================================
     * Dọn dữ liệu demo của lần chạy trước (idempotent)
     * ================================================================== */

    private function demoOrderIds(): array
    {
        return DB::table('orders')->where('code', 'like', 'DEMO-DH-%')->pluck('id')->all();
    }

    private function purgePreviousRun(): void
    {
        $orderIds = $this->demoOrderIds();

        if ($orderIds) {
            $sessionIds = DB::table('orders')->whereIn('id', $orderIds)->whereNotNull('table_session_id')
                ->pluck('table_session_id')->all();
            $invoiceIds = DB::table('invoices')->whereIn('order_id', $orderIds)->pluck('id')->all();
            $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id')->all();

            DB::table('shipper_earnings')->whereIn('order_id', $orderIds)->delete();
            DB::table('promotion_usages')->whereIn('order_id', $orderIds)->delete();
            DB::table('voucher_usages')->whereIn('order_id', $orderIds)->delete();
            if ($invoiceIds) {
                DB::table('payments')->whereIn('invoice_id', $invoiceIds)->delete();
                DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
            }
            if ($itemIds) {
                DB::table('inventory_transactions')
                    ->where('reference_type', 'order_item')->whereIn('reference_id', $itemIds)->delete();
            }
            DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
            if ($sessionIds) {
                DB::table('table_sessions')->whereIn('id', $sessionIds)->delete();
            }
        }

        DB::table('reservations')->where('note', 'like', 'DEMO%')->delete();
        DB::table('stock_imports')->where('code', 'like', 'DEMO-PN-%')->delete();
        DB::table('inventory_transactions')->where('note', 'like', 'DEMO%')->delete();

        $promotionIds = DB::table('promotions')->where('slug', 'like', 'demo-%')->pluck('id')->all();
        if ($promotionIds) {
            DB::table('promotion_items')->whereIn('promotion_id', $promotionIds)->delete();
            DB::table('promotion_usages')->whereIn('promotion_id', $promotionIds)->delete();
            DB::table('promotions')->whereIn('id', $promotionIds)->delete();
        }

        $customerIds = DB::table('users')->where('email', 'like', 'demo.customer%@kspicy.com')->pluck('id')->all();
        if ($customerIds) {
            DB::table('user_role')->whereIn('user_id', $customerIds)->delete();
            DB::table('users')->whereIn('id', $customerIds)->delete();
        }
    }

    /* ==================================================================
     * Dữ liệu tham chiếu có sẵn
     * ================================================================== */

    private function loadReferenceData(): void
    {
        $roles = DB::table('roles')->pluck('id', 'code');
        foreach (['MANAGER', 'WAITER', 'CASHIER', 'KITCHEN', 'SHIPPER'] as $code) {
            $id = DB::table('user_role')->where('role_id', $roles[$code] ?? 0)->value('user_id');
            if ($id) {
                $this->staff[$code] = (int) $id;
            }
        }

        $items = DB::table('menu_items as m')
            ->join('categories as c', 'c.id', '=', 'm.category_id')
            ->where('m.is_active', true)->where('c.is_active', true)
            ->get(['m.id', 'm.name', 'm.price', 'c.slug as category']);
        foreach ($items as $item) {
            $row = ['id' => (int) $item->id, 'name' => $item->name,
                'price' => (float) $item->price, 'category' => $item->category];
            $this->menuItems[] = $row;
            if ($item->category === 'mi-cay-han-quoc') {
                $this->noodles[] = $row;
            } else {
                $this->extras[] = $row;
            }
        }
        if (!$this->noodles) {
            $this->noodles = $this->menuItems;
        }

        $this->tables = DB::table('tables')->where('is_active', true)->orderBy('id')
            ->get(['id', 'code', 'capacity'])->map(fn ($t) => (array) $t)->all();

        // Nguyên liệu đầu tiên có giá nhập > 0 của từng món → dùng cho giá vốn.
        $recipes = DB::table('menu_item_ingredient as r')
            ->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->where('i.import_price', '>', 0)
            ->orderBy('r.id')
            ->get(['r.menu_item_id', 'r.ingredient_id', 'r.quantity_required', 'i.import_price']);
        foreach ($recipes as $r) {
            $this->costMap[(int) $r->menu_item_id] ??= [
                'ingredient_id' => (int) $r->ingredient_id,
                'import_price' => (float) $r->import_price,
                'quantity_required' => (float) $r->quantity_required,
            ];
        }
        $fallback = DB::table('ingredients')->where('import_price', '>', 0)->orderBy('id')
            ->first(['id', 'import_price']);
        if ($fallback) {
            foreach ($this->menuItems as $item) {
                $this->costMap[$item['id']] ??= [
                    'ingredient_id' => (int) $fallback->id,
                    'import_price' => (float) $fallback->import_price,
                    'quantity_required' => 1,
                ];
            }
        }
    }

    /* ==================================================================
     * Khách hàng demo + hạng thành viên
     * ================================================================== */

    private function seedCustomers(): void
    {
        $roleId = DB::table('roles')->where('code', 'CUSTOMER')->value('id');
        $tiers = DB::table('loyalty_tiers')->orderBy('min_spent')->get(['id', 'min_spent'])->all();
        $bronze = $tiers[0]->id ?? null;
        $now = Carbon::now(self::TZ);
        $surnames = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Hoàng', 'Vũ', 'Đặng', 'Bùi', 'Đỗ', 'Ngô'];
        $given = ['Minh', 'Lan', 'Hùng', 'Mai', 'Tuấn', 'Thảo', 'Khoa', 'Linh', 'Nam', 'Hân', 'Phúc', 'Vy'];

        for ($i = 1; $i <= self::CUSTOMER_COUNT; $i++) {
            $name = $surnames[$i % count($surnames)] . ' ' . $given[$i % count($given)];
            // ~1/3 khách mới trong kỳ 30 ngày gần nhất, còn lại tạo trước đó.
            $createdAt = $i % 3 === 0
                ? $now->copy()->subDays(mt_rand(0, 28))
                : $now->copy()->subDays(mt_rand(35, 200));

            $id = DB::table('users')->insertGetId([
                'name' => $name,
                'full_name' => $name,
                'email' => sprintf('demo.customer%02d@kspicy.com', $i),
                'phone' => sprintf('09%08d', 50000000 + $i),
                'password' => Hash::make('00998877'),
                'is_active' => true,
                'email_verified_at' => $createdAt,
                'loyalty_points' => 0,
                'loyalty_tier_id' => $bronze,
                'total_spent' => 0,
                'tier_updated_at' => $createdAt,
                'created_at' => $createdAt->copy()->setTimezone('UTC'),
                'updated_at' => $createdAt->copy()->setTimezone('UTC'),
            ]);
            DB::table('user_role')->insert(['user_id' => $id, 'role_id' => $roleId, 'assigned_at' => $createdAt]);
            $this->customers[] = ['id' => $id, 'name' => $name, 'phone' => sprintf('09%08d', 50000000 + $i)];
            $this->spent[$id] = 0;
        }
    }

    /* ==================================================================
     * Chương trình khuyến mãi đang chạy
     * ================================================================== */

    private function seedPromotions(): array
    {
        $now = Carbon::now(self::TZ);
        $rows = [
            ['slug' => 'demo-promo-giam-15', 'name' => 'Mì cay giảm 15% khung trưa', 'kind' => 'PERCENT_OFF',
                'config' => ['value' => 15, 'max_discount' => 30000, 'applies_to' => 'ALL']],
            ['slug' => 'demo-promo-combo', 'name' => 'Combo mì cay + nước', 'kind' => 'COMBO',
                'config' => ['bundle_price' => 99000]],
            ['slug' => 'demo-promo-khach-vip', 'name' => 'Ưu đãi khách VIP', 'kind' => 'FIXED_OFF',
                'config' => ['value' => 25000, 'applies_to' => 'ALL']],
        ];
        $ids = [];
        foreach ($rows as $i => $row) {
            $ids[] = DB::table('promotions')->insertGetId([
                'campaign_id' => null,
                'slug' => $row['slug'],
                'name' => $row['name'],
                'description' => 'Dữ liệu demo cho thống kê khuyến mãi.',
                'kind' => $row['kind'],
                'config' => json_encode($row['config'], JSON_UNESCAPED_UNICODE),
                'conditions' => json_encode(['min_subtotal' => 0], JSON_UNESCAPED_UNICODE),
                'stacking_mode' => 'STACK',
                'priority' => 10 - $i,
                'used_count' => 0,
                'starts_at' => $now->copy()->subDays(60)->setTimezone('UTC'),
                'ends_at' => $now->copy()->addDays(30)->setTimezone('UTC'),
                'is_active' => true,
                'created_by' => $this->staff['MANAGER'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        return $ids;
    }

    /* ==================================================================
     * Đơn hàng + hoá đơn + thanh toán + món + kho + shipper + usages
     * ================================================================== */

    private function seedOrders(array $promotions, array $vouchers): void
    {
        $tz = self::TZ;
        $now = Carbon::now($tz);
        $start = $now->copy()->startOfDay()->subDays(self::DAYS_BACK);

        $hourWeights = [10 => 2, 11 => 8, 12 => 10, 13 => 7, 14 => 2, 15 => 1, 16 => 2,
            17 => 6, 18 => 9, 19 => 10, 20 => 8, 21 => 4, 22 => 1];
        $statusWeights = ['COMPLETED' => 88, 'CANCELLED' => 6, 'OPEN' => 6];
        $paymentMethods = ['CASH' => 42, 'BANK_TRANSFER' => 18, 'QR' => 26, 'ONLINE_GATEWAY' => 14];

        for ($dayOffset = 0; $dayOffset <= self::DAYS_BACK; $dayOffset++) {
            $date = $start->copy()->addDays($dayOffset);
            $daysAgo = (int) $date->diffInDays($now);
            $isWeekend = in_array($date->dayOfWeekIso, [6, 7], true);
            // 4 tháng gần nhất mật độ cao; phần lịch sử cũ thưa hơn để vẫn có kỳ trước.
            $ordersToday = $daysAgo > 120
                ? mt_rand(1, 3)
                : ($isWeekend ? mt_rand(7, 11) : mt_rand(4, 7));

            for ($n = 0; $n < $ordersToday; $n++) {
                $hour = $this->weighted($hourWeights);
                $placed = $date->copy()->setTime($hour, mt_rand(0, 59));
                if ($placed->gt($now)) {
                    // Hôm nay: giữ khung giờ kinh doanh (10–21h) đã qua để KPI/biểu đồ giờ hợp lý.
                    $elapsedHours = array_filter(array_keys($hourWeights), fn ($h) => $h <= $now->hour);
                    if (!$elapsedHours) {
                        continue;
                    }
                    $hour = $this->weighted(array_intersect_key($hourWeights, array_flip($elapsedHours)));
                    $placed = $date->copy()->setTime($hour, mt_rand(0, 59));
                    if ($placed->gt($now)) {
                        $placed = $now->copy()->subMinutes(mt_rand(5, 30));
                    }
                }

                $daysAgo = (int) $placed->diffInDays($now);
                $status = $daysAgo <= 1 ? $this->weighted($statusWeights) : $this->weighted(['COMPLETED' => 94, 'CANCELLED' => 6]);
                if ($placed->gte($now->copy()->subMinutes(40))) {
                    $status = 'OPEN';
                }
                if ($placed->gte($now->copy()->subHours(2))) {
                    // Đơn vừa đặt trong 2h: phần lớn đang xử lý (PENDING/CONFIRMED/PREPARING/READY).
                    $status = $this->weighted(['OPEN' => 80, 'COMPLETED' => 20]);
                }
                $orderType = $this->weighted(['DINE_IN' => 50, 'ONLINE' => 28, 'TAKEAWAY' => 22]);

                $this->createOrder(
                    $placed, $orderType, $status, $paymentMethods, $promotions, $vouchers,
                );
            }
        }
    }

    private function createOrder(
        Carbon $placed,
        string $orderType,
        string $status,
        array $paymentMethods,
        array $promotions,
        array $vouchers,
    ): void {
        $this->orderSeq++;
        $this->invoiceSeq++;

        $prepMinutes = mt_rand(8, 25);
        $deliveryMinutes = $orderType === 'ONLINE' ? mt_rand(15, 35) : 0;
        $completed = $placed->copy()->addMinutes($prepMinutes + $deliveryMinutes);
        if ($completed->gt(Carbon::now(self::TZ))) {
            $completed = Carbon::now(self::TZ)->copy();
        }

        $customer = $this->pickCustomer($orderType);
        $tableSessionId = null;
        if ($orderType === 'DINE_IN' && $this->tables) {
            $table = $this->tables[array_rand($this->tables)];
            $tableSessionId = DB::table('table_sessions')->insertGetId([
                'table_id' => $table['id'],
                'waiter_id' => $this->staff['WAITER'] ?? null,
                'customer_id' => $customer['id'] ?? null,
                'guest_count' => mt_rand(1, min(8, (int) $table['capacity'])),
                'opened_at' => $this->utc($placed),
                'closed_at' => $status === 'OPEN' ? null : $this->utc($completed),
                'status' => $status === 'OPEN' ? 'OPEN' : 'CLOSED',
                'created_at' => $this->utc($placed),
                'updated_at' => $this->utc($placed),
            ]);
        }

        $shippingFee = $orderType === 'ONLINE' ? mt_rand(3, 5) * 5000 : 0;
        $items = $this->buildItems($status === 'COMPLETED');
        $subtotal = array_sum(array_column($items, 'subtotal'));

        $discount = 0.0;
        if ($status === 'COMPLETED' && mt_rand(1, 100) <= 42 && $subtotal > 0) {
            $discount = round($subtotal * mt_rand(5, 20) / 100 / 1000) * 1000;
        }
        $total = max(0, $subtotal - $discount) + $shippingFee;

        $openStatus = $status === 'OPEN'
            ? $this->weighted(['PENDING' => 3, 'CONFIRMED' => 3, 'PREPARING' => 2, 'READY' => 1])
            : null;
        $finalStatus = $status === 'OPEN' ? $openStatus : $status;

        $orderId = DB::table('orders')->insertGetId([
            'code' => sprintf('DEMO-DH-%05d', $this->orderSeq),
            'customer_id' => $customer['id'] ?? null,
            'waiter_id' => $orderType === 'DINE_IN' ? ($this->staff['WAITER'] ?? null) : null,
            'table_session_id' => $tableSessionId,
            'order_type' => $orderType,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'total_amount' => $total,
            'note' => 'Đơn mẫu cho thống kê',
            'status' => $finalStatus,
            'payment_method' => $orderType === 'ONLINE' ? 'PREPAID' : 'COD',
            'shipping_fee' => $shippingFee,
            'recipient_name' => $orderType === 'ONLINE' ? ($customer['name'] ?? 'Khách lẻ') : null,
            'recipient_phone' => $orderType === 'ONLINE' ? ($customer['phone'] ?? null) : null,
            'delivery_address' => $orderType === 'ONLINE' ? 'Quận 1, TP.HCM (demo)' : null,
            'delivery_distance_km' => $orderType === 'ONLINE' ? mt_rand(20, 80) / 10 : null,
            'shipper_id' => $orderType === 'ONLINE' && $status === 'COMPLETED' ? ($this->staff['SHIPPER'] ?? null) : null,
            'confirmed_at' => $status !== 'OPEN' ? $this->utc($placed->copy()->addMinutes(3)) : null,
            'placed_at' => $this->utc($placed),
            'delivered_at' => $orderType === 'ONLINE' && $status === 'COMPLETED' ? $this->utc($completed) : null,
            'completed_at' => $status === 'COMPLETED' ? $this->utc($completed) : null,
            'customer_received_at' => $status === 'COMPLETED' ? $this->utc($completed->copy()->addMinutes(2)) : null,
            'points_awarded' => $status === 'COMPLETED' ? (int) floor($total / 10000) : 0,
            'cancelled_at' => $status === 'CANCELLED' ? $this->utc($placed->copy()->addMinutes(10)) : null,
            'cancellation_reason' => $status === 'CANCELLED' ? 'Khách đổi ý (demo)' : null,
            'created_at' => $this->utc($placed),
            'updated_at' => $this->utc($placed),
        ]);

        // order_items + giá vốn (inventory_transactions) cho profit ledger.
        foreach ($items as $item) {
            $itemId = DB::table('order_items')->insertGetId([
                'order_id' => $orderId,
                'menu_item_id' => $item['menu_item_id'],
                'item_name' => $item['item_name'],
                'unit_price' => $item['unit_price'],
                'quantity' => $item['quantity'],
                'subtotal' => $item['subtotal'],
                'status' => $status === 'CANCELLED' ? 'CANCELLED' : 'SERVED',
                'started_at' => $this->utc($placed->copy()->addMinutes(2)),
                'ready_at' => $this->utc($placed->copy()->addMinutes(max(4, $prepMinutes - 2))),
                'served_at' => $status === 'COMPLETED' ? $this->utc($completed) : null,
                'created_at' => $this->utc($placed),
                'updated_at' => $this->utc($placed),
            ]);

            $cost = $this->costMap[$item['menu_item_id']] ?? null;
            if ($cost && $status === 'COMPLETED') {
                $quantity = (int) ceil($cost['quantity_required'] * $item['quantity']);
                DB::table('inventory_transactions')->insert([
                    'ingredient_id' => $cost['ingredient_id'],
                    'type' => 'EXPORT',
                    'quantity' => -$quantity,
                    'unit_price' => $cost['import_price'],
                    'reference_type' => 'order_item',
                    'reference_id' => $itemId,
                    'performed_by' => $this->staff['KITCHEN'] ?? null,
                    'note' => 'DEMO xuất kho theo đơn',
                    'transacted_at' => $this->utc($completed),
                    'request_key' => (string) Str::uuid(),
                    'stock_before' => 1000,
                    'stock_after' => 1000 - $quantity,
                    'created_at' => $this->utc($completed),
                    'updated_at' => $this->utc($completed),
                ]);
            }
        }

        // Hoá đơn
        $invoiceStatus = match ($status) {
            'COMPLETED' => 'PAID',
            'CANCELLED' => 'FAILED',
            default => 'UNPAID',
        };
        $invoiceId = DB::table('invoices')->insertGetId([
            'code' => sprintf('DEMO-HD-%05d', $this->invoiceSeq),
            'order_id' => $orderId,
            'customer_id' => $customer['id'] ?? null,
            'cashier_id' => $this->staff['CASHIER'] ?? null,
            'waiter_id' => $orderType === 'DINE_IN' ? ($this->staff['WAITER'] ?? null) : null,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => 0,
            'total_amount' => $total,
            'paid_amount' => $invoiceStatus === 'PAID' ? $total : 0,
            'status' => $invoiceStatus,
            'issued_at' => $this->utc($placed),
            'paid_at' => $invoiceStatus === 'PAID' ? $this->utc($completed) : null,
            'created_at' => $this->utc($placed),
            'updated_at' => $this->utc($placed),
        ]);

        // Thanh toán
        if ($status === 'COMPLETED') {
            $method = $orderType === 'ONLINE'
                ? $this->weighted(['ONLINE_GATEWAY' => 6, 'QR' => 3, 'BANK_TRANSFER' => 1])
                : $this->weighted($paymentMethods);
            DB::table('payments')->insert([
                'invoice_id' => $invoiceId,
                'method' => $method,
                'amount' => $total,
                'status' => 'SUCCESS',
                'processed_by' => $this->staff['CASHIER'] ?? null,
                'processed_at' => $this->utc($completed),
                'created_at' => $this->utc($completed),
                'updated_at' => $this->utc($completed),
            ]);
        } elseif ($status === 'CANCELLED') {
            $paidFirst = $orderType === 'ONLINE' || mt_rand(1, 100) <= 30;
            DB::table('payments')->insert([
                'invoice_id' => $invoiceId,
                'method' => $orderType === 'ONLINE' ? 'ONLINE_GATEWAY' : 'CASH',
                'amount' => $total,
                'status' => $paidFirst ? 'REFUNDED' : 'FAILED',
                'processed_by' => $this->staff['CASHIER'] ?? null,
                'processed_at' => $this->utc($placed->copy()->addMinutes(12)),
                'created_at' => $this->utc($placed),
                'updated_at' => $this->utc($placed),
            ]);
        }

        // Tiền công shipper của đơn giao thành công.
        if ($orderType === 'ONLINE' && $status === 'COMPLETED' && isset($this->staff['SHIPPER'])) {
            $billable = max(3, (float) (mt_rand(20, 80) / 10));
            DB::table('shipper_earnings')->insert([
                'order_id' => $orderId,
                'shipper_id' => $this->staff['SHIPPER'],
                'actual_distance_km' => $billable,
                'billable_distance_km' => $billable,
                'rate_per_km' => 3500,
                'amount' => (int) (round($billable * 3500 / 100) * 100),
                'earned_at' => $this->utc($completed),
                'created_at' => $this->utc($completed),
                'updated_at' => $this->utc($completed),
            ]);
        }

        // Ghi nhận khuyến mãi / voucher cho đơn có giảm giá.
        if ($discount > 0 && $status === 'COMPLETED') {
            if ($promotions && mt_rand(1, 100) <= 60) {
                DB::table('promotion_usages')->insert([
                    'promotion_id' => $promotions[array_rand($promotions)],
                    'user_id' => $customer['id'] ?? null,
                    'order_id' => $orderId,
                    'discount_amount' => $discount,
                    'created_at' => $this->utc($completed),
                ]);
            } elseif ($vouchers && $customer) {
                DB::table('voucher_usages')->insert([
                    'voucher_id' => $vouchers[array_rand($vouchers)],
                    'user_id' => $customer['id'],
                    'order_id' => $orderId,
                    'discount_amount' => $discount,
                    'created_at' => $this->utc($completed),
                ]);
            }
        }

        if ($status === 'COMPLETED' && $customer) {
            $this->spent[$customer['id']] = ($this->spent[$customer['id']] ?? 0) + (int) $total;
        }
    }

    /** @return list<array{menu_item_id:int,item_name:string,unit_price:float,quantity:int,subtotal:float}> */
    private function buildItems(bool $completed): array
    {
        $items = [];
        $noodleCount = mt_rand(1, 2);
        for ($i = 0; $i < $noodleCount; $i++) {
            $dish = $this->noodles[array_rand($this->noodles)];
            $items[] = $this->line($dish, mt_rand(1, 2));
        }
        $extraCount = mt_rand(0, 2);
        for ($i = 0; $i < $extraCount; $i++) {
            $dish = $this->extras[array_rand($this->extras)];
            $items[] = $this->line($dish, 1);
        }
        return $items;
    }

    private function line(array $dish, int $quantity): array
    {
        return [
            'menu_item_id' => $dish['id'],
            'item_name' => $dish['name'],
            'unit_price' => $dish['price'],
            'quantity' => $quantity,
            'subtotal' => $dish['price'] * $quantity,
        ];
    }

    private function pickCustomer(string $orderType): ?array
    {
        if (!$this->customers) {
            return null;
        }
        $chance = match ($orderType) {
            'ONLINE' => 100,
            'TAKEAWAY' => 55,
            default => 45,
        };
        return mt_rand(1, 100) <= $chance ? $this->customers[array_rand($this->customers)] : null;
    }

    /* ==================================================================
     * Đặt bàn
     * ================================================================== */

    private function seedReservations(): void
    {
        $now = Carbon::now(self::TZ);
        // Đi vòng đủ mọi trạng thái để không trạng thái nào bị trống ở mẫu nhỏ.
        $statuses = ['PENDING', 'CONFIRMED', 'ARRIVED', 'COMPLETED', 'CANCELLED', 'NO_SHOW',
            'CONFIRMED', 'COMPLETED', 'PENDING', 'NO_SHOW', 'CANCELLED', 'CONFIRMED'];
        for ($i = 0; $i < 60; $i++) {
            $created = $now->copy()->subDays(mt_rand(0, self::DAYS_BACK + 40))->setTime(mt_rand(9, 21), mt_rand(0, 59));
            $date = $created->copy()->addDays(mt_rand(0, 5));
            $customer = $this->customers ? $this->customers[array_rand($this->customers)] : null;
            $table = $this->tables ? $this->tables[array_rand($this->tables)] : null;

            DB::table('reservations')->insert([
                'customer_name' => $customer['name'] ?? 'Khách lẻ',
                'customer_phone' => $customer['phone'] ?? sprintf('09%08d', 60000000 + $i),
                'customer_id' => $customer['id'] ?? null,
                'table_id' => $table['id'] ?? null,
                'guest_count' => mt_rand(1, 10),
                'reserved_date' => $date->toDateString(),
                'reserved_time' => sprintf('%02d:%02d:00', mt_rand(10, 20), mt_rand(0, 1) * 30),
                'note' => 'DEMO đặt bàn cho thống kê',
                'status' => $statuses[$i % count($statuses)],
                'handled_by' => $this->staff['CASHIER'] ?? null,
                'created_at' => $this->utc($created),
                'updated_at' => $this->utc($created),
            ]);
        }
    }

    /* ==================================================================
     * Sổ kho ngày (nguồn cho "Nguyên liệu tiêu thụ nhiều nhất")
     * ================================================================== */

    private function seedDailyStockSheets(): void
    {
        $today = Carbon::now(self::TZ)->startOfDay();
        $ingredients = DB::table('ingredients')->where('is_active', true)->orderBy('id')
            ->limit(8)->get(['id'])->all();
        if (!$ingredients) {
            return;
        }

        for ($i = 21; $i >= 1; $i--) {
            $date = $today->copy()->subDays($i);
            if (DB::table('daily_stock_sheets')->where('business_date', $date->toDateString())->exists()) {
                continue;
            }
            $sheetId = DB::table('daily_stock_sheets')->insertGetId([
                'business_date' => $date->toDateString(),
                'status' => 'CLOSED',
                'created_by' => $this->staff['KITCHEN'] ?? null,
                'closed_by' => $this->staff['KITCHEN'] ?? null,
                'counted_at' => $this->utc($date->copy()->setTime(22, 0)),
                'closed_at' => $this->utc($date->copy()->setTime(22, 30)),
                'created_at' => $this->utc($date->copy()->setTime(8, 0)),
                'updated_at' => $this->utc($date->copy()->setTime(22, 30)),
            ]);
            foreach ($ingredients as $ingredient) {
                $used = mt_rand(2, 40);
                DB::table('daily_stock_sheet_items')->insert([
                    'daily_stock_sheet_id' => $sheetId,
                    'ingredient_id' => $ingredient->id,
                    'opening_qty' => 100,
                    'incoming_qty' => 0,
                    'outgoing_qty' => $used,
                    'correction_qty' => 0,
                    'counted_qty' => 100 - $used,
                    'used_qty' => $used,
                    'created_at' => $this->utc($date->copy()->setTime(22, 0)),
                    'updated_at' => $this->utc($date->copy()->setTime(22, 0)),
                ]);
            }
        }
    }

    /* ==================================================================
     * Phiếu nhập kho đã xác nhận (nguồn cho "Giá trị nhập kho trong kỳ")
     * ================================================================== */

    private function seedStockImports(): void
    {
        $supplierId = DB::table('suppliers')->where('is_active', true)->value('id');
        $ingredients = DB::table('ingredients')->where('is_active', true)->orderBy('id')
            ->limit(5)->get(['id', 'unit', 'import_price'])->all();
        if (!$ingredients) {
            return;
        }
        $now = Carbon::now(self::TZ);

        for ($i = 1; $i <= 12; $i++) {
            $date = $now->copy()->subDays(mt_rand(0, 60))->setTime(mt_rand(8, 16), mt_rand(0, 59));
            $importId = DB::table('stock_imports')->insertGetId([
                'code' => sprintf('DEMO-PN-%04d', $i),
                'supplier_id' => $supplierId,
                'imported_by' => $this->staff['MANAGER'] ?? null,
                'confirmed_by' => $this->staff['MANAGER'] ?? null,
                'confirmed_at' => $this->utc($date->copy()->addHour()),
                'imported_at' => $date->toDateString(),
                'status' => 'CONFIRMED',
                'total_cost' => 0,
                'note' => 'DEMO phiếu nhập kho',
                'created_at' => $this->utc($date),
                'updated_at' => $this->utc($date),
            ]);

            $total = 0;
            foreach (array_slice($ingredients, 0, mt_rand(2, 4)) as $ingredient) {
                $quantity = mt_rand(5, 40);
                $unitPrice = max(1000, (float) $ingredient->import_price ?: 20000);
                $subtotal = $quantity * $unitPrice;
                $total += $subtotal;
                DB::table('stock_import_items')->insert([
                    'stock_import_id' => $importId,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => $quantity,
                    'unit' => $ingredient->unit,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'created_at' => $this->utc($date),
                    'updated_at' => $this->utc($date),
                ]);
            }
            DB::table('stock_imports')->where('id', $importId)->update(['total_cost' => $total]);
        }
    }

    /* ==================================================================
     * HSD mẫu để màn kho có "sắp hết hạn" / "đã hết hạn"
     * ================================================================== */

    private function seedExpiryDemo(): void
    {
        $today = Carbon::now(self::TZ)->startOfDay();
        // Chọn nguyên liệu còn tồn, HSD xa hoặc chưa có → gắn HSD mẫu: 2 sắp hết hạn, 1 đã hết hạn.
        $rows = DB::table('ingredients')->where('is_active', true)->where('quantity_in_stock', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>', $today->copy()->addDays(7)->toDateString()))
            ->orderBy('id')->limit(3)->pluck('id')->all();
        $dates = [$today->copy()->addDays(3), $today->copy()->addDays(6), $today->copy()->subDay()];
        foreach ($rows as $index => $id) {
            DB::table('ingredients')->where('id', $id)->update([
                'expiry_date' => $dates[$index]->toDateString(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Hạ tồn 2 nguyên liệu về mức thấp (vẫn > 0) để thẻ "Tồn kho thấp" có số liệu.
     * Không đụng nguyên liệu đã hết hàng vì sẽ chặn bán món.
     */
    private function seedLowStockDemo(): void
    {
        $rows = DB::table('ingredients')->where('is_active', true)
            ->where('quantity_in_stock', '>', 5)->whereColumn('quantity_in_stock', '>', 'min_stock_level')
            ->orderByDesc('id')->limit(2)->get(['id', 'min_stock_level'])->all();
        foreach ($rows as $row) {
            $low = max(1, (int) $row->min_stock_level);
            DB::table('ingredients')->where('id', $row->id)
                ->update(['quantity_in_stock' => $low, 'updated_at' => now()]);
        }
    }

    /* ==================================================================
     * Cập nhật tổng chi tiêu, điểm, hạng cho khách demo
     * ================================================================== */

    private function refreshCustomerTotals(): void
    {
        $tiers = DB::table('loyalty_tiers')->orderByDesc('min_spent')->get(['id', 'min_spent'])->all();
        foreach ($this->spent as $userId => $total) {
            $tierId = null;
            foreach ($tiers as $tier) {
                if ($total >= (int) $tier->min_spent) {
                    $tierId = $tier->id;
                    break;
                }
            }
            DB::table('users')->where('id', $userId)->update([
                'total_spent' => $total,
                'loyalty_points' => intdiv($total, 1000),
                'loyalty_tier_id' => $tierId ?? DB::table('loyalty_tiers')->orderBy('min_spent')->value('id'),
                'tier_updated_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (DB::table('promotions')->where('slug', 'like', 'demo-%')->pluck('id') as $promotionId) {
            DB::table('promotions')->where('id', $promotionId)->update([
                'used_count' => DB::table('promotion_usages')->where('promotion_id', $promotionId)->count(),
            ]);
        }
        foreach (DB::table('vouchers')->pluck('id') as $voucherId) {
            DB::table('vouchers')->where('id', $voucherId)->update([
                'used_count' => DB::table('voucher_usages')->where('voucher_id', $voucherId)->count(),
            ]);
        }
    }

    /* ==================================================================
     * Helpers
     * ================================================================== */

    private function weighted(array $options): mixed
    {
        $total = (int) array_sum(array_values($options));
        $roll = mt_rand(1, max(1, $total));
        foreach ($options as $value => $weight) {
            $roll -= (int) $weight;
            if ($roll <= 0) {
                return $value;
            }
        }
        return array_key_first($options);
    }

    private function utc(Carbon $time): string
    {
        return $time->copy()->setTimezone('UTC')->toDateTimeString();
    }
}
