import { test, expect } from '../fixtures/setup-fixtures';
import config from '../config';

/**
 * The "Workspace changes" drawer of a chat lists the records the agent changed
 * in the task's workspace. The fake LLM creates a content element via
 * WriteTable when the prompt contains "E2E-WRITE" and then answers with
 * FAKE-LLM-WRITE-DONE.
 */
test.describe('Workspace changes drawer', () => {
  test('lists the changed record again after the finished chat is reopened', async ({ page, agentModule, shot }) => {
    await agentModule.gotoModule();
    await agentModule.createTask('E2E-WRITE: add a content element.');
    await expect(agentModule.chat().getByText('FAKE-LLM-WRITE-DONE', { exact: false }).first())
      .toBeVisible({ timeout: 30000 });

    // While the agent runs, the drawer reloads on every record change. A
    // reopened chat has to load the list on its own when the page starts.
    const chatUrl = page.frames().find((frame) => frame.url().includes('/typo3/module/agent/'))?.url();
    expect(chatUrl, 'URL of the chat in the content frame').toContain('task=');
    const pageErrors: string[] = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    await page.goto(chatUrl!.replace(/^https?:\/\/[^/]+/, config.baseUrl));

    const drawer = agentModule.frame.locator('#workspace-drawer');
    await expect(drawer.locator('.hn-workspace-drawer__count')).toBeVisible({ timeout: 20000 });
    // One record; the page group row ("/Home/") above it does not count.
    await expect(drawer.locator('.hn-workspace-drawer__count-value')).toHaveText('1');
    await drawer.locator('summary').click();
    await expect(drawer.getByText('E2E workspace change').first()).toBeVisible();
    await shot('reopened-chat-workspace-changes');

    expect(pageErrors).toEqual([]);
  });
});
