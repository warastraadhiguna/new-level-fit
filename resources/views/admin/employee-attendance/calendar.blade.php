@php
    $canSchedule=$employee->is_active && $attendanceAccess->allowsRoute(Auth::user(),'employee-schedules.calendar.store');
    $canLeave=$employee->is_active && $attendanceAccess->allowsRoute(Auth::user(),'employee-leaves.calendar.store');
    $canApply=$canSchedule || $canLeave;
    $oldDates=old('_calendar_form') ? old('dates',[]) : (request('date') ? [request('date')] : []);
    $leading=$monthStart->isoWeekday()-1;
    $trailing=(7-(($leading+count($days))%7))%7;
    $monthLabel=$monthStart->copy()->locale('id')->translatedFormat('F Y');
    $leaveLabels=['izin'=>'Izin','cuti'=>'Cuti','sakit'=>'Sakit'];
@endphp
<link href="{{ asset('css/employee-calendar.css') }}?v={{ filemtime(public_path('css/employee-calendar.css')) }}" rel="stylesheet">
@if($canReadAttendance)
<link href="{{ asset('css/employee-attendance-report.css') }}?v={{ filemtime(public_path('css/employee-attendance-report.css')) }}" rel="stylesheet">
@endif
<div class="col-xl-12">
    <div class="page-title flex-wrap justify-content-between">
        <div><h4>Schedule Employee</h4><p class="mb-0">{{ $employee->full_name }} · {{ $employee->employee_code }}</p></div>
        @if($attendanceAccess->allowsRoute(Auth::user(),'employees.index'))<a class="btn btn-outline-primary" href="{{ route('employees.index') }}">Kembali ke Employees</a>@endif
    </div>
    @if(session('message'))<div class="alert alert-success">{{ session('message') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="card"><div class="card-body">
        <div class="d-flex flex-wrap gap-3 align-items-end justify-content-between mb-4">
            <div><h4>{{ $monthLabel }}</h4><p class="text-muted mb-0">{{ $canApply ? 'Pilih tanggal dengan mencentang kalender, lalu pilih aksi.' : 'Jadwal pegawai pada bulan yang dipilih.' }}</p></div>
            <form method="GET" class="d-flex gap-2 align-items-end"><div><label class="form-label" for="calendarMonth">Bulan</label><input type="month" id="calendarMonth" name="month" value="{{ $month }}" required class="form-control"></div><button class="btn btn-primary">Tampilkan</button></form>
        </div>
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
            <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-primary" href="{{ route('employee-schedules.calendar',[$employee->id,'month'=>$monthStart->copy()->subMonth()->format('Y-m')]) }}">← Sebelumnya</a><a class="btn btn-sm btn-outline-primary" href="{{ route('employee-schedules.calendar',[$employee->id,'month'=>$monthStart->copy()->addMonth()->format('Y-m')]) }}">Berikutnya →</a></div>
            @if($canApply)<div class="d-flex flex-wrap gap-2 align-items-center"><span id="calendarSelectionCount" aria-live="polite">0 tanggal dipilih</span><button type="button" id="calendarSelectAll" class="btn btn-sm btn-outline-primary">Pilih semua</button><button type="button" id="calendarClear" class="btn btn-sm btn-outline-secondary">Kosongkan</button><button type="button" id="calendarOpenAction" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#calendarActionModal" disabled>Pilih Aksi</button></div>@endif
        </div>
        @if($canReadAttendance) @include('admin.employee-attendance.timing-legend') @endif
        <div class="employee-calendar-region" role="region" aria-label="Kalender jadwal dan absensi" tabindex="0">
        <div class="employee-calendar{{ $canReadAttendance ? ' employee-calendar-with-attendance' : '' }}">
            @foreach(['Sen','Sel','Rab','Kam','Jum','Sab','Min'] as $weekday)<div class="calendar-weekday">{{ $weekday }}</div>@endforeach
            @for($blank=0;$blank<$leading;$blank++)<div class="calendar-blank" aria-hidden="true"></div>@endfor
            @foreach($days as $day)
            @php
                $allowShift=$canSchedule && !$day['shift_locked'];
                $allowLeave=$canLeave && !$day['locked'] && !$day['recorded'];
                $allowDayOff=$allowShift && !$day['recorded'];
                $row=$day['attendance'];
                $timing=$day['timing'];
            @endphp
            <label class="calendar-day {{ !$allowShift && !$allowLeave ? 'is-locked':'' }}{{ $timing ? ' attendance-timing-'.$timing : '' }}" for="calendarDay{{ $day['day'] }}">
                <span class="calendar-day-top"><strong>{{ $day['day'] }}</strong>
                    <input type="checkbox" id="calendarDay{{ $day['day'] }}" class="calendar-date-choice" name="dates[]" value="{{ $day['date'] }}" form="employeeCalendarForm" aria-label="Pilih tanggal {{ $day['date'] }}"
                        data-can-shift="{{ (int)$allowShift }}" data-can-day-off="{{ (int)$allowDayOff }}" data-can-leave="{{ (int)$allowLeave }}"
                        @if(($allowShift || $allowLeave) && in_array($day['date'],$oldDates,true)) checked @endif @if(!$allowShift && !$allowLeave) disabled @endif>
                </span>
                @if($day['schedule'])<span class="calendar-shift {{ $day['schedule']->is_day_off ? 'is-off':'is-work' }}">{{ $day['schedule']->shift_name }}</span>@if(!$day['schedule']->is_day_off)<small>{{ substr($day['schedule']->starts_at,11,5) }}–{{ substr($day['schedule']->ends_at,11,5) }}</small>@endif @else<small class="text-muted">Belum dijadwalkan</small>@endif
                @if($day['leave'])<span class="calendar-leave">{{ $leaveLabels[$day['leave']->type] ?? $day['leave']->type }} · {{ $day['leave']->status==='approved' ? 'Disetujui':'Menunggu' }}</span>@endif
                @if($row)
                    <small>Masuk {{ $row['check_in'] ? substr($row['check_in'],11,5) : '-' }}</small>
                    <small>Pulang {{ $row['check_out'] ? substr($row['check_out'],11,5) : '-' }}</small>
                    @if($timing)<small class="fw-semibold">{{ \App\Support\AttendanceTiming::LABELS[$timing] }}</small>@endif
                    @if($row['late'])<small>Terlambat {{ $row['late'] }} menit</small>@endif
                    @if($row['early'])<small>Pulang awal {{ $row['early'] }} menit</small>@endif
                    @if($row['status']==='Belum pulang')<small>{{ $row['status'] }}</small>@endif
                @elseif($day['recorded'])
                    <small class="text-muted">Sudah absen</small>
                @endif
                @if($day['foreign'])<small class="text-muted">Cabang lain</small>@endif
            </label>
            @endforeach
            @for($blank=0;$blank<$trailing;$blank++)<div class="calendar-blank" aria-hidden="true"></div>@endfor
        </div>
        </div>
    </div></div>
    <div class="card"><div class="card-body"><h5>Jadwal {{ $monthLabel }}</h5><div class="table-responsive"><table class="table">
        <thead><tr><th>Tanggal</th><th>Shift</th><th>Jam kerja</th><th>Cabang</th><th>Izin/Cuti</th>
        @if($canReadAttendance)<th>Masuk</th><th>Pulang</th><th>Terlambat</th><th>Pulang awal</th><th>Status absensi</th>@endif
        <th>Catatan</th></tr></thead><tbody>
        @forelse(collect($days)->filter(fn($day)=>$day['schedule'] || $day['leave'] || $day['recorded']) as $day)
        @php($row=$day['attendance'])
        <tr @if($day['timing']) class="attendance-timing-row attendance-timing-{{ $day['timing'] }}" @endif>
            <td>{{ $day['date'] }}</td>
            <td>{{ $day['schedule']->shift_name ?? '-' }}@if($day['recorded'] && !$row)<small class="d-block text-muted">Sudah absen</small>@endif</td>
            <td>{{ $day['schedule']->starts_at ?? '-' }}<br>{{ $day['schedule']->ends_at ?? '' }}</td>
            <td>{{ $day['schedule']->branch_name ?? '-' }}</td>
            <td>@if($day['leave']){{ $leaveLabels[$day['leave']->type] ?? $day['leave']->type }}<small class="d-block">{{ $day['leave']->status==='approved' ? 'Disetujui':'Menunggu persetujuan' }}</small>@else - @endif</td>
            @if($canReadAttendance)
                <td class="text-nowrap">{{ $row['check_in'] ?? '-' }}</td>
                <td class="text-nowrap">{{ $row['check_out'] ?? '-' }}</td>
                <td>{{ $row && $row['check_in'] && $row['start'] ? $row['late'].' menit' : '-' }}</td>
                <td>{{ $row && $row['check_out'] && $row['end'] ? $row['early'].' menit' : '-' }}</td>
                <td>
                    @if($day['timing'])
                        <span class="attendance-timing-label attendance-timing-{{ $day['timing'] }}">{{ \App\Support\AttendanceTiming::LABELS[$day['timing']] }}</span>
                        @if($row['status']==='Belum pulang')<small class="d-block">{{ $row['status'] }}</small>@endif
                    @elseif($row)
                        {{ $row['start'] ? $row['status'] : 'Tanpa jadwal' }}
                    @else
                        -
                    @endif
                </td>
            @endif
            <td>{{ $day['schedule']->note ?? ($day['leave']->reason ?? '-') }}</td>
        </tr>
        @empty<tr><td colspan="{{ $canReadAttendance ? 11 : 6 }}">Belum ada jadwal atau pengajuan pada bulan ini.</td></tr>@endforelse
        </tbody></table></div></div></div>
</div>
@if($canApply)
<div class="modal fade" id="calendarActionModal" tabindex="-1" aria-labelledby="calendarActionLabel" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="POST" id="employeeCalendarForm" action="{{ $canSchedule ? route('employee-schedules.calendar.store',$employee->id) : route('employee-leaves.calendar.store',$employee->id) }}">
    @csrf <input type="hidden" name="month" value="{{ $month }}"><input type="hidden" name="_calendar_form" value="1">
    <div class="modal-header"><h5 class="modal-title" id="calendarActionLabel">Atur tanggal pilihan</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
    <div class="modal-body">
        <p id="calendarSelectedDates" class="small"></p>
        <div class="mb-3"><label class="form-label" for="calendarOperation">Aksi</label><select class="form-control" name="operation" id="calendarOperation">
            @foreach(($canSchedule ? ['shift'=>'Tambah / ganti shift','libur'=>'Libur'] : []) + ($canLeave ? ['izin'=>'Ajukan izin','cuti'=>'Ajukan cuti','sakit'=>'Ajukan sakit'] : []) as $value=>$label)<option value="{{ $value }}" {{ old('operation')===$value ? 'selected':'' }}>{{ $label }}</option>@endforeach
        </select></div>
        <div class="mb-3" id="calendarTemplateField"><label class="form-label" for="calendarTemplate">Template shift</label><select class="form-control" name="template_id" id="calendarTemplate"><option value="">Pilih shift</option>@foreach($templates as $template)<option value="{{ $template->id }}" {{ (string)old('template_id')===(string)$template->id ? 'selected':'' }}>{{ $template->name }} · {{ substr($template->start_time,0,5) }}–{{ substr($template->end_time,0,5) }}</option>@endforeach</select></div>
        <div class="mb-3"><label class="form-label" for="calendarNote">Catatan / alasan izin</label><textarea class="form-control" name="note" id="calendarNote" maxlength="2000">{{ old('note') }}</textarea></div>
        <p class="small text-muted" id="calendarActionHint"></p>
    </div>
    <div class="modal-footer"><button type="submit" class="btn btn-primary" id="calendarSave">Simpan</button><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button></div>
</form>
</div></div></div>
<script>
window.employeeCalendarConfig={scheduleUrl:@json($canSchedule ? route('employee-schedules.calendar.store',$employee->id) : null),leaveUrl:@json($canLeave ? route('employee-leaves.calendar.store',$employee->id) : null),reopen:@json($errors->any() && (bool)old('_calendar_form'))};
</script>
<script src="{{ asset('js/employee-calendar.js') }}?v={{ filemtime(public_path('js/employee-calendar.js')) }}" defer></script>
@endif
