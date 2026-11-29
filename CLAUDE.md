# Dolimautic

Dolibarr module (Opendsi): synchronisation des contacts Dolibarr avec Mautic.

- **Dolibarr / Osden**: 22 (`need_dolibarr_version` 22.0)
- **PHP**: 8.2 - 8.4
- **Module number**: 163160 (family `Opendsi`)
- **License**: GPLv3
- **Branches**: `2026_rc` (release candidate), work on `new_b1-dolimautic`

See `htdocs/custom/CLAUDE.md` for the standard module structure and skill references (`dolibarr:*`).

## Arborescence livree

| Chemin | Role |
|---|---|
| `core/modules/modDolimautic.class.php` | Descripteur : numero, droits (lancer, liste de controle), menus (Outils seulement : parent + Correspondances + Controle ; les menus ne sont reposes qu'a la reactivation), constantes, tache planifiee (livree desactivee) |
| `admin/setup.php` | Reglage (admin) : connexion OAuth2, champs envoyes, paquets, remontee des creations ; changement d'adresse Mautic : « meme Mautic » (jeton seul) ou « autre instance » (suivi remis a zero) |
| `admin/about.php`, `core/tpl/about.tpl.php`, `css/about.css`, `img/` | Page A propos et visuels du gabarit |
| `sync.php`, `ajax/sync.php` | Page « Synchronisation Mautic » (menu Outils, droit lancer ; un lecteur du controle seul est renvoye vers `control.php`) et point d'appel par paquets |
| `segments.php` | Sous-menu Outils > Synchronisation Mautic > Correspondances (droit lancer) : categorie -> segment. Ex-`admin/segments.php` (#13) |
| `control.php` | Sous-menu Outils > Synchronisation Mautic > Controle Mautic (droit liste de controle) : contacts ignores ou en erreur, « Reessayer » |
| `class/mauticclient.class.php` | Seul client de l'API Mautic (OAuth2, REST v1) |
| `class/dolimauticrules.class.php` | Regles pures (perimetre, empreinte, plan de segments, champs) |
| `class/dolimauticsync.class.php` | Moteur unique : tache planifiee et bouton, etapes start/dnc/push/orphans/import/finish |
| `class/dolimautictracking.class.php`, `class/dolimauticsegment.class.php` | Tables de suivi `llx_dolimautic_contact` et `llx_dolimautic_segment` |
| `class/dolimauticcontacts.class.php` | Ecritures sur les contacts Dolibarr (desabonnement, creation depuis Mautic) |
| `class/dolimauticlock.class.php` | Verrou d'execution (une synchronisation a la fois) |
| `class/actions_dolimautic.class.php` | Crochet de la fiche contact (etat Mautic) |
| `lib/dolimautic.lib.php` | Onglets du reglage et de la zone « Synchronisation Mautic » (selon droits), libelles des champs, motifs, badges |
| `sql/` | Tables et index |
| `langs/{fr_FR,en_US}/dolimautic.lang` | Traductions (`dolimautic@dolimautic`) |
| `test/AllTests.php`, `test/unit/` | Tests unitaires (sans Dolibarr ni reseau) |
| `test/probes/` | Sondes de l'API Mautic, reservees au banc (refusent toute adresse non locale) |
| `.opendsi/` | Wiki clone localement (ignore par git, ne jamais l'effacer) |

## Conventions

- Regles metier pures (classes sans Dolibarr), testees sans Dolibarr ni reseau.
- Un seul client Mautic (une classe), tous les appels HTTP passent par lui.
- Un seul moteur de synchronisation, appele par le cron et par les actions manuelles.
- Securite, multicompany, SQL, traductions : suivre les skills `dolibarr:security`, `dolibarr:multicompany`, `dolibarr:module-setup`, `dolibarr:translation`.
- Finir chaque tache par `dolibarr:verification` (`check-module.sh`, `php -l`).

## Tests

PHPUnit 11 ne charge que la classe `AllTests` du fichier passe : les tests vivent dans des traits inclus par `test/AllTests.php`.

```bash
docker run --rm -v ~/git/dolimautic:/app -w /app git-registry.open-dsi.fr/opendsi/ci-templates:php-8.2-test phpunit ./test/AllTests.php
```

## Documentation

Developer and technical documentation for this module (features, architecture, implementation notes) lives on the module's GitLab wiki, not in this repo. Do not create a `FEATURES.md` here.

Use `/opendsi:wiki` to create or update the module's GitLab wiki page.
