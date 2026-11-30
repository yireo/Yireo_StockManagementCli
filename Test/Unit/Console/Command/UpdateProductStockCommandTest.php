<?php
declare(strict_types=1);

namespace Yireo\StockManagementCli\Test\Unit\Console\Command;

use Exception;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DataObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yireo\StockManagementCli\Console\Command\UpdateProductStockCommand;
use Yireo\StockManagementCli\Stock\LegacyStockUpdater;
use Yireo\StockManagementCli\Stock\MsiStockUpdater;
use Yireo\StockManagementCli\Util\OutputSanitizer;

class UpdateProductStockCommandTest extends TestCase
{
    private CollectionFactory&MockObject $collectionFactory;
    private LegacyStockUpdater&MockObject $legacyStockUpdater;
    private MsiStockUpdater&MockObject $msiStockUpdater;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $filters = [];

    protected function setUp(): void
    {
        $this->collectionFactory = $this->createMock(CollectionFactory::class);
        $this->legacyStockUpdater = $this->createMock(LegacyStockUpdater::class);
        $this->msiStockUpdater = $this->createMock(MsiStockUpdater::class);
        $this->msiStockUpdater->method('isAllowedForProductType')->willReturnCallback(
            fn (string $typeId): bool => $typeId === 'simple'
        );
    }

    public function testLoadsAllProductsInPages(): void
    {
        $firstPage = array_map(fn (int $id) => $this->product($id, 'sku-' . $id), range(1, 500));
        $secondPage = array_map(fn (int $id) => $this->product($id, 'sku-' . $id), range(501, 503));
        $this->withPages($firstPage, $secondPage);
        $this->legacyStockUpdater->expects($this->exactly(503))->method('update')->willReturn(true);

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--all' => true, '--force' => true, '--qty' => '1']));
        self::assertCount(2, $this->filters);
        self::assertSame(['gt' => 0], $this->filters[0]['entity_id']);
        self::assertSame(['gt' => 500], $this->filters[1]['entity_id']);
        self::assertArrayNotHasKey('sku', $this->filters[0]);
    }

