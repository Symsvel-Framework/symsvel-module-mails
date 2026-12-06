# Mails : administration

Le module Mails fournit dans Settings :
- Adresse e-mail expéditrice.
- Nom affiché de l'expéditeur.
- **Transport actif**, au moyen d'un menu déroulant.

Les choix natifs sont **SMTP personnalisé**, **Mailpit**, **MailHog**,
**smtp4dev** et **Mailtrap**. Une seule option est active à la fois.
Il s'agit de propositions statiques : SymSvel ne recherche pas les
services installés sur le poste, ne les installe pas et ne vérifie pas
qu'ils sont démarrés. Le développeur configure et démarre lui-même son
serveur SMTP, et renseigne `MAILER_DSN` ou `MAILTRAP_DSN` si besoin.

Lorsqu'un serveur sélectionné ne répond pas, Symfony Mailer renvoie
l'erreur normale de livraison. Aucun envoi n'est basculé vers un
autre transport sans l'accord de l'administrateur.

Les options d'autres fournisseurs sont ajoutées au menu uniquement
par leurs modules de transport effectivement installés, sans sonder
les services externes. Les comptes fournisseurs et secrets de transport
ne sont jamais exposés dans le dropdown.

Pour un CT local, lancer soi-même Mailpit, choisir **Mailpit** dans
Settings et définir l'expéditeur. Le port local par défaut est
`127.0.0.1:1025`, configurable dans Symfony.

## Alertes de configuration Mails (19/11/2026)

L’adresse e-mail expéditrice (`mails.sender_email`) et le choix du transport
(`mails.transport`) sont désormais marqués **requis pour utiliser l’envoi
d’e-mails**, mais restent **non bloquants pour installer SymSvel**. Le nom
affiché de l’expéditeur demeure facultatif. Le système d’alertes existant
de Settings affiche dans la barre supérieure du BO une alerte pour chaque
paramètre requis non renseigné, puis actualise le compteur après validation
sans recharger la page.

Un transport déclaré n’est pas une preuve de disponibilité du serveur SMTP.
Les alertes vérifient seulement la présence des valeurs de configuration,
pas la livraison effective. Aucun nouveau service d’onboarding ni dépendance
de transport n’est ajouté.

## Personnalisation des e-mails

L'écran **E-mails** est accessible aux comptes autorisés par mails.list. Choisissez un modèle et une langue, consultez les variables disponibles et les parties obligatoires, puis désactivez l'héritage pour modifier un champ. Les variables s'insèrent dans le champ cible ; les liens obligatoires doivent rester fonctionnels. Les modèles sans contrat de personnalisation sont en lecture seule. La restauration nécessite mails.templates:reset et l'édition mails.templates:edit.

L'espace Apparence globale, modifiable via mails.appearance:edit, configure header/footer, logo HTTPS et couleurs. Les deux formats de header/footer sont nécessaires. La configuration du transport reste dans Settings. Le bouton de sauvegarde ne déclenche aucun envoi. L'aperçu et l'envoi de test sont disponibles sur le chantier qualifié, en attente de publication stable.

### Liens et boutons d'action

Dans le corps HTML, ajoutez un lien en renseignant son libellé et son URL (ou variable URL) puis choisissez son affichage classique ou bouton. Placez le curseur dans un lien existant pour le convertir. Le bouton reprend automatiquement la couleur d'accent globale et ne possède aucun réglage de style individuel. Conservez les liens obligatoires dans la version texte brut.

### Édition visuelle

Le corps HTML dispose d'un mode visuel léger et d'un mode source. Sélectionnez le texte à mettre en forme, ou placez le curseur pour insérer une variable ou un lien. Le collage conserve uniquement le texte ; les styles externes ne sont pas importés. Les contenus non compatibles restent intacts et peuvent être consultés/modifiés en mode source. La couleur réelle des boutons sera visible dans l'aperçu serveur.

### Prévisualisation

Le bouton Prévisualiser affiche le brouillon, son objet et ses versions HTML/texte avec des données fictives. Aucun enregistrement ou envoi. Les ressources externes (dont le logo) sont bloquées dans l'aperçu pour éviter les requêtes vers des tiers. Le rendu du mail réel les conserve. Corrigez les erreurs signalées avant enregistrement.

### Envoi de test

Après prévisualisation, le droit mails.test:send permet de vous envoyer un e-mail de test à l'adresse vérifiée de votre propre compte BO, via le transport configuré. Confirmez l'action ; l'objet est préfixé [TEST]. Aucun destinataire libre, aucune sauvegarde du brouillon. Trois tentatives par minute et par compte ; vérifiez votre boîte après acceptation. Le fournisseur natif Auth/Admins vérifie que le compte est actif et son adresse vérifiée.

### Modifications simultanées

Si un autre administrateur a enregistré ou restauré le même contenu depuis son ouverture, votre sauvegarde est refusée et votre brouillon reste affiché. Copiez les modifications utiles, rechargez le modèle ou l'apparence puis appliquez-les à la version récente. Aucune sauvegarde forcée ni fusion automatique.

### Interruption réseau

Si une sauvegarde ou une restauration est acceptée mais que la relecture échoue, le BO conserve le contenu affiché en lecture seule et distingue la confirmation de l'écriture de l'erreur réseau. Actualisez pour récupérer les droits et la nouvelle révision avant toute nouvelle modification.

