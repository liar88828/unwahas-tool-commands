<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class FindDtoTsTest extends TestCase
{
    private function ensureSpatieStubs(): void
    {
        if (! class_exists(\Spatie\LaravelData\Data::class)) {
            eval(<<<'PHP'
namespace Spatie\LaravelData {
    abstract class Data {}
}
namespace Spatie\LaravelData\Attributes {
    use Attribute;
    #[Attribute(Attribute::TARGET_PROPERTY)]
    class DataCollectionOf {
        public function __construct(public string $class) {}
    }
}
namespace Spatie\TypeScriptTransformer\Attributes {
    use Attribute;
    #[Attribute(Attribute::TARGET_CLASS)]
    class TypeScript {}
    #[Attribute(Attribute::TARGET_PROPERTY)]
    class LiteralTypeScriptType {
        public function __construct(public string $type) {}
    }
    #[Attribute(Attribute::TARGET_PROPERTY)]
    class TypeScriptType {
        public function __construct(public string $type) {}
    }
}
PHP);
        }
    }

    public function testDetectsAndFixesMissingTypeScriptAttributes(): void
    {
        $this->ensureSpatieStubs();
        $this->useTempBasePath();

        $dtoPath = $this->writeTempFile('app/Data/ProfileDto.php', <<<'PHP'
<?php

namespace App\Data;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class ProfileDto extends Data
{
    public ?Carbon $verifiedAt = null;
    public UploadedFile $avatar;
    #[DataCollectionOf(ItemDto::class)]
    public array $items = [];
}
PHP);
        require_once $dtoPath;

        $exitCode = \Illuminate\Support\Facades\Artisan::call('find:dto-ts');
        $output = \Illuminate\Support\Facades\Artisan::output();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('MISSING #[TypeScript]', $output);
        self::assertStringContainsString('LiteralTypeScriptType', $output);
        self::assertStringContainsString('DataCollectionOf', $output);

        $this->artisan('find:dto-ts', ['--fix' => true])
            ->expectsOutputToContain('FIXED')
            ->assertExitCode(0);

        $updated = File::get($dtoPath);
        self::assertStringContainsString('#[TypeScript]', $updated);
        self::assertStringContainsString("#[LiteralTypeScriptType('Date | null')]", $updated);
        self::assertStringContainsString("#[LiteralTypeScriptType('File')]", $updated);
        self::assertStringContainsString("#[TypeScriptType('ItemDto[]')]", $updated);
    }
}
