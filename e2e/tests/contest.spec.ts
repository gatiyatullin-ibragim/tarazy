import { type Browser, expect, type Page, test } from '@playwright/test';
import { noAxeViolations, screen } from './helpers';

/*
 * Phase 6 acceptance: «E2E контеста». A whole contest from creation to results, in a real browser, on the real
 * judges: a teacher makes a group and an ICPC contest, three students take part, the scoreboard freezes and hides
 * a late solve from the others, the jury rejudges with a preview, ends the contest, unfreezes and exports CSV.
 * Each account signs in once (logins are throttled at 5/min per account).
 */
const password = process.env.DEMO_PASSWORD ?? '';
const TEACHER = 'demo-teacher@example.test';
const S1 = 'demo-student@example.test';
const S2 = 'demo-student02@example.test';
const S3 = 'demo-student03@example.test';
const tag = Date.now().toString(36);
const title = `Контест e2e ${tag}`;
const groupName = `Группа e2e ${tag}`;

const ACCEPTED = `a, b = map(int, input().split())
print(a + b)
`;
const WRONG = `a, b = map(int, input().split())
print(a - b)
`;

test.describe.configure({ mode: 'serial' });

let teacher: Page;
let s1: Page;
let s2: Page;
let s3: Page;
let contestId = '';

async function signIn(browser: Browser, email: string): Promise<Page> {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/login');
    await page.locator('input[name=email]').fill(email);
    await page.locator('input[name=password]').fill(password);
    await page.getByRole('button', { name: 'Войти' }).click();
    await page.waitForURL((u) => !u.pathname.startsWith('/login'));
    // Confirmations (freeze, end, unfreeze) are window.confirm dialogs.
    page.on('dialog', (d) => { void d.accept(); });
    return page;
}

/** Wall-clock "YYYY-MM-DDTHH:MM" of `at` in `zone`, as <input type="datetime-local"> takes it. */
function wall(at: Date, zone: string): string {
    const p = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
            .formatToParts(at)
            .map((x) => [x.type, x.value]),
    );
    return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

async function submit(page: Page, source: string, verdict: string) {
    await page.goto(`/contests/${contestId}/problems/A`);
    await page.getByLabel('Язык программирования').selectOption('python3');
    await page.getByLabel('Код решения').fill(source);
    await page.getByRole('button', { name: 'Отправить' }).click();
    await page.waitForURL(/\/submissions\/[0-9A-Z]{26}$/);
    await expect(page.locator('[aria-live=polite]').getByText(verdict)).toBeVisible({ timeout: 60_000 });
}

function row(page: Page, name: string) {
    return page.locator('table').last().locator('tbody tr', { hasText: name });
}

test.beforeAll(async ({ browser }) => {
    expect(password, 'DEMO_PASSWORD must be set').not.toBe('');
    teacher = await signIn(browser, TEACHER);
    s1 = await signIn(browser, S1);
    s2 = await signIn(browser, S2);
    s3 = await signIn(browser, S3);
});

test.afterAll(async () => {
    for (const p of [teacher, s1, s2, s3]) {
        await p.context().close();
    }
});

test('the teacher makes a group of three students', async () => {
    await teacher.goto('/teach/groups');
    await teacher.getByLabel('Название новой группы').fill(groupName);
    await teacher.getByRole('button', { name: 'Создать группу' }).click();
    await expect(teacher.getByRole('heading', { name: groupName, level: 1 })).toBeVisible();
    await teacher.getByLabel('Адреса почты (через запятую или с новой строки)').fill(`${S1}\n${S2}, ${S3}`);
    await teacher.getByRole('button', { name: 'Добавить', exact: true }).click();
    await expect(teacher.getByRole('heading', { name: 'Состав (3)' })).toBeVisible();
    await noAxeViolations(teacher);
});

