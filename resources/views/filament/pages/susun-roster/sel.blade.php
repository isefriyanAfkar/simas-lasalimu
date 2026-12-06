{{-- Satu sel kisi Susun Roster. Variabel: $kunci, $isi (list EntriRoster), $mc (nama kelompok moving class), $bentrok, $kolomSel, $hariIni, $slot. --}}
@if (isset($bentrok[$kunci]))
    <td class="kisi-sel kisi-bentrok" title="{{ implode(' ', $bentrok[$kunci]) }}">
@elseif ($isi === [] && $mc !== [])
    <td class="kisi-sel kisi-mc">
@else
    <td class="kisi-sel">
@endif
    @foreach ($isi as $entri)
        <div class="isi">
            <span title="{{ $this->labelLengkap($entri) }}">{{ $this->labelSel($entri) }}</span>
            <button type="button" title="Kosongkan" wire:click="mountAction('kosongkanSel', { hari: {{ $hariIni->value }}, jam: {{ $slot->jamKe }}, entri: {{ $entri->getKey() }} })">×</button>
        </div>
    @endforeach

    @if ($isi === [] && $mc !== [])
        <span title="Moving class: {{ implode(', ', $mc) }}">MC</span>
    @endif

    <button type="button" class="tambah" title="Isi jam ini" wire:click="mountAction('isiSel', { hari: {{ $hariIni->value }}, jam: {{ $slot->jamKe }}, kolom: '{{ $kolomSel }}' })">+</button>
</td>
