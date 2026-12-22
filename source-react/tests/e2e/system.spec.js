import { test, expect } from '@playwright/test';

async function mockApi(page, { mustChangePassword = false } = {}) {
  let loggedIn = false;
  let passwordChangeRequired = mustChangePassword;
  const adminUser = () => ({ user_id: 1, username: 'admin', role: 'admin', name: 'Administrator', must_change_password: passwordChangeRequired });
  await page.route('**/api/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const action = url.searchParams.get('action');
    const pathname = url.pathname;
    const json = (body, status = 200) => route.fulfill({
      status,
      contentType: 'application/json; charset=utf-8',
      body: JSON.stringify(body),
    });

    if (pathname.endsWith('/auth.php') && action === 'health') {
      return json({ success: true, message: 'Database connected' });
    }
    if (pathname.endsWith('/auth.php') && action === 'me') {
      return json({ success: true, user: loggedIn ? adminUser() : null, csrf_token: 'e2e-test-csrf-token' });
    }
    if (pathname.endsWith('/auth.php') && action === 'login') {
      loggedIn = true;
      return json({ success: true, user: adminUser() });
    }
    if (pathname.endsWith('/auth.php') && action === 'change-password') {
      passwordChangeRequired = false;
      return json({ success: true, message: 'Your password was changed successfully.' });
    }
    if (pathname.endsWith('/auth.php') && action === 'logout') {
      loggedIn = false;
      return json({ success: true });
    }
    if (pathname.endsWith('/dashboard.php')) {
      return json({
        counts: { cadets: 12, platoons: 3, schedules: 7, records: 20 },
        totals: { Present: 16, Late: 2, Absent: 2 },
        upcoming: [],
        platoons: [],
        recent: [],
      });
    }
    if (pathname.endsWith('/cadets.php')) {
      return json({ success: true, data: [{
        cadet_id: 1,
        student_id: '2026-0001',
        first_name: 'Alex',
        last_name: 'Cadet',
        course: 'BSIT',
        year_level: '1',
        contact_no: '09123456789',
        address: 'Sample address',
        email: 'alex@example.edu',
        facebook: '',
        photo_path: '',
        platoon_id: 1,
        platoon_name: 'Alpha Platoon',
        qr_code: 'ROTC-2026-0001',
      }] });
    }
    if (pathname.endsWith('/platoons.php')) {
      return json({ success: true, data: [{ platoon_id: 1, platoon_name: 'Alpha Platoon' }] });
    }
    if (pathname.endsWith('/schedules.php')) {
      return json({ success: true, data: [{
        schedule_id: 17, activity_name: 'Orientation and Formation', training_date: '2026-12-12',
        start_time: '06:00:00', end_time: '09:00:00', location: 'ADSSU Oval', platoon_id: null, platoon_name: null,
      }] });
    }
    if (pathname.endsWith('/attendance-export.php')) {
      return route.fulfill({
        status: 200,
        contentType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        headers: { 'Content-Disposition': 'attachment; filename="ROTC-Attendance-Orientation-and-Formation-2026-12-12.docx"' },
        body: 'Word attendance export smoke test',
      });
    }
    return json({ success: true, data: [] });
  });
}

async function signIn(page, password = 'temp-admin-password') {
  await page.goto('/');
  await page.getByLabel('Username / Student ID').fill('admin');
  await page.getByLabel('Password').fill(password);
  await page.getByRole('button', { name: 'Sign in' }).click();
}

test('phone, tablet, and desktop layouts stay usable without page overflow', async ({ page }) => {
  await mockApi(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await signIn(page);

  const viewports = [
    { width: 320, height: 740 },
    { width: 375, height: 812 },
    { width: 390, height: 844 },
    { width: 640, height: 900 },
    { width: 768, height: 1024 },
    { width: 1024, height: 768 },
    { width: 1440, height: 900 },
  ];

  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    const clock = page.locator('[data-philippine-clock]');
    await expect(clock).toBeVisible();
    await expect(clock).toContainText('Philippine Standard Time');
    await expect(clock).toContainText('Asia/Manila');
    await expect(clock.locator('time')).toHaveAttribute('datetime', /^\d{4}-\d{2}-\d{2}T/);

    const pageOverflows = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
    expect(pageOverflows, `page should not overflow at ${viewport.width}px`).toBe(false);

    const isPhoneOrTablet = viewport.width <= 1023;
    const menuButton = page.locator('[data-menu-toggle]');
    if (isPhoneOrTablet) {
      await menuButton.click();
      await expect(menuButton).toHaveAttribute('aria-expanded', 'true');
      await expect(page.getByRole('navigation', { name: 'Main navigation' })).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(menuButton).toHaveAttribute('aria-expanded', 'false');
      await menuButton.click();
    }

    await page.getByRole('button', { name: 'Cadets', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Cadets' })).toBeVisible();
    await expect(page.locator('.table-wrap tbody tr').first()).toBeVisible();

    const rowDisplay = await page.locator('.table-wrap tbody tr').first().evaluate((element) => getComputedStyle(element).display);
    expect(rowDisplay, `cadet rows should become cards at ${viewport.width}px`).toBe(viewport.width <= 640 ? 'grid' : 'table-row');

    const cadetPageOverflows = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
    expect(cadetPageOverflows, `cadet page should not overflow at ${viewport.width}px`).toBe(false);

    if (isPhoneOrTablet) await menuButton.click();
    await page.getByRole('button', { name: 'Dashboard', exact: true }).click();
  }
});

test('temporary password gate requires account update before dashboard access', async ({ page }) => {
  await mockApi(page, { mustChangePassword: true });
  await page.setViewportSize({ width: 390, height: 844 });
  await signIn(page);
  await expect(page.getByRole('heading', { name: 'Set a new password' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Dashboard' })).toHaveCount(0);
  await page.getByLabel('Current password').fill('admin123');
  await page.getByLabel('New password').fill('New-ROTC-Password-2026');
  await page.getByLabel('Confirm new password').fill('New-ROTC-Password-2026');
  await page.getByRole('button', { name: 'Save new password' }).click();
  await expect(page.getByText('Training schedules', { exact: true })).toBeVisible();
});

test('attendance records export the selected formation and no longer export the training schedule', async ({ page }) => {
  await mockApi(page);
  await page.setViewportSize({ width: 1280, height: 900 });
  await signIn(page);

  await page.getByRole('button', { name: 'Attendance records' }).click();
  const exportButton = page.getByRole('button', { name: 'Export formation attendance' });
  await expect(exportButton).toBeDisabled();
  await page.getByLabel('Training formation / activity').selectOption('17');
  await expect(exportButton).toBeEnabled();

  const downloadPromise = page.waitForEvent('download');
  await exportButton.click();
  const download = await downloadPromise;
  expect(download.suggestedFilename()).toBe('ROTC-Attendance-Orientation-and-Formation-2026-12-12.docx');

  await page.getByRole('button', { name: 'Training schedule' }).click();
  await expect(page.getByRole('button', { name: 'Export all to Excel' })).toHaveCount(0);
});
