#!/usr/bin/env bash

set -Eeuo pipefail

# Namingo Registrar universal upgrader
# Supported installed versions: 1.2.3 and later.

REPO_SLUG="getnamingo/registrar"
REPO_URL="https://github.com/${REPO_SLUG}.git"
LATEST_VERSION_URL="https://raw.githubusercontent.com/${REPO_SLUG}/main/VERSION"

INSTALL_DIR="/opt/registrar"
VERSION_FILE="${INSTALL_DIR}/VERSION"
BACKUP_DIR="/opt/backup"
MIN_SUPPORTED_VERSION="1.2.3"

TARGET_OVERRIDE=""
USE_MAIN=0
ASSUME_YES=0
UPGRADE_PLATFORM=auto
ONE_LOCAL=0

STAGING_DIR=""
SUCCESS=0
SERVICES_STOPPED=0
declare -a SERVICES_TO_RESTART=()

log() {
    printf '\n\033[1;32m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"
}

warn() {
    printf '\n\033[1;33m[WARN]\033[0m %s\n' "$*"
}

err() {
    printf '\n\033[1;31m[ERR]\033[0m %s\n' "$*" >&2
}

die() {
    err "$*"
    exit 1
}

# Keep the public registrar entry point self-contained (including bash <(...)).
# Delegate all Namingo One provisioning and migration work to its canonical scripts.
run_namingo_one() (
    local action=$1 entry_script=$2 arg work archive=""
    shift 2
    for arg in "$@"; do
        if [[ "$arg" == local ]]; then
            [[ -f "$entry_script" ]] || die "Local mode requires a saved registrar script beside reseller-main.zip."
            archive="$(cd -- "$(dirname -- "$entry_script")" && pwd -P)/reseller-main.zip"
            [[ -f "$archive" ]] || die "Local archive not found: $archive"
        fi
    done
    umask 077
    work=$(mktemp -d "${TMPDIR:-/tmp}/namingo-one-${action}.XXXXXX")
    trap 'rm -rf -- "$work"' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    if [[ -n "$archive" ]]; then
        if ! command -v unzip >/dev/null; then
            apt-get update
            DEBIAN_FRONTEND=noninteractive apt-get install -y unzip
        fi
        unzip -p "$archive" "reseller-main/deploy/$action.sh" >"$work/$action.sh" \
            || die "Cannot read deploy/$action.sh from reseller-main.zip."
        ln -s -- "$archive" "$work/reseller-main.zip"
    else
        local url="https://raw.githubusercontent.com/getnamingo/reseller/main/deploy/$action.sh"
        if command -v curl >/dev/null; then
            curl -fsSL --retry 3 "$url" -o "$work/$action.sh"
        elif command -v wget >/dev/null; then
            wget -qO "$work/$action.sh" "$url"
        else
            die "Install curl or wget to download the Namingo One entry point."
        fi
    fi
    [[ -s "$work/$action.sh" ]] || die "Namingo One entry point is empty."
    bash "$work/$action.sh" --registrar "$@"
)

# Never send a Namingo One database through the legacy registrar migrations.
select_upgrade_platform() {
    local requested=$1 one_present=$2 legacy_present=$3
    case "$requested" in
        one|legacy) printf '%s\n' "$requested" ;;
        auto)
            if [[ "$one_present" == 1 && "$legacy_present" == 1 ]]; then
                die "Both Namingo One and legacy registrar layouts exist. Choose --one or --legacy."
            elif [[ "$one_present" == 1 ]]; then
                printf '%s\n' one
            else
                printf '%s\n' legacy
            fi
            ;;
        *) die "Unknown upgrade platform." ;;
    esac
}

usage() {
    cat <<EOF
Usage: $0 [options]

Options:
  --target X.Y.Z   Upgrade to a specific released tag instead of the version
                   published in the repository VERSION file.
  --main           Deploy GitHub main; run migrations through main/VERSION.
  -y, --yes        Do not ask for confirmation.
  --one            Upgrade Namingo One (registrar mode), using current main.
  --legacy         Upgrade the existing FOSSBilling/WHMCS/custom registrar layout.
  local            Namingo One only: use reseller-main.zip beside this saved script.
  -h, --help       Show this help.

Namingo One is detected automatically. If both layouts exist, select one explicitly.
--target is only for legacy registrar releases; Namingo One uses its own upgrader.

Examples:
  $0
  $0 --target 1.2.5
  $0 --main
  $0 -y
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --target)
            [[ $# -ge 2 ]] || die "--target requires a version."
            TARGET_OVERRIDE="$2"
            shift 2
            ;;

        --main)
            USE_MAIN=1
            shift
            ;;

        -y|--yes)
            ASSUME_YES=1
            shift
            ;;

        --one|--legacy)
            [[ "$UPGRADE_PLATFORM" == auto ]] || die "Choose only one of --one or --legacy."
            UPGRADE_PLATFORM="${1#--}"
            shift
            ;;

        local)
            [[ "$ONE_LOCAL" == 0 ]] || die "Duplicate local argument."
            ONE_LOCAL=1
            shift
            ;;

        -h|--help)
            usage
            exit 0
            ;;

        *)
            die "Unknown option: $1"
            ;;
    esac
