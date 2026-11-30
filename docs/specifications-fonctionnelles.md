# Spécifications fonctionnelles — Plateforme numérique ANPE

**Agence Nationale pour la Promotion de l'Emploi — République du Niger**
Version 1 · Jalon 1 · Décembre 2026

---

## 1. Objet du document

Ce document décrit le comportement attendu de la version 1 de la plateforme
numérique de l'ANPE. Il sert de référence commune à l'agence, à l'équipe de
conception et à l'équipe de développement, et fait foi en cas de divergence
d'interprétation entre les maquettes et le code.

Il décrit **ce que la plateforme fait**. Les choix techniques qui le permettent
relèvent du document d'architecture logicielle ; le schéma de la base figure
dans `docs/erd.mmd`.

### 1.1 Périmètre de la version 1

Sont couverts : la publication et la consultation des offres d'emploi,
l'inscription et le profil des demandeurs d'emploi, l'espace employeur, le
rapprochement automatique entre profils et offres, la carte ANPE, le circuit
du visa de travail, la supervision des agents et l'administration de la
plateforme.

Sont **explicitement exclus** de la version 1, et ne doivent apparaître ni dans
l'interface ni dans les données de démonstration :

- la gestion des marchés publics et des approvisionnements ;
- la gestion des stocks et des immobilisations ;
- la carte sans contact (NFC), réservée à la version 3 ;
- le module matériel de sécurité (HSM) et la signature électronique qualifiée ;
- la production physique des cartes ;
- le visa d'études, la version 1 ne traitant que le visa de travail ;
- les applications mobiles natives.

### 1.2 Langue

L'interface est en français. L'anglais et le haoussa sont prévus pour une
version ultérieure ; le sélecteur de langue les affiche désactivés avec la
mention « Bientôt ».

---

## 2. Profils d'utilisateurs

La plateforme reconnaît sept profils. Un compte porte exactement un profil, et
une région qui détermine le périmètre des données auxquelles il accède.

| Profil | Rôle | Périmètre |
|---|---|---|
| Demandeur d'emploi | S'inscrit, publie son profil, postule, demande sa carte | Ses propres données |
| Employeur | Publie des offres, consulte des candidatures, dépose des demandes de visa | Ses propres données |
| Conseiller emploi | Valide les comptes et les offres, accompagne les demandeurs | Sa région |
| Agent visas | Instruit les dossiers de visa de travail | National |
| Représentant ministériel | Rend un avis sur les dossiers de visa | National, dossiers de visa uniquement |
| Directeur | Supervise les agents, consulte les statistiques, rend la décision finale | National |
| Administrateur | Gère les comptes, les paramètres et le journal d'audit | National |

### 2.1 Matrice des habilitations

La matrice est **stockée en base** et modifiable par l'administrateur depuis
l'écran *Administration › Rôles et permissions*. Elle n'est pas figée dans le
code. État initial livré :

| Permission | Admin | Directeur | Conseiller | Agent visas | Repr. min. | Demandeur | Employeur |
|---|---|---|---|---|---|---|---|
| Gérer les comptes agents | ✔ | | | | | | |
| Valider les comptes | ✔ | ✔ | ✔ | | | | |
| Valider les offres | ✔ | ✔ | ✔ | | | | |
| Rechercher des candidats | ✔ | ✔ | ✔ | | | | ✔ |
| Émettre une carte | ✔ | ✔ | ✔ | | | ✔ | |
| Traiter les visas | ✔ | ✔ | | ✔ | ✔ | | |
| Superviser les agents | ✔ | ✔ | | | | | |
| Consulter les statistiques | ✔ | ✔ | ✔ | ✔ | | | |

---

## 3. Site public

Accessible sans authentification.

### 3.1 Pages

| Page | Contenu |
|---|---|
| Accueil | Présentation de l'agence, quatre portes d'entrée, services, chiffres clés, partenaires |
| Offres d'emploi | Liste paginée, recherche plein texte, filtres région / secteur / type de contrat |
| Détail d'une offre | Description, compétences attendues, employeur, bouton de candidature |
| Employeurs | Présentation des services offerts aux entreprises |
| Carte ANPE | Présentation de la carte et de ses usages |
| Visas de travail | Présentation du circuit et des pièces à fournir |
| À propos | Missions et organisation de l'agence |
| Contact | Coordonnées et formulaire |
| Actualités | Communications de l'agence |
| Vérification | Contrôle de l'authenticité d'un document ou d'une carte |

### 3.2 Règle de confidentialité de la page de vérification

La page de vérification est publique. Elle confirme **uniquement** qu'un
document existe, son type, sa référence et sa date d'émission. Elle n'affiche
aucune donnée personnelle : ni nom, ni numéro de passeport, ni employeur. Un
code inconnu reçoit une réponse « code invalide » sans autre précision.

