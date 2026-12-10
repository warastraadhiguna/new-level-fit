<?php

namespace App\Http\Controllers;

use App\Services\AdmsAttendance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdmsAttendanceController extends Controller
{
    private function device(Request $request)
    {
        $serial = $request->query('SN');
        $ip = $request->header('X-Adms-Source');
        abort_unless(is_string($serial) && preg_match('/\A[A-Z0-9_-]{1,64}\z/i', $serial)
            && filter_var($ip, FILTER_VALIDATE_IP), 403);
        $deviceTokens = config('face.adms_device_tokens');
        $bridgeSerial = config('face.adms_bridge_serial');
        $token = $deviceTokens[$serial] ?? null;
        if ($deviceTokens === [] && ($bridgeSerial === null || $bridgeSerial === $serial)) {
            $token = config('face.adms_bridge_token');
        }
        abort_unless(is_string($token) && strlen($token) >= 32
            && hash_equals($token, (string) $request->header('X-Adms-Token')), 403);

        $db = DB::connection('face_enrollment');
        $device = $db->table('adms_devices')->where('serial', $serial)->where('source_ip', $ip)->first();
        abort_unless($device && hash_equals($device->serial, $serial), 403);
        $db->table('adms_devices')->where('id', $device->id)->update(['last_seen_at' => now('UTC')]);

        return $device;
    }

    private function plain(string $body, int $status = 200)
    {
        return response($body, $status, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    public function poll(Request $request)
    {
        $this->device($request);
        return $this->plain("OK\n");
    }

    public function data(Request $request, AdmsAttendance $attendance)
    {
        $device = $this->device($request);

        if ($request->isMethod('GET')) {
            if ($request->query('options') !== 'all') {
                return $this->plain("OK\n");
            }
            $timezone = Carbon::now(config('face.attendance_timezone'))->utcOffset();
            return $this->plain(implode("\n", [
                'GET OPTION FROM:'.$device->serial,
                'Stamp='.$device->attlog_stamp,
                'ATTLOGStamp='.$device->attlog_stamp,
                'OpStamp=0',
                'PhotoStamp=0',
                'ErrorDelay=30',
                'Delay=10',
                'TransInterval=1',
                'TransFlag=TransData AttLog',
                'TimeZone='.$timezone,
                'SyncTime=0',
                'Realtime=1',
                '',
            ]));
        }

        // Devices may still send other tables. Never persist images or biometric data.
        if ($request->query('table') !== 'ATTLOG') {
            return $this->plain("OK\n");
        }

        $body = $request->getContent();
        if (strlen($body) > 256 * 1024) {
            return $this->plain("Batch too large\n", 413);
        }
        try {
            $events = $attendance->parse($body);
        } catch (\InvalidArgumentException $exception) {
            return $this->plain("Invalid attendance batch\n", 400);
        }

        $stamp = $request->query('Stamp');
        $stamp = is_string($stamp) && preg_match('/\A[0-9]{1,20}\z/', $stamp) ? $stamp : null;
        $attendance->receive($device, $events, $stamp);

        return $this->plain("OK\r\n");
    }
}
