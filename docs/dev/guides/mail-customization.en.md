# Native mail customization (isolated work)

Status: initial contract, persistence, restricted rendering, global appearance, BO API and editor, not released. This branch prepares the replacement of the Mail Custom project described in ADR 0002. The central ADR and native providers will be updated during coordinated integration after the current foundation releases. No changes to Back, Core, dev or main.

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

The Doctrine repository implements `MailCustomizationRepositoryInterface`. It performs neither content nor permission validation: future write facades must do so before invoking it. Increment 5 adds authenticated HTTP access. Increment 3 connects the renderer with mandatory validation; stored content is never executed as Twig. MailsBundle declares ORM mapping without Back changes.

Tests: actual in-memory SQLite migration and persistence, reload after clear, isolation, reset, column/type comparison and SQL compilation for PostgreSQL, MySQL, MariaDB and SQLite. This does not replace migration execution on all four servers or user crash tests. Concurrent administrative writes remain to be qualified before BO integration.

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

## BO API and ACLs (increment 5)

Mails declares `/apibo/mails/templates`, `/apibo/mails/templates/{id}/{locale}` and `/apibo/mails/appearance/{locale}` as controller services. GET lists and reads; PUT replaces the full expected field set (strict JSON, string/null values, bounded size); DELETE resets. No caching, transport configuration or real runtime variable values are exposed. Detail reads expose registered native template sources, metadata and overrides, including incompatibility codes. The catalogue returns effective permissions and template locales; appearance accepts FR/EN and registry-declared locales, not arbitrary languages. Intersecting these with Languages active/pre-open locales remains to be integrated.

ACLs is an explicit runtime dependency. Every route invokes BoAccessGate before reads or writes. Functional permissions are `mails.list`, `mails.appearance:edit`, `mails.templates:edit`, `mails.templates:reset` (colons follow native action grammar). ROLE_DEV and other roles use native resolution exclusively. PUT cannot clear an existing part without reset permission. Appearance has its own edit/reset permission. No endpoint sends email; test-send permission will accompany its endpoint.

Native FR/EN BO dictionaries contain permission and error keys, checked by PHPUnit. The current ACL catalogue stores one persisted label and does not resolve translation keys: the provider declares stable `bo.mails.permissions.*` keys. Connecting these to ACL presentation while respecting customized labels must take place after foundation releases, before Mails promotion. Mails BO will consume these dictionaries through the native translation mechanism. No BO screen is shipped in this increment.

Managers validate writes and return structured business errors without user content. PUT uses full replacement; concurrent-update protection and atomic reset authorization remain to be implemented before publication (work branch only). Tests cover 401/403 denial before storage, independent permissions, unknown/read-only templates, invalid payloads, required variables, reset and fallback. Real route discovery, ACLs, migrations and installed-project crash tests remain outstanding.

## BO editor (increment 6)

The /mails route uses native navigation discovery, the /apibo/mails/templates probe and server ACLs. Two sections, templates and global appearance, use native BO components, boApi and generatedTranslation (EN fallback). Templates come from the registry; only owner-opted-in templates are editable. Null parts inherit native content; sources are shown as text and never injected into the DOM. Variables use owner-provided description keys, required-part indicators and insertion into the selected enabled field. URL variables insert a complete HTML anchor. Formatting buttons insert supported simple markup, not a WYSIWYG or arbitrary Twig editor. Client checks are advisory; the server validates syntax, links and permissions. Errors are translated by code; the current BO client does not expose 422 part/variable details, so local checks complement it. Edit/reset grants are distinct; switching selection asks for confirmation when drafts are dirty.

Content languages come from the API, independent of interface language. Appearance uses full replacement semantics and shows the EN fallback without automatically copying it. No HTML preview or test send is included. Forms use assisted source editing; visual preview and browser feature tests remain outstanding. CI assembles the actual dev BO and runs check, lint, build and unit tests. ACL catalogue, Languages, concurrent writes and provider adoption remain open before publication.

## Action links (increment 6B)

