# plg_task_mvarticle2category

Joomla 5.x **task plugin** for the core Scheduler (System → Scheduled Tasks).
It moves articles older than N days from a source category to a target category.

## Project facts

- Plugin type / group: `plugin` / `task`
- Element: `mvarticle2category` (folder on a site: `plugins/task/mvarticle2category/`)
  The element must be all lowercase (Joomla lowercases plugin names when loading); only class and namespace are CamelCase.
  The repo folder is called `plg_task_mvArticle2Category` (used in the paths of `.buildPHP`, `.cleanPHP`, skills).
- Namespace: `Finnern\Plugin\Task\MvArticle2Category`
- Author data (same as in the sister project): `Thomas Finnern`, `www.tomfinnern.de`, `(c) 2026-2026 Thomas Finnern` (from-to year),
  author mail in the manifest `plg_task_mvarticle2category@tomfinnern.de`; `@author` in PHP headers `Thomas Finnern <InsideTheMachine.de>`
- Main class: `MvArticle2Category` (`final`, `CMSPlugin` + `SubscriberInterface`, uses `TaskPluginTrait`, `DatabaseAwareTrait`)
- Routine ID: `mvarticle2category.byage` → form `forms/byage.xml` → method `moveByAge()`
- Language prefix: `PLG_TASK_MVARTICLE2CATEGORY`; routine strings use `..._BYAGE_TITLE` / `..._BYAGE_DESC`
- Target: Joomla 5.x, PHP 8.1+
- Languages: en-GB (reference) and de-DE; keep both in sync

## Layout

```
plg_task_mvArticle2Category/      ← repo root
├─ CLAUDE.md, README.md
├─ .buildPHP/                     build batches + build.tsk
├─ .cleanPHP/                     code style, static analysis, file header tasks
├─ .update/                       update server file (one entry per release, `downloadurl` = GitHub release zip)
├─ .packages/                     built zips (ignored by git)
├─ .claude/skills/                /build, /install, /jed_checker
└─ src/                           ← contents of this folder = install ZIP
   ├─ mvarticle2category.xml     manifest
   ├─ changelog.xml, LICENSE
   ├─ services/provider.php       DI service provider
   ├─ src/Extension/MvArticle2Category.php
   ├─ forms/byage.xml             task parameters (fields name="params")
   └─ language/{en-GB,de-DE}/plg_task_mvarticle2category{.ini,.sys.ini}
```

Only `src/` goes into the install package. Repo files (README, build script, tests) stay at the root.
New files or folders in `src/` must be listed in the manifest `<files>`, otherwise the build leaves them out.

## Commands (Windows)

- PHP is not on `PATH`, but WAMP has it: `e:\wamp64\bin\php\php8.3.19` (also 8.1, 8.2, 8.4, 8.5).
  In bash: `export PATH="/e/wamp64/bin/php/php8.3.19:$PATH"`.
- Syntax check: `php -l <file>`. Run it after every PHP change.
- Build the zip: `.buildPHP\build.bat -d`, run **from the folder `.buildPHP`** (relative paths). Needs the sibling repo
  `..\buildExtension`; writes `.packages/plg_task_mvarticle2category.<version>_<yyyymmdd>.zip`.
  Every build also updates `<creationDate>` and the copyright year in the manifest. Version flags:
  `-d` unchanged, `-s` build +1, `-f` fix (patch +1), `-r` release (minor +1), `-m` major +1
  (wrappers: `build__develop|step|fix|release.bat`).
- Code style: `.cleanPHP\_phpcs.bat <path>` (Joomla ruleset of the local joomla-cms checkout), auto-fix
  `_phpcbf.bat <path>`, static analysis `_phpstan.bat <path>`. Always pass the path of `src`.
- `.cleanPHP\updateAll_fileHeaders.bat`, `exchangeAll_actCopyrightYearLines.bat`, `encloseAll_jexec_Lines.bat` **change files**
  in `src/`; `createNamespace_log.bat` only logs. Run them from the folder `.cleanPHP`.
- Skills (started by the user): `/build [-d|-s|-f|-r|-m]`, `/install [5|6]` (local sites `E:\wamp64\www\joomla5x|joomla6x`),
  `/jed_checker [5|6]` (local sites `jed_checker5x|jed_checker6x`, after a release build).

## Sister project `..\plg_remoteMarkdown`

Joomla content plugin of the same author; source of the tooling, author data and working method here.
Read only from here, never change it. Look there for examples of the update server file (`.update/`),
`changelog.xml`, PHPUnit setup (`tests/`) and JED upload notes (`doc/dev/jed_checker.md`).
Its `CLAUDE.local.md` is private: never copy or quote from it.

## How it works

1. Selects `#__content.id` where `catid = source`, `<datefield> < now - days` (UTC, `Factory::getDate()->toSql()`),
   status filter (`not_trashed` | `published` | `all`), ordered oldest first.
