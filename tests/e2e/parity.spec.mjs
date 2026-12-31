import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { catalog, linkIssues } from '../../scripts/parity/model.mjs';
import { interactive } from '../../scripts/parity/report.mjs';

const features = catalog(readFileSync(new URL('../../FEATURES.md', import.meta.url), 'utf8'));
const dashboard = interactive({
    repo: 'https://github.com/example/plugin', date: 'test', version: '1', wordpress: '7.2',
    rows: linkIssues(features, [], new Map()),
});

test('#699 browse native page layouts and inspect the core controls offline', async ({ page }) => {
    await page.setContent(dashboard);
    await page.getByRole('button', { name: /Nice to have - Already in WordPress core/ }).click();
    await expect(page.locator('#result')).toHaveText('1–7 of 23 features');
    await page.getByLabel('Feature area').selectOption({ label: 'Document layout and reuse' });
    await expect(page.locator('#result')).toHaveText('1–7 of 13 features');
    await page.getByRole('button', { name: /^135 .*core Yes/ }).click();
    await expect(page.locator('#feature-135')).toContainText('Content block');
    await page.getByRole('button', { name: 'Next' }).click();
    await expect(page.locator('#result')).toHaveText('8–13 of 13 features');
});

test('#699 filter remaining work by partial or missing support and switch lists', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.setContent(dashboard);
    await expect(page.getByRole('button', { name: /Already in WordPress core/ }).locator('small')).toHaveText('23');
    await expect(page.getByRole('button', { name: /Needs to be built/ }).locator('small')).toBeVisible();
    await page.getByRole('button', { name: /Nice to have - Needs to be built/ }).click();
    await expect(page.locator('#result')).toHaveText('1–7 of 162 features');
    await page.getByRole('button', { name: /^Partial/ }).click();
    await expect(page.locator('#result')).toHaveText('1–7 of 32 features');
    await page.getByRole('button', { name: /^No\s*130/ }).click();
    await expect(page.locator('#result')).toHaveText('1–7 of 130 features');
    await page.getByLabel('Search features or issues').fill('Mermaid');
    await expect(page.locator('.record')).toHaveCount(1);
    await page.getByRole('button', { name: /Nice to have - Already in WordPress core/ }).click();
    await expect(page.locator('#result')).toHaveText('1–7 of 23 features');
    await expect(page.getByLabel('Search features or issues')).toHaveValue('');
});
