# Native mail customization (isolated work)

Status: initial contract and persistence, not released. This branch prepares the replacement of the Mail Custom project described in ADR 0002. The central ADR and native providers will be updated during coordinated integration after the current foundation releases. No changes to Back, Core, dev or main.

## Variable contract

Owning modules retain their identifiers, FR/EN Twig files and exhaustive render argument list (`variables`). `MailTemplate` additionally accepts a nullable list of `MailTemplateVariable` definitions (`customizationVariables`): name, owner-provided BO description translation key, and parts where the variable must appear (`subject`, `html`, `text`). An empty list explicitly opts a variable-free template in; null keeps legacy templates non-editable. Every declared variable must be described exactly once. The render argument contract is unchanged: a variable optional in content remains an expected native renderer argument.

Description keys follow `bo.<module>.<key>` and must be declared in the owner's FR/EN dictionaries. Translation availability must be tested when providers opt in; no placeholder user-facing keys are published in this increment. Native rendering defaults to EN fallback; an explicitly supplied fallback remains supported.

## Remaining scope

- Separate global appearance; preserve overrides during updates.
- Render overrides without executing arbitrary user Twig; sanitize HTML, validate server-side per part and protect functional links. Native business conditions remain owner-controlled; templates that cannot be represented safely remain non-editable.
- BO list, translated available/required variables, insertion, preview, reset and test send; native ACLs and transport separation.
- Explicit contextual extension without tenant semantics in Mails; business authorization and isolation. No Auth, GDPR or Brevo regressions.
- Detect incompatible overrides after updates, preserve data and explicitly fall back to the native template with a warning.
- Four database migrations, automated tests, FR/EN documentation, user crash tests and CI before promotion.

## Persistence (increment 2)

Mails owns the `symsvel_mails_customizations` table, declared in the manifest. Migration `Version20261202072000` uses the DBAL schema collected by Tooling. The composite primary key (template identifier, locale) isolates variants, including BO/App contexts. No dependency on business entities. The `subject`, `html`, `text` columns are nullable. Null inherits the native value; empty strings remain distinct at the storage layer. Three nulls delete the row. Reset is idempotent and does not affect other locales or templates.

The Doctrine repository implements `MailCustomizationRepositoryInterface`. It performs neither content nor permission validation: future write facades must do so before invoking it. No HTTP access or renderer read is added yet. Stored customization is therefore never executed. MailsBundle declares ORM mapping without Back changes.

Tests: actual in-memory SQLite migration and persistence, reload after clear, isolation, reset, column/type comparison and SQL compilation for PostgreSQL, MySQL, MariaDB and SQLite. This does not replace migration execution on all four servers or user crash tests. Concurrent administrative writes and content validation must be addressed before exposing the API.