### 3.3 Exigence de performance

Les pages publiques sont pré-rendues et doivent s'afficher en moins de trois
secondes sur une connexion 3G.

---

## 4. Inscription et accès

### 4.1 Inscription d'un demandeur d'emploi

Le demandeur saisit son identité, ses coordonnées, sa région et son niveau de
qualification. Le compte est créé au statut **En attente de validation**. Il ne
donne accès à aucune fonctionnalité tant qu'un conseiller ne l'a pas validé.

### 4.2 Inscription d'un employeur

L'employeur saisit l'identité de l'entreprise, son secteur, son numéro
d'identification et les coordonnées d'un responsable. Le compte est créé **En
attente de validation** et instruit par un conseiller.

### 4.3 Activation par code

Un compte créé par un agent, pour le compte d'un usager, est activé par un code
à usage unique. Le code a une durée de validité limitée et devient inutilisable
après le premier usage. Seule l'empreinte du code est conservée : le code en
clair n'est jamais stocké.

### 4.4 Validation d'un compte

Le conseiller consulte les comptes en attente, examine les pièces et **valide**
ou **rejette**. Un rejet exige un motif, qui est transmis à l'usager. Chaque
décision est inscrite au journal d'audit.

---

## 5. Espace demandeur d'emploi

| Écran | Fonction |
|---|---|
| Tableau de bord | Candidatures en cours, offres recommandées, état de la carte |
| Mon profil | Identité, expériences, formations, compétences, langues |
| Offres | Liste des offres avec le score de correspondance |
| Mes candidatures | Suivi du statut de chaque candidature |
| Mes documents | Dépôt et suivi des pièces justificatives |
| Ma carte ANPE | Demande, état et téléchargement de la carte |

### 5.1 Candidature

Le demandeur postule depuis une offre. Une candidature passe par les statuts
**Reçue → En cours d'examen → Présélectionnée → Retenue** ou **Non retenue**.
Chaque changement est horodaté et conservé, afin que l'historique complet reste
consultable.

### 5.2 Carte ANPE

Un demandeur dont le compte est validé demande sa carte. La carte porte un
numéro unique, une date d'émission, une date d'expiration (douze mois) et un
code QR de vérification. Elle est délivrée en PDF. Une carte peut être
**suspendue** ou **révoquée** avec motif ; la page de vérification cesse alors
de la confirmer.

---

## 6. Espace employeur

| Écran | Fonction |
|---|---|
| Tableau de bord | Offres publiées, candidatures reçues, demandes de visa |
| Mes offres | Liste et gestion des offres |
| Publier une offre | Formulaire de dépôt |
| Candidats | Candidatures reçues, avec score de correspondance |
| Mon entreprise | Informations de l'entreprise |
| Visas de travail | Dépôt et suivi des demandes |

### 6.1 Publication d'une offre

Une offre déposée est au statut **Brouillon** puis **En attente de validation**.
Elle n'est visible du public qu'une fois **Publiée** par un conseiller. Un refus
exige un motif. Une offre expirée passe en **Archivée** et quitte la liste
publique sans être supprimée.

---

## 7. Rapprochement automatique

À chaque modification d'un profil ou d'une offre, la plateforme calcule un score
de correspondance de 0 à 100.

| Critère | Pondération initiale |
|---|---|
| Compétences | 40 |
| Expérience | 20 |
| Localisation | 15 |
| Diplôme | 15 |
| Disponibilité | 10 |
| **Total** | **100** |

Les pondérations sont modifiables par l'administrateur. **La somme doit être
égale à 100** : l'interface refuse l'enregistrement dans le cas contraire. Le
détail du calcul est conservé avec le score, afin qu'un agent puisse expliquer
à un usager pourquoi un rapprochement a été proposé.

---

## 8. Visa de travail

### 8.1 Circuit

Le circuit comporte sept étapes. Il est **configurable** : l'administrateur peut
modifier les libellés, les acteurs et les délais depuis l'écran
*Administration › Circuit des visas*.

| # | Étape | Acteur | Délai cible |
|---|---|---|---|
| 1 | Dépôt de la demande | Employeur | — |
| 2 | Contrôle des pièces | Plateforme (automatique) | — |
| 3 | Instruction ANPE | Agent visas | 3 jours |
| 4 | Avis du Ministère du Travail | Représentant ministériel | 5 jours |
| 5 | Avis du Ministère de l'Intérieur | Représentant ministériel | 5 jours |
| 6 | Décision finale | Directeur | 2 jours |
| 7 | Délivrance du visa | Plateforme (automatique) | — |

**Délai total cible : 15 jours ouvrés.**

### 8.2 Pièces à fournir

