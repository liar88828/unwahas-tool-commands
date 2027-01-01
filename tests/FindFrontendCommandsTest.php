<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

final class FindFrontendCommandsTest extends TestCase
{
    public function testFindHelperDetectsInlineHelpersInPages(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/js/pages/Sample.tsx', <<<'TSX'
const formatName = (v: string) => v.trim();

export default function Sample() {
    return <div>{formatName('test')}</div>;
}
TSX);

        $this->artisan('find:helper')
            ->expectsOutputToContain('formatName()')
            ->assertExitCode(1);
    }

    public function testFindLoggingDetectsConsoleLogAndPhpLogOutsideCatch(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/js/app.ts', "console.log('debug');\n");
        $this->writeTempFile('app/Service.php', "<?php\nLog::info('hello');\n");

        $this->artisan('find:logging', ['--all' => true])
            ->expectsOutputToContain('console.log()')
            ->expectsOutputToContain('Log::info()')
            ->assertExitCode(1);
    }

    public function testFindLayoutDetectsMissingLayoutInInertiaPage(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/PageController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class PageController
{
    public function index()
    {
        return Inertia::render('Dashboard', []);
    }
}
PHP);
        $this->writeTempFile('resources/js/pages/Dashboard.tsx', "export default function Dashboard() { return <div />; }\n");

        $this->artisan('find:layout')
            ->expectsOutputToContain('MISSING layout')
            ->assertExitCode(1);
    }

    public function testFindTableDetectsMissingLengthCheck(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/TableController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class TableController
{
    public function index()
    {
        return Inertia::render('Users', [
            'users' => $this->service->paginate(),
        ]);
    }
}
PHP);
        $this->writeTempFile('resources/js/pages/Users.tsx', <<<'TSX'
export default function Users({ users }: any) {
    return <TableBody>{users.map(() => null)}</TableBody>;
}
TSX);

        $this->artisan('find:table')
            ->expectsOutputToContain('MISSING')
            ->assertExitCode(0);
    }

    public function testFindTextReportsSmallTailwindTextSizes(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/js/pages/TextPage.tsx', '<span className="text-xs text-[10px]">hi</span>');

        $this->artisan('find:text', ['--less' => 16])
            ->expectsOutputToContain('text-xs')
            ->assertExitCode(0);
    }

    public function testFindDtoReportsMissingGeneratedImport(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/UserController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class UserController
{
    public function index()
    {
        return Inertia::render('UserIndex', ['user' => $user]);
    }
}
PHP);
        $this->writeTempFile('resources/js/pages/UserIndex.tsx', <<<'TSX'
interface UserIndexProps {
    user: UserData;
}
export default function UserIndex({ user }: UserIndexProps) {
    return <div />;
}
TSX);

        $this->artisan('find:dto')
            ->expectsOutputToContain('STEP 2: not imported from @/generated')
            ->assertExitCode(1);
    }

    public function testFindSortPassesWhenNoViewsOrClassesMatch(): void
    {
        $this->useTempBasePath();

        $this->artisan('find:sort')
            ->expectsOutputToContain('No sortable views or classes found.')
            ->assertExitCode(0);
    }

    public function testScanInertiaPropsDetectsInvalidPropsTypeName(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/DemoController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class DemoController
{
    public function index()
    {
        return Inertia::render('Demo', ['items' => []]);
    }
}
PHP);
        $this->writeTempFile('resources/js/pages/Demo.tsx', <<<'TSX'
export default function Demo({ items }: Props) {
    return <div />;
}
TSX);

        $this->artisan('find:inertia-props')
            ->expectsOutputToContain('DemoControllerIndex')
            ->assertExitCode(1);
    }

    public function testFindDtoTsFailsGracefullyWhenSpatieDataNotInstalled(): void
    {
        $this->useTempBasePath();

        if (class_exists(\Spatie\LaravelData\Data::class)) {
            $this->markTestSkipped('spatie/laravel-data is installed in this environment.');
        }

        $this->artisan('find:dto-ts')
            ->expectsOutputToContain('spatie/laravel-data is required')
            ->assertExitCode(1);
    }
}
