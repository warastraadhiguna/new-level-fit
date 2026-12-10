<?php

namespace App\Services;

use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AdmsAttendance
{
    private function db()
    {
        return DB::connection('face_enrollment');
    }

    public static function employeeIdFromPin(string $pin): ?int
    {
        if (!ctype_digit($pin)) {
            return null;
        }
        $id = filter_var(ltrim($pin, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    public static function pinsForEmployeeId(int $employeeId): array
    {
        $pin = (string) $employeeId;
        $pins = [];
        for ($length = strlen($pin); $length <= 32; $length++) {
            $pins[] = str_pad($pin, $length, '0', STR_PAD_LEFT);
        }
        return $pins;
    }

    public function parse(string $body): array
    {
        $timezone = config('face.attendance_timezone');
        $events = [];
        foreach (preg_split('/\r\n|\n|\r/', rtrim($body, "\r\n")) as $line) {
            if ($line === '') {
                continue;
            }
            [$pin, $timestamp, $state, $verification] = array_pad(explode("\t", $line, 5), 4, null);
            if (!preg_match('/\A[0-9]{1,32}\z/', (string) $pin)
                || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $timestamp)
                || !preg_match('/\A[0-9]{1,3}\z/', (string) $state) || (int) $state > 255
                || !preg_match('/\A[0-9]{1,3}\z/', (string) $verification)) {
                throw new InvalidArgumentException('Invalid ATTLOG row.');
            }
            try {
                $time = Carbon::createFromFormat('!Y-m-d H:i:s', $timestamp, $timezone);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Invalid ATTLOG time.', 0, $exception);
            }
            if (!$time || $time->toDateTimeString() !== $timestamp) {
                throw new InvalidArgumentException('Invalid ATTLOG time.');
            }
            $events[] = ['pin' => $pin, 'punched_at' => $timestamp, 'punch_state' => (int) $state];
        }
        return $events;
    }

    public function receive($device, array $events, ?string $stamp): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db, $device, $events, $stamp) {
            $current = $db->table('adms_devices')->where('id', $device->id)->lockForUpdate()->first();
            foreach (array_chunk($events, 100) as $chunk) {
                $rows = array_map(function ($event) use ($current) {
                    return $event + [
                        'device_id' => $current->id,
                        'result' => $event['punched_at'] < $current->accept_from ? 'before_activation' : 'pending',
                    ];
                }, $chunk);
                $db->table('adms_punches')->upsert($rows, ['device_id', 'pin', 'punched_at', 'punch_state'], ['device_id']);
            }
            if ($stamp !== null && count($events) > 0) {
                $next = str_pad(ltrim($stamp, '0'), 20, '0', STR_PAD_LEFT);
                $previous = str_pad(ltrim($current->attlog_stamp, '0'), 20, '0', STR_PAD_LEFT);
                if (strcmp($next, $previous) > 0) {
                    $db->table('adms_devices')->where('id', $current->id)->update(['attlog_stamp' => $stamp]);
                }
            }
        }, 3);
    }

    public function importPending(): int
    {
        $db = $this->db();
        $query = $db->table('adms_punches as p');
        $columns = ['p.id', 'p.punched_at', 'p.punch_state'];
        $ids = (clone $query)->where('p.result', 'pending')->orderBy('p.punched_at')->orderBy('p.punch_state')
            ->orderBy('p.id')->limit(1000)->get($columns);
        $retry = $query->where('p.result', 'missing_check_in')->orderByDesc('p.punched_at')
            ->orderBy('p.id')->limit(1000)->get($columns);
        $imported = 0;
        $ordered = $ids->concat($retry)->sortBy(function ($event) {
            return [$event->punched_at, $event->punch_state, $event->id];
        });
        foreach ($ordered->pluck('id') as $id) {
            $imported += (int) $db->transaction(function () use ($id, $db) {
                $event = $db->table('adms_punches')->where('id', $id)->lockForUpdate()->first();
                if (!$event || !in_array($event->result, ['pending', 'missing_check_in'], true)) {
                    return false;
                }
                $device = $db->table('adms_devices')->where('id', $event->device_id)->first();
                if (!$device) {
                    return $this->finish($id, 'device_unavailable');
                }
                $employeeId = self::employeeIdFromPin($event->pin);
                if ($employeeId === null) {
                    return $this->finish($id, 'employee_unavailable');
                }
                // A conflicting legacy mapping can identify a different person.
                if ($db->table('adms_employee_links')->where('device_id', $device->id)
                    ->whereIn('pin', self::pinsForEmployeeId($employeeId))->where('employee_id', '<>', $employeeId)->exists()) {
                    return $this->finish($id, 'employee_id_conflict');
                }
                $employee = Employee::availableInBranch((int) $device->branch_store_id)
                    ->where('is_active', true)->lockForUpdate()->find($employeeId);
                if (!$employee) {
                    return $this->finish($id, 'employee_unavailable');
                }
                return $this->importPunch($event, $employee, (int) $device->branch_store_id);
            }, 3);
        }
        return $imported;
    }

    private function finish(int $id, string $result, ?int $attendanceId = null): bool
    {
        $this->db()->table('adms_punches')->where('id', $id)
            ->update(['result' => $result, 'attendance_id' => $attendanceId]);
        return $attendanceId !== null;
    }

    private function importPunch($event, Employee $employee, int $branch): bool
    {
        $type = [0 => 'check_in', 1 => 'check_out'][(int) $event->punch_state] ?? null;
        if (!$type) {
            return $this->finish($event->id, 'unsupported_state');
        }

        $db = $this->db();
        $time = Carbon::parse($event->punched_at, config('face.attendance_timezone'));
        $profileId = $db->table('face_attendance_employees')->where('source_employee_id', $employee->id)->value('id');
        $records = $db->table('face_attendance_records')->where('employee_id', $profileId);
        $open = (clone $records)->where('type', 'check_in')
            ->whereBetween('attended_at', [$time->copy()->subHours(36)->toDateTimeString(), $event->punched_at])
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('face_attendance_records as exits')
                    ->whereColumn('exits.employee_id', 'face_attendance_records.employee_id')
                    ->whereColumn('exits.attendance_date', 'face_attendance_records.attendance_date')
                    ->where('exits.type', 'check_out');
            })->latest('attended_at')->first();

        if ($type === 'check_out') {
            if (!$open) {
                return $this->finish($event->id, 'missing_check_in');
            }
            $context = [
                'attendance_date' => $open->attendance_date,
                'schedule_id' => $open->schedule_id,
                'scheduled_start' => $open->scheduled_start,
                'scheduled_end' => $open->scheduled_end,
                'late_minutes' => 0,
                'early_leave_minutes' => $open->scheduled_end
                    ? $this->minutes($time, Carbon::parse($open->scheduled_end, $time->timezone)) : 0,
            ];
        } else {
            $context = $this->arrivalContext($time, $employee, $branch);
            if (is_string($context)) {
                return $this->finish($event->id, $context);
            }
            if ($open || (clone $records)->where('attendance_date', $context['attendance_date'])->where('type', $type)->exists()) {
                return $this->finish($event->id, 'duplicate_or_open_shift');
            }
        }

        if (!$profileId) {
            // Reports join attendance through this table. Hardware users need no face samples.
            $profileId = $db->table('face_attendance_employees')->insertGetId([
                'source_employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'name' => $employee->full_name,
                'department' => $employee->position ?? '',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $attendanceId = $db->table('face_attendance_records')->insertGetId($context + [
            'employee_id' => $profileId,
            'branch_store_id' => $branch,
            'type' => $type,
            'photo_path' => '',
            'face_verified' => false,
            'attended_at' => $event->punched_at,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return $this->finish($event->id, 'imported', $attendanceId);
    }

    private function arrivalContext(Carbon $time, Employee $employee, int $branch)
    {
        $db = $this->db();
        $date = $time->toDateString();
        $schedules = $db->table('employee_shift_schedules')->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$time->copy()->subDay()->toDateString(), $time->copy()->addDay()->toDateString()])
            ->orderBy('starts_at')->get();
        $inWindow = function ($shift) use ($time) {
            return !$shift->is_day_off && $time->between(
                Carbon::parse($shift->starts_at, $time->timezone)->subHours(4),
                Carbon::parse($shift->ends_at, $time->timezone)
            );
        };
        $shift = $schedules->first($inWindow) ?? $schedules->firstWhere('work_date', $date);
        if ($shift) {
            $date = $shift->work_date;
            if (!$employee->all_branch && (int) $shift->branch_store_id !== $branch) {
                return 'wrong_shift_branch';
            }
            if ($shift->is_day_off || !$inWindow($shift)) {
                return $shift->is_day_off ? 'day_off' : 'outside_shift';
            }
        }
        if (($employee->employment_start_date && $date < $employee->employment_start_date->toDateString())
            || ($employee->resign_date && $date > $employee->resign_date->toDateString())) {
            return 'employee_unavailable';
        }
        if ($db->table('employee_attendance_leaves')->where('employee_id', $employee->id)->where('status', 'approved')
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists()) {
            return 'approved_leave';
        }
        return [
            'attendance_date' => $date,
            'schedule_id' => $shift->id ?? null,
            'scheduled_start' => $shift->starts_at ?? null,
            'scheduled_end' => $shift->ends_at ?? null,
            'late_minutes' => $shift ? $this->minutes(
                Carbon::parse($shift->starts_at, $time->timezone)->addMinutes($shift->grace_minutes), $time
            ) : 0,
            'early_leave_minutes' => 0,
        ];
    }

    private function minutes(Carbon $start, Carbon $end): int
    {
        return max(0, (int) floor(($end->timestamp - $start->timestamp) / 60));
    }
}
