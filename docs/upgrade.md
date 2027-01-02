# Namingo Registrar Upgrade Guide

## Upgrade

Namingo Registrar v1.2.3 and later and Namingo One use the universal upgrade script:

```bash
bash <(wget -qO- https://namingo.org/registrar-upgrade.sh)
```

The script automatically detects your installation type.

## Upgrade to Namingo Registrar v1.2.0–v1.2.13

### Step 1: Billing Platform Requirements

Ensure your billing platform meets the minimum requirements for the target release:

| Namingo Registrar | WHMCS | FOSSBilling | Loom |
|---|---|---|---|
| v1.2.11–v1.2.13 | v9.1.3 | v0.8.9 | — |
| v1.2.9–v1.2.10 | v9.1.2 | v0.8.9 | — |
| v1.2.7–v1.2.8 | v9.0.9 | v0.8.8 | Latest |
| v1.2.6 | v9.0.9 | v0.8.7 | Latest |
| v1.2.5 | v9.0.8 | v0.8.6 | Latest |
| v1.2.4 | v9.0.6 | v0.8.6 | Latest |
| v1.2.0–v1.2.3 | v9.0.6 | v0.8.5 | Latest |

Older WHMCS versions may work but are not officially supported after December 31, 2026.

Follow your billing platform's official upgrade instructions and, where applicable, the **FOSSBilling Upgrade Path** below.

### Step 2: Upgrade Namingo Registrar

Download and run the corresponding upgrade script for your target release:

| Namingo Registrar | Command |
|---|---|
| v1.2.4–v1.2.13 | `./upgrade.sh` |
| v1.2.3 | `./update123.sh` |
| v1.2.2 | `./update122.sh` |
| v1.2.1 | `./update121.sh` |
| v1.2.0 | `./update120.sh` |

### Step 3: Upgrade Namingo Modules

Starting with v1.2.7, applicable modules and the Tide theme are upgraded automatically. The current universal upgrader also upgrades installed Namingo EPP profiles supported by the canonical installers and installed DNS modules, including the FOSSBilling DNS migration. Older upgrade scripts and unsupported/custom EPP modules still require manual upgrades.

Install, configure or upgrade the applicable modules as required by the release:

