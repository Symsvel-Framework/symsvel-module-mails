# Personnalisation native des e-mails (chantier isolé)

Statut : contrat et persistance initiale, non livrés. Cette branche prépare le remplacement du projet Mail Custom prévu par l'ADR 0002. L'ADR central et les fournisseurs natifs seront actualisés lors de l'intégration coordonnée, après les releases du socle en cours. Aucun changement dans Back, Core, dev ou main.

## Contrat des variables

Les modules propriétaires conservent leurs identifiants, fichiers Twig FR/EN et liste exhaustive `variables` des arguments de rendu. `MailTemplate` accepte en plus une liste nullable `customizationVariables` de `MailTemplateVariable` : nom, clé de description BO du module propriétaire, et parties dans lesquelles la variable est obligatoire (`subject`, `html`, `text`). Une liste vide permet explicitement l'édition d'un modèle sans variable. Null conserve un modèle historique non éditable. Toute variable déclarée doit être décrite exactement une fois. Le contrat d'appel ne change pas : même une variable facultative dans le contenu reste un argument attendu par le renderer natif.

La clé de description suit le format `bo.<module>.<key>` et devra être déclarée dans les dictionnaires FR/EN du propriétaire. La présence des traductions devra être vérifiée dans les tests des fournisseurs lors de leur adoption ; aucune clé utilisateur fictive n'est publiée dans ce lot. Le rendu natif utilise EN en fallback par défaut ; le fallback explicitement passé reste supporté.

## Périmètre à réaliser

- Apparence globale séparée ; protection des personnalisations lors des mises à jour.
- Rendu des surcharges sans exécuter de Twig utilisateur arbitraire ; assainissement HTML, validation serveur par partie et protection des liens fonctionnels. Les conditions métier natives restent sous responsabilité du propriétaire ; un modèle non représentable de façon sûre ne devient pas éditable.
- BO : liste, variables disponibles/obligatoires traduites, insertion, aperçu, restauration et envoi de test ; ACL natives et séparation du transport.
- Extension contextuelle explicite, sans notion de tenant dans Mails ; isolation et autorisations métier. Aucune régression Auth, GDPR ou Brevo.
- Invalidation des surcharges incompatibles après mise à jour, conservation des données et repli natif explicite avec signalement.
- Migrations quatre SGBD, tests automatisés, documentation FR/EN, CT utilisateur et CI avant promotion.

## Persistance (lot 2)

La table `symsvel_mails_customizations` appartient à Mails, déclarée dans le manifeste. La migration `Version20261202072000` utilise le schéma DBAL collecté par Tooling. La clé primaire composée (identifiant du modèle, langue) sépare les variantes, y compris les contextes BO/App. Aucun lien vers un module métier. Les colonnes `subject`, `html`, `text` sont nullables. Null hérite du natif ; une chaîne vide reste distincte à ce niveau de stockage. Trois valeurs nulles suppriment la ligne. La restauration est idempotente et ne touche ni les autres langues ni les autres modèles.

Le repository Doctrine est accessible par `MailCustomizationRepositoryInterface`. Il ne valide ni le contenu ni les permissions : les futures façades d'écriture doivent le faire avant appel. Aucun accès HTTP et aucune lecture depuis le renderer ne sont ajoutés à ce stade. Une personnalisation stockée n'est donc jamais exécutée. Le mapping ORM est déclaré par MailsBundle, sans modification de Back.

Tests : migration et persistance réelle SQLite en mémoire, relecture après clear, isolation, restauration, comparaison des types/colonnes et compilation SQL pour PostgreSQL, MySQL, MariaDB et SQLite. Cela ne remplace pas l'exécution des migrations sur les quatre serveurs et le CT utilisateur. La concurrence des écritures administratives et la validation du contenu restent à traiter avant ouverture de l'API.