Only an allowed anchor may carry the declarative `data-mail-button="true"` attribute. Browser-provided CSS is rejected. The renderer validates the same URL, required variables and visible label as a regular link, then generates fixed inline styles. The button uses the effective accent color (locale/EN fallback), or #333333 without a valid appearance, with black/white text selected using relative sRGB luminance. Border-based spacing supports older clients; real Outlook/Gmail/Apple Mail crash tests remain required. The marker is never emitted in mail. Plain text remains independent and must retain required URLs.

BO can insert a normal link or button, including declared URL variables, and convert a selected source link without changing its destination or label. Other formatting remains limited to paragraphs, bold, italic, underline and lists. Editing remains source-assisted in this increment; no third-party WYSIWYG or custom styling. The future visual editor must preserve this exact contract and never inject arbitrary HTML into BO. Tests cover forbidden attributes, contrast, locale fallback, plain text and conversion.

## Minimal visual editing (increment 6C)

The HTML body defaults to a native contenteditable visual mode, with an explicit switch back to source. No third-party component, arbitrary CSS, images or tables. Existing variable insertion, link/button, bold, italic, underline and list controls use a DOM selection bounded to the editor. Complex block formatting is deliberately refused; paragraph/list formatting requires an inline selection at root level, otherwise source mode remains available. Inherited templates are not changed automatically. Visual buttons use a neutral presentation style; server preview will show the actual color.

Projection parses an inert HTML template then reconstructs only allowed nodes; active DOM links have no href, only a data attribute. Serialization restores href and preserves the button marker, rejecting other attributes. Paste is plain text, drag-and-drop is blocked and uncontrolled native formatting commands are rejected. Unrepresentable content (including conditional Twig, full documents or arbitrary styles) remains intact and requires source mode. Unauthorized DOM mutations restore the last accepted content. The server remains authoritative for URLs, variables, HTML and ACLs.

Chromium browser tests cover projection, rejection, conversion, selection, typing and unsupported source using the assembled real BO. Keyboard interaction, undo history, paste, IME and mail clients remain to be qualified in crash tests. No server preview or test send is included in this increment.

### Increment 6C QA fix

A Svelte action exclusively owns the editable subtree, without declarative children. Reconstruction and recovery use the projection helper; the component no longer directly calls replaceChildren. Inert anchors have no href, so no additional click handler is required and keyboard selection remains native. URLs are checked character by character (ASCII 0 to 32, DEL and backslash rejected), without disabling ESLint rules. Browser tests cover replacement, rejected characters and acceptance of an encoded URL.

## Server preview (increment 7A)

POST to /apibo/mails/templates/{id}/{locale}/preview or /apibo/mails/appearance/{locale}/preview with the same JSON as PUT. List and corresponding edit ACLs are required. No save, transport, real account or token. Opted-in variables receive fictional values (example.invalid URL); non-opted-in templates have no preview. Strict rendering reuses validation, native composition and effective appearance; errors are returned without silent fallback. Empty appearance simulates reset and EN fallback. The appearance sample uses the FR/EN Symfony mails translation domain.

BO displays subject, HTML and text for the current draft; edits invalidate the preview. HTML is in a sandboxed iframe with no permissions, inert container and CSP blocking scripts and external resources, including logos (real delivery retains them). Links cannot be clicked. Tests cover ACL denial, fictional data, no writes, button rendering and CSP. Full browser qualification and test sending remain separate.

## Test send (increment 7B)

POST /apibo/mails/templates/{id}/{locale}/test-send or /apibo/mails/appearance/{locale}/test-send uses the same JSON and strict render as preview. Functional mails.test:send ACL in addition to list and corresponding edit. No browser-supplied recipient, sender or transport. MailTestRecipientProviderInterface, tagged symsvel.mails.test_recipient_provider, must be implemented by the Admins BO identity owner: verified address of the active account matching actorId. Mails never queries its table or introduces a reverse dependency. Without a unique provider, sending is unavailable; multiple providers are rejected. The Admins adapter is to be integrated after foundation releases.

