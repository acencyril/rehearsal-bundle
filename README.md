# Rehearsal

**Try a change in your Symfony admin before production.**

Rehearsal adds a section to your admin that lists the changes proposed for the site
(a dependency upgrade, a fix, a new page), each with its notes, what to check and its
test results. For each one: **Validate** (with an optional comment) or **Reject with a
comment**. A validation dispatches an event your application hooks to merge and deploy;
Rehearsal itself only records the decision.

It is meant for a copy of the site built from a branch (a staging or sandbox
instance): you open its admin, try the change for real, and decide there.

No staging copy, or no tests? `rehearsal:try` makes the copy, and a robot compares the
site before and after: pages, sign-in, forms. See
[Trying a branch in a copy](#trying-a-branch-in-a-copy).

*Documentation française : [README.fr.md](README.fr.md)*

```bash
composer require acencyril/rehearsal-bundle
```

PHP 8.1+, Symfony 6.4, 7 or 8.

---

## How it works

1. Something writes the proposed changes to `.rehearsal/changes.json` on the branch:
   a person, a script, or [Uplift](https://github.com/acencyril/uplift-bundle)
   (`uplift:apply --rehearsal=.rehearsal/changes.json`).
2. The branch is deployed to a staging copy. `rehearsal:sync` (or the first visit of
   the section) notices the new changes, sends the recap email if enabled and, in
   `auto` mode, validates those whose tests passed.
3. You open the section, try each change and decide. Each decision is written to the
   decisions file and dispatches `ChangeValidated` or `ChangeRejected`.
4. Your listener, or CI reading `rehearsal:status --json`, does the rest: merge,
   deploy, tag, or send the rejection back to whoever proposed the change.

A decision holds for one **revision** of a change. When the change comes back with a
new revision (fixed after a rejection, or tested again), it is pending again, with the
earlier decision and its comment shown.

## The changes file

```json
{
    "title": "November maintenance",
    "summary": "Dependency upgrades and one fix.",
    "link": "https://github.com/example/site/pull/12",
    "revision": "abc1234",
    "tests": {"status": "passed", "summary": "355 journeys"},
    "changes": [
        {
            "id": "contact-form",
            "title": "Shorter contact form",
            "detail": "Two fields instead of five.",
            "replaced": "The five-field form",
            "check": "Send a message from the contact page.",
            "url": "/en/contact",
            "source": "manual",
            "revision": "abc1234",
            "tests": {"status": "failed", "summary": "1 failure", "failures": ["ContactTest::testSend"], "output": "…"}
        }
    ]
}
```

| Field | |
|---|---|
| `id` | `a-z 0-9 . _ -`, 64 at most, the same across revisions of a change |
| `title`, `detail`, `replaced`, `check` | text; line breaks are kept, HTML is escaped |
| `url` | a path of this site to open; anything else (another site, `javascript:`) is dropped |
| `source` | who proposed it (`uplift`, `manual`…) |
| `revision` | the code the change was tested on; defaults to the file's `revision` |
| `tests` | `status`: `passed`, `failed` or `not_run`; `summary`, `failures`, `output`; defaults to the file's `tests` |
| `summary` | optional facts of an upgrade, shown as a card (below) |
| `link` (file) | where to read more, `https://` only (`pr` is read too) |

Entries without a valid `id` or a `title` are ignored; a missing or broken file is an
empty list. The older test form `{"ok": 350, "ko": 2, "failures": [...]}` (automatic
journeys) is read as well.

### The summary card (optional)

A change may carry a `summary`: the facts of an upgrade. Rehearsal then shows a card
at the top of the change, with the main move in large type, the counts, the tests, the
deprecations fixed, the new features adopted, what the policy refused and the way
ahead, and the decision state. Without `summary` the change looks as before.
[Uplift](https://github.com/acencyril/uplift-bundle) fills it; any tool can. Every field
is optional: leave out what was not measured, the card shows only what is there.

```json
"summary": {
    "main": {"package": "symfony/*", "label": "Symfony", "from": "7.3.11", "to": "7.4.21"},
    "php": {"from": "8.2", "to": "8.3"},
    "packages_moved": 40,
    "constraints_rewritten": 11,
    "tests": {"before": "passed", "after": "passed"},
    "deprecations_fixed": {"rules": ["RenameAttributeRector"], "files": ["src/Controller/HomeController.php"]},
    "adoptions": [{"id": "as-command", "title": "Name commands with #[AsCommand]", "status": "applied", "places": 2}],
    "blocked": [{"name": "doctrine/doctrine-bundle", "version": "3.3.3", "reason": "requires PHP ^8.4, the project is on 8.2"}],
    "path_ahead": [{"name": "symfony/*", "versions": ["8.1.9"]}]
}
```

| Field | |
|---|---|
| `main` | the main move: `package`, `label` (shown; defaults to `package`), `from`, `to` (versions) |
| `php` | `from`, `to`: shown only when they differ |
| `packages_moved`, `constraints_rewritten` | counts (packages whose locked version changed; composer.json constraints rewritten) |
| `tests` | `before`, `after`: `passed`, `failed` or `not_run` each, both optional |
| `deprecations_fixed` | `rules`, `files`: what was rewritten for deprecations (Rector rules, files) |
| `adoptions` | `id`, `title`, `status` (`applied`, `untested`, `proposed`, `reverted`, `rector_failed`, `unchanged`), `places` |
| `blocked` | moves refused by the policy: `name`, `version`, `reason` |
| `path_ahead` | the steps left for later runs: `name`, `versions`; the main package's line reads "Then 8.1.9 in later runs" |

Bad values are dropped, never guessed (a version that is not one, an unknown status).
The card's colours are CSS variables falling back to the page's: set `--rh-sum-bg`,
`--rh-sum-tile`, `--rh-sum-line`, `--rh-sum-ink`, `--rh-sum-muted`, `--rh-sum-accent`,
`--rh-sum-ok`, `--rh-sum-ko`, `--rh-sum-wait` on your admin to give the card colours
of its own; otherwise it follows the section's (see "The section's look" below).

## Validation: manual or auto

```yaml
rehearsal:
    validation: manual
```

- `manual` (default): nothing goes further until someone clicks **Validate**.
- `auto`: a pending change is validated as soon as its tests passed (`by: "auto"`,
  `auto: true`). A change without passing tests (failed, not run, none) still waits for
  someone. Set it per site: `auto` where the tests are trusted, `manual` elsewhere.
  `rehearsal:try --change=ID` gives such a result to an application without tests.

## Trying a branch in a copy

*From version 0.3.*

```bash
composer require symfony/browser-kit symfony/dom-crawler
php bin/console rehearsal:try upgrade/2026-12
```

`rehearsal:try` makes two copies of the application, one at the current commit and one at the branch, each with a
copy of the database. A robot does the same thing in both: it opens the pages, signs in, fills the forms and sends
them. Then it says what is not the same.

```
 not the same form "comment" on /en/blog/posts/… answered 303, now 500: RuntimeException: "…" at BlogController.php line 123
 not the same the page after form "comment" on … does not say the same: before "6 comments", now "5 comments"
62 pages and 6 forms tried before and after, signed in too: 2 not the same as before.
```

The version before is the model, so **the application needs no test of its own**. There is no AI in it, and nothing to
write.

| Option | |
|---|---|
| `--login=/login --user=test` | signs in too; the password is read from `REHEARSAL_PASSWORD` |
| `--visit` | leaves the copy open for two hours, to click in it yourself (through an SSH tunnel, with a key) |
| `--change=ID` | writes the result on this change of the changes file, next to your own tests |
| `--page=/x`, `--ignore=/x`, `--max-pages=80` | what to open, what to leave out |
| `--fill=field=value` | a value the robot cannot guess |
| `--from=v1.2` | the version to compare with (default: `HEAD`) |
| `--prepare="npm ci && npm run build"` | what the copy needs before it opens |
| `--set=NAME=VALUE`, `--allow=NAME` | an environment variable of the copies; a service they may share with the site |

Exit code: `0` nothing changed, `1` something changed, `2` no difference seen but not everything could be tried,
`3` no copy could be made.

### Letting it decide

With `validation: auto` and `--change=ID`, a change is validated without a click when **nothing** changed, **everything**
the robot met could be tried, and your own tests, if you have some, did not fail. Anything else waits for a person. A
sign-in page without `--login` counts as not tried.

### What the copy cannot do

It must not touch the site, so when in doubt it stops:

- its databases are new ones (`rehearsal_…`), made on the same server and dropped at the end. The account must be
  allowed to create one, and `mysqldump` or `pg_dump` must be installed. SQLite, MySQL, MariaDB and PostgreSQL;
- before anything is opened, the copy is asked which databases it would use. If one is the site's, nothing is tried;
- it sends no mail, and PHP cannot reach another service. A Redis, an AMQP or anything else set in the environment stops
  the command until you say what to do with it. A server written in the configuration instead of the environment is not
  seen: check yours before the first run;
- the browser of a person who visits cannot send a form elsewhere. Never type a real card number all the same;
- the code must be in Git, with the branch fetched. Run it in a working copy, not in the folder the site is served from.

### What it does not see

It compares what the pages say and what the forms answer. It runs no JavaScript, sends no file, and does not see a
mail that is no longer sent or a scheduled command that broke. Pages that differ only by their data (`/blog/3`,
`/blog/4`) are opened three times at most. A page that lists the latest visits is never the same twice: leave it out with
`--ignore`. When it doubts, it says so and a person decides.

## Hooking the decision

```php
use Acencyril\RehearsalBundle\Event\ChangeValidated;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class DeployValidatedChange
{
    public function __invoke(ChangeValidated $event): void
    {
        // $event->change: id, title, revision, source, tests…
        // $event->decision: comment, by, at, auto
        // $event->set: the whole changes file
        // e.g. write a file your CI watches, call your deploy webhook…
    }
}
```

`ChangeRejected` carries the comment; `ChangesProposed` fires once per new change
revision. Events are dispatched under their class name: listen to each one you need.

Comments are what someone typed: treat them as remarks to read, never as commands to
run.

## Installation

With Symfony Flex the recipe ([symfony/recipes-contrib](https://github.com/symfony/recipes-contrib/tree/main/acencyril/rehearsal-bundle))
registers the bundle and writes `config/packages/rehearsal.yaml` and
`config/routes/rehearsal.yaml`; Flex applies contrib recipes only when the project allows
them (`composer config extra.symfony.allow-contrib true`). Without it, copy
[`recipe/config/`](recipe/config) into your `config/`, or:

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

The prefix is yours: put the section where your admin lives. The controller checks
`rehearsal.role` itself (403 otherwise); keep the path behind your firewall so that
visitors are asked to sign in. The bundle needs SecurityBundle, the translator, Twig
and CSRF protection (`framework.csrf_protection`).

## Configuration

```yaml
rehearsal:
    changes_file: '%kernel.project_dir%/.rehearsal/changes.json'
    decisions_file: '%kernel.project_dir%/var/rehearsal/decisions.json'
    validation: manual                  # or auto
    role: ROLE_ADMIN
    parent_template: 'admin/layout.html.twig'
    mailer:
        enabled: true
        from: 'no-reply@example.com'
        to: ['you@example.com']
        subject_prefix: '[Rehearsal]'
        locale: fr
```

### The page

The section extends `parent_template`, your admin layout, which must define the
`title` and `body` blocks (default: a bare page). To change the markup, override
`templates/bundles/RehearsalBundle/index.html.twig`, or only its `rehearsal_content`
or `rehearsal_styles` block. Texts are translation keys (domain `rehearsal`, English
and French).

The section's frame (header, tabs, page width) belongs to your layout, *around* its
`body` block: the section replaces that block's content. It renders in a `<div>`, so
your layout keeps the page's `<main>`.

### The section's look

No CDN, no framework. The defaults derive from the page's own text colour
(`currentColor`): lines, cards, muted text and the state colours are mixes of it, so
the section reads on a light and on a dark admin alike, in the admin's font, whatever
the visitor's system theme. Map these to your palette on your admin (`:root`, `body` or
your layout's wrapper); two lines are usually enough:

```css
:root { --rehearsal-accent: #ff5a1f; --rehearsal-ok: #1db97a; }
```

| Property | Default | Used for |
|---|---|---|
| `--rehearsal-font` | `inherit` | all text |
| `--rehearsal-ink` | `currentColor` | text |
| `--rehearsal-muted` | 64 % of the text colour | labels, secondary text |
| `--rehearsal-line` | 13 % of the text colour | borders, neutral pills |
| `--rehearsal-card` | 3 % of the text colour | cards, counters |
| `--rehearsal-accent` | `#3a5bd9` | links, focus ring, the summary's arrow |
| `--rehearsal-ok` | `#16a34a` | validated, tests passed |
| `--rehearsal-ko` | `#dc2626` | rejected, tests failed |
| `--rehearsal-wait` | `#d97706` | to decide |
| `--rehearsal-ok-solid` | `#15803d` | the Validate button (white text) |
| `--rehearsal-max-width` | `60rem` | the section's width |
| `--rehearsal-padding` | `0` | space around the section |

State colours are mixed with the text colour, which keeps them readable on both
themes. An admin that sets `data-theme="dark"` on `<html>` gets brighter default
tones.

### The emails

With `mailer.enabled` and Symfony Mailer installed: one recap when new changes appear
(with the ones validated automatically), and one email per decision, with a link to
the section. Set `default_uri` (`framework.router.default_uri`) for the link to be
right from the console.

## Commands

| Command | |
|---|---|
| `rehearsal:sync` | notices new changes (recap email, `ChangesProposed`) and auto-validates in `auto` mode; run it after a deploy or from cron |
| `rehearsal:try` | tries a branch in a copy, before and after (see "Trying a branch in a copy") |
| `rehearsal:status` | where each change stands; `--json` for CI (`counts`, `all_validated`, each change with its decision) |

## Tests

```bash
vendor/bin/phpunit
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT
