import { test, expect } from '../fixtures/setup-fixtures';
import config from '../config';

/**
 * The prompt card embedded above the Page module, List module and FormEngine
 * lists the user's most recent chats on any page below the composer
 * (Build/Sources/TypeScript/new-task-element.ts): collapsible, three at a
 * time, "Show more" reveals three more, at most 20.
 */
test.describe('Recent chats in the prompt card', () => {
  test('the page module lists the recent chats, three at a time and collapsible', async ({ page, agentModule, shot }) => {
    for (let i = 1; i <= 4; i++) {
      await agentModule.gotoModule();
      await agentModule.createTask(`Recent chat entry ${i}`);
    }

    const frame = page.frameLocator('#typo3-contentIframe');
    const cardToggle = frame.locator('hn-agent-new-task .hn-agent-card__toggle');
    const listToggle = frame.locator('hn-agent-new-task .hn-agent-recent-chats__toggle');
    const items = frame.locator('hn-agent-new-task .hn-agent-recent-chats__item');

    const openPageModule = async () => {
      await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
      await page.waitForLoadState('networkidle');
      await expect(listToggle).toBeAttached();
    };
    // Toggle and wait until the new state is stored in the user settings.
    const toggleAndStore = async (toggle: typeof listToggle) => {
      const stored = page.waitForResponse(
        (response) => response.url().includes('/usersettings/process') && response.request().method() === 'POST',
      );
      await toggle.click();
      expect((await stored).ok()).toBe(true);
    };

    // Start with the card and the list expanded, whatever earlier runs stored.
    await openPageModule();
    if (await cardToggle.getAttribute('aria-expanded') === 'false') {
      await toggleAndStore(cardToggle);
    }
    if (await listToggle.getAttribute('aria-expanded') === 'false') {
      await toggleAndStore(listToggle);
    }

    await expect(items).toHaveCount(3);
    await expect(items.first()).toContainText('Recent chat entry 4');
    await expect(items.first()).toContainText('Home');
    await expect(items.nth(1)).toContainText('Recent chat entry 3');
    const total = Number(await listToggle.locator('.badge').textContent());
    expect(total).toBeGreaterThanOrEqual(4);
    expect(total).toBeLessThanOrEqual(20);
    await shot('recent-chats-first-three');

    await frame.locator('hn-agent-new-task').getByRole('button', { name: /Show more/ }).click();
    await expect(items).toHaveCount(Math.min(6, total));
    await shot('recent-chats-show-more');

    // Collapsing is stored in the user settings and survives a reload.
    await toggleAndStore(listToggle);
    await expect(items).toHaveCount(0);
    await openPageModule();
    await expect(listToggle).toHaveAttribute('aria-expanded', 'false');
    await expect(items).toHaveCount(0);
    await shot('recent-chats-collapsed');
    await toggleAndStore(listToggle);
    await expect(items).toHaveCount(3);

    // The chat button of an entry opens the chat itself.
    await items.first().locator('.hn-agent-recent-chats__chat').click();
    await expect(agentModule.chatBubbles().filter({ hasText: 'Recent chat entry 4' }).first())
      .toBeVisible({ timeout: 15000 });
  });

  test('an entry leads back to where the chat was started and opens it there', async ({ page, agentModule, shot }) => {
    const frame = page.frameLocator('#typo3-contentIframe');
    const cardToggle = frame.locator('hn-agent-new-task .hn-agent-card__toggle');
    const items = frame.locator('hn-agent-new-task .hn-agent-recent-chats__item');

    const openPageModule = async () => {
      await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
      await page.waitForLoadState('networkidle');
      await expect(cardToggle).toBeVisible();
      if (await cardToggle.getAttribute('aria-expanded') === 'false') {
        await cardToggle.click();
      }
    };

    // Start a chat from the edit form of the content element on the page
    // (uid 1, "Regular Text Element" from `typo3 setup`).
    await page.goto(`${config.baseUrl}/typo3/record/edit?edit[tt_content][1]=edit`);
    await expect(frame.locator('form[name="editform"]')).toBeVisible({ timeout: 15000 });
    await expect(cardToggle).toBeVisible();
    if (await cardToggle.getAttribute('aria-expanded') === 'false') {
      await cardToggle.click();
    }
    // Its headline, as other tests may have changed it in the workspace.
    const elementTitle = await frame.getByRole('textbox', { name: 'Header', exact: true }).inputValue();
    await agentModule.createTask('Recent chat from the content element form');

    // In the list, the entry leads back to that edit form, not into the chat.
    await openPageModule();
    await expect(items.first()).toContainText('Recent chat from the content element form');
    // Next to the page, the entry names the content element it was about.
    await expect(items.first().locator('.hn-agent-recent-chats__meta')).toContainText(`Home › ${elementTitle}`);
    await shot('recent-chat-from-content-element');
    await items.first().locator('.hn-agent-recent-chats__origin').click();
    await expect(frame.locator('form[name="editform"]')).toBeVisible({ timeout: 15000 });
    await expect.poll(() => page.frames().some(
      (f) => f.url().includes('/record/edit') && decodeURIComponent(f.url()).includes('edit[tt_content][1]=edit'),
    )).toBe(true);
    await page.waitForLoadState('networkidle');
    await expect(cardToggle).toBeVisible();
    // ...where the card opens the chat itself.
    await expect(frame.locator('hn-agent-new-task .hn-agent-inline-chat__title'))
      .toHaveText('Recent chat from the content element form', { timeout: 15000 });
    await expect(frame.locator('hn-agent-new-task hn-agent-chat hn-agent-chat-bubble', {
      hasText: 'You said: Recent chat from the content element form',
    })).toBeVisible();
    await shot('origin-content-element-form');
  });
});