MailTestSender uses ConfiguredMailSender and native transport without fallback or draft persistence, with a [TEST] subject prefix through the mails translation domain. Native Symfony RateLimiter uses a sliding window of three attempts per minute and actor, cache.rate_limiter storage and lock.factory; failed transport attempts also consume quota. Multi-instance deployments need shared cache and locks for a global quota; local cache does not guarantee this and cache clearing resets the quota. Structured errors omit transport details and addresses. Accepted means the transport accepted the send, not actual delivery.

BO offers the action after preview of the current draft, with explicit confirmation, permission and provider availability. Tests cover ACLs, rejected recipient JSON, no persistence, missing provider, verified address, quota, configured transport and masked errors. Installed-host limiter/lock DI, Admins adapter, SMTP/Brevo/Mailpit and actual delivery crash tests remain outstanding.

## Explicit contextual extension (increment 8)

A business module resolves the account, authorization, recipients, effective native locale and permitted customizations. It constructs an immutable MailRenderContext snapshot (templateId, locale, MailCustomization, MailAppearance) and calls RegisteredMailRenderer::renderForContext(context, variables). No tenant identifier, business table, ambient state or account lookup in Mails. Each snapshot belongs to one template and exact locale: no implicit fallback to another locale and no global repository reads. Null parts inherit native content; empty appearance adds no branding. The caller may compose its own defaults before constructing the snapshot. Opt-in, required variables, restricted rendering and buttons share the foundation contract. Errors propagate rather than silently using the global identity. previewForContext uses the same snapshot with synthetic data, without sending or saving.

Contextual sender identity is separate from content: MailSenderIdentity(email, name) validates syntax, not address ownership. ConfiguredMailSender::sendForContext(mail, recipient, identity) uses only the transport registered in Settings, without reading or changing the global sender. The business owner must verify the address, authorize sending and comply with its SMTP/Brevo provider's permitted domains. Account-specific transport selection and secrets belong to a dedicated business/transport module; this increment introduces no dynamic DSN. Existing render/send remain unchanged for global mail. No public or BO contextual endpoints: business modules own storage, ACLs, screens, translations and account-isolation tests, including asynchronous jobs. Mails itself cannot prove business authorization of a supplied snapshot.

Example: two training centers can send course invitations with different branding and senders without changing Settings. Tests cover sequential A/B/A renders, no global reads, native defaults, synthetic preview, missing variables, invalid appearance, locale and non-opt-in rejection; explicit senders, missing transport and header injection. Qualification in the first actual business module remains separate.

## Renderer qualification (increment 9A)

Reject document boundaries (html/head/body, declarations and instructions) before parsing, and check the renderer-owned head. The parser must not silently discard forbidden declarative content. Literal hrefs cannot contain braces, including HTML entity-decoded braces; only a whole declared URL variable is accepted as a token in href. Encoded static URLs (%7B and %7D) and escaped HTML text remain valid. The BO visual projection follows the same rule. PHP and Chromium regression tests and Symfony FR/EN catalogue coverage (including the test subject parameter). ComposerModuleRouteSynchronizer imports routes through Symfony attributes; assembled-project crash tests are still required.

Further qualification must address atomic edit/reset authorization and concurrent writes, then Admins, Auth, GDPR, ACLs/Languages and alerts integration without modifying branches currently being released.

## Write qualification, persistence (increment 9B.1)

Migration Version20261202095000 adds a 32-character opaque revision to each content and appearance row. Existing rows get an initial value; every new write receives 128 random bits. A snapshot reads values and revision in one DBAL query, bypassing the ORM identity map. replaceIfCurrent performs DBAL compare-and-swap on key and revision (or primary-key-protected insertion for absent rows). Stale updates or resets raise MailRevisionConflict. Existing save/delete methods remain available and use the same conditional write from a fresh read; they are not a client draft precondition. Writes reject an external transaction so a PostgreSQL duplicate insertion cannot poison a caller's transaction unnoticed. No local lock, new table or dependency.

Deletes remain physical: absent state has a null revision, with no history of absent-present-absent transitions; an absent revision cannot overwrite an existing value. SQLite tests use two independent connections and cover competing creation, stale update/reset, preserved values and mapping/migrations on four platforms (SQL compilation). Actual database qualification and HTTP/BO preconditions, including reset ACL checks on the same snapshot, remain for increment 9B.2. Until that integration, historical endpoints do not guarantee the client draft revision.

