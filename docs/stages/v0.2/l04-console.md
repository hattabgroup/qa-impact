# Stage L4: Console, commands and the schedule

**Status:** In progress (L4.1 done)  
[← L3](l03-laravel-routes.md) · [Plan overview](README.md) · [L5 →](l05-container-dispatch.md)

**Objective.** Artisan commands and scheduled tasks are entry points, so a change reached from them lists them for QA.

**Dependencies.** L3. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L4.1 | **Done.** `Extractor/CommandCollector` (in `laravel-php@1`, which now also reads files that mention `command` or `signature`) records `laravel_command` facts. For classes, it reads `$signature` (the name is its first token, as Laravel's console `Parser` reads it), else `$name`, else `#[AsCommand]` (`name\|alias`; a leading `\|` hides the command), along with the direct parent and whether the class is abstract. It also records `Artisan::command('signature', closure)` with the closure's name. `Derivation/CommandEntryPoints`: a class is a command when it extends `Illuminate\Console\Command`, directly or through the project's own base commands. Abstract classes are not commands, and neither are classes under `tests/` (BookStack declares one there). The target is the first `handle()` declared up the class chain, else the first `__invoke()`, as Laravel's `Command::execute` chooses; when neither is indexed, every method of the class, inferred. A closure command targets its closure. Kind `command` (rank 60, selector by name, e.g. `invoices:send`), `compareDefinition`: `via` is the signature with whitespace collapsed, or the name, so a change of arguments or options alone makes the command `changed`. The L4.3 issue for commands is here too: `command_name_dynamic` when a command's name is computed. On the eval apps: laravel.io 3 commands, BookStack 18. Tests: `LaravelCommandImpactTest` (every source, both skeletons, a change reached from `handle()` and from an inherited `handle()`, a signature-only change), `LaravelPhpExtractorTest`. |
| L4.2 | `schedule` entry points, `ep:schedule:command\|job\|call\|exec:<target>`, from `routes/console.php`, `withSchedule` and `Kernel::schedule`. A scheduled command or job also reaches its `command` or `job` entry point. |
| L4.3 | Issues for a dynamic command name or schedule target. |

**Tests.** Fixtures for each source of commands and schedule entries, on both skeletons.

**Done when.** A change in a command's `handle()` lists the command and every schedule entry that runs it.
