# Namingo Registrar Upgrade Guide

## Universal Upgrade System

Namingo Registrar v1.2.3 and later use the universal upgrade script for FOSSBilling, WHMCS and custom deployments. Namingo One installations use the same public entry point but are automatically routed to the canonical Namingo One upgrader; the legacy version and migration rules do not apply. See [Namingo One installation and upgrades](install-one.md).

To upgrade from v1.2.3 or any later version to the latest release:

```bash
bash <(wget -qO- https://namingo.org/registrar-upgrade.sh)
```

## Versions older than v1.2.3

> Older installations must use the legacy sequential upgrade scripts until they reach v1.2.3.
>
> Upgrade scripts **must be run sequentially** without skipping versions.
>
> For example, to upgrade from **v1.2.1** to **v1.2.3**, first run the **v1.2.2** upgrade, then the **v1.2.3** upgrade. After reaching v1.2.3, use the universal upgrade system for all subsequent releases.

- v1.2.2 to v1.2.3 - download and run the [update123.sh](update123.sh) script.

- v1.2.1 to v1.2.2 - download and run the [update122.sh](update122.sh) script.

- v1.2.0 to v1.2.1 - download and run the [update121.sh](update121.sh) script.

- v1.1.7 to v1.2.0 - download and run the [update120.sh](update120.sh) script.

- v1.1.6 to v1.1.7 - download and run the [update117.sh](update117.sh) script.

- v1.1.5 to v1.1.6 - download and run the [update116.sh](update116.sh) script.

- v1.1.4 to v1.1.5 - download and run the [update115.sh](update115.sh) script.

- v1.1.3 to v1.1.4 - download and run the [update114.sh](update114.sh) script.

- v1.1.2 to v1.1.3 - download and run the [update113.sh](update113.sh) script.

- v1.1.1 to v1.1.2 - download and run the [update112.sh](update112.sh) script.

- v1.1.0 to v1.1.1 - download and run the [update111.sh](update111.sh) script.

- v1.0.5 to v1.1.0 - download and run the [update110.sh](update110.sh) script.

- v1.0.4 to v1.0.5 - download and run the [update105.sh](update105.sh) script.

- v1.0.3 to v1.0.4 - download and run the [update104.sh](update104.sh) script.

- v1.0.2 to v1.0.3 - download and run the [update103.sh](update103.sh) script.

- v1.0.0/v1.0.1 to v1.0.2 - backup registrar, download and run the [update102.sh](update102.sh) script.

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

## Upgrade to Namingo Registrar v1.2.13

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.1.3 or later. WHMCS v8.13.9 and v9.0.11 may still work, but neither version will be officially supported after December 31, 2026. Continued use will be at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.9 or later before proceeding.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.13

Download and run the **v1.2.13** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.12

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.1.3 or later. WHMCS v8.13.9 and v9.0.11 may still work, but neither version will be officially supported after December 31, 2026. Continued use will be at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.9 or later before proceeding.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.12

Download and run the **v1.2.12** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.11

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.1.3 or later. WHMCS v8.13.9 and v9.0.11 may still work, but neither version will be officially supported after December 31, 2026. Continued use will be at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.9 or later before proceeding.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.11

Download and run the **v1.2.11** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.10

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.1.2 or later. WHMCS v8.13.8 and v9.0.10 may still work, but neither version will be officially supported after December 31, 2026. Continued use will be at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.9 or later before proceeding.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.10

Download and run the **v1.2.10** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.9

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.1.2 or later. WHMCS v8.13.8 and v9.0.10 may still work, but neither version will be officially supported after December 31, 2026. Continued use will be at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.9 or later before proceeding.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.9

Download and run the **v1.2.9** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.8

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirements:

- **WHMCS:** v9.0.9 or later. WHMCS v8.13.7 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** You must upgrade to v0.8.8 or later before proceeding.
- **Loom:** Latest available version.

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.8

Download and run the **v1.2.8** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP and DNS Module(s)

