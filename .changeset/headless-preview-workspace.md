---
"@drupal-canvas/headless": minor
---

Preview a page in a named workspace now renders the workspace draft instead of the published content. The draft session records the workspace from the signed preview assertion, and `fetchPage` reports the workspace the content API rendered (`page.renderedWorkspace`). When the editor lost view access to the workspace or it was deleted, Drupal answers `403 (Forbidden)` and `fetchPage` returns `null`. `page.workspaceMismatch` flags a response Drupal rendered without the session's workspace, so the editor can be told.

- Requires a Canvas module version that activates the preview workspace for the content API. Older versions render published content as before.
- JSON:API requests from the preview session, through the proxy or the draft client, still run outside the workspace.
