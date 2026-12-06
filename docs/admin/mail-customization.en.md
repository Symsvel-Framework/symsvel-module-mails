# Email customization

The **Emails** screen requires mails.list. Choose a template and content language, inspect available variables and required parts, then disable inheritance to edit a part. Insert variables into the selected field; required links must remain functional. Templates without a customization contract are read-only. Editing requires mails.templates:edit, resetting requires mails.templates:reset.

Global appearance requires mails.appearance:edit to change the header/footer, HTTPS logo and colors. Supply HTML and plain text for each header/footer. Transport remains in Settings. Saving never sends email. Preview and test send are implemented in the qualified work, awaiting stable release.

### Action links and buttons

In the HTML body, add a link with its label and URL (or URL variable), then choose regular link or button. Place the cursor inside an existing link to convert it. Buttons automatically use the global accent color with no individual styling controls. Retain required links in the plain-text version.

### Visual editing

The HTML body offers lightweight visual and source modes. Select text to format, or position the cursor to insert a variable or link. Paste retains plain text only; external styles are not imported. Unsupported content remains intact and can be inspected/edited in source mode. The server preview will display the actual button color.

### Preview

Preview displays the current draft, subject and HTML/plain-text versions using fictional data. Nothing is saved or sent. External resources, including the logo, are blocked in the preview to avoid third-party requests. Actual delivery retains them. Fix reported errors before saving.

### Test send

After preview, mails.test:send lets you send a test email to your own verified BO address using the configured transport. Confirm the action; the subject is prefixed [TEST]. No arbitrary recipient or draft persistence. Three attempts per minute per account; check your inbox after acceptance. The native Auth/Admins provider checks that the account is active and its email verified.

### Concurrent changes

If another administrator saved or reset the same content after you opened it, your save is rejected and your draft remains visible. Copy useful changes, reload the template or appearance, then apply them to the latest version. No forced overwrite or automatic merge.

### Network interruption

If a save or reset is accepted but reloading fails, BO keeps the displayed content read-only and distinguishes write confirmation from the network error. Refresh to recover permissions and the new revision before further edits.

### App permissions

Two parameters are declared in the Mails Settings group: enable email customization in the App and allow custom email transport. Both default to disabled. Without App customization, individual transport is never allowed. With customization but no individual transport, accounts will use the platform transport. The Emails profile tab appears for active verified accounts with at least one authorized business template or when both switches enable individual transport.

For individual sender addresses on the global transport, enter authorized domains in Settings > Mails (transport:domain, comma-separated). Only authorize domains actually configured with your provider. An empty list blocks individual From addresses without blocking other customization. App feature qualification is ongoing.

### Individual App transport (qualification in progress)

When both switches are enabled, Transport allows saving authenticated SMTP (465/TLS or 587/STARTTLS), testing it using the verified individual From and explicitly activating the result. The test goes to the verified login mailbox. Changing configuration or sender requires requalification; a selected transport that becomes invalid blocks sending instead of silently switching transports. Disabling individual transport in BO enforces the platform path with its sender authorization, preserving preferences. System emails remain on the native path. Before production, HTTPS, APP_DEBUG=0, exclusion of sensitive bodies from logging, execution time limits and outbound network filtering are mandatory. This feature remains under qualification, not released.

App template and appearance customization remains limited to accounts with at least one authorized business template. With both switches enabled, Sender and Transport remain available independently of the catalogue. Revoking permission blocks the corresponding operations without erasing preferences. BO test sending now delegates to the native Admins identity through Auth: active account, verified email and completed invitation. All six Auth templates are editable in BO; conditional GDPR inactivity text remains native.

Individual SMTP additionally requires deployment authorization: SYMSVEL_APP_SMTP_DESTINATIONS contains approved server:port pairs separated by commas. An empty or invalid list denies all individual delivery. Example smtp.example.com:587. The developer configures the list in the backend environment and reloads the runtime. Existing platform transports are unaffected. The platform must also enforce outbound connection and overall request duration limits.

### Pre-release qualification

On Choralys --dev check BO save/reset, actual Auth delivery, authorized App business template, verified sender, SMTP test then activation, BO disable, permission loss and GDPR erasure. Without an eligible business module, the App tab shows only Sender and Transport when both switches are enabled; otherwise it stays absent. Never install a CI fixture in production.


### Customization alerts

An incompatible global override appears in BO alerts for accounts authorized to view Emails. Open Emails, select the indicated template and language or appearance, then repair or reset according to your permissions. The alert disappears after correction and native refresh. Content is never automatically deleted; runtime-value-dependent errors remain in technical logs.

### Individual SMTP operating conditions

Do not enable individual transport until the developer and host have completed [network, duration and security qualification](../dev/guides/mail-customization.en.md#individual-smtp-operating-qualification-2026-12-03). The 8-second socket timeout is not a maximum delivery duration. Without these guarantees, keep individual transport disabled and its allowlist empty. App customization and platform transport do not require individual activation. Verify receipt of an accepted test in your mailbox; do not automatically retry after an interruption.


**Environment:** Mailpit, MailHog, smtp4dev and sandbox Mailtrap are offered only in `APP_ENV=dev`. In production, choose SMTP or an installed real provider. An old test value is rejected during delivery until corrected, without automatic fallback. The individual App catalogue follows this rule in the current workstream (integration still to be qualified).


In the App profile, the project transport is inherited by default. Choose a provider offered by the server, save parameters, test and explicitly activate. Deactivate preserves individual configuration; Restore defaults deletes it. Dev test transports reuse project services without requesting network parameters. Individual Brevo is available on dev with the compatible Brevo module. Automated qualification is green; user CT and actual delivery remain required before release.
