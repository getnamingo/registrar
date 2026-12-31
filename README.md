# Namingo Registrar

Open source ICANN-accredited domain registrar management system.

[![StandWithUkraine](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/badges/StandWithUkraine.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

[![SWUbanner](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/banner2-direct.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

## Introduction

**Namingo Registrar** is an open-source domain registrar management system built for ICANN-accredited registrars. It helps you manage domains efficiently, stay compliant with ICANN requirements, and reduce operational costs, with integrations for [FOSSBilling](https://fossbilling.org/), [WHMCS](https://www.whmcs.com/), [Namingo One](https://namingo.org), and [PNLCS](https://github.com/Panelica/pnlcs) to fit different billing and operational workflows.

## Get Involved

**Namingo Registrar** is built in the open, and contributions are always welcome. Whether you want to improve the code, refine the interface, expand documentation, report issues, test new features, or suggest better ways of doing things, your input can help make Namingo stronger for everyone.

## Features

- **Billing & Registrar Operations**: Manages domain registrations, renewals, transfers, and payments as an ICANN-accredited registrar, with seamless EPP connectivity to supported registries.

- **Registration Data Directory Services (RDDS) using RDAP**: Supports public access to domain registration data via RDAP, with continued support for legacy WHOIS services.

- **Registration Data Escrow**: Performs automated, encrypted data deposits with [DENIC](https://www.denic-services.de/services/data-escrow), an ICANN-approved escrow agent, in compliance with ICANN requirements.

- **Trademark Clearinghouse (TMCH) Integration**: Implements TMCH Claims verification and Claims-based domain registration. Sunrise workflow is not implemented. *Currently available in the WHMCS integration.*

- **Registration Data Reminder Policy (RDRP)**: Sends periodic reminders to registrants to review and update their registration data.

- **Expired Registration Recovery Policy (ERRP)**: Implements ICANN-compliant expiration, redemption, and deletion workflows.

- **ICANN Contact Validation**: Supports ICANN-required registrant contact verification, automated notifications, revalidation, and domain suspension and restoration workflows.

- **NIS2 Registrant Verification**: Supports NIS2 Article 28 registration data verification workflows, including configurable ccTLD email verification, annual data accuracy reminders, manual verification with audit records, and registry-specific integration.

- **Restored Names Accuracy Policy**: Keeps qualifying names on registrar hold after RGP restoration until post-deletion contact accuracy is verified.

- **Transfer Management (IRTP/ITRP)**: Handles inter-registrar domain transfers with secure authorization and policy-compliant workflows.

- **ICANN Transfer Notification**: Sends the standardized losing-registrar transfer confirmation from registry EPP poll events, with durable audit evidence.

- **Premium Domain Support**: Provides automated detection and pricing of premium domain names via the EPP Fee Extension during availability checks and registration. *Currently available in the WHMCS integration.*

- **Extended EPP Support**: Implements registry-specific extensions and custom provisioning workflows.

- **ICANN MoSAPI Monitoring**: Provides automated monitoring of registrar status, compliance indicators, and domain abuse statistics through ICANN’s MoSAPI platform.

## Documentation

### Installation

**Minimum requirement:** a VPS running Ubuntu 22.04 / 24.04 / 26.04 or Debian 12 / 13, with at least 1 CPU core, 2 GB RAM, and 10 GB hard drive space.

The recommended way to install Namingo Registrar is with the automated installer:

```bash
bash <(wget -qO- https://namingo.org/registrar-install.sh)
```

Choose FOSSBilling, WHMCS, Custom, or **Namingo One** (the integrated panel and API). Namingo One uses the same installer as the [Namingo One / Reseller repository](https://github.com/getnamingo/reseller), with registrar mode selected automatically. It requires Ubuntu 26.04 or Debian 13 and separate panel and API hostnames. Its own license and commercial-use terms apply.

For Namingo One, see the [installation guide](docs/install-one.md). For the other platforms, follow the [Configuration Guide](docs/configuration.md) to complete your setup.

For additional help, see the installation guides for [FOSSBilling](docs/install-fossbilling.md), [WHMCS](docs/install-whmcs.md), or [custom integrations](docs/install-custom.md).

For migration assistance between **FOSSBilling, WHMCS, or a custom platform**, contact [help@namingo.org](mailto:help@namingo.org).

### Upgrade

> [!IMPORTANT]
> Billing platforms and EPP/DNS modules require manual upgrades. Namingo One is upgraded automatically.
>
> See the [Upgrade Guide](docs/upgrade.md#upgrade-to-namingo-registrar-v120v1213) for details.

#### Current releases

Upgrade Namingo Registrar or Namingo One to the latest release:

```bash
bash <(wget -qO- https://namingo.org/registrar-upgrade.sh)
```

Installation type is detected automatically. Use `--one` or `--legacy` if both layouts exist. See [Namingo One installation and upgrades](docs/install-one.md).

#### Legacy releases

Upgrade sequentially to **v1.2.3**, then use the universal upgrader. See the **[Upgrade Guide](docs/upgrade.md)**.

## Support

Need help, found a bug, or have an idea for Namingo Registrar?

- **Email:** [help@namingo.org](mailto:help@namingo.org)
- **Discord:** Join the community on [Discord](https://discord.gg/97R9VCrWgc)
- **GitHub Issues:** Report bugs or request features in [GitHub Issues](https://github.com/getnamingo/registrar/issues)

Questions, feedback, and contributions are always welcome.

## Acknowledgements

Thanks to [**FOSSBilling**](https://fossbilling.org/), [**WHMCS**](https://www.whmcs.com/), and [**PNLCS**](https://github.com/Panelica/pnlcs) for their work on billing platforms supported by Namingo Registrar, and to **ChatGPT** for assistance with code and documentation.

## Support This Project

If you find Namingo Registrar useful, consider donating:

- [Donate via Stripe](https://donate.stripe.com/7sI2aI4jV3Offn28ww)
- BTC: `bc1q9jhxjlnzv0x4wzxfp8xzc6w289ewggtds54uqa`
- ETH: `0x330c1b148368EE4B8756B176f1766d52132f0Ea8`

## Licensing

Namingo Registrar is licensed under the MIT License.

Copyright is held by Association NAMINGO and the respective
Namingo contributors.

### Third-Party Software

For DENIC escrow, Namingo Registrar requires the separately installed [escrow-rde-client](https://gitlab.com/team-escrow/escrow-rde-client), licensed under the [LGPL-3.0](https://www.gnu.org/licenses/lgpl-3.0.html).
