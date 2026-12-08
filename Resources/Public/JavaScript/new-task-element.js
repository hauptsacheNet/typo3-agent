var __defProp = Object.defineProperty;
var __getOwnPropDesc = Object.getOwnPropertyDescriptor;
var __decorateClass = (decorators, target, key, kind) => {
  var result = kind > 1 ? void 0 : kind ? __getOwnPropDesc(target, key) : target;
  for (var i = decorators.length - 1, decorator; i >= 0; i--)
    if (decorator = decorators[i])
      result = (kind ? decorator(target, key, result) : decorator(result)) || result;
  if (kind && result) __defProp(target, key, result);
  return result;
};
import { html, LitElement, nothing } from "lit";
import { customElement, property, state } from "lit/decorators.js";
import { createRef, ref } from "lit/directives/ref.js";
import { Collapse } from "bootstrap";
import Persistent from "@typo3/backend/storage/persistent.js";
import "@hn/agent/message-composer.js";
function label(key, fallback, ...args) {
  let text = TYPO3?.lang?.[key] ?? fallback;
  for (const arg of args) {
    text = text.replace("%s", arg);
  }
  return text;
}
const RECENT_CHATS_LIMIT = 20;
const RECENT_CHATS_PAGE_SIZE = 3;
const STATUS_BADGES = {
  0: ["badge-warning", "status.pending"],
  1: ["badge-info", "status.inProgress"],
  2: ["badge-success", "status.ended"],
  3: ["badge-danger", "status.failed"],
  4: ["badge-secondary", "status.cancelled"]
};
let NewTaskElement = class extends LitElement {
  constructor() {
    super(...arguments);
    this.actionUri = "";
    this.table = "";
    this.uid = 0;
    this.placeholder = "";
    this.returnUrl = "";
    this.workspaceId = 0;
    this.workspaceTitle = "";
    this.embedded = false;
    this.contextTitle = "";
    this.collapsed = false;
    this.collapsedStorageKey = "";
    this.recentChats = [];
    this.recentChatsCollapsed = false;
    this.recentChatsStorageKey = "";
    this.submitting = false;
    this.errorMessage = "";
    this.recentChatsVisible = RECENT_CHATS_PAGE_SIZE;
    this.cardBodyRef = createRef();
  }
  // No Shadow DOM — use TYPO3 backend Bootstrap CSS
  createRenderRoot() {
    return this;
  }
  get isLive() {
    return this.workspaceId <= 0;
  }
  async onComposerSubmit(e) {
    const { message, attachments } = e.detail;
    this.submitting = true;
    this.errorMessage = "";
    const formData = new FormData();
    formData.append("message", message);
    formData.append("table", this.table);
    formData.append("uid", String(this.uid));
    formData.append("return_url", this.returnUrl);
    formData.append("attachments", JSON.stringify(attachments.map((a) => ({
      uid: a.uid,
      identifier: a.identifier,
      name: a.name
    }))));
    try {
      const response = await fetch(this.actionUri, {
        method: "POST",
        body: formData,
        redirect: "follow"
      });
      if (!response.ok) {
        this.errorMessage = `Request failed (${response.status})`;
        this.submitting = false;
        return;
      }
      window.location.href = response.url;
    } catch (err) {
      this.errorMessage = err.message || String(err);
      this.submitting = false;
    }
  }
  /**
   * Animated toggle the same way the TYPO3 core does it (module menu):
   * Bootstrap's Collapse, with the state kept in the backend user's settings.
   */
  toggleCollapsed() {
    const body = this.cardBodyRef.value;
    if (!body || body.classList.contains("collapsing")) {
      return;
    }
    const collapse = Collapse.getOrCreateInstance(body, { toggle: false });
    this.collapsed = !this.collapsed;
    if (this.collapsed) {
      collapse.hide();
    } else {
      body.addEventListener("shown.bs.collapse", () => {
        this.querySelector("hn-agent-message-composer textarea")?.focus();
      }, { once: true });
      collapse.show();
    }
    if (this.collapsedStorageKey) {
      Persistent.set(this.collapsedStorageKey, this.collapsed ? "1" : "0").catch((err) => console.warn("Could not store agent prompt state", err));
    }
  }
  render() {
    if (!this.actionUri) {
      return nothing;
    }
    const content = this.isLive ? this.renderLiveCallout() : this.renderComposer();
    return this.embedded ? this.renderCard(content) : content;
  }
  renderCard(content) {
    const toggleLabel = this.collapsed ? label("newTask.card.expand", "Show AI agent") : label("newTask.card.collapse", "Hide AI agent");
    this.cardBodyClass ??= this.collapsed ? "collapse" : "collapse show";
    return html`
      <section class="hn-agent-card">
        <div class="hn-agent-card__header" @click=${this.toggleCollapsed}>
          <typo3-backend-icon identifier="module-typo3-agent-tasks" size="medium"></typo3-backend-icon>
          <div class="hn-agent-card__heading">
            <div class="hn-agent-card__title">${label("newTask.card.title", "AI Agent")}</div>
            <div class="hn-agent-card__context">${this.renderContextLine()}</div>
          </div>
          <button type="button"
                  class="btn btn-default btn-sm hn-agent-card__toggle"
                  aria-expanded=${this.collapsed ? "false" : "true"}
                  aria-controls="hn-agent-card-body"
                  title=${toggleLabel}
                  aria-label=${toggleLabel}>
            <typo3-backend-icon
                identifier=${this.collapsed ? "actions-view-list-expand" : "actions-view-list-collapse"}
                size="small"></typo3-backend-icon>
          </button>
        </div>
        <div id="hn-agent-card-body" class=${this.cardBodyClass} ${ref(this.cardBodyRef)}>
          <div class="hn-agent-card__body">${content}${this.renderRecentChats()}</div>
        </div>
      </section>
    `;
  }
  renderContextLine() {
    const workspace = this.isLive ? label("workspace.live", "Live") : this.workspaceTitle;
    if (this.contextTitle === "") {
      return label("workspace.writingTo", "Writing in workspace: %s", workspace);
    }
    return label("newTask.card.context", 'Works on: %s \xB7 Workspace "%s"', this.contextTitle, workspace);
  }
  toggleRecentChats() {
    this.recentChatsCollapsed = !this.recentChatsCollapsed;
    if (this.recentChatsStorageKey) {
      Persistent.set(this.recentChatsStorageKey, this.recentChatsCollapsed ? "1" : "0").catch((err) => console.warn("Could not store recent chats state", err));
    }
  }
  renderRecentChats() {
    const chats = (Array.isArray(this.recentChats) ? this.recentChats : []).slice(0, RECENT_CHATS_LIMIT);
    if (chats.length === 0) {
      return nothing;
    }
    const dateFormat = new Intl.DateTimeFormat(document.documentElement.lang || void 0, {
      dateStyle: "short",
      timeStyle: "short"
    });
    const remaining = chats.length - this.recentChatsVisible;
    return html`
      <div class="hn-agent-recent-chats">
        <button type="button"
            class="btn btn-link hn-agent-recent-chats__toggle"
            aria-expanded=${this.recentChatsCollapsed ? "false" : "true"}
            @click=${this.toggleRecentChats}>
          <typo3-backend-icon
              identifier=${this.recentChatsCollapsed ? "actions-chevron-end" : "actions-chevron-down"}
              size="small"></typo3-backend-icon>
          ${label("newTask.recentChats", "Recent chats")}
          <span class="badge">${chats.length}</span>
        </button>
        ${this.recentChatsCollapsed ? nothing : html`
          <div class="list-group hn-agent-recent-chats__list">
            ${chats.slice(0, this.recentChatsVisible).map((chat) => {
      const [badgeClass, labelKey] = STATUS_BADGES[chat.status] ?? ["badge-secondary", ""];
      const openChat = label("newTask.openChat", "Open chat");
      return html`
                <div class="list-group-item list-group-item-action hn-agent-recent-chats__item">
                  <a class="hn-agent-recent-chats__origin" href=${chat.originUri}>
                    <span class="hn-agent-recent-chats__title">${chat.title}</span>
                    <span class="hn-agent-recent-chats__meta">
                      ${chat.pageTitle}${chat.recordTitle ? html` › <span title=${chat.recordType}>${chat.recordTitle}</span>` : nothing}
                      · ${dateFormat.format(new Date(chat.tstamp * 1e3))}
                    </span>
                  </a>
                  ${labelKey !== "" ? html`<span class="badge ${badgeClass}">${label(labelKey, "")}</span>` : nothing}
                  <a class="btn btn-default btn-sm hn-agent-recent-chats__chat"
                      href=${chat.chatUri} title=${openChat} aria-label=${openChat}>
                    <typo3-backend-icon identifier="module-typo3-agent-tasks" size="small"></typo3-backend-icon>
                  </a>
                </div>
              `;
    })}
          </div>
          ${remaining > 0 ? html`
            <button type="button"
                class="btn btn-default btn-sm hn-agent-recent-chats__more"
                @click=${() => {
      this.recentChatsVisible = Math.min(this.recentChatsVisible + RECENT_CHATS_PAGE_SIZE, RECENT_CHATS_LIMIT);
    }}>
              ${label("newTask.showMore", "Show more")} (${remaining})
            </button>
          ` : nothing}
        `}
      </div>
    `;
  }
  renderComposer() {
    return html`
      <div>
        ${this.errorMessage ? html`<div class="alert alert-danger">${this.errorMessage}</div>` : nothing}
        <hn-agent-message-composer
            ?disabled=${this.submitting}
            placeholder=${this.placeholder}
            field-name="hn-agent-new-task"
            @submit=${this.onComposerSubmit}>
        </hn-agent-message-composer>
      </div>
    `;
  }
  renderLiveCallout() {
    const text = TYPO3?.lang?.["workspace.callout.selectWorkspace"] ?? "Please switch to a workspace before starting a task.";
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
};
__decorateClass([
  property({ attribute: "action-uri" })
], NewTaskElement.prototype, "actionUri", 2);
__decorateClass([
  property()
], NewTaskElement.prototype, "table", 2);
__decorateClass([
  property({ type: Number })
], NewTaskElement.prototype, "uid", 2);
__decorateClass([
  property()
], NewTaskElement.prototype, "placeholder", 2);
__decorateClass([
  property({ attribute: "return-url" })
], NewTaskElement.prototype, "returnUrl", 2);
__decorateClass([
  property({ attribute: "workspace-id", type: Number })
], NewTaskElement.prototype, "workspaceId", 2);
__decorateClass([
  property({ attribute: "workspace-title" })
], NewTaskElement.prototype, "workspaceTitle", 2);
__decorateClass([
  property({ type: Boolean })
], NewTaskElement.prototype, "embedded", 2);
__decorateClass([
  property({ attribute: "context-title" })
], NewTaskElement.prototype, "contextTitle", 2);
__decorateClass([
  property({ type: Boolean })
], NewTaskElement.prototype, "collapsed", 2);
__decorateClass([
  property({ attribute: "collapsed-storage-key" })
], NewTaskElement.prototype, "collapsedStorageKey", 2);
__decorateClass([
  property({ attribute: "recent-chats", type: Array })
], NewTaskElement.prototype, "recentChats", 2);
__decorateClass([
  property({ attribute: "recent-chats-collapsed", type: Boolean })
], NewTaskElement.prototype, "recentChatsCollapsed", 2);
__decorateClass([
  property({ attribute: "recent-chats-storage-key" })
], NewTaskElement.prototype, "recentChatsStorageKey", 2);
__decorateClass([
  state()
], NewTaskElement.prototype, "submitting", 2);
__decorateClass([
  state()
], NewTaskElement.prototype, "errorMessage", 2);
__decorateClass([
  state()
], NewTaskElement.prototype, "recentChatsVisible", 2);
NewTaskElement = __decorateClass([
  customElement("hn-agent-new-task")
], NewTaskElement);
export {
  NewTaskElement
};
//# sourceMappingURL=new-task-element.js.map
