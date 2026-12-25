{{-- An exported table of indicators (§10). DomPDF supports a limited CSS
     subset, so this is plain tables and borders. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $titre }}</title>
    <style>
        @page { margin: 14mm 12mm 16mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #1b1b1b; }
        .entete { border-bottom: 2px solid #064d25; padding-bottom: 6px; margin-bottom: 12px; }
        .agence { font-size: 11pt; font-weight: bold; color: #064d25; }
        .sigle { font-size: 8pt; color: #444444; }
        h1 { font-size: 12pt; margin: 0 0 2px; color: #064d25; }
        .genere { font-size: 8pt; color: #666666; margin: 0 0 12px; }
        table.donnees { width: 100%; border-collapse: collapse; }
        table.donnees th, table.donnees td {
            border: 1px solid #d8d8d8; padding: 4px 6px; text-align: left;
        }
        table.donnees th { background: #f0f4f1; color: #064d25; font-size: 8pt; }
        table.donnees tr:nth-child(even) td { background: #fafbfa; }
        .vide { color: #777777; font-style: italic; padding: 10px 0; }
        .pied { position: fixed; bottom: -8mm; left: 0; right: 0;
                font-size: 7.5pt; color: #888888; }
    </style>
</head>
<body>
    <table class="entete" width="100%">
        <tr>
            <td>
                <div class="agence">{{ $agence['sigle'] }}</div>
                <div class="sigle">{{ $agence['nom'] }}</div>
            </td>
        </tr>
    </table>

    <h1>{{ $titre }}</h1>
    <p class="genere">Généré le {{ $genere_le }} — {{ count($rows) }} ligne(s)</p>

    @if (count($rows) === 0)
        <p class="vide">Aucune donnée pour ce périmètre.</p>
    @else
        <table class="donnees">
            <thead>
                <tr>
                    @foreach ($headings as $heading)
                        <th>{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($row as $cell)
                            <td>{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="pied">{{ $agence['nom'] }}</div>
</body>
</html>
