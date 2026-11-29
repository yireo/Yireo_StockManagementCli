import {test, defineStockTests} from '@yireo-stockmanagementcli/stock-management-cli';

/**
 * Runs inventory:product:update and checks its result on the product page of the Luma theme
 *
 * See stock-management-cli-hyva-test.spec.ts for Hyva
 */
test.describe('Stock management CLI (Luma)', function () {
    defineStockTests('luma');
});
