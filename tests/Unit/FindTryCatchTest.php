<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindTryCatchTest extends TestCase
{
    public function testSupportsSingleFileAllPrivateAndIgnoreOptions(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/SingleController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class SingleController
{
    public function ok(): void
    {
        try {
        } catch (\Throwable) {
        }
    }

    /**
     * @ignore-FindTryCatch
     */
    public function ignored(): void {}

    private function helper(): void {}
}
PHP);

        $this->artisan('find:tryCatch', [
            'path' => 'app/Http/Controllers/SingleController.php',
        ])->assertExitCode(0);

        $this->artisan('find:tryCatch', [
            'path' => 'app/Http/Controllers/SingleController.php',
            '--all' => true,
        ])
            ->expectsOutputToContain('helper')
            ->assertExitCode(1);

        $this->artisan('find:tryCatch', [
            'path' => 'app/Http/Controllers/SingleController.php',
            '--all' => true,
            '--ignore' => ['helper'],
        ])->assertExitCode(0);
    }
}
