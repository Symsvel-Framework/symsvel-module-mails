# Native mail customization (isolated work)

Status: initial contract, persistence, restricted rendering and global appearance, not released. This branch prepares the replacement of the Mail Custom project described in ADR 0002. The central ADR and native providers will be updated during coordinated integration after the current foundation releases. No changes to Back, Core, dev or main.

## Variable contract

Owning modules retain their identifiers, FR/EN Twig files and exhaustive render argument list (`variables`). `MailTemplate` additionally accepts a nullable list of `MailTemplateVariable` definitions (`customizationVariables`): name, owner-provided BO description translation key, and parts where the variable must appear (`subject`, `html`, `text`). An empty list explicitly opts a variable-free template in; null keeps legacy templates non-editable. Every declared variable must be described exactly once. The render argument contract is unchanged: a variable optional in content remains an expected native renderer argument.

Description keys follow `bo.<module>.<key>` and must be declared in the owner's FR/EN dictionaries. Translation availability must be tested when providers opt in; no placeholder user-facing keys are published in this increment. Native rendering defaults to EN fallback; an explicitly supplied fallback remains supported.

## Remaining scope

- Preserve and qualify overrides during updates.
- Native business conditions remain owner-controlled; templates that cannot be represented safely remain non-editable.
- BO list, translated available/required variables, insertion, preview, reset and test send; native ACLs and transport separation.
- Explicit contextual extension without tenant semantics in Mails; business authorization and isolation. No Auth, GDPR or Brevo regressions.
- Administrative reporting of incompatible overrides through native alerts, in addition to technical logging.
- Four database migrations, automated tests, FR/EN documentation, user crash tests and CI before promotion.

## Persistence (increment 2)

Mails owns the `symsvel_mails_customizations` table, declared in the manifest. Migration `Version20261202072000` uses the DBAL schema collected by Tooling. The composite primary key (template identifier, locale) isolates variants, including BO/App contexts. No dependency on business entities. The `subject`, `html`, `text` columns are nullable. Null inherits the native value; empty strings remain distinct at the storage layer. Three nulls delete the row. Reset is idempotent and does not affect other locales or templates.

The Doctrine repository implements `MailCustomizationRepositoryInterface`. It performs neither content nor permission validation: future write facades must do so before invoking it. No HTTP access is added yet. Increment 3 connects the renderer with mandatory validation; stored content is never executed as Twig. MailsBundle declares ORM mapping without Back changes.

Tests: actual in-memory SQLite migration and persistence, reload after clear, isolation, reset, column/type comparison and SQL compilation for PostgreSQL, MySQL, MariaDB and SQLite. This does not replace migration execution on all four servers or user crash tests. Concurrent administrative writes and content validation must be addressed before exposing the API.

## Restricted rendering (increment 3)

Variables have a `text` kind (default) or `url`. The customization renderer only accepts simple `{{ variable }}` tokens: no filters, conditions, functions, includes or Twig execution. The owner defines required parts. A URL required in HTML only counts inside an anchor with its href equal to the URL token and a visible label; plain display of the URL does not suffice. Plain text and subject do not HTML-escape values; control characters in subjects are rejected.

Editable HTML is a deliberately limited subset: paragraphs, lists, h1-h3 headings, emphasis, blocks, line breaks and links. DOM parses the fragment and the renderer reconstructs only allowed elements and absolute HTTP(S) hrefs, with no other attributes, CSS, images, comments or active content. Values are escaped and never interpreted again. This is not a free-form HTML editor. Header/footer and visual styling are handled separately in increment 4.

`MailCustomizationManager` validates with non-sensitive sample values before storage; callers must enforce ACLs. `RegisteredMailRenderer` revalidates with actual values, selects the effective native locale's override and retains native null parts. On violation, the entire native template is rendered, the override remains stored, and the logger (if configured) receives a code, part, identifier and locale, never content or user data. Storage failures are not suppressed. Templates without explicit opt-in never read the repository.

Violation codes are machine identifiers, not display messages; FR/EN presentation and dictionary tests will accompany the API/BO. Auth and GDPR remain unchanged, especially the conditional GDPR template. Tests cover injection, missing links, escaping, atomic fallback, legacy template isolation and rejection before writes. Provider, alert, email-client HTML and crash-test qualification remains necessary.

## Global appearance (increment 4)

Mails owns a separate locale-keyed `symsvel_mails_appearance` table, declared in the manifest and created by migration `Version20261202081500`. All registered messages share the HTML and text header/footer, HTTPS logo with alternative text, accent and background colors of their effective locale. If that locale has no row, the EN row is used; if neither exists, the message remains strictly unchanged. Reset deletes the locale row and restores this behavior. Colors and logo are configured per locale in this initial contract, without recipient variables. An all-null row is deleted.

`MailAppearanceManager` validates writes; `MailAppearanceRenderer` reuses the restricted HTML validator without variables. Each header or footer requires both formats or neither. The logo must have an absolute HTTPS URL and alternative text; the server makes no network request or download. Mail clients may fetch the external logo: prefer an owned public resource without tracking. Colors are limited to six-digit RGB hex values. Mails generates a fixed table-based layout, without arbitrary CSS. The subject and message content remain intact; plain text includes header/footer and logo alternative text.

Existing full HTML documents (doctype/html/head/body) remain unchanged and produce a log entry rather than nesting two documents. Invalid stored appearance is preserved, the message rendered without decoration and a technical code logged without personal data. This behavior is independent of the template customization opt-in. Contextual and per-template appearance overrides are not connected yet. ACLs, allowed-locale enforcement, BO translations, preview and mail-client testing remain to be qualified.

Tests: actual SQLite migration, mapping, four-platform SQL compilation, isolation/reset, both output formats, EN fallback, no business variables and rejection of active content. Real migration execution on the other databases and user crash tests remain outstanding.
