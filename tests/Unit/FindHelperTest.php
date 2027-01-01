<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindHelperTest extends TestCase
{
    public function testReportsCleanWhenNoHelpersExistAndFailsOnMissingDir(): void
    {
        $this->useTempBasePath();

        $this->artisan('find:helper', ['--pages' => 'resources/missing'])
            ->expectsOutputToContain('Directory not found')
            ->assertExitCode(1);

        $this->writeTempFile('resources/js/pages/Clean.tsx', <<<'TSX'
export default function Clean() {
    return <div>Clean</div>;
}
TSX);

        $this->artisan('find:helper')
            ->expectsOutputToContain('0 inline helpers found.')
            ->assertExitCode(0);
    }

    public function testDetectsReexportsConstantsComponentFormattersAndIntl(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/js/pages/Dirty.tsx', <<<'TSX'
export { formatDate } from '@/lib/formater';
const STATUS_LIST = ['a', 'b'];
function localHelper(a: string) { return a; }
export default function Dirty() {
    const formatPrice = (n: number) => String(n);
    const d = new Date().toLocaleDateString();
    // @ignore-FindHelper
    const ignored = new Date().toLocaleTimeString();
    return <div>{formatPrice(1)}{d}</div>;
}
TSX);

        $this->artisan('find:helper', ['--view' => true])
            ->expectsOutputToContain('Helper Re-export')
            ->expectsOutputToContain('Local Constant')
            ->expectsOutputToContain('Helper Function')
            ->expectsOutputToContain('Arrow Helper')
            ->expectsOutputToContain('Inline Utility')
            ->assertExitCode(1);
    }
}
