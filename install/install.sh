#!/bin/sh
# Gradus installer for macOS and Linux.
#
#   curl -fsSL https://getgradus.dev/install.sh | sh
#
# Downloads gradus.phar from the latest GitHub release, checks it against its published SHA-256, and installs it
# as ~/.local/bin/gradus (no sudo). If PHP 8.3+, git or Composer 2.9+ are missing it says how to install them, and can
# do it for you after asking (on Linux, Composer is the official composer.phar, put next to gradus). Nothing else on
# the machine is changed.
#
# Options (environment variables):
#   GRADUS_VERSION=v0.1.0        a specific release instead of the latest
#   GRADUS_INSTALL_DIR=/path     where to put the gradus command (default: ~/.local/bin)
#   GRADUS_DOWNLOAD_URL=https://…  base URL of the release files (mirrors, testing)
#   GRADUS_YES=1                 answer yes to every question (unattended installs)
set -eu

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
  # $1: php | git | composer
  case "$OS" in
    Darwin)
      command -v brew >/dev/null 2>&1 || { say "Homebrew is needed first: https://brew.sh"; return 1; }
      case "$1" in
        php) echo "brew install shivammathur/php/php@8.5 && brew link --overwrite --force shivammathur/php/php@8.5" ;;
        composer) echo "brew upgrade composer 2>/dev/null || brew install composer" ;;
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

# Composer 2.9+: it refuses releases with known vulnerabilities, which the upgrade plan relies on (and older ones
# fail on some old lock files). The system's package (apt ships 2.7) is often older.
composer_ok() {
  v="$(composer --version --no-ansi 2>/dev/null | sed -n 's/^Composer \(version \)\{0,1\}\([0-9][0-9]*\)\.\([0-9][0-9]*\).*/\2 \3/p' | head -n 1)"
  [ -n "$v" ] || return 1
  set -- $v
  [ "$1" -gt 2 ] || { [ "$1" -eq 2 ] && [ "$2" -ge 9 ]; }
}
# The official composer.phar, checked against its published SHA-256, as $INSTALL_DIR/composer (no sudo).
install_composer_phar() {
  d="$(mktemp -d)"
  curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o "$d/composer.phar" \
    && curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar.sha256 -o "$d/composer.phar.sha256" \
    || { rm -rf "$d"; fail "Composer could not be downloaded from getcomposer.org."; }
  want="$(cut -d' ' -f1 < "$d/composer.phar.sha256")"
  if command -v sha256sum >/dev/null 2>&1; then got="$(sha256sum "$d/composer.phar" | cut -d' ' -f1)"; else got="$(shasum -a 256 "$d/composer.phar" | cut -d' ' -f1)"; fi
  [ -n "$want" ] && [ "$want" = "$got" ] || { rm -rf "$d"; fail "Composer did not match its published SHA-256: not installed."; }
  mkdir -p "$INSTALL_DIR" && mv "$d/composer.phar" "$INSTALL_DIR/composer" && chmod 755 "$INSTALL_DIR/composer"
  rm -rf "$d"
}
ORIGINAL_PATH="$PATH"
if ! composer_ok; then
  say ""
  if command -v composer >/dev/null 2>&1; then
    say "Composer 2.9 or newer is needed; found $(composer --version --no-ansi 2>/dev/null | head -n 1)."
  else
    say "Composer 2.9 or newer is needed and was not found."
  fi
  if [ "$OS" = Darwin ]; then
    cmd="$(install_command composer)" || fail "install Composer 2.9+ (https://getcomposer.org/download/), then run this installer again."
    say "It can be installed with:"
    say "  $cmd"
    ask "Run this command now?" || fail "install Composer 2.9+ (https://getcomposer.org/download/), then run this installer again."
    sh -c "$cmd" || fail "the installation of Composer failed: install it by hand, then run this installer again."
  else
    say "Gradus can download the official composer.phar from getcomposer.org, check its SHA-256 and put it in $INSTALL_DIR (no sudo)."
    ask "Download it now?" || fail "install Composer 2.9+ (https://getcomposer.org/download/), then run this installer again."
    install_composer_phar
    PATH="$INSTALL_DIR:$PATH"
    export PATH
  fi
  composer_ok || fail "Composer 2.9+ is still not found after the installation: open a new terminal and run this installer again."
  say "Composer: $(command -v composer) ($(composer --version --no-ansi 2>/dev/null | head -n 1))"
  # An older composer first in the PATH would still be the one Gradus runs.
  first="$(PATH="$ORIGINAL_PATH" command -v composer 2>/dev/null || true)"
  case ":$ORIGINAL_PATH:" in *":$INSTALL_DIR:"*) in_path=1 ;; *) in_path=0 ;; esac
  if [ "$in_path" = 1 ] && [ -n "$first" ] && [ "$first" != "$INSTALL_DIR/composer" ] && [ -x "$INSTALL_DIR/composer" ]; then
    say "Note: $first comes before $INSTALL_DIR in your PATH and is older. Remove it (e.g. sudo apt remove composer) or put $INSTALL_DIR first."
  fi
fi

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

mkdir -p "$INSTALL_DIR"
mv "$TMP/gradus.phar" "$INSTALL_DIR/gradus"
chmod 755 "$INSTALL_DIR/gradus"
"$INSTALL_DIR/gradus" --version >/dev/null || fail "gradus was installed in $INSTALL_DIR but does not run: see the error above."
say "Installed: $INSTALL_DIR/gradus ($("$INSTALL_DIR/gradus" --version))"

case ":$ORIGINAL_PATH:" in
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
