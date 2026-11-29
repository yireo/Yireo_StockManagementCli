import {test, defineStockTests} from '@yireo-stockmanagementcli/stock-management-cli';

/**
 * Runs inventory:product:update and checks its result on the product page of the Hyva theme
 *
 * See stock-management-cli-test.spec.ts for Luma
 */
test.describe('Stock management CLI (Hyva)', function () {
    defineStockTests('hyva');
});