| Module | WHMCS | FOSSBilling | Required for |
|---|---|---|---|
| Registrar | [GitHub](https://github.com/getnamingo/whmcs-namingo-registrar) | [GitHub](https://github.com/getnamingo/fossbilling-registrar) | v1.2.0, v1.2.1, v1.2.5 |
| Contact Validation | [GitHub](https://github.com/getnamingo/whmcs-contact-validation) | [GitHub](https://github.com/getnamingo/fossbilling-contact-validation) | v1.2.0, v1.2.5 |
| EPP | [Download](https://namingo.org/whmcs-module) | [Download](https://namingo.org/foss-module/) | v1.2.0, v1.2.5–v1.2.13 |
| DNS | [GitHub](https://github.com/getnamingo/whmcs-dns) | [GitHub](https://github.com/getnamingo/fossbilling-dns) | v1.2.7–v1.2.13 |

For FOSSBilling, upgrades to v1.2.0 and v1.2.5 also require updating the following modules:

- [Validation](https://github.com/getnamingo/fossbilling-validation)
- [TMCH](https://github.com/getnamingo/fossbilling-tmch)
- [WHOIS](https://github.com/getnamingo/fossbilling-whois)
- [Contact](https://github.com/getnamingo/fossbilling-contact)

Follow the instructions provided with each module and verify that contact validation is functioning correctly where applicable.

### Step 4: Tide Theme Compatibility

This step is only required when upgrading to Namingo Registrar versions older than v1.2.7.

If you use the Tide theme and are upgrading FOSSBilling, ensure that the corresponding compatible theme version is installed:

| FOSSBilling | Required Tide version |
|---|---|
| v0.8.8 | v1.2.7 |
| v0.8.7 | v1.2.5 |
| v0.8.6 | v1.2.3 |

Follow the [Tide upgrade instructions](https://github.com/getnamingo/tide#upgrade) before returning your installation to production.

Skip this step if you do not use Tide or are not upgrading to one of the listed FOSSBilling versions.

## Versions older than v1.2.3

Run the following legacy upgrade scripts sequentially, starting from your installed version. **Do not skip versions.** Once you reach v1.2.3, use the universal upgrade system.

Back up your installation before upgrading.

| From | To | Upgrade script |
|---|---|---|
| v1.0.0/v1.0.1 | v1.0.2 | [update102.sh](update102.sh) |
| v1.0.2 | v1.0.3 | [update103.sh](update103.sh) |
| v1.0.3 | v1.0.4 | [update104.sh](update104.sh) |
| v1.0.4 | v1.0.5 | [update105.sh](update105.sh) |
| v1.0.5 | v1.1.0 | [update110.sh](update110.sh) |
| v1.1.0 | v1.1.1 | [update111.sh](update111.sh) |
| v1.1.1 | v1.1.2 | [update112.sh](update112.sh) |
| v1.1.2 | v1.1.3 | [update113.sh](update113.sh) |
| v1.1.3 | v1.1.4 | [update114.sh](update114.sh) |
| v1.1.4 | v1.1.5 | [update115.sh](update115.sh) |
| v1.1.5 | v1.1.6 | [update116.sh](update116.sh) |
| v1.1.6 | v1.1.7 | [update117.sh](update117.sh) |
| v1.1.7 | v1.2.0 | [update120.sh](update120.sh) |
| v1.2.0 | v1.2.1 | [update121.sh](update121.sh) |
| v1.2.1 | v1.2.2 | [update122.sh](update122.sh) |
| v1.2.2 | v1.2.3 | [update123.sh](update123.sh) |

## FOSSBilling Upgrade Path

> [!WARNING]
> This section applies to installations running older FOSSBilling releases (such as v0.7.x) together with Namingo Registrar.
>
> Before proceeding, ensure you have a complete backup of:
>
> - The FOSSBilling database
> - `/var/www`
> - `/opt/registrar`
>
> Do not continue unless you have verified that your backups can be restored.

> [!IMPORTANT]
> For the best compatibility and long-term support, consider upgrading your server to **PHP 8.5** before or shortly after completing the FOSSBilling upgrade process.
>
> Namingo Registrar v1.1.7 and future releases are tested primarily against PHP 8.5.

### Step 1: Upgrade FOSSBilling

First, upgrade FOSSBilling to v0.8.x by following the official FOSSBilling upgrade documentation:

https://docs.fossbilling.org/maintenance/updating/0-7-to-0-8/

Carefully review all requirements and post-upgrade actions described in the official documentation before continuing.

### Step 2: Upgrade the Tide Theme

Clone the latest Tide theme into a temporary directory:

```bash
cd /tmp
git clone https://github.com/getpinga/tide
```

> [!IMPORTANT]
> If you have customized the Tide theme, back up your changes before proceeding.
>
> To avoid overwriting your existing theme configuration, do **not** replace:
>
> `config/settings_data.json`

Copy the updated theme files manually, excluding `config/settings_data.json`.

After copying the files, ensure the correct permissions are applied:

```bash
chmod 755 /var/www/themes/tide/assets
chmod 755 /var/www/themes/tide/config/settings_data.json

chown www-data:www-data /var/www/themes/tide/assets
chown www-data:www-data /var/www/themes/tide/config/settings_data.json
```

### Step 3: Upgrade Namingo Modules

#### Validation Module

```bash
cd /tmp
git clone https://github.com/getnamingo/fossbilling-validation
mv fossbilling-validation/Validation /var/www/modules/
```

#### TMCH Module

```bash
cd /tmp
git clone https://github.com/getnamingo/fossbilling-tmch
mv fossbilling-tmch/Tmch /var/www/modules/
```

#### Whois Module

```bash
cd /tmp
git clone https://github.com/getnamingo/fossbilling-whois
mv fossbilling-whois/Whois /var/www/modules/
```

#### Contact Module

```bash
cd /tmp
git clone https://github.com/getnamingo/fossbilling-contact
mv fossbilling-contact/Contact /var/www/modules/
```

### Step 4: Upgrade Optional Modules

If you use the MOSAPI Monitor module:

```bash
cd /tmp
git clone https://github.com/getnamingo/fossbilling-mosapi-monitor
mv fossbilling-mosapi-monitor/Mosapimonitor /var/www/modules/
```

### Step 5: Upgrade DNS Module

```bash
cd /tmp

wget https://github.com/getnamingo/fossbilling-dns/releases/download/v1.2.1/fossbilling-dns-v1.2.1.tar.gz

tar xzf fossbilling-dns-v1.2.1.tar.gz

cd fossbilling-dns-v1.2.1

mv Servicedns /var/www/modules/
```

### Step 6: Verify Installation

After all upgrades are complete:

1. Log in to the FOSSBilling administration panel.
2. Verify that all Namingo modules load correctly.
3. Check the FOSSBilling activity log for errors.
4. Confirm domain registration, renewal, transfer, DNS, and WHOIS functionality.
5. Review your web server and PHP logs for any warnings.

Once these checks have passed, you may continue with the standard Namingo Registrar upgrade process.