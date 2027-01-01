<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindEnumFilterTest extends TestCase
{
    public function testPassesWhenControllerUsesFilterEnumAndUnitTestCoversIt(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $enumPath = $this->writeTempFile('app/Data/Enum/SampleFilterKey.php', <<<'PHP'
<?php

namespace App\Data\Enum;

enum SampleFilterKey: string
{
    case Status = 'status';
}
PHP);
        require_once $enumPath;

        $this->writeTempFile('app/Http/Controllers/SampleController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Data\Enum\SampleFilterKey;

class SampleController
{
    public function index()
    {
        $this->requestFilter(
            allowedFilters: SampleFilterKey::values(),
        );
    }
}
PHP);

        $this->writeTempFile('tests/Unit/SampleControllerTest.php', <<<'PHP'
<?php

use App\Data\Enum\SampleFilterKey;

test('allowed sorts and filters', function () {
    foreach (SampleFilterKey::cases() as $filter) {
        $value = $filter->value;
    }
});
PHP);

        $this->artisan('find:enum-filter', ['--test' => true, '--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(0);

        $resultFile = $resultDir . '/FindEnumFilter.txt';
        self::assertFileExists($resultFile);
        $contents = File::get($resultFile);
        self::assertStringContainsString('SampleFilterKey', $contents);
        self::assertStringContainsString('all checks passed', $contents);
        self::assertStringContainsString('Enum filter checks passed.', $contents);
    }

    public function testFailsWhenFilterEnumOrUnitTestIsMissing(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $this->writeTempFile('app/Http/Controllers/BrokenFilterController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class BrokenFilterController
{
    public function index()
    {
        $this->requestFilter(
            allowedFilters: ['status'],
        );
    }
}
PHP);

        $this->artisan('find:enum-filter', ['--test' => true, '--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(1);

        $contents = File::get($resultDir . '/FindEnumFilter.txt');
        self::assertStringContainsString('missing filter enum', $contents);
        self::assertStringContainsString('missing unit test file', $contents);
    }

    public function testFailsWhenUnitTestDoesNotLoopOverEnum(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Http/Controllers/NoLoopFilterController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class NoLoopFilterController
{
    public function index()
    {
        $this->requestFilter(
            allowedFilters: NoLoopFilterKey::values(),
        );
    }
}
PHP);

        $this->writeTempFile('tests/Unit/NoLoopFilterControllerTest.php', <<<'PHP'
<?php

test('allowed sorts and filters', function () {
    $name = NoLoopFilterKey::class;
});
PHP);

        $this->artisan('find:enum-filter', ['--test' => true])
            ->expectsOutputToContain('NO LOOP IN TEST')
            ->assertExitCode(1);
    }
}
