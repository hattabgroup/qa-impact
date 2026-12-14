<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\Note;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Methods Laravel calls on the app's objects: API resources, validation rules, Responsables,
 * exceptions, the hooks of queued jobs, and model casts (FrameworkCallDerivation).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelFrameworkCallImpactTest extends TestCase
{
    private const array DEFAULTS = ['resource' => "'user'", 'base' => "'v1'", 'rule' => "'upper'", 'legacy' => 'true', 'csv' => "'a,b'", 'exception' => "'failed'", 'failed' => "'welcome failed'", 'cast' => '100', 'unused' => "'never'"];

    private const array APP = [
        'app/Http/Resources/BaseResource.php' => <<<'PHP'
            <?php

            namespace App\Http\Resources;

            use Illuminate\Http\Resources\Json\JsonResource;

            abstract class BaseResource extends JsonResource
            {
                public function with($request): array
                {
                    return ['version' => {base}];
                }
            }

            PHP,
        'app/Http/Resources/UserResource.php' => <<<'PHP'
            <?php

            namespace App\Http\Resources;

            class UserResource extends BaseResource
            {
                public function toArray($request): array
                {
                    return ['type' => {resource}];
                }

                public function helper(): string
                {
                    return {unused};
                }
            }

            PHP,
        'app/Rules/Uppercase.php' => <<<'PHP'
            <?php

            namespace App\Rules;

            use Closure;
            use Illuminate\Contracts\Validation\ValidationRule;

            class Uppercase implements ValidationRule
            {
                public function validate(string $attribute, mixed $value, Closure $fail): void
                {
                    $fail({rule});
                }
            }

            PHP,
        'app/Rules/LegacyRule.php' => <<<'PHP'
            <?php

            namespace App\Rules;

            use Illuminate\Contracts\Validation\Rule;

            class LegacyRule implements Rule
            {
                public function passes($attribute, $value): bool
                {
                    return {legacy};
                }

                public function message(): string
                {
                    return 'invalid';
                }
            }

            PHP,
        'app/Rules/StrictLegacyRule.php' => <<<'PHP'
            <?php

            namespace App\Rules;

            class StrictLegacyRule extends LegacyRule
            {
            }

            PHP,
        'app/Exports/CsvExport.php' => <<<'PHP'
            <?php

            namespace App\Exports;

            use Illuminate\Contracts\Support\Responsable;

            class CsvExport implements Responsable
            {
                public function toResponse($request): string
                {
                    return {csv};
                }
            }

            PHP,
        'app/Exceptions/PaymentFailed.php' => <<<'PHP'
            <?php

            namespace App\Exceptions;

            class PaymentFailed extends \RuntimeException
            {
                public function render(): string
                {
                    return {exception};
                }
            }

            PHP,
        'app/Jobs/SendWelcome.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            use Illuminate\Contracts\Queue\ShouldQueue;
            use Illuminate\Foundation\Bus\Dispatchable;

            class SendWelcome implements ShouldQueue
            {
                use Dispatchable;

                public function handle(): void
                {
                }

                public function failed(\Throwable $e): string
                {
                    return {failed};
                }
            }

            PHP,
        'app/Casts/Money.php' => <<<'PHP'
            <?php

            namespace App\Casts;

            use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

            class Money implements CastsAttributes
            {
                public function get($model, string $key, mixed $value, array $attributes): int
                {
                    return $value * {cast};
                }

                public function set($model, string $key, mixed $value, array $attributes): int
                {
                    return $value;
                }
            }

            PHP,
        'app/Models/User.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use App\Casts\Money;
            use Illuminate\Database\Eloquent\Model;

            class User extends Model
            {
                protected function casts(): array
                {
                    return ['balance' => Money::class, 'born_at' => 'datetime'];
                }
            }

            PHP,
        'app/Models/Order.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            class Order extends Model
            {
                protected $casts = ['total' => \App\Casts\Money::class . ':2', 'paid' => 'boolean'];
            }

            PHP,
        'app/Http/Requests/StoreUserRequest.php' => <<<'PHP'
            <?php

            namespace App\Http\Requests;

            use App\Rules\Uppercase;
            use Illuminate\Foundation\Http\FormRequest;

            class StoreUserRequest extends FormRequest
            {
                public function rules(): array
                {
                    return ['name' => ['required', new Uppercase()]];
                }
            }

            PHP,
        'app/Http/Controllers/UserController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Exceptions\PaymentFailed;
            use App\Exports\CsvExport;
            use App\Http\Requests\StoreUserRequest;
            use App\Http\Resources\UserResource;
            use App\Jobs\SendWelcome;
            use App\Models\User;
            use App\Rules\StrictLegacyRule;
            use Illuminate\Http\Request;

            class UserController
            {
                public function index(): mixed
                {
                    return UserResource::collection(User::all());
                }

                public function show(User $user): mixed
                {
                    return new UserResource($user);
                }

                public function store(StoreUserRequest $request): void
                {
                    SendWelcome::dispatch();
                }

                public function update(Request $request): void
                {
                    $request->validate(['name' => new StrictLegacyRule()]);
                }

                public function export(): mixed
                {
                    return new CsvExport();
                }

                public function pay(): void
                {
                    throw new PaymentFailed();
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\UserController;
            use Illuminate\Support\Facades\Route;

            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{user}', [UserController::class, 'show']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{user}', [UserController::class, 'update']);
            Route::get('/export', [UserController::class, 'export']);
            Route::post('/pay', [UserController::class, 'pay']);

            PHP,
        'tests/Feature/UserResourceTest.php' => <<<'PHP'
            <?php

            namespace Tests\Feature;

            use App\Http\Resources\UserResource;

            class UserResourceTest
            {
                public function testItRenders(): void
                {
                    new UserResource(null);
                }
            }

            PHP,
    ];

    public function testMethodsLaravelCallsAreEdges(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $line = static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display . ' ' . $e->strength->value . ' (' . $e->via . ')';

        self::assertSame([
            'App\Http\Controllers\UserController::export() → App\Exports\CsvExport::toResponse() inferred (new App\Exports\CsvExport)',
            'App\Http\Controllers\UserController::index() → App\Http\Resources\UserResource::toArray() inferred (App\Http\Resources\UserResource::collection())',
            'App\Http\Controllers\UserController::index() → App\Http\Resources\UserResource::with() inferred (App\Http\Resources\UserResource::collection())',
            'App\Http\Controllers\UserController::pay() → App\Exceptions\PaymentFailed::render() inferred (new App\Exceptions\PaymentFailed)',
            'App\Http\Controllers\UserController::show() → App\Http\Resources\UserResource::toArray() inferred (new App\Http\Resources\UserResource)',
            'App\Http\Controllers\UserController::show() → App\Http\Resources\UserResource::with() inferred (new App\Http\Resources\UserResource)',
            'App\Http\Controllers\UserController::update() → App\Rules\StrictLegacyRule::message() inferred (new App\Rules\StrictLegacyRule)',
            'App\Http\Controllers\UserController::update() → App\Rules\StrictLegacyRule::passes() inferred (new App\Rules\StrictLegacyRule)',
            'App\Http\Requests\StoreUserRequest::rules() → App\Rules\Uppercase::validate() inferred (new App\Rules\Uppercase)',
            'App\Jobs\SendWelcome::handle() → App\Jobs\SendWelcome::failed() inferred (queued App\Jobs\SendWelcome)',
            "App\\Models\\Order::\$casts → App\\Casts\\Money::get() inferred ('total' => App\\Casts\\Money)",
            "App\\Models\\Order::\$casts → App\\Casts\\Money::set() inferred ('total' => App\\Casts\\Money)",
            "App\\Models\\User::casts() → App\\Casts\\Money::get() inferred ('balance' => App\\Casts\\Money)",
            "App\\Models\\User::casts() → App\\Casts\\Money::set() inferred ('balance' => App\\Casts\\Money)",
        ], array_map($line, $service->reader()->derivedEdges($snapshot, ['framework_call'])), 'tests/ creates a UserResource too: left out');
    }

    public function testAChangeInAMethodLaravelCallsListsWhatCreatesTheObject(): void
    {
        self::assertSame(['ep:route:GET:/users', 'ep:route:GET:/users/{user}'], self::reached(['resource' => "'member'"]), 'new UserResource, UserResource::collection()');
        self::assertSame(['ep:route:GET:/users', 'ep:route:GET:/users/{user}'], self::reached(['base' => "'v2'"]), 'with(), inherited from the base resource');
        self::assertSame(['ep:route:POST:/users'], self::reached(['rule' => "'upper case'"]), 'a rule in a form request');
        self::assertSame(['ep:route:PUT:/users/{user}'], self::reached(['legacy' => 'false']), 'passes(), inherited by the rule the controller creates');
        self::assertSame(['ep:route:GET:/export'], self::reached(['csv' => "'a;b'"]));
        self::assertSame(['ep:route:POST:/pay'], self::reached(['exception' => "'declined'"]));
        self::assertSame(['ep:job:App\Jobs\SendWelcome', 'ep:route:POST:/users'], self::reached(['failed' => "'not welcomed'"]), 'failed(), a hook of the job, and the route that dispatches it');
    }

    public function testAChangeInACastNotesTheModelsWhoseCastsUseIt(): void
    {
        $result = self::analysis(['cast' => '1000']);

        self::assertSame([], $result->reached);
        self::assertSame([
            'App\Models\Order::$casts: reading and writing the attributes of Order',
            'App\Models\User::casts(): reading and writing the attributes of User',
        ], array_map(static fn(Note $n): string => $n->symbol . ': ' . $n->detail, array_values(array_filter($result->notes, static fn(Note $n): bool => 'eloquent_property' === $n->reason))));
    }

    public function testAMethodLaravelDoesNotCallIsNotReached(): void
    {
        self::assertSame([], self::reached(['unused' => "'still never'"]));
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo ??= LaravelSkeleton::modern();
        $placeholders = array_combine(array_map(static fn(string $k): string => '{' . $k . '}', array_keys($values)), array_values($values));
        foreach (self::APP as $path => $code) {
            $repo->write($path, strtr($code, $placeholders));
        }

        return $repo;
    }

    private static function service(TempGitRepo $repo): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
    }

    /**
     * @param array<string, string> $changes values that differ in the head commit
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        $ids = array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, self::analysis($changes)->reached)));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, string> $changes values that differ in the head commit
     */
    private static function analysis(array $changes): AnalysisResult
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }
}
