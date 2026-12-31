# Mutation testing

The unit tests and the code have one author, so a green suite says little by itself. This check asks the other
question: **when the code is wrong, does a test fail?**

Pest changes one detail of the code at a time (a *mutant*: `>` becomes `>=`, a call is removed, a `return` comes too
early) and runs the tests that execute that line. A mutant no test notices *survived*: the suite would let that wrong
answer through. The **score** is the share of mutants that were noticed. Code that no test runs counts against it.

## Run it

```bash
composer mutate                                                               # everything, about 20 seconds on 8 cores
tests/mutation/run.sh --path=modules/layoutsync/src/Retention.php --min=0     # one class, while you write its tests
tests/mutation/run.sh --id=01612b013a4aa10d                                   # one mutant again, by the id printed with it
```

It needs PHP with a coverage driver (pcov). Where PHP has none, the script starts itself again in a PHP 8.4 container
(`Dockerfile`, built on first use on top of the lab's WordPress image). The container gets a copy of the repo, no
network and no privileges: a mutant is this plugin with a fault put in, and one of them may write or delete files. CI
installs pcov itself (job *Mutation tests*) and needs no container.

Mutated: `modules/layoutsync/src` (the core: history, restore, the guard against two people saving at once, pruning, the
routes of the panel) and `modules/layoutsync-wordpress/src/Updates.php` (the update notice). The adapters are tested in
browsers and on the consoles (`tests/e2e/`), not here. A new path goes into `paths` in `settings` **and** into `<source>`
in `phpunit.xml`; without the second, every mutant in it counts as not covered.

## The number

`min` in `settings` (beside `run.sh`) is the lowest score a run may have; below it the command fails. It only moves up:
raise it when the score has risen by a whole percent.

| Run | Mutants | Noticed | Survived | Not covered | Score |
|---|---|---|---|---|---|
| 2026-12-31, first, with the tests the plugin had | 1048 | 762 | 139 | 147 | 72.71 % |
| 2026-12-31, with the tests of the refused save, of what each route refuses, and of pruning to the second | 1048 | 953 | 51 | 44 | 90.94 % |

"Noticed" includes one mutant that made a test run forever and was stopped.

What the first run showed: no unit test ran the refusal of a stale save (the 409 and its message), three routes could
lose their check of the right to see the history without a test failing, nothing held the day limit of pruning to its
second, and nothing restored a page or took an added item away again. The browser suites covered part of it; a unit test
now fails for each.

## When the score falls

A change came in without a test that would notice it going wrong.

1. Read the list above the score: every survivor has its file and line, the change that was made, and an id.
2. For each one in the code you changed, write the test that fails with that change. Compare whole results (`toBe`):
   a `toContain` lets output through that is wrong beside the match.
3. A mutant that no input can tell from the code is *equivalent*. Add it to the groups below, with the reason.
4. Never lower `min` to get a push through. If the score fell because code was removed, say so in the commit.

## Survivors that stay

**Not covered, 44.** All on lines PHP does not execute: constants (the limits of the settings, the page size of the
list, the names of secret settings, the labels of the diff), a property default, the defaults of an interface. Pest
reports a mutant there as not covered whatever the tests do. What those constants hold is tested at its edges (4 and 5
versions, 1000 and 1001, 100 and 101 events, a secret by each kind of name).

**Survived, 51.** Read line by line on 2026-12-31:

| Where | Mutants | Why they stay |
|---|---|---|
| `Diff` | 23 | The wording of the preview: defaults nobody sees, `array_values` and `array_merge` around lists that are lists already, the order of two checks that agree. Not each one proven equivalent |
| `Http/HistoryController` | 9 | Same answer either way: a cache (`??=`), a cast of a number, an id of 0 that the store does not have, one event more fetched than is needed to know that there are more |
| `Http/HistoryController` | 5 | Not settled: the query for the banner of a wipe (2), the first offset (1), the keys of the titles (1), the empty list of a new group (1) |
| `History`, `Items`, `Json`, `Typed`, `Log`, `Retention` | 9 | A cast, `array_values` or `array_filter` that changes nothing for the values that can arrive; the depth limit of `json_decode` |
| `Updates` | 3 | The same three in every Yoolab plugin: the file comes from one source, with its tests |
| `AgencyKeys`, `Listener/ConfigSaveListener` | 2 | A limit of `explode` where the first part is all that is read; a text that is not used when nobody saved before |

## Traps

- **Never pass `--processes`.** Pest hands it to the run of every mutant, PHPUnit refuses the unknown option, and a run
  that fails counts as a mutant noticed: 100 % of the covered code, meaning nothing. `--parallel` alone uses the CPUs
  the process may use.
- **Every test file must run alone.** `--parallel` gives each file its own process; a class or function defined in
  another test file is not there.
- **`composer mutate` has no time limit** (Composer stops other scripts after 300 seconds).
- Ids change with the path of the repo and with every edit of the file: they are good for one sitting.
