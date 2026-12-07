{{-- The job seeker's CV.
     Unlike the four agency templates this one carries no reference and no
     QR code: it is the seeker's own account of themselves, not a document
     the agency issues and later verifies.
     DomPDF supports a limited CSS subset, so the layout uses tables. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>CV — {{ $prenom }} {{ $nom }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #1b1b1b; line-height: 1.45; }
        .entete { border-bottom: 2px solid #064d25; padding-bottom: 10px; margin-bottom: 14px; }
        .entete td { vertical-align: top; }
        .nom { font-size: 17pt; font-weight: bold; color: #064d25; }
        .metier { font-size: 10.5pt; color: #444444; }
        .identifiant { font-size: 8.5pt; color: #666666; margin-top: 3px; }
        .coord { font-size: 8.5pt; color: #444444; text-align: right; }
        h2 { font-size: 10.5pt; text-transform: uppercase; letter-spacing: 0.6px;
             color: #064d25; border-bottom: 1px solid #d8d8d8;
             padding-bottom: 3px; margin: 14px 0 7px; }
        .poste { font-weight: bold; }
        .lieu { color: #555555; font-size: 9pt; }
        .periode { color: #666666; font-size: 8.5pt; white-space: nowrap; }
        .desc { color: #444444; font-size: 9pt; margin-top: 2px; }
        table.liste { width: 100%; border-collapse: collapse; }
        table.liste td { padding: 3px 0 7px; vertical-align: top; }
        .resume { background: #f5f7f5; border-left: 3px solid #f28c18;
                  padding: 7px 10px; font-size: 9.5pt; margin-bottom: 4px; }
        .puce { font-size: 9.5pt; padding: 2px 0; }
        .niveau { color: #666666; font-size: 8.5pt; }
        .vide { color: #888888; font-size: 9pt; font-style: italic; }
        .pied { position: fixed; bottom: -12mm; left: 0; right: 0;
                font-size: 7.5pt; color: #777777; text-align: center; }
    </style>
</head>
<body>
    <table class="entete" width="100%">
        <tr>
            <td width="62%">
                <div class="nom">{{ $prenom }} {{ $nom }}</div>
                @if ($metier)
                    <div class="metier">{{ $metier }}</div>
                @endif
                <div class="identifiant">{{ $identifiant }}</div>
            </td>
            <td width="38%" class="coord">
                @if ($email)<div>{{ $email }}</div>@endif
                @if ($telephone)<div>{{ $telephone }}</div>@endif
                @if ($region)<div>{{ $region }}</div>@endif
                @if ($disponibilite)<div>Disponibilité : {{ $disponibilite }}</div>@endif
            </td>
        </tr>
    </table>

    @if ($resume)
        <h2>Profil</h2>
        <div class="resume">{{ $resume }}</div>
    @endif

    <h2>Expériences professionnelles</h2>
    @if (count($experiences))
        <table class="liste">
            @foreach ($experiences as $experience)
                <tr>
                    <td width="76%">
                        <span class="poste">{{ $experience['poste'] }}</span>
                        <span class="lieu">— {{ $experience['entreprise'] }}</span>
                        @if ($experience['description'])
                            <div class="desc">{{ $experience['description'] }}</div>
                        @endif
                    </td>
                    <td width="24%" class="periode" align="right">{{ $experience['periode'] }}</td>
                </tr>
            @endforeach
        </table>
    @else
        <p class="vide">Aucune expérience renseignée.</p>
    @endif

    <h2>Formations</h2>
    @if (count($formations))
        <table class="liste">
            @foreach ($formations as $formation)
                <tr>
                    <td width="76%">
                        <span class="poste">{{ $formation['diplome'] }}</span>
                        <span class="lieu">— {{ $formation['etablissement'] }}</span>
                    </td>
                    <td width="24%" class="periode" align="right">{{ $formation['periode'] }}</td>
                </tr>
            @endforeach
        </table>
    @else
        <p class="vide">Aucune formation renseignée.</p>
    @endif

    <table width="100%">
        <tr>
            <td width="50%" valign="top">
                <h2>Compétences</h2>
                @forelse ($competences as $competence)
                    <div class="puce">
                        {{ $competence['nom'] }}
                        <span class="niveau">· {{ $competence['niveau'] }}</span>
                    </div>
                @empty
                    <p class="vide">Aucune compétence renseignée.</p>
                @endforelse
            </td>
            <td width="50%" valign="top">
                <h2>Langues</h2>
                @forelse ($langues as $langue)
                    <div class="puce">
                        {{ $langue['nom'] }}
                        <span class="niveau">· {{ $langue['niveau'] }}</span>
                    </div>
                @empty
                    <p class="vide">Aucune langue renseignée.</p>
                @endforelse
            </td>
        </tr>
    </table>

    <div class="pied">
        {{ $agence }} — CV généré le {{ $genere_le }} · {{ $identifiant }}
    </div>
</body>
</html>
