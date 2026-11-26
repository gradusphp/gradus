#!/bin/sh
# Gradus installer for macOS and Linux.
#
#   curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh
#
# Each release carries this script next to gradus.phar, so the script and the phar always come from the same
# signed release, and installing never depends on the website.
#
# Downloads gradus.phar from the latest GitHub release, checks its SHA-256 and its signature (made offline by a
# maintainer, with one of the release keys below), and installs it
# as ~/.local/bin/gradus (no sudo). If PHP 8.3+ or git are missing it says how to install them, and can do it for you
# after asking. Composer is not needed: Gradus runs its own, at the version it was tested with, downloaded on first use.
# Nothing else on the machine is changed.
#
# Options (environment variables):
#   GRADUS_VERSION=v0.1.0        a specific release instead of the latest
#   GRADUS_INSTALL_DIR=/path     where to put the gradus command (default: ~/.local/bin)
#   GRADUS_DOWNLOAD_URL=https://…  base URL of the release files (mirrors, testing)
#   GRADUS_YES=1                 answer yes to every question (unattended installs)
#   GRADUS_ALLOW_UNSIGNED=1      install a build of your own, which no release key signed
set -eu

# The public keys that sign releases (data/release-keys.json; bin/release-key generate keeps this line in sync).
RELEASE_KEYS='{"52f372068419404a":"QpVLGG3jIZuThBo8VBsldLBRUzNkZeW/KyKYwX83qFw=","2607f7c1c6f5b192":"bFNFsqJdbom8oKaFjHtXLD2isA0tS+OFjHPhwQY6+LQ="}'

REPO="${GRADUS_REPO:-gradusphp/gradus}"
VERSION="${GRADUS_VERSION:-latest}"
INSTALL_DIR="${GRADUS_INSTALL_DIR:-$HOME/.local/bin}"
if [ -n "${GRADUS_DOWNLOAD_URL:-}" ]; then
  BASE="$GRADUS_DOWNLOAD_URL"
elif [ "$VERSION" = latest ]; then
  BASE="https://github.com/$REPO/releases/latest/download"
else
  BASE="https://github.com/$REPO/releases/download/$VERSION"
fi

say() { printf '%s\n' "$*"; }
fail() { printf 'gradus install: %s\n' "$*" >&2; exit 1; }

# Questions are read from the terminal, so they work with `curl … | sh` too. Without a terminal the answer is no.
ask() {
  if [ "${GRADUS_YES:-}" = 1 ]; then return 0; fi
  { : < /dev/tty; } 2>/dev/null || return 1
  printf '%s [y/N] ' "$1" > /dev/tty
  read -r answer < /dev/tty 2>/dev/null || return 1
  case "$answer" in y|Y|yes|YES|s|S|si|SI) return 0 ;; *) return 1 ;; esac
}

OS="$(uname -s)"
# The command that installs what is missing, for this system's package manager. Printed first, run only if you agree.
install_command() {
  # $1: php | git
  case "$OS" in
    Darwin)
      command -v brew >/dev/null 2>&1 || { say "Homebrew is needed first: https://brew.sh"; return 1; }
      case "$1" in
        php) echo "brew install shivammathur/php/php@8.5 && brew link --overwrite --force shivammathur/php/php@8.5" ;;
        *) echo "brew install $1" ;;
      esac ;;
    Linux)
      if command -v apt-get >/dev/null 2>&1; then
        # Retries: package mirrors (the Ubuntu PHP PPA above all) answer 503 now and then.
        apt="sudo apt-get -o Acquire::Retries=5"
        # The release's own PHP when it is 8.3 or newer (Ubuntu 24.04+, Debian 13+): no extra repository needed.
        distro_id="$(. /etc/os-release 2>/dev/null && echo "${ID:-}")"
        distro_major="$(. /etc/os-release 2>/dev/null && echo "${VERSION_ID:-0}" | cut -d. -f1)"
        case "$distro_major" in ''|*[!0-9]*) distro_major=0 ;; esac
        case "$1" in
          php) if { [ "$distro_id" = ubuntu ] && [ "$distro_major" -ge 24 ]; } || { [ "$distro_id" = debian ] && [ "$distro_major" -ge 13 ]; }; then
                 echo "$apt update && $apt install -y php-cli php-mbstring php-xml php-curl php-zip php-intl"
               elif [ "$distro_id" = ubuntu ]; then
                 echo "$apt update && $apt install -y software-properties-common && sudo add-apt-repository -y ppa:ondrej/php && $apt update && $apt install -y php8.5-cli php8.5-mbstring php8.5-xml php8.5-curl php8.5-zip php8.5-intl"
               else
                 echo "$apt update && $apt install -y php-cli php-mbstring php-xml php-curl php-zip php-intl   # Debian 12 and older: add https://packages.sury.org/php first for PHP 8.3+"
               fi ;;
          *) echo "$apt install -y $1" ;;
        esac
      elif command -v dnf >/dev/null 2>&1; then
        case "$1" in
          php) echo "sudo dnf install -y php-cli php-mbstring php-xml php-intl php-pecl-zip   # older Fedora/RHEL: enable https://rpms.remirepo.net first" ;;
          *) echo "sudo dnf install -y $1" ;;
        esac
      elif command -v pacman >/dev/null 2>&1; then
        echo "sudo pacman -S --needed $1"
      else
        return 1
      fi ;;
    *) return 1 ;;
  esac
}

