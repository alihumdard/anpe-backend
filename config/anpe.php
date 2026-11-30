<?php

/**
 * Agency-level settings that appear on generated documents. Held here, not in
 * the templates, so the official name, signatory and contacts are stated once.
 *
 * The contacts are the specification's G5 placeholders and must be replaced
 * with the real ones before any document goes out.
 */
return [
    'agence' => [
        'nom' => 'Agence Nationale pour la Promotion de l\'Emploi',
        'sigle' => 'ANPE',
        'pays' => 'République du Niger',
        'devise' => 'Fraternité - Travail - Progrès',
        'adresse' => 'Niamey, Niger',
        'telephone' => env('ANPE_TELEPHONE', '+227 00 00 00 00'),
        'email' => env('ANPE_EMAIL', 'contact@exemple.ne'),
        'signataire' => env('ANPE_SIGNATAIRE', 'Le Directeur Général'),
    ],

    // Validity of an ANPE card, in months.
    'carte_validite_mois' => 12,
];
