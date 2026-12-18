import { test, expect } from '../fixtures/setup-fixtures';
import config from '../config';

/**
 * The agent prompt embedded above the Page module, List module and FormEngine
 * renders as a prominent card that each backend user can collapse. The state
 * is stored in the user's settings (uc), so it survives reloads and applies
 * to every module.
 */
test.describe('Agent Prompt Card', () => {
  test('page module shows the prompt card and remembers when it is collapsed', async ({ page, shot }) => {
    const frame = page.frameLocator('#typo3-contentIframe');
    const header = frame.locator('hn-agent-new-task .hn-agent-card__header');
    const toggle = frame.locator('hn-agent-new-task .hn-agent-card__toggle');
    const textarea = frame.locator('hn-agent-new-task textarea');

    const openPageModule = async () => {
      await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
      await page.waitForLoadState('networkidle');
      await expect(header).toBeVisible();
    };

    // Toggle the card and wait until the new state is stored in the user settings.
    const toggleAndStore = async (via: 'header' | 'button' = 'header') => {
      const stored = page.waitForResponse(
        (response) => response.url().includes('/usersettings/process') && response.request().method() === 'POST',
      );
      await (via === 'button' ? toggle : header).click();
      expect((await stored).ok()).toBe(true);
    };

    await openPageModule();
    // Start expanded, regardless of what an earlier run left in the user settings.
    if (await toggle.getAttribute('aria-expanded') === 'false') {
      await toggleAndStore();
    }
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(textarea).toBeVisible();
    await expect(header).toContainText('Home');
    await shot('expanded');

    await toggleAndStore();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(textarea).toBeHidden();

    await openPageModule();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(textarea).toBeHidden();
    await shot('collapsed-after-reload');

    // The records (list) module shares the same state. Opened through the
    // module menu, which keeps page 1: TYPO3 14 calls it "records"
    // (/module/content/records), TYPO3 13 "web_list" (/module/web/list), and
    // neither version resolves the other's path.
    await page.locator('[data-modulemenu-identifier="records"], [data-modulemenu-identifier="web_list"]').click();
    await page.waitForURL(/\/module\/(content\/records|web\/list)/);
    await page.waitForLoadState('networkidle');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');

    // The toggle button works as well, and expanding focuses the prompt.
    await toggleAndStore('button');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(textarea).toBeFocused();
  });
});
