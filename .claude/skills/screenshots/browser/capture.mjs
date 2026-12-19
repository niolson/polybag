#!/usr/bin/env node
/*
 * Run one screenshot recipe against the screenshot instance.
 *
 *   node .claude/skills/screenshots/browser/capture.mjs <recipe.mjs> [options]
 *
 *   --ratio=1:1       Viewport aspect ratio, width:height (default: the
 *                     recipe's `ratio` export, else 1:1)
 *   --width=1440      Viewport width in CSS pixels (default: the recipe's
 *                     `widths` entry for the ratio, else 1440)
 *   --scale=2         Device pixel ratio; the PNG is width × scale wide (default 2)
 *   --theme=light     light or dark
 *   --out=DIR         Where PNGs go (default .scratch/screenshots/out/<ratio>)
 *   --headed          Show the browser
 *   --instance=NAME   Use .scratch/screenshots/instance-NAME.env instead of
 *                     instance.env, for a second instance with another scene
 *
 * The instance is named in .scratch/screenshots/instance.env (SHOTS_URL,
 * SHOTS_USERNAME, SHOTS_PASSWORD, SHOTS_TOTP_SECRET, SHOTS_APP_DIR); see the
 * skill's environment.md. The signed-in session is kept in
 * .scratch/screenshots/auth-state.json (auth-state-NAME.json with --instance)
 * and reused while it still works.
 *
 * A recipe is an ES module whose default export receives the helpers below
 * and drives the page into the state to capture:
 *
 *   export default async ({ page, go, shipmentId, freshPack, php, scan, scale, sidebar, columns, settle, shot }) => { ... }
 *
 * A recipe whose page frames better at another width for some ratio says so,
 * and --width still wins:
 *
 *   export const widths = { '1:1': 1080 };
 *
 * A recipe made for one frame can name its ratio, and --ratio still wins:
 *
 *   export const ratio = '5:4';
 */
import { chromium } from 'playwright';
import { createHmac } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const repo = resolve(here, '../../../..');
const scratch = join(repo, '.scratch/screenshots');

const args = Object.fromEntries(
    process.argv.slice(2).filter((a) => a.startsWith('--')).map((a) => {
        const [key, value] = a.slice(2).split('=');
        return [key, value ?? true];
    }),
);
const recipePath = process.argv.slice(2).find((a) => !a.startsWith('--'));

if (!recipePath) {
    console.error('Usage: capture.mjs <recipe.mjs> [--ratio=1:1] [--width=1440] [--scale=2] [--theme=light] [--out=DIR] [--headed] [--instance=NAME]');
    process.exit(1);
}

const instance = args.instance ? `-${args.instance}` : '';
const envPath = join(scratch, `instance${instance}.env`);
if (instance && !existsSync(envPath)) {
    console.error(`No ${envPath}: see the skill's environment.md, "A second instance".`);
    process.exit(1);
}
const env = { ...readEnvFile(envPath), ...process.env };
const baseUrl = (env.SHOTS_URL ?? 'http://127.0.0.1:8010').replace(/\/$/, '');
const appDir = env.SHOTS_APP_DIR ?? repo;

const recipeModule = await import(pathToFileURL(resolve(recipePath)).href);
const ratio = String(args.ratio ?? recipeModule.ratio ?? '1:1');
const [rw, rh] = ratio.split(':').map(Number);
const width = Number(args.width ?? recipeModule.widths?.[ratio] ?? 1440);
const height = Math.round((width * rh) / rw);
const scale = Number(args.scale ?? 2);
const outDir = resolve(String(args.out ?? join(scratch, 'out', ratio.replace(':', 'x'))));
mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ headless: !args.headed });
const statePath = join(scratch, `auth-state${instance}.json`);
const context = await browser.newContext({
    viewport: { width, height },
    deviceScaleFactor: scale,
    colorScheme: args.theme === 'dark' ? 'dark' : 'light',
    storageState: existsSync(statePath) ? statePath : undefined,
    timezoneId: env.SHOTS_TIMEZONE ?? Intl.DateTimeFormat().resolvedOptions().timeZone,
});
await context.addInitScript({ path: join(here, 'fake-hardware.js') });