### Autorisations App

Deux paramètres sont déclarés dans le groupe Mails de Settings : activer la personnalisation des e-mails dans l'App et autoriser la personnalisation du transport. Tous deux sont désactivés par défaut. Sans personnalisation App, aucun transport individuel n'est autorisé. Avec personnalisation mais sans transport individuel, les comptes utiliseront obligatoirement le transport de la plateforme. L'onglet E-mails du profil apparaît pour les comptes actifs vérifiés ayant au moins un modèle métier autorisé ou lorsque les deux interrupteurs autorisent le transport individuel.

Pour les adresses individuelles sur le transport global, renseignez les domaines autorisés dans Settings > Mails (format transport:domaine, séparés par des virgules). N'autorisez que les domaines réellement configurés chez votre fournisseur. Une liste vide interdit l'expédition avec une adresse individuelle, sans empêcher les autres personnalisations. Fonctionnalité App en cours de qualification.

### Transport individuel App (qualification en cours)

Lorsque les deux interrupteurs sont actifs, la section Transport permet de sauvegarder un SMTP authentifié (465/TLS ou 587/STARTTLS), de le tester avec l'expéditeur personnel vérifié et d'activer explicitement le résultat. Le test part vers la boîte de connexion vérifiée. Modifier la configuration ou l'expéditeur impose une nouvelle qualification ; un transport sélectionné devenu invalide bloque l'envoi au lieu de changer silencieusement de transport. Désactiver le transport individuel au BO impose le circuit plateforme avec ses autorisations d'expéditeur, sans effacer les préférences. Les e-mails système restent sur le circuit natif. Avant mise en production, HTTPS, APP_DEBUG=0, exclusion des corps sensibles des logs, limites de durée et filtrage réseau sortant sont obligatoires. Cette fonctionnalité reste en qualification, non publiée.

Les modèles et l'apparence App restent réservés aux comptes ayant au moins un modèle métier autorisé. Avec les deux interrupteurs actifs, les sections Expéditeur et Transport restent disponibles indépendamment du catalogue. Un retrait de droit bloque les opérations correspondantes sans effacer les préférences. L'envoi de test BO délègue désormais à l'identité native Admins via Auth : compte actif, adresse vérifiée, invitation terminée. Les six modèles Auth sont éditables au BO ; le texte conditionnel d'inactivité GDPR demeure natif.

Le SMTP individuel exige en plus une autorisation de déploiement : SYMSVEL_APP_SMTP_DESTINATIONS contient les serveurs et ports autorisés, sous forme hôte:port séparés par virgule. Vide ou invalide, aucun envoi individuel n'est possible. Exemple smtp.example.com:587. Le développeur configure cette liste dans l'environnement du backend, puis recharge le runtime. Les transports plateforme existants ne sont pas concernés. La plateforme doit également limiter les connexions sortantes et la durée totale des requêtes.

### Qualification avant publication

Vérifier sur Choralys --dev : sauvegarde et restauration BO, réception réelle Auth, modèle App métier autorisé, expéditeur vérifié, test puis activation SMTP, désactivation BO, perte des droits et purge GDPR. Sans module métier éligible, les sections Modèles et Apparence restent absentes. Les sections Expéditeur et Transport sont accessibles lorsque les deux interrupteurs sont actifs. Ne pas installer de fixture CI en production.


### Alertes de personnalisation

Une surcharge globale incompatible apparaît dans les alertes du BO pour les comptes autorisés à consulter E-mails. Ouvrez E-mails, sélectionnez le modèle et la langue ou l'apparence indiqués, corrigez ou restaurez selon vos droits. L'alerte disparaît après correction et actualisation native. Les contenus ne sont pas supprimés automatiquement ; les erreurs dépendant de valeurs réelles restent dans les logs techniques.

### Conditions d'exploitation du SMTP individuel

N'activez pas le transport individuel tant que le développeur et l'hébergeur n'ont pas validé la [qualification réseau, durée et sécurité](../dev/guides/mail-customization.md#qualification-des-conditions-dexploitation-smtp-individuel-03122026). Le timeout socket de 8 secondes n'est pas une durée maximale d'envoi. En l'absence de garanties, laissez ce transport désactivé et sa liste de destinations vide. La personnalisation App et le transport plateforme ne nécessitent pas cette activation. Un test accepté doit être vérifié dans la boîte de réception ; après une interruption, ne relancez pas automatiquement.


**Environnement :** Mailpit, MailHog, smtp4dev et Mailtrap (sandbox) sont proposés uniquement en `APP_ENV=dev`. En production, choisissez SMTP ou un fournisseur réel installé. Une ancienne valeur de test est refusée à l'envoi jusqu'à correction, sans bascule automatique. L'offre individuelle App suit cette règle dans le chantier en cours (raccordement à qualifier).


Dans le profil App, le transport projet est hérité par défaut. Choisissez un fournisseur proposé par le serveur, enregistrez les paramètres, testez et activez explicitement. Désactiver conserve la configuration individuelle ; Restaurer les valeurs par défaut l'efface. Les transports de test en dev réutilisent les services du projet sans demander de paramètres réseau. Brevo individuel est disponible sur dev avec le module Brevo compatible. La qualification automatisée est verte ; les CT et l'envoi réel restent à valider avant publication.
