# Gradus installer for Windows (PowerShell 5.1+).
#
#   irm https://getgradus.dev/install.ps1 | iex
#
# Downloads gradus.phar from the latest GitHub release, checks it against its published SHA-256, and installs it in
# %LOCALAPPDATA%\Gradus with a `gradus` command on your user PATH (no administrator rights). If PHP 8.3+, git or
# Composer are missing it says how to install them (winget for PHP and git, getcomposer.org for Composer), and can do it
# for you after asking.
#
# Options (environment variables): GRADUS_VERSION, GRADUS_INSTALL_DIR, GRADUS_DOWNLOAD_URL, GRADUS_YES=1.
$ErrorActionPreference = 'Stop'

$Repo = if ($env:GRADUS_REPO) { $env:GRADUS_REPO } else { 'gradusphp/gradus' }
$Version = if ($env:GRADUS_VERSION) { $env:GRADUS_VERSION } else { 'latest' }
$InstallDir = if ($env:GRADUS_INSTALL_DIR) { $env:GRADUS_INSTALL_DIR } else { Join-Path $env:LOCALAPPDATA 'Gradus' }
$Base = if ($env:GRADUS_DOWNLOAD_URL) { $env:GRADUS_DOWNLOAD_URL }
        elseif ($Version -eq 'latest') { "https://github.com/$Repo/releases/latest/download" }
        else { "https://github.com/$Repo/releases/download/$Version" }

function Fail($message) { Write-Host "gradus install: $message" -ForegroundColor Red; exit 1 }

function Ask($question) {
  if ($env:GRADUS_YES -eq '1') { return $true }
  try { $answer = Read-Host "$question [y/N]" } catch { return $false }
  return $answer -match '^(y|yes|s|si)$'
}

function Test-Command($block) { try { & $block *> $null; return $LASTEXITCODE -eq 0 } catch { return $false } }

function Update-SessionPath {
  $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
}

function Ensure($name, $wingetId, $check) {
  if (Test-Command $check) { return }
  Write-Host ""
  Write-Host "$name is needed and was not found."
  if (Get-Command winget -ErrorAction SilentlyContinue) {
    $cmd = "winget install --id $wingetId --exact --accept-source-agreements --accept-package-agreements"
    Write-Host "It can be installed with:"
    Write-Host "  $cmd"
    if (Ask 'Run this command now?') {
      winget install --id $wingetId --exact --accept-source-agreements --accept-package-agreements
      Update-SessionPath
      if (Test-Command $check) { return }
      Fail "$name is still not found after the installation: open a new terminal and run this installer again."
    }
  }
  Fail "install $name, then run this installer again (see https://getgradus.dev/docs/start/requirements/)."
}

Write-Host 'Gradus installer'
Ensure 'PHP 8.3 or newer' 'PHP.PHP.8.4' { php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' }
Ensure 'git' 'Git.Git' { git --version }
# Composer 2.9+: it refuses releases with known vulnerabilities, which the upgrade plan relies on.
function Test-Composer {
  $line = (& composer --version --no-ansi 2>$null | Select-Object -First 1)
  if ($line -match 'Composer (?:version )?(\d+)\.(\d+)') { return ([version]"$($Matches[1]).$($Matches[2])" -ge [version]'2.9') }
  return $false
}
if (-not (Test-Composer)) {
  # Composer has no winget package: its official composer.phar, checked against its published SHA-256, next to gradus.
  Write-Host ''
  if (Test-Command { composer --version }) { Write-Host "Composer 2.9 or newer is needed; found $(composer --version --no-ansi 2>$null | Select-Object -First 1)." }
  else { Write-Host 'Composer 2.9 or newer is needed and was not found.' }
  if (-not (Ask "Download Composer (getcomposer.org) into $InstallDir?")) { Fail 'install Composer 2.9+ (https://getcomposer.org/download/), then run this installer again.' }
  New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null
  $ProgressPreference = 'SilentlyContinue'
  Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile "$InstallDir\composer.phar" -UseBasicParsing
  $sum = ((Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar.sha256' -UseBasicParsing).Content -split '\s+')[0].ToLower()
  if ($sum -ne (Get-FileHash "$InstallDir\composer.phar" -Algorithm SHA256).Hash.ToLower()) { Remove-Item "$InstallDir\composer.phar"; Fail 'Composer did not match its published SHA-256: not installed.' }
  Set-Content -Path "$InstallDir\composer.cmd" -Encoding ASCII -Value "@php `"%~dp0composer.phar`" %*"
  # First, so it wins over an older composer elsewhere on the PATH for the rest of this installer.
  $env:Path = "$InstallDir;$env:Path"
  if (-not (Test-Composer)) { Fail 'Composer 2.9+ is still not found after the installation: open a new terminal and run this installer again.' }
}

foreach ($ext in 'phar', 'mbstring', 'openssl') {
  if (-not (Test-Command { php -r "exit(extension_loaded('$ext') ? 0 : 1);" })) {
    Fail "PHP's $ext extension is not enabled: enable it in php.ini ($(php --ini | Select-String 'Loaded Configuration'))."
  }
}

$tmp = Join-Path ([IO.Path]::GetTempPath()) ("gradus-" + [Guid]::NewGuid())
New-Item -ItemType Directory -Path $tmp | Out-Null
try {
  Write-Host "Downloading gradus.phar ($Version)..."
  $ProgressPreference = 'SilentlyContinue'
  Invoke-WebRequest "$Base/gradus.phar" -OutFile "$tmp\gradus.phar" -UseBasicParsing
  Invoke-WebRequest "$Base/gradus.phar.sha256" -OutFile "$tmp\gradus.phar.sha256" -UseBasicParsing
  $expected = ((Get-Content "$tmp\gradus.phar.sha256" -Raw) -split '\s+')[0].ToLower()
  $actual = (Get-FileHash "$tmp\gradus.phar" -Algorithm SHA256).Hash.ToLower()
  if (-not $expected -or $expected -ne $actual) { Fail 'the download does not match its published SHA-256: not installed.' }
  Write-Host 'Checksum verified.'

  New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null
  Move-Item -Force "$tmp\gradus.phar" "$InstallDir\gradus.phar"
  Set-Content -Path "$InstallDir\gradus.cmd" -Encoding ASCII -Value "@php `"%~dp0gradus.phar`" %*"
} finally {
  Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
}

$userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
if (-not (($userPath -split ';') -contains $InstallDir)) {
  [Environment]::SetEnvironmentVariable('Path', ($userPath.TrimEnd(';') + ';' + $InstallDir), 'User')
  $env:Path += ";$InstallDir"
  Write-Host "Added $InstallDir to your user PATH (new terminals pick it up)."
}

& "$InstallDir\gradus.cmd" --version
if ($LASTEXITCODE -ne 0) { Fail "gradus was installed in $InstallDir but does not run: see the error above." }
Write-Host ''
Write-Host 'Next: gradus init C:\path\to\your\app --copy-database --php=8.1'
Write-Host 'Guide: https://getgradus.dev/docs/start/first-upgrade/'
