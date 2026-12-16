import { test, expect } from '../fixtures/setup-fixtures';
import type { Locator, Page } from '@playwright/test';
import path from 'path';
import config from '../config';

/**
 * Screenshots for the README, written to Documentation/Images/ with stable
 * file names. Skipped unless README_SCREENSHOTS=1, so the regular suite does
 * not rewrite the images.
 *
 * Needs the demo content from Build/tests/readme-screenshots-seed.php on a
 * fresh E2E instance. The agent's answers come from the README scenarios in
 * Build/tests/fake-llm-server.php; the tool calls in them are executed for
 * real, so the workspace changes in the screenshots are genuine.
 *
 *   php Build/tests/readme-screenshots-seed.php <sqlite db>   (after the E2E setup)
 *   cd Build && README_SCREENSHOTS=1 npx playwright test readme-screenshots
 *
 * The published images were taken with $GLOBALS['TYPO3_CONF_VARS']['SYS']['sitename']
 * set to "Example Packaging" instead of the E2E default.
 */
const imageDir = '../Documentation/Images';

test.describe('README screenshots', () => {
  test.skip(!process.env.README_SCREENSHOTS, 'Set README_SCREENSHOTS=1 to update the README images.');
  test.describe.configure({ mode: 'serial' });
  test.setTimeout(90000);

  /** Stop animations and blinking carets so repeated runs give the same images. */
  const settle = async (page: Page) => {
    await page.waitForLoadState('networkidle');
    // No hover effects on the element clicked last.
    await page.mouse.move(0, 0);
    // Flash messages such as "File uploaded" would cover the composer.
    await page.locator('typo3-notification-message').evaluateAll((elements) => elements.forEach((element) => element.remove()));
    const css = '*, *::before, *::after { transition: none !important; animation: none !important; caret-color: transparent !important; }';
    await page.addStyleTag({ content: css });
    const frame = page.frame({ name: 'list_frame' }) ?? page.frames().find((f) => f.url().includes('/typo3/module/'));
    if (frame) {
      await frame.addStyleTag({ content: css }).catch(() => undefined);
    }
    await page.waitForTimeout(500);
  };

  /** Open a "1 Tool Call" group and the call inside it, so arguments and result are visible. */
  const expandToolCall = async (group: Locator, toolName: string) => {
    await group.locator('.panel-button').first().click();
    const call = group.locator('.panel-group > .panel', { hasText: toolName }).first();
    await expect(call).toBeVisible();
    await call.locator('.panel-button').click();
    await expect(call.locator('.panel-collapse.show')).toBeVisible();
  };

  test('page module with the agent prompt', async ({ page }) => {
    const frame = page.frameLocator('#typo3-contentIframe');
    await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
    const textarea = frame.locator('hn-agent-new-task textarea');
    const toggle = frame.locator('hn-agent-new-task .hn-agent-card__toggle');
    await expect(toggle).toBeVisible();
    if (await toggle.getAttribute('aria-expanded') === 'false') {
      await toggle.click();
    }
    await expect(textarea).toBeVisible();
    // The seeded content elements are visible below the prompt.
    await expect(frame.getByText('Sustainable packaging for your products').first()).toBeVisible();
    await textarea.fill('Shorten the teaser texts on this page to two sentences each.');
    await settle(page);
    await page.screenshot({ path: `${imageDir}/page-module-prompt.png` });
  });

  test('chat that changed content, with workspace changes', async ({ page, agentModule }) => {
    // Tall enough for the whole conversation plus the opened drawer, wide
    // enough for the workspace changes table next to the page tree.
    await page.setViewportSize({ width: 1680, height: 1660 });
    await agentModule.gotoModule();
    await agentModule.createTask('Shorten the teaser texts on this page to two sentences each.');

    // Final answer of the scenario: all three WriteTable calls ran through.
    await expect(agentModule.chat().getByText('I shortened the teaser texts').first()).toBeVisible({ timeout: 60000 });

    // Show one of the WriteTable calls with its arguments and result.
    await expandToolCall(agentModule.toolCallGroups().nth(1), 'WriteTable');

    // The drawer lists the three content elements the agent changed in the workspace.
    const drawer = agentModule.frame.locator('#workspace-drawer');
    await expect(drawer.locator('.hn-workspace-drawer__count-value')).toHaveText('3', { timeout: 20000 });
    await drawer.locator('summary').click();
    await expect(drawer.getByText('Made to measure').first()).toBeVisible();

    await settle(page);
    await page.screenshot({ path: `${imageDir}/chat-workspace-changes.png` });
  });

  test('chat that reads an attached PDF', async ({ page, agentModule }) => {
    await page.setViewportSize({ width: 1440, height: 1400 });
    await agentModule.gotoModule();

    // Attach the flyer through the composer's upload button, like an editor would.
    const composer = agentModule.composer();
    const chooser = page.waitForEvent('filechooser');
    await composer.locator('.chat-upload-trigger').click();
    await (await chooser).setFiles(path.join(__dirname, '../../fixtures/open-day-flyer.pdf'));
    await expect(composer.locator('hn-agent-attachment-chips').getByText('open-day-flyer', { exact: false }).first())
      .toBeVisible({ timeout: 20000 });

    await agentModule.createTask('Create a text element from the attached flyer.');
    await expect(agentModule.chat().getByText('I created the text element').first()).toBeVisible({ timeout: 60000 });

    // Show the ReadFile call with the text the agent got from the PDF.
    await expandToolCall(agentModule.toolCallGroups().nth(1), 'ReadFile');
    await expect(agentModule.chat().getByText('Free entry, no registration needed').first()).toBeVisible();

    await settle(page);
    await page.screenshot({ path: `${imageDir}/chat-read-pdf.png` });
  });

  test('chat with clickable choices', async ({ page, agentModule }) => {
    await page.setViewportSize({ width: 1440, height: 1000 });
    await agentModule.gotoModule();
    await agentModule.createTask('Suggest three headlines for this page.');

    const choice = agentModule.chat().locator('hn-agent-choice').first();
    await expect(choice).toBeVisible({ timeout: 30000 });
    await expect(choice.locator('.chat-choice-option')).toHaveCount(3);

    await settle(page);
    await page.screenshot({ path: `${imageDir}/chat-choices.png` });
  });

  test('task list of the current page', async ({ page, agentModule }) => {
    await agentModule.gotoModule();
    // The chats from the tests above are listed for the current page.
    await expect(agentModule.frame.getByText('Shorten the teaser texts').first()).toBeVisible();
    await expect(agentModule.frame.getByText('Suggest three headlines').first()).toBeVisible();
    await expect(agentModule.frame.getByText('Create a text element from the attached flyer').first()).toBeVisible();

    await settle(page);
    await page.screenshot({ path: `${imageDir}/task-list.png` });
  });

  test('instructions module', async ({ page }) => {
    const frame = page.frameLocator('#typo3-contentIframe');
    await page.goto(`${config.baseUrl}/typo3/module/agent/instructions`);
    // Both seeded instructions: one for every chat, one loaded on demand.
    await expect(frame.getByText('Tone of voice').first()).toBeVisible({ timeout: 20000 });
    await expect(frame.getByText('News articles').first()).toBeVisible();

    await settle(page);
    await page.screenshot({ path: `${imageDir}/instructions.png` });
  });

  test('workspace module with the changes ready for review', async ({ page }) => {
    // Wide enough for the action buttons of the workspace overview.
    await page.setViewportSize({ width: 1680, height: 900 });
    const frame = page.frameLocator('#typo3-contentIframe');
    await page.goto(`${config.baseUrl}/typo3/module/manage/workspaces?id=1`);
    // The changed and the new content elements wait for review and publishing.
    await expect(frame.getByText('Made to measure').first()).toBeVisible({ timeout: 20000 });
    await settle(page);
    await page.screenshot({ path: `${imageDir}/workspace-review.png` });
  });
});
