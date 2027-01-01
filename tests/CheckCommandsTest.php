<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

final class CheckCommandsTest extends TestCase
{
    public function testCheckFileLinesPassesWhenUnderLimitAndFailsWhenExceeded(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Small.php', "<?php\n// line 2\n");

        $this->artisan('find:file-lines', ['--path' => ['app'], '--max' => 5])
            ->assertExitCode(0);

        $this->writeTempFile('app/Large.php', "<?php\n" . str_repeat("// line\n", 10));

        $this->artisan('find:file-lines', ['--path' => ['app'], '--max' => 5])
            ->assertExitCode(1);
    }

    public function testCheckFunDetectsAndFixesSnakeCaseRelations(): void
    {
        $this->useTempBasePath();
        $modelPath = $this->writeTempFile('app/Models/Sample.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sample
{
    public function user_profile(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
PHP);

        $this->artisan('find:fun', ['--only' => true])
            ->expectsOutputToContain('user_profile')
            ->assertExitCode(1);

        $this->artisan('find:fun', ['--only' => true, '--fix' => true])
            ->assertExitCode(0);

        self::assertStringContainsString('function userProfile(): BelongsTo', File::get($modelPath));
    }

    public function testCheckBladeClassValidatesRouteAndClassComments(): void
    {
        $this->useTempBasePath();
        Route::get('/dashboard', static fn() => 'ok');

        $this->writeTempFile('resources/views/valid.blade.php', '{{-- route /dashboard --}}<div>OK</div>');
        $this->writeTempFile('resources/views/ignored.blade.php', '{{-- class ignore --}}<div>Ignored</div>');

        $this->artisan('find:blade-class')
            ->assertExitCode(0);

        $this->writeTempFile('resources/views/broken.blade.php', '{{-- route /non-existent-route --}}<div>Fail</div>');

        $this->artisan('find:blade-class')
            ->assertExitCode(1);
    }
}
