# Mails : intégration Settings

> **Documentation courante :** [guide FR](guides/mail-customization.md) et [EN](guides/mail-customization.en.md). Le journal ci-dessous est historique : il ne décrit pas l'état courant. Six tables appartiennent désormais à Mails, le rendu utilise EN en fallback, et les interfaces BO/App, tests et intégrations natives sont implémentés. Qualification automatisée du projet assemblé réussie au lot 11D ; CT utilisateur et publication restent à effectuer.

Le module Mails déclare ses paramètres applicatifs auprès de Settings via `MailsSettingDefinitionProvider`, implémentation de `SettingDefinitionProviderInterface`. `MailsBundle::loadExtension()` enregistre explicitement le fournisseur comme service Symfony autoconfiguré ; l'interface porte le tag `symsvel.settings.definition_provider`.

L'inventaire Composer de Tooling associe ce fournisseur au module `mails`. Le registre Settings qualifie les clés courtes :

- `sender_email` → `mails.sender_email` (type `email`)
- `sender_name` → `mails.sender_name` (type `string`)
- `transport` → `mails.transport` (type `string`)

Ces paramètres sont privés, non secrets, facultatifs et non bloquants pour l'installation. Le transport est pour l'instant un identifiant déclaratif, sans instanciation de service d'envoi ni validation d'une liste de transports.

Le module dépend de `symsvel-framework/module-settings`. Il ne possède aucune table ni migration. Le stockage, les valeurs et leur éventuel chiffrement restent sous la responsabilité de Settings.

## Validation

Le test unitaire vérifie les trois définitions. La découverte effective du fournisseur, l'attribution de l'espace de noms `mails` et la persistance doivent encore être validées dans un projet SymSvel installé, avec Settings et Mails actifs. Aucun envoi d'e-mail n'est implémenté à ce stade.

## Dépendance de développement

L'interface `SettingDefinitionProviderInterface` est actuellement disponible sur la branche `dev` de Settings mais pas dans sa release `0.1.0`. Mails dépend donc explicitement de `symsvel-framework/module-settings:dev-dev` pendant ce chantier. Ne pas élargir à `^0.1 || dev-dev` : Composer peut sélectionner `0.1.0`, qui ne contient pas le contrat requis. Cette contrainte sera réévaluée lors de la publication d'une version de Settings intégrant l'interface.

### Visibilité des tests ignorés

La CI affiche les raisons des tests PHPUnit ignorés avec `--display-skipped` (directement ou via le script Composer QA). Un test ignoré ne devient pas bloquant pour autant : les motifs sont examinés pour distinguer prérequis absents et couverture manquante.

## Vérification de l'intégration Settings

Le test `MailsSettingDefinitionProviderTest::testRealProviderProducesCanonicalValueFreeMailsInventory` utilise le vrai `MailsSettingDefinitionProvider`, le registre Settings et `SettingKeyQualifier` avec le propriétaire vérifié `mails`. Il vérifie la production des clés `mails.sender_email`, `mails.sender_name`, `mails.transport`, leurs métadonnées et l'absence de valeurs dans l'inventaire. Ce test ne démarre pas Symfony et ne teste pas encore la synchronisation en base via Composer : ce parcours complet reste à valider sur le projet crash-test.

## Authentification des dépendances privées en CI

La QA du module Mails installe `symsvel-framework/module-settings` depuis le dépôt GitHub privé. Le workflow `.github/workflows/qa.yml` lit le secret d'organisation `SYMSVEL_READ_TOKEN` et transmet temporairement ses droits à Composer via la variable d'environnement `COMPOSER_AUTH` (`github-oauth.github.com`). Aucun jeton n'est écrit dans `composer.json` ni dans un fichier versionné. Le secret doit être accessible au dépôt Mails et autorisé à lire Settings ; si ce n'est pas le cas, l'installation échoue explicitement. Le résultat de la CI reste à confirmer.

## Découverte des paramètres Settings

`MailsBundle::loadExtension()` enregistre `MailsSettingDefinitionProvider` avec le tag explicite `symsvel.settings.definition_provider`. L'autoconfiguration reste activée mais ne constitue pas l'unique mécanisme d'enregistrement. Le compiler pass du module Settings associe ce provider au module Composer vérifié, puis `symsvel:settings:sync` publie les métadonnées dans `.symsvel/modules-params.json` et crée les entrées BDD sans initialiser de valeurs. Le test `MailsBundleTest::testRegistersTaggedSettingsProvider` protège cette déclaration. Vérifier en crash-test réel sur XT après installation/mise à jour : trois définitions Mails dans l'inventaire et en BDD ; CI et crash-test restent à confirmer.

