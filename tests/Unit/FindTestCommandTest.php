<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindTestCommandTest extends TestCase
{
    public function testFindSingleMethodAndScanRelationsAndFormatErrorFile(): void
    {
        $base = $this->useTempBasePath();
        config()->set('unwahas-tool-config.result_path', $base . '/results');

        $this->writeTempFile('tests/Feature/ExampleCallerTest.php', <<<'PHP'
<?php

namespace Tests\Feature;

class ExampleCallerTest
{
    public function test_calls_target(): void
    {
        $svc->myTargetMethod();
    }
}
PHP);

        $this->artisan('find:test', ['method' => 'myTargetMethod'])
            ->expectsOutputToContain('test_calls_target')
            ->assertExitCode(0);

        $this->writeTempFile('app/Models/Order.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order
{
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
PHP);

        $this->artisan('find:test', ['--relation' => true, '--all' => true])
            ->expectsOutputToContain('no OrderTest.php')
            ->assertExitCode(1);

        $rawErrorPath = $this->writeTempFile('raw-errors.txt', <<<'TXT'
FAILED Tests\Feature\SampleTest > it fails
Expected true to be false.
at tests/Feature/SampleTest.php:12
TXT);

        $this->artisan('find:test', ['--format' => $rawErrorPath])
            ->expectsOutputToContain('1 failed test(s) parsed:')
            ->assertExitCode(0);

        self::assertFileExists($base . '/results/raw-errors-formatted.txt');
    }

    public function testCheckTestPropertiesFixRenamesGenericService(): void
    {
        $this->useTempBasePath();
        $testPath = $this->writeTempFile('tests/Unit/ServicePropTest.php', <<<'PHP'
<?php

class ServicePropTest
{
    protected function setUp(): void
    {
        $this->service = new BillingService();
    }

    public function testRun(): void
    {
        $this->service->charge();
    }
}
PHP);

        $this->artisan('find:test', ['--test:check' => true, '--fix' => true])
            ->expectsOutputToContain('Fixed 1 test file(s).')
            ->assertExitCode(0);

        self::assertStringContainsString('$this->billingService->charge()', File::get($testPath));
    }

    public function testScanAllScanDirectoryErrorModePestAndExceptTest(): void
    {
        $base = $this->useTempBasePath();
        config()->set('unwahas-tool-config.result_path', $base . '/results');

        $ctrlPath = $this->writeTempFile('app/Http/Controllers/SampleScanController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class SampleScanController
{
    public function coveredMethod(): void {}

    public function uncoveredMethod(): void {}

    /** @deprecated */
    public function deprecatedMethod(): void {}
}
PHP);
        require_once $ctrlPath;

        \Illuminate\Support\Facades\Route::get('/sample-scan', [\App\Http\Controllers\SampleScanController::class, 'coveredMethod'])
            ->name('sample.scan');

        $this->writeTempFile('tests/Feature/SampleScanTest.php', <<<'PHP'
<?php

namespace Tests\Feature;

class SampleScanTest
{
    public function test_covered(): void
    {
        $c->coveredMethod();
    }
}
PHP);

        $this->writeTempFile('tests/Error/SampleScanErrorTest.php', <<<'PHP'
<?php

namespace Tests\Error;

class SampleScanErrorTest
{
    public function test_error_route(): void
    {
        $this->get(route('sample.scan'));
    }
}
PHP);

        $this->writeTempFile('tests/Feature/PestSampleTest.php', <<<'PHP'
<?php

test('pest calls target', function () {
    $svc->pestTarget();
});
PHP);

        $this->artisan('find:test', ['--empty' => true, '--result' => true])
            ->expectsOutputToContain('uncoveredMethod()')
            ->expectsOutputToContain('Total methods without test coverage: 1')
            ->assertExitCode(0);

        $this->artisan('find:test', ['--error' => true, '--exceptTest' => ['SampleScanErrorTest']])
            ->expectsOutputToContain('Total methods without error test coverage:')
            ->assertExitCode(0);

        $this->artisan('find:test', ['--error' => true])
            ->expectsOutputToContain('coveredMethod()')
            ->assertExitCode(0);

        $this->artisan('find:test', ['method' => 'pestTarget', '--pest' => true])
            ->expectsOutputToContain('pest calls target')
            ->assertExitCode(0);
    }
}