done

[[ "$USE_MAIN" -eq 0 || -z "$TARGET_OVERRIDE" ]] \
    || die "--main and --target cannot be used together."

require_root() {
    [[ "${EUID:-$(id -u)}" -eq 0 ]] \
        || die "Please run this upgrade as root."
}

require_command() {
    command -v "$1" >/dev/null 2>&1 \
        || die "Required command not found: $1"
}

validate_version() {
    [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
}

version_lt() {
    dpkg --compare-versions "$1" lt "$2"
}

version_le() {
    dpkg --compare-versions "$1" le "$2"
}

version_gt() {
    dpkg --compare-versions "$1" gt "$2"
}

php_config_value() {
    local file="$1"
    local key="$2"

    php -r '
        $file = $argv[1];
        $key  = $argv[2];
        $cfg  = require $file;

        if (!is_array($cfg) || !array_key_exists($key, $cfg)) {
            exit(2);
        }

        $value = $cfg[$key];

        if (is_bool($value)) {
            echo $value ? "1" : "0";
        } elseif (is_scalar($value)) {
            echo $value;
        } else {
            exit(3);
        }
    ' "$file" "$key"
}

restart_previous_services() {
    local service

    [[ "$SERVICES_STOPPED" -eq 1 ]] || return 0

    warn "Attempting to restart services that were running before the upgrade."

    systemctl daemon-reload >/dev/null 2>&1 || true

    for service in "${SERVICES_TO_RESTART[@]}"; do
        systemctl start "$service" >/dev/null 2>&1 || true
    done

    SERVICES_STOPPED=0
}

cleanup() {
    local rc=$?

    set +e

    if [[ "$SUCCESS" -eq 1 ]]; then

        if [[ -n "$STAGING_DIR" && -d "$STAGING_DIR" ]]; then
            rm -rf "$STAGING_DIR"
        fi

    else

        restart_previous_services

        # If upgrading upgrade.sh itself failed before the new copy was
        # installed, restore the previous script.
        if [[ -f "${INSTALL_DIR}/docs/upgrade.sh.previous" \
           && ! -f "${INSTALL_DIR}/docs/upgrade.sh" ]]; then

            mv \
                "${INSTALL_DIR}/docs/upgrade.sh.previous" \
                "${INSTALL_DIR}/docs/upgrade.sh" \
                || true
        fi

        if [[ -n "$STAGING_DIR" && -d "$STAGING_DIR" ]]; then
            warn "Upgrade did not complete. Staging directory kept at: $STAGING_DIR"
        fi

        if [[ -n "${BACKUP_STAMP:-}" ]]; then
            warn "Backups created with timestamp: $BACKUP_STAMP"
        fi
    fi

    return "$rc"
}

require_root

one_present=0
legacy_present=0
if [[ -e /opt/namingo-reseller-api || -L /opt/namingo-reseller-api || -e /etc/systemd/system/namingo-reseller-api.service ]]; then
    one_present=1
fi
[[ ! -d "$INSTALL_DIR" ]] || legacy_present=1
platform=$(select_upgrade_platform "$UPGRADE_PLATFORM" "$one_present" "$legacy_present")
if [[ "$platform" == one ]]; then
    [[ -z "$TARGET_OVERRIDE" ]] || die "--target is only supported by the legacy registrar upgrader."
    one_args=()
    [[ "$ONE_LOCAL" == 0 ]] || one_args+=(local)
    log "Upgrading Namingo One (registrar mode)"
    run_namingo_one upgrade "${BASH_SOURCE[0]}" "${one_args[@]}"
    exit 0
fi
[[ "$ONE_LOCAL" == 0 ]] || die "local is only supported by the Namingo One upgrader."

trap cleanup EXIT

for cmd in \
    git \
    curl \
    tar \
    gzip \
    php \
    composer \
    systemctl \
    dpkg \
    awk \
    sed \
    grep \
    cp
do
    require_command "$cmd"
done

warn "IMPORTANT: Before proceeding, create and verify backups of your billing
application database AND all billing files, including configuration.
The automatic upgrader backup may not cover a separate billing database.
Do not continue unless both backups can be restored."

# ---------------------------------------------------------
# Determine installed version
# ---------------------------------------------------------

[[ -d "$INSTALL_DIR" ]] \
    || die "Namingo Registrar was not found at $INSTALL_DIR."

# ---------------------------------------------------------
# Determine installed version
# ---------------------------------------------------------

[[ -d "$INSTALL_DIR" ]] \
    || die "Namingo Registrar was not found at $INSTALL_DIR."

if [[ -f "$VERSION_FILE" ]]; then

    CURRENT_VERSION="$(tr -d '[:space:]' < "$VERSION_FILE")"

else

    # VERSION was introduced with the universal upgrader.
    # Existing v1.2.3 installations therefore do not have it.
    #
    # v1.2.3 is the only supported bootstrap version without
    # a VERSION marker.

    warn \
"No VERSION marker was found at:

  $VERSION_FILE

Namingo Registrar v1.2.3 predates the universal upgrade system."

    if [[ "$ASSUME_YES" -ne 1 ]]; then

        read -r -p \
            "Confirm that this installation is v1.2.3? (y/N): " \
            bootstrap_confirm

        [[ "$bootstrap_confirm" =~ ^[Yy]$ ]] || \
            die "Unable to determine installed Namingo Registrar version."

    fi

    CURRENT_VERSION="1.2.3"

    log "Treating this installation as Namingo Registrar v1.2.3"

fi

validate_version "$CURRENT_VERSION" \
    || die "Invalid installed version: $CURRENT_VERSION"

if version_lt "$CURRENT_VERSION" "$MIN_SUPPORTED_VERSION"; then

    die \
"Universal upgrades require v${MIN_SUPPORTED_VERSION} or later.

Upgrade this installation to v${MIN_SUPPORTED_VERSION}
using the legacy sequential scripts first."

fi

validate_version "$CURRENT_VERSION" \
    || die "Invalid installed version in $VERSION_FILE: $CURRENT_VERSION"

if version_lt "$CURRENT_VERSION" "$MIN_SUPPORTED_VERSION"; then

    die \
"Universal upgrades require v${MIN_SUPPORTED_VERSION} or later.

Upgrade this installation to v${MIN_SUPPORTED_VERSION}
using the legacy sequential scripts first."
fi

# ---------------------------------------------------------
# Determine target version
# ---------------------------------------------------------

if [[ "$USE_MAIN" -eq 1 ]]; then

    TARGET_VERSION="main"

elif [[ -n "$TARGET_OVERRIDE" ]]; then

    TARGET_VERSION="$TARGET_OVERRIDE"

else

    log "Checking latest Namingo Registrar version"

    TARGET_VERSION="$(
        curl -fsSL "$LATEST_VERSION_URL" \
        | tr -d '[:space:]'
    )"

