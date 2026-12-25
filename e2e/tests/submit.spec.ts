import { expect, type Page, test } from '@playwright/test';
import { noAxeViolations, screen } from './helpers';

/*
 * Phase 4 end-to-end path in a real browser: sign in, open a problem, submit, watch the verdict arrive,
 * and check every page on the way with axe (WCAG 2.2 AA rules). One sign-in for the whole file: logins are
 * throttled at 5/min per account.
 */
const password = process.env.DEMO_PASSWORD ?? '';
const email = process.env.E2E_EMAIL ?? 'demo-student@example.test';

const ACCEPTED = `#include <cstdio>
int main() { long long a, b; if (scanf("%lld %lld", &a, &b) != 2) return 1; printf("%lld\\n", a + b); }
`;
const WRONG = `a, b = map(int, input().split())
print(a - b)
`;

test.describe.configure({ mode: 'serial' });

let page: Page;

test.beforeAll(async ({ browser }) => {
    expect(password, 'DEMO_PASSWORD must be set').not.toBe('');
    // axe needs a page that belongs to an explicit context.
    const context = await browser.newContext();
    page = await context.newPage();
    await page.goto('/login');
    await page.locator('input[name=email]').fill(email);
    await page.locator('input[name=password]').fill(password);
    await page.getByRole('button', { name: 'Войти' }).click();
    await page.waitForURL((u) => !u.pathname.startsWith('/login'));
});

test.afterAll(async () => {
    await page.context().close();
});

test('the catalogue lists the demo problems', async () => {
    await page.goto('/problems');
    await expect(page.getByRole('heading', { name: 'Задачи' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Две гири' })).toBeVisible();
    await noAxeViolations(page);
});

test('an accepted solution gets its verdict on the page without a reload', async () => {
    await page.goto('/problems/two-weights');
    await expect(page.getByRole('heading', { name: 'Примеры' })).toBeVisible();
    await noAxeViolations(page);

    // Record what Reverb pushes: the verdict must arrive over the WebSocket, not only by the fallback poll.
    const pushed: string[] = [];
    page.on('websocket', (ws) => ws.on('framereceived', (f) => pushed.push(String(f.payload))));

    await page.getByLabel('Язык программирования').selectOption('cpp20-gcc');
    await page.getByLabel('Код решения').fill(ACCEPTED);
    await page.getByRole('button', { name: 'Отправить' }).click();

    await page.waitForURL(/\/submissions\/[0-9A-Z]{26}$/);
    await expect(page.locator('[aria-live=polite]').getByText('Принято')).toBeVisible({ timeout: 60_000 });
    await expect(page.getByRole('heading', { name: 'Тесты' })).toBeVisible();
    expect(pushed.some((f) => f.includes('submission.updated'))).toBe(true);
    await noAxeViolations(page);
    await screen(page, 'submission-accepted');
});

test('a wrong answer names the failed test', async () => {
    await page.goto('/problems/two-weights');
    await page.getByLabel('Язык программирования').selectOption('python3');
    await page.getByLabel('Код решения').fill(WRONG);
    await page.getByRole('button', { name: 'Отправить' }).click();
    await page.waitForURL(/\/submissions\/[0-9A-Z]{26}$/);
    // Well under the 5 s fallback poll: the verdict comes by push (or by the reload after subscribing).
    await expect(page.locator('[aria-live=polite]').getByText('Неправильный ответ')).toBeVisible({ timeout: 4_000 });
    await expect(page.getByText(/Ошибка на тесте \d+/)).toBeVisible();
});

test('the list shows both submissions', async () => {
    await page.goto('/submissions');
    await expect(page.getByRole('table')).toBeVisible();
    await expect(page.getByText('Принято').first()).toBeVisible();
    await noAxeViolations(page);
});
