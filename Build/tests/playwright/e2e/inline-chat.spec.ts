import { test, expect, expectChatScrolledToEnd } from '../fixtures/setup-fixtures';
import type { FrameLocator, Page } from '@playwright/test';
import config from '../config';

/**
 * A chat started in the prompt card above the Page module, List module or
 * FormEngine runs in place in the card (Build/Sources/TypeScript/new-task-element.ts):
 * the user stays on the page. After a turn that changed content a notice
 * offers to reload the module, and the card reopens the chat after the
 * reload; with unsaved input in FormEngine the notice warns about it.
 */

const contentFrame = (page: Page): FrameLocator => page.frameLocator('#typo3-contentIframe');

/** Expand the card if an earlier run left it collapsed. */
async function expandCard(page: Page): Promise<void> {
  const toggle = contentFrame(page).locator('hn-agent-new-task .hn-agent-card__toggle');
  await expect(toggle).toBeVisible({ timeout: 15000 });
  if (await toggle.getAttribute('aria-expanded') === 'false') {
    await toggle.click();
  }
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
}

async function openPageModule(page: Page): Promise<void> {
  await page.goto(`${config.baseUrl}/typo3/module/web/layout?id=1`);
  await page.waitForLoadState('networkidle');
  await expandCard(page);
}

/** Marks the module document; a reload of the module drops the mark. */
async function markModuleDocument(page: Page): Promise<void> {
  await contentFrame(page).locator('body').evaluate((body) => {
    body.dataset.e2eNotReloaded = '1';
  });
}

async function startChatInCard(page: Page, prompt: string): Promise<void> {
  const composer = contentFrame(page).locator('hn-agent-new-task > section hn-agent-message-composer').first();
  const textarea = composer.locator('textarea');
  await expect(textarea).toBeVisible();
  await textarea.fill(prompt);
  await composer.locator('button[type="submit"]').click();
}

