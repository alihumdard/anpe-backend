{{-- T3 — rejection notice. Every decision states its reason. --}}
@extends('documents.layout')

@section('contenu')
    <h1>Notification de rejet</h1>
    <div class="sous-titre">Demande de visa de travail</div>

    <p>
        Après instruction du dossier référencé ci-dessous,
        l'{{ $agence['sigle'] }} informe <strong>{{ $employeur }}</strong> que
        la demande de visa de travail <strong>ne peut être accordée</strong>.
    </p>

    <table class="champs">
        <tr><th>Référence du dossier</th><td>{{ $dossier }}</td></tr>
        <tr><th>Employeur</th><td>{{ $employeur }}</td></tr>
        <tr><th>Travailleur concerné</th><td>{{ $travailleur }}</td></tr>
        <tr><th>Poste</th><td>{{ $poste }}</td></tr>
        <tr><th>Étape de la décision</th><td>{{ $etape }}</td></tr>
        <tr><th>Date de la décision</th><td>{{ $date_decision }}</td></tr>
    </table>

    <p><strong>Motif du rejet</strong></p>
    <div class="mention">{{ $motif }}</div>

    <p>
        L'employeur peut déposer une nouvelle demande après avoir levé le motif
        indiqué, ou contester la décision auprès de la direction de
        l'{{ $agence['sigle'] }} dans un délai de trente jours.
    </p>
@endsection