## API/BO preconditions (increment 9B.2)

Detail GET exposes the local row revision (null if absent) from the same snapshot as its contents. PUT requires the original JSON plus revision; DELETE requires exactly {revision}. No CORS change: If-Match is not part of the current Back contract. Preview/test-send payloads remain unchanged. Missing/malformed revision returns 400; stale writes return 409 revision_conflict. Part removal checks for administrators without templates:reset use the same snapshot and revision as the final conditional write. Any concurrent write to that row causes CAS failure, including between authorization and persistence. Resets retain their dedicated permission and do not require edit permission.

BO sends only the opened revision, never retries automatically and preserves the draft on 409. Users must copy useful edits then explicitly reload the latest state; no force overwrite. Revisions cover the local row, not deployed native template changes or inherited EN appearance changes while the FR row is absent. Physical deletion retains the previously documented absent-present-absent limitation. Controller tests cover mandatory preconditions, ACL denial, conflict between read and write, stale reset and appearance; BO tests cover revision serialization, two-session crash tests remain required.

## BO state qualification (increment 9C)

Selection changes and refreshes stage new data before replacing the displayed draft. A read failure after an accepted PUT/DELETE preserves the old content and separately reports write confirmation and reload failure. BO suspends edits, resets, previews and test sends until catalogue and detail refresh succeed. Failed catalogue refresh also suspends displayed permissions without clearing the draft. No automatic write retry. Presentation tests cover staged reads, failure, paths and translations; real network scenarios remain in BO crash tests.

### Integration gates

Keep this branch isolated until foundation releases. Then update ADR 0002/Back issue, connect Admins verified address provider, adopt Auth/GDPR contracts and translations (preserve business conditions), integrate native ACL labels, active/pre-open languages and administrative alerts for incompatible customizations. Qualify the assembled project, actual migrations on four databases, two BO sessions, Mailpit/SMTP/Brevo, mail clients and user crash tests. No merge or release until gaps are resolved and validation is complete.

## Native App customization (increment 10A)

Decision on December 2: individual customization requires no additional business module. Mails will own per-App-account storage, self-service APIs, editor and rendering. Business modules explicitly declare eligible templates and supply the authorized owner identity at send time. System messages (including Auth/GDPR) remain exclusively global. App profile integration must be qualified with Users without introducing a reverse dependency on Users/Auth.

Settings declares two private, non-blocking boolean parameters defaulting to 0: mails.app_customization_enabled and mails.app_custom_transport_enabled. BO metadata uses bo.mails.settingMetadata.parameters under the native Settings dev contract. AppMailCustomizationPolicy is pure: only the exact value 1 enables a capability, and individual transport also requires App customization. No user transport is implemented in this increment. The future service must read fresh persisted settings and fence concurrent disabling by reusing currentValues/currentSnapshot from Settings dev (not available on current main). This increment changes neither that dependency nor existing sends.

Next: per-account storage and isolation, GDPR lifecycle, explicit App template eligibility, sender verification and profile integration, preview and test send, then individual transport with encrypted secrets and outbound connection protections. Disabling blocks access and use but retains data. Individual transport remains separate from the platform transport; no silent fallback for invalid individual configuration. Crash-test all three modes and transitions.

### Composer resolution fix (increment 10A)

The Settings release selected by ^1.0 does not yet expose SettingDefinition::defaultValue. Settings/dev provides this contract and the persisted reads needed for revocable permissions. The Mails work branch therefore explicitly requires symsvel-framework/module-settings:dev-dev, without relaxing global Composer stability. Both defaults remain 0. Before stable promotion, release Settings, replace this constraint with a minimum stable version containing these contracts, verify dependency resolution and repeat crash tests without --dev. Do not release Mails with the dev-dev constraint.

The canonical Settings inventory sorts parameter keys (SORT_STRING), independently of provider declaration order. The test verifies this exact order and the has_default marker for both booleans without exposing values.

## Individual persistence (increment 10B)

