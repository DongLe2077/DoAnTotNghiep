import { expect, test, type Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { resolve } from 'node:path'

const shots = resolve(process.cwd(), '.cache/e2e/screenshots')
mkdirSync(shots, { recursive: true })
test.describe.configure({ timeout: 180_000 })
test.beforeEach(({ page }) => page.setDefaultTimeout(15_000))

async function signIn(page: Page, username: string) {
  await page.getByLabel('Tên đăng nhập', { exact: true }).fill(username)
  await page.getByLabel('Mật khẩu', { exact: true }).fill('E2e-Password-2077!')
  await page.getByRole('button', { name: 'Đăng nhập', exact: true }).click()
}

async function login(page: Page, username: string) {
  await page.goto('/login')
  await signIn(page, username)
  await expect(page).toHaveURL(username === 'e2e_owner' ? '/owner' : '/tenant')
}

async function checkPage(page: Page, path: string) {
  await page.goto(path)
  await expect(page).toHaveURL(path)
  const main = page.locator('#main-content')
  await expect(main.getByRole('heading', { level: 1 }).first()).toBeVisible()
  await expect(main.locator('.page-state--loading')).toHaveCount(0)
  await expect(main.locator('.page-state--error')).toHaveCount(0)
  await page.evaluate(() => document.fonts.ready)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), path).toBe(true)
}

test('forbidden page explains the active role and can switch accounts without discarding a failed logout', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 800 })
  await login(page, 'e2e_notify_empty')
  await page.goto('/owner/announcements')
  await expect(page).toHaveURL('/forbidden')
  await expect(page.locator('.rb7-location .back-link')).toHaveCount(1)
  await expect(page.locator('.rb7-location').getByRole('link', { name: 'Về Phòng của tôi', exact: true })).toBeVisible()
  await expect(page.getByText(/Bạn đang đăng nhập bằng tài khoản e2e_notify_empty \(Người thuê\)/)).toBeVisible()
  await expect(page.getByText('Các tab cùng trình duyệt dùng chung phiên đăng nhập.', { exact: true })).toBeVisible()
  await page.route('**/api/auth/logout', route => route.abort('failed'), { times: 1 })
  await page.getByRole('button', { name: 'Đăng xuất để đổi tài khoản', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('Chưa thể đăng xuất')
  expect((await page.request.get('/api/auth/me')).status()).toBe(200)
  await expect(page).toHaveURL('/forbidden')
  await page.screenshot({ path: resolve(shots, 'acceptance-forbidden-mobile.png'), fullPage: true, animations: 'disabled' })
  await page.getByRole('button', { name: 'Đăng xuất để đổi tài khoản', exact: true }).click()
  await expect(page).toHaveURL(/\/login\?reason=logged-out$/)
  expect((await page.request.get('/api/auth/me')).status()).toBe(401)
  await login(page, 'e2e_owner')
  await page.goto('/tenant')
  await expect(page).toHaveURL('/forbidden')
  await expect(page.getByText(/Bạn đang đăng nhập bằng tài khoản e2e_owner \(Chủ trọ\)/)).toBeVisible()
  await page.getByRole('link', { name: 'Về Tổng quan', exact: true }).click()
  await expect(page).toHaveURL('/owner')
})

