<div class="col-lg-8"><div class="card"><div class="card-body"><h3>HRD</h3><p>Cabang: {{ optional(Auth::user()->branchStore)->name ?: 'Belum ditentukan' }}</p>
@if(Auth::user()->branch_store_id && optional(Auth::user()->branchStore)->face_enrollment_enabled)
<p>Kelola data pegawai dan absensi untuk cabang aktif.</p>
@if(app(\App\Support\RoleFeatureAccess::class)->allowsRoute(Auth::user(),'employees.index'))<a class="btn btn-primary" href="{{ route('employees.index') }}">Data Pegawai</a>@endif
@else<p>Pengelolaan pegawai belum tersedia untuk cabang ini. Hubungi Owner untuk menentukan cabang dan mengaktifkan Absensi Pegawai.</p>@endif
</div></div></div>
