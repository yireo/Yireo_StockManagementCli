import {test, expect, Page} from '@playwright/test';
import {spawnSync} from 'child_process';

export {test, expect};

export const HYVA_THEME = 'Hyva/default-csp';

export type Theme = 'luma' | 'hyva';

const token = () => process.env.TEST_TOKEN;

export const uniqueSku = (): string =>
    `stock-cli-${Date.now()}-${Math.floor(Math.random() * 10000)}`;

/**
 * Run bin/magento: Through `docker exec` when PHP lives in another container (PHP_CONTAINER, GitHub Actions),
 * otherwise directly (Hersir, where the Playwright container shares the Magento volume and has PHP)
 */
export function runMagento(args: string[]): { status: number, output: string } {
    const magentoRoot = process.env.MAGENTO_ROOT || '/tmp/magento';
    const phpContainer = (process.env.PHP_CONTAINER ?? '').trim();
    const magentoArgs = ['-d', 'memory_limit=-1', magentoRoot + '/bin/magento', ...args, '--no-ansi', '--no-interaction'];

    const result = phpContainer
        ? spawnSync('docker', ['exec', '-u', 'root', '-w', magentoRoot, phpContainer, 'php', ...magentoArgs], {encoding: 'utf8'})
        : spawnSync('php', magentoArgs, {encoding: 'utf8', cwd: magentoRoot});

    if (result.error) {
        throw result.error;
    }

    return {status: result.status ?? 1, output: (result.stdout ?? '') + (result.stderr ?? '')};
}

export function updateStock(skus: string[], options: Record<string, string>) {
    const result = runMagento([
        'inventory:product:update',
        skus.join(','),
        ...Object.entries(options).map(([name, value]) => `--${name}=${value}`),
    ]);

    expect(result.status, result.output).toBe(0);
    for (const sku of skus) {
        expect(result.output).toContain('Updated stock of ' + sku);
    }
}

/**
 * Configure the store via the Loki_FunctionalTests endpoint
 *
 * The endpoint falls back to Magento/luma whenever `theme` is missing, so a Hyva run must pass it every time
 */
export async function configureStore(page: Page, theme: Theme, payload: Record<string, any> = {}) {
    const requestData = theme === 'hyva' ? {...payload, theme: HYVA_THEME} : payload;
    const response = await page.request.post('/loki_functional_tests/index/configure?token=' + token(), {
        form: {config: JSON.stringify(requestData)},
    });

    const body = await response.text();
    let data: any;
    try {
        data = JSON.parse(body);
    } catch (error) {
        throw new Error(`Configure endpoint returned no JSON (status ${response.status()}): ${body.slice(0, 500)}`);
    }

    const errors: string[] = [
        ...(data.error ? [String(data.error)] : []),
        ...(data.result?.theme?.errors ?? []),
        ...(data.result?.product?.errors ?? []),
    ];
    if (theme === 'hyva') {
        test.skip(errors.some(error => error.includes(`Theme "${HYVA_THEME}" not found`)), `Hyvä theme "${HYVA_THEME}" is not installed`);
    }

    if (errors.length > 0) {
        throw new Error('Configure error: ' + errors.join(', '));
    }
}

/**
 * Create a new in-stock product, with backorders configured globally because the endpoint can not set them per product
 */
export async function createProduct(page: Page, theme: Theme, backorders = false): Promise<string> {
    const sku = uniqueSku();
    await configureStore(page, theme, {
        product: {sku, name: 'Stock CLI ' + sku, price: 10, qty: 100},
        config: {
            'cataloginventory/options/show_out_of_stock': 1,
            'cataloginventory/item_options/backorders': backorders ? 1 : 0,
        },
    });

    return sku;
}

/**
 * Open the product page, with a unique query string to bypass the full page cache
 */
export async function gotoProduct(page: Page, sku: string) {
    const response = await page.goto(`/${sku}.html?stock-cli=${Date.now()}`);
    expect(response?.status(), `Product page of ${sku}`).toBe(200);
}

export async function addToNewCart(page: Page, sku: string): Promise<boolean> {
    const cartResponse = await page.request.post('/rest/default/V1/guest-carts', {data: {}});
    expect(cartResponse.ok(), await cartResponse.text()).toBeTruthy();
    const cartId = await cartResponse.json();

    const response = await page.request.post(`/rest/default/V1/guest-carts/${cartId}/items`, {
        data: {cartItem: {sku, qty: 1, quote_id: cartId}},
    });

    return response.ok();
}

export async function expectInStock(page: Page, sku: string) {
    await gotoProduct(page, sku);
    await expect(page.getByText(/^\s*In stock\s*$/i).first()).toBeVisible();
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    expect(await addToNewCart(page, sku), `${sku} can not be added to the cart`).toBeTruthy();
}

export async function expectOutOfStock(page: Page, sku: string) {
    await gotoProduct(page, sku);
    await expect(page.getByText(/^\s*Out of stock\s*$/i).first()).toBeVisible();
    await expect(page.locator('#product-addtocart-button')).toHaveCount(0);
    expect(await addToNewCart(page, sku), `${sku} can still be added to the cart`).toBeFalsy();
}

/**
 * Scenarios shared by the Luma and Hyva spec files
 */
export function defineStockTests(theme: Theme) {
    test('shows a product as out of stock after setting its qty to 0', async function ({page}) {
        const sku = await createProduct(page, theme);
        await expectInStock(page, sku);

        updateStock([sku], {qty: '0'});

        await expectOutOfStock(page, sku);
    });

    test('shows a product as in stock again after raising its qty', async function ({page}) {
        const sku = await createProduct(page, theme);

        updateStock([sku], {qty: '0'});
        await expectOutOfStock(page, sku);

        updateStock([sku], {qty: '5'});
        await expectInStock(page, sku);
    });

    test('keeps a product salable without stock when manage stock is disabled', async function ({page}) {
        const sku = await createProduct(page, theme);

        updateStock([sku], {qty: '0', manage_stock: '0'});

        await gotoProduct(page, sku);
        await expect(page.locator('#product-addtocart-button')).toBeVisible();
        expect(await addToNewCart(page, sku), `${sku} can not be added to the cart`).toBeTruthy();
    });

    test('keeps a product in stock without qty when backorders are enabled', async function ({page}) {
        const sku = await createProduct(page, theme, true);

        updateStock([sku], {qty: '0'});

        await expectInStock(page, sku);
    });

    test('updates multiple products at once', async function ({page}) {
        const firstSku = await createProduct(page, theme);
        const secondSku = await createProduct(page, theme);

        updateStock([firstSku, secondSku], {qty: '0'});

        await expectOutOfStock(page, firstSku);
        await expectOutOfStock(page, secondSku);
    });
}
