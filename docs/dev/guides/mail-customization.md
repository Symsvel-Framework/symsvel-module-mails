# Personnalisation native des e-mails (chantier isolé)

Statut : contrat, persistance, rendu restreint, apparence globale et API BO, non livrés. Cette branche prépare le remplacement du projet Mail Custom prévu par l'ADR 0002. L'ADR central et les fournisseurs natifs seront actualisés lors de l'intégration coordonnée, après les releases du socle en cours. Aucun changement dans Back, Core, dev ou main.

## Contrat des variables

Les modules propriétaires conservent leurs identifiants, fichiers Twig FR/EN et liste exhaustive `variables` des arguments de rendu. `MailTemplate` accepte en plus une liste nullable `customizationVariables` de `MailTemplateVariable` : nom, clé de description BO du module propriétaire, et parties dans lesquelles la variable est obligatoire (`subject`, `html`, `text`). Une liste vide permet explicitement l'édition d'un modèle sans variable. Null conserve un modèle historique non éditable. Toute variable déclarée doit être décrite exactement une fois. Le contrat d'appel ne change pas : même une variable facultative dans le contenu reste un argument attendu par le renderer natif.

La clé de description suit le format `bo.<module>.<key>` et devra être déclarée dans les dictionnaires FR/EN du propriétaire. La présence des traductions devra être vérifiée dans les tests des fournisseurs lors de leur adoption ; aucune clé utilisateur fictive n'est publiée dans ce lot. Le rendu natif utilise EN en fallback par défaut ; le fallback explicitement passé reste supporté.

## Périmètre à réaliser

- Protection et qualification des personnalisations lors des mises à jour.
- Les conditions métier natives restent sous responsabilité du propriétaire ; un modèle non représentable de façon sûre ne devient pas éditable.
- BO : liste, variables disponibles/obligatoires traduites, insertion, aperçu, restauration et envoi de test ; ACL natives et séparation du transport.
- Extension contextuelle explicite, sans notion de tenant dans Mails ; isolation et autorisations métier. Aucune régression Auth, GDPR ou Brevo.
- Signalement administratif des surcharges incompatibles via les alertes natives, en complément du log technique.
- Migrations quatre SGBD, tests automatisés, documentation FR/EN, CT utilisateur et CI avant promotion.

## Persistance (lot 2)

La table `symsvel_mails_customizations` appartient à Mails, déclarée dans le manifeste. La migration `Version20261202072000` utilise le schéma DBAL collecté par Tooling. La clé primaire composée (identifiant du modèle, langue) sépare les variantes, y compris les contextes BO/App. Aucun lien vers un module métier. Les colonnes `subject`, `html`, `text` sont nullables. Null hérite du natif ; une chaîne vide reste distincte à ce niveau de stockage. Trois valeurs nulles suppriment la ligne. La restauration est idempotente et ne touche ni les autres langues ni les autres modèles.

Le repository Doctrine est accessible par `MailCustomizationRepositoryInterface`. Il ne valide ni le contenu ni les permissions : les futures façades d'écriture doivent le faire avant appel. Le lot 5 ajoute l'accès HTTP authentifié. Le lot 3 raccorde le renderer avec validation systématique ; le contenu stocké n'est jamais exécuté comme Twig. Le mapping ORM est déclaré par MailsBundle, sans modification de Back.

Tests : migration et persistance réelle SQLite en mémoire, relecture après clear, isolation, restauration, comparaison des types/colonnes et compilation SQL pour PostgreSQL, MySQL, MariaDB et SQLite. Cela ne remplace pas l'exécution des migrations sur les quatre serveurs et le CT utilisateur. La gestion des écritures concurrentes reste à qualifier avant intégration du BO.

## Rendu restreint (lot 3)

Les variables disposent d'un type `text` (par défaut) ou `url`. Le moteur de personnalisation accepte uniquement les jetons simples `{{ variable }}`, sans filtre, condition, fonction, inclusion ni exécution Twig. Le propriétaire désigne les parties obligatoires. Pour une URL obligatoire en HTML, seule une ancre avec href égal au jeton URL et un libellé visible compte ; une URL dans un simple texte ne suffit pas. En texte brut et objet, les valeurs ne sont pas échappées en HTML ; les caractères de contrôle dans l'objet sont rejetés.

Le HTML éditable est un sous-ensemble volontairement limité : paragraphes, listes, titres h1-h3, emphase, blocs, sauts de ligne et liens. DOM parse le fragment et le moteur reconstruit uniquement les éléments autorisés et les href HTTP(S) absolus, sans autre attribut, CSS, image, commentaire ou contenu actif. Les valeurs sont échappées et ne sont jamais interprétées une seconde fois. Ce format n'est pas un éditeur HTML libre. Le header/footer et le formatage graphique sont traités séparément au lot 4.

`MailCustomizationManager` valide avec des valeurs exemples non sensibles avant stockage ; ses appelants doivent contrôler les ACL. `RegisteredMailRenderer` revalide avec les valeurs réelles, sélectionne la surcharge de la langue native effective et conserve les parties nulles. En cas de violation, la totalité du modèle natif est rendue, la surcharge reste en base et le logger (si configuré) reçoit un code, la partie, l'identifiant et la langue, jamais le contenu ni les données utilisateur. Les erreurs de stockage ne sont pas masquées. Les templates sans opt-in explicite ne lisent pas le repository.

