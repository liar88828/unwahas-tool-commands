<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\Route;
use Unwahas\Tool\Tests\TestCase;

final class FindBladeClassTest extends TestCase
{
    public function testReportsMissingDirectory(): void
    {
        $this->useTempBasePath();

        $this->artisan('find:blade-class', ['--path' => 'resources/missing'])
            ->expectsOutputToContain('Path not found')
            ->assertExitCode(1);
    }

    public function testValidatesControllerReferencesAndIgnoreOptions(): void
    {
        $this->useTempBasePath();
        Route::get('/home', static fn () => 'ok');

        $controllerCode = <<<'PHP'
<?php

namespace App\Http\Controllers;

class SampleBladeController
{
    public function index(): void {}
}
PHP;
        $ctrlPath = $this->writeTempFile('app/Http/Controllers/SampleBladeController.php', $controllerCode);
        require_once $ctrlPath;

        $this->writeTempFile('resources/views/ok.blade.php', "{{-- class SampleBladeController@index --}}\n<div>OK</div>");
        $this->writeTempFile('resources/views/route-ok.blade.php', "{{-- route /home --}}\n<div>OK</div>");
        $this->writeTempFile('resources/views/no-comment.blade.php', '<div>No comment</div>');
        $this->writeTempFile('resources/views/ignored-cli.blade.php', "{{-- class IgnoredCtrl@index --}}\n<div>Skip</div>");

        $this->artisan('find:blade-class', ['--ignore' => ['IgnoredCtrl']])
            ->expectsOutputToContain('All referenced classes/methods exist.')
            ->assertExitCode(0);
    }

    public function testDetectsMissingClassAndMissingMethod(): void
    {
        $this->useTempBasePath();
        $ctrlPath = $this->writeTempFile('app/Http/Controllers/ExistingBladeController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class ExistingBladeController
{
    public function index(): void {}
}
PHP);
        require_once $ctrlPath;

        $this->writeTempFile('resources/views/bad-method.blade.php', "{{-- class ExistingBladeController@missingMethod --}}\n");
        $this->writeTempFile('resources/views/bad-class.blade.php', "{{-- class MissingController@index --}}\n");

        $this->artisan('find:blade-class')
            ->expectsOutputToContain('method not exist')
            ->expectsOutputToContain('class not exist')
            ->assertExitCode(1);
    }
}