test('the teacher creates an ICPC contest that starts in about a minute, adds problems and the group', async () => {
    test.setTimeout(120_000);
    await teacher.goto('/teach/contests');
    const zone = (await teacher.getByText(/Время указано в часовом поясе/).first().textContent())?.match(/поясе (\S+) \(/)?.[1] ?? 'Asia/Almaty';
    // The next whole minute at least 20 s away: the server refuses a start in the past.
    let start = Math.ceil(Date.now() / 60_000) * 60_000;
    if (start - Date.now() < 20_000) start += 60_000;
    await teacher.getByLabel('Название').first().fill(title);
    await teacher.getByLabel('Начало').fill(wall(new Date(start), zone));
    await teacher.getByLabel('Конец').fill(wall(new Date(start + 60 * 60_000), zone));
    await teacher.getByLabel('Заморозка').fill('');
    await teacher.getByRole('button', { name: 'Создать контест' }).click();
    await teacher.waitForURL(/\/teach\/contests\/[0-9A-Z]{26}$/);
    contestId = teacher.url().split('/').pop() ?? '';

    for (const slug of ['two-weights', 'heaviest-box']) {
        await teacher.getByLabel('Задача (slug)').fill(slug);
        await teacher.getByRole('button', { name: 'Добавить задачу' }).click();
        await expect(teacher.getByText(new RegExp(`${slug} · v\\d+`))).toBeVisible();
    }
    await teacher.getByLabel('Из группы').selectOption({ label: `${groupName} (3)` });
    await teacher.getByRole('button', { name: 'Добавить группу' }).click();
    await expect(teacher.getByRole('heading', { name: 'Участники (3)' })).toBeVisible();
    await screen(teacher, 'contest-jury');
    await noAxeViolations(teacher);

    // Before the start a participant sees the contest and the timer, not the problems.
    await s1.goto('/contests');
    await s1.getByRole('link', { name: title }).click();
    await expect(s1.getByText('До начала')).toBeVisible();
    await expect(s1.getByText('Задачи появятся в момент начала.')).toBeVisible();
    await noAxeViolations(s1);
});

test('at the start the problems open and the timer counts to the end', async () => {
    test.setTimeout(150_000);
    await expect(async () => {
        await s1.goto(`/contests/${contestId}`);
        await expect(s1.getByRole('link', { name: 'Две гири' })).toBeVisible({ timeout: 1_000 });
    }).toPass({ timeout: 120_000, intervals: [3_000] });
    await expect(s1.getByText('До конца')).toBeVisible();
    await screen(s1, 'contest-participant');
    await noAxeViolations(s1);
});

test('submissions are judged and appear on the scoreboard', async () => {
    test.setTimeout(150_000);
    await submit(s1, ACCEPTED, 'Принято');
    await submit(s2, WRONG, 'Неправильный ответ');
    await s3.goto(`/contests/${contestId}/scoreboard`);
    await expect(row(s3, 'Демо-студент 01').locator('td').nth(1)).toHaveText('1');
    await expect(row(s3, 'Демо-студент 02')).toContainText('−1');
    await screen(s3, 'contest-scoreboard');
    await noAxeViolations(s3);
});

test('a question to the jury gets a public answer', async () => {
    await s1.goto(`/contests/${contestId}`);
    await s1.getByLabel('Вопрос о').selectOption('A');
    await s1.getByLabel('Вопрос', { exact: true }).fill('Могут ли гири весить 0?');
    await s1.getByRole('button', { name: 'Отправить вопрос' }).click();
    await expect(s1.getByText('Вопрос отправлен жюри.')).toBeVisible();

    await teacher.goto(`/teach/contests/${contestId}`);
    await teacher.getByPlaceholder('Ответ').fill('Да, 0 допустим.');
    await teacher.getByLabel('Показать ответ всем участникам').check();
    await teacher.getByRole('button', { name: 'Ответить' }).click();
    await expect(teacher.getByText('Ответ отправлен.')).toBeVisible();

    await s3.goto(`/contests/${contestId}`);
    await expect(s3.getByText('Да, 0 допустим.')).toBeVisible();
});

test('after the freeze a late solve is hidden from the others but not from its author or the jury', async () => {
    test.setTimeout(120_000);
    await teacher.goto(`/teach/contests/${contestId}`);
    await teacher.getByRole('button', { name: 'Заморозить сейчас' }).click();
    await expect(teacher.getByText('заморожен', { exact: true })).toBeVisible();

    await submit(s2, ACCEPTED, 'Принято');

    // Another participant: the cell shows a pending "?" and the API carries no result for it.
    await s3.goto(`/contests/${contestId}/scoreboard`);
    await expect(s3.getByText(/Таблица заморожена/).first()).toBeVisible();
    await expect(row(s3, 'Демо-студент 02')).toContainText('?1');
    await expect(row(s3, 'Демо-студент 02').locator('td').nth(1)).toHaveText('0');
    const api = await s3.request.get(`/api/v1/contests/${contestId}/scoreboard`);
    const board = (await api.json()) as { rows: { name: string; solved: number }[] };
    expect(board.rows.find((r) => r.name === 'Демо-студент 02')?.solved).toBe(0);
    await screen(s3, 'contest-scoreboard-frozen');
    await noAxeViolations(s3);

    // The author sees their own live result.
    await s2.goto(`/contests/${contestId}/scoreboard`);
    await expect(s2.getByRole('heading', { name: 'Ваши результаты сейчас' })).toBeVisible();
    await expect(s2.locator('table').first().locator('tbody tr').first().locator('td').nth(1)).toHaveText('1');

    // The jury sees everything.
    await teacher.goto(`/contests/${contestId}/scoreboard`);
    await expect(teacher.getByText('Вы видите таблицу жюри: без заморозки.')).toBeVisible();
    await expect(row(teacher, 'Демо-студент 02').locator('td').nth(1)).toHaveText('1');
});

test('a rejudge runs in the background, shows its preview and applies only after confirmation', async () => {
    test.setTimeout(150_000);
    await teacher.goto(`/teach/contests/${contestId}/rejudge`);
    await teacher.getByRole('button', { name: 'Начать пересуживание' }).click();
    await expect(teacher.getByText('Пересуживание началось.')).toBeVisible();
    await expect(teacher.getByText('Проверено 3 из 3')).toBeVisible({ timeout: 120_000 });
    // The same tests and the same solutions: nothing changes, and the preview says so.
    await expect(teacher.getByText('Ни один вердикт не меняется.')).toBeVisible();
    await expect(teacher.getByText('Места не меняются.')).toBeVisible();
    await screen(teacher, 'contest-rejudge');
    await noAxeViolations(teacher);
    const apply = teacher.getByRole('button', { name: 'Применить' });
    await expect(apply).toBeDisabled();
    await teacher.getByLabel('Я проверил изменения и хочу их применить').check();
    await apply.click();
    await expect(teacher.getByText('Результаты пересуживания применены.')).toBeVisible();
    await expect(teacher.getByRole('heading', { name: 'Последнее пересуживание применено' })).toBeVisible();
});

test('the jury ends the contest, unfreezes, and the results are open and exported', async () => {
    await teacher.goto(`/teach/contests/${contestId}`);
    await teacher.getByRole('button', { name: 'Завершить сейчас' }).click();
    await expect(teacher.getByText('Контест завершён.')).toBeVisible();
    await teacher.getByRole('button', { name: 'Разморозить таблицу' }).click();
    await expect(teacher.getByText('Таблица разморожена.')).toBeVisible();

    await s3.goto(`/contests/${contestId}/scoreboard`);
    await expect(s3.getByText('Контест завершён')).toBeVisible();
    await expect(row(s3, 'Демо-студент 02').locator('td').nth(1)).toHaveText('1');
    await expect(row(s3, 'Демо-студент 03').locator('td').nth(1)).toHaveText('0');
    await screen(s3, 'contest-final');
    await noAxeViolations(s3);

    const csv = await teacher.request.get(`/teach/contests/${contestId}/results.csv`);
    expect(csv.status()).toBe(200);
    const text = await csv.text();
    expect(text).toContain('"rank","name","email","solved","penalty","A tries","A minute"');
    expect(text).toContain(`"${S2}"`);
    // Participants cannot export.
    expect((await s3.request.get(`/teach/contests/${contestId}/results.csv`)).status()).toBe(403);
});
