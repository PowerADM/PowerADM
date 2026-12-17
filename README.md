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

The image is published as [`poweradm/poweradm`](https://hub.docker.com/r/poweradm/poweradm)
for `linux/amd64` and `linux/arm64`. It expects a reachable MariaDB database and PowerDNS API.

Put `APP_SECRET` (a randomly generated secret), `DATABASE_URL`, `PDNS_API_URL`, and `PDNS_API_KEY`
in `.env.docker.local`, using unquoted `NAME=value` lines for Docker's `--env-file`.
Add the `OIDC_*` settings from [`.env`](.env) if using OIDC. Replace `1.2.3` with the version you want to run:

```bash
docker run --rm --env-file .env.docker.local poweradm/poweradm:1.2.3 php bin/console doctrine:migrations:migrate --no-interaction
docker run --rm -it --env-file .env.docker.local poweradm/poweradm:1.2.3 php bin/console padm:user:create admin
docker run --rm --env-file .env.docker.local poweradm/poweradm:1.2.3 php bin/console padm:user:set-role admin ROLE_ADMIN
docker run -d --name poweradm --env-file .env.docker.local -p 127.0.0.1:8080:80 poweradm/poweradm:1.2.3
```

Open `http://localhost:8080` and sign in. Use database and API hostnames reachable from the container.

#### Publishing

Create the `poweradm/poweradm` repository on Docker Hub. In the GitHub repository's
**Settings → Secrets and variables → Actions**, set the repository variable `DOCKERHUB_USERNAME`
and the repository secret `DOCKERHUB_TOKEN` to a Docker Hub access token with write access to that repository.
Pull requests build without publishing. Pushing a stable version tag such as `v1.2.3`
publishes `poweradm/poweradm:1.2.3` and `poweradm/poweradm:latest`.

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
