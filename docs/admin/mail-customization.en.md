# Email customization (work branch)

The **Emails** screen requires mails.list. Choose a template and content language, inspect available variables and required parts, then disable inheritance to edit a part. Insert variables into the selected field; required links must remain functional. Templates without a customization contract are read-only. Editing requires mails.templates:edit, resetting requires mails.templates:reset.

Global appearance requires mails.appearance:edit to change the header/footer, HTTPS logo and colors. Supply HTML and plain text for each header/footer. Transport remains in Settings. Saving never sends email. This work is not released yet; preview and test send remain to be integrated.

### Action links and buttons

In the HTML body, add a link with its label and URL (or URL variable), then choose regular link or button. Place the cursor inside an existing link to convert it. Buttons automatically use the global accent color with no individual styling controls. Retain required links in the plain-text version.