test('owner pages and low-height navigation remain usable at 320px without horizontal scrolling', async ({ page }) => {
  await login(page, 'e2e_owner')
  await page.setViewportSize({ width: 320, height: 740 })
  await expect(page.locator('#main-content .back-link')).toHaveCount(0)
  for (const path of ['/owner', '/owner/rooms', '/owner/services', '/owner/tenants', '/owner/stays', '/owner/stays/new', '/owner/meters', '/owner/meters/bulk', '/owner/invoices', '/owner/invoices/new', '/owner/payments', '/owner/receivables', '/owner/cash', '/owner/maintenance', '/owner/announcements', '/owner/announcements/new']) {
    await checkPage(page, path)
    if (path === '/owner/payments') {
      await page.getByLabel('Từ ngày', { exact: true }).fill('2026-10-01')
      await page.getByLabel('Đến ngày', { exact: true }).fill('2026-10-25')
      const filtered = page.waitForResponse(response => response.url().includes('/api/owner/payments?') && response.request().method() === 'GET')
      await page.getByRole('button', { name: 'Lọc lần thu', exact: true }).click()
      expect((await filtered).status()).toBe(200)
      await expect(page.locator('#main-content .page-state--loading')).toHaveCount(0)
      await page.getByRole('heading', { level: 1 }).click()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true)
      await page.locator('.payment-filters').screenshot({ path: resolve(shots, 'acceptance-date-final.png'), animations: 'disabled' })
    }
  }
  await page.screenshot({ path: resolve(shots, 'acceptance-announcement-form-mobile.png'), fullPage: true, animations: 'disabled' })
  await page.setViewportSize({ width: 1024, height: 600 })
  await checkPage(page, '/owner/rooms')
  const menuButton = page.getByRole('button', { name: 'Mở menu', exact: true })
  const directory = page.getByRole('dialog', { name: 'Điều hướng chính', exact: true })
  const announcements = directory.getByRole('link', { name: 'Thông báo chung', exact: true })
  await menuButton.click()
  await expect(directory).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(directory).toBeHidden()
  await expect(menuButton).toBeFocused()
  await menuButton.click()
  await announcements.click()
  await expect(page).toHaveURL('/owner/announcements')
  await menuButton.click()
  await expect(announcements).toHaveAttribute('aria-current', 'page')
  await page.keyboard.press('Escape')
  await page.getByRole('link', { name: '+ Soạn thông báo', exact: true }).click()
  await expect(page).toHaveURL('/owner/announcements/new')
  await page.setViewportSize({ width: 1280, height: 800 })
  await checkPage(page, '/owner')
  await page.screenshot({ path: resolve(shots, 'acceptance-dashboard-desktop.png'), fullPage: true, animations: 'disabled' })
})

test('tenant pages retain all navigation and readable content on narrow screens', async ({ page }) => {
  await login(page, 'e2e_notify_tenant')
  await page.setViewportSize({ width: 320, height: 740 })
  for (const path of ['/tenant', '/tenant/invoices', '/tenant/maintenance', '/tenant/maintenance/new', '/tenant/profile', '/tenant/stays', '/account', '/notifications']) {
    await checkPage(page, path)
  }
  await page.getByRole('button', { name: 'Mở menu', exact: true }).click()
  const menu = page.getByRole('dialog', { name: 'Điều hướng chính', exact: true })
  await expect(menu).toBeVisible()
  await menu.getByRole('link', { name: 'Lịch sử cư trú', exact: true }).click()
  await expect(page).toHaveURL('/tenant/stays')
  await expect(page.getByRole('button', { name: 'Mở menu', exact: true })).toHaveAttribute('aria-expanded', 'false')
  await page.setViewportSize({ width: 390, height: 844 })
  await checkPage(page, '/tenant')
  await expect(page.locator('#main-content .back-link')).toHaveCount(0)
  await page.getByRole('button', { name: 'Mở menu', exact: true }).click()
  await expect(menu.getByRole('navigation', { name: 'Điều hướng chính', exact: true }).getByRole('link')).toHaveCount(5)
  await page.keyboard.press('Escape')
  await page.screenshot({ path: resolve(shots, 'acceptance-tenant-mobile.png'), fullPage: true, animations: 'disabled' })
})

test('property and member pages place one named return link in the content', async ({ page }) => {
  await login(page, 'e2e_owner')
  for (const [path, label, destination] of [
    ['/properties', 'Về Tổng quan', '/owner'],
    ['/owner/members', 'Về Việc cần làm', '/owner/work'],
  ]) {
    await page.goto(path)
    await expect(page.locator('.site-navbar .back-link')).toHaveCount(0)
    await expect(page.locator('main .back-link')).toHaveCount(1)
    await expect(page.locator('main').getByRole('link', { name: label, exact: true })).toHaveAttribute('href', destination)
  }
})

