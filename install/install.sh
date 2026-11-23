#!/bin/sh
# Lockstep installer for macOS and Linux.
#
#   curl -fsSL https://lockstep.tech/install.sh | sh
#
# Downloads lockstep.phar from the latest GitHub release, checks it against its published SHA-256, and installs it
# as ~/.local/bin/lockstep (no sudo). If PHP 8.3+, git or Composer are missing it says how to install them, and can
# run that command for you after asking. Nothing else on the machine is changed.
#
# Options (environment variables):
#   LOCKSTEP_VERSION=v0.1.0        a specific release instead of the latest
#   LOCKSTEP_INSTALL_DIR=/path     where to put the lockstep command (default: ~/.local/bin)
#   LOCKSTEP_DOWNLOAD_URL=https://…  base URL of the release files (mirrors, testing)
#   LOCKSTEP_YES=1                 answer yes to every question (unattended installs)
set -eu

REPO="${LOCKSTEP_REPO:-lockstep-php/lockstep}"
VERSION="${LOCKSTEP_VERSION:-latest}"
INSTALL_DIR="${LOCKSTEP_INSTALL_DIR:-$HOME/.local/bin}"
if [ -n "${LOCKSTEP_DOWNLOAD_URL:-}" ]; then
  BASE="$LOCKSTEP_DOWNLOAD_URL"
elif [ "$VERSION" = latest ]; then
  BASE="https://github.com/$REPO/releases/latest/download"
else
  BASE="https://github.com/$REPO/releases/download/$VERSION"
fi

say() { printf '%s\n' "$*"; }
fail() { printf 'lockstep install: %s\n' "$*" >&2; exit 1; }

# Questions are read from the terminal, so they work with `curl … | sh` too. Without a terminal the answer is no.
ask() {
  if [ "${LOCKSTEP_YES:-}" = 1 ]; then return 0; fi
  { : < /dev/tty; } 2>/dev/null || return 1
  printf '%s [y/N] ' "$1" > /dev/tty
  read -r answer < /dev/tty 2>/dev/null || return 1
  case "$answer" in y|Y|yes|YES|s|S|si|SI) return 0 ;; *) return 1 ;; esac
}

OS="$(uname -s)"
# The command that installs what is missing, for this system's package manager. Printed first, run only if you agree.
install_command() {
  # $1: php | git | composer
  case "$OS" in
    Darwin)
      command -v brew >/dev/null 2>&1 || { say "Homebrew is needed first: https://brew.sh"; return 1; }
      case "$1" in
        php) echo "brew install shivammathur/php/php@8.5 && brew link --overwrite --force shivammathur/php/php@8.5" ;;
        *) echo "brew install $1" ;;
      esac ;;
    Linux)
      if command -v apt-get >/dev/null 2>&1; then
        case "$1" in
          php) if grep -qi ubuntu /etc/os-release 2>/dev/null; then
                 echo "sudo apt-get update && sudo apt-get install -y software-properties-common && sudo add-apt-repository -y ppa:ondrej/php && sudo apt-get update && sudo apt-get install -y php8.5-cli php8.5-mbstring php8.5-xml php8.5-curl php8.5-zip php8.5-intl"
               else
                 echo "sudo apt-get update && sudo apt-get install -y php-cli php-mbstring php-xml php-curl php-zip php-intl   # Debian: for PHP 8.3+ on older releases add https://packages.sury.org/php first"
               fi ;;
          composer) echo "sudo apt-get install -y composer" ;;
          *) echo "sudo apt-get install -y $1" ;;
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
  fail "install $1, then run this installer again (see https://lockstep.tech/docs/start/requirements/)."
}

say "Lockstep installer"
ensure "PHP 8.3 or newer" php 'php -r "exit(PHP_VERSION_ID >= 80300 ? 0 : 1);"'
ensure "git" git 'git --version'
ensure "Composer" composer 'composer --version'

for ext in phar mbstring json; do
  php -r "exit(extension_loaded('$ext') ? 0 : 1);" || fail "PHP's $ext extension is missing: install it for $(php -r 'echo PHP_BINARY;')"
done

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
say "Downloading lockstep.phar ($VERSION)…"
if command -v curl >/dev/null 2>&1; then
  curl -fsSL "$BASE/lockstep.phar" -o "$TMP/lockstep.phar" || fail "download failed: $BASE/lockstep.phar"
  curl -fsSL "$BASE/lockstep.phar.sha256" -o "$TMP/lockstep.phar.sha256" || fail "download failed: $BASE/lockstep.phar.sha256"
else
  wget -q "$BASE/lockstep.phar" -O "$TMP/lockstep.phar" || fail "download failed: $BASE/lockstep.phar"
  wget -q "$BASE/lockstep.phar.sha256" -O "$TMP/lockstep.phar.sha256" || fail "download failed: $BASE/lockstep.phar.sha256"
fi

expected="$(cut -d' ' -f1 < "$TMP/lockstep.phar.sha256")"
if command -v sha256sum >/dev/null 2>&1; then
  actual="$(sha256sum "$TMP/lockstep.phar" | cut -d' ' -f1)"
else
  actual="$(shasum -a 256 "$TMP/lockstep.phar" | cut -d' ' -f1)"
fi
[ -n "$expected" ] && [ "$expected" = "$actual" ] || fail "the download does not match its published SHA-256: not installed."
say "Checksum verified."

mkdir -p "$INSTALL_DIR"
mv "$TMP/lockstep.phar" "$INSTALL_DIR/lockstep"
chmod 755 "$INSTALL_DIR/lockstep"
"$INSTALL_DIR/lockstep" --version >/dev/null || fail "lockstep was installed in $INSTALL_DIR but does not run: see the error above."
say "Installed: $INSTALL_DIR/lockstep ($("$INSTALL_DIR/lockstep" --version))"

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
      printf '\n# Lockstep\n%s\n' "$line" >> "$profile"
      say "Added. Open a new terminal, or run: $line"
    else
      say "Add this line to your shell profile: $line"
    fi ;;
esac

say ""
say "Next: lockstep init /path/to/your/app --copy-database --php=8.1"
say "Guide: https://lockstep.tech/docs/start/first-upgrade/"
