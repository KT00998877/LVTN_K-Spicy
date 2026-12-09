<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            ['name' => 'Quản lý nhà hàng', 'email' => 'manager@kspicy.com',  'role' => 'MANAGER'],
            ['name' => 'Phục vụ 1',     'email' => 'waiter1@kspicy.com',   'role' => 'WAITER'],
            ['name' => 'Phục vụ 2',     'email' => 'waiter2@kspicy.com',   'role' => 'WAITER'],
            ['name' => 'Phục vụ VIP',     'email' => 'waiter3@kspicy.com',   'role' => 'WAITER'],
            ['name' => 'Bếp trưởng Linh',  'email' => 'kitchen@kspicy.com',  'role' => 'KITCHEN'],
            ['name' => 'Phụ bếp 1',     'email' => 'kitchen1@kspicy.com',   'role' => 'KITCHEN'],
            ['name' => 'Phụ bếp 2',     'email' => 'kitchen2@kspicy.com',   'role' => 'KITCHEN'],
            ['name' => 'Thu ngân Mai',      'email' => 'cashier@kspicy.com',  'role' => 'CASHIER'],
            ['name' => 'Giao hàng A',   'email' => 'shipper1@kspicy.com',  'role' => 'SHIPPER'],
            ['name' => 'Giao hàng B',   'email' => 'shipper2@kspicy.com',  'role' => 'SHIPPER'],
            ['name' => 'Giao hàng C',   'email' => 'shipper3@kspicy.com',  'role' => 'SHIPPER'],
            ['name' => 'Thanh Mai',      'email' => 'customer@kspicy.com', 'role' => 'CUSTOMER'],
            ['name' => 'Nhà cung cấp K',   'email' => 'supplier@kspicy.com', 'role' => 'SUPPLIER'],
        ];

        foreach ($accounts as $account) {
            $user = User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'full_name' => $account['name'],
                    'password' => Hash::make('00998877'),
                    'is_active' => true,
                    'can_close_daily_stock' => $account['role'] === 'KITCHEN',
                    'can_edit_daily_stock' => $account['role'] === 'KITCHEN',
                    'can_report_sold_out' => $account['role'] === 'KITCHEN',
                    'supplier_id' => $account['role'] === 'SUPPLIER'
                        ? DB::table('suppliers')->where('code', 'SUPPLIER_K')->value('id')
                        : null,
                    'email_verified_at' => now(),
                ]
            );

            $roleId = DB::table('roles')->where('code', $account['role'])->value('id');
            if ($roleId) {
                DB::table('user_role')->updateOrInsert(
                    ['user_id' => $user->id, 'role_id' => $roleId],
                    ['assigned_at' => now()]
                );
            }
        }
    }
}
