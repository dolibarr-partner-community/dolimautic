# Changelog pour DOLIMAUTIC, module pour [DOLIBARR ERP CRM](https://www.dolibarr.org)

Le format du fichier est basé sur [Tenez un ChangeLog](http://keepachangelog.com/fr/1.0.0/).

## [Non Distribué]

## [22.1.1] - 29-11-2026

### Modifié
- Exemple neutre dans l'aide du réglage « Inclure les contacts des sous-catégories » (#15)

**Mise à jour depuis 22.1.0** : remplacer les fichiers du module. Ni le schéma, ni les menus, ni les réglages ne changent : aucune réactivation n'est nécessaire.

## [22.1.0] - 13-10-2026

### Modifié
- Menu Outils → « Synchronisation Mautic » regroupe deux sous-menus : « Correspondances » (associations catégorie → segment, auparavant onglet Segments du réglage) et « Contrôle Mautic » (auparavant dans le menu Contacts, qui n'a plus d'entrée du module) ; en-tête à onglets commun aux trois pages, chaque onglet montré selon les droits (#13)
- Les correspondances sont ouvertes au droit « Lancer la synchronisation » (consultation, ajout, suppression) au lieu des seuls administrateurs ; le réglage du module reste réservé aux administrateurs (#13)
- Réglage des sous-catégories renommé « Inclure les contacts des sous-catégories », avec une aide au survol et un exemple (#14)
- Un utilisateur qui n'a que le droit « Consulter la liste de contrôle » voit l'entrée « Synchronisation Mautic » et arrive sur la liste de contrôle (#13)

### Mise à jour
- Les menus d'un module sont posés à son activation : **désactiver puis réactiver le module** après la mise à jour (réglages, correspondances et suivi sont conservés). L'ancienne adresse `admin/segments.php` n'existe plus.

## [22.0.0] - 13-10-2026

### Ajouté
- Droits « Lancer la synchronisation » et « Consulter la liste de contrôle », tables de suivi (#2)
- Page de réglage : connexion à Mautic en OAuth2 (identifiant et secret client, secret chiffré), champs envoyés (adresse mail seule possible), taille des paquets, remontée des créations avec date de reprise et catégorie « Origine Mautic », test de connexion avec la cause de l'échec et, quand Mautic a répondu, son code HTTP ; connexion à Mautic par le proxy sortant déclaré dans Dolibarr ; changer l'adresse de Mautic demande s'il s'agit du même Mautic (suivi conservé, seule la connexion est renouvelée) ou d'une autre instance (suivi remis à zéro, contacts rattachés par leur adresse ; les membres déjà présents dans les segments de la nouvelle instance ne seront jamais retirés par le module) ; vider l'adresse arrête le module sans perdre le suivi (#3)
- Onglet Segments : correspondance des catégories de contacts et des segments Mautic, segment supprimé signalé ; supprimer une correspondance retire du segment, au passage suivant, les contacts que le module y a ajoutés (#4)
- Envoi des contacts des catégories associées vers Mautic : création ou rattachement par adresse, segments ajoutés et retirés, doublons et contacts hors périmètre ignorés, « ne plus contacter » ; un contact supprimé dans Dolibarr est retiré des segments posés par le module et n'est jamais recréé depuis Mautic (#5)
- Désabonnements et rebonds de Mautic redescendus en « ne plus envoyer de courriel » pour toutes les fiches portant l'adresse ; contacts créés dans Mautic après la date de reprise créés ou rattachés dans Dolibarr, avec la catégorie « Origine Mautic » et les catégories associées à leurs segments ; un contact que Dolibarr refuse de créer passe en erreur dans la liste de contrôle sans bloquer les suivants (#6)
- Tâche planifiée (désactivée à l'installation) et page « Synchronisation Mautic » du menu Outils, ouverte au droit « Lancer la synchronisation », par paquets avec barre de progression ; une seule synchronisation à la fois ; bilan au journal (#7)
- Liste de contrôle des contacts ignorés ou en erreur avec « Réessayer », état Mautic sur la fiche contact (#8)

### Sécurité
- Le secret client n'est jamais écrit au journal ; au niveau INFO ou plus, le journal contient le jeton d'accès (valable environ une heure) et les données envoyées à Mautic

[Non Distribué]: https://git.open-dsi.fr/dolibarr-extension/dolimautic/compare/22.1.1...HEAD
[22.1.1]: https://git.open-dsi.fr/dolibarr-extension/dolimautic/compare/22.1.0...22.1.1
[22.1.0]: https://git.open-dsi.fr/dolibarr-extension/dolimautic/compare/22.0.0...22.1.0
[22.0.0]: https://git.open-dsi.fr/dolibarr-extension/dolimautic/commits/22.0.0
