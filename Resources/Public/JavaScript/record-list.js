import "@typo3/backend/context-menu.js";
import "@typo3/backend/multi-record-selection.js";
import AjaxDataHandler from "@typo3/backend/ajax-data-handler.js";
import Modal from "@typo3/backend/modal.js";
import Notification from "@typo3/backend/notification.js";
import Severity from "@typo3/backend/severity.js";
function selectedUids(detail) {
  const idField = detail.configuration.idField || "uid";
  const uids = [];
  Array.from(detail.checkboxes).forEach((checkbox) => {
    const element = checkbox.closest("[data-multi-record-selection-element]");
    const uid = parseInt(element?.dataset[idField] ?? "", 10);
    if (uid > 0) {
      uids.push(uid);
    }
  });
  return uids;
}
document.addEventListener("multiRecordSelection:action:hn-delete", (event) => {
  event.preventDefault();
  const detail = event.detail;
  const config = detail.configuration;
  const table = config.tableName ?? "";
  const uids = selectedUids(detail);
  if (table === "" || uids.length === 0) {
    return;
  }
  const modal = Modal.advanced({
    title: config.title ?? "Delete",
    content: config.content ?? "Delete the selected records?",
    severity: Severity.warning,
    buttons: [
      {
        text: config.cancel ?? "Cancel",
        btnClass: "btn-default",
        name: "cancel",
        trigger: () => modal.hideModal()
      },
      {
        text: config.ok ?? "Delete",
        btnClass: "btn-warning",
        active: true,
        name: "delete",
        trigger: async () => {
          modal.hideModal();
          const commands = {};
          uids.forEach((uid) => {
            commands[uid] = { delete: 1 };
          });
          try {
            const result = await AjaxDataHandler.process({ cmd: { [table]: commands } });
            if (result.hasErrors) {
              return;
            }
          } catch {
            Notification.error(config.error ?? "The selected records could not be deleted.");
            return;
          }
          if (config.returnUrl) {
            window.location.href = config.returnUrl;
          } else {
            window.location.reload();
          }
        }
      }
    ]
  });
});
//# sourceMappingURL=record-list.js.map
