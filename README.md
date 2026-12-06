# SymSvel Mails

<!-- symsvel-brand:start -->
<p align="center">
  <a href="https://symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/mark.png" alt="SymSvel Framework" width="48"></a>
  &nbsp;&nbsp;
  <a href="https://doc.symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/zeko.webp" alt="Zeko, le gecko SymSvel" width="88"></a>
</p>
<p align="center"><a href="https://symsvel.com/">Site officiel</a> · <a href="https://doc.symsvel.com/">Documentation développeur</a></p>
<!-- symsvel-brand:end -->

> [!IMPORTANT]
> **Vous souhaitez utiliser SymSvel ? Rendez-vous sur [SymSvel CLI](https://github.com/Symsvel-Framework/symsvel-cli).** Ce dépôt est un **composant du framework**, pas un point d'installation autonome. Création de projets, installation des modules et mises à jour passent par la CLI. Les éventuelles commandes Composer, npm ou Symfony décrites ci-dessous concernent le travail des mainteneurs, sauf indication explicite contraire.

> [!WARNING]
> **SymSvel est en cours de développement.** Les fonctionnalités et procédures peuvent évoluer ou présenter des anomalies. **Utilisation à vos risques et périls.**

Module natif de configuration, rendu, personnalisation et envoi des e-mails transactionnels. Le BO propose l'édition des modèles autorisés, l'apparence globale, les aperçus et les tests. L'App propose les préférences individuelles des comptes éligibles, avec expéditeur vérifié et transport plateforme ou SMTP individuel autorisé. Auth et GDPR conservent leur circuit système ; les modules métier optent explicitement pour le rendu contextuel.

Native transactional email configuration, rendering, customization and delivery. BO provides authorized template editing, global appearance, previews and self-tests. Eligible App accounts can customize their own preferences, with verified sender and platform or approved individual SMTP delivery. Auth and GDPR retain their system delivery path; business modules explicitly opt into contextual rendering.

Documentation courante : [développeur FR](docs/dev/guides/mail-customization.md), [EN](docs/dev/guides/mail-customization.en.md), [administration FR](docs/admin/index.md), [EN](docs/admin/mail-customization.en.md). Qualification automatisée des quatre SGBD, des interfaces et du Back assemblé réussie au lot 11D ; CT et promotion stable encore requis.

---

## Intégration continue GitHub-hosted (22/11/2026)

Le workflow public `.github/workflows/qa.yml` utilise désormais **GitHub-hosted Ubuntu 24.04** au lieu des runners Docker du mainteneur. Les tests Composer et PHP 8.4 restent actifs. Les tests d'interface installent Chromium et ses dépendances système lorsque nécessaire.

Les runners auto-hébergés sont réservés à `symsvel-packages` et `symsvel-recipes`, qui restent privés. Une CI verte ne dispense pas des crash-tests locaux.

## Licence MIT et contributions

Ce dépôt est distribué sous [licence MIT](LICENSE). Le code peut être utilisé, modifié et redistribué, y compris dans des projets commerciaux ou propriétaires, dans les conditions de cette licence (notamment la conservation de la notice de copyright et de licence).

**Contribuer :** créer un fork, puis proposer une pull request vers `dev` lorsque cette branche existe, sinon vers la branche par défaut. Expliquer la modification et fournir les tests et la documentation concernés. Les mainteneurs conservent la maîtrise des revues, des validations (CI et crash-tests), de l'intégration et des releases officielles. Une PR ne garantit pas son acceptation.

**Versions officielles :** seules les versions diffusées par l'organisation [Symsvel-Framework](https://github.com/Symsvel-Framework) sont officielles. Les forks sont libres sous MIT, mais ne doivent pas être présentés comme officiellement approuvés par les mainteneurs. Cette distinction n'ajoute aucune restriction aux droits accordés par la licence MIT sur le code.

## Participer et soutenir le projet

SymSvel est un projet en cours de développement. Pour contribuer, proposer une amélioration ou échanger avec le mainteneur : **[xavier@xavier-tezza.fr](mailto:xavier@xavier-tezza.fr)**.

SymSvel vous est utile et vous souhaitez me remercier ? **Offrez-moi une bière ! 🍺** (lien PayPal à compléter avant l'ouverture publique).

## Promotion stable (24/11/2026)

Les contraintes Composer de publication sont stables (`^1.0`), sans modifier le canal `dev`. Publier après les dépendances, leur indexation et les CI vertes. CT stable distinct.

### Dépendance temporaire du chantier App / Temporary App work dependency

Sur `dev`, Settings reste requis en `dev-dev` pour son contrat de valeurs par défaut et ses lectures persistées. Avant publication stable, remplacer cette contrainte par la version minimale stable qualifiée.

On `dev`, Settings remains required as `dev-dev` for its default-value contract and persisted reads. Before a stable release, replace this constraint with the qualified minimum stable version.

## Promotion stable décembre 2026 / December 2026 stable promotion

FR : la distribution stable utilise des contraintes Composer sémantiques pour les contrats qualifiés, sans dépendance de développement obligatoire. Les versions minimales de cette promotion sont : `module-settings: ^1.0.3`. Le canal dev conserve son processus de qualification native. La CI de cette PR doit résoudre les tags réels avant merge ; aucun contournement de stabilité.

EN: the stable distribution uses semantic Composer constraints for qualified contracts, with no mandatory development dependency. The minimum versions for this promotion are listed above. The dev channel retains its native qualification process. This PR must pass CI against the actual tags before merge; no stability bypass.
