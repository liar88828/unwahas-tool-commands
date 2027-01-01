<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindDtoTest extends TestCase
{
    public function testVerifiesValidEndToEndDtoAndFlagsOverEngineeredRelationsAndSwr(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Data/SmallChildData.php', <<<'PHP'
<?php

namespace App\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class SmallChildData extends Data
{
    public function __construct(
        public string $name,
    ) {}
}
PHP);

        $this->writeTempFile('app/Data/ParentItemData.php', <<<'PHP'
<?php

namespace App\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ParentItemData extends Data
{
    public function __construct(
        public int $id,
        public ?SmallChildData $child = null,
    ) {}
}
PHP);

        $this->writeTempFile('resources/js/generated/generated.ts/index.ts', <<<'TS'
export type ParentItemData = { id: number };
TS);

        $this->writeTempFile('app/Http/Services/ItemService.php', <<<'PHP'
<?php

namespace App\Http\Services;

use App\Data\ParentItemData;

class ItemService
{
    public function list()
    {
        return Item::query()->paginate(10);
    }

    public function getDetail()
    {
        return ParentItemData::from([]);
    }
}
PHP);

        $this->writeTempFile('app/Http/Controllers/ItemController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Http\Services\ItemService;

class ItemController
{
    public function __construct(
        private readonly ItemService $itemService,
    ) {}

    public function index()
    {
        return Inertia::render('ItemIndex', [
            'items' => $this->itemService->list(),
        ]);
    }

    public function detail()
    {
        return response()->json($this->itemService->getDetail());
    }
}
PHP);

        $this->writeTempFile('resources/js/pages/ItemIndex.tsx', <<<'TSX'
import type { ParentItemData } from '@/generated/generated.ts';

interface ManualLocalDto {
    foo: string;
}

interface ItemIndexProps {
    items: PaginatedData<ParentItemData>;
    extraObj: { a: string };
}

export default function ItemIndex({ items }: ItemIndexProps) {
    const { data } = useSWR<ParentItemData>(ItemController.detail().url);
    return <div />;
}
TSX);

        $this->artisan('find:dto', ['--over' => '1', '--view' => true])
            ->expectsOutputToContain('STEP 3: missing ->through(ParentItemData)')
            ->expectsOutputToContain('STEP 2: MANUAL DTO')
            ->expectsOutputToContain('VIEW: non-DTO complex prop type')
            ->expectsOutputToContain('OVER-ENGINEERED RELATION')
            ->assertExitCode(1);
    }

    public function testCoversCompactServiceDelegationApiResponseWrapperAndAllowedProps(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('app/Data/LeafData.php', <<<'PHP'
<?php

namespace App\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class LeafData extends Data
{
    public string $label;
    public int $count;
}
PHP);

        $this->writeTempFile('app/Data/LeafApiResponseData.php', <<<'PHP'
<?php

namespace App\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class LeafApiResponseData extends Data
{
    public function __construct(
        public ?LeafData $data = null,
    ) {}
}
PHP);

        $this->writeTempFile('resources/js/generated/generated.ts/index.ts', <<<'TS'
export type LeafData = { label: string; count: number };
export type LeafApiResponseData = { data: LeafData | null };
TS);

        $this->writeTempFile('app/Http/Services/InnerLeafService.php', <<<'PHP'
<?php

namespace App\Http\Services;

use App\Data\LeafData;

class InnerLeafService
{
    public function fetch(): LeafData
    {
        return $this->mapLeaf();
    }

    private function mapLeaf(): LeafData
    {
        return LeafData::from([]);
    }
}
PHP);

        $this->writeTempFile('app/Http/Services/OuterLeafService.php', <<<'PHP'
<?php

namespace App\Http\Services;

class OuterLeafService
{
    public function __construct(
        private readonly InnerLeafService $innerLeafService,
    ) {}

    public function getPayload(): array
    {
        $leaf = $this->innerLeafService->fetch();

        return [
            'leaf' => $leaf,
        ];
    }

    public function getApiLeaf()
    {
        return $this->innerLeafService->fetch();
    }
}
PHP);

        $this->writeTempFile('app/Http/Controllers/LeafController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Http\Services\{OtherService, OuterLeafService};

class LeafController
{
    public function __construct(
        private readonly OuterLeafService $outerLeafService,
    ) {}

    public function compactView()
    {
        $leaf = $this->loadLeaf();
        return Inertia::render('LeafCompact', compact('leaf'));
    }

    public function serviceArrayView()
    {
        $payload = $this->outerLeafService->getPayload();
        return Inertia::render('LeafPayload', $payload);
    }

    public function apiEndpoint()
    {
        return response()->json($this->outerLeafService->getApiLeaf());
    }

    private function loadLeaf()
    {
        return $this->outerLeafService->getApiLeaf();
    }
}
PHP);

        $allowedTypes = <<<'TSX'
import type { LeafData, LeafApiResponseData } from '@/generated/generated.ts';

interface LeafCompactProps {
    leaf: LeafData;
    onSave: () => void;
    coords: [number, number];
    items: (LeafData | OtherData)[];
    mode: 'edit' | 'view' | null;
}

export default function LeafCompact(props: any) {
    const { data } = useSWR<LeafApiResponseData>(LeafController.apiEndpoint().url);
    return <div />;
}
TSX;
        $this->writeTempFile('resources/js/pages/LeafCompact.tsx', $allowedTypes);
        $this->writeTempFile('resources/js/pages/LeafPayload.tsx', <<<'TSX'
import type { LeafData } from '@/generated/generated.ts';

type LeafPayloadProps = {
    leaf: LeafData;
};

export default function LeafPayload({ leaf }: LeafPayloadProps) {
    return <div />;
}
TSX);

        $this->artisan('find:dto', ['--view' => true])
            ->expectsOutputToContain('OK')
            ->assertExitCode(1);
    }
}
