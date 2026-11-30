<?php
declare(strict_types=1);

namespace Yireo\StockManagementCli\Test\Unit\Stock;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yireo\StockManagementCli\Stock\MsiStockUpdater;

class MsiStockUpdaterTest extends TestCase
{
    private ObjectManagerInterface&MockObject $objectManager;
    private ModuleManager&MockObject $moduleManager;
    private StockRegistryInterface&MockObject $stockRegistry;
    private StockRegistryStorage&MockObject $stockRegistryStorage;

    protected function setUp(): void
    {
        if (!interface_exists(SourceItemsSaveInterface::class)) {
            self::markTestSkipped('MSI is not installed');
        }

        $this->objectManager = $this->createMock(ObjectManagerInterface::class);
        $this->moduleManager = $this->createMock(ModuleManager::class);
        $this->stockRegistry = $this->createMock(StockRegistryInterface::class);
        $this->stockRegistryStorage = $this->createMock(StockRegistryStorage::class);
    }

    public function testIsNotAvailableWhenInventoryModuleIsDisabled(): void
    {
        $this->moduleManager->method('isEnabled')->with('Magento_Inventory')->willReturn(false);

        self::assertFalse($this->updater()->isAvailable());
    }

    public function testIsAvailableWhenInventoryModuleIsEnabled(): void
    {
        $this->moduleManager->method('isEnabled')->with('Magento_Inventory')->willReturn(true);

        self::assertTrue($this->updater()->isAvailable());
    }

    public function testIsAllowedForProductTypeDelegatesToMsiConfiguration(): void
    {
        $isAllowed = $this->createMock(IsSourceItemManagementAllowedForProductTypeInterface::class);
        $isAllowed->method('execute')->willReturnMap([['simple', true], ['grouped', false]]);
        $this->objectManager->method('get')
            ->with(IsSourceItemManagementAllowedForProductTypeInterface::class)
            ->willReturn($isAllowed);

        self::assertTrue($this->updater()->isAllowedForProductType('simple'));
        self::assertFalse($this->updater()->isAllowedForProductType('grouped'));
    }

    public function testAssertSourceExistsPassesOnNoSuchEntityException(): void
    {
        $sourceRepository = $this->createMock(SourceRepositoryInterface::class);
        $sourceRepository->method('get')->with('unknown')->willThrowException(new NoSuchEntityException());
        $this->objectManager->method('get')->with(SourceRepositoryInterface::class)->willReturn($sourceRepository);

        $this->expectException(NoSuchEntityException::class);
        $this->updater()->assertSourceExists('unknown');
    }

    /**
     * @dataProvider quantities
     */
    #[DataProvider('quantities')]
    public function testUpdateQtySavesSourceItem(float $qty, int $backorders, int $status): void
    {
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getBackorders')->willReturn($backorders);
        $stockItem->method('getProductId')->willReturn(42);
        $this->stockRegistry->method('getStockItemBySku')->with('stock-cli-unit')->willReturn($stockItem);
        $this->stockRegistryStorage->expects($this->once())->method('removeStockItem')->with(42);

        $sourceItem = $this->createMock(SourceItemInterface::class);
        $sourceItem->expects($this->once())->method('setSku')->with('stock-cli-unit');
        $sourceItem->expects($this->once())->method('setSourceCode')->with('warehouse');
        $sourceItem->expects($this->once())->method('setQuantity')->with($qty);
        $sourceItem->expects($this->once())->method('setStatus')->with($status);

        $sourceItemsSave = $this->createMock(SourceItemsSaveInterface::class);
        $sourceItemsSave->expects($this->once())->method('execute')->with([$sourceItem]);

        $this->objectManager->method('get')->willReturnMap([
            ['Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory', $this->factory($sourceItem)],
            [SourceItemsSaveInterface::class, $sourceItemsSave],
        ]);

        $this->updater()->updateQty('stock-cli-unit', 'warehouse', $qty);
    }

    /**
     * @return array<string, array{float, int, int}>
     */
    public static function quantities(): array
    {
        return [
            'in stock' => [3.0, 0, SourceItemInterface::STATUS_IN_STOCK],
            'out of stock' => [0.0, 0, SourceItemInterface::STATUS_OUT_OF_STOCK],
            'out of stock with backorders' => [0.0, 1, SourceItemInterface::STATUS_IN_STOCK],
        ];
    }

    private function updater(): MsiStockUpdater
    {
        return new MsiStockUpdater(
            $this->objectManager,
            $this->moduleManager,
            $this->stockRegistry,
            $this->stockRegistryStorage
        );
    }

    private function factory(SourceItemInterface $sourceItem): object
    {
        return new class ($sourceItem) {
            public function __construct(private readonly SourceItemInterface $sourceItem)
            {
            }

            public function create(): SourceItemInterface
            {
                return $this->sourceItem;
            }
        };
    }
}
