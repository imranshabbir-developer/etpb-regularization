/*
 | Pre-demo smoke: every role, key screens, Urdu+English, apply later/continue.
 | Exit 1 on any failure.
 |
 |   node tools/demo-smoke.mjs [baseUrl]
 */
import fs from 'node:fs';
import puppeteer from 'puppeteer';

const BASE = (process.argv.find((a) => a.startsWith('http')) || 'http://127.0.0.1:8080').replace(/\/$/, '');
const PW = 'Etpb@2026#Change';
const accounts = [
    ['admin@etpb.gov.pk', PW, 'admin', ['/dashboard', '/applications', '/admin/users', '/admin/settings', '/admin/audit']],
    ['chairman@etpb.gov.pk', PW, 'chairman', ['/dashboard', '/applications', '/reports/executive', '/reports/glimpse', '/reports/registers']],
    ['secretary@etpb.gov.pk', PW, 'secretary', ['/dashboard', '/applications', '/reports/executive']],
    ['admin.lhr@etpb.gov.pk', PW, 'administrator', ['/dashboard', '/queues/approvals', '/applications']],
    ['do.lhr@etpb.gov.pk', PW, 'district-officer', ['/dashboard', '/queues/scrutiny', '/queues/assessment', '/queues/objections', '/queues/arrears', '/applications']],
    ['da.lhr@etpb.gov.pk', PW, 'dealing-assistant', ['/dashboard', '/queues/scrutiny', '/applications']],
    ['accounts.lhr@etpb.gov.pk', PW, 'accounts', ['/dashboard', '/applications']],
    ['legal.lhr@etpb.gov.pk', PW, 'legal', ['/dashboard', '/applications']],
    ['audit@etpb.gov.pk', PW, 'auditor', ['/dashboard', '/applications', '/reports/executive', '/admin/audit']],
    ['demo.applicant@example.com', 'Demo#Portal2026', 'applicant', ['/dashboard', '/my-applications', '/apply', '/apply/about-you']],
];

const failures = [];
const notes = [];

const exe = [
    process.env.PUPPETEER_EXECUTABLE_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
].find((p) => p && fs.existsSync(p));

const browser = await puppeteer.launch({ headless: true, ...(exe ? { executablePath: exe } : {}) });

async function settle(page) {
    await page.evaluate(() => document.fonts && document.fonts.ready).catch(() => {});
    await new Promise((r) => setTimeout(r, 400));
}

async function signIn(page, email, password) {
    await page.goto(`${BASE}/login`, { waitUntil: 'networkidle0' });
    if (await page.$('#etpbPromoModal')) {
        failures.push(`Promo modal still present on login (${email})`);
    }
    await page.evaluate((e, p) => {
        document.getElementById('email').value = e;
        document.getElementById('password').value = p;
    }, email, password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle0', timeout: 60000 }),
        page.evaluate(() => document.getElementById('loginForm').submit()),
    ]);
    if (page.url().includes('/login')) {
        const err = await page.evaluate(() => document.querySelector('.alert-danger')?.innerText || 'unknown');
        throw new Error(`Sign-in failed for ${email}: ${err}`);
    }
}

async function signOut(page) {
    await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle0' });
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle0', timeout: 60000 }),
        page.evaluate(() => document.querySelector('form[action$="/logout"]')?.submit()),
    ]);
}

async function checkPage(page, who, path, locale) {
    const res = await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle0', timeout: 60000 });
    await settle(page);
    const status = res?.status() ?? 0;
    const info = await page.evaluate(() => ({
        lang: document.documentElement.lang,
        dir: document.documentElement.dir,
        title: document.title,
        hasPromo: !!document.getElementById('etpbPromoModal'),
        hasFatal: !!document.body.innerText.match(/Whoops|ErrorException|Undefined variable|SQLSTATE|500 \| SERVER ERROR/i),
        hasSwitcher: !!document.querySelector('.lang-switch'),
        bodyLen: document.body.innerText.length,
    }));
    const cons = [];
    page.removeAllListeners?.('console');
    if (status >= 400) failures.push(`${who} ${locale} ${path} HTTP ${status}`);
    if (info.hasFatal) failures.push(`${who} ${locale} ${path} fatal text on page`);
    if (info.hasPromo) failures.push(`${who} ${locale} ${path} promo modal still present`);
    if (locale === 'ur' && (info.lang !== 'ur' || info.dir !== 'rtl')) {
        failures.push(`${who} ${locale} ${path} expected ur/rtl got ${info.lang}/${info.dir}`);
    }
    if (locale === 'en' && (info.lang !== 'en' || info.dir !== 'ltr')) {
        failures.push(`${who} ${locale} ${path} expected en/ltr got ${info.lang}/${info.dir}`);
    }
    if (!info.hasSwitcher && path !== '/up') {
        failures.push(`${who} ${locale} ${path} missing language switcher`);
    }
    notes.push(`${who.padEnd(18)} ${locale} ${String(status).padStart(3)} ${path}`);
    return cons;
}

