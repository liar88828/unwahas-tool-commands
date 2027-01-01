<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Unwahas\Tool\Tests\TestCase;

final class FindSortTest extends TestCase
{
    public function testValidatesBladeAndInertiaSortsAndFixesLivewireSortTest(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Livewire/UsersTable.php', <<<'PHP'
<?php

namespace App\Livewire;

class UsersTable
{
    public function render()
    {
        $this->tableFilters(['name', 'email']);
        return view('livewire.users-table');
    }
}
PHP);

        $this->writeTempFile('resources/views/livewire/users-table.blade.php', <<<'BLADE'
<table>
    <thead>
        @include('livewire.partials.header')
        <x-sort-th field="name" />
        <x-sort-th field="created_at" />
    </thead>
</table>
BLADE);
        $this->writeTempFile('resources/views/livewire/partials/header.blade.php', '<tr><th>Header</th></tr>');
        $this->writeTempFile('resources/views/orphan.blade.php', '<x-sort-th field="id" />');

        $testPath = $this->writeTempFile('tests/Feature/UsersTableTest.php', <<<'PHP'
<?php

namespace Tests\Feature;

class UsersTableTest
{
    public function testIndex(): void
    {
        Livewire::test(UsersTable::class)->assertOk();
    }
}
PHP);

        $this->artisan('find:sort', ['--test' => true])
            ->expectsOutputToContain('missing: created_at')
            ->expectsOutputToContain('NO CLASS')
            ->expectsOutputToContain('NO METHOD')
            ->assertExitCode(1);

        $this->artisan('find:sort', ['--class' => true])
            ->expectsOutputToContain('orphan')
            ->assertExitCode(1);

        $this->artisan('find:sort', ['--test-fix' => true]);

        self::assertStringContainsString('allowed_sorts_test', File::get($testPath));
    }

    public function testValidatesInertiaViewsEnumsImportsAndPatchesInertiaTest(): void
    {
        $this->useTempBasePath();

        $enumPath = $this->writeTempFile('app/Enums/UserSortEnum.php', <<<'PHP'
<?php

namespace App\Enums;

enum UserSortEnum: string
{
    case Name = 'name';
    case Email = 'email';
}
PHP);
        require_once $enumPath;

        $this->writeTempFile('app/Http/Controllers/EnumSortController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Enums\UserSortEnum;

class EnumSortController
{
    public function index()
    {
        $this->requestFilter(allowedSorts: array_column(UserSortEnum::cases(), 'value'));
        return Inertia::render('Users/Index');
    }
}
PHP);

        Route::get('/users-sort', ['uses' => 'App\Http\Controllers\EnumSortController@index'])->name('users.sort');

        $this->writeTempFile('resources/js/components/SortHeader.tsx', <<<'TSX'
import { UserSortEnum } from '@/generated/generated.ts/App/Enums';

export function SortHeader() {
    return (
        <thead>
            <TH field="name" />
            <TH field="email" />
        </thead>
    );
}
TSX);

        $this->writeTempFile('resources/js/pages/Users/Index.tsx', <<<'TSX'
import { SortHeader } from '@/components/SortHeader';
import { Helper } from './Helper';

export default function Index() {
    return <table><SortHeader /><Helper /></table>;
}
TSX);
        $this->writeTempFile('resources/js/pages/Users/Helper.tsx', 'export function Helper() { return null; }');

        $testPath = $this->writeTempFile('tests/Feature/EnumSortControllerTest.php', <<<'PHP'
<?php

namespace Tests\Feature;

use App\Http\Controllers\EnumSortController;

class EnumSortControllerTest
{
    public function testIndex(): void
    {
        $this->get(route('users.sort'))->assertOk();
    }
}
PHP);

        // Patch missing allowed_sorts_test using UserSortEnum::cases()
        $this->artisan('find:sort', ['--skip-view' => true, '--enum-strict' => true, '--test-fix' => true])
            ->expectsOutputToContain('FIXED')
            ->assertExitCode(0);

        $patched = File::get($testPath);
        self::assertStringContainsString('UserSortEnum::cases()', $patched);

        // Re-run --enum-strict now that test is patched -> should pass completely
        $this->artisan('find:sort', ['--skip-view' => true, '--skip-ok' => true, '--enum-strict' => true])
            ->assertExitCode(0);
    }

    public function testValidatesInertiaViewsAndEnumsWithDiffFilter(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Http/Controllers/ReportSortController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class ReportSortController
{
    public function index()
    {
        $this->requestFilter(allowedSorts: ['title']);
        return Inertia::render('ReportPage');
    }
}
PHP);

        $this->writeTempFile('resources/js/pages/ReportPage.tsx', <<<'TSX'
export default function ReportPage() {
    return <TH field="unknown_col" />;
}
TSX);

        Process::fake([
            'git status --porcelain' => Process::result(output: "M  app/Http/Controllers/ReportSortController.php\n"),
        ]);

        $this->artisan('find:sort', ['--view-inertia' => true, '--enum' => true, '--skip-view' => true, '--diff' => true])
            ->expectsOutputToContain('missing: unknown_col')
            ->expectsOutputToContain('NO ENUM')
            ->assertExitCode(1);
    }

    public function testResolvesEnumsViaFqcnGroupedUseAndSameNamespace(): void
    {
        $this->useTempBasePath();

        $groupedEnum = $this->writeTempFile('app/Enums/GroupedSortEnum.php', <<<'PHP'
<?php

namespace App\Enums;

enum GroupedSortEnum: string
{
    case Title = 'title';
}
PHP);
        require_once $groupedEnum;

        $localEnum = $this->writeTempFile('app/Http/Controllers/LocalSortEnum.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

enum LocalSortEnum: string
{
    case Code = 'code';
}
PHP);
        require_once $localEnum;

        $this->writeTempFile('app/Http/Controllers/ResolveVariantsController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Enums\{OtherEnum, GroupedSortEnum};

class ResolveVariantsController
{
    public function grouped()
    {
        $this->requestFilter(allowedSorts: array_column(GroupedSortEnum::cases(), 'value'));
        return Inertia::render('GroupedPage');
    }

    public function fqcn()
    {
        $this->requestFilter(allowedSorts: array_column(\App\Enums\GroupedSortEnum::cases(), 'value'));
        return Inertia::render('FqcnPage');
    }

    public function sameNamespace()
    {
        $this->requestFilter(allowedSorts: array_column(LocalSortEnum::cases(), 'value'));
        return Inertia::render('LocalPage');
    }
}
PHP);

        $this->writeTempFile('resources/js/pages/GroupedPage.tsx', "import { GroupedSortEnum } from '@/generated/generated.ts';\nexport default function GroupedPage() { return <TH field=\"title\" />; }\n");
        $this->writeTempFile('resources/js/pages/FqcnPage.tsx', "import { GroupedSortEnum } from '@/generated/generated.ts';\nexport default function FqcnPage() { return <TH field=\"title\" />; }\n");
        $this->writeTempFile('resources/js/pages/LocalPage.tsx', "import { LocalSortEnum } from '@/generated/generated.ts';\nexport default function LocalPage() { return <TH field=\"code\" />; }\n");

        $this->artisan('find:sort', ['--view-inertia' => true, '--enum' => true, '--skip-view' => true])
            ->assertExitCode(0);
    }
}
