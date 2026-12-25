# Task Plugin: Move Articles to Category

```plg_task_mvarticle2category```

### Joomla scheduled task that moves old articles to another category.

This Joomla! plugin adds a task type to the core scheduler (System > Scheduled Tasks).
Each run moves the articles of a source category that are older than a given number of days
into a target category, for example from "News" to "News archive".

**State: Version 0.1.1**, tested on a local Joomla 5.4 site. Try it on a test site with a backup first.

## Requirements

* Joomla 5.x
* PHP 8.1 or later

## Usage

* Install the plugin (System > Install > Extensions)
* Enable the plugin "Task - Move Articles to Category" (System > Manage > Plugins)
* Create a task (System > Manage > Scheduled Tasks > New) of type "Move old articles to another category"
* Set the source and target category, the age and the execution schedule

One task handles one pair of categories. Create several tasks for several pairs.

## Task settings

| Setting | Values | Default |
|---|---|---|
| Source Category | Articles are taken from this category, subcategories are not included | – |
| Target Category | Articles are moved into this category | – |
| Older than (days) | 1 or more | 365 |
| Date to compare | Start Publishing, Created Date, Modified Date | Start Publishing |
| Article Status | All except trashed, Published only, All (including trashed) | All except trashed |
| Max. articles per run | 0 = no limit | 100 |
| Error from skipped articles | 0 = only if all selected articles were skipped | 10 |

## Attention

* The oldest articles are moved first. If more articles match than the maximum per run, the rest follows in the next runs.
  Skipped articles don't count for this maximum.
* An article is skipped and logged if it can't be saved, for example because the target category already
  contains an article with the same alias. It is tried again in the next run.
* The task reports an error if all selected articles were skipped, or at least the number set in
  "Error from skipped articles". Articles moved in this run stay moved.
* Permissions inherited from the category change with the move: the target category applies.
* Smart Search is updated for each moved article. It uses the access level of the article, not the one of the category:
  if the target category is restricted only by its access level, visitors may still find the article in the search.
* There is no undo. Test the task with a small maximum per run first.

## Run from the command line

```
php cli/joomla.php scheduler:list
php cli/joomla.php scheduler:run --id=<task id>
```

## Development

Only the content of `src/` goes into the installation package.

* Build the zip (Windows, needs the sibling repository `buildExtension`): run `build.bat -d` in the folder `.buildPHP`.
  The zip is written to `.packages/`.
* Code style check: `.cleanPHP\_phpcs.bat <path of src>`

Changes are listed in [src/changelog.xml](src/changelog.xml).

## License

GNU General Public License version 2 or later, see [src/LICENSE](src/LICENSE).

(c) 2026-2026 Thomas Finnern