Upgrade the Namingo EPP and DNS modules for your billing platform to their latest available versions:

**WHMCS:**
- **EPP Module:** https://namingo.org/whmcs-module
- **DNS Module:** https://github.com/getnamingo/whmcs-dns

**FOSSBilling:**
- **EPP Module:** https://namingo.org/foss-module/
- **DNS Module:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for each module and platform.

## Upgrade to Namingo Registrar v1.2.7

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.9 or later. WHMCS v8.13.7 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.8 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.7

Download and run the **v1.2.7** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP Module(s)

Upgrade the Namingo EPP module(s) for your billing platform to the latest available version:

- **WHMCS:** https://namingo.org/whmcs-module
- **FOSSBilling:** https://namingo.org/foss-module/

Follow the upgrade instructions provided for the relevant platform.

### Step 4: Upgrade the Namingo DNS Module(s)

Upgrade the Namingo DNS module(s) for your billing platform to the latest available version:

- **WHMCS:** https://github.com/getnamingo/whmcs-dns
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-dns

Follow the upgrade instructions provided for the relevant platform.

### Step 5: Upgrade Tide theme to v1.2.7

> **Required only if you are also upgrading FOSSBilling to v0.8.8.**

FOSSBilling **v0.8.8 requires Tide v1.2.7**. If your installation uses the Tide theme, you must upgrade Tide together with FOSSBilling.

Follow the official Tide upgrade instructions:

https://github.com/getnamingo/tide#upgrade

Make sure the installed theme version is **Tide v1.2.7** before putting the upgraded registrar back into production.

If you are **not upgrading to FOSSBilling v0.8.8**, skip this step.

## Upgrade to Namingo Registrar v1.2.6

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.9 or later. WHMCS v8.13.7 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.7 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.6

Download and run the **v1.2.6** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo EPP Module(s)

Upgrade the Namingo EPP module(s) for your billing platform to the latest available version:

- **WHMCS:** https://namingo.org/whmcs-module
- **FOSSBilling:** https://namingo.org/foss-module/

Follow the upgrade instructions provided for the relevant platform.

### Step 4: Upgrade Tide theme to v1.2.5

> **Required only if you are also upgrading FOSSBilling to v0.8.7.**

FOSSBilling **v0.8.7 requires Tide v1.2.5**. If your installation uses the Tide theme, you must upgrade Tide together with FOSSBilling.

Follow the official Tide upgrade instructions:

https://github.com/getnamingo/tide#upgrade

Make sure the installed theme version is **Tide v1.2.5** before putting the upgraded registrar back into production.

If you are **not upgrading to FOSSBilling v0.8.7**, skip this step.

## Upgrade to Namingo Registrar v1.2.5

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.8 or later. WHMCS v8.13.7 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.6 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.5

Download and run the **v1.2.5** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade the Namingo Registrar Module

Upgrade the module for your billing platform to the latest available version:

- **WHMCS:** https://github.com/getnamingo/whmcs-namingo-registrar
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-registrar

Follow the installation and upgrade instructions provided in the relevant repository.

### Step 4: Install and Configure the Contact Validation Module

Install and configure the Contact Validation module for your billing platform:

- **WHMCS:** https://github.com/getnamingo/whmcs-contact-validation
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-contact-validation

Follow the instructions provided in the relevant repository and verify that registrant contact validation is functioning correctly before proceeding.

### Step 5: Upgrade the Namingo EPP Module(s)

Upgrade the Namingo EPP module(s) for your billing platform to the latest available version:

- **WHMCS:** https://namingo.org/whmcs-module
- **FOSSBilling:** https://namingo.org/foss-module/

Follow the upgrade instructions provided for the relevant platform.

### Step 6: Upgrade Namingo Modules for FOSSBilling

If running FOSSBilling, ensure the following modules are also upgraded to their latest versions by following the instructions in each repository:

- Validation Module  
  https://github.com/getnamingo/fossbilling-validation

- TMCH Module  
  https://github.com/getnamingo/fossbilling-tmch

