# Galette
## Free your association management! / Libérez la gestion de votre association !

[![GitHub license](https://img.shields.io/github/license/galette/galette.svg)](https://github.com/galette/galette/blob/master/galette/docs/COPYING)
[![Build Status](https://github.com/galette/galette/actions/workflows/ci-linux.yml/badge.svg)](https://github.com/galette/galette/actions/workflows/ci-linux.yml)
[![Translation status](https://hosted.weblate.org/widgets/galette/-/galette/svg-badge.svg)](https://hosted.weblate.org/engage/galette/?utm_source=widget)
[![Docker pulls](https://img.shields.io/docker/pulls/galette/galette.svg?logo=docker&logoColor=white)](https://hub.docker.com/r/galette/galette)

### English

[![Download most recent Galette release (1.3.5)](https://img.shields.io/badge/1.3.5-Latest_Galette-ffb619.svg?logo=php&logoColor=white&style=for-the-badge)](https://galette.eu/download/galette-1.3.5.tar.bz2)
[![Download Galette development (nightly) build](https://img.shields.io/badge/nightly-Galette_development-ffb619.svg?logo=php&logoColor=white&style=for-the-badge)](https://galette.eu/download/galette-dev.tar.bz2)

Galette is a membership management web application towards non profit organizations; released under GPLv3.
You'll find a [detailled description on Galette's website](https://galette.eu/site/about/).

* website: https://galette.eu
* bugs: https://github.com/galette/galette/issues
* ideas and votes: https://ideas.galette.eu
* mailing list: https://lists.mailman3.com/postorius/lists/galette-users.mailman3.com/
* chat rooms (Matrix, Discord, IRC): https://galette.eu/site/contact/#instant-messaging
* documentation: https://doc.galette.eu/en/develop
* contributing code: https://apidoc.galette.eu/en/develop/development.html
* plugins development: https://apidoc.galette.eu/en/develop/plugins.html
* translation: https://hosted.weblate.org/engage/galette/ - https://hosted.weblate.org/projects/galette/

To use Galette, you can either:

* download latest stable version available from [Galette website](https://galette.eu)
* use the [nightly build](https://galette.eu/download/galette-dev.tar.bz2) to test new features
* run the [Docker image](https://hub.docker.com/r/galette/galette): `docker pull galette/galette` (also on [ghcr.io](https://github.com/galette/docker/pkgs/container/galette))
* use [Galette source code from repository](https://doc.galette.eu/en/develop/source_code.html) (make sure you install third party dependencies), this solution requires some technical skills
  * after checkout, `bin/serve` can brings up a ready-to-test instance, database included

This project is tested with BrowserStack

### Français

[![Télécharger la version de Galette la plus récente (1.3.5)](https://img.shields.io/badge/1.3.5-Dernière_Galette-ffb619.svg?logo=php&logoColor=white&style=for-the-badge)](https://galette.eu/download/galette-1.3.5.tar.bz2)
[![Télécharger la version de développement (nighly) de Galette](https://img.shields.io/badge/nightly-Galette_développement-ffb619.svg?logo=php&logoColor=white&style=for-the-badge)](https://galette.eu/download/galette-dev.tar.bz2)

Galette est un outil de gestion d’adhérents et de cotisations en ligne à destination des associations, sous license GPLV3.
Vous trouverez une [description détaillée sur le site web de Galette](https://galette.eu/site/fr/a-propos/).

* site web : https://galette.eu
* bogues : https://github.com/galette/galette/issues
* idées et votes : https://ideas.galette.eu
* liste de diffusion : https://lists.mailman3.com/postorius/lists/galette-users.mailman3.com/
* salons de discussion (Matrix, Discord, IRC) : https://galette.eu/site/fr/contact/#discussions-instantanées
* documentation : https://doc.galette.eu/fr/develop
* contribuer au code (en anglais) : https://apidoc.galette.eu/en/develop/development.html
* développement de plugins (en anglais) : https://apidoc.galette.eu/en/develop/plugins.html
* traduction : https://hosted.weblate.org/engage/galette/ - https://hosted.weblate.org/projects/galette/

Pour utiliser Galette, vous pouvez, au choix :

* télécharger la dernière version stable depuis le [site web de Galette](https://galette.eu)
* utiliser [l'archive quotidienne (nightly build)](https://galette.eu/download/galette-dev.tar.bz2) pour tester les nouvelles fonctionnalités
* lancer l'[image Docker](https://hub.docker.com/r/galette/galette) : `docker pull galette/galette` (aussi sur [ghcr.io](https://github.com/galette/docker/pkgs/container/galette))
* utiliser [le code source de Galette depuis le dépôt](https://doc.galette.eu/fr/develop/source_code.html) (assurez-vous d'installer les bibliothèques tierces), cette solution requiert quelques compétences techniques
  * après la copie, `bin/serve` pourra monter une instance prête à tester, base de données comprise
