# Stage L4: Console, commands and the schedule

**Status:** Not started  
[← L3](l03-laravel-routes.md) · [Plan overview](README.md) · [L5 →](l05-container-dispatch.md)

**Objective.** Artisan commands and scheduled tasks are entry points, so a change reached from them lists them for QA.

**Dependencies.** L3. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L4.1 | `command` entry points, `ep:command:<name>`, from `$signature`, `$name`, `#[AsCommand]` and `Artisan::command` closures. |
| L4.2 | `schedule` entry points, `ep:schedule:command\|job\|call\|exec:<target>`, from `routes/console.php`, `withSchedule` and `Kernel::schedule`. A scheduled command or job also reaches its `command` or `job` entry point. |
| L4.3 | Issues for a dynamic command name or schedule target. |

**Tests.** Fixtures for each source of commands and schedule entries, on both skeletons.

**Done when.** A change in a command's `handle()` lists the command and every schedule entry that runs it.
