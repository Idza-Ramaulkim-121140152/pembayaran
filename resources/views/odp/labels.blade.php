<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Label ODP A4</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; font: 8pt "DejaVu Sans", sans-serif; color: #111; }
        .sheet { position: relative; height: 295mm; }
        .label { position: absolute; width: 93.6mm; height: 53.6mm; border: .2mm dashed #888; overflow: hidden; }
        .heading { position: absolute; top: 1.4mm; left: 3mm; width: 88mm; height: 11mm; border-bottom: .4mm solid #111; }
        .name { font-weight: bold; line-height: 1.1; width: 72mm; word-wrap: break-word; }
        .badge { position: absolute; top: 1mm; right: 0; padding: .6mm 2mm; background: #111; color: white; font-weight: bold; }
        .qr { position: absolute; top: 13.5mm; left: 1mm; width: 33mm; height: 33mm; }
        .details { position: absolute; top: 14mm; left: 35mm; width: 56mm; font-size: 7.5pt; line-height: 1.28; word-wrap: break-word; }
        .details div { margin-bottom: .6mm; }
        .compact { font-size: 6.6pt; }
        .footer { position: absolute; top: 47mm; left: 3mm; width: 88mm; border-top: .25mm solid black; padding-top: 1mm; font-size: 7pt; text-align: center; }
    </style>
</head>
<body>
@foreach ($sheets as $sheet)
    <div class="sheet" @if (!$loop->first) style="page-break-before: always" @endif>
        @foreach ($sheet as $label)
            @php
                $n = $loop->index;
                $size = mb_strlen($label['name']) <= 21 ? 14 : (mb_strlen($label['name']) <= 42 ? 10 : 6);
            @endphp
            <div class="label" style="left: {{ 10 + ($n % 2) * 96 }}mm; top: {{ 9.5 + intdiv($n, 2) * 56 }}mm">
                <div class="heading">
                    <div class="badge">ODP</div>
                    <div class="name" style="font-size: {{ $size }}pt">{{ $label['name'] }}</div>
                </div>
                <img class="qr" src="{{ $label['qr'] }}" alt="QR">
                <div class="details {{ mb_strlen($label['area'].$label['olt'].$label['pon'].$label['location']) > 85 ? 'compact' : '' }}">
                    <div><b>{{ $label['ports'] }} PORT</b> · Rasio {{ $label['ratio'] }}</div>
                    <div><b>Lokasi</b> {{ Str::limit($label['location'], 48) }}</div>
                    <div><b>Wilayah</b> {{ Str::limit($label['area'], 46) }}</div>
                    <div><b>OLT / PON</b> {{ Str::limit($label['olt'], 18) }} · {{ Str::limit($label['pon'], 21) }}</div>
                    <div><b>GPS</b> {{ $label['gps'] }}</div>
                </div>
                <div class="footer"><b>RUMAH KITA NETWORK</b> · Pindai QR untuk kelola port</div>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