fi

if [[ "$USE_MAIN" -eq 0 ]]; then

validate_version "$TARGET_VERSION" \
    || die "Invalid target version: $TARGET_VERSION"

if version_gt "$CURRENT_VERSION" "$TARGET_VERSION"; then

    die \
"Installed version v${CURRENT_VERSION} is newer than
target v${TARGET_VERSION}."

fi

if [[ "$CURRENT_VERSION" == "$TARGET_VERSION" ]]; then

    log "Namingo Registrar v${CURRENT_VERSION} is already current."

    SUCCESS=1
    exit 0

fi

# ---------------------------------------------------------
# Verify that target release really exists
# ---------------------------------------------------------

log "Verifying release tag v${TARGET_VERSION}"

git ls-remote \
    --exit-code \
    --tags \
    "$REPO_URL" \
    "refs/tags/v${TARGET_VERSION}" \
    >/dev/null \
    || die "Release tag v${TARGET_VERSION} does not exist. Upgrade aborted."

fi

CLONE_REF="v${TARGET_VERSION}"
[[ "$USE_MAIN" -eq 1 ]] && CLONE_REF="main"

echo
echo "Namingo Registrar upgrade"
echo
echo "  Installed: v${CURRENT_VERSION}"
echo "  Target:    ${CLONE_REF}"
echo

# ---------------------------------------------------------
# Billing platform warning
# ---------------------------------------------------------

if [[ -s /var/www/di.php ]]; then

    warn \
"A FOSSBilling installation was detected.

This script will also upgrade the Namingo Registrar
FOSSBilling modules, installed EPP and DNS modules,
synchronize their versions, and upgrade the Tide theme if installed.

FOSSBilling core will not be upgraded."

fi

if [[ -f /var/www/whmcs/init.php || -d /var/www/whmcs/modules/addons/namingo_registrar ]]; then
    warn "A WHMCS installation was detected.

Installed Namingo EPP and DNS modules will be upgraded.
The Namingo Registrar addon, if installed, will be replaced with the ${CLONE_REF} source.
WHMCS core will not be upgraded."
fi

