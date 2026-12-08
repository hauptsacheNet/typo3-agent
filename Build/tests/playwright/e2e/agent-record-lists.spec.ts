import { test, expect } from '../fixtures/setup-fixtures';
import config from '../config';
import type { FrameLocator, Page } from '@playwright/test';

/**
 * The Tasks and Instructions lists use the core record-list building blocks:
 * record icon with context menu, multi-record selection with bulk delete and
 * (instructions only) a hide/unhide toggle.
 */
async function gotoInstructions(page: Page): Promise<void> {
  await page.goto(`${config.baseUrl}/typo3/module/agent/instructions`);
  await page.waitForLoadState('networkidle');
}

async function createInstruction(page: Page, frame: FrameLocator, title: string): Promise<void> {
  await gotoInstructions(page);
  await frame.getByRole('link', { name: /New instruction|Neue Anweisung/ }).first().click();
  const titleField = frame.locator('input[data-formengine-input-name$="[title]"]');
  await expect(titleField).toBeVisible({ timeout: 15000 });
  // FormEngine syncs the hidden title field on key events; fill() skips them.
  await titleField.click();
  await titleField.pressSequentially(title);
  await titleField.press('Tab');
  const body = frame.locator('textarea[data-formengine-input-name$="[instruction]"]');
  await body.fill('E2E instruction body.');
  await body.press('Tab');
  await frame.locator('button[name="_savedok"]').click();
  await expect(frame.locator('h1')).toContainText(title, { timeout: 15000 });
  await frame.locator('.module-docheader .t3js-editform-close').first().click();
  await expect(frame.locator('#recordlist-agent-instructions')).toContainText(title, { timeout: 15000 });
}

function instructionRow(frame: FrameLocator, title: string) {
  return frame.locator('tr[data-table="tx_agent_instruction"]', { hasText: title });
}

test.describe('Agent record lists', () => {
  test('instruction icon opens the core context menu', async ({ agentModule, page, shot }) => {
    const title = `E2E ctx ${Date.now()}`;
    await createInstruction(page, agentModule.frame, title);

    await instructionRow(agentModule.frame, title).locator('[data-contextmenu-trigger]').click();
    // The context menu is rendered in the top frame.
    await expect(page.locator('#contextmenu-root .context-menu-group').first()).toBeVisible({ timeout: 10000 });
    await shot('instruction-context-menu');
  });

  test('hiding an instruction marks it inactive', async ({ agentModule, page, shot }) => {
    const title = `E2E hide ${Date.now()}`;
    await createInstruction(page, agentModule.frame, title);
    const row = instructionRow(agentModule.frame, title);

    await row.locator('a[title="Hide record"]').click();
    await expect(row.locator('.badge', { hasText: /inactive|inaktiv/ })).toBeVisible({ timeout: 15000 });
    await shot('instruction-hidden');

    await row.locator('a[title="Un-hide record"]').click();
    await expect(row.locator('.badge', { hasText: /inactive|inaktiv/ })).toHaveCount(0, { timeout: 15000 });
  });

  test('selected instructions can be deleted in bulk', async ({ agentModule, page, shot }) => {
    const stamp = Date.now();
    const first = `E2E bulk A ${stamp}`;
    const second = `E2E bulk B ${stamp}`;
    await createInstruction(page, agentModule.frame, first);
    await createInstruction(page, agentModule.frame, second);
    const frame = agentModule.frame;

    await instructionRow(frame, first).locator('.t3js-multi-record-selection-check').check();
    await instructionRow(frame, second).locator('.t3js-multi-record-selection-check').check();
    const deleteButton = frame.locator('#recordlist-agent-instructions')
      .locator('xpath=..')
      .locator('button[data-multi-record-selection-action="hn-delete"]');
    await expect(deleteButton).toBeVisible();
    await shot('instructions-selected');

    await deleteButton.click();
    await page.locator('typo3-backend-modal button[name="delete"], .modal button[name="delete"]').first().click();
    await expect(instructionRow(frame, first)).toHaveCount(0, { timeout: 15000 });
    await expect(instructionRow(frame, second)).toHaveCount(0);
  });

  test('tasks can be deleted in bulk', async ({ agentModule, page, shot }) => {
    await agentModule.gotoModule();
    await agentModule.createTask('E2E bulk delete task one');
    await agentModule.gotoModule();
    await agentModule.createTask('E2E bulk delete task two');
    await agentModule.gotoModule();
    const frame = agentModule.frame;
    const rows = frame.locator('#recordlist-agent-tasks-current tr[data-table="tx_agent_task"]');
    const one = rows.filter({ hasText: 'E2E bulk delete task one' });
    const two = rows.filter({ hasText: 'E2E bulk delete task two' });

    await one.locator('.t3js-multi-record-selection-check').check();
    await two.locator('.t3js-multi-record-selection-check').check();
    await shot('tasks-selected');
    await frame.locator('[data-multi-record-selection-identifier="agent-tasks-current"] button[data-multi-record-selection-action="hn-delete"]').click();
    await page.locator('typo3-backend-modal button[name="delete"], .modal button[name="delete"]').first().click();
    await expect(one).toHaveCount(0, { timeout: 15000 });
    await expect(two).toHaveCount(0);
  });
});

