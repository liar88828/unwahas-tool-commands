<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class HandlesIgnoreCommentsTest extends TestCase
{
    public function testCommandsRespectStandardIgnoreTagOnSameOrPreviousLine(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('resources/js/pages/TextIgnored.tsx', <<<'TSX'
// @ignore-FindText
<span className="text-xs">ignored</span>
TSX);

        $this->artisan('find:text', ['--less' => 16])
            ->expectsOutputToContain('0 size(s) below 16px.')
            ->assertExitCode(0);

        $this->writeTempFile('app/Models/IgnoredRelationModel.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IgnoredRelationModel
{
    // @ignore-FindFun
    public function user_profile(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
PHP);

        $this->artisan('find:fun')
            ->expectsOutputToContain('OK, no snake_case relations.')
            ->assertExitCode(0);
    }
}
