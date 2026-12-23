# PHP Server Monitor v3.7.0

**PHP Server Monitor** est une application web de supervision de serveurs, services et sites web. Elle vérifie régulièrement leur disponibilité, enregistre les temps de réponse et l'historique de disponibilité, et envoie des alertes en cas de problème.

Dépôt : <https://github.com/tniaina1994-bit/phpservermon_v3.7.0>

## Fonctionnalités

- Supervision de serveurs et de sites web (TCP/service, ping, HTTP/HTTPS, vérification de contenu et de code HTTP).
- Surveillance DNS (type d'enregistrement configurable), expiration des certificats SSL, temps de réponse maximal et intervalle de vérification par serveur.
- Historique de disponibilité et graphiques de latence.
- Notifications par e-mail, SMS, Discord, Pushover, Telegram, Webhook et Jabber.
- Gestion des utilisateurs avec deux niveaux d'accès (administrateur et utilisateur standard).
- Journalisation des incidents, des alertes et des actions.
- Tâche cron configurable pour lancer les vérifications automatiquement.
- Interface web responsive, avec traduction française disponible.
- **Base de données multi-driver** : PostgreSQL et MySQL/MariaDB.
- Compatible **PHP 8.2 à 8.5**.

## Prérequis

- Serveur web (Apache, Nginx, etc.)
- PHP 8.2 ou supérieur (8.2 à 8.5 supportés)
- Une base de données **PostgreSQL** ou **MySQL/MariaDB**
- Extensions PHP :
  - `curl`, `ctype`, `filter`, `hash`, `json`, `libxml`, `openssl`, `pdo`, `pcre`, `sockets`, `xml`
  - `pdo_pgsql` pour PostgreSQL **ou** `pdo_mysql` pour MySQL/MariaDB

## Installation

La méthode d'installation reste la même : configuration manuelle de `config.php` puis lancement de l'assistant web `install.php`.

### 1. Installer les dépendances (installation depuis les sources)

```bash
php composer.phar install
```

### 2. Configurer la base de données

Copier `config.php.sample` vers `config.php`, puis renseigner les paramètres :

```php
<?php
define('PSM_DB_PREFIX', 'psm_');
define('PSM_DB_TYPE', 'pgsql'); // pgsql, mysql ou auto
define('PSM_DB_USER', 'db_user');
define('PSM_DB_PASS', 'db_pass');
define('PSM_DB_NAME', 'db_name');
define('PSM_DB_HOST', 'localhost');
define('PSM_DB_PORT', '5432'); // 5432 pour PostgreSQL, 3306 pour MySQL/MariaDB
define('PSM_BASE_URL', '');
```

`PSM_DB_TYPE` accepte `pgsql`, `mysql` ou `auto`. Si la constante est absente d'un ancien fichier `config.php`, le driver est détecté automatiquement.

### 3. Lancer l'installation

Ouvrir `install.php` dans le navigateur et suivre les étapes. L'assistant crée les tables, les données par défaut et le compte administrateur.

## Cron

Pour que la supervision soit automatique, exécuter régulièrement :

```bash
php cron/status.cron.php
```

Exemple de crontab toutes les 5 minutes :

```cron
*/5 * * * * /usr/bin/php /chemin/vers/phpservermon/cron/status.cron.php
```

## Mise à niveau

Remplacer tous les fichiers sauf `config.php`, ouvrir `install.php` et suivre les étapes de mise à niveau. Les migrations fonctionnent avec PostgreSQL et MySQL/MariaDB.

## Sécurité

- Ne jamais versionner `config.php` : il contient les identifiants de la base de données. Le fichier est déjà ignoré par `.gitignore`.
- Utiliser des mots de passe forts et restreindre l'accès à `install.php` une fois l'installation terminée.

## Licence

PHP Server Monitor est distribué sous licence **GNU GPL v3**. Voir `LICENSE`.

Basé sur PHP Server Monitor — <https://www.phpservermonitor.org/>.
