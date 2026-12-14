# Labelling pull requests for the Laravel validation

Stage L10.2 of the v0.2 plan measures whether QA Impact reports the entry points a tester would check for a real change. A labeller reads a pull request and lists those entry points **before** anyone runs QA Impact on it. The labels are committed first; the tool is run and scored in a later commit, so the history shows the labels were not fitted to the output.

The pull requests are in [prs.yml](prs.yml). Each has the app, the pull request, the commits to compare (`base` and `head`) and the category it was chosen for. Labels go under `expected`.

## Rules

- **Don't run QA Impact** on a pull request you are labelling, and don't read its report for it. Read the diff and the app's code at `base` and `head`.
- Label what a tester should exercise because **this change can alter its behaviour**. A file the pull request touches is not enough: follow the changed code to where a request, a command, a scheduled task, a queued job or a component runs it.
- Label code that was removed or renamed too: an entry point that exists only at `base` (a deleted route) is still one to check.
- If more than 20 entry points qualify (a change to the main layout reaches every page), list the 20 you'd test first, and say in `note` what the rest are.
- When unsure whether an entry point qualifies, include it and say why in `why`. Leave out what only tests, migrations, translations, docs or dependency files change.
- Work alone. When two labellers disagree, the disagreement is settled afterwards and recorded.

## What counts as an entry point

| Kind | What it is | Id |
|---|---|---|
| Route | An HTTP route. Its controller action, form request, middleware (its own and its groups'), the views it renders (layouts, partials, components included), and what those call. | `ep:route:<METHOD>:/<uri>` |
| Command | An artisan command. | `ep:command:<name>` |
| Scheduled task | A command, job or call in the schedule. | `ep:schedule:command:<name>`, `ep:schedule:job:<class>` |
| Queued job | A job's `handle()`, or a listener that implements `ShouldQueue`. | `ep:job:<class>` |
| Livewire component | A component's class and template. | `ep:livewire:<name>` |
| Filament page | A resource, a page or a widget of a panel. | `ep:filament:<panel>:<class>` |

When changed code runs in a job, label the job and also what dispatches it that a tester can trigger: a route, a command or a scheduled task.

How the ids are written:
- **Route.** `<METHOD>` is the route's first method other than HEAD: `GET` for `Route::get()`, `POST` for `Route::post()`, and the first one listed for `Route::match()`. `ANY` is used for `Route::any()` and `Route::redirect()`. `<uri>` is the full URI as `php artisan route:list` shows it, with group prefixes and without a leading slash; the id adds the slash. Parameters keep their names: `ep:route:GET:/articles/{article}`. `/` is `ep:route:GET:/`.
- **Livewire.** The component name: `App\Livewire\Posts\CreatePost` is `posts.create-post` (Livewire 2's `App\Http\Livewire` works the same way), or the name given to `Livewire::component()`.
- **Classes** are fully qualified, without a leading backslash: `ep:job:App\Jobs\ProcessUpload`.

## Format

```yaml
expected:
  - id: ep:route:PUT:/api/me
    why: UpdateProfileRequest, its form request, now requires current_password.
  - id: ep:job:App\Jobs\DeleteUserJob
    why: The job's handle() deletes playlists first now.
note: Also every page using layouts/app.blade.php (about 40); the main ones are listed.
labeller: <your GitHub user name>
labelled_at: <date and time, UTC>
```

## For a second labeller

Write your labels in your own file, `eval/laravel/labels/<your GitHub user name>.yml`, as a list of pull requests (`app`, `number`, then the fields above), and open a pull request with it. Don't read the `expected` labels in prs.yml until yours are committed. Labelling 3 to 5 of the pull requests helps.