test('an unavailable listing has one return link below the navbar', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 740 })
  await page.route('**/api/marketplace/listings/999999', route => route.fulfill({
    status: 404,
    json: { message: 'Không tìm thấy tin phòng.' },
  }))
  await page.goto('/find-rooms/999999')
  const returnLink = page.getByRole('link', { name: 'Về Tìm phòng trọ' })
  await expect(page.locator('.site-navbar .back-link')).toHaveCount(0)
  await expect(page.locator('main .page-state--error')).toBeVisible()
  await expect(page.locator('main').getByRole('link', { name: 'Về Tìm phòng trọ' })).toBeVisible()
  await expect(returnLink).toHaveCount(1)
  await returnLink.click()
  await expect(page).toHaveURL('/find-rooms')
})

test('finance returns straight to the owner overview after visiting rooms', async ({ page }) => {
  await login(page, 'e2e_owner')
  const navigation = page.getByRole('navigation', { name: 'Các mục thường dùng' })
  await navigation.getByRole('link', { name: 'Phòng', exact: true }).click()
  await expect(page).toHaveURL('/owner/rooms')
  await navigation.getByRole('link', { name: 'Tài chính', exact: true }).click()
  await expect(page).toHaveURL('/owner/finance')
  await page.locator('main').getByRole('link', { name: 'Về Tổng quan', exact: true }).click()
  await expect(page).toHaveURL('/owner')
})

test('finance returns to the overview after the account changes in the same tab', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 740 })
  await login(page, 'e2e_notify_tenant')
  await page.goto('/tenant/profile')
  await page.getByRole('link', { name: 'Xem lịch sử cư trú' }).click()
  await expect(page).toHaveURL('/tenant/stays')
  await page.getByRole('button', { name: 'Đăng xuất', exact: true }).click()
  await expect(page).toHaveURL(/\/login\?reason=logged-out$/)
  await page.evaluate(() => window.location.replace('/login?redirect=/owner/finance'))
  await expect(page).toHaveURL('/login?redirect=/owner/finance')
  await signIn(page, 'e2e_owner')
  await expect(page).toHaveURL('/owner/finance')
  await page.reload()
  const content = page.locator('#main-content')
  await expect(content.locator('.back-link')).toHaveCount(1)
  await expect(page.locator('.site-navbar .back-link')).toHaveCount(0)
  await content.getByRole('link', { name: 'Về Tổng quan', exact: true }).click()
  await expect(page).toHaveURL('/owner')
})

test('a tenant can reload a direct stays link and return through their profile on desktop and phone', async ({ page }) => {
  await login(page, 'e2e_notify_tenant')
  const property = { id: 101, name: 'Nhà trọ kiểm thử', address: 'Huế', role: 'tenant' }
  await page.route('**/api/auth/me', async route => {
    const response = await route.fetch()
    const { data } = await response.json()
    await route.fulfill({ response, json: { data: { ...data, property_id: property.id, properties: [property] } } })
  })
  const location = page.locator('.rb7-location')
  for (const width of [1280, 320]) {
    await page.setViewportSize({ width, height: 800 })
    await page.goto('/tenant/stays')
    await page.reload()
    await expect(location.locator('.back-link')).toHaveCount(1)
    await expect(location.getByText(property.name, { exact: true })).toBeVisible()
    await expect(location.locator('a[href="/properties"]')).toHaveCount(0)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true)
    if (width === 1280) {
      await expect(page.locator('.site-navbar').getByRole('link', { name: 'Đổi khu trọ: Nhà trọ kiểm thử' })).toHaveAttribute('href', '/properties')
    } else {
      await page.getByRole('button', { name: 'Mở menu', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Điều hướng chính' }).getByRole('link', { name: 'Đổi khu trọ', exact: true })).toHaveAttribute('href', '/properties')
      await page.keyboard.press('Escape')
    }
    await location.getByRole('link', { name: 'Về Thông tin cá nhân', exact: true }).click()
    await expect(page).toHaveURL('/tenant/profile')
    await page.reload()
    await expect(location.locator('.back-link')).toHaveCount(1)
    await location.getByRole('link', { name: 'Về Khu trọ của tôi', exact: true }).click()
    await expect(page).toHaveURL('/tenant/workspace')
    await expect(location.locator('.back-link')).toHaveCount(0)
  }
})
