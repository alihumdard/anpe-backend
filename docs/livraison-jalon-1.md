# Livraison — Jalon 1

**Plateforme numérique ANPE**
Agence Nationale pour la Promotion de l'Emploi — République du Niger
Décembre 2026

---

## 1. Objet

Ce document accompagne la livraison du jalon 1 de la plateforme numérique de
l'ANPE. Il récapitule ce qui a été réalisé, comment le vérifier, et les
décisions qui restent à prendre par l'agence avant la mise en service.

**Démonstration en ligne : https://apne-stagging.vercel.app**

---

## 2. Ce qui est livré

### 2.1 Conception de l'interface

**48 écrans**, couvrant l'intégralité du périmètre de la version 1.

| Espace | Écrans | Contenu |
|---|---|---|
| Site public | 15 | Accueil, offres d'emploi, employeurs, carte ANPE, visas de travail, à propos, contact, services, actualités, connexion, inscription, activation, vérification |
| Demandeur d'emploi | 7 | Tableau de bord, profil, offres, candidatures, carte, documents, paramètres |
| Employeur | 9 | Tableau de bord, offres, publication, candidats, entreprise, visas, paramètres |
| Agents ANPE | 12 | Tableau de bord, offres, demandeurs, employeurs, candidatures, validation, cartes, visas, supervision, statistiques |
| Administration | 5 | Utilisateurs, rôles, pondérations, circuit des visas, journal d'audit |

L'interface est en français, utilisable sur ordinateur, tablette et téléphone.
Les couleurs, les libellés et les paramètres de l'agence sont centralisés :
aucune valeur n'est écrite en dur dans les écrans.

### 2.2 Base de données

**43 tables** couvrant les données de référence, les comptes et les
habilitations, l'emploi, le rapprochement, la carte ANPE, le circuit des
visas, ainsi que la supervision et le journal d'audit.

Les données de référence sont chargées et vérifiables :

| Donnée | Valeur livrée |
|---|---|
| Régions | 8 |
| Directions régionales | 9 |
| Secteurs d'activité | 12 |
| Niveaux de qualification | 7 |
| Types de contrat | 5 |
| Compétences | 39 |
| Pondérations du rapprochement | 5 critères, **total 100** |
| Étapes du circuit visa | **7 étapes, 15 jours** |
| Pièces obligatoires (visa) | 5 |
| Matrice des habilitations | 56 lignes (7 profils × 8 permissions) |

### 2.3 Paramètres configurables

Conformément au cahier des charges, les trois éléments suivants sont stockés
en base de données et modifiables par un administrateur, **sans intervention
d'un développeur** :

1. **Les pondérations du rapprochement** — compétences 40, expérience 20,
   localisation 15, diplôme 15, disponibilité 10. Le total doit faire 100 ;
   l'interface refuse d'enregistrer toute autre valeur.
2. **Le circuit du visa de travail** — les sept étapes, leurs acteurs et
   leurs délais.
3. **La matrice des habilitations** — qui peut faire quoi, pour les sept
   profils.

### 2.4 Documents générés

Les quatre modèles sont produits en PDF, chacun portant l'en-tête de la
République du Niger, une référence unique et un code QR de vérification :

| Modèle | Document | Déclencheur |
|---|---|---|
| T1 | Accusé de réception | Dépôt d'une demande de visa |
| T2 | Autorisation de travail | Décision favorable |
| T3 | Notification de rejet | Décision défavorable |
| T4 | Carte de demandeur d'emploi | Émission d'une carte |

**Confidentialité du code QR.** Le code ne contient aucune donnée
personnelle. La page publique de vérification confirme l'existence du
document, son type, sa référence et sa date — rien d'autre. Scanner un
document papier ne révèle donc rien sur son titulaire.

### 2.5 Interface de programmation (API)

**39 points d'entrée** développés, dont l'authentification, les offres
d'emploi, les candidatures, la file de validation, les demandeurs d'emploi,
les employeurs, les statistiques et la vérification publique.