// The panel's topbar is frosted glass (85% opaque, blurred). In a still frame
// whatever is scrolled under it reads as smudges, so captures make it opaque.
await context.addInitScript(() => {
    document.addEventListener('DOMContentLoaded', () => {
        const style = document.createElement('style');
        style.textContent = '.fi-topbar { background: rgb(255 255 255) !important; } .dark .fi-topbar { background: rgb(15 23 42) !important; }';
        document.head.append(style);
    });
});

// The panel builds its font URLs with secure_asset(), which always says https.
// An instance served over plain http gets those requests sent back over http.
if (baseUrl.startsWith('http://')) {
    const host = new URL(baseUrl).host;
    await context.route((url) => url.protocol === 'https:' && url.host === host, async (route) => {
        const response = await route.fetch({ url: route.request().url().replace(/^https:/, 'http:') });
        await route.fulfill({ response });
    });
}
const page = await context.newPage();

try {
    await signIn();

    await recipeModule.default(helpers());
} catch (error) {
    await page.screenshot({ path: join(outDir, '_failure.png') }).catch(() => {});
    console.error(error);
    process.exitCode = 1;
} finally {
    await browser.close();
}

function helpers() {
    return {
        page,
        width,
        height,
        ratio,

        /** Open a path in the app and wait for Livewire to settle. */
        async go(path) {
            await page.goto(baseUrl + path, { waitUntil: 'networkidle' });
            await settle();
        },

        /** The ID of the Shipment with this reference (an Amazon order ID, say). */
        shipmentId(reference) {
            return Number(artisanTinker(`echo App\\Models\\Shipment::where("shipment_reference", ${JSON.stringify(reference)})->value("id");`));
        },

        /**
         * The ID of the Shipment with this reference, after discarding its
         * Package Drafts, so Pack starts empty however an earlier run left it.
         */
        freshPack(reference) {
            return Number(artisanTinker(
                `$s = App\\Models\\Shipment::where("shipment_reference", ${JSON.stringify(reference)})->firstOrFail();`
                + ' foreach ($s->packages()->where("status", "unshipped")->get() as $p) { $p->packageItems()->delete(); $p->delete(); }'
                + ' echo $s->id;',
            ));
        },

        /** Run any PHP in the instance and return what it echoes. */
        php: artisanTinker,

        /** Type a barcode into the focused scan field and press Enter, as a scanner does. */
        async scan(code, selector = '[x-ref="scanInput"], input[autofocus]') {
            const input = page.locator(selector).first();
            await input.focus();
            await page.keyboard.type(code, { delay: 5 });
            await page.keyboard.press('Enter');
            await settle();
        },

        /** Put a parcel of this many pounds on the fake scale. */
        async scale(pounds) {
            await page.evaluate((lbs) => window.__fakeScale.set(lbs), pounds);
            await page.waitForTimeout(500);
        },

        settle,

        /**
         * Collapse the panel sidebar to its icons (`'collapsed'`) or open it
         * (`'open'`), to give a wide table or a short page more room.
         */
        async sidebar(state) {
            await page.evaluate((open) => {
                const store = window.Alpine.store('sidebar');
                open ? store.open() : store.close();
            }, state === 'open');
            await settle();
        },

        /**
         * Show or hide a Filament table's toggleable columns, by column name
         * (`amazon`, `company`), through its column manager.
         */
        async columns({ show = [], hide = [] }) {
            await page.evaluate(async ({ show, hide }) => {
                const table = window.Livewire.all().find((c) => Array.isArray(c.$wire.tableColumns) && c.$wire.tableColumns.length > 0);
                const toggle = (item) => item.type === 'group'
                    ? { ...item, columns: item.columns.map(toggle) }
                    : { ...item, isToggled: show.includes(item.name) ? true : hide.includes(item.name) ? false : item.isToggled };
                await table.$wire.call('applyTableColumnManager', table.$wire.tableColumns.map(toggle));
            }, { show, hide });
            await settle();
        },

        /**
         * Save a PNG named `name`. With `selector`, crop to that element plus
         * `padding` CSS pixels. With `content`, crop to the page pane: the
         * viewport less the sidebar and the topbar. Otherwise capture the
         * viewport. `aspect` ('5:4') then trims the crop from the bottom, or
         * from the right when it is too short, to that width:height.
         */
        async shot(name, { selector, padding = 0, fullPage = false, content = false, aspect } = {}) {
            await settle();
            const path = join(outDir, `${name}.png`);
            let clip;

            if (selector) {
                const box = await page.locator(selector).first().boundingBox();
                if (!box) throw new Error(`Nothing visible matches ${selector}`);
                clip = {
                    x: Math.max(0, box.x - padding),
                    y: Math.max(0, box.y - padding),
                    width: box.width + padding * 2,
                    height: box.height + padding * 2,
                };
            } else if (content) {
                clip = await page.evaluate(() => {
                    const left = document.querySelector('.fi-main-ctn')?.getBoundingClientRect().left ?? 0;
                    const top = document.querySelector('.fi-topbar')?.getBoundingClientRect().bottom ?? 0;
                    return { x: left, y: top, width: window.innerWidth - left, height: window.innerHeight - top };
                });
            }

            if (aspect) {
                clip ??= { x: 0, y: 0, width, height };
                const [aw, ah] = String(aspect).split(':').map(Number);
                if (clip.width / clip.height < aw / ah) {
                    clip.height = (clip.width * ah) / aw;
                } else {
                    clip.width = (clip.height * aw) / ah;
                }
            }

            await page.screenshot(clip ? { path, clip } : { path, fullPage });
            console.log(path);
        },
    };
}

