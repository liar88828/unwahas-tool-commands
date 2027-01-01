<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindModelOptimizeTest extends TestCase
{
    public function testPassesWhenStaticWithUsesColumnSelectOrIgnoreComment(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Good.php', <<<'PHP'
<?php
User::with(['profile:id,user_id', 'roles:id,name'])->get();
// find:model-optimize-ignore
User::with(['ignoredRelation'])->get();
PHP);

        $this->artisan('find:model-optimize')
            ->expectsOutputToContain('OK, all static Model::with() eager loads use select.')
            ->assertExitCode(0);
    }
}