## Registre de templates transactionnels (chantier Auth v1)

Le module Mails fournit désormais `MailTemplate`, `MailTemplateProviderInterface`, `MailTemplateRegistry`, `RegisteredMailRenderer` et `RenderedMail`, adaptés du socle XCore sans personnalisation. Chaque module déclare ses templates via un service implémentant `MailTemplateProviderInterface` et le tag `symsvel.mails.template_provider`. Les identifiants doivent être uniques et inclure le contexte, par exemple `auth.bo.password_reset` et `auth.app.password_reset`.

Chaque déclaration associe une langue à trois chemins Twig (`subject`, `html`, `text`) et une liste exhaustive de variables. Les chemins doivent être enregistrés dans le chargeur Twig du projet. Exemple d'arborescence dans un module : `mail/password-reset/fr/{subject.twig,body.html.twig,body.txt.twig}`, puis `en/` ; les chemins déclarés doivent correspondre aux noms Twig réellement accessibles. Le rendu choisit la langue demandée ou la langue de repli `fr`, vérifie les variables et produit un objet immuable. Les variables HTML sont échappées par Twig ; les URL de réinitialisation doivent être construites et validées par Auth, jamais par le moteur de rendu.

**Limites actuelles :** aucun transport ni envoi n'est encore câblé, aucun template Auth n'est encore déclaré et aucune migration BDD n'est requise pour les templates natifs. Le service Twig du backend et le chargement des chemins des modules doivent être vérifiés dans le projet installé. Les personnalisations XCore (BDD, contrôleur et éditeur BO) restent volontairement hors périmètre. Mailpit sera utilisé pour les CT SMTP locaux, indépendamment du futur transport Brevo. Tests unitaires ajoutés ; CI et CT restent à confirmer.

## Envoi SMTP (passe suivante)

`MailSender` reçoit un `RenderedMail`, une adresse destinataire et l'identité expéditrice. Il crée un `Symfony\\Component\\Mime\\Email` avec sujet, corps HTML et corps texte puis délègue à `MailerInterface`. Le module ne choisit ni n'instancie de transport : Symfony Mailer utilise `MAILER_DSN` du backend. Les adresses sont validées avant l'appel au transport ; un test unitaire couvre la composition du message et le rejet d'une adresse invalide.

Pour les tests locaux avec Mailpit : `MAILER_DSN=smtp://127.0.0.1:1025`. Les valeurs expéditeur pourront provenir des paramètres `mails.sender_email` et `mails.sender_name` déclarés dans Settings ; cette lecture n'est pas encore raccordée au service d'envoi. L'absence de transport configuré ne doit pas être masquée. Le transport Brevo reste hors périmètre. Aucun endpoint Auth ni template Auth n'est encore branché. La CI et les CT doivent être confirmés avant validation.

## Correctif de dépendance CI

Le module déclare explicitement `symfony/mailer:^8.1` dans ses dépendances Composer, en plus de Twig. Les tests unitaires de `MailSender` sont exécutés dans le dépôt Mails isolé, où la présence de Symfony Mailer dans le squelette Back ne suffit pas. Ce correctif résout la classe `Symfony\\Component\\Mailer\\MailerInterface` absente lors du chargement des tests ; la nouvelle CI doit encore confirmer l'exécution complète.

## Expéditeur transactionnel depuis Settings (15/11/2026)

`ConfiguredMailSender` est un adaptateur de `MailSender` qui lit à chaque envoi les clés qualifiées `mails.sender_email` et `mails.sender_name` via `SettingManager`. L'absence d'adresse expéditrice valide déclenche une `LogicException` avant tout appel au transport ; aucune adresse de repli n'est inventée. `MailsBundle` enregistre ce service, sans modifier `MailSender::send()` ni le choix du transport `MAILER_DSN`. Les tests vérifient la transmission des adresses et du nom, ainsi que l'absence d'envoi si la configuration est incomplète. CI et crash-test Mailpit à confirmer. Le module Auth doit encore raccorder ce service au déclenchement de récupération et appliquer les protections anti-abus.

