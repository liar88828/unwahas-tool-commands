<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindLogTest extends TestCase
{
    public function testDetectsModelsWithoutLogsActivityAndMissingTest(): void
    {
        $this->useTempBasePath();

        $modelFile = $this->writeTempFile('app/Models/SampleNoLogModel.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SampleNoLogModel extends Model
{
}
PHP);
        require_once $modelFile;

        $this->artisan('find:log', ['--test' => true])
            ->expectsOutputToContain('SampleNoLogModel')
            ->assertExitCode(1);
    }

    public function testSkipsIgnoredModels(): void
    {
        $this->useTempBasePath();

        $modelFile = $this->writeTempFile('app/Models/IgnoredLogModel.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @ignore-log
 */
class IgnoredLogModel extends Model
{
}
PHP);
        require_once $modelFile;

        $this->artisan('find:log')
            ->expectsOutputToContain('All models use LogsActivity.')
            ->assertExitCode(0);
    }
}
