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
    const textarea = frame.locator('hn-agent-new-task textarea');

    const openPageModule = async () => {
      await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
      await page.waitForLoadState('networkidle');
      await expect(header).toBeVisible();
    };

    // Toggle the card and wait until the new state is stored in the user settings.
    const toggleAndStore = async () => {
      const stored = page.waitForResponse(
        (response) => response.url().includes('/usersettings/process') && response.request().method() === 'POST',
      );
      await header.click();
      expect((await stored).ok()).toBe(true);
    };

    await openPageModule();
    // Start expanded, regardless of what an earlier run left in the user settings.
    if (await header.getAttribute('aria-expanded') === 'false') {
      await toggleAndStore();
    }
    await expect(header).toHaveAttribute('aria-expanded', 'true');
    await expect(textarea).toBeVisible();
    await expect(header).toContainText('Home');
    await shot('expanded');

    await toggleAndStore();
    await expect(header).toHaveAttribute('aria-expanded', 'false');
    await expect(textarea).toBeHidden();

    await openPageModule();
    await expect(header).toHaveAttribute('aria-expanded', 'false');
    await expect(textarea).toBeHidden();
    await shot('collapsed-after-reload');

    // The records (list) module shares the same state.
    await page.goto(`${config.baseUrl}/typo3/module/content/records?id=1`);
    await page.waitForLoadState('networkidle');
    await expect(header).toHaveAttribute('aria-expanded', 'false');

    // Expanding focuses the prompt right away.
    await toggleAndStore();
    await expect(header).toHaveAttribute('aria-expanded', 'true');
    await expect(textarea).toBeFocused();
  });
});