try {
    // Guest login page both locales + no promo
    for (const locale of ['ur', 'en']) {
        const page = await browser.newPage();
        page.on('pageerror', (e) => failures.push(`guest ${locale} console: ${e.message}`));
        await page.goto(`${BASE}/language/${locale}`, { waitUntil: 'networkidle0' });
        await checkPage(page, 'guest', '/login', locale);
        await checkPage(page, 'guest', '/register', locale);
        await page.close();
    }

    for (const [email, password, who, paths] of accounts) {
        for (const locale of ['ur', 'en']) {
            const ctx = await browser.createBrowserContext();
            const page = await ctx.newPage();
            const consoleErrors = [];
            page.on('pageerror', (e) => consoleErrors.push(e.message));

            await page.goto(`${BASE}/language/${locale}`, { waitUntil: 'networkidle0' });
            await signIn(page, email, password);

            for (const path of paths) {
                await checkPage(page, who, path, locale);
            }

            // First case deep links for officers who see applications
            if (who === 'district-officer' || who === 'chairman') {
                await page.goto(`${BASE}/applications`, { waitUntil: 'networkidle0' });
                const caseUrl = await page.evaluate(() => {
                    const a = Array.from(document.querySelectorAll('a[href*="/applications/"]'))
                        .map((x) => x.getAttribute('href'))
                        .find((h) => /\/applications\/\d+$/.test(h || ''));
                    return a;
                });
                if (caseUrl) {
                    const abs = caseUrl.startsWith('http') ? caseUrl : `${BASE}${caseUrl}`;
                    const path = abs.replace(BASE, '');
                    await checkPage(page, who, path, locale);
                    if (who === 'district-officer') {
                        for (const sub of ['/assessment', '/due-process', '/arrears', '/documents', '/fee']) {
                            await checkPage(page, who, path + sub, locale);
                        }
                    }
                } else {
                    notes.push(`${who} ${locale} no case link on /applications`);
                }
            }

            // Applicant: later + continue buttons on step 1
            if (who === 'applicant' && locale === 'en') {
                await page.goto(`${BASE}/apply/about-you`, { waitUntil: 'networkidle0' });
                const btns = await page.evaluate(() => ({
                    later: !!document.querySelector('button[name="after"][value="later"]'),
                    cont: !!document.querySelector('button[name="after"][value="continue"]'),
                    promo: !!document.getElementById('etpbPromoModal'),
                }));
                if (!btns.later || !btns.cont) failures.push('applicant step1 missing later/continue buttons');
                if (btns.promo) failures.push('applicant step1 still has promo modal');

                // Save and finish later
                await page.evaluate(() => {
                    const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
                    set('full_name', 'Demo Applicant');
                    set('cnic', '3520199000099');
                    set('parentage_name', 'Demo Father');
                    set('contact', '0300-1111111');
                    set('postal_address', 'Model Town, Lahore');
                });
                await Promise.all([
                    page.waitForNavigation({ waitUntil: 'networkidle0', timeout: 60000 }),
                    page.evaluate(() => document.querySelector('button[name="after"][value="later"]').click()),
                ]);
                if (!page.url().includes('/apply')) {
                    failures.push(`finish-later landed on ${page.url()} expected /apply`);
                }
                const resume = await page.evaluate(() => document.body.innerText.includes('unfinished') || document.body.innerText.includes('نامکمل') || document.body.innerText.includes('left off') || document.body.innerText.includes('جہاں چھوڑا'));
                if (!resume) notes.push('WARN: resume card text not clearly visible after finish-later');
            }

            if (consoleErrors.length) {
                for (const m of consoleErrors.slice(0, 5)) failures.push(`${who} ${locale} pageerror: ${m}`);
            }

            await signOut(page);
            await ctx.close();
        }
    }

    // DB counts sanity
    notes.push('--- smoke finished ---');
} catch (e) {
    failures.push(`ABORT: ${e.message}`);
} finally {
    await browser.close();
}

console.log(notes.join('\n'));
console.log('\nFAILURES:', failures.length);
for (const f of failures) console.log(' -', f);
process.exit(failures.length ? 1 : 0);