2. For each article, until `limit` articles are moved (0 = unlimited, skipped ones don't count): loads the com_content `Article` table, sets `catid = target`, calls `store()`.
   `store()` also re-parents the `#__assets` entry (ACL) and checks alias uniqueness in the target category.
   Afterwards `restoreModified()` writes back the original `modified` / `modified_by`, which `store()` always overwrites,
   and `updateSearchIndex()` triggers `onFinderBeforeSave` / `onFinderAfterSave` (only these, not `onContentAfterSave`).
3. Cleans the `com_content` cache, writes a summary with `logTask()`.
4. Returns `Status::OK`, or `Status::KNOCKOUT` on invalid config or by `checkSkipped()`: all selected articles skipped,
   or at least `max_skipped` (0 = off).

## Conventions

- Follow Joomla coding standards (PSR-12 based), `\defined('_JEXEC') or die;` in every PHP file.
- Always use query builder with `bind()` / `ParameterType`; never concatenate user input into SQL.
  Column names from parameters must be whitelisted (see `DATE_FIELDS`).
- Write through Joomla tables/models, not raw `UPDATE`, so assets, aliases and events stay consistent.
  Only exception: `restoreModified()`.
- Every new language string goes into **both** en-GB and de-DE.
- Version format: four parts `MAJOR.MINOR.PATCH.BUILD` (current: `0.1.1`; the build tool drops a trailing `.0`). Bump `<version>` in the manifest
  for each release; Joomla compares versions with `version_compare()`, so four parts are fine.
- Every release gets an entry in `src/changelog.xml` and in `.update/mvArticle2Category_update.xml`.
  The `downloadurl` must name exactly the zip attached to the GitHub release `v<version>` (the name contains the build date).
- Code style: 4-space indent for PHP/XML, LF line endings, `*.bat` CRLF (`.editorconfig`, `.gitattributes`).
- Keep classes small: private helper methods, type declarations, short docblocks, one class per file.
  No external libraries without approval.

## Working method

- Work in small steps: do ONE step, then stop. Don't implement later steps in advance or refactor unrelated code.
- Before changing multiple files or the structure, explain the plan briefly and wait.
- Don't add unrequested features; list ideas at the end instead. If a requirement is unclear, ask.

## Status

- [x] v0.0.1.0 code skeleton written
- [x] Author data, namespace `Finnern`, build / clean tooling and skills taken over from `..\plg_remoteMarkdown`; `build.bat -d` works
- [x] Git repository initialised (branch `main`), `README.md` written
- [x] Repo folder renamed to `plg_task_mvArticle2Category`, paths in tooling and skills adapted, `build.bat -d` checked
- [x] GitHub repository created (`origin`)
- [x] Version 0.0.2 built (`build.bat -f`), first commit on `main`
- [x] `restoreModified()`, `max_skipped` / `checkSkipped()`, `limit` counts only moved articles, log messages in the language files
- [x] Tested on `joomla5x` (2026-12-25, up to v0.0.2.5): "Run now", CLI without user, age (`publish_up`), `limit`, alias collision,
      ACL, `modified` / `modified_by` kept, both error reports, status filters (trashed articles stay)
- [x] Release build 0.1.0 (`build.bat -r`), installed on `joomla5x`
- [x] Update server file and `<changelogurl>`, `/jed_checker 5` for 0.1.0 without errors or warnings
- [x] Pushed to GitHub, tag and release `v0.1.0` with the zip
- [x] Smart Search update after each moved article, tested on `joomla5x` (CLI): published, unpublished and restricted target category
- [x] Release 0.1.1: pushed, tag and GitHub release `v0.1.1` with the zip
- [x] Update process tested on `joomla5x`: 0.1.0 installed, 0.1.1 found and installed through the update server
- [ ] Schedule test, submission to the JED

## Open tasks (next)

1. Schedule test on `joomla5x`: give task 4 a daily schedule and check the log after a few days (all runs so far were started by hand).
   Change the alias of article "MV Test B10" first: if only this conflict is selected, the task reports an error.
   Then submit to the JED (description, screenshots) and remove the test data (categories, articles "MV Test" / "MV Search", tasks 4 to 6).
2. Do not rebuild published versions: the zip name contains the build date and is used in the `downloadurl` of the update file.
3. Not tested yet (test data on `joomla5x`: categories "MV Test Source" / "MV Test Target", articles "MV Test ...", task 4):
   - date fields `created` and `modified`, `limit` = 0
   - unpublished / archived articles with the status filters `published` and `not_trashed`
4. Known gaps, decide later:
   - Smart Search indexes the access level of the article only: articles in a category restricted by access level can still be found
   - checked out articles (being edited) are moved too

## Roadmap

### v1.1 — robustness
- Include subcategories of the source (option `recursive`).
- Dry-run mode: only log which articles would be moved.
- Exclude featured articles (option).
- Better log output: list moved article IDs / titles (truncated).

### v1.2 — more actions
- Additional actions besides moving: change state (unpublish / archive), add/remove a tag, change access level.
- Optional: also set "Finish Publishing" or append a note to the article.

### v1.3 — more conditions / rules
- Multiple rules per task (repeatable `subform`: source → target, days, datefield).
- Conditions on tags, author, language, access level, custom fields.
- Hit-based rule (e.g. "older than N days and fewer than M hits").

### v2.0 — distribution
- Submit to the Joomla Extensions Directory (JED).
- Automated checks: PHP lint + PHPCS (Joomla standard) in GitHub Actions; build ZIP on tag.
