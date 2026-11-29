<?php
declare(strict_types=1);

namespace Yireo\StockManagementCli\Test\Integration\Console\Command;

use Magento\Framework\Console\CommandListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Yireo\StockManagementCli\Console\Command\UpdateProductStockCommand;
use Yireo\StockManagementCli\Stock\LegacyStockUpdater;
use Yireo\StockManagementCli\Stock\MsiStockUpdater;

class CommandRegistrationTest extends TestCase
{
    public function testCommandIsRegistered(): void
    {
        $commands = Bootstrap::getObjectManager()->get(CommandListInterface::class)->getCommands();

        self::assertArrayHasKey('Yireo_StockManagementCli::updateProductStock', $commands);
        $command = $commands['Yireo_StockManagementCli::updateProductStock'];
        self::assertInstanceOf(UpdateProductStockCommand::class, $command);
        self::assertSame('inventory:product:update', $command->getName());
    }

    public function testStockUpdatersAreProxies(): void
    {
        $command = Bootstrap::getObjectManager()->create(UpdateProductStockCommand::class);

        self::assertInstanceOf(LegacyStockUpdater\Proxy::class, $this->property($command, 'legacyStockUpdater'));
        self::assertInstanceOf(MsiStockUpdater\Proxy::class, $this->property($command, 'msiStockUpdater'));
    }

    private function property(object $object, string $name): mixed
    {
        $property = new ReflectionProperty($object, $name);
        $property->setAccessible(true);

        return $property->getValue($object);
    }
}