Les codes de violation sont des identifiants techniques, non des messages à afficher ; leur présentation FR/EN et les tests de dictionnaires seront introduits avec l'API/BO. Auth et GDPR restent inchangés, en particulier le modèle GDPR conditionnel. Les tests incluent les injections, liens absents, échappement, repli atomique, isolation des modèles historiques et rejet avant écriture. La qualification des providers, des alertes, du HTML dans les clients mail et du CT reste nécessaire.

## Apparence globale (lot 4)

Mails possède une table distincte `symsvel_mails_appearance` par langue, déclarée dans le manifeste et créée par la migration `Version20261202081500`. Tous les mails passant par le registre partagent le header/footer HTML et texte, le logo HTTPS avec alternative textuelle et les couleurs d'accent et de fond de leur langue effective. En l'absence de ligne pour cette langue, la ligne EN est utilisée ; en l'absence des deux, le message reste strictement inchangé. Le reset d'une langue supprime sa ligne et rétablit ce comportement. Les couleurs et le logo sont configurés par langue dans ce premier contrat, sans variables liées au destinataire. Une ligne entièrement nulle est supprimée.

`MailAppearanceManager` valide les écritures ; `MailAppearanceRenderer` utilise le même validateur HTML restreint que les modèles, sans variables. Header et footer exigent chacun les deux formats ou aucun. Le logo doit avoir une URL HTTPS absolue et un texte alternatif ; aucune requête réseau ni téléchargement n'est effectué par le serveur. Le client mail peut charger ce logo externe : privilégier une ressource publique maîtrisée et sans tracking. Les couleurs sont exclusivement hexadécimales RGB à six chiffres. Le layout à tables et styles fixes est produit par Mails, sans CSS libre. L'objet et le contenu du message restent intacts ; le texte brut reprend aussi header/footer et alternative du logo.

Les modèles HTML déjà complets (doctype/html/head/body) restent inchangés et sont signalés dans le journal plutôt que d'imbriquer deux documents. Une apparence invalide stockée est conservée, le message rendu sans habillage et un code technique est journalisé sans données personnelles. Ce comportement est indépendant de l'opt-in de personnalisation du modèle. La personnalisation contextuelle et les surcharges individuelles d'apparence ne sont pas encore raccordées. Les ACL, le contrôle des langues autorisées, les traductions BO, le preview et les essais clients mail restent à qualifier.

Tests : migration SQLite réelle, mapping, compilation SQL quatre plateformes, isolation/restauration, rendu des deux formats, fallback EN, absence de variables métier et rejets de contenu actif. Exécution réelle sur les autres SGBD et CT à venir.

## API BO et ACL (lot 5)

Les routes `/apibo/mails/templates`, `/apibo/mails/templates/{id}/{locale}` et `/apibo/mails/appearance/{locale}` sont déclarées par Mails et enregistrées comme services contrôleurs. GET liste et consulte ; PUT remplace l'ensemble des champs attendus (JSON strict, valeurs string/null, taille bornée) ; DELETE restaure. Pas de cache, pas de paramètres de transport ni de valeur de variable réelle dans les réponses. Les GET de détail exposent les sources natives de templates enregistrés, les métadonnées et les surcharges, y compris les codes d'incompatibilité. Le catalogue retourne les droits effectifs et les langues de modèle ; l'apparence accepte FR/EN et les langues déclarées par le registre, pas une langue arbitraire. Le croisement avec les langues actives/pré-ouvertes de Languages reste à intégrer.

Le module ACLs est une dépendance runtime explicite. Toutes les routes appellent BoAccessGate avant lecture/écriture. Les permissions fonctionnelles sont `mails.list`, `mails.appearance:edit`, `mails.templates:edit`, `mails.templates:reset` (les deux-points suivent la grammaire native des actions). ROLE_DEV et les autres rôles utilisent exclusivement la résolution native. Un PUT ne peut effacer une partie existante sans le droit de restauration. L'apparence possède son propre droit d'édition/restauration. Les endpoints n'envoient aucun mail ; l'ACL d'envoi de test viendra avec son endpoint.

Les dictionnaires BO FR/EN natifs contiennent les clés de droits et d'erreurs, vérifiées par PHPUnit. Le catalogue ACL actuel conserve un seul libellé persisté, sans résolution de clés de traduction : le provider déclare une clé stable `bo.mails.permissions.*`. Le raccordement de cette clé à la présentation ACL, en respectant les libellés personnalisés, doit être réalisé après les releases du socle, avant la promotion de Mails. Le BO Mails utilisera ces dictionnaires via le mécanisme de traduction natif. Aucun écran BO n'est livré dans ce lot.

La validation passe par les managers et les erreurs métier sont structurées sans contenu utilisateur. Les PUT sont des remplacements complets ; la protection contre les mises à jour concurrentes et le contrôle de restauration atomique restent à réaliser avant publication (branche de travail uniquement). Tests : refus 401/403 avant tout accès au stockage, permissions séparées, modèle inconnu/non éditable, payload invalide, variables obligatoires, restauration et fallback. La découverte des routes, les ACL réelles, les migrations et le CT dans un projet installé restent à qualifier.
