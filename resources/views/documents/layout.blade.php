{{-- Shared frame for the four document templates (T1-T4).
     DomPDF supports a limited CSS subset, so the layout uses tables rather
     than flex or grid. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $reference }}</title>
    <style>
        @page { margin: 18mm 16mm 20mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #1b1b1b; line-height: 1.45; }
        .entete { border-bottom: 2px solid #064d25; padding-bottom: 8px; margin-bottom: 16px; }
        .entete td { vertical-align: top; }
        .pays { font-size: 8.5pt; text-transform: uppercase; letter-spacing: 0.6px; color: #444444; }
        .devise { font-size: 8pt; font-style: italic; color: #666666; }
        .agence { font-size: 12pt; font-weight: bold; color: #064d25; }
        .sigle { font-size: 9pt; color: #444444; }
        .ref { font-size: 9pt; color: #444444; }
        h1 { font-size: 14pt; text-align: center; text-transform: uppercase;
             letter-spacing: 0.8px; margin: 0 0 4px; color: #064d25; }
        .sous-titre { text-align: center; font-size: 9pt; color: #666666; margin-bottom: 16px; }
        table.champs { width: 100%; border-collapse: collapse; margin: 10px 0 14px; }
        table.champs th, table.champs td { border: 1px solid #d8d8d8; padding: 5px 8px; text-align: left; }
        table.champs th { width: 38%; background: #f5f7f5; font-weight: normal; color: #444444; }
        .mention { background: #f5f7f5; border-left: 3px solid #f28c18;
                   padding: 8px 11px; margin: 12px 0; font-size: 9.5pt; }
        .signature { margin-top: 22px; text-align: right; }
        .signature .nom { font-weight: bold; margin-top: 30px; }
        .qr { margin-top: 16px; border-top: 1px solid #e2e2e2; padding-top: 10px; }
        .qr td { vertical-align: middle; }
        .qr img { width: 78px; height: 78px; }
        .qr .aide { font-size: 7.5pt; color: #666666; padding-left: 10px; }
        .pied { position: fixed; bottom: -14mm; left: 0; right: 0;
                font-size: 7.5pt; color: #777777; text-align: center; }
    </style>
</head>
<body>
    <table class="entete" width="100%">
        <tr>
            <td width="62%">
                <div class="pays">{{ $agence['pays'] }}</div>
                <div class="devise">{{ $agence['devise'] }}</div>
                <div class="agence">{{ $agence['nom'] }}</div>
                <div class="sigle">{{ $agence['sigle'] }}</div>
            </td>
            <td width="38%" align="right">
                <div class="ref">Référence : <strong>{{ $reference }}</strong></div>
                <div class="ref">Date : {{ $genere_le }}</div>
            </td>
        </tr>
    </table>

    @yield('contenu')

    <div class="signature">
        <div>{{ $agence['adresse'] }}, le {{ $genere_le }}</div>
        <div class="nom">{{ $agence['signataire'] }}</div>
    </div>

    <table class="qr" width="100%">
        <tr>
            <td width="88"><img src="{{ $qr }}" alt="Code de vérification"></td>
            <td class="aide">
                <strong>Vérification de l'authenticité</strong><br>
                Scannez ce code ou rendez-vous sur la page de vérification du
                portail ANPE. Le code ne contient aucune donnée personnelle.
            </td>
        </tr>
    </table>

    <div class="pied">
        {{ $agence['nom'] }} — {{ $agence['telephone'] }} — {{ $agence['email'] }}
    </div>
</body>
</html>
