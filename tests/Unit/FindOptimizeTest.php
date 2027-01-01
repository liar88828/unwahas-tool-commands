<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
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

    public function testIgnoresRedirectWithArrayAccessAndCommentedLinesAndSavesSuggestion(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $this->writeTempFile('app/Sample.php', <<<'PHP'
<?php
return back()->with('success', $result['success']);
return back()->with('scanResult', $result['payload']);
// $biodata = $user->biodata?->loadMissing('valid');
$query->with(['sesi', 'wisuda']);
PHP);

        $this->artisan('find:optimize', ['--result' => true])
            ->expectsOutputToContain("'sesi' → 'sesi:id,...'")
            ->expectsOutputToContain("'wisuda' → 'wisuda:id,...'")
            ->expectsOutputToContain('2 eager load(s) without select.')
            ->assertExitCode(1);

        $resultFile = $resultDir . '/FindOptimize.txt';
        self::assertFileExists($resultFile);
        $contents = File::get($resultFile);
        self::assertStringNotContainsString('success', $contents);
        self::assertStringNotContainsString('payload', $contents);
        self::assertStringNotContainsString('valid', $contents);
        self::assertStringContainsString("'sesi' → 'sesi:id,...'", $contents);
        self::assertStringContainsString("'wisuda' → 'wisuda:id,...'", $contents);
        self::assertStringContainsString('2 eager load(s) without select.', $contents);
    }
}
