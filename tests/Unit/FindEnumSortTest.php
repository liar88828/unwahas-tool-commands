<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindEnumSortTest extends TestCase
{
    public function testPassesWhenControllerUsesSortAndFilterEnumsAndUnitTestCoversBoth(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $sortEnumPath = $this->writeTempFile('app/Data/Enum/SampleSortCol.php', <<<'PHP'
<?php

namespace App\Data\Enum;

enum SampleSortCol: string
{
    case Name = 'name';
}
PHP);
        require_once $sortEnumPath;

        $filterEnumPath = $this->writeTempFile('app/Data/Enum/SampleSortFilter.php', <<<'PHP'
<?php

namespace App\Data\Enum;

enum SampleSortFilter: string
{
    case Status = 'status';
}
PHP);
        require_once $filterEnumPath;

        $this->writeTempFile('app/Http/Controllers/SortController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Data\Enum\SampleSortCol;
use App\Data\Enum\SampleSortFilter;

class SortController
{
    public function index()
    {
        $this->requestFilter(
            allowedSorts: SampleSortCol::values(),
            allowedFilters: SampleSortFilter::values(),
        );
    }
}
PHP);

        $this->writeTempFile('tests/Unit/SortControllerTest.php', <<<'PHP'
<?php

use App\Data\Enum\SampleSortCol;
use App\Data\Enum\SampleSortFilter;

test('allowed sorts and filters', function () {
    foreach (SampleSortCol::cases() as $sort) {
        $s = $sort->value;
    }

    foreach (SampleSortFilter::values() as $filter) {
        $f = $filter;
    }
});
PHP);

        $this->artisan('find:enum-sort', ['--test' => true, '--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(0);

        $resultFile = $resultDir . '/FindEnumSort.txt';
        self::assertFileExists($resultFile);
        $contents = File::get($resultFile);
        self::assertStringContainsString('SampleSortCol', $contents);
        self::assertStringContainsString('SampleSortFilter', $contents);
        self::assertStringContainsString('all checks passed', $contents);
        self::assertStringContainsString('Enum sort checks passed.', $contents);
    }

    public function testFailsWhenSortOrFilterEnumIsMissing(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $this->writeTempFile('app/Http/Controllers/BrokenSortController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class BrokenSortController
{
    public function index()
    {
        $this->requestFilter(
            allowedSorts: ['name'],
            allowedFilters: ['status'],
        );
    }
}
PHP);

        $this->artisan('find:enum-sort', ['--test' => true, '--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(1);

        $contents = File::get($resultDir . '/FindEnumSort.txt');
        self::assertStringContainsString('missing sort enum', $contents);
        self::assertStringContainsString('missing filter enum', $contents);
        self::assertStringContainsString('missing unit test file', $contents);
    }

    public function testFailsWhenUnitTestMissesEnumLoop(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Http/Controllers/PartialLoopController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class PartialLoopController
{
    public function index()
    {
        $this->requestFilter(
            allowedSorts: PartialSortCol::values(),
            allowedFilters: PartialFilter::values(),
        );
    }
}
PHP);

        $this->writeTempFile('tests/Unit/PartialLoopControllerTest.php', <<<'PHP'
<?php

test('allowed sorts and filters', function () {
    foreach (PartialSortCol::cases() as $sort) {
        $s = $sort->value;
    }

    $ref = PartialFilter::class;
});
PHP);

        $this->artisan('find:enum-sort', ['--test' => true])
            ->expectsOutputToContain('NO LOOP IN TEST')
            ->assertExitCode(1);
    }
}
