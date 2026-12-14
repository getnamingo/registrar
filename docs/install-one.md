# Namingo One in registrar mode

Namingo One is the integrated panel and API from [getnamingo/reseller](https://github.com/getnamingo/reseller). The Namingo Registrar entry points delegate to the original deployment scripts, selecting registrar mode automatically without changing the service, database or filesystem layout. Namingo One retains its [own license and commercial-use terms](https://github.com/getnamingo/reseller#license).

## Fresh installation

On a fresh Ubuntu 26.04 or Debian 13 systemd host, point separate panel and API DNS names at the server and allow inbound TCP 80/443. Run as root:

```bash
bash <(wget -qO- https://namingo.org/registrar-install.sh)
```

Select **4) Namingo One**. The canonical installer asks you to accept its license, enter both hostnames, the administrator username and wallet currency, confirm the summary, and set a password. It installs the complete Namingo One stack with `PLATFORM_MODE=registrar`. No legacy FOSSBilling, WHMCS, or `/opt/registrar` services are installed by this case.

To preselect the platform (the remaining setup is interactive):

```bash
NAMINGO_BILLING_SYSTEM=one bash <(wget -qO- https://namingo.org/registrar-install.sh)
```

For a private lab, pass `--dev` to use Caddy's internal HTTPS issuer. For installation from a local archive, save the registrar installer alongside `reseller-main.zip` and run `bash install.sh local` (optionally with `--dev`). The ZIP must contain the upstream deploy script with registrar-mode support and the complete `reseller-main/` tree.

After installation, configure registry connections, TLD permissions, prices, billing and other settings in the panel. Follow the [canonical installation and configuration guide](https://github.com/getnamingo/reseller/blob/main/docs/install.md) and [panel guide](https://github.com/getnamingo/reseller/blob/main/docs/panel.md).

## Upgrades

Use the same public registrar upgrade command:

```bash
bash <(wget -qO- https://namingo.org/registrar-upgrade.sh)
```

The script detects the Namingo One layout at `/opt/namingo-reseller-api` and invokes the canonical upgrader with registrar-mode verification. It upgrades from current Namingo One main, using its normal application/database backups, locked Composer dependencies, migrations and readiness checks. Existing `.env` settings, accounts and registry configuration are preserved. It refuses to convert an installation configured in reseller mode.

If both a legacy `/opt/registrar` and a Namingo One installation exist, select `--one` or `--legacy` explicitly. For a saved upgrader and adjacent source ZIP, run `bash upgrade.sh --one local`. The legacy registrar's `--target` option does not apply to Namingo One.

The canonical backup location is `/var/backups/namingo-reseller`. See the [upstream recovery instructions](https://github.com/getnamingo/reseller/blob/main/docs/install.md) for restore procedures. This is an in-place upgrade, not a migration between billing platforms.
