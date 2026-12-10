<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeShiftAttendance
{
    public function records(int $employee, string $date)
    {
        // Callers hold the same employee lock used by the ADMS importer.
        $db = DB::connection('face_enrollment');
        return $db->table('face_attendance_records')->where('attendance_date', $date)
            ->whereIn('employee_id', $db->table('face_attendance_employees')->select('id')->where('source_employee_id', $employee))
            ->lockForUpdate()->get();
    }

    public function validate($records, bool $dayOff, int $branch, bool $hasSchedule, string $date): void
    {
        if ($records->isEmpty()) {
            return;
        }
        if ($dayOff) {
            throw ValidationException::withMessages(['attendance' => 'Tanggal '.$date.' sudah memiliki absensi. Pilih shift bekerja.']);
        }
        if (!$hasSchedule && !$records->contains(fn ($record) => (int) $record->branch_store_id === $branch)) {
            throw ValidationException::withMessages(['attendance' => 'Tambahkan shift tanggal '.$date.' dari cabang tempat pegawai absen.']);
        }
    }

    public function apply($records, int $scheduleId, array $schedule): void
    {
        if ($records->isEmpty()) {
            return;
        }
        $db = DB::connection('face_enrollment');
        $timezone = config('face.attendance_timezone', 'Asia/Jakarta');
        $start = Carbon::parse($schedule['starts_at'], $timezone);
        $end = Carbon::parse($schedule['ends_at'], $timezone);
        $lateAfter = $start->copy()->addMinutes($schedule['grace_minutes']);

        foreach ($records as $record) {
            $time = Carbon::parse($record->attended_at, $timezone);
            $db->table('face_attendance_records')->where('id', $record->id)->update([
                'schedule_id' => $scheduleId,
                'scheduled_start' => $start->toDateTimeString(),
                'scheduled_end' => $end->toDateTimeString(),
                'late_minutes' => $record->type === 'check_in' ? $this->minutes($lateAfter, $time) : 0,
                'early_leave_minutes' => $record->type === 'check_out' ? $this->minutes($time, $end) : 0,
                'updated_at' => now(),
            ]);
        }
    }

    private function minutes(Carbon $from, Carbon $to): int
    {
        return max(0, (int) floor(($to->timestamp - $from->timestamp) / 60));
    }
}