### Correctif des tests de l'expéditeur configuré (15/11/2026)

`SettingManager` est `final` et ne peut pas être doublé par PHPUnit. Les deux tests de `ConfiguredMailSender` instancient désormais le vrai `SettingManager` et le vrai registre qualifié des définitions Mails, avec un `SettingRepository` simulé et des entités `Setting` en mémoire. Aucun changement du contrat ni du code de production. Correction à confirmer en CI.

### Correctif CI : repository Settings final (15/11/2026)

La première correction des tests restait insuffisante : `SettingRepository` est également `final`. Le banc `ConfiguredMailSenderTest` reprend maintenant le montage déjà validé dans `SettingManagerPersistenceTest` du module Settings : `EntityManager` réel, SQLite en mémoire, `SchemaTool`, `SettingRepository` réel et `ManagerRegistry` simulé. Les valeurs sont persistées puis relues après `clear()`. Aucun changement de production ; CI à confirmer. Les tests sont ignorés explicitement si `pdo_sqlite` est indisponible.

## Résolution Composer du contrat ACLs dans les tests isolés (16/11/2026)

Depuis que Settings expose des endpoints BO protégés par `BoAccessGate`, son paquet dépend de `module-acls:dev-dev`. Composer n'utilise pas les repositories VCS des dépendances transitives et n'autorise pas de branche instable sans contrainte racine explicite lorsque `minimum-stability` reste stable. Le `composer.json` de Mails ajoute donc **uniquement pour ses propres tests** une dépendance `require-dev` sur ACLs et son dépôt VCS officiel. Aucun nouvel import métier d'ACLs n'est ajouté au runtime Mails. Le workflow vérifie le droit de lecture du dépôt privé supplémentaire. Le projet utilisateur continue de résoudre ses modules natifs via le manifeste Back et le Tooling, sans baisse générale de stabilité. CI à confirmer.


## Transports nommés de Symfony et choix déclaratif (16/11/2026)

Le paramètre `mails.transport` est désormais de type `choice` dans
Settings. `MailTransportCatalog` déclare **statiquement** les choix natifs
`smtp`, `mailpit`, `mailhog`, `smtp4dev` et `mailtrap`. Il n'inspecte
pas le poste, ne sonde aucun port et n'installe **aucun** de ces logiciels.
Le développeur est seul responsable de l'installation, du démarrage et
de la configuration du serveur qu'il sélectionne. Une configuration
inaccessible produit l'erreur normale de Symfony Mailer au moment de
l'envoi. Il n'y a aucun fallback vers un autre transport.

Les transports actifs sont sélectionnés par un `X-Transport` Symfony
éphémère inséré dans `MailSender` après lecture de `mails.transport`
par `ConfiguredMailSender`. Symfony retire ce header à l'envoi. Un seul
transport est utilisé par message. Aucune réécriture runtime de
`.env.local` ; aucune dépendance à un compte Brevo/Mailjet pour les tests
locaux. La valeur active est stockée en base par Settings et contrôlée
à l'enregistrement. Le choix vide provoque une erreur explicite avant
l'envoi ; le paramètre reste facultatif pendant le Setup.

Le Back déclare les transports nommés sous `framework.mailer.transports`.
Les transports locaux par défaut utilisent l'interface loopback SMTP :
Mailpit et MailHog sur `127.0.0.1:1025`, smtp4dev sur `127.0.0.1:25`.
Ces ports sont modifiables par configuration Symfony et ne préjugent
pas des ports réellement utilisés en Docker/CI. `smtp` utilise
`MAILER_DSN`. `mailtrap` utilise `MAILTRAP_DSN` ; l'exemple neutre
sans identifiants doit être remplacé par les secrets du compte concerné.

### Ajout de modules de transport tiers

Un module installé peut déclarer un provider implémentant
`MailTransportProviderInterface`, tagué
`symsvel.mails.transport_provider`. Le catalogue rejette les doublons et
identifiants malformés ; il fusionne les seuls providers **effectivement
chargés** avec les choix natifs. Le module fournisseur est responsable
de sa déclaration de transport nommé dans Symfony. Il ne suffit pas
qu'une option soit présente pour déclarer un serveur disponible.
Un choix retiré n'est pas remplacé silencieusement.

Tests : catalogue sans découverte système, définition Settings,
sélection X-Transport, absence de transport actif, compatibilité expéditeur,
compilation BO Settings et crash-test SMTP local XT.


