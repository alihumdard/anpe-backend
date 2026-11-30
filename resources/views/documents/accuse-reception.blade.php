{{-- T1 — acknowledgement of a work visa application. --}}
@extends('documents.layout')

@section('contenu')
    <h1>Accusé de réception</h1>
    <div class="sous-titre">Demande de visa de travail</div>

    <p>
        L'{{ $agence['sigle'] }} accuse réception de la demande de visa de
        travail déposée par <strong>{{ $employeur }}</strong> en faveur de la
        personne désignée ci-dessous.
    </p>

    <table class="champs">
        <tr><th>Référence du dossier</th><td>{{ $dossier }}</td></tr>
        <tr><th>Employeur</th><td>{{ $employeur }}</td></tr>
        <tr><th>Travailleur</th><td>{{ $travailleur }}</td></tr>
        <tr><th>Nationalité</th><td>{{ $nationalite }}</td></tr>
        <tr><th>Poste</th><td>{{ $poste }}</td></tr>
        <tr><th>Date de dépôt</th><td>{{ $date_depot }}</td></tr>
        <tr><th>Réponse attendue au plus tard</th><td>{{ $date_reponse }}</td></tr>
    </table>

    <div class="mention">
        Le présent accusé de réception ne vaut pas autorisation de travail. Il
        atteste uniquement du dépôt du dossier et de son enregistrement par
        l'{{ $agence['sigle'] }}. L'instruction suit le circuit réglementaire
        en sept étapes.
    </div>
@endsection