# ---------------------------------------------------------
# Confirmation
# ---------------------------------------------------------

if [[ "$ASSUME_YES" -ne 1 ]]; then

    read -r -p "Have you backed up your billing database and files? The upgrader will also create its own backups before proceeding. Continue? (y/N): " confirm

    [[ "$confirm" =~ ^[Yy]$ ]] || {
        echo "Upgrade aborted."
        SUCCESS=1
        exit 0
    }

fi

# ---------------------------------------------------------
# Clone target release
# ---------------------------------------------------------

log "Preparing target release"

STAGING_DIR="$(mktemp -d /opt/namingo-upgrade.XXXXXX)"

git clone \
    --quiet \
    --branch "$CLONE_REF" \
    --single-branch \
    "$REPO_URL" \
    "$STAGING_DIR"

[[ -f "$STAGING_DIR/VERSION" ]] \
    || die "The target release does not contain a VERSION file."

CLONED_VERSION="$(
    tr -d '[:space:]' < "$STAGING_DIR/VERSION"
)"

if [[ "$USE_MAIN" -eq 1 ]]; then
    TARGET_VERSION="$CLONED_VERSION"
    validate_version "$TARGET_VERSION" \
        || die "Invalid VERSION in GitHub main: $TARGET_VERSION"
    if version_gt "$CURRENT_VERSION" "$TARGET_VERSION"; then
        die "Installed v${CURRENT_VERSION} is newer than main/VERSION v${TARGET_VERSION}."
    fi
else
    [[ "$CLONED_VERSION" == "$TARGET_VERSION" ]] \
        || die "Tag v${TARGET_VERSION} has VERSION v${CLONED_VERSION}."
fi

# ---------------------------------------------------------
# PHP version
# ---------------------------------------------------------

PHP_VERSION="$(
    php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'
)"

export NAMINGO_PHP_VERSION="$PHP_VERSION"

# ---------------------------------------------------------
# Database configuration
# ---------------------------------------------------------

WHOIS_CONFIG="${INSTALL_DIR}/whois/config.php"

[[ -f "$WHOIS_CONFIG" ]] \
    || die "Database configuration not found: $WHOIS_CONFIG"

DB_HOST="$(php_config_value "$WHOIS_CONFIG" db_host)" \
    || die "Could not read db_host from $WHOIS_CONFIG"

DB_PORT="$(php_config_value "$WHOIS_CONFIG" db_port)" \
    || die "Could not read db_port from $WHOIS_CONFIG"

DB_NAME="$(php_config_value "$WHOIS_CONFIG" db_database)" \
    || die "Could not read db_database from $WHOIS_CONFIG"

DB_USER="$(php_config_value "$WHOIS_CONFIG" db_username)" \
    || die "Could not read db_username from $WHOIS_CONFIG"

DB_PASSWORD="$(php_config_value "$WHOIS_CONFIG" db_password)" \
    || die "Could not read db_password from $WHOIS_CONFIG"

[[ -n "$DB_HOST" \
   && -n "$DB_PORT" \
   && -n "$DB_NAME" \
   && -n "$DB_USER" ]] \
   || die "Incomplete database settings in $WHOIS_CONFIG."

DB_CLIENT_AVAILABLE=0
DB_DUMP_AVAILABLE=0

command -v mariadb >/dev/null 2>&1 \
    && DB_CLIENT_AVAILABLE=1

command -v mariadb-dump >/dev/null 2>&1 \
    && DB_DUMP_AVAILABLE=1

if [[ "$DB_DUMP_AVAILABLE" -ne 1 ]]; then

    warn \
"MariaDB backup tools are not available on this server.

The database may be hosted externally, so this upgrader cannot
create a database backup automatically.

Before continuing, create and verify a backup of:

  ${DB_NAME} @ ${DB_HOST}:${DB_PORT}"

    read -r -p \
        "Database backup completed and verified? (y/N): " \
        db_backup_confirm

    [[ "$db_backup_confirm" =~ ^[Yy]$ ]] || {
        echo "Upgrade aborted."
        SUCCESS=1
        exit 0
    }

fi

# ---------------------------------------------------------
# Variables available to migration scripts
# ---------------------------------------------------------

export NAMINGO_FROM_VERSION="$CURRENT_VERSION"
export NAMINGO_TARGET_VERSION="$TARGET_VERSION"

export NAMINGO_INSTALL_DIR="$INSTALL_DIR"
export NAMINGO_STAGING_DIR="$STAGING_DIR"

export NAMINGO_DB_HOST="$DB_HOST"
export NAMINGO_DB_PORT="$DB_PORT"
export NAMINGO_DB_NAME="$DB_NAME"
export NAMINGO_DB_USER="$DB_USER"
export NAMINGO_DB_PASSWORD="$DB_PASSWORD"

