export default {
  "title": "E-mails",
  "permissions": {
    "list": "Consulter les modèles et l’apparence des e-mails",
    "appearance_edit": "Modifier l’apparence globale des e-mails",
    "templates_edit": "Modifier les modèles d’e-mails",
    "templates_reset": "Restaurer les modèles d’e-mails natifs"
  },
  "errors": {
    "invalid_request": "Requête invalide.",
    "unauthorized": "Session expirée. Reconnectez-vous.",
    "forbidden": "Droits insuffisants.",
    "not_found": "Modèle ou langue introuvable.",
    "unsupported_media_type": "Une requête JSON est requise.",
    "template_not_editable": "Ce modèle n’est pas modifiable.",
    "unknown_locale": "Langue inconnue.",
    "invalid_content": "Contenu invalide ou vide.",
    "invalid_placeholder": "Seules les variables simples déclarées sont autorisées.",
    "unknown_variable": "Variable inconnue.",
    "invalid_variable_value": "Valeur de variable invalide.",
    "missing_required_variable": "Une variable obligatoire est manquante.",
    "invalid_subject": "Objet de l’e-mail invalide.",
    "invalid_url": "Lien invalide.",
    "invalid_html": "HTML invalide.",
    "invalid_html_element": "Élément HTML non autorisé.",
    "invalid_html_attribute": "Attribut HTML non autorisé.",
    "empty_link": "Un lien doit contenir un texte visible.",
    "invalid_color": "Couleur invalide.",
    "logo_requires_alt": "Le logo nécessite un texte alternatif.",
    "invalid_logo_url": "URL HTTPS du logo invalide.",
    "invalid_logo_alt": "Texte alternatif invalide.",
    "appearance_requires_both_formats": "Renseignez le HTML et le texte brut.",
    "native_document_layout": "Ce modèle possède déjà sa propre mise en page."
  }
} as const;
