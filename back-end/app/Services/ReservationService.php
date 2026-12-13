<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Table;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservationService
{
    public const HOLDING_STATUSES = ['PENDING', 'CONFIRMED', 'ARRIVED'];

    private const CONFIRMED_CANCEL_NOTICE_MINUTES = 30;

    public static function busyTableIds(string $date, string $time, ?int $exceptId = null): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, config('reservations.timezone'));
        $end = $start->addMinutes(config('reservations.hold_minutes'));
        $query = Reservation::whereDate('reserved_date', $date)
            ->whereTime('reserved_time', '<=', $end->format('H:i:s'))
            ->whereTime('reserved_time', '>=', $start->subMinutes(config('reservations.hold_minutes'))->format('H:i:s'))
            ->whereIn('status', self::HOLDING_STATUSES);
        if ($exceptId !== null) $query->whereKeyNot($exceptId);
        return $query->pluck('table_id')->all();
    }

    public function availableTimes(string $date, int $guests, ?string $location = null, ?int $exceptId = null): array
    {
        $tables = Table::where('is_active', true)->where('capacity', '>=', $guests)
            ->when($location, fn ($query) => $query->where('location', $location))->get();
        $today = CarbonImmutable::now(config('reservations.timezone'))->toDateString();
        $times = [];
        $open = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.config('reservations.opens_at'), config('reservations.timezone'));
        $close = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.config('reservations.closes_at'), config('reservations.timezone'));
        for ($at = $open; $at->addMinutes(config('reservations.hold_minutes'))->lessThanOrEqualTo($close); $at = $at->addMinutes(30)) {
            $time = $at->format('H:i');
            if (ReservationSchedule::errors($date, $time)) continue;
            $busy = self::busyTableIds($date, $time, $exceptId);
            $available = $tables->contains(fn (Table $table) => !in_array($table->id, $busy, true)
                && ($date !== $today || ($table->status === 'AVAILABLE' && !$table->currentSession()->exists())));
            if ($available) $times[] = $time;
        }
        return $times;
    }

    public function create(array $data, ?int $staffId = null): Reservation
    {
        return DB::transaction(function () use ($data, $staffId) {
            // Lock in a stable order: serializes allocation and retries across all tables.
            $tables = Table::orderBy('id')->lockForUpdate()->get();
            $payload = array_replace(array_fill_keys(['table_id', 'location', 'note'], null), $data);
            unset($payload['request_key']);
            if ($staffId !== null) $payload['staff_id'] = $staffId;
            ksort($payload);
            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
            $existing = Reservation::where('request_key', $data['request_key'])->first();
            if ($existing) {
                if (!hash_equals($existing->request_hash, $hash)) {
                    throw ValidationException::withMessages(['request_key' => ['Mã yêu cầu đã được sử dụng với thông tin khác. Vui lòng tải lại trang.']]);
                }
                return $existing;
            }
            // Time may have advanced while waiting for allocation locks.
            $errors = ReservationSchedule::errors($data['reserved_date'], $data['reserved_time']);
            if ($errors) throw ValidationException::withMessages($errors);
            $table = $this->matchingTables($tables, $data)->first();
            if (!$table) {
                throw ValidationException::withMessages([
                    !empty($data['table_id']) ? 'table_id' : 'guest_count' => ['Không còn bàn phù hợp với số khách, khu vực và thời gian đã chọn. Vui lòng chọn thời gian khác hoặc liên hệ nhà hàng.'],
                ]);
            }
            $reservation = new Reservation([
                'customer_name' => $data['customer_name'], 'customer_phone' => $data['customer_phone'],
                'customer_id' => $data['customer_id'] ?? null,
                'guest_count' => $data['guest_count'], 'reserved_date' => $data['reserved_date'],
                'reserved_time' => $data['reserved_time'].':00', 'table_id' => $table->id,
                'note' => $data['note'] ?? null, 'status' => $staffId === null ? 'PENDING' : 'CONFIRMED',
                'handled_by' => $staffId,
            ]);
            $reservation->request_key = $data['request_key'];
            $reservation->request_hash = $hash;
            $reservation->save();
            return $reservation;
        }, 3);
    }

    public function updateForCustomer(User $customer, int $reservationId, array $data): Reservation
    {
        return $this->updateBooking($reservationId, $data, $customer);
    }

    public function updateForStaff(int $reservationId, array $data): Reservation
    {
        return $this->updateBooking($reservationId, $data);
    }

    private function updateBooking(int $reservationId, array $data, ?User $customer = null): Reservation
    {
        return DB::transaction(function () use ($customer, $reservationId, $data): Reservation {
            $tables = Table::orderBy('id')->lockForUpdate()->get();
            $reservation = Reservation::query()
                ->when($customer, fn ($query) => $query->where('customer_id', $customer->id))
                ->lockForUpdate()
                ->findOrFail($reservationId);

            $allowed = $customer ? ['PENDING'] : ['PENDING', 'CONFIRMED'];
            if (!in_array($reservation->status, $allowed, true)) {
                throw ValidationException::withMessages([
                    'reservation' => [$customer
                        ? 'Ch? c? th? ??i l?ch khi y?u c?u ?ang ch? x?c nh?n.'
                        : 'Ch? c? th? s?a l?ch ch? x?c nh?n ho?c ?? x?c nh?n.'],
                ]);
            }

            $errors = ReservationSchedule::errors($data['reserved_date'], $data['reserved_time']);
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $table = $this->matchingTables($tables, $data, $reservation->id)->first();
            if (!$table) {
                throw ValidationException::withMessages([
                    !empty($data['table_id']) ? 'table_id' : 'guest_count' => ['Không còn bàn phù hợp với số khách, khu vực và thời gian đã chọn.'],
                ]);
            }

            $reservation->fill([
                'guest_count' => $data['guest_count'],
                'reserved_date' => $data['reserved_date'],
                'reserved_time' => $data['reserved_time'].':00',
                'table_id' => $table->id,
                'note' => $data['note'] ?? null,
            ])->save();

            return $reservation->fresh('table');
        }, 3);
    }

    public function availableTables(array $data, ?int $exceptId): Collection
    {
        return $this->matchingTables(Table::orderBy('id')->get(), $data, $exceptId)->values();
    }

    private function matchingTables(Collection $tables, array $data, ?int $exceptId = null): Collection
    {
        $busy = self::busyTableIds($data['reserved_date'], $data['reserved_time'], $exceptId);
        $today = CarbonImmutable::now(config('reservations.timezone'))->toDateString();

        return $tables->filter(function (Table $table) use ($data, $busy, $today): bool {
            if (!empty($data['table_id']) && $table->id !== (int) $data['table_id']) return false;
            if (!empty($data['location']) && $table->location !== $data['location']) return false;
            if (!$table->is_active || $table->capacity < $data['guest_count'] || in_array($table->id, $busy)) return false;

            return $data['reserved_date'] !== $today
                || ($table->status === 'AVAILABLE' && !$table->currentSession()->exists());
        })->sortBy('capacity');
    }

    public static function canCancelForCustomer(Reservation $reservation): bool
    {
        if ($reservation->status !== 'CONFIRMED') {
            return $reservation->status === 'PENDING';
        }

        $timezone = config('reservations.timezone');
        $startsAt = CarbonImmutable::parse($reservation->reserved_date->toDateString().' '.$reservation->reserved_time, $timezone);

        return CarbonImmutable::now($timezone)->lessThanOrEqualTo($startsAt->subMinutes(self::CONFIRMED_CANCEL_NOTICE_MINUTES));
    }

    public function cancelForCustomer(User $customer, int $reservationId): Reservation
    {
        return DB::transaction(function () use ($customer, $reservationId): Reservation {
            $reservation = Reservation::query()
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->findOrFail($reservationId);

            if ($reservation->status === 'CANCELLED') {
                return $reservation->load('table');
            }
            if (!self::canCancelForCustomer($reservation)) {
                throw ValidationException::withMessages([
                    'reservation' => [$reservation->status === 'CONFIRMED'
                        ? 'Bạn cần hủy lịch đã xác nhận trước giờ hẹn ít nhất '.self::CONFIRMED_CANCEL_NOTICE_MINUTES.' phút.'
                        : 'Lịch đặt bàn này không còn có thể hủy trực tuyến.'],
                ]);
            }

            $reservation->update(['status' => 'CANCELLED']);

            return $reservation->fresh('table');
        }, 3);
    }
}
