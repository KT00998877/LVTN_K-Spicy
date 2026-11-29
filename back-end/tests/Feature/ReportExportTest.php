<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    #[TestWith(['pdf'])]
    #[TestWith(['xlsx'])]
    public function test_manager_downloads_branded_order_report(string $format): void
    {
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('pluck')->with('code')->andReturn(collect(['MANAGER']));
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('roles')->andReturn($roles);
        $user->forceFill(['id' => 1, 'is_active' => true, 'name' => 'Quản lý', 'full_name' => 'Nguyễn Thị Minh Anh']);
        Sanctum::actingAs($user);
        $this->partialMock(ReportService::class)->shouldReceive('buildOrders')->once()->andReturn([
            'count' => 1,
            'total_amount' => 139000.0,
            'rows' => [[
                'code' => 'ORD-20261117-0002', 'status' => 'DELIVERED', 'order_type' => 'ONLINE',
                'customer_name' => 'Thanh Mai', 'waiter_name' => null, 'table_code' => null,
                'placed_at' => '2026-11-17 15:30:00', 'completed_at' => null,
                'subtotal' => 139000.0, 'total_amount' => 139000.0,
            ]],
        ]);

        $response = $this->get("/api/staff/reports/export?type=orders&format={$format}&from=2026-11-01&to=2026-11-25")
            ->assertOk()->assertDownload('orders_2026-11-01_2026-11-25.'.$format);

        if ($format === 'pdf') {
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            return;
        }

        $path = tempnam(sys_get_temp_dir(), 'report-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $workbook = (new Xlsx())->load($path);
            $sheet = $workbook->getActiveSheet();
            $this->assertStringContainsString('Korean Spice House', $sheet->getCell('B1')->getValue());
            $this->assertStringContainsString('Nguyễn Thị Minh Anh', $sheet->getCell('B5')->getValue());
            $this->assertCount(1, $sheet->getDrawingCollection());
            $this->assertSame('A8', $sheet->getFreezePane());
            $this->assertSame('ORD-20261117-0002', $sheet->getCell('A12')->getValue());
            $this->assertSame('n', $sheet->getCell('J12')->getDataType());
            $this->assertEquals(139000, $sheet->getCell('J12')->getValue());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }
}
