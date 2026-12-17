# PowerADM

## About
PowerADM is a Symfony-based PowerDNS administration tool. It is designed to be a simple, easy-to-use, and lightweight tool for managing PowerDNS servers.

This project is still in the early stages of development and is not yet ready for production use.

## Features
- Forward and reverse DNS zone management
- Zone templates
- User management with per zone permissions and roles
  - Authentication:
	- Local
	- OIDC
- Audit Log
- View PowerDNS statistics and server configuration

## Installation

### Docker
TBD

### Manual Installation

#### Requirements
 - PHP 8.2 or later
 - Composer
 - MariaDB (other DBMS may work but are untested)

#### Installation
```bash
composer create-project poweradm/poweradm path/to/install
```

Configure the database and PowerDNS connection, then run `php bin/console doctrine:migrations:migrate`
and create a local administrator with `php bin/console padm:user:create admin` (the password is prompted interactively),
followed by `php bin/console padm:user:set-role admin ROLE_ADMIN`.

If you previously ran the unreleased migrations, use a new, empty application database for the initial migration.

OIDC accounts are keyed by the configured discovery URL and the verified subject. Keep the discovery URL stable
for the same provider and use a distinct URL if changing to a different issuer.

## Contributing
Pull requests are welcome. For major changes, please open an issue first to discuss what you would like to change.

Please make sure to update tests as appropriate.
