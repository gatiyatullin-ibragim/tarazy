import { expect, type Locator, type Page, test } from '@playwright/test';
import { noAxeViolations, screen } from './helpers';

/*
 * Phase 5 acceptance: «Задача создаётся и публикуется без консоли». A teacher creates a problem in the browser,
 * writes the statement with a formula, adds a validator, tests and author solutions, runs the package check on
 * the real judges, publishes, and the problem appears in the catalogue with its formula rendered as MathML.
 */
const password = process.env.DEMO_PASSWORD ?? '';
const email = process.env.E2E_TEACHER ?? 'demo-teacher@example.test';
const slug = `e2e-${Date.now().toString(36)}`;
const title = `Сумма масс (e2e ${slug.slice(4)})`;

const VALIDATOR = `import re, sys
data = sys.stdin.read()
assert re.fullmatch(r"(0|[1-9][0-9]{0,8}) (0|[1-9][0-9]{0,8})\\n", data)
`;
const SOLUTION = `a, b = map(int, input().split())
print(a + b)
`;
const WRONG = `a, b = map(int, input().split())
print(a * b)
`;

test.describe.configure({ mode: 'serial' });

let page: Page;

test.beforeAll(async ({ browser }) => {
    expect(password, 'DEMO_PASSWORD must be set').not.toBe('');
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

const section = (name: string): Locator => page.locator('section', { has: page.getByRole('heading', { name, exact: true }) });

test('a teacher creates a problem from the list of their problems', async () => {
    await page.getByRole('link', { name: 'Мои задачи' }).click();
    await expect(page.getByRole('heading', { name: 'Мои задачи', level: 1 })).toBeVisible();
    await noAxeViolations(page);
    const create = section('Новая задача');
    await create.getByLabel('Название').fill(title);
    await create.getByLabel('Идентификатор').fill(slug);
    await create.getByRole('button', { name: 'Создать' }).click();
    await page.waitForURL(`/teach/problems/${slug}`);
    await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
});

test('writes the statement with a live preview of the formula, the validator, and saves', async () => {
    await page.getByLabel('Текст в Markdown').fill('Найдите массу двух гирь вместе: $a + b$, где $0 \\le a, b < 10^9$.\n\n## Входные данные\n\nЧисла $a$ и $b$.\n');
    const preview = section('Условие').locator('.statement');
    await expect(preview.locator('math').first()).toBeVisible();
    const validator = section('Валидатор');
    await validator.getByLabel('Язык программирования').selectOption('python3');
    await validator.getByLabel('Код валидатора').fill(VALIDATOR);
    await page.getByRole('button', { name: 'Сохранить', exact: true }).first().click();
    await expect(page.getByText('Сохранено.')).toBeVisible();
    await noAxeViolations(page);
});

test('adds tests and author solutions', async () => {
    for (const [input, answer, sample] of [['2 3', '5', true], ['0 0', '0', false], ['999999999 999999999', '1999999998', false]] as const) {
        const form = page.locator('section', { has: page.getByRole('heading', { name: /^Тесты \(\d+\)$/ }) });
        await form.getByLabel('Ввод', { exact: true }).fill(input);
        await form.getByLabel('Ответ', { exact: true }).fill(answer);
        await form.getByLabel('Показывать в условии как пример').setChecked(sample);
        await form.getByRole('button', { name: 'Добавить тест' }).click();
        await expect(page.getByText('Тесты сохранены.')).toBeVisible();
    }
    await expect(page.getByRole('heading', { name: 'Тесты (3)' })).toBeVisible();
    // The editor shows the saved sample flags (regression: local state used to keep the first render).
    await expect(page.getByLabel('Тест 1 — пример в условии')).toBeChecked();
    await expect(page.getByLabel('Тест 2 — пример в условии')).not.toBeChecked();

    const solutions = section('Авторские решения');
    for (const [name, source, expected] of [['main.py', SOLUTION, 'OK'], ['product.py', WRONG, 'WA']] as const) {
        await solutions.getByLabel('Имя файла').fill(name);
        await solutions.getByLabel('Язык программирования').selectOption('python3');
        await solutions.getByLabel('Ожидаемый вердикт').selectOption(expected);
        await solutions.getByLabel('Код решения').fill(source);
        await solutions.getByRole('button', { name: 'Сохранить решение' }).click();
        await expect(solutions.getByText(name, { exact: true })).toBeVisible();
    }
});

test('runs the package check on the judges and publishes', async () => {
    const panel = section('Проверка пакета и публикация');
    await panel.getByRole('button', { name: 'Запустить проверку' }).click();
    await expect(panel.getByText('Проверка пройдена.')).toBeVisible({ timeout: 90_000 });
    await expect(panel.getByText('main.py')).toBeVisible();
    await noAxeViolations(page);
    await screen(page, 'package-check-passed');
    await panel.getByRole('button', { name: 'Опубликовать' }).click();
    await expect(page.getByText('Версия опубликована.')).toBeVisible();
    await expect(page.getByText('опубликована версия 1')).toBeVisible();
});

test('the problem is in the catalogue with its formula rendered', async () => {
    await page.goto(`/problems?q=${encodeURIComponent(slug)}`);
    await page.getByRole('link', { name: title }).click();
    await page.waitForURL(`/problems/${slug}`);
    await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
    await expect(page.locator('.statement math').first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Примеры' })).toBeVisible();
    await noAxeViolations(page);
    await screen(page, 'published-statement');
});
