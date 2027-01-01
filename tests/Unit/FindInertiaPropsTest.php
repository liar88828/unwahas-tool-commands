<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindInertiaPropsTest extends TestCase
{
    public function testSingleControllerActionScanAndExecute(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/MasterSoalController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class MasterSoalController
{
    public function index()
    {
        return Inertia::render('MasterSoal', ['items' => []]);
    }
}
PHP);
        $tsxPath = $this->writeTempFile('resources/js/pages/MasterSoal.tsx', <<<'TSX'
export default function MasterSoal({ items }: Props) {
    return <div />;
}
TSX);

        $this->artisan('find:inertia-props', ['controller' => 'MasterSoalController@index'])
            ->expectsOutputToContain('INVALID')
            ->assertExitCode(1);

        $this->artisan('find:inertia-props', ['controller' => 'MasterSoalController@index', '--execute' => true])
            ->expectsOutputToContain('UPDATED')
            ->assertExitCode(0);

        self::assertStringContainsString('}: MasterSoalControllerIndex)', File::get($tsxPath));

        $this->artisan('find:inertia-props', ['controller' => 'MasterSoalController@index'])
            ->expectsOutputToContain('VALID')
            ->assertExitCode(0);
    }

    public function testRejectsInvalidControllerActionFormat(): void
    {
        $this->useTempBasePath();

        $this->artisan('find:inertia-props', ['controller' => 'InvalidFormat'])
            ->expectsOutputToContain('Invalid format')
            ->assertExitCode(1);
    }
}