# ---------------------------------------------------------
# Test database before doing anything
# ---------------------------------------------------------

if [[ "$DB_CLIENT_AVAILABLE" -eq 1 ]]; then

    log "Testing database connection"

    MYSQL_PWD="$DB_PASSWORD" mariadb \
        --host="$DB_HOST" \
        --port="$DB_PORT" \
        --user="$DB_USER" \
        --database="$DB_NAME" \
        --batch \
        --skip-column-names \
        -e "SELECT 1;" \
        >/dev/null

else

    warn "Skipping automatic database connection test."

fi

# ---------------------------------------------------------
# Backups
# ---------------------------------------------------------

BACKUP_STAMP="$(date +%Y%m%d-%H%M%S)"

mkdir -p "$BACKUP_DIR"

log "Creating filesystem backups"

if [[ -d /var/www ]]; then

    tar -czf \
        "${BACKUP_DIR}/panel_backup_${BACKUP_STAMP}.tar.gz" \
        -C / \
        var/www

fi

tar -czf \
    "${BACKUP_DIR}/registrar_backup_${BACKUP_STAMP}.tar.gz" \
    -C / \
    opt/registrar

if [[ "$DB_DUMP_AVAILABLE" -eq 1 ]]; then

    log "Creating MariaDB backup"

    MYSQL_PWD="$DB_PASSWORD" mariadb-dump \
        --host="$DB_HOST" \
        --port="$DB_PORT" \
        --user="$DB_USER" \
        --single-transaction \
        --quick \
        "$DB_NAME" \
        | gzip \
        > "${BACKUP_DIR}/db_${DB_NAME}_backup_${BACKUP_STAMP}.sql.gz"

else

    log "Using manually confirmed database backup"

fi

# ---------------------------------------------------------
# Discover required migrations
# ---------------------------------------------------------

MIGRATION_DIR="${STAGING_DIR}/docs/migrations"

declare -a MIGRATIONS=()

if [[ -d "$MIGRATION_DIR" ]]; then

    while IFS= read -r migration; do

        name="$(basename "$migration" .sh)"

        # EXAMPLE.sh and helper files are deliberately ignored.
        validate_version "$name" || continue

        # Run only:
        #
        # current < migration <= target

        if version_gt "$name" "$CURRENT_VERSION" \
           && version_le "$name" "$TARGET_VERSION"; then

            MIGRATIONS+=("$migration")

        fi

    done < <(
        find "$MIGRATION_DIR" \
            -maxdepth 1 \
            -type f \
            -name '*.sh' \
            -print \
        | sort -V
    )

fi

if [[ "$DB_CLIENT_AVAILABLE" -ne 1 ]]; then

    for migration in "${MIGRATIONS[@]}"; do

        if grep -Eq '(^|[[:space:]])mariadb([[:space:]\\]|$)' "$migration"; then

            die \
"Migration $(basename "$migration") requires the MariaDB client.

Install the MariaDB client package on this server and run the upgrade again."

        fi

    done

fi

run_migrations() {

    local phase="$1"
    local migration
    local version

    if [[ "${#MIGRATIONS[@]}" -eq 0 ]]; then

        log "No ${phase}-upgrade migrations are required"
        return 0

    fi

    for migration in "${MIGRATIONS[@]}"; do

        version="$(basename "$migration" .sh)"

        log "Running ${phase} migration for v${version}"

        bash "$migration" "$phase"

    done
}