async function settle() {
    await page.waitForLoadState('networkidle');
    // Livewire morphs and Alpine transitions finish after the network does.
    await page.waitForTimeout(400);
}

async function signIn() {
    await page.goto(baseUrl + '/', { waitUntil: 'networkidle' });

    if (!new URL(page.url()).pathname.startsWith('/login')) {
        return;
    }

    await page.locator('#form\\.login').fill(env.SHOTS_USERNAME);
    await page.locator('#form\\.password').fill(env.SHOTS_PASSWORD);
    await page.locator('button[type="submit"]').first().click();

    // Either the app opens, or the same page asks for an MFA code.
    const code = page.locator('input[autocomplete="one-time-code"]').first();
    await Promise.race([
        page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 15000 }),
        code.waitFor({ state: 'visible', timeout: 15000 }),
    ]).catch(() => {});

    if (await code.isVisible().catch(() => false)) {
        if (!env.SHOTS_TOTP_SECRET) throw new Error('The instance asks for an MFA code and SHOTS_TOTP_SECRET is not set.');
        await code.fill(totp(env.SHOTS_TOTP_SECRET));
        await code.press('Enter');
        await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 15000 }).catch(() => {});
    }

    if (new URL(page.url()).pathname.startsWith('/login')) {
        await page.screenshot({ path: join(outDir, '_login-failure.png') });
        throw new Error('Could not sign in; see _login-failure.png');
    }

    await context.storageState({ path: statePath });
}

function artisanTinker(code) {
    return execFileSync('php', ['artisan', 'tinker', '--execute', code], { cwd: appDir, encoding: 'utf8' }).trim();
}

/** RFC 6238 TOTP, SHA-1, 6 digits, 30-second step. */
function totp(secret) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const char of secret.replace(/=+$/, '').toUpperCase()) {
        bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g).map((byte) => parseInt(byte, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    const hmac = createHmac('sha1', key).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0xf;
    const value = (hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
    return String(value).padStart(6, '0');
}

function readEnvFile(path) {
    if (!existsSync(path)) return {};
    return Object.fromEntries(
        readFileSync(path, 'utf8').split('\n')
            .filter((line) => /^[A-Z_]+=/.test(line))
            .map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]),
    );
}
