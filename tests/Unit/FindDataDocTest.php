<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindDataDocTest extends TestCase
{
    public function testReportsCleanWhenAllCollectionPropsHaveParam(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Data/CleanData.php', <<<'PHP'
<?php

namespace App\Data;

class CleanData
{
    /**
     * @param array<int, string> $items
     */
    public function __construct(
        public array $items = [],
    ) {
    }
}
PHP);

        $this->artisan('find:data-doc')
            ->expectsOutputToContain('Clean.')
            ->assertExitCode(0);
    }

    public function testDetectsMissingParamOnTypedArrayProperty(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Data/MissingParamData.php', <<<'PHP'
<?php

namespace App\Data;

class MissingParamData
{
    public function __construct(
        public array $items = [],
    ) {
    }
}
PHP);

        $this->artisan('find:data-doc')
            ->expectsOutputToContain('MISSING')
            ->assertExitCode(1);
    }
}