### Couverture des providers et absence de sondage (16/11/2026)

`MailTransportCatalogTest` valide que les cinq options natives existent
sans qu'aucun serveur de test soit installé, qu'un module externe peut
déclarer un nom supplémentaire, et que les doublons ou noms invalides
sont refusés. L'interface d'extension ne permet pas de déclarer un DSN
par le navigateur BO. Le statut réseau des serveurs n'est jamais demandé.


## Fournisseur optionnel Brevo (17/11/2026)

Le module externe `symsvel-framework/module-brevo` dispose désormais d'une implémentation sur sa branche `dev`. Il implémente `MailTransportProviderInterface` et publie le choix nommé `brevo` dans `MailTransportCatalog`, sans modifier le catalogue natif ni les transports SMTP existants. Son bundle configure `framework.mailer.transports.brevo` et une factory Symfony dédiée qui récupère `brevo.api_key` depuis Settings pour déléguer au bridge officiel `symfony/brevo-mailer`. Les paramètres `mails.sender_email`, `mails.sender_name` et `mails.transport` restent entièrement gérés par Mails.

Ce fournisseur n'est **pas automatiquement installé** : le choix n'apparaît qu'une fois le module et sa recette chargés ; la publication de sa recette Flex est préparée sur `symsvel-recipes/dev` mais pas encore déployée. Le module Brevo n'effectue aucun sondage réseau ni fallback vers SMTP ou Mailpit. L'envoi demeure synchrone selon la configuration Messenger du Back. La CI du dépôt Brevo est verte ; compilation réelle des bundles et crash-test local utilisateur restent à réaliser. Cette note actualise les mentions historiques « Brevo futur/hors périmètre » figurant plus haut : elles décrivaient l'état du module Mails avant l'existence du provider optionnel, et non une restriction définitive.

## Contrat des avertissements de configuration (19/11/2026)

`MailsSettingDefinitionProvider` marque `sender_email` et `transport`
`required: true, blocking: false`. Le premier paramètre exige un e-mail
valide, le second une option du catalogue. `sender_name` demeure facultatif.
`SettingOnboarding` peut les classer dans `pending`, sans bloquer le Setup.
L’export `GET /apibo/settings` contient leurs indicateurs `required` et
`configured`, que `boAlerts` consomme déjà. Le shell garde les ACL
et rafraîchit les alertes sur `symsvel:alerts-changed`.

Les tests des définitions vérifient ce contrat ; validation restante en CI et
CT XT avec paramètres manquants puis renseignés.

## Audit des dépendances

La QA PHP exécute `composer audit --locked` après installation. Aucun avis n'est exclu ; un audit vert ne remplace ni les tests ni le CT.

## Design System BO (2026-12-29)

FR : Le BO réutilise les panneaux, barres d'actions et jetons de saisie natifs. L'éditeur visuel est partagé BO/App : les sources et tests restent strictement identiques, avec les jetons de l'hôte et les valeurs de repli portables existantes. Les couleurs de représentation du bouton e-mail et le fond blanc de l'aperçu restent indépendants du thème BO ; aucun changement du HTML généré ni du sandbox. Utiliser le BO natif mis à jour avant la synchronisation du module (`symsvel update bo`, puis `symsvel update`). CT visuel clair/sombre et responsive requis.

EN: BO reuses native panels, action bars and form tokens. The visual editor is shared by BO/App: sources and tests remain identical, using host tokens with existing portable fallbacks. The mail button representation and white preview background remain independent of the BO theme; no generated HTML or sandbox changes. Update the native BO before synchronizing the module (`symsvel update bo`, then `symsvel update`). Light/dark and responsive visual crash tests are required.

## Design System BO — formulaires / forms (29/12/2026)

FR : Les champs natifs de l’éditeur BO utilisent `bo-control` et `bo-label`. VisualMailEditor partagé avec App, l’iframe de prévisualisation isolée, et les cases d’héritage gardent leur fonctionnement et leur style spécialisé. Les styles génériques sont fournis par le BO `dev`. API, validation métier et traductions FR/EN inchangées.

EN: Native BO editor fields use `bo-control` and `bo-label`. The shared App VisualMailEditor, isolated preview iframe and inheritance checkboxes retain their behaviour and specialized styles. The generic styles are supplied by the BO `dev` host. APIs, business validation and FR/EN dictionaries are unchanged.