test.describe('Chat in the prompt card', () => {
  test('a new chat runs in the card and the user stays on the page', async ({ page, shot }) => {
    const frame = contentFrame(page);
    const card = frame.locator('hn-agent-new-task');

    await openPageModule(page);
    await markModuleDocument(page);
    await startChatInCard(page, 'Inline chat without changes');

    const reply = card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'FAKE-LLM-REPLY' });
    await expect(reply).toBeVisible({ timeout: 20000 });
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'Inline chat without changes' }).first())
      .toBeVisible();
    // Still the page module, not reloaded: the agent changed nothing.
    expect(page.frames().some((f) => f.url().includes('/module/web/layout'))).toBe(true);
    await expect(frame.locator('body[data-e2e-not-reloaded]')).toHaveCount(1);
    await expect(card.locator('.hn-agent-inline-chat__title')).toHaveText('Inline chat without changes');
    await expect(card.getByRole('link', { name: 'Open in chat module' }))
      .toHaveAttribute('href', /typo3-agent-tasks/);
    // The chat open in the card is not listed among the recent chats...
    const listToggle = card.locator('.hn-agent-recent-chats__toggle');
    if (await listToggle.getAttribute('aria-expanded') === 'false') {
      await listToggle.click();
    }
    const recentItems = card.locator('.hn-agent-recent-chats__item');
    await expect(recentItems.first()).toBeVisible();
    await expect(recentItems.filter({ hasText: 'Inline chat without changes' })).toHaveCount(0);
    await shot('chat-in-page-module');

    // "New chat" brings the composer back.
    await card.getByRole('button', { name: 'New chat' }).click();
    await expect(card.locator('hn-agent-chat')).toHaveCount(0);
    await expect(card.locator('hn-agent-message-composer textarea')).toBeFocused();
    // ...and then it heads the list (refreshed without a reload), with its final status.
    await expect(recentItems.first()).toContainText('Inline chat without changes');
    await expect(recentItems.first().locator('.badge')).toHaveText('Ended');

    // ...and the closed chat does not come back on the next visit.
    await openPageModule(page);
    await expect(card.locator('hn-agent-message-composer textarea')).toBeVisible();
    await expect(card.locator('hn-agent-chat')).toHaveCount(0);
  });

  test('after the agent changed content the user can reload the page and the chat reopens', async ({ page, shot }) => {
    const frame = contentFrame(page);
    const card = frame.locator('hn-agent-new-task');
    const headline = `Inline headline ${Date.now()}`;

    await openPageModule(page);
    await markModuleDocument(page);
    await startChatInCard(page, `Change the headline E2E-WRITE "${headline}"`);

    // Nothing reloads on its own: a notice offers it.
    const notice = card.locator('.hn-agent-inline-chat__notice');
    await expect(notice).toBeVisible({ timeout: 20000 });
    await expect(notice).toContainText('The agent changed content');
    await expect(notice).not.toContainText('unsaved');
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'FAKE-LLM-WRITE-DONE' })).toBeVisible();
    await expect(frame.locator('body[data-e2e-not-reloaded]')).toHaveCount(1);
    await shot('reload-notice-in-page-module');

    // Reloading shows the agent's change...
    await notice.getByRole('button', { name: 'Reload view' }).click();
    await expect(frame.locator('body[data-e2e-not-reloaded]')).toHaveCount(0, { timeout: 15000 });
    await expect(frame.locator('.t3js-module-body > :not(hn-agent-new-task)').getByText(headline).first())
      .toBeVisible({ timeout: 15000 });
    // ...and the card reopened the chat with its whole conversation, without the notice.
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'FAKE-LLM-WRITE-DONE' }))
      .toBeVisible({ timeout: 15000 });
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: headline }).first()).toBeVisible();
    await expect(card.locator('.hn-agent-inline-chat__notice')).toHaveCount(0);
    // The reopened chat shows its end.
    await expectChatScrolledToEnd(card.locator('hn-agent-chat'));
    await shot('page-module-reloaded-with-chat');

    // Follow-up messages go on in the card.
    const followUp = card.locator('hn-agent-chat hn-agent-message-composer');
    await expect(followUp.locator('textarea')).toBeEnabled();
    await followUp.locator('textarea').fill('Thanks, that is all');
    await followUp.locator('button[type="submit"]').click();
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'You said: Thanks, that is all' }))
      .toBeVisible({ timeout: 20000 });

    // Another module (different context) starts with an empty card.
    await page.goto(`${config.baseUrl}/typo3/module/content/records?id=1`);
    await page.waitForLoadState('networkidle');
    await expandCard(page);
    await expect(card.locator('hn-agent-chat')).toHaveCount(0);
    await expect(card.locator('hn-agent-message-composer textarea')).toBeVisible();
  });

  test('with unsaved input in the edit form the notice warns before the reload', async ({ page, shot }) => {
    const frame = contentFrame(page);
    const card = frame.locator('hn-agent-new-task');
    const headline = `Form headline ${Date.now()}`;

    await page.goto(`${config.baseUrl}/typo3/record/edit?edit[tt_content][1]=edit`);
    await expect(frame.locator('form[name="editform"]')).toBeVisible({ timeout: 15000 });
    await page.waitForLoadState('networkidle');
    await expandCard(page);

    // Unsaved input in the form.
    const subheader = frame.getByRole('textbox', { name: 'Subheader', exact: true });
    await subheader.fill('Unsaved subheader');
    await subheader.press('Tab');
    await expect(frame.locator('form[name="editform"] .has-change').first()).toBeAttached();

    await markModuleDocument(page);
    await startChatInCard(page, `Change the headline E2E-WRITE "${headline}"`);

    const notice = card.locator('.hn-agent-inline-chat__notice');
    await expect(notice).toBeVisible({ timeout: 20000 });
    await expect(notice).toContainText('unsaved changes in the form will be lost');
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'FAKE-LLM-WRITE-DONE' })).toBeVisible();
    // Not reloaded: the input is still there.
    await expect(frame.locator('body[data-e2e-not-reloaded]')).toHaveCount(1);
    await expect(subheader).toHaveValue('Unsaved subheader');
    await shot('notice-with-unsaved-input');

    await notice.getByRole('button', { name: 'Reload view' }).click();
    await expect(frame.locator('body[data-e2e-not-reloaded]')).toHaveCount(0, { timeout: 15000 });
    await expect(frame.getByRole('textbox', { name: 'Header', exact: true })).toHaveValue(headline, { timeout: 15000 });
    await expect(card.locator('hn-agent-chat hn-agent-chat-bubble', { hasText: 'FAKE-LLM-WRITE-DONE' }))
      .toBeVisible({ timeout: 15000 });
    await expect(card.locator('.hn-agent-inline-chat__notice')).toHaveCount(0);
    await shot('form-reloaded-with-chat');
  });
});
