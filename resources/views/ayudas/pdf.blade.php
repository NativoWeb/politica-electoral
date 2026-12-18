<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }}</title>
    <style>
        @page { margin: 14mm 12mm 18mm 12mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #1a1a2e; margin: 0; }
        .banda { background: #003B71; color: #fff; padding: 11pt 16pt; }
        .banda table { width: 100%; border-collapse: collapse; }
        .banda td { vertical-align: middle; padding: 0; }
        .banda .logo { width: 70pt; text-align: right; }
        .banda .logo img { height: 44pt; }
        .banda h1 { font-size: 17pt; margin: 0; line-height: 1.2; }
        .banda .grupo { font-size: 11pt; margin-top: 3pt; color: #dbe6f2; }
        .datos { margin: 9pt 2pt 8pt; }
        .generado { font-size: 10pt; color: #4b5563; }
        .total { font-size: 22pt; font-weight: bold; color: #003B71; margin: 6pt 0 0; }
        .total span { font-size: 12pt; font-weight: normal; color: #1a1a2e; }
        h2 { font-size: 11pt; color: #003B71; margin: 9pt 0 3pt; }
        .filtros { font-size: 10pt; word-wrap: break-word; }
        .estados { border-collapse: collapse; width: 100%; font-size: 10pt; }
        .estados td { padding: 3pt 6pt; border: 0.5pt solid #d6dbe3; width: 25%; }
        .estados td b { font-size: 13pt; color: #003B71; }
        .lista { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 9pt; margin-bottom: 6pt; }
        .lista thead { display: table-header-group; }
        .lista th { background: #003B71; color: #fff; text-align: left; font-size: 9pt; padding: 5pt 5pt; }
        .lista td { padding: 4pt 5pt; border-bottom: 0.5pt solid #d6dbe3; vertical-align: top; word-wrap: break-word; overflow: hidden; }
        .lista tr { page-break-inside: avoid; }
        .lista tr.par td { background: #f1f4f8; }
        .lista th.num, .lista td.num { width: 28pt; text-align: right; }
        .lista td.num { color: #4b5563; }
        .lista td.fecha { width: 62pt; }
        .lista td.estado { width: 84pt; }
        .prio { color: #b45309; font-weight: bold; font-size: 8pt; }
        .vacio { font-size: 12pt; margin-top: 20pt; }
    </style>
</head>
<body>
    <div class="banda">
        <table>
            <tr>
                <td>
                    <h1>{{ $titulo }}</h1>
                    @if($grupo)
                        <div class="grupo">{{ $grupo }}</div>
                    @endif
                </td>
                @if($logo)
                    <td class="logo"><img src="{{ $logo }}" alt=""></td>
                @endif
            </tr>
        </table>
    </div>

    <div class="datos">
        <div class="generado">{{ $generado }}</div>

        <div class="total">{{ number_format($total, 0, ',', '.') }} <span>{{ $total === 1 ? 'ayuda' : 'ayudas' }}</span></div>

        <h2>Filtros</h2>
        <div class="filtros">{{ $filtros ? implode(' · ', $filtros) : 'Ninguno: todas las ayudas.' }}</div>

        <h2>Por estado</h2>
        <table class="estados">
            <tr>
                @foreach($porEstado as $e)
                    <td><b>{{ number_format($e['n'], 0, ',', '.') }}</b> {{ $e['etiqueta'] }}</td>
                @endforeach
            </tr>
        </table>
    </div>

    {{-- Tables of 50 rows: one long table, split page by page, takes DomPDF about 1.6 times the memory. --}}
    @foreach($bloques as $bloque)
        <table class="lista">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Municipio</th>
                    <th>Solicitante</th>
                    <th>Para quién</th>
                    <th>Tipo</th>
                    <th>Entidad</th>
                    <th class="fecha">Fecha</th>
                    <th class="estado">Estado</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bloque as $i => $fila)
                    <tr @class(['par' => $i % 2 === 1])>
                        <td class="num">{{ $i + 1 }}</td>
                        <td>{{ $fila['municipio'] }}</td>
                        <td>{{ $fila['solicitante'] }}</td>
                        <td>{{ $fila['para'] }}</td>
                        <td>{{ $fila['tipo'] }}</td>
                        <td>{{ $fila['entidad'] }}</td>
                        <td class="fecha">{{ $fila['fecha'] }}</td>
                        <td class="estado">{{ $fila['estado'] }}@if($fila['prioritaria'])<div class="prio">★ Prioritaria</div>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach
    @if(! $bloques)
        <div class="vacio">No hay ayudas con estos filtros.</div>
    @endif
</body>
</html>
