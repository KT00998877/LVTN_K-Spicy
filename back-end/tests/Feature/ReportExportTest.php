<?php

namespace Tests\Feature;

use App\Models\{Order, User};
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_range_includes_the_entire_last_vietnamese_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'Asia/Ho_Chi_Minh'));
        foreach ([
            'BEFORE' => '2026-10-31 16:59:59',
            'START' => '2026-10-31 17:00:00',
            'LAST-MORNING' => '2026-11-29 17:00:00',
            'LAST-EVENING' => '2026-11-30 16:59:59',
            'AFTER' => '2026-11-30 17:00:00',
        ] as $code => $utc) {
            Order::create([
                'code' => $code, 'order_type' => 'TAKEAWAY', 'status' => 'COMPLETED',
                'subtotal' => 85000, 'total_amount' => 85000, 'placed_at' => $utc,
            ]);
        }

        $service = app(ReportService::class);
        $range = $service->resolveRange('2026-11-01', '2026-11-30');
        $this->assertSame(['LAST-EVENING', 'LAST-MORNING', 'START'],
            array_column($service->buildOrders($range['from'], $range['to'])['rows'], 'code'));
        $singleDay = $service->resolveRange('2026-11-30', '2026-11-30');
        $report = $service->buildOrders($singleDay['from'], $singleDay['to']);
        $this->assertSame(['LAST-EVENING', 'LAST-MORNING'], array_column($report['rows'], 'code'));
        $this->assertSame(170000.0, $report['total_amount']);
        $crossMonth = $service->resolveRange('2026-11-30', '2026-12-01');
        $this->assertSame(['AFTER', 'LAST-EVENING', 'LAST-MORNING'],
            array_column($service->buildOrders($crossMonth['from'], $crossMonth['to'])['rows'], 'code'));
    }

    #[TestWith(['pdf'])]
    #[TestWith(['xlsx'])]
    public function test_manager_downloads_branded_order_report(string $format): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 20:00:00', 'Asia/Ho_Chi_Minh'));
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

        $response = $this->get("/api/staff/reports/export?type=orders&format={$format}&from=2026-11-01&to=2026-11-30")
            ->assertOk()->assertDownload('orders_2026-11-01_2026-11-30.'.$format);

        if ($format === 'pdf') {
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            return;
        }

        $path = tempnam(sys_get_temp_dir(), 'report-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $workbook = (new Xlsx())->load($path);
            $sheet = $workbook->getActiveSheet();
            $this->assertStringContainsString(config('app.restaurant_name'), $sheet->getCell('B1')->getValue());
            $this->assertSame('Kỳ báo cáo 01/11/2026 – 30/11/2026', $sheet->getCell('B4')->getValue());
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
