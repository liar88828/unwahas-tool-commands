<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

use Illuminate\Support\Facades\File;

final class FindPhpCommandsTest extends TestCase
{
    public function testFindDataDocDetectsAndFixesInlineVar(): void
    {
        $this->useTempBasePath();
        $dtoPath = $this->writeTempFile('app/Data/SampleData.php', <<<'PHP'
<?php

namespace App\Data;

class SampleData
{
    public function __construct(
        /** @var array<int, string> */
        public array $items = [],
    ) {
    }
}
PHP);

        $this->artisan('find:data-doc')
            ->expectsOutputToContain('INLINE')
            ->assertExitCode(0);

        $this->artisan('find:data-doc', ['--fix' => true])
            ->assertExitCode(0);

        self::assertStringContainsString('@param array<int, string> $items', File::get($dtoPath));
    }

    public function testFindModelOptimizeDetectsMissingSelect(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Service.php', "<?php\nUser::with(['profile'])->get();\n");

        $this->artisan('find:model-optimize')
            ->expectsOutputToContain('profile')
            ->assertExitCode(1);
    }

    public function testFindOptimizeDetectsMissingSelectOnInstanceWith(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Service.php', "<?php\n\$query->with(['jenisUjian'])->get();\n");

        $this->artisan('find:optimize')
            ->expectsOutputToContain('jenisUjian')
            ->assertExitCode(1);
    }

    public function testFindResponseValidatesStandardJsonCalls(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/OkController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class OkController
{
    public function index()
    {
        return $this->json(
            data: ['items' => []],
            message: 'OK',
            code: ResponseCode::SUCCESS->httpCode(),
        );
    }
}
PHP);

        $this->artisan('find:response')
            ->assertExitCode(0);

        $this->writeTempFile('app/Http/Controllers/BadController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class BadController
{
    public function index()
    {
        return response()->json(['ok' => true]);
    }
}
PHP);

        $this->artisan('find:response')
            ->assertExitCode(1);
    }

    public function testFindTryCatchDetectsMissingTryCatch(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/DemoController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class DemoController
{
    public function safe(): void
    {
        try {
            // ok
        } catch (\Throwable) {
        }
    }

    public function unsafe(): void
    {
        // missing try/catch
    }
}
PHP);

        $this->artisan('find:tryCatch')
            ->expectsOutputToContain('unsafe')
            ->assertExitCode(1);
    }

    public function testFindLogPassesWhenNoModelsExist(): void
    {
        $this->useTempBasePath();

        $this->artisan('find:log')
            ->expectsOutputToContain('All models use LogsActivity.')
            ->assertExitCode(0);
    }

    public function testFindTestCommandChecksTestProperties(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('tests/SampleTest.php', <<<'PHP'
<?php

class SampleTest
{
    public function testExample(): void
    {
        $this->service->run();
    }
}
PHP);

        $this->artisan('find:test', ['--test:check' => true])
            ->expectsOutputToContain('$this->service')
            ->assertExitCode(1);
    }
}
