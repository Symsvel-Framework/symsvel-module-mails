export default {
  "title": "Emails",
  "permissions": {
    "list": "View email templates and appearance",
    "appearance_edit": "Edit global email appearance",
    "templates_edit": "Edit email templates",
    "templates_reset": "Restore native email templates"
  },
  "errors": {
    "invalid_request": "Invalid request.",
    "unauthorized": "Session expired. Please sign in.",
    "forbidden": "Permission denied.",
    "not_found": "Template or language not found.",
    "unsupported_media_type": "JSON request required.",
    "template_not_editable": "This template is not editable.",
    "unknown_locale": "Unknown language.",
    "invalid_content": "Invalid or empty content.",
    "invalid_placeholder": "Only simple declared variables are allowed.",
    "unknown_variable": "Unknown variable.",
    "invalid_variable_value": "Invalid variable value.",
    "missing_required_variable": "A required variable is missing.",
    "invalid_subject": "Invalid email subject.",
    "invalid_url": "Invalid link.",
    "invalid_html": "Invalid HTML.",
    "invalid_html_element": "HTML element not allowed.",
    "invalid_html_attribute": "HTML attribute not allowed.",
    "empty_link": "A link must have visible text.",
    "invalid_color": "Invalid color.",
    "logo_requires_alt": "The logo requires alternative text.",
    "invalid_logo_url": "Invalid HTTPS logo URL.",
    "invalid_logo_alt": "Invalid alternative text.",
    "appearance_requires_both_formats": "Provide both HTML and plain text.",
    "native_document_layout": "This template already owns its layout."
  }
} as const;