- Whois Module  
  https://github.com/getnamingo/fossbilling-whois

- Contact Module  
  https://github.com/getnamingo/fossbilling-contact
  
## Upgrade to Namingo Registrar v1.2.4

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.6 or later. WHMCS v8.13.5 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.6 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.4

Download and run the **v1.2.4** upgrade script:

```bash
./upgrade.sh
```

### Step 3: Upgrade Tide theme to v1.2.3

> **Required only if you are also upgrading FOSSBilling to v0.8.6.**

FOSSBilling **v0.8.6 requires Tide v1.2.3**. If your installation uses the Tide theme, you must upgrade Tide together with FOSSBilling.

Follow the official Tide upgrade instructions:

https://github.com/getnamingo/tide#upgrade

Make sure the installed theme version is **Tide v1.2.3** before putting the upgraded registrar back into production.

If you are **not upgrading to FOSSBilling v0.8.6**, skip this step.

## Upgrade to Namingo Registrar v1.2.3

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.6 or later. WHMCS v8.13.5 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.5 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.3

Download and run the **v1.2.3** upgrade script:

```bash
./update123.sh
```

## Upgrade to Namingo Registrar v1.2.2

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.6 or later. WHMCS v8.13.5 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.5 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.2

Download and run the **v1.2.2** upgrade script:

```bash
./update122.sh
```

## Upgrade to Namingo Registrar v1.2.1

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.6 or later. WHMCS v8.13.5 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.5 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.1

Download and run the **v1.2.1** upgrade script:

```bash
./update121.sh
```

### Step 3: Upgrade the Namingo Registrar Module

Upgrade the module for your billing platform to the latest available version:

- **WHMCS:** https://github.com/getnamingo/whmcs-namingo-registrar
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-registrar

Follow the installation and upgrade instructions provided in the relevant repository.

## Upgrade to Namingo Registrar v1.2.0

### Step 1: Billing Platform Requirements

Before upgrading Namingo Registrar, ensure that your billing platform meets the following minimum version requirement:

- **WHMCS:** v9.0.6 or later. WHMCS v8.13.5 may also work, but it is not officially supported and should be used at your own risk.
- **FOSSBilling:** v0.8.5 or later
- **Loom:** latest available version

Follow the platform’s official upgrade instructions before continuing. When upgrading from an older FOSSBilling release, follow the **FOSSBilling Upgrade Path** above.

### Step 2: Upgrade to Namingo Registrar v1.2.0

Download and run the **v1.2.0** upgrade script:

```bash
./update120.sh
```

### Step 3: Upgrade the Namingo Registrar Module

Upgrade the module for your billing platform to the latest available version:

- **WHMCS:** https://github.com/getnamingo/whmcs-namingo-registrar
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-registrar

Follow the installation and upgrade instructions provided in the relevant repository.

### Step 4: Install and Configure the Contact Validation Module

Install and configure the Contact Validation module for your billing platform:

- **WHMCS:** https://github.com/getnamingo/whmcs-contact-validation
- **FOSSBilling:** https://github.com/getnamingo/fossbilling-contact-validation

Follow the instructions provided in the relevant repository and verify that registrant contact validation is functioning correctly before proceeding.

### Step 5: Upgrade the Namingo EPP Module(s)

Upgrade the Namingo EPP module(s) for your billing platform to the latest available version:

- **WHMCS:** https://namingo.org/whmcs-module
- **FOSSBilling:** https://namingo.org/foss-module/

Follow the upgrade instructions provided for the relevant platform.

### Step 6: Upgrade Namingo Modules for FOSSBilling

If running FOSSBilling, ensure the following modules are also upgraded to their latest versions by following the instructions in each repository:

- Validation Module  
  https://github.com/getnamingo/fossbilling-validation

- TMCH Module  
  https://github.com/getnamingo/fossbilling-tmch

- Whois Module  
  https://github.com/getnamingo/fossbilling-whois

- Contact Module  
  https://github.com/getnamingo/fossbilling-contact