# Native mail customization (isolated work)

Status: initial contract, not released. This branch prepares the replacement of the Mail Custom project described in ADR 0002. The central ADR and native providers will be updated during coordinated integration after the current foundation releases. No changes to Back, Core, dev or main.

## Variable contract

Owning modules retain their identifiers, FR/EN Twig files and exhaustive render argument list (`variables`). `MailTemplate` additionally accepts a nullable list of `MailTemplateVariable` definitions (`customizationVariables`): name, owner-provided BO description translation key, and parts where the variable must appear (`subject`, `html`, `text`). An empty list explicitly opts a variable-free template in; null keeps legacy templates non-editable. Every declared variable must be described exactly once. The render argument contract is unchanged: a variable optional in content remains an expected native renderer argument.

Description keys follow `bo.<module>.<key>` and must be declared in the owner's FR/EN dictionaries. Translation availability must be tested when providers opt in; no placeholder user-facing keys are published in this increment. Native rendering defaults to EN fallback; an explicitly supplied fallback remains supported.

## Remaining scope

- Doctrine persistence by template identifier and language; null values inherit native defaults; separate global appearance; updates preserve overrides.
- Render overrides without executing arbitrary user Twig; sanitize HTML, validate server-side per part and protect functional links. Native business conditions remain owner-controlled; templates that cannot be represented safely remain non-editable.
- BO list, translated available/required variables, insertion, preview, reset and test send; native ACLs and transport separation.
- Explicit contextual extension without tenant semantics in Mails; business authorization and isolation. No Auth, GDPR or Brevo regressions.
- Detect incompatible overrides after updates, preserve data and explicitly fall back to the native template with a warning.
- Four database migrations, automated tests, FR/EN documentation, user crash tests and CI before promotion.

This first increment creates no table or route, does not alter HTML rendering, and makes no native provider editable.
