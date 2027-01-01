<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\Route;
use Unwahas\Tool\Tests\TestCase;

final class FindLayoutTest extends TestCase
{
    public function testValidatesOkLayoutAndDetectsCommonBreadcrumbErrors(): void
    {
        $this->useTempBasePath();
        Route::prefix('admin')->group(function (): void {
            Route::get('/users', ['uses' => 'App\Http\Controllers\UserLayoutController@index']);
        });

        $this->writeTempFile('app/Http/Controllers/UserLayoutController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class UserLayoutController
{
    public function index()
    {
        return Inertia::render('Admin/Users', ['title' => 'Users']);
    }

    public function wrongKey()
    {
        return Inertia::render('Admin/WrongKey', []);
    }

    public function skipped()
    {
        // @ignore-FindLayout
        return Inertia::render('Admin/Skipped', []);
    }
}
PHP);

        $this->writeTempFile('resources/js/pages/Admin/Users.tsx', <<<'TSX'
export default function Users() { return <div />; }
Users.layout = ({ title }: any) => ({
    breadcrumbs: [
        { title: 'Dashboard', href: '#' },
        { title, href: UserLayoutController.index().url },
    ],
});
TSX);

        $this->writeTempFile('resources/js/pages/Admin/WrongKey.tsx', <<<'TSX'
export default function WrongKey() { return <div />; }
WrongKey.layout = {
    breadcrumb: [{ title: 'Home', href: UserLayoutController.wrongKey().url }],
};
TSX);

        $this->artisan('find:layout', ['--title' => true, '--report' => true])
            ->expectsOutputToContain('WRONG KEY (breadcrumb)')
            ->assertExitCode(1);
    }
}
