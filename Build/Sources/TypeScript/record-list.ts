/**
 * Core record-list building blocks for the agent's own list views (Tasks and
 * Instructions modules):
 *
 *  - record icons open the core context menu (data-contextmenu-trigger)
 *  - row checkboxes are driven by the core multi-record selection
 *  - the "hn-delete" selection action deletes the selected records via the
 *    DataHandler AJAX endpoint after a confirmation modal
 *
 * The bulk delete is our own handler on purpose: the core "delete" selection
 * action is wired differently in TYPO3 13 and 14.
 */
import '@typo3/backend/context-menu.js';
import '@typo3/backend/multi-record-selection.js';
import AjaxDataHandler from '@typo3/backend/ajax-data-handler.js';
import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import Severity from '@typo3/backend/severity.js';

interface BulkDeleteConfig {
  idField?: string;
  tableName?: string;
  returnUrl?: string;
  title?: string;
  content?: string;
  error?: string;
  ok?: string;
  cancel?: string;
}

interface SelectionActionDetail {
  checkboxes: NodeListOf<HTMLInputElement> | HTMLInputElement[];
  configuration: BulkDeleteConfig;
}

function selectedUids(detail: SelectionActionDetail): number[] {
  const idField = detail.configuration.idField || 'uid';
  const uids: number[] = [];
  Array.from(detail.checkboxes).forEach((checkbox) => {
    const element = checkbox.closest<HTMLElement>('[data-multi-record-selection-element]');
    const uid = parseInt(element?.dataset[idField] ?? '', 10);
    if (uid > 0) {
      uids.push(uid);
    }
  });
  return uids;
}

document.addEventListener('multiRecordSelection:action:hn-delete', (event: Event): void => {
  event.preventDefault();
  const detail = (event as CustomEvent<SelectionActionDetail>).detail;
  const config = detail.configuration;
  const table = config.tableName ?? '';
  const uids = selectedUids(detail);
  if (table === '' || uids.length === 0) {
    return;
  }

  const modal = Modal.advanced({
    title: config.title ?? 'Delete',
    content: config.content ?? 'Delete the selected records?',
    severity: Severity.warning,
    buttons: [
      {
        text: config.cancel ?? 'Cancel',
        btnClass: 'btn-default',
        name: 'cancel',
        trigger: (): void => modal.hideModal(),
      },
      {
        text: config.ok ?? 'Delete',
        btnClass: 'btn-warning',
        active: true,
        name: 'delete',
        trigger: async (): Promise<void> => {
          modal.hideModal();
          const commands: Record<number, { delete: number }> = {};
          uids.forEach((uid) => {
            commands[uid] = { delete: 1 };
          });
          try {
            const result = await AjaxDataHandler.process({ cmd: { [table]: commands } });
            if (result.hasErrors) {
              return;
            }
          } catch {
            Notification.error(config.error ?? 'The selected records could not be deleted.');
            return;
          }
          if (config.returnUrl) {
            window.location.href = config.returnUrl;
          } else {
            window.location.reload();
          }
        },
      },
    ],
  });
});