    public function testFiltersOnGivenSkus(): void
    {
        $this->withPages([$this->product(1, 'a'), $this->product(2, 'b')]);
        $this->legacyStockUpdater->method('update')->willReturn(true);

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['sku' => 'a,b,a', '--qty' => '1']));
        self::assertSame(['in' => ['a', 'b']], $this->filters[0]['sku']);
    }

    public function testSkipsProductWithoutStockItemAndContinues(): void
    {
        $this->withPages([$this->product(1, 'a'), $this->product(2, 'b')]);
        $this->legacyStockUpdater->method('update')->willReturnMap([
            ['a', 1.0, null, false],
            ['b', 1.0, null, true],
        ]);

        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['sku' => 'a,b', '--qty' => '1']));
        self::assertStringContainsString('Skipping a (Name a): no stock item found', $tester->getDisplay());
        self::assertStringContainsString('Updated stock of b (Name b)', $tester->getDisplay());
    }

    public function testReportsSanitizedExceptionAndContinues(): void
    {
        $this->withPages([$this->product(1, 'a'), $this->product(2, 'b')]);
        $this->legacyStockUpdater->method('update')->willReturnCallback(
            function (string $sku): bool {
                if ($sku === 'a') {
                    throw new Exception("<info>Broken</info>\e[31m");
                }

                return true;
            }
        );

        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['sku' => 'a,b', '--qty' => '1']));
        self::assertStringContainsString('Failed to update stock of a (Name a): <info>Broken</info>[31m', $tester->getDisplay());
        self::assertStringNotContainsString("\e", $tester->getDisplay());
        self::assertStringContainsString('Updated stock of b (Name b)', $tester->getDisplay());
    }

    public function testSendsQtyToMsiAndManageStockToLegacyStock(): void
    {
        $this->withPages([$this->product(1, 'a')]);
        $this->msiStockUpdater->method('isAvailable')->willReturn(true);
        $this->msiStockUpdater->expects($this->once())->method('assertSourceExists')->with('default');
        $this->msiStockUpdater->expects($this->once())->method('updateQty')->with('a', 'default', 4.0);
        $this->legacyStockUpdater->expects($this->once())->method('update')->with('a', null, false)->willReturn(true);

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['sku' => 'a', '--qty' => '4', '--manage_stock' => '0']));
    }

    public function testDoesNotTouchLegacyStockForQtyOnlyWithMsi(): void
    {
        $this->withPages([$this->product(1, 'a')]);
        $this->msiStockUpdater->method('isAvailable')->willReturn(true);
        $this->msiStockUpdater->expects($this->once())->method('updateQty')->with('a', 'warehouse', 2.0);
        $this->legacyStockUpdater->expects($this->never())->method('update');

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['sku' => 'a', '--qty' => '2', '--source' => ' warehouse ']));
    }

    public function testSkipsMsiQtyForProductTypesWithoutSourceItems(): void
    {
        $this->withPages([$this->product(1, 'a'), $this->product(2, 'g', 'grouped')]);
        $this->msiStockUpdater->method('isAvailable')->willReturn(true);
        $this->msiStockUpdater->expects($this->once())->method('updateQty')->with('a', 'default', 2.0);
        $this->legacyStockUpdater->expects($this->never())->method('update');

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['sku' => 'a,g', '--qty' => '2']));
        self::assertStringContainsString('Skipping qty of g (Name g): product type has no source items', $tester->getDisplay());
        self::assertStringNotContainsString('Updated stock of g', $tester->getDisplay());
    }

    public function testStillUpdatesManageStockOfProductTypesWithoutSourceItems(): void
    {
        $this->withPages([$this->product(2, 'g', 'grouped')]);
        $this->msiStockUpdater->method('isAvailable')->willReturn(true);
        $this->msiStockUpdater->expects($this->never())->method('updateQty');
        $this->legacyStockUpdater->expects($this->once())->method('update')->with('g', null, true)->willReturn(true);

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['sku' => 'g', '--qty' => '2', '--manage_stock' => '1']));
        self::assertStringContainsString('Updated stock of g (Name g)', $tester->getDisplay());
    }

    public function testRejectsSourceWithoutMsi(): void
    {
        $this->msiStockUpdater->method('isAvailable')->willReturn(false);
        $this->collectionFactory->expects($this->never())->method('create');

        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['sku' => 'a', '--qty' => '1', '--source' => 'default']));
        self::assertStringContainsString('requires MSI', $tester->getDisplay());
    }

    public function testRejectsSourceWithoutQty(): void
    {
        $this->msiStockUpdater->method('isAvailable')->willReturn(true);
        $this->collectionFactory->expects($this->never())->method('create');

        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['sku' => 'a', '--manage_stock' => '1', '--source' => 'default']));
        self::assertStringContainsString('--source can only be used together with --qty', $tester->getDisplay());
    }

    public function testMatchesSkusCaseInsensitively(): void
    {
        $this->withPages([$this->product(1, 'École')]);
        $this->legacyStockUpdater->method('update')->willReturn(true);

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['sku' => 'école', '--qty' => '1']));
        self::assertStringNotContainsString('SKU not found', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new UpdateProductStockCommand(
            $this->collectionFactory,
            $this->legacyStockUpdater,
            $this->msiStockUpdater,
            new OutputSanitizer()
        ));
    }

    /**
     * @param DataObject[] ...$pages
     */
    private function withPages(array ...$pages): void
    {
        $collections = [];
        foreach ($pages as $page) {
            $collections[] = $this->collection($page);
        }

        $this->collectionFactory->method('create')->willReturnOnConsecutiveCalls(...$collections);
    }

    /**
     * @param DataObject[] $products
     */
    private function collection(array $products): Collection
    {
        $index = count($this->filters);
        $this->filters[$index] = [];

        $collection = $this->createMock(Collection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getItems')->willReturn($products);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, array $condition) use ($collection, $index): Collection {
                $this->filters[$index][$field] = $condition;

                return $collection;
            }
        );

        return $collection;
    }

    private function product(int $id, string $sku, string $typeId = 'simple'): DataObject
    {
        return new DataObject(['id' => $id, 'sku' => $sku, 'name' => 'Name ' . $sku, 'type_id' => $typeId]);
    }
}
