import { expect, test } from '@playwright/test';

/*
 * v1.12 · 1. csomag — WORKSPACE-BEÁLLÍTÁSOK: a postai cím és az időzóna felületről.
 */
test('hibás cím elutasul, a valódi cím és a zóna elmentődik', async ({ page }) => {
    await page.goto('/settings/workspace');

    await page.getByTestId('workspace-address').fill('1 Example Street, 1000 Example City');
    await page.getByTestId('workspace-settings-save').click();
    await expect(page.getByTestId('workspace-settings-errors')).toBeVisible();

    await page.getByTestId('workspace-address').fill('Nádor utca 1.\n1051 Budapest');
    await page.getByTestId('workspace-timezone').selectOption('Europe/Budapest');
    await page.getByTestId('workspace-settings-save').click();
    await expect(page.getByTestId('workspace-settings-errors')).toHaveCount(0);

    await page.reload();
    await expect(page.getByTestId('workspace-address')).toHaveValue('Nádor utca 1.\n1051 Budapest');
    await expect(page.getByTestId('workspace-timezone')).toHaveValue('Europe/Budapest');
    await expect(page.getByTestId('workspace-address-missing')).toHaveCount(0);
});

test.afterAll(async ({ browser }) => {
    // A közös dev-tenant alaphelyzetbe: más spec a beállítatlan zónára és a helyőrző címre épít.
    const context = await browser.newContext({ storageState: 'e2e/.auth/state.json' });
    const page = await context.newPage();
    await page.goto('/settings/workspace');
    await page.getByTestId('workspace-address').fill('');
    await page.getByTestId('workspace-timezone').selectOption('');
    await page.getByTestId('workspace-settings-save').click();
    await expect(page.getByTestId('workspace-address-missing')).toBeVisible();
    await context.close();
});