ensure() {
  # $1: name shown, $2: tool key for install_command, $3: check command
  if sh -c "$3" >/dev/null 2>&1; then return 0; fi
  say ""
  say "$1 is needed and was not found."
  if cmd="$(install_command "$2")"; then
    say "It can be installed with:"
    say "  $cmd"
    if ask "Run this command now?"; then
      sh -c "$cmd" || fail "the installation of $1 failed: install it by hand, then run this installer again."
      sh -c "$3" >/dev/null 2>&1 || fail "$1 is still not found after the installation: open a new terminal and run this installer again."
      return 0
    fi
  fi
  fail "install $1, then run this installer again (see https://getgradus.dev/docs/start/requirements/)."
}

say "Gradus installer"
ensure "PHP 8.3 or newer" php 'php -r "exit(PHP_VERSION_ID >= 80300 ? 0 : 1);"'
ensure "git" git 'git --version'

for ext in phar mbstring json; do
  php -r "exit(extension_loaded('$ext') ? 0 : 1);" || fail "PHP's $ext extension is missing: install it for $(php -r 'echo PHP_BINARY;')"
done

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
say "Downloading gradus.phar ($VERSION)…"
if command -v curl >/dev/null 2>&1; then
  curl -fsSL "$BASE/gradus.phar" -o "$TMP/gradus.phar" || fail "download failed: $BASE/gradus.phar"
  curl -fsSL "$BASE/gradus.phar.sha256" -o "$TMP/gradus.phar.sha256" || fail "download failed: $BASE/gradus.phar.sha256"
else
  wget -q "$BASE/gradus.phar" -O "$TMP/gradus.phar" || fail "download failed: $BASE/gradus.phar"
  wget -q "$BASE/gradus.phar.sha256" -O "$TMP/gradus.phar.sha256" || fail "download failed: $BASE/gradus.phar.sha256"
fi

expected="$(cut -d' ' -f1 < "$TMP/gradus.phar.sha256")"
if command -v sha256sum >/dev/null 2>&1; then
  actual="$(sha256sum "$TMP/gradus.phar" | cut -d' ' -f1)"
else
  actual="$(shasum -a 256 "$TMP/gradus.phar" | cut -d' ' -f1)"
fi
[ -n "$expected" ] && [ "$expected" = "$actual" ] || fail "the download does not match its published SHA-256: not installed."
say "Checksum verified."

# The checksum only catches a broken download; the signature proves a maintainer published this file.
if [ "$RELEASE_KEYS" != '{}' ] && [ "${GRADUS_ALLOW_UNSIGNED:-}" != 1 ]; then
  if command -v curl >/dev/null 2>&1; then
    curl -fsSL "$BASE/gradus.phar.sig" -o "$TMP/gradus.phar.sig" || fail "download failed: $BASE/gradus.phar.sig"
  else
    wget -q "$BASE/gradus.phar.sig" -O "$TMP/gradus.phar.sig" || fail "download failed: $BASE/gradus.phar.sig"
  fi
  if php -r "exit(extension_loaded('sodium') ? 0 : 1);"; then
    sodium=""
  elif php -d extension=sodium -r "exit(extension_loaded('sodium') ? 0 : 1);" 2>/dev/null; then
    sodium="-d extension=sodium"
  else
    fail "PHP's sodium extension is missing (it checks the release's signature): install or enable it for $(php -r 'echo PHP_BINARY;')"
  fi
  cat > "$TMP/verify.php" <<'PHP'
<?php
// Gradus release signature check: argv = keys (JSON), phar, signature file. Prints the key id when valid.
try {
    $keys = json_decode($argv[1], true);
    $sig = json_decode((string) file_get_contents($argv[3]), true);
    $id = is_array($sig) ? (string) ($sig['key'] ?? '') : '';
    $public = isset($keys[$id]) ? base64_decode($keys[$id], true) : false;
    $signature = base64_decode((string) ($sig['signature'] ?? ''), true);
    if ($public !== false && $signature !== false && sodium_crypto_sign_verify_detached($signature, (string) file_get_contents($argv[2]), $public)) {
        echo $id;
        exit(0);
    }
} catch (Throwable $e) {
}
exit(1);
PHP
  # shellcheck disable=SC2086
  key="$(php $sodium "$TMP/verify.php" "$RELEASE_KEYS" "$TMP/gradus.phar" "$TMP/gradus.phar.sig")" \
    || fail "the download is not signed by a Gradus release key: not installed."
  say "Signature verified (release key $key)."
fi

mkdir -p "$INSTALL_DIR"
mv "$TMP/gradus.phar" "$INSTALL_DIR/gradus"
chmod 755 "$INSTALL_DIR/gradus"
"$INSTALL_DIR/gradus" --version >/dev/null || fail "gradus was installed in $INSTALL_DIR but does not run: see the error above."
say "Installed: $INSTALL_DIR/gradus ($("$INSTALL_DIR/gradus" --version))"

case ":$PATH:" in
  *":$INSTALL_DIR:"*) ;;
  *)
    case "${SHELL:-}" in
      */zsh) profile="$HOME/.zshrc" ;;
      */bash) [ "$OS" = Darwin ] && profile="$HOME/.bash_profile" || profile="$HOME/.bashrc" ;;
      *) profile="$HOME/.profile" ;;
    esac
    line="export PATH=\"$INSTALL_DIR:\$PATH\""
    say ""
    say "$INSTALL_DIR is not in your PATH."
    if ask "Add it to $profile?"; then
      printf '\n# Gradus\n%s\n' "$line" >> "$profile"
      say "Added. Open a new terminal, or run: $line"
    else
      say "Add this line to your shell profile: $line"
    fi ;;
esac

say ""
say "Next: gradus init /path/to/your/app --copy-database --php=8.1"
say "Guide: https://getgradus.dev/docs/start/first-upgrade/"
