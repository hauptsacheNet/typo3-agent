import '@hn/agent/new-task-element.js';

interface AgentSettings {
  newTaskUri?: string;
  inlineChatUri?: string;
  pageId?: number;
  table?: string;
  uid?: string;
  placeholder?: string;
  workspaceId?: string;
  workspaceTitle?: string;
  contextTitle?: string;
  collapsed?: boolean;
  collapsedStorageKey?: string;
  recentChats?: unknown[];
  recentChatsUri?: string;
  recentChatsCollapsed?: boolean;
  recentChatsCollapsedStorageKey?: string;
}

// Self-insertion for Page module, List module and FormEngine:
// When loaded via PageRenderer (no server-side HTML element), read TYPO3.settings.Agent
// and create the component programmatically.
function autoInsert(): void {
  const settings: AgentSettings | undefined =
    (TYPO3?.settings as Record<string, unknown>)?.Agent as AgentSettings | undefined;

  if (!settings?.newTaskUri) {
    return;
  }

  // Don't insert if the element already exists in the DOM (Page/List module case)
  if (document.querySelector('hn-agent-new-task')) {
    return;
  }

  const el = document.createElement('hn-agent-new-task');
  el.setAttribute('action-uri', settings.newTaskUri);
  el.setAttribute('inline-chat-uri', settings.inlineChatUri ?? '');
  el.setAttribute('page-id', String(settings.pageId ?? 0));
  el.setAttribute('table', settings.table ?? '');
  el.setAttribute('uid', settings.uid ?? '0');
  el.setAttribute('placeholder', settings.placeholder ?? '');
  el.setAttribute('return-url', window.location.href);
  el.setAttribute('workspace-id', settings.workspaceId ?? '0');
  el.setAttribute('workspace-title', settings.workspaceTitle ?? '');
  // Embedded above a regular module (Page, List, FormEngine): render as a
  // prominent card that the user can collapse.
  el.setAttribute('embedded', '');
  el.setAttribute('context-title', settings.contextTitle ?? '');
  el.setAttribute('collapsed-storage-key', settings.collapsedStorageKey ?? '');
  if (settings.collapsed) {
    el.setAttribute('collapsed', '');
  }
  el.setAttribute('recent-chats', JSON.stringify(settings.recentChats ?? []));
  el.setAttribute('recent-chats-uri', settings.recentChatsUri ?? '');
  el.setAttribute('recent-chats-storage-key', settings.recentChatsCollapsedStorageKey ?? '');
  if (settings.recentChatsCollapsed) {
    el.setAttribute('recent-chats-collapsed', '');
  }

  const target = document.querySelector('.t3js-module-body');
  if (target) {
    target.insertBefore(el, target.firstChild);
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', autoInsert);
} else {
  autoInsert();
}
