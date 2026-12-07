/**
 * Control panel tests in a real browser (headless Chrome over the DevTools protocol, dev/browser.mts): what a person
 * sees and does in the demo site (dev/demo.php) on Craft 6's control panel: the field's list, its type dropdown,
 * ticking rows and the replace wizard, replacing and undoing, "Replace everywhere…" on Craft's own index, the delete
 * dialog, and what an editor without the "in use" permission gets. Scenarios of the Craft 5 suite that are not here
 * yet wait in dev/port/ui.mts.
 *
 *   dev/dev.sh ui                       (started by dev/dev.sh ci as well)
 *   ONLY="wizard" dev/dev.sh ui         one scenario (a substring of its name)
 *
 * Env: CHROME (path to Chrome), CP_PASSWORD (the demo users' password, default: the dev password).
 */
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { evaluate, launchChrome, login, open, PAGE_HELPERS, resize } from './browser.mts';

const [projectDir, baseUrl = 'http://localhost:8080'] = process.argv.slice(2);
if (!projectDir) {
    console.error('Usage: node dev/ui.mts <craft-project-dir> [base-url]');
    process.exit(1);
}
const here = dirname(fileURLToPath(import.meta.url));
const password = process.env.CP_PASSWORD ?? 'password';
const only = process.env.ONLY ?? '';
/** An element of the demo site: its id and edit page. */
interface Page {
    id: number;
    path: string;
}

const demo: { siteId: number, skyline: Page, replacement: { id: number }, replaceIn: number[], guide: Page, portrait: { path: string } } = JSON.parse(execFileSync('php', [join(here, 'screenshots.php'), projectDir], { encoding: 'utf8' }));