Deux règles méritent d'être signalées, car elles ont été vérifiées par des
tests automatisés :

- **Cloisonnement régional** — un agent régional ne voit que les données de
  sa région. Un conseiller de Niamey voit 24 offres sur 60.
- **Motivation des décisions** — refuser une offre ou une candidature sans
  en indiquer la raison est rejeté par le serveur. Chaque décision est
  inscrite au journal d'audit avec son auteur, sa date et ses valeurs avant
  et après.

### 2.6 Documentation

- **Spécifications fonctionnelles** (français, 15 sections) — le
  comportement attendu de la version 1, profils par profils.
- **Schéma de la base de données** — généré à partir de la base réelle, donc
  conforme par construction : 34 tables métier, 48 relations.

---

## 3. Vérifications effectuées

Les contrôles ci-dessous sont automatisés : ils s'exécutent à chaque
modification et signalent toute régression.

| Contrôle | Résultat |
|---|---|
| Tests du serveur | **24 tests, 78 assertions — tous passés** |
| Tests de l'interface | **84 tests — tous passés** |
| Affichage mobile et tablette | 60 contrôles — aucun débordement |
| Pages publiques | 11 pages, aucune erreur |

**Ce que les tests garantissent**

- Une offre en brouillon n'atteint jamais le site public, pas plus qu'une
  offre dont la date limite est passée.
- Un agent régional ne voit que sa région.
- Un refus sans motif est rejeté.
- Un code d'activation ne fonctionne qu'une fois.
- Un mot de passe erroné et une adresse inconnue reçoivent la même réponse,
  afin que le formulaire ne puisse pas servir à découvrir quelles adresses
  possèdent un compte.
- Les quatre modèles produisent bien un PDF, avec le code QR effectivement
  présent.
- La page de vérification ne divulgue aucune donnée personnelle.

---

## 4. Ce que nous attendons de l'ANPE

Quatre décisions relèvent de l'agence et conditionnent la mise en service.
Elles figurent également à la section 15 des spécifications fonctionnelles.

| # | Élément | Valeur provisoire utilisée |
|---|---|---|
| 1 | Coordonnées officielles | `contact@exemple.ne` · `+227 00 00 00 00` |
| 2 | Logo de l'en-tête | Logo générique |
| 3 | Signataire des documents | « Le Directeur Général » |
| 4 | Délais réglementaires du circuit visa | 3 + 5 + 5 + 2 jours |

Les trois premiers points sont centralisés dans la configuration : leur
remplacement prend quelques minutes et n'exige aucune modification des
écrans. Le quatrième provient du document d'architecture et doit être validé
au regard de la réglementation en vigueur.

---

## 5. Périmètre exclu de la version 1

Pour mémoire, conformément aux corrections convenues, les éléments suivants
n'apparaissent ni dans l'interface ni dans les données :

marchés publics et approvisionnements · gestion des stocks et des
immobilisations · carte sans contact (NFC, prévue en version 3) · module
matériel de sécurité (HSM) et signature électronique qualifiée · production
physique des cartes · visa d'études · applications mobiles natives.

---

## 6. Suite des travaux

Le jalon 2 est entamé. L'API est développée à hauteur de 39 points d'entrée,
authentification comprise.

**Point important pour la démonstration.** Les formulaires de la maquette
affichent correctement leur comportement, mais n'enregistrent pas encore les
saisies : la connexion entre les écrans et l'API constitue la prochaine
étape. Une démonstration portera donc utilement sur la structure, la
navigation et le contenu, plutôt que sur la saisie de données.

---

## 7. Comment vérifier

| Élément | Où |
|---|---|
| Interface complète | https://apne-stagging.vercel.app |
| Spécifications fonctionnelles | `docs/specifications-fonctionnelles.md` |
| Schéma de la base | `docs/erd.mmd` |
| Code source — interface | dépôt `apne` |
| Code source — serveur | dépôt `anpe-api` |

Nous restons à votre disposition pour présenter la livraison et recueillir
vos retours.