# Upgrade only existing Namingo EPP profiles, using their canonical installers.
upgrade_epp_profiles() {
    local billing=$1 path=$2 label file name profile installer supported
    local -a files profiles=()

    case "$billing" in
        fossbilling)
            label="FOSSBilling"
            files=("$path"/library/Registrar/Adapter/*.php)
            ;;
        whmcs)
            label="WHMCS"
            files=("$path"/modules/registrars/*/*.php)
            ;;
    esac

    for file in "${files[@]}"; do
        [[ -f "$file" && ! -L "$file" ]] || continue
        grep -Fq "Namingo EPP Registrar module for $label" "$file" || continue
        name=${file##*/}
        profile=${name%.php}
        profile=${profile,,}
        [[ "$profile" =~ ^[a-z][a-z0-9]*$ ]] || continue

        # Match the canonical installer's destination, not arbitrary/custom files.
        if [[ "$billing" == fossbilling ]]; then
            [[ "$name" == "${profile^}.php" ]] || continue
        else
            [[ "$file" == "$path/modules/registrars/$profile/$profile.php" && ! -L "${file%/*}" ]] || continue
        fi
        profiles+=("$profile")
    done

    [[ ${#profiles[@]} -gt 0 ]] || return 0

    installer="${STAGING_DIR}/install-$billing-epp.sh"
    curl -fsSL "https://raw.githubusercontent.com/getnamingo/$billing-epp-registrar/main/install-$billing-epp.sh" -o "$installer"

    # Use the installer's supported profiles, rather than maintaining a second list.
    supported="$(bash "$installer" --help | awk '/^  (cc|g|r):/ {for (i=2; i<=NF; i++) print $i}')"
    [[ -n "$supported" ]] || die "Could not determine supported $billing EPP profiles."
    for profile in "${profiles[@]}"; do
        if ! grep -Fxq "$profile" <<< "$supported"; then
            warn "Skipping unsupported $billing EPP profile: $profile (upgrade manually)."
            continue
        fi
        log "Upgrading $billing EPP profile: $profile"
        bash "$installer" "$profile" "$path"
    done
}

# DNS release archives include the production dependencies; overlay existing files.
upgrade_dns_module() {
    local repo=$1 version=$2 dest=$3
    [[ -d "$dest" ]] || return 0

    local release="$repo-v$version" stage="${STAGING_DIR}/$repo"
    log "Upgrading $repo to v$version"
    mkdir -p "$stage"
    curl -fsSL "https://github.com/getnamingo/$repo/releases/download/v$version/$release.tar.gz" -o "$stage/$release.tar.gz"
    tar -xzf "$stage/$release.tar.gz" -C "$stage"
    [[ -d "$stage/$release/${dest##*/}" ]] || die "DNS module missing from $release."
    cp -a "$stage/$release/${dest##*/}/." "$dest/"
    chown -R www-data:www-data "$dest"
}

# ---------------------------------------------------------
# FOSSBilling modules
# ---------------------------------------------------------

upgrade_fossbilling_modules() {
    [[ -s /var/www/di.php ]] || return 0

    log "Upgrading FOSSBilling Namingo Registrar modules"

    local repo_dir="${STAGING_DIR}/fossbilling-modules"

    git clone --depth 1 \
        https://github.com/getnamingo/fossbilling-namingo-registrar.git \
        "$repo_dir"

    for module in Registrar Domaincontactvalidation Validation Contact Tmch Whois Mosapimonitor; do
        mkdir -p "/var/www/modules/$module"
        cp -a "$repo_dir/$module/." "/var/www/modules/$module/"
    done

    # Upgrade optional DomainX modules only if already installed.
    if [[ -d /var/www/modules/Domainx || -d /var/www/modules/Domains ]]; then
        local domainx_dir="${STAGING_DIR}/fossbilling-domainx"
        git clone --depth 1 https://github.com/getnamingo/fossbilling-domainx.git "$domainx_dir"
        for module in Domainx Domains; do
            [[ -d "/var/www/modules/$module" ]] || continue
            cp -a "$domainx_dir/$module/." "/var/www/modules/$module/"
            chown -R www-data:www-data "/var/www/modules/$module"
            chmod -R u=rwX,go=rX "/var/www/modules/$module"
        done
    fi

    upgrade_epp_profiles fossbilling /var/www
    if [[ -d /var/www/modules/Servicedns ]]; then
        upgrade_dns_module fossbilling-dns 1.3.0 /var/www/modules/Servicedns
        (cd /var/www && runuser -u www-data -- php modules/Servicedns/upgrade.php)
    fi

    # File upgrades bypass the Registrar extension's install/update hooks.
    php <<'PHP'
<?php
$config = require '/var/www/config.php';
$db = $config['db'];

$pdo = new PDO(
    "mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",
    $db['user'],
    $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if ($pdo->query("SELECT 1 FROM extension WHERE type = 'mod' AND name = 'registrar' AND status = 'installed'")->fetchColumn()
    && !$pdo->query("SHOW COLUMNS FROM domain_meta WHERE Field = 'registry_updated_at'")->fetch()) {
    $pdo->exec('ALTER TABLE domain_meta ADD COLUMN registry_updated_at DATETIME DEFAULT NULL');
}

$stmt = $pdo->prepare(
    "UPDATE extension SET version = ? WHERE type = 'mod' AND name = ? AND status = 'installed'"
);

foreach (['Registrar', 'Domaincontactvalidation', 'Validation', 'Contact', 'Tmch', 'Whois', 'Mosapimonitor', 'Domainx', 'Domains', 'Servicedns'] as $module) {
    if (in_array($module, ['Domainx', 'Domains', 'Servicedns'], true) && !is_file("/var/www/modules/$module/manifest.json")) continue;
    $manifest = json_decode(file_get_contents("/var/www/modules/$module/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $stmt->execute([$manifest['version'], strtolower($module)]);
}
PHP

    # Clear FOSSBilling filesystem cache
    rm -rf /var/www/data/cache/*

    log "FOSSBilling modules upgraded successfully"
}

upgrade_whmcs_modules() {
    if [[ -f /var/www/whmcs/init.php ]]; then
        upgrade_epp_profiles whmcs /var/www/whmcs
        upgrade_dns_module whmcs-dns 1.0.3 /var/www/whmcs/modules/addons/whmcs_dns
    fi

    local module_dir="/var/www/whmcs/modules/addons/namingo_registrar"
    [[ -d "$module_dir" ]] || return 0

    log "Upgrading WHMCS Namingo Registrar module"

    local repo_dir="${STAGING_DIR}/whmcs-modules"
    git clone --depth 1 --branch "$CLONE_REF" \
        https://github.com/getnamingo/whmcs-namingo-registrar.git \
        "$repo_dir"

    [[ -d "$repo_dir/namingo_registrar" ]] \
        || die "WHMCS module missing from ${CLONE_REF}."

    cp -a "$module_dir" "${BACKUP_DIR}/whmcs_namingo_registrar_${CURRENT_VERSION}_${BACKUP_STAMP}"
    rm -rf "$module_dir"
    mv "$repo_dir/namingo_registrar" "$module_dir"
    chown -R www-data:www-data "$module_dir"
    chmod -R 755 "$module_dir"

    log "WHMCS Namingo Registrar module upgraded successfully"
}

# ---------------------------------------------------------
# Tide theme
# ---------------------------------------------------------

upgrade_tide_theme() {
    [[ -s /var/www/di.php && -d /var/www/themes/tide ]] || return 0

    log "Upgrading FOSSBilling Tide theme"

    local repo_dir="${STAGING_DIR}/tide"
    local theme_dir="/var/www/themes/tide"

    git clone --branch v1.3.0 --depth 1 \
        https://github.com/getnamingo/tide.git "$repo_dir"

    # Preserve theme settings
    cp -a "$theme_dir/config/settings_data.json" \
        "${STAGING_DIR}/tide-settings.json"

    cp -a "$repo_dir/." "$theme_dir/"
    cp -a "${STAGING_DIR}/tide-settings.json" \
        "$theme_dir/config/settings_data.json"

    rm -rf "$theme_dir/.git"

    chown -R www-data:www-data "$theme_dir"
    find "$theme_dir" -type d -exec chmod 755 {} +
    find "$theme_dir" -type f -exec chmod 644 {} +

    log "Tide theme upgraded successfully"
}

# ---------------------------------------------------------
# Kovil theme
# ---------------------------------------------------------

upgrade_kovil_theme() {
    [[ -s /var/www/di.php && -d /var/www/themes/kovil ]] || return 0

    log "Upgrading FOSSBilling Kovil theme"

    local repo_dir="${STAGING_DIR}/kovil"
    local theme_dir="/var/www/themes/kovil"

    git clone --branch v1.0.0 --depth 1 \
        https://github.com/getnamingo/kovil.git "$repo_dir"

    # Preserve theme settings
    cp -a "$theme_dir/config/settings_data.json" \
        "${STAGING_DIR}/kovil-settings.json"

    cp -a "$repo_dir/." "$theme_dir/"
    cp -a "${STAGING_DIR}/kovil-settings.json" \
        "$theme_dir/config/settings_data.json"

    rm -rf "$theme_dir/.git"

    chown -R www-data:www-data "$theme_dir"
    find "$theme_dir" -type d -exec chmod 755 {} +
    find "$theme_dir" -type f -exec chmod 644 {} +

    log "Kovil theme upgraded successfully"
}

# ---------------------------------------------------------
# PRE migrations
#
# Packages, OS dependencies, preparation work, etc.
# ---------------------------------------------------------

run_migrations pre

# ---------------------------------------------------------
# Stop services
# ---------------------------------------------------------

log "Stopping active services"

SERVICES_STOPPED=1

for service in caddy nginx apache2 whois rdap; do

    if systemctl is-active --quiet "$service"; then

        SERVICES_TO_RESTART+=("$service")

        systemctl stop "$service"

    fi

done

# ---------------------------------------------------------
# Copy application files
# ---------------------------------------------------------

copy_component() {

    local component="$1"
    local src="${STAGING_DIR}/${component}"
    local dst="${INSTALL_DIR}/${component}"
    local saved_config=""

    [[ -d "$src" ]] || {
        warn "Target release has no ${component} directory. Skipping."
        return 0
    }

    mkdir -p "$dst"

    # Protect live configuration.
    #
    # Normally the repository contains config.php.dist rather than
    # config.php, but this guarantees that an accidental config.php
    # in a future release cannot overwrite production credentials.

    if [[ -f "$dst/config.php" ]]; then

        mkdir -p \
            "${STAGING_DIR}/.preserved/${component}"

        saved_config="${STAGING_DIR}/.preserved/${component}/config.php"

        cp -a \
            "$dst/config.php" \
            "$saved_config"

    fi

    # Intentionally do NOT delete destination-only files.
    #
    # Namingo installations may contain local/custom files.
    # If a future release needs an obsolete file removed, do it
    # explicitly in that release's migration script.

    cp -a \
        "$src/." \
        "$dst/"

    if [[ -n "$saved_config" \
       && -f "$saved_config" ]]; then

        cp -a \
            "$saved_config" \
            "$dst/config.php"

    fi
}

log "Updating Namingo Registrar files"

# upgrade.sh itself may currently be executing from /opt/registrar.
# Rename the old inode first rather than truncating the running script.

if [[ -f "${INSTALL_DIR}/docs/upgrade.sh" ]]; then

    mv \
        "${INSTALL_DIR}/docs/upgrade.sh" \
        "${INSTALL_DIR}/docs/upgrade.sh.previous"

fi

copy_component automation
copy_component bin
copy_component whois
copy_component rdap
copy_component tests
copy_component docs

if [[ -f "${INSTALL_DIR}/docs/upgrade.sh" ]]; then
    chmod 755 "${INSTALL_DIR}/docs/upgrade.sh"
fi

# ---------------------------------------------------------
# Composer
# ---------------------------------------------------------

composer_sync() {

    local dir="$1"

    [[ -f "$dir/composer.json" ]] \
        || return 0

    log "Updating Composer dependencies in $dir"

    cd "$dir"

    if [[ -f "${STAGING_DIR}/${dir##*/}/composer.lock" ]]; then

        COMPOSER_ALLOW_SUPERUSER=1 \
            composer install \
            --no-interaction \
            --quiet

    else

        # Compatibility with current Namingo releases,
        # which do not consistently ship composer.lock.

        COMPOSER_ALLOW_SUPERUSER=1 \
            composer update \
            --no-interaction \
            --quiet

    fi
}

composer_sync "${INSTALL_DIR}/automation"
composer_sync "${INSTALL_DIR}/bin"
composer_sync "${INSTALL_DIR}/whois"
composer_sync "${INSTALL_DIR}/rdap"

# ---------------------------------------------------------
# POST migrations
#
# Database schema changes, systemd changes, cleanup, etc.
# ---------------------------------------------------------

run_migrations post

# ---------------------------------------------------------
# Billing modules and themes
# ---------------------------------------------------------

upgrade_fossbilling_modules
upgrade_whmcs_modules
upgrade_tide_theme
upgrade_kovil_theme

# ---------------------------------------------------------
# Reload services
# ---------------------------------------------------------

systemctl daemon-reload

PHP_FPM_SERVICE="php${PHP_VERSION}-fpm"

if systemctl is-active --quiet "$PHP_FPM_SERVICE"; then

    log "Restarting ${PHP_FPM_SERVICE}"

    systemctl restart "$PHP_FPM_SERVICE"

fi

log "Starting services"

for service in "${SERVICES_TO_RESTART[@]}"; do

    systemctl start "$service"

done

SERVICES_STOPPED=0

# ---------------------------------------------------------
# Health checks
# ---------------------------------------------------------

log "Verifying services"

for service in "${SERVICES_TO_RESTART[@]}"; do

    systemctl is-active --quiet "$service" \
        || die "Service failed health check: $service"

done

# ---------------------------------------------------------
# Mark upgrade successful
# ---------------------------------------------------------

# VERSION changes only after:
#
# - backups
# - files
# - composer
# - migrations
# - services
#
# have completed successfully.

printf '%s\n' \
    "$TARGET_VERSION" \
    > "$VERSION_FILE"

rm -f \
    "${INSTALL_DIR}/docs/upgrade.sh.previous"

SUCCESS=1

echo
echo "============================================================"
echo " Namingo Registrar upgrade complete"
echo "============================================================"
echo
echo " Previous version:  v${CURRENT_VERSION}"
echo " Installed version: v${TARGET_VERSION}"
echo " Backup timestamp:  ${BACKUP_STAMP}"
echo
echo "Backups:"

if [[ -d /var/www ]]; then
    echo "  ${BACKUP_DIR}/panel_backup_${BACKUP_STAMP}.tar.gz"
fi

echo "  ${BACKUP_DIR}/registrar_backup_${BACKUP_STAMP}.tar.gz"

if [[ "$DB_DUMP_AVAILABLE" -eq 1 ]]; then
    echo "  ${BACKUP_DIR}/db_${DB_NAME}_backup_${BACKUP_STAMP}.sql.gz"
else
    echo "  Database backup: manual/external (confirmed)"
fi

echo
