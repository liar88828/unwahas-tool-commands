<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindOptimizeTest extends TestCase
{
    public function testPassesWhenInstanceWithUsesColumnSelectOrIgnoreComment(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Good.php', <<<'PHP'
<?php
$q->with(['profile:id,user_id'])->loadMissing('roles:id,name');
// find:optimize-ignore
$q->load('ignoredRelation');
PHP);

        $this->artisan('find:optimize')
            ->expectsOutputToContain('OK, all eager loads use select.')
            ->assertExitCode(0);
    }
}
