import { test, expect } from '../fixtures/setup-fixtures';
import config from '../config';

/**
 * "AI Agent" is a main module with two submodules: Tasks (chat list with page
 * tree) and Instructions (global agent instructions, no page tree).
 */
test.describe('AI Agent module structure', () => {
  test('module menu shows AI Agent with Tasks and Instructions', async ({ agentModule, page, shot }) => {
    await agentModule.gotoModule();

    const menu = page.locator('.modulemenu');
    await expect(menu.locator('[data-modulemenu-identifier="agent"]').first()).toBeVisible();
    await expect(menu.locator('[data-modulemenu-identifier="web_typo3_agent_tasks"]').first()).toBeVisible();
    await expect(menu.locator('[data-modulemenu-identifier="agent_instructions"]').first()).toBeVisible();
    await shot('module-menu');
  });

  test('tasks module no longer lists instructions', async ({ agentModule }) => {
    await agentModule.gotoModule();
    await expect(agentModule.frame.locator('hn-agent-new-task')).toBeVisible();
    await expect(agentModule.frame.locator('#recordlist-agent-instructions')).toHaveCount(0);
  });

  test('instructions module creates and lists an instruction', async ({ agentModule, page, shot }) => {
    await page.goto(`${config.baseUrl}/typo3/module/agent/instructions`);
    await page.waitForLoadState('networkidle');
    const frame = agentModule.frame;
    await expect(frame.locator('h1')).toBeVisible();
    await shot('instructions-module');

    const title = `E2E instruction ${Date.now()}`;
    await frame.getByRole('link', { name: /New instruction|Neue Anweisung/ }).first().click();
    const titleField = frame.locator('input[data-formengine-input-name$="[title]"]');
    await expect(titleField).toBeVisible({ timeout: 15000 });
    // FormEngine syncs the hidden title field on key events; fill() skips them.
    await titleField.click();
    await titleField.pressSequentially(title);
    await titleField.press('Tab');
    // The e2e instance ships without rte_ckeditor, so the body is a textarea.
    const body = frame.locator('textarea[data-formengine-input-name$="[instruction]"]');
    await body.fill('Always answer in a friendly tone.');
    await body.press('Tab');
    await shot('instruction-form');

    await frame.locator('button[name="_savedok"]').click();
    // After the save round-trip the form reloads with the record title.
    await expect(frame.locator('h1')).toContainText(title, { timeout: 15000 });
    await frame.locator('.module-docheader a.t3js-editform-close, .module-docheader button.t3js-editform-close').first().click();

    await expect(frame.locator('#recordlist-agent-instructions')).toContainText(title, { timeout: 15000 });
    await shot('instruction-listed');
  });
});
