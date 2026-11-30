{{-- T2 — work visa authorisation. --}}
@extends('documents.layout')

@section('contenu')
    <h1>Autorisation de travail</h1>
    <div class="sous-titre">Visa de travail pour travailleur étranger</div>

    <p>
        Vu la demande déposée par <strong>{{ $employeur }}</strong>, vu les avis
        du Ministère du Travail et du Ministère de l'Intérieur, l'autorisation
        de travail est <strong>accordée</strong> dans les conditions suivantes.
    </p>

    <table class="champs">
        <tr><th>Référence du dossier</th><td>{{ $dossier }}</td></tr>
        <tr><th>Bénéficiaire</th><td>{{ $travailleur }}</td></tr>
        <tr><th>Nationalité</th><td>{{ $nationalite }}</td></tr>
        <tr><th>Numéro de passeport</th><td>{{ $passeport }}</td></tr>
        <tr><th>Employeur</th><td>{{ $employeur }}</td></tr>
        <tr><th>Poste occupé</th><td>{{ $poste }}</td></tr>
        <tr><th>Type de contrat</th><td>{{ $type_contrat }}</td></tr>
        <tr><th>Durée accordée</th><td>{{ $duree_mois }} mois</td></tr>
        <tr><th>Valable du</th><td>{{ $valable_du }} au {{ $valable_au }}</td></tr>
    </table>

    <div class="mention">
        Cette autorisation est strictement limitée à l'employeur et au poste
        mentionnés. Tout changement d'employeur ou de fonction nécessite une
        nouvelle demande. L'employeur informe l'{{ $agence['sigle'] }} de toute
        rupture du contrat.
    </div>
@endsection
