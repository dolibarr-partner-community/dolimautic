# DOLIMAUTIC FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

Synchronisation des contacts Dolibarr avec Mautic (Osden 2026 / Dolibarr 22, PHP 8.2 - 8.4, Mautic 7.2.1).

Les contacts des catégories associées à des segments Mautic sont envoyés à Mautic et rangés dans ces segments ; les désabonnements, les rebonds et les contacts créés dans Mautic redescendent dans Dolibarr. Détail des fonctionnalités : page `FEATURES` du wiki GitLab du module.

## Installation

1. Déposer le module dans `htdocs/custom/dolimautic` (ou l'installer depuis l'archive par Accueil → Configuration → Modules → Déployer un module externe).
2. Activer les modules **Tiers** et **Catégories**, puis **Dolimautic** (famille Opendsi).
3. Donner aux utilisateurs concernés les droits du module (voir « Écrans et droits »). Les pages de réglage restent réservées aux administrateurs.
4. La tâche planifiée « Synchronisation Mautic » (toutes les heures) est livrée **désactivée** : l'activer dans Accueil → Configuration → Tâches planifiées une fois le réglage vérifié.

### Mise à jour

Les menus d'un module sont posés à son activation : après chaque mise à jour, **désactiver puis réactiver** Dolimautic (Accueil → Configuration → Modules). Réglages, correspondances et suivi des contacts sont conservés.

## Écrans et droits

| Écran | Où | Droit |
|---|---|---|
| Synchronisation (bouton « Synchroniser maintenant ») | Outils → Synchronisation Mautic | « Lancer la synchronisation Mautic et gérer les correspondances » |
| Correspondances (catégorie de contacts → segment Mautic) | Outils → Synchronisation Mautic → Correspondances | « Lancer la synchronisation Mautic et gérer les correspondances » |
| Contrôle Mautic (contacts ignorés ou en erreur, « Réessayer ») | Outils → Synchronisation Mautic → Contrôle Mautic | « Consulter la liste de contrôle Mautic » et lecture des contacts ; « Réessayer » demande aussi le droit de lancer |
| Réglage (connexion, champs, paquets, remontée des créations) | Accueil → Configuration → Modules → Dolimautic | administrateur |

Les trois pages de la zone « Synchronisation Mautic » partagent un en-tête à onglets ; chaque onglet n'apparaît qu'aux utilisateurs qui ont le droit de l'ouvrir. Un utilisateur qui n'a que le droit de consulter la liste de contrôle arrive directement sur celle-ci.

## Créer les identifiants OAuth2 dans Mautic

Dans Mautic, avec un compte administrateur :

1. **Activer l'API** : Réglages (roue dentée) → Configuration → Réglages de l'API → « API activée ? » = **Oui**, enregistrer. L'authentification HTTP Basic n'est pas nécessaire.
2. **Créer les identifiants** : Réglages → Identifiants API → Nouveau → protocole **OAuth 2**, nom `Dolibarr`, URI de redirection : l'adresse de Dolibarr (champ obligatoire du formulaire, non utilisé par le module).
3. Relever la **clé publique** (identifiant client, au format `1_…`, à recopier entière) et la **clé secrète** (secret client).

Le module utilise le mode OAuth2 `client_credentials` : le jeton d'accès, valable environ une heure, est demandé et renouvelé automatiquement.

## Réglage

Accueil → Configuration → Modules → Dolimautic → Paramètres :

- **Adresse de Mautic** : `https://…` (adresse publique). **Identifiant client** et **secret client** : ceux créés ci-dessus. Le secret est stocké chiffré et n'est jamais réaffiché (laisser le champ vide le conserve).
- **Tester la connexion** : vérifie l'adresse et les identifiants.
- **Sous-catégories**, **champs envoyés** (l'adresse mail l'est toujours), **taille des paquets** (1 à 200, 50 par défaut).
- **Origine Mautic** : catégorie posée sur les contacts créés depuis Mautic (créée automatiquement si aucune n'est choisie).
- **Créer dans Dolibarr les contacts créés dans Mautic** et **date de reprise** : seuls les contacts créés dans Mautic après cette date redescendent ; reculer la date les reprend.
- **Changer l'adresse de Mautic** ouvre une fenêtre à deux choix : « Même Mautic (nouvelle adresse) » garde tout le suivi ; « Autre instance Mautic » le remet à zéro, et les contacts déjà membres d'un segment dans la nouvelle instance ne seront jamais retirés de ce segment par le module. Vider l'adresse arrête le module sans perdre le suivi.

Les associations catégorie → segment se font dans Outils → Synchronisation Mautic → **Correspondances**.

## Ce que contient le journal

- Le **secret client** n'est jamais écrit au journal (la demande de jeton passe par un appel propre au module qui ne journalise que l'hôte et le code HTTP).
- Au niveau **INFO** ou plus détaillé, le journal de Dolibarr contient, par l'appel distant du cœur, le **jeton d'accès** (en-tête `Authorization: Bearer`, valable environ une heure) et les **données de contact envoyées** à Mautic (adresse, nom, champs choisis). Au niveau DEBUG, les requêtes SQL du suivi contiennent aussi les adresses.
- **Recommandation en production** : journal au niveau **WARNING** (Accueil → Configuration → Modules → Journaux).
- Chaque passage écrit une ligne de bilan (chiffres seuls, sans adresse ni nom).

## Limites connues

- **Pays** : Mautic 7.2.1 n'accepte que les noms anglais de sa propre liste. Le module traduit les libellés Dolibarr vers cette liste ; 9 pays absents de Mautic (Féroé, Samoa américaines…) partent vides. Une autre version de Mautic peut refuser d'autres noms : le contact passe alors en erreur avec le motif renvoyé par Mautic.
- Les textes de refus renvoyés par Mautic sont affichés tels quels (en anglais), entre guillemets.
- Synchronisation **périodique** (tâche planifiée ou bouton), pas en temps réel : les webhooks Mautic ne sont pas utilisés.
- Pas de correspondance catégorie → étiquette Mautic.
- Une seule synchronisation à la fois ; un onglet fermé en cours de passage garde le verrou jusqu'à 30 minutes.
- Un contact créé dans Mautic sans nom reçoit son adresse comme nom dans Dolibarr.
- Un contact présent dans un segment avant le module n'en est jamais retiré par le module.

## Licenses

GPLv3 or (at your option) any later version. See file COPYING for more information.
