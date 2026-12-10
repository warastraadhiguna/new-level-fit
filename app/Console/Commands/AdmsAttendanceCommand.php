<?php

namespace App\Console\Commands;

use App\Services\AdmsAttendance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AdmsAttendanceCommand extends Command
{
    protected $signature = 'attendance:adms {action : register, status, or import}
        {serial?} {--ip=} {--branch=}';
    protected $description = 'Register ADMS devices and import their attendance logs';

    public function handle(AdmsAttendance $attendance): int
    {
        $action = $this->argument('action');
        $serial = (string) $this->argument('serial');
        $db = DB::connection('face_enrollment');
        if ($action === 'import') {
            $this->info($attendance->importPending().' attendance records imported.');
            return 0;
        }

        if ($action !== 'status' && !preg_match('/\A[A-Z0-9_-]{1,64}\z/i', $serial)) {
            return $this->failWith('Enter a valid device serial.');
        }
        if ($action === 'register') {
            $ip = $this->option('ip');
            $branch = filter_var($this->option('branch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!filter_var($ip, FILTER_VALIDATE_IP) || !$branch
                || !DB::table('branch_stores')->where('id', $branch)->exists()) {
                return $this->failWith('Enter an IP and an existing branch ID.');
            }
            if ($db->table('adms_devices')->where('serial', $serial)->exists()) {
                return $this->failWith('This serial is already registered.');
            }
            $db->table('adms_devices')->insert([
                'serial' => $serial,
                'source_ip' => $ip,
                'branch_store_id' => $branch,
                'accept_from' => now(config('face.attendance_timezone'))->toDateTimeString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->info('Device registered. Earlier punches will not be imported.');
            return 0;
        }
        if ($action === 'status') {
            $devices = $db->table('adms_devices')->when($serial !== '', function ($query) use ($serial) {
                $query->where('serial', $serial);
            })->get();
            $this->table(['Serial', 'Branch', 'IP', 'Import from (local)', 'Last seen (UTC)'], $devices->map(function ($device) {
                return [$device->serial, $device->branch_store_id, $device->source_ip, $device->accept_from, $device->last_seen_at];
            })->all());
            foreach ($devices as $device) {
                $rows = $db->table('adms_punches')->where('device_id', $device->id)
                    ->select('pin', 'punch_state', 'result')->selectRaw('COUNT(*) as total')
                    ->groupBy('pin', 'punch_state', 'result')->orderBy('pin')->get();
                if ($rows->isNotEmpty()) {
                    $this->line($device->serial);
                    $this->table(['PIN', 'State', 'Result', 'Total'], $rows->map(function ($row) {
                        return [$row->pin, $row->punch_state, $row->result, $row->total];
                    })->all());
                }
            }
            return 0;
        }
        return $this->failWith('Unknown action.');
    }

    private function failWith(string $message): int
    {
        $this->error($message);
        return 1;
    }
}
