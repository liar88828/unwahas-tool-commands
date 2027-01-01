<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindResponseTest extends TestCase
{
    public function testDetectsDoubleWrappedDataToArrayAndMissingNamedArgs(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Http/Controllers/BadJsonController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

class BadJsonController
{
    public function doubleWrap()
    {
        return $this->json(['data' => ['a' => 1]]);
    }

    public function toArrayCall()
    {
        return $this->json(
            data: $model->toArray(),
            message: 'ok',
            code: ResponseCode::SUCCESS->httpCode(),
        );
    }

    public function legacyOk()
    {
        // @ignore-FindResponse
        return response()->json(['ok' => true]);
    }

    public function legacyJsonResponse()
    {
        return $this->jsonResponse(['ok' => true]);
    }
}
PHP);

        $this->artisan('find:response', ['--report' => true])
            ->expectsOutputToContain("DO NOT WRAP IN ['data' => ...]")
            ->expectsOutputToContain('DO NOT USE ->toArray()')
            ->assertExitCode(1);
    }
}
