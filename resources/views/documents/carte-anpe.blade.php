{{-- T4 — the job seeker's ANPE card. Version 1 carries a signed QR only;
     NFC is a Version 3 option. --}}
@extends('documents.layout')

@section('contenu')
    <h1>Carte de demandeur d'emploi</h1>
    <div class="sous-titre">Carte ANPE n° {{ $numero }}</div>

    <table class="champs">
        <tr><th>Numéro de carte</th><td><strong>{{ $numero }}</strong></td></tr>
        <tr><th>Nom et prénom</th><td>{{ $titulaire }}</td></tr>
        <tr><th>Date de naissance</th><td>{{ $date_naissance }}</td></tr>
        <tr><th>Région</th><td>{{ $region }}</td></tr>
        <tr><th>Niveau de qualification</th><td>{{ $qualification }}</td></tr>
        <tr><th>Date d'émission</th><td>{{ $date_emission }}</td></tr>
        <tr><th>Date d'expiration</th><td>{{ $date_expiration }}</td></tr>
    </table>

    <div class="mention">
        Cette carte atteste de l'inscription de son titulaire comme demandeur
        d'emploi auprès de l'{{ $agence['sigle'] }}. Elle est personnelle et
        incessible, et doit être présentée lors de toute démarche auprès des
        services de l'agence.
    </div>
@endsection
