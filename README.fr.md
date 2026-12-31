# Rehearsal

**Essayer un changement dans l'admin de votre site Symfony avant la production.**

Rehearsal ajoute à votre admin une section qui liste les changements proposés pour le
site (une mise à jour de dépendances, une correction, une nouvelle page), chacun avec
ses notes, ce qu'il faut vérifier et ses résultats de tests. Pour chacun : **Valider**
(avec un commentaire facultatif) ou **Refuser avec un commentaire**. Une validation
émet un événement que votre application écoute pour fusionner et déployer ; Rehearsal
se contente d'enregistrer la décision.

Il est fait pour une copie du site construite depuis une branche (une préproduction,
un bac à sable) : vous ouvrez son admin, essayez le changement pour de vrai, et
décidez là.

Pas de préproduction, ou pas de tests ? `rehearsal:try` fabrique la copie, et un robot
compare le site avant et après : pages, connexion, formulaires. Voir
[Essayer une branche dans une copie](#essayer-une-branche-dans-une-copie).

*English documentation: [README.md](README.md)*

```bash
composer require acencyril/rehearsal-bundle
```

PHP 8.1+, Symfony 6.4, 7 ou 8.

---

## Le fonctionnement

1. Quelque chose écrit les changements proposés dans `.rehearsal/changes.json` sur la
   branche : une personne, un script, ou [Uplift](https://github.com/acencyril/uplift-bundle)
   (`uplift:apply --rehearsal=.rehearsal/changes.json`).
2. La branche est déployée sur une copie. `rehearsal:sync` (ou la première visite de
   la section) repère les nouveaux changements, envoie l'e-mail récapitulatif s'il est
   activé et, en mode `auto`, valide ceux dont les tests sont passés.
3. Vous ouvrez la section, essayez chaque changement et décidez. Chaque décision est
   écrite dans le fichier des décisions et émet `ChangeValidated` ou `ChangeRejected`.
4. Votre écouteur, ou la CI qui lit `rehearsal:status --json`, fait la suite :
   fusionner, déployer, étiqueter, ou renvoyer le refus à qui a proposé le changement.

Une décision vaut pour une **révision** d'un changement. Quand le changement revient
avec une nouvelle révision (corrigé après un refus, ou testé de nouveau), il est de
nouveau à décider, avec la décision précédente et son commentaire affichés.

## Le fichier des changements

```json
{
    "title": "Maintenance de novembre",
    "summary": "Mises à jour de dépendances et une correction.",
    "link": "https://github.com/exemple/site/pull/12",
    "revision": "abc1234",
    "tests": {"status": "passed", "summary": "355 parcours"},
    "changes": [
        {
            "id": "formulaire-contact",
            "title": "Formulaire de contact plus court",
            "detail": "Deux champs au lieu de cinq.",
            "replaced": "Le formulaire à cinq champs",
            "check": "Envoyez un message depuis la page contact.",
            "url": "/fr/contact",
            "source": "manual",
            "revision": "abc1234",
            "tests": {"status": "failed", "summary": "1 échec", "failures": ["ContactTest::testSend"], "output": "…"}
        }
    ]
}
```

| Champ | |
|---|---|
| `id` | `a-z 0-9 . _ -`, 64 au plus, le même d'une révision à l'autre |
| `title`, `detail`, `replaced`, `check` | du texte ; les retours à la ligne sont gardés, le HTML est échappé |
| `url` | un chemin de ce site à ouvrir ; tout le reste (un autre site, `javascript:`) est ignoré |
| `source` | qui l'a proposé (`uplift`, `manual`…) |
| `revision` | le code sur lequel le changement a été testé ; par défaut, le `revision` du fichier |
| `tests` | `status` : `passed`, `failed` ou `not_run` ; `summary`, `failures`, `output` ; par défaut, les `tests` du fichier |
| `summary` | facultatif : les faits d'une montée de version, affichés en carte (ci-dessous) |
| `link` (fichier) | où en lire plus, `https://` seulement (`pr` est lu aussi) |

Les entrées sans `id` valide ou sans `title` sont ignorées ; un fichier absent ou
cassé donne une liste vide. L'ancienne forme de tests
`{"ok": 350, "ko": 2, "failures": [...]}` (parcours automatiques) est lue aussi.

### La carte de résumé (facultative)

Un changement peut porter un `summary` : les faits d'une montée de version. Rehearsal
affiche alors une carte en tête du changement : le mouvement principal en grand, les
compteurs, les tests, le code déprécié corrigé, les nouveautés adoptées, ce que la
politique a refusé, la suite, et l'état de la décision. Sans `summary`, le changement
s'affiche comme avant. [Uplift](https://github.com/acencyril/uplift-bundle) le remplit ;
n'importe quel outil peut le faire. Chaque champ est facultatif : ce qui n'a pas été
mesuré est laissé de côté, la carte n'affiche que ce qui est là.

```json
"summary": {
    "main": {"package": "symfony/*", "label": "Symfony", "from": "7.3.11", "to": "7.4.21"},
    "php": {"from": "8.2", "to": "8.3"},
    "packages_moved": 40,
    "constraints_rewritten": 11,
    "tests": {"before": "passed", "after": "passed"},
    "deprecations_fixed": {"rules": ["RenameAttributeRector"], "files": ["src/Controller/HomeController.php"]},
    "adoptions": [{"id": "as-command", "title": "Nommer les commandes avec #[AsCommand]", "status": "applied", "places": 2}],
    "blocked": [{"name": "doctrine/doctrine-bundle", "version": "3.3.3", "reason": "demande PHP ^8.4, le projet est en 8.2"}],
    "path_ahead": [{"name": "symfony/*", "versions": ["8.1.9"]}]
}
```

| Champ | |
|---|---|
| `main` | le mouvement principal : `package`, `label` (affiché ; par défaut `package`), `from`, `to` (versions) |
| `php` | `from`, `to` : affiché seulement s'ils diffèrent |
| `packages_moved`, `constraints_rewritten` | des nombres (paquets dont la version verrouillée a changé ; contraintes réécrites dans composer.json) |
| `tests` | `before`, `after` : `passed`, `failed` ou `not_run` chacun, tous deux facultatifs |
| `deprecations_fixed` | `rules`, `files` : ce qui a été réécrit pour les dépréciations (règles Rector, fichiers) |
| `adoptions` | `id`, `title`, `status` (`applied`, `untested`, `proposed`, `reverted`, `rector_failed`, `unchanged`), `places` |
| `blocked` | les mouvements refusés par la politique : `name`, `version`, `reason` |
| `path_ahead` | les étapes laissées aux prochains passages : `name`, `versions` ; la ligne du paquet principal donne « Puis 8.1.9 aux prochains passages » |

Les valeurs invalides sont ignorées, jamais devinées (une version qui n'en est pas une,
un statut inconnu). Les couleurs de la carte sont des variables CSS qui retombent sur
celles de la page : définissez `--rh-sum-bg`, `--rh-sum-tile`, `--rh-sum-line`,
`--rh-sum-ink`, `--rh-sum-muted`, `--rh-sum-accent`, `--rh-sum-ok`, `--rh-sum-ko`,
`--rh-sum-wait` sur votre admin pour donner à la carte ses propres couleurs ; sinon elle
suit celles de la section (voir « L'apparence de la section » plus bas).

## Validation : manuelle ou automatique

```yaml
rehearsal:
    validation: manual
```

- `manual` (par défaut) : rien ne va plus loin tant que personne n'a cliqué sur
  **Valider**.
- `auto` : un changement en attente est validé dès que ses tests sont passés
  (`by: "auto"`, `auto: true`). Un changement sans tests réussis (en échec, pas lancés,
  absents) attend toujours quelqu'un. À régler site par site : `auto` là où les tests
  font foi, `manual` ailleurs.
  `rehearsal:try --change=ID` donne ce résultat à une application sans tests.

## Essayer une branche dans une copie

*À partir de la version 0.3.*

```bash
composer require symfony/browser-kit symfony/dom-crawler
php bin/console rehearsal:try upgrade/2026-12
```

`rehearsal:try` fabrique deux copies de l'application, une dans sa version actuelle et une dans celle de la branche,
chacune avec une copie de la base. Un robot fait la même chose dans les deux : il ouvre les pages, se connecte, remplit
les formulaires et les envoie. Puis il dit ce qui n'est plus pareil.

La version d'avant sert de modèle, donc **l'application n'a pas besoin d'avoir des tests**. Il n'y a pas d'IA dedans, et
rien à écrire.

| Option | |
|---|---|
| `--login=/login --user=test` | se connecte aussi ; le mot de passe est lu dans `REHEARSAL_PASSWORD` |
| `--visit` | laisse la copie ouverte deux heures, pour y cliquer vous-même (par un tunnel SSH, avec une clé) |
| `--change=ID` | écrit le résultat sur ce changement, à côté de vos propres tests |
| `--page=/x`, `--ignore=/x`, `--max-pages=80` | ce qu'il faut ouvrir, ce qu'il faut laisser |
| `--fill=champ=valeur` | une valeur que le robot ne peut pas deviner |
| `--from=v1.2` | la version à laquelle comparer (par défaut : `HEAD`) |
| `--prepare="npm ci && npm run build"` | ce qu'il faut à la copie avant de s'ouvrir |
| `--set=NOM=VALEUR`, `--allow=NOM` | une variable d'environnement des copies ; un service qu'elles peuvent partager avec le site |

Code de sortie : `0` rien n'a changé, `1` quelque chose a changé, `2` aucune différence vue mais tout n'a pas pu être
essayé, `3` pas de copie possible.

### Le laisser décider

Avec `validation: auto` et `--change=ID`, un changement est validé sans clic quand **rien** n'a changé, que **tout** ce que
le robot a rencontré a pu être essayé, et que vos propres tests, si vous en avez, n'ont pas échoué. Le reste attend une
personne. Une page de connexion sans `--login` compte comme non essayée.

### Ce que la copie ne peut pas faire

Elle ne doit pas toucher au site. En cas de doute, elle s'arrête :

- ses bases sont nouvelles (`rehearsal_…`), créées sur le même serveur et supprimées à la fin. Le compte doit avoir le
  droit d'en créer, et `mysqldump` ou `pg_dump` doit être installé. SQLite, MySQL, MariaDB et PostgreSQL ;
- avant d'ouvrir quoi que ce soit, on demande à la copie quelles bases elle utiliserait. Si c'est celle du site, rien
  n'est essayé ;
- elle n'envoie pas de mail, et PHP ne peut joindre aucun autre service. Un Redis, un AMQP ou autre chose réglé dans
  l'environnement arrête la commande tant que vous ne dites pas quoi en faire. Un serveur écrit dans la configuration au
  lieu de l'environnement n'est pas vu : regardez la vôtre avant le premier essai ;
- le navigateur de la personne qui visite ne peut pas envoyer un formulaire ailleurs. N'y tapez quand même jamais une
  vraie carte bancaire ;
- le code doit être dans Git, avec la branche récupérée. Lancez-la dans une copie de travail, pas dans le dossier servi
  aux visiteurs.

### Ce qu'il ne voit pas

Il compare ce que disent les pages et ce que répondent les formulaires. Il n'exécute pas le JavaScript, n'envoie pas de
fichier, et ne voit pas un mail qui ne part plus ou une tâche programmée cassée. Les pages qui ne diffèrent que par leurs
données (`/blog/3`, `/blog/4`) sont ouvertes trois fois au plus. Une page qui liste les dernières visites n'est jamais deux
fois la même : laissez-la avec `--ignore`. Dans le doute, il le dit et une personne décide.

## Brancher la décision

```php
use Acencyril\RehearsalBundle\Event\ChangeValidated;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class DeployValidatedChange
{
    public function __invoke(ChangeValidated $event): void
    {
        // $event->change : id, title, revision, source, tests…
        // $event->decision : comment, by, at, auto
        // $event->set : tout le fichier des changements
        // ex. écrire un fichier que la CI surveille, appeler votre webhook de déploiement…
    }
}
```

`ChangeRejected` porte le commentaire ; `ChangesProposed` est émis une fois par
nouvelle révision de changement. Les événements portent le nom de leur classe :
écoutez chacun de ceux dont vous avez besoin.

Les commentaires sont ce que quelqu'un a tapé : ce sont des remarques à lire, jamais
des commandes à exécuter.

## Installation

Avec Symfony Flex, la recette ([symfony/recipes-contrib](https://github.com/symfony/recipes-contrib/tree/main/acencyril/rehearsal-bundle))
enregistre le bundle et écrit `config/packages/rehearsal.yaml` et
`config/routes/rehearsal.yaml` ; Flex n'applique les recettes contrib que si le projet les
autorise (`composer config extra.symfony.allow-contrib true`). Sinon, copiez
[`recipe/config/`](recipe/config) dans votre `config/`, ou :

```php
// config/bundles.php
Acencyril\RehearsalBundle\RehearsalBundle::class => ['all' => true],
```

```yaml
# config/routes/rehearsal.yaml
rehearsal:
    resource: '@RehearsalBundle/config/routes.php'
    prefix: '/{_locale}/admin/rehearsal'
    trailing_slash_on_root: false
    requirements:
        _locale: 'en|fr'
```

Le préfixe est à vous : mettez la section là où vit votre admin. Le contrôleur vérifie
lui-même `rehearsal.role` (403 sinon) ; gardez le chemin derrière votre pare-feu pour
que les visiteurs soient invités à se connecter. Le bundle a besoin de SecurityBundle,
du traducteur, de Twig et de la protection CSRF (`framework.csrf_protection`).

## Configuration

```yaml
rehearsal:
    changes_file: '%kernel.project_dir%/.rehearsal/changes.json'
    decisions_file: '%kernel.project_dir%/var/rehearsal/decisions.json'
    validation: manual                  # ou auto
    role: ROLE_ADMIN
    parent_template: 'admin/layout.html.twig'
    mailer:
        enabled: true
        from: 'no-reply@exemple.fr'
        to: ['vous@exemple.fr']
        subject_prefix: '[Rehearsal]'
        locale: fr
```

### La page

La section étend `parent_template`, la mise en page de votre admin, qui doit définir
les blocs `title` et `body` (par défaut : une page nue). Pour changer le HTML,
surchargez `templates/bundles/RehearsalBundle/index.html.twig`, ou seulement son bloc
`rehearsal_content` ou `rehearsal_styles`. Les textes sont des clés de traduction
(domaine `rehearsal`, anglais et français).

Le cadre de la section (en-tête, onglets, largeur) appartient à votre mise en page,
*autour* de son bloc `body` : la section remplace le contenu de ce bloc. Elle s'affiche
dans une `<div>`, votre mise en page garde le `<main>` de la page.

### L'apparence de la section

Ni CDN, ni framework. Les valeurs par défaut partent de la couleur du texte de la page
(`currentColor`) : filets, cartes, texte secondaire et couleurs d'état en sont des
mélanges, si bien que la section se lit sur une admin claire comme sur une sombre, dans
la police de l'admin, quel que soit le thème du système du visiteur. Accordez-les à
votre palette sur votre admin (`:root`, `body` ou l'enveloppe de votre mise en page) ;
deux lignes suffisent en général :

```css
:root { --rehearsal-accent: #ff5a1f; --rehearsal-ok: #1db97a; }
```

| Propriété | Par défaut | Sert à |
|---|---|---|
| `--rehearsal-font` | `inherit` | tout le texte |
| `--rehearsal-ink` | `currentColor` | le texte |
| `--rehearsal-muted` | 64 % de la couleur du texte | libellés, texte secondaire |
| `--rehearsal-line` | 13 % de la couleur du texte | bordures, pastilles neutres |
| `--rehearsal-card` | 3 % de la couleur du texte | cartes, compteurs |
| `--rehearsal-accent` | `#3a5bd9` | liens, anneau de focus, la flèche du résumé |
| `--rehearsal-ok` | `#16a34a` | validé, tests réussis |
| `--rehearsal-ko` | `#dc2626` | refusé, tests en échec |
| `--rehearsal-wait` | `#d97706` | à décider |
| `--rehearsal-ok-solid` | `#15803d` | le bouton Valider (texte blanc) |
| `--rehearsal-max-width` | `60rem` | la largeur de la section |
| `--rehearsal-padding` | `0` | l'espace autour de la section |

Les couleurs d'état sont mélangées à la couleur du texte, ce qui les garde lisibles
sur les deux thèmes. Une admin qui pose `data-theme="dark"` sur `<html>` reçoit des
tons par défaut plus clairs.

### Les e-mails

Avec `mailer.enabled` et Symfony Mailer installé : un récapitulatif quand de nouveaux
changements apparaissent (avec ceux validés automatiquement), et un e-mail par
décision, avec un lien vers la section. Réglez `default_uri`
(`framework.router.default_uri`) pour que le lien soit juste depuis la console.

## Commandes

| Commande | |
|---|---|
| `rehearsal:sync` | repère les nouveaux changements (e-mail, `ChangesProposed`) et valide en mode `auto` ; à lancer après un déploiement ou par cron |
| `rehearsal:try` | essaie une branche dans une copie, avant et après (voir « Essayer une branche dans une copie ») |
| `rehearsal:status` | où en est chaque changement ; `--json` pour la CI (`counts`, `all_validated`, chaque changement avec sa décision) |

## Tests

```bash
vendor/bin/phpunit
```

## Licence

MIT
