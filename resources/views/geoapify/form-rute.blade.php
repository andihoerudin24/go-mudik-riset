{{--
    Form pilih rute: dipakai di halaman /rute dan di modal "Ubah Rute".
    Variabel: $kota, $from (nullable), $to (nullable), $cancel (bool, tampilkan tombol Batal)
--}}
<form class="route-form" method="get" action="{{ route('geoapify.index') }}" id="route-form">
    <div class="fields">
        @foreach (['from' => 'Titik awal', 'to' => 'Titik tujuan'] as $field => $label)
            <div class="field">
                <label for="{{ $field }}">{{ $label }}<span>*</span></label>
                <div class="select">
                    <svg class="pin" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#cc0000" stroke-width="1.8" aria-hidden="true"><path d="M12 21.5s-7-6.1-7-12a7 7 0 0 1 14 0c0 5.9-7 12-7 12z" stroke-linejoin="round"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                    <select id="{{ $field }}" name="{{ $field }}" required>
                        <option value="" disabled @selected(! $from)>Pilih kota</option>
                        @foreach (collect($kota)->sortBy('nama') as $slug => $k)
                            <option value="{{ $slug }}" @selected($slug === ($field === 'from' ? $from : $to))>{{ $k['nama'] }}</option>
                        @endforeach
                    </select>
                    <svg class="chevron" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#1a1a1a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </div>
            </div>
        @endforeach
    </div>

    <div style="display:flex;flex-direction:column;gap:16px">
        <button type="submit" class="btn-submit" id="route-submit">
            <span>Lihat perjalanan saya</span>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 17 6-6 4 4 8-8"/><path d="M15 7h6v6"/></svg>
        </button>
        @if ($cancel ?? false)
            <button type="button" class="btn-cancel" onclick="toggleModal(false)">Batal</button>
        @endif
    </div>
</form>

@push('scripts')
<script>
// Kota asal & tujuan tidak boleh sama, dan tombol baru aktif kalau kedua kota sudah dipilih
function cekFormRute() {
    var asal = document.getElementById('from');
    var tujuan = document.getElementById('to');

    for (var i = 0; i < asal.options.length; i++) {
        var opsi = asal.options[i];
        opsi.disabled = opsi.value === '' || opsi.value === tujuan.value;
    }
    for (var j = 0; j < tujuan.options.length; j++) {
        var opsi2 = tujuan.options[j];
        opsi2.disabled = opsi2.value === '' || opsi2.value === asal.value;
    }

    document.getElementById('route-submit').disabled = !asal.value || !tujuan.value;
}

document.getElementById('from').addEventListener('change', cekFormRute);
document.getElementById('to').addEventListener('change', cekFormRute);
cekFormRute();
</script>
@endpush