let failures = 0;
let passed = 0;
function check(ok: boolean, what: string): void {
    console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${what}`);
    ok ? passed++ : failures++;
    if (!ok) {
        throw new Error('  ' + what); // the scenario stops here; its page is kept as a screenshot
    }
}

const browser = await launchChrome(9334);
await browser.send('Page.enable');
await resize(browser, { width: 1400, height: 1200 });
// what the page logs as an error, read by the first scenario
await browser.send('Page.addScriptToEvaluateOnNewDocument', { source: `window.__errors = []; window.addEventListener('error', (e) => __errors.push(String(e.message)));` });
let currentUser = '';
const as = async (username: string) => {
    if (currentUser !== username) {
        await login(browser, baseUrl, username, password);
        currentUser = username;
    }
};
const visit = async (path: string) => {
    await open(browser, baseUrl + path);
    await evaluate(browser, PAGE_HELPERS);
};
const run = (code: string) => evaluate(browser, code);
const failureDir = join(projectDir, 'storage', 'ui-failures');

async function scenario(name: string, body: () => Promise<void>): Promise<void> {
    if (only && !name.includes(only)) {
        return;
    }
    console.log(name);
    try {
        await body();
    } catch (error) {
        if (!(error instanceof Error) || !error.message.startsWith('  ')) {
            failures++;
            console.log(`  FAIL ${error instanceof Error ? error.message : String(error)}`);
        }
        try {
            mkdirSync(failureDir, { recursive: true });
            const file = join(failureDir, name.replace(/[^a-z0-9]+/gi, '-').toLowerCase() + '.png');
            const { data } = await browser.send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(file, Buffer.from(data, 'base64'));
            console.log(`       (page saved to ${file})`);
        } catch {
            // the page is gone (navigated or closed); nothing to save
        }
    }
}

/** Ticks the demo's usages in the field's list and opens the wizard from the list's Actions menu. */
const OPEN_WIZARD = `
    await listReady('the usage list');
    fieldRows().filter((row) => ${JSON.stringify(demo.replaceIn)}.includes(Number(row.dataset.indexId))).forEach(tick);
    await until(() => actionsMenu() && replaceAction(), 'the Actions menu with Replace…');
    replaceAction().click();
    await until(() => wizard(), 'the wizard');
    await sleep(500);
`;
/** Chooses the demo's replacement in Craft's element picker. */
const CHOOSE_REPLACEMENT = `
    byText('.element-relations-wizard craft-button', 'Choose')[0].click();
    const pickerRow = () => document.querySelector('.element-selector-modal-host [data-index-id="${demo.replacement.id}"]');
    await until(() => pickerRow(), 'the picker');
    await sleep(500);
    tick(pickerRow());
    await sleep(300);
    byText('craft-button, button', 'Select')[0].click();
    await until(() => document.querySelector('.element-relations-wizard [data-element-relations-to]'), 'the chosen replacement');
    await sleep(500);
`;
/** The elements the field's list shows, by its footer ("1 – 3 of 3 elements"). */
const LIST_TOTAL = `Number(/of (\\d+)/.exec(fieldList().querySelector('.element-index__footer')?.textContent ?? '')?.[1] ?? fieldRows().length)`;

try {
    await as('admin');

    await scenario('field list: Craft’s element index with the usages, no script errors', async () => {
        await visit(demo.skyline.path);
        const facts: { rows: number, total: number, columns: string[], siteMenu: boolean, script: boolean, errors: string[] } = await run(`
            await listReady('the usage list');
            return {
                rows: fieldRows().length,
                total: ${LIST_TOTAL},
                columns: $$('.element-relations th').map((th) => th.textContent.trim()).filter(Boolean),
                siteMenu: Boolean(fieldList().querySelector('.element-toolbar__status craft-select[data-site-menu], .site-menu')),
                script: typeof window.ElementRelations?.replace === 'function',
                errors: window.__errors,
            };
        `);
        check(facts.rows === 3 && facts.total === 3, `the skyline photo's list shows its 3 elements (${facts.rows} rows, “of ${facts.total}”)`);
        check(['Type', 'Where', 'Field'].every((label) => facts.columns.some((column) => column.startsWith(label))), `with the columns Type, Where and Field (${facts.columns.join(', ')})`);
        check(facts.script && facts.errors.length === 0, `the plugin's script is loaded, the page logs no error (${facts.errors.join(' | ')})`);
    });

    await scenario('type dropdown: a count per type, choosing one narrows the list', async () => {
        await visit(demo.portrait.path);
        const facts: { options: string[], inToolbar: boolean, all: number, users: number } = await run(`
            await listReady('the usage list');
            const select = () => document.querySelector('[data-element-relations-menu] select');
            const all = fieldRows().length;
            const options = [...select().options].map((option) => option.textContent.trim());
            const inToolbar = Boolean(select().closest('.element-toolbar__status'));
            select().value = [...select().options].find((option) => option.textContent.trim().startsWith('Users')).value;
            select().dispatchEvent(new Event('change', { bubbles: true }));
            await until(() => fieldRows().length < all, 'the narrowed list');
            await sleep(400);
            return { options, inToolbar, all, users: fieldRows().length };
        `);
        check(facts.options.join(' | ') === 'All types (2) | Entries (1) | Users (1)' && facts.inToolbar, `the portrait's list offers its types with their counts, next to the status menu (${facts.options.join(' | ')})`);
        check(facts.all === 2 && facts.users === 1, `“Users” narrows the ${facts.all} rows to ${facts.users}`);
    });

    await scenario('wizard: the ticked usages, the picker, the review', async () => {
        await visit(demo.skyline.path);
        const facts: { title: string, ticked: number, scopes: string[], total: number, before: string, review: string, submit: string, all: string } = await run(`
            ${OPEN_WIZARD}
            const text = () => document.querySelector('.element-relations-wizard').innerText.replace(/\\s+/g, ' ');
            const before = text();
            const out = {
                title: wizard().querySelector('h1, h2, [slot="title"], header')?.textContent.trim() ?? '',
                ticked: document.querySelectorAll('.element-relations-wizard [data-usage]:checked').length,
                scopes: [...document.querySelectorAll('.element-relations-wizard__scope label')].map((label) => label.textContent.trim()),
                total: ${LIST_TOTAL},
                before,
            };
            ${CHOOSE_REPLACEMENT}
            out.review = document.querySelector('.element-relations-wizard__review')?.parentElement.innerText.replace(/\\s+/g, ' ') ?? '';
            out.submit = wizardSubmit().textContent.trim();
            // "all in the list" counts what the list shows, ticked or not
            document.querySelector('.element-relations-wizard__scope input[value="list"]').click();
            await sleep(400);
            out.all = wizardSubmit().textContent.trim();
            byText('craft-button, button', 'Cancel').at(-1).click();
            await until(() => !wizard(), 'the wizard to close');
            return out;
        `);
        check(facts.ticked === demo.replaceIn.length && /not chosen yet/.test(facts.before), `the wizard lists the ${facts.ticked} ticked usages and has no replacement yet`);
        check(facts.scopes.length === 2 && facts.scopes[1]!.includes(String(facts.total)), `it offers the ticked ones or all ${facts.total} in the list (${facts.scopes.join(' / ')})`);
        check(/Waiting on the platform/.test(facts.review) && new RegExp(`in ${demo.replaceIn.length === 1 ? 'one element' : demo.replaceIn.length + ' elements'}`).test(facts.submit), `after picking, the review names the replacement and the button the count (“${facts.submit}”)`);
        check(facts.all.includes(String(facts.total)), `“all in the list” replaces in all ${facts.total} (“${facts.all}”)`);
    });

    await scenario('replace and undo: runs in the background, the list follows', async () => {
        await visit(demo.skyline.path);
        const facts: { before: number, running: boolean, done: string, after: number, undone: string, back: number } = await run(`
            ${OPEN_WIZARD}
            const before = fieldRows().length;
            ${CHOOSE_REPLACEMENT}
            wizardSubmit().click();
            await until(() => notices().some((n) => /background/.test(n)), 'the running notice');
            const running = !wizard();
            await until(() => deep('[data-element-relations-undo]').length, 'the result with Undo', 90000);
            await until(() => fieldRows().length === before - ${demo.replaceIn.length}, 'the refreshed list (without the replaced usages)');
            const done = notices().find((n) => /replaced by/.test(n)) ?? '';
            const after = fieldRows().length;
            deep('[data-element-relations-undo]')[0].click();
            await until(() => notices().some((n) => /Rolled back/.test(n)), 'the undo', 90000);
            await until(() => fieldRows().length === before, 'the list as it was');
            return { before, running, done, after, undone: notices().find((n) => /Rolled back/.test(n)) ?? '', back: fieldRows().length };
        `);
        check(facts.running && /replaced by Waiting on the platform/.test(facts.done), `the wizard closes, a notice follows the job to its result: “${facts.done}”`);
        check(facts.after === facts.before - demo.replaceIn.length, `the list refreshes by itself: ${facts.before} rows, then ${facts.after}`);
        check(/Rolled back/.test(facts.undone) && facts.back === facts.before, `Undo in the notice puts them back (“${facts.undone}”, ${facts.back} rows)`);
    });

    await scenario('Replace everywhere… on Craft’s asset index', async () => {
        await visit('/admin/assets/images');
        const facts: { offered: boolean, wizard: string } = await run(`
            const row = () => document.querySelector('[data-index-id="${demo.skyline.id}"]');
            await until(() => row(), 'the asset index');
            tick(row());
            await sleep(800);
            const item = deep('craft-action-item').find((i) => i.textContent.trim() === 'Replace everywhere…');
            item?.click();
            await until(() => wizard(), 'the wizard');
            await sleep(400);
            const text = document.querySelector('.element-relations-wizard').innerText.replace(/\\s+/g, ' ');
            byText('craft-button, button', 'Cancel').at(-1).click();
            return { offered: Boolean(item), wizard: text };
        `);
        check(facts.offered && /Everywhere: all 3 elements/.test(facts.wizard), 'a ticked asset offers “Replace everywhere…”, and the wizard covers all 3 elements');
    });

    await scenario('delete dialog: the usages, Replace… and Delete anyway', async () => {
        await visit(demo.guide.path);
        const facts: { summary: string, rows: number, actions: string[] } = await run(`
            new Craft.ElementDeletionManager('CraftCms\\\\Cms\\\\Asset\\\\Elements\\\\Asset', [${demo.guide.id}], { siteId: ${demo.siteId} });
            const ours = () => blockers().find((b) => /Element Relations found/.test(b.textContent));
            await until(() => ours(), 'the delete dialog', 30000);
            ours().querySelector('[aria-controls]').click();
            await listReady('the usage list in the dialog', () => ours());
            return {
                summary: ours().firstElementChild.textContent.replace(/\\s+/g, ' ').trim(),
                rows: ours().querySelectorAll('[data-index-id]').length,
                actions: [...ours().querySelectorAll('.edm-actions craft-button, .edm-actions button')].map((b) => b.textContent.trim()),
            };
        `);
        check(/found 2 live elements/.test(facts.summary) && facts.rows === 2, `Craft's delete dialog says who uses the guide and lists the 2 elements (“${facts.summary}”)`);
        check(facts.actions.join(' | ') === 'Replace… | Delete anyway', `an admin may replace it or delete it anyway (${facts.actions.join(' | ')})`);
    });

    await scenario('editor without the permission: no Delete anyway', async () => {
        await as('jonas');
        await visit(demo.guide.path);
        const facts: { summary: string, actions: string[] } = await run(`
            new Craft.ElementDeletionManager('CraftCms\\\\Cms\\\\Asset\\\\Elements\\\\Asset', [${demo.guide.id}], { siteId: ${demo.siteId} });
            const ours = () => blockers().find((b) => /Element Relations found/.test(b.textContent));
            await until(() => ours(), 'the delete dialog', 30000);
            return {
                summary: ours().firstElementChild.textContent.replace(/\\s+/g, ' ').trim(),
                actions: [...ours().querySelectorAll('.edm-actions craft-button, .edm-actions button')].map((b) => b.textContent.trim()),
            };
        `);
        check(!facts.actions.includes('Delete anyway') && facts.actions.includes('Replace…'), `the editor can replace it, not delete it anyway (${facts.actions.join(' | ')}; “${facts.summary}”)`);
    });
} finally {
    await browser.close();
}

console.log(`\n${passed} ok, ${failures} failed`);
process.exit(failures ? 1 : 0);
