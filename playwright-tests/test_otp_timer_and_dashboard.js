const { chromium } = require('playwright');
const path = require('path');
const fs = require('fs');
const { execSync } = require('child_process');

function fetchOtp(email) {
    const out = execSync(`php "${path.join(__dirname, 'get_otp.php')}" ${email}`, {
        encoding: 'utf8'
    });
    return out.trim();
}

async function run() {
    const baseUrl = 'http://localhost';
    const shotDir = path.join(__dirname, 'screenshots');
    fs.mkdirSync(shotDir, { recursive: true });

    const bravePath = 'C:\\Program Files\\BraveSoftware\\Brave-Browser\\Application\\brave.exe';
    const chromePath = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
    const execPath = fs.existsSync(bravePath) ? bravePath : (fs.existsSync(chromePath) ? chromePath : undefined);

    const browser = await chromium.launch({
        executablePath: execPath,
        headless: false,
        slowMo: 400,
        args: ['--start-maximized']
    });

    const context = await browser.newContext({
        viewport: { width: 1440, height: 900 }
    });
    const page = await context.newPage();

    try {
        console.log('[1/4] Opening Login page...');
        await page.goto(`${baseUrl}/login`, { waitUntil: 'networkidle' });
        await page.fill('#email', 'claudiokhyelandrei@gmail.com');
        await page.fill('#password', 'password');
        await page.click('button[type="submit"]');
        await page.waitForLoadState('networkidle');

        if (!page.url().includes('two-factor-challenge')) {
            throw new Error(`Expected /two-factor-challenge, got ${page.url()}`);
        }

        console.log('[2/4] Verifying 2FA countdown timer...');
        const timerValue = page.locator('#otp-countdown-value');
        await timerValue.waitFor({ state: 'visible', timeout: 5000 });
        const t1 = (await timerValue.innerText()).trim();
        await page.screenshot({ path: path.join(shotDir, 'otp_countdown_timer.png') });
        await page.waitForTimeout(2200);
        const t2 = (await timerValue.innerText()).trim();
        console.log(`  -> Countdown tick observed: ${t1} -> ${t2}`);
        if (t1 === t2) {
            throw new Error(`Countdown timer did not tick down (${t1} -> ${t2})`);
        }

        console.log('[3/4] Completing 2FA verification...');
        const otp = fetchOtp('claudiokhyelandrei@gmail.com');
        await page.fill('input[name="code"]', otp);
        await page.click('button[type="submit"]');
        await page.waitForLoadState('networkidle');

        if (!page.url().includes('dashboard')) {
            throw new Error(`Expected /dashboard, got ${page.url()}`);
        }

        console.log('[4/4] Verifying Quick Actions is removed from Dashboard...');
        const bodyText = await page.locator('body').innerText();
        if (bodyText.includes('Quick Actions')) {
            throw new Error('Quick Actions text was still found on the dashboard!');
        }
        await page.screenshot({ path: path.join(shotDir, 'dashboard_no_quick_actions.png') });
        console.log('PASSED: Countdown timer ticks live and Quick Actions is removed from Dashboard.');
    } finally {
        await context.close();
        await browser.close();
    }
}

run().catch((err) => {
    console.error('FAILED:', err);
    process.exit(1);
});