Migration Version20261202104500: three Mails-owned tables, including the no-App variant, without a foreign key to an optional module. Primary keys owner_id + template_id + locale, owner_id + locale, owner_id. Positive App identity is mandatory; no BO ID or global-row fallback. No transport or secret stored. Sender draft (address and name) is distinct from an authorized sending identity. AppMailPreferencesRepository reuses MailCustomization, MailAppearance and ConditionalMailWrite; independent opaque revisions, physical removal of empty overrides, DBAL reads without ORM caching. Explicit deleteOwner requires the account lifecycle transaction and does not touch other accounts. No endpoint, send or GDPR wiring in this increment: the next increment must connect native providers, lock account and settings in the transaction and adapt CAS for that boundary (writes currently reject outer transactions). Do not expose the repository directly to a controller. SQLite tests with two connections, owner/language/template isolation, revisions and transactional cleanup with rollback, ORM/migration schema and SQL compilation for four platforms. Real database engines and purge concurrency remain to be qualified.

## App transaction boundary (increment 10C.1)

AppMailWriteGuard owns the DBAL transaction and receives an already authenticated App identity (never a browser-provided owner ID). Exactly one native AppMailAccountLock adapter is accepted; absent adapter or inactive account denies access. Lock order: active/verified account then persisted Settings, matching the native GDPR owner transaction. Read currentValues(KEYS, true); synchronized rows required, no ORM cache. Disabling and writes are serialized. Individual transport also requires its separate permission. The callback must perform database-only operations on the same connection and propagate failures. No sending or external effects inside this transaction. App repository writes now require a transaction; independent global CAS is unchanged. An insert conflict (including PostgreSQL) rolls back the entire operation rather than continuing an invalid transaction. Persistence tests use this boundary; the new integration test uses real Settings to check denial, fresh reads and rollback of an earlier write on conflict. The test account adapter does not simulate an actual concurrent lock.

Native identity adapter, Bearer and sender verification, and the GDPR contributor via its existing registry remain to be connected. No exposed endpoint; real-account, cross-connection concurrency and four-database tests remain required.

## Native Auth and GDPR adapters (increment 10C.2)

AppMailWriteGuard::writeForBearer accepts the raw Bearer, resolves the App identity through AuthAppMailIdentity, then rechecks it in the transaction before the callback. No client-supplied owner ID and no BO fallback. The adapter selects the unique App context owner implementing TransactionalPrincipalStatus (the non-locking ContextIdentityProvider fallback is not used for locking). The account must still be active and verified at write time. The service remains internal, without an endpoint. The Mails adapter is registered conditionally if Auth and GDPR contracts exist; otherwise native App access is unavailable. GdprMailErasureContributor registers with the native registry and deletes all account preferences inside the GDPR transaction in both anonymization and deletion modes. Global customization is unaffected. No reverse Composer dependency on Auth/Users/GDPR. Additional tests load actual dev sources of all three modules in a separate CI qualification bootstrap, using a real SQLite UserIdentityProvider, native token resolver with simulated lookup, and actual GDPR registry. Assembled host container compilation, HTTP authentication and real concurrency still require qualification. Verification of separate sender addresses and transport authorization are still pending; sender drafts never constitute proof.

## Sender mailbox proof (increment 10C.3A)

Migration Version20261202113000 adds three nullable fields to the App sender row. Existing addresses remain unverified. AppMailSenderVerification issues a 256-bit opaque token inside the account transaction, valid for 30 minutes, storing only SHA-256; one outstanding request per account, renewed requests invalidate previous ones. Conditional consumption requires the same owner_id and strictly future expiration, clears the token and marks the current address. Issuing/consuming changes the draft revision. Any draft edit invalidates pending requests; a name-only change preserves proof of the same address, changing the address removes it even if the old address is subsequently restored. Existing erasure removes these fields. Internal methods must run through AppMailWriteGuard; never expose raw tokens in the browser or logs. Proof is not transport authorization and does not change the Auth account. No endpoint or mail delivery in this increment. Remaining: issuance service with quotas and translated system message, reuse of the verified account mailbox through ContextPasswordResetIdentity, and actual transport sender authorization policy. The 30-minute TTL follows native Auth. Tests: hash, expiry, reissue, single use, isolation, revision, address change, rollback and erasure.
