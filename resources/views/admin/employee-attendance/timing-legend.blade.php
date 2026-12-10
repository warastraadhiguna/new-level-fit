<div class="d-flex flex-wrap align-items-center gap-2 mb-3" aria-label="Keterangan warna absensi">
    <strong>Keterangan warna</strong>
    @foreach(['late'=>'Merah','early'=>'Kuning','on-time'=>'Hijau','late-early'=>'Ungu'] as $timing=>$color)
        <span class="attendance-timing-label attendance-timing-{{ $timing }}">{{ $color }}: {{ \App\Support\AttendanceTiming::LABELS[$timing] }}</span>
    @endforeach
</div>
