<div class="col-xl-12">
    <h4>Log Mesin ADMS</h4>
    @include('admin.employee-attendance.navigation')
    <div class="card">
        <div class="card-body">
            <form action="{{ route('employee-attendance.device-logs') }}" method="GET" class="row g-3 align-items-end mb-4">
                <div class="col-sm-4 col-md-3">
                    <label for="deviceLogDate" class="form-label">Tanggal</label>
                    <input id="deviceLogDate" type="date" name="date" value="{{ $date }}" class="form-control" required>
                </div>
                <div class="col-sm-4 col-md-3">
                    <label for="deviceLogPin" class="form-label">User ID mesin</label>
                    <input id="deviceLogPin" type="text" name="pin" value="{{ $pin }}" class="form-control" inputmode="numeric" maxlength="32" pattern="[0-9]{1,32}">
                </div>
                <div class="col-auto"><button type="submit" class="btn btn-primary">Filter</button></div>
            </form>
            @php
                $results = [
                    'pending' => ['Menunggu impor', 'warning'],
                    'imported' => ['Masuk rekap', 'success'],
                    'test_only' => ['Percobaan', 'secondary'],
                    'before_activation' => ['Sebelum aktivasi', 'secondary'],
                    'missing_check_in' => ['Belum ada pasangan Masuk', 'warning'],
                    'duplicate_or_open_shift' => ['Masuk berulang / shift masih terbuka', 'secondary'],
                    'unsupported_state' => ['Status mesin tidak didukung', 'secondary'],
                    'employee_unavailable' => ['ID pegawai tidak tersedia di cabang ini', 'secondary'],
                    'employee_id_conflict' => ['ID berbeda dari pemetaan lama', 'warning'],
                    'wrong_shift_branch' => ['Shift di cabang lain', 'secondary'],
                    'day_off' => ['Jadwal libur', 'secondary'],
                    'outside_shift' => ['Di luar jam shift', 'secondary'],
                    'approved_leave' => ['Izin disetujui', 'secondary'],
                ];
            @endphp
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Waktu mesin</th><th>User ID</th><th>Pegawai</th><th>Mesin</th><th>Jenis</th><th>Status rekap</th></tr></thead>
                    <tbody>
                        @forelse($logs as $log)
                            @php
                                [$label, $color] = $log->result === 'pending' && !$log->full_name
                                    ? ['ID pegawai belum ditemukan', 'warning']
                                    : ($results[$log->result] ?? ['Perlu diperiksa', 'secondary']);
                            @endphp
                            <tr>
                                <td class="text-nowrap">{{ \Carbon\Carbon::parse($log->punched_at, config('face.attendance_timezone'))->format('d/m/Y H:i:s') }}</td>
                                <td>{{ $log->pin }}</td>
                                <td>{{ $log->full_name ?? '-' }}@if($log->employee_status)<small class="d-block text-muted">{{ $log->employee_status }}</small>@endif</td>
                                <td>{{ $log->serial }}</td>
                                <td>{{ [0 => 'Masuk', 1 => 'Pulang'][$log->punch_state] ?? ('Kode '.$log->punch_state) }}</td>
                                <td><span class="badge badge-{{ $color }}">{{ $label }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center">Belum ada log mesin sesuai filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $logs->links('pagination::bootstrap-4') }}
        </div>
    </div>
</div>
