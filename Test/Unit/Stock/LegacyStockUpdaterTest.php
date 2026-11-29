<?php
declare(strict_types=1);

namespace Yireo\StockManagementCli\Test\Unit\Stock;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yireo\StockManagementCli\Stock\LegacyStockUpdater;

class LegacyStockUpdaterTest extends TestCase
{
    private const SKU = 'stock-cli-unit';

    private StockRegistryInterface&MockObject $stockRegistry;
    private StockItemInterface&MockObject $stockItem;

    protected function setUp(): void
    {
        $this->stockItem = $this->createMock(StockItemInterface::class);
        $this->stockRegistry = $this->createMock(StockRegistryInterface::class);
        $this->stockRegistry->method('getStockItemBySku')->with(self::SKU)->willReturn($this->stockItem);
    }

    public function testReturnsFalseWithoutSavingWhenNoStockItemExists(): void
    {
        $this->stockItem->method('getItemId')->willReturn(null);
        $this->stockRegistry->expects($this->never())->method('updateStockItemBySku');

        self::assertFalse((new LegacyStockUpdater($this->stockRegistry))->update(self::SKU, 5.0, true));
    }

    /**
     * @dataProvider stockStatuses
     */
    #[DataProvider('stockStatuses')]
    public function testStockStatusFollowsQtyAndBackorders(float $qty, int $backorders, bool $isInStock): void
    {
        $this->stockItem->method('getItemId')->willReturn(1);
        $this->stockItem->method('getBackorders')->willReturn($backorders);
        $this->stockItem->expects($this->once())->method('setQty')->with($qty);
        $this->stockItem->expects($this->once())->method('setIsInStock')->with($isInStock);
        $this->stockItem->expects($this->never())->method('setManageStock');
        $this->stockItem->expects($this->never())->method('setUseConfigManageStock');
        $this->stockRegistry->expects($this->once())->method('updateStockItemBySku')->with(self::SKU, $this->stockItem);

        self::assertTrue((new LegacyStockUpdater($this->stockRegistry))->update(self::SKU, $qty, null));
    }

    /**
     * @return array<string, array{float, int, bool}>
     */
    public static function stockStatuses(): array
    {
        return [
            'positive qty' => [5.0, 0, true],
            'zero qty' => [0.0, 0, false],
            'zero qty with backorders' => [0.0, 1, true],
        ];
    }

    public function testManageStockDisablesConfigFallbackWithoutTouchingQty(): void
    {
        $this->stockItem->method('getItemId')->willReturn(1);
        $this->stockItem->expects($this->never())->method('setQty');
        $this->stockItem->expects($this->never())->method('setIsInStock');
        $this->stockItem->expects($this->once())->method('setUseConfigManageStock')->with(false);
        $this->stockItem->expects($this->once())->method('setManageStock')->with(false);
        $this->stockRegistry->expects($this->once())->method('updateStockItemBySku')->with(self::SKU, $this->stockItem);

        self::assertTrue((new LegacyStockUpdater($this->stockRegistry))->update(self::SKU, null, false));
    }
}
