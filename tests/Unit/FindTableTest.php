<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindTableTest extends TestCase
{
    public function testFiltersOkTablesWithReportAndThOptions(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/ListController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class ListController
{
    public function index()
    {
        return Inertia::render('ListPage', [
            'items' => $this->service->paginate(),
        ]);
    }
}
PHP);
        $this->writeTempFile('resources/js/pages/ListPage.tsx', <<<'TSX'
export default function ListPage({ items }: any) {
    return (
        <div>
            <TH field="name" />
            <TH field="email" />
            <TableBody>{items.length === 0 ? null : items.map(() => null)}</TableBody>
        </div>
    );
}
TSX);

        $this->artisan('find:table', ['--report' => true])
            ->expectsOutputToContain('0 row(s), 0 missing.')
            ->assertExitCode(0);

        $this->artisan('find:table', ['--th-more' => 1])
            ->expectsOutputToContain('1 OK table(s) matched the TH filter.')
            ->assertExitCode(0);

        $this->artisan('find:table', ['--th-less' => 2])
            ->expectsOutputToContain('0 OK table(s) matched the TH filter.')
            ->assertExitCode(0);
    }
}
