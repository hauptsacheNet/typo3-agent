import {html, LitElement, nothing} from 'lit';
import {customElement, property, state} from 'lit/decorators.js';
import {createRef, ref} from 'lit/directives/ref.js';
import {Collapse} from 'bootstrap';
import Persistent from '@typo3/backend/storage/persistent.js';
import type {Attachment} from '@hn/agent/attachment.js';
import '@hn/agent/message-composer.js';

/** Translated label from TYPO3.lang, with `%s` placeholders filled in order. */
function label(key: string, fallback: string, ...args: string[]): string {
  let text = TYPO3?.lang?.[key] ?? fallback;
  for (const arg of args) {
    text = text.replace('%s', arg);
  }
  return text;
}

@customElement('hn-agent-new-task')
export class NewTaskElement extends LitElement {

  // No Shadow DOM — use TYPO3 backend Bootstrap CSS
  override createRenderRoot() {
    return this;
  }

  @property({attribute: 'action-uri'}) actionUri = '';
  @property() table = '';
  @property({type: Number}) uid = 0;
  @property() placeholder = '';
  @property({attribute: 'return-url'}) returnUrl = '';
  @property({attribute: 'workspace-id', type: Number}) workspaceId = 0;
  @property({attribute: 'workspace-title'}) workspaceTitle = '';

  /**
   * Set when the prompt is embedded above another module (Page, List,
   * FormEngine). It then renders as a prominent card with a header that
   * collapses it; the agent module itself keeps the plain composer.
   */
  @property({type: Boolean}) embedded = false;
  /** What the agent works on (page or record title), shown in the card header. */
  @property({attribute: 'context-title'}) contextTitle = '';
  @property({type: Boolean}) collapsed = false;
  /** Backend user setting (uc, dotted notation) the collapsed state is stored in. */
  @property({attribute: 'collapsed-storage-key'}) collapsedStorageKey = '';

  @state() private submitting = false;
  @state() private errorMessage = '';

  private get isLive(): boolean {
    // workspaceId === 0 means Live workspace (or attribute not set at all).
    return this.workspaceId <= 0;
  }

  private async onComposerSubmit(e: CustomEvent<{message: string; attachments: Attachment[]}>): Promise<void> {
    const {message, attachments} = e.detail;
    this.submitting = true;
    this.errorMessage = '';

    const formData = new FormData();
    formData.append('message', message);
    formData.append('table', this.table);
    formData.append('uid', String(this.uid));
    formData.append('return_url', this.returnUrl);
    formData.append('attachments', JSON.stringify(attachments.map(a => ({
      uid: a.uid,
      identifier: a.identifier,
      name: a.name,
    }))));

    try {
      const response = await fetch(this.actionUri, {
        method: 'POST',
        body: formData,
        redirect: 'follow',
      });
      if (!response.ok) {
        this.errorMessage = `Request failed (${response.status})`;
        this.submitting = false;
        return;
      }
      window.location.href = response.url;
    } catch (err) {
      this.errorMessage = (err as Error).message || String(err);
      this.submitting = false;
    }
  }

  private readonly cardBodyRef = createRef<HTMLDivElement>();

  /**
   * Classes of the collapsible card body, fixed at first render. Bootstrap's
   * Collapse owns the `show`/`collapsing` classes from then on, so the
   * template must never write this attribute again.
   */
  private cardBodyClass?: string;

  /**
   * Animated toggle the same way the TYPO3 core does it (module menu):
   * Bootstrap's Collapse, with the state kept in the backend user's settings.
   */
  private toggleCollapsed(): void {
    const body = this.cardBodyRef.value;
    if (!body || body.classList.contains('collapsing')) {
      return;
    }
    const collapse = Collapse.getOrCreateInstance(body, {toggle: false});
    this.collapsed = !this.collapsed;
    if (this.collapsed) {
      collapse.hide();
    } else {
      body.addEventListener('shown.bs.collapse', () => {
        this.querySelector<HTMLTextAreaElement>('hn-agent-message-composer textarea')?.focus();
      }, {once: true});
      collapse.show();
    }
    if (this.collapsedStorageKey) {
      // Fire and forget: a failed save only means the state is not
      // remembered on the next page load.
      Persistent.set(this.collapsedStorageKey, this.collapsed ? '1' : '0')
        .catch((err: unknown) => console.warn('Could not store agent prompt state', err));
    }
  }

  override render() {
    if (!this.actionUri) {
      return nothing;
    }

    const content = this.isLive ? this.renderLiveCallout() : this.renderComposer();
    return this.embedded ? this.renderCard(content) : content;
  }

  private renderCard(content: unknown) {
    const toggleLabel = this.collapsed
      ? label('newTask.card.expand', 'Show AI agent')
      : label('newTask.card.collapse', 'Hide AI agent');

    this.cardBodyClass ??= this.collapsed ? 'collapse' : 'collapse show';

    // The whole header toggles on click; the button (styled like the
    // record list's collapse toggle) carries the state for keyboard and
    // screen reader users, and its click bubbles up to the header.
    return html`
      <section class="hn-agent-card">
        <div class="hn-agent-card__header" @click=${this.toggleCollapsed}>
          <typo3-backend-icon identifier="module-typo3-agent-tasks" size="medium"></typo3-backend-icon>
          <div class="hn-agent-card__heading">
            <div class="hn-agent-card__title">${label('newTask.card.title', 'AI Agent')}</div>
            <div class="hn-agent-card__context">${this.renderContextLine()}</div>
          </div>
          <button type="button"
                  class="btn btn-default btn-sm hn-agent-card__toggle"
                  aria-expanded=${this.collapsed ? 'false' : 'true'}
                  aria-controls="hn-agent-card-body"
                  title=${toggleLabel}
                  aria-label=${toggleLabel}>
            <typo3-backend-icon
                identifier=${this.collapsed ? 'actions-view-list-expand' : 'actions-view-list-collapse'}
                size="small"></typo3-backend-icon>
          </button>
        </div>
        <div id="hn-agent-card-body" class=${this.cardBodyClass} ${ref(this.cardBodyRef)}>
          <div class="hn-agent-card__body">${content}</div>
        </div>
      </section>
    `;
  }

  private renderContextLine(): string {
    const workspace = this.isLive
      ? label('workspace.live', 'Live')
      : this.workspaceTitle;
    if (this.contextTitle === '') {
      return label('workspace.writingTo', 'Writing in workspace: %s', workspace);
    }
    return label('newTask.card.context', 'Works on: %s · Workspace "%s"', this.contextTitle, workspace);
  }

  private renderComposer() {
    return html`
      <div>
        ${this.errorMessage
          ? html`<div class="alert alert-danger">${this.errorMessage}</div>`
          : nothing}
        <hn-agent-message-composer
            ?disabled=${this.submitting}
            placeholder=${this.placeholder}
            field-name="hn-agent-new-task"
            @submit=${this.onComposerSubmit}>
        </hn-agent-message-composer>
      </div>
    `;
  }

  private renderLiveCallout() {
    const text = TYPO3?.lang?.['workspace.callout.selectWorkspace']
      ?? 'Please switch to a workspace before starting a task.';
    return html`
      <div class="callout callout-info">
        <div class="callout-icon"><span class="icon-emphasized">
          <typo3-backend-icon
              identifier="actions-info"
              size="small"/>
        </div>
        <div class="callout-content">
          <div class="callout-body">${text}</div>
        </div>
      </div>
    `;
  }
}
