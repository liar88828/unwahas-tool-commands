<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindFunTest extends TestCase
{
    public function testDetectsCleanModelsAndInvalidModelOption(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Models/CleanModel.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CleanModel
{
    public function userProfile(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
PHP);

        $this->artisan('find:fun')
            ->expectsOutputToContain('OK, no snake_case relations.')
            ->assertExitCode(0);

        $this->artisan('find:fun', ['--model' => ['']])
            ->expectsOutputToContain('Use --model=Name')
            ->assertExitCode(1);
    }

    public function testResolvesStringUsagesInLoadersWhenResolveFlagIsSet(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Models/Post.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Post
{
    public function post_comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
PHP);

        $ctrlPath = $this->writeTempFile('app/Http/Controllers/PostController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class PostController
{
    public function index(): void
    {
        Post::with(['post_comments'])->get();
        $post->post_comments()->count();
    }
}
PHP);

        $this->artisan('find:fun', ['--model' => ['Post'], '--resolve' => true])
            ->assertExitCode(0);

        $updated = File::get($ctrlPath);
        self::assertStringContainsString("Post::with(['postComments'])", $updated);
        self::assertStringContainsString('$post->postComments()', $updated);
    }
}