Passeport, diplôme, contrat de travail, casier judiciaire, justificatif de
l'entreprise. Toutes sont obligatoires. L'étape 2 vérifie leur présence avant
de transmettre le dossier à l'instruction.

### 8.3 Règles de traitement

- Toute action est horodatée, attribuée à son auteur et **non modifiable après
  coup**. Une correction se fait par une nouvelle action, jamais par
  réécriture.
- Un rejet ou une demande de complément exige un motif.
- Un dossier qui dépasse son délai cible est signalé à l'agent et au directeur.

---

## 9. Supervision des agents

Le directeur consulte l'activité de chaque agent : comptes validés, offres
validées, dossiers traités, délai moyen de traitement, heures de connexion et
de déconnexion. Un rapport quotidien est produit automatiquement en fin de
journée et adressé à la direction.

La supervision porte sur l'activité professionnelle mesurable. Elle ne
constitue pas une surveillance du poste de travail.

---

## 10. Administration

| Écran | Fonction |
|---|---|
| Utilisateurs | Création, modification, désactivation des comptes |
| Rôles et permissions | Matrice des habilitations (§2.1) |
| Pondérations du matching | Critères et poids (§7) |
| Circuit des visas | Étapes, acteurs et délais (§8.1) |
| Journal d'audit | Consultation et export |

### 10.1 Journal d'audit

Chaque action sensible est consignée : auteur, rôle, action, module, entité
concernée, valeurs avant et après, adresse IP, résultat et criticité. **Le
journal est en ajout seul** : une entrée ne peut être ni modifiée ni supprimée,
y compris par un administrateur.

---

## 11. Documents générés

Quatre modèles sont produits en PDF. Chacun porte l'en-tête de la République du
Niger, la référence du document, la signature du directeur et un code QR de
vérification.

| Modèle | Document | Déclencheur |
|---|---|---|
| T1 | Accusé de réception | Dépôt d'une demande de visa |
| T2 | Autorisation de travail | Décision favorable |
| T3 | Notification de rejet | Décision défavorable |
| T4 | Carte de demandeur d'emploi | Émission d'une carte |

### 11.1 Référencement

Chaque document reçoit une référence unique de la forme
`ANPE/<type>/<année>/<numéro>`, par exemple `ANPE/AV/2026/00017`.

### 11.2 Code de vérification

Le code QR renvoie vers la page publique de vérification. Il contient un jeton
opaque et **aucune donnée personnelle** : la lecture du code sur un document
papier ne révèle rien de plus que ce que la page de vérification choisit
d'afficher (§3.2). Un document révoqué cesse d'être confirmé.

---

## 12. Statuts

| Famille | Valeurs |
|---|---|
| Compte | En attente · Validé · Rejeté · Désactivé |
| Offre | Brouillon · En attente · Publiée · Rejetée · Archivée |
| Candidature | Reçue · En cours d'examen · Présélectionnée · Retenue · Non retenue |
| Document | À fournir · Déposé · Validé · Refusé |
| Dossier de visa | En cours · Complément demandé · Accordé · Rejeté |
| Carte | Active · Expirée · Suspendue · Révoquée |

---

## 13. Exigences transverses

- **Traçabilité** — toute décision porte son auteur, sa date et son motif.
- **Cloisonnement régional** — un agent régional ne voit que les données de sa
  région. Le changement de profil ou de région vide le cache de l'interface,
  afin qu'aucune donnée d'un périmètre ne subsiste dans un autre.
- **Accessibilité** — navigation complète au clavier, contrastes conformes,
  libellés explicites.
- **Responsive** — les écrans sont utilisables sur ordinateur, tablette et
  téléphone.
- **Aucune donnée en dur** — libellés dans le fichier de traduction, couleurs
  dans les jetons de thème, paramètres de l'agence dans la configuration.

---

## 14. Données de référence livrées

8 régions · 9 directions · 12 secteurs d'activité · 7 niveaux de qualification ·
5 types de contrat · 39 compétences · 5 critères de pondération (total 100) ·
7 étapes de visa (15 jours) · 5 pièces obligatoires · 56 lignes d'habilitation
(7 profils × 8 permissions).

---

## 15. Réserves

Les éléments suivants restent à arrêter par l'agence avant la mise en service :

1. **Coordonnées officielles** — le téléphone et l'adresse électronique sont
   des valeurs d'attente (`+227 00 00 00 00`, `contact@exemple.ne`) et doivent
   être remplacés.
2. **Logo et sceau** — le logo de l'en-tête est provisoire.
3. **Signataire** — l'intitulé « Le Directeur Général » doit être confirmé.
4. **Délais réglementaires** — les délais du §8.1 proviennent du document
   d'architecture et doivent être validés au regard de la réglementation.
