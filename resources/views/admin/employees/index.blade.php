<div class="col-xl-12">
    @unless($showDeleted) @include('admin.employees.birthdays') @endunless
    <div class="page-title flex-wrap justify-content-between">
        <div><h4>Employees</h4><p class="text-muted mb-0">Cabang: {{ optional(Auth::user()->branchStore)->name }}</p></div>
        @unless($showDeleted)<button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalAddEmployee">+ Tambah Pegawai</button>@endunless
    </div>
    @if($showDeleted && session('message'))<div class="alert alert-success">{{ session('message') }}</div>@endif
    <div class="card"><div class="card-body">
        <nav class="nav nav-tabs mb-4" aria-label="Daftar pegawai">
            <a class="nav-link{{ !$showDeleted ? ' active' : '' }}" href="{{ route('employees.index') }}" @unless($showDeleted) aria-current="page" @endunless>Daftar Pegawai</a>
            <a class="nav-link{{ $showDeleted ? ' active' : '' }}" href="{{ route('employees.index',['tab'=>'deleted']) }}" @if($showDeleted) aria-current="page" @endif>Dihapus Sementara</a>
        </nav>
        <form id="employeeSearchForm" method="GET" action="{{ route('employees.index') }}" class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            @if($showDeleted)<input type="hidden" name="tab" value="deleted">@endif
            <div class="d-flex align-items-center gap-2">
                <label for="employeePageSize" class="text-muted mb-0">Show</label>
                <select id="employeePageSize" name="per_page" class="form-control" style="width:90px">
                    @foreach([10,25,50,100] as $size)<option value="{{ $size }}" {{ (int)request('per_page',10)===$size ? 'selected':'' }}>{{ $size }}</option>@endforeach
                </select><span class="text-muted">entries</span>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <label for="employeeSearch" class="text-muted mb-0">Search:</label>
                <input id="employeeSearch" name="search" class="form-control" style="max-width:280px" placeholder="Cari nama, kode, atau ID mesin" aria-label="Cari nama, kode, atau ID mesin" value="{{ request('search') }}">
                @if(request('search'))<a href="{{ route('employees.index',$showDeleted ? ['tab'=>'deleted'] : []) }}" class="btn btn-danger light">Reset Search</a>@endif
            </div>
        </form>
        <div class="table-responsive full-data">
            <table class="table table-responsive-lg display dataTablesCard student-tab dataTable no-footer">
                <thead><tr><th>No</th><th>Foto</th><th>Pegawai</th><th class="text-nowrap">ID Mesin</th><th>Tanggal</th><th>Jabatan</th><th>Telepon</th><th>Status</th><th>Aksi</th></tr></thead>
                <tbody>
                    @forelse($employees as $employee)
                        <tr>
                            <td>{{ $employees->firstItem() + $loop->index }}</td>
                            <td>@if(!$showDeleted && $employee->photo_path)<img src="{{ route('employees.photo',[$employee->id,'photo']) }}" alt="Foto {{ $employee->full_name }}" class="rounded" width="70" loading="lazy">@else - @endif</td>
                            <td>
                                <strong class="d-block">{{ $employee->full_name }}</strong>
                                <small class="d-block text-muted">{{ $employee->employee_code }}</small>
                                @if($employee->all_branch)<span class="badge badge-info">Semua cabang</span>@endif
                                @if($employee->note)<small class="d-block text-muted">{{ \Illuminate\Support\Str::limit($employee->note,80) }}</small>@endif
                            </td>
                            <td class="text-nowrap"><strong>{{ $employee->id }}</strong></td>
                            <td class="text-nowrap">
                                <small class="d-block"><span class="text-muted">Lahir:</span> {{ $employee->born ? $employee->born->format('d M Y') : '-' }}</small>
                                <small class="d-block"><span class="text-muted">Mulai:</span> {{ $employee->employment_start_date ? $employee->employment_start_date->format('d M Y') : '-' }}</small>
                                <small class="d-block"><span class="text-muted">Resign:</span> {{ $employee->resign_date ? $employee->resign_date->format('d M Y') : '-' }}</small>
                                <small class="d-block"><span class="text-muted">Lama kerja:</span> {{ $employee->employment_duration }}</small>
                            </td>
                            <td>@if($employee->position_category)<span class="badge badge-primary">{{ optional($positionCategories->get($employee->position_category))->name ?? $employee->position_category }}</span>@else - @endif</td>
                            <td>{{ $employee->phone ?: '-' }}</td>
                            <td>
                                @if($showDeleted)
                                    <span class="badge badge-secondary">Dihapus sementara</span>
                                    <small class="d-block text-muted">{{ $employee->deleted_at->format('d M Y') }}</small>
                                @else
                                    <span class="badge {{ $employee->is_active ? 'badge-success':'badge-secondary' }}">{{ $employee->is_active ? 'Aktif':'Nonaktif' }}</span>
                                @endif
                            </td>
                            <td><div class="d-flex flex-column align-items-start gap-1">
                                @if($showDeleted)
                                    @if(app(\App\Support\RoleFeatureAccess::class)->allowsRoute(Auth::user(),'employees.restore'))
                                        <form method="POST" action="{{ route('employees.restore',$employee->id) }}" onsubmit="return confirm('Pulihkan pegawai ini?')">
                                            @csrf <button type="submit" class="btn btn-sm btn-outline-primary">Pulihkan</button>
                                        </form>
                                    @else
                                        -
                                    @endif
                                    @if(Auth::user()->isOwner())
                                        <form method="POST" action="{{ route('employees.force-delete',$employee->id) }}"
                                            data-delete-detail="{{ $employee->full_name }} (ID Mesin {{ $employee->id }})">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Hapus Permanen</button>
                                        </form>
                                    @endif
                                @else
                                <a class="btn light btn-info btn-xs mb-1" href="{{ route('employees.show',$employee->id) }}">Detail</a>
                                @if(app(\App\Support\RoleFeatureAccess::class)->allowsRoute(Auth::user(),'employee-schedules.calendar'))
                                <a class="btn light btn-primary btn-xs mb-1" href="{{ route('employee-schedules.calendar',$employee->id) }}">Schedule</a>
                                @endif
                                <button type="button" class="btn light btn-warning btn-xs mb-1" data-bs-toggle="modal" data-bs-target="#modalEditEmployee{{ $employee->id }}">Ubah</button>
                                <form class="d-inline" method="POST" action="{{ route('employees.destroy',$employee->id) }}" onsubmit="return confirm('Hapus sementara pegawai ini? Pegawai tidak dapat absen setelah dihapus.')">
                                    @csrf @method('DELETE')<button class="btn light btn-danger btn-xs">Hapus Sementara</button>
                                </form>
                                @endif
                            </div></td>
                        </tr>
                    @empty<tr><td colspan="9" class="text-center">{{ $showDeleted ? 'Tidak ada pegawai yang dihapus sementara.' : 'Belum ada data pegawai.' }}</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3 d-flex flex-wrap justify-content-between align-items-center">
            <div class="text-muted mb-2">Showing {{ $employees->firstItem() ?? 0 }} to {{ $employees->lastItem() ?? 0 }} of {{ $employees->total() }} data</div>
            {{ $employees->links('pagination::bootstrap-4') }}
        </div>
    </div></div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('employeeSearchForm');
        const input = document.getElementById('employeeSearch');
        const pageSize = document.getElementById('employeePageSize');
        const initialSearch = input.value;
        let timer;
        let composing = false;
        let submitted = false;

        function submitSearch() {
            clearTimeout(timer);
            if (submitted) return;
            submitted = true;
            form.submit();
        }

        function scheduleSearch() {
            clearTimeout(timer);
            if (composing || input.value === initialSearch) return;
            timer = setTimeout(submitSearch, 1000);
        }

        input.addEventListener('input', scheduleSearch);
        input.addEventListener('compositionstart', function () {
            composing = true;
            clearTimeout(timer);
        });
        input.addEventListener('compositionend', function () {
            composing = false;
            scheduleSearch();
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.isComposing && !composing) {
                event.preventDefault();
                submitSearch();
            }
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitSearch();
        });
        pageSize.addEventListener('change', submitSearch);
    });
</script>

@unless($showDeleted)
@php
    $modalEmployees = $employees->getCollection();
    if ($editingEmployee && !$modalEmployees->contains('id', $editingEmployee->id)) $modalEmployees = $modalEmployees->concat([$editingEmployee]);
    $openModal = $errors->any() && !old('_employee_id') ? 'modalAddEmployee' : ($editingEmployee ? 'modalEditEmployee'.$editingEmployee->id : null);
@endphp
@include('admin.employees.modal', ['formEmployee'=>null, 'formId'=>'modalAddEmployee', 'restoreInput'=>$errors->any() && !old('_employee_id')])
@foreach($modalEmployees as $modalEmployee)
    @include('admin.employees.modal', ['formEmployee'=>$modalEmployee, 'formId'=>'modalEditEmployee'.$modalEmployee->id, 'restoreInput'=>$errors->any() && (string)old('_employee_id')===(string)$modalEmployee->id])
@endforeach
@if($openModal)
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            new bootstrap.Modal(document.getElementById(@json($openModal))).show();
        });
    </script>
@endif
@endunless
