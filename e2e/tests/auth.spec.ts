import { expect, type Page, test } from '@playwright/test';
import { mailTo, noAxeViolations, screen, totp } from './helpers';

/*
 * Identity in a real browser (issue #6): sign up, verify the address through the mail, enable TOTP two-factor
 * protection, sign out and sign in with a code. A fresh, clearly fictional account per run.
 */
const email = `e2e-${Date.now()}@example.test`;
const password = `E2e-${Math.random().toString(36).slice(2)}-pass`;

test.describe.configure({ mode: 'serial' });

let page: Page;
let secret = '';

test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext()).newPage();
});

test.afterAll(async () => {
    await page.context().close();
});

test('sign up and verify the e-mail address', async () => {
    await page.goto('/register');
    await noAxeViolations(page);
    await screen(page, 'register');
    await page.getByLabel('Имя и фамилия').fill('E2E Тестовый Пользователь');
    await page.getByLabel('Почта').fill(email);
    await page.getByLabel('Пароль', { exact: true }).fill(password);
    await page.getByLabel('Пароль ещё раз').fill(password);
    await page.getByRole('button', { name: 'Создать аккаунт' }).click();

    await expect(page.getByText('Подтвердите почту, чтобы отправлять решения.')).toBeVisible();
    await noAxeViolations(page);
    await screen(page, 'home-unverified');

    const link = (await mailTo(email)).match(/http:\/\/localhost:8080\/email\/verify\/\S+/)?.[0];
    expect(link, 'verification link in the mail').toBeTruthy();
    await page.goto(link as string);
    await page.goto('/');
    await expect(page.getByText('Подтвердите почту, чтобы отправлять решения.')).toHaveCount(0);
});

test('enable two-factor protection with an authenticator code', async () => {
    // Security settings sit behind a fresh password confirmation.
    await page.goto('/settings/security');
    await expect(page.getByRole('heading', { name: 'Подтвердите пароль' })).toBeVisible();
    await noAxeViolations(page);
    await page.getByLabel('Пароль').fill(password);
    await page.getByRole('button', { name: 'Подтвердить' }).click();
    await page.waitForURL(/\/settings\/security/);
    await page.getByRole('button', { name: 'Включить' }).click();
    const secretBox = page.locator('code');
    await expect(secretBox).toBeVisible();
    secret = (await secretBox.textContent()) ?? '';
    await noAxeViolations(page);
    await screen(page, 'two-factor-setup');

    await page.getByLabel('Код').fill(totp(secret));
    await page.getByRole('button', { name: 'Подтвердить' }).click();
    await expect(page.getByText('Включена. При входе потребуется код из приложения.')).toBeVisible();
});

test('sign out and sign in again with a TOTP code', async () => {
    await page.getByRole('button', { name: 'Выйти' }).click();
    await page.waitForURL((u) => u.pathname === '/');
    await page.goto('/login');
    await noAxeViolations(page);
    await screen(page, 'login');
    await page.getByLabel('Почта').fill(email);
    await page.getByLabel('Пароль').fill(password);
    await page.getByRole('button', { name: 'Войти' }).click();

    await page.waitForURL(/two-factor-challenge/);
    await noAxeViolations(page);
    // The setup code was used in this 30 s window; Fortify refuses a reused code, so wait for the next one.
    await page.waitForTimeout(30_000 - (Date.now() % 30_000) + 500);
    await page.getByLabel('Код').fill(totp(secret));
    await page.getByRole('button', { name: 'Подтвердить' }).click();
    await page.waitForURL((u) => u.pathname === '/');
    await expect(page.getByRole('heading', { name: 'Здравствуйте, E2E Тестовый Пользователь' })).toBeVisible();
    await screen(page, 'home-signed-in');
});
