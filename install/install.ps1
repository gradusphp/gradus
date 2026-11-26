# Gradus installer for Windows (PowerShell 5.1+).
#
#   irm https://github.com/gradusphp/gradus/releases/latest/download/install.ps1 | iex
#
# Each release carries this script next to gradus.phar, so the script and the phar always come from the same
# signed release, and installing never depends on the website.
#
# Downloads gradus.phar from the latest GitHub release, checks its SHA-256 and its signature (made offline by a
# maintainer, with one of the release keys below), and installs it in
# %LOCALAPPDATA%\Gradus with a `gradus` command on your user PATH (no administrator rights). If PHP 8.3+ or git are
# missing it says how to install them (winget), and can do it for you after asking. Composer is not needed: Gradus runs
# its own, at the version it was tested with, downloaded on first use.
#
# Options (environment variables): GRADUS_VERSION, GRADUS_INSTALL_DIR, GRADUS_DOWNLOAD_URL, GRADUS_YES=1,
# GRADUS_ALLOW_UNSIGNED=1 (a build of your own, which no release key signed).
$ErrorActionPreference = 'Stop'

# The public keys that sign releases (data/release-keys.json; bin/release-key generate keeps this line in sync).
$ReleaseKeys = '{"52f372068419404a":"QpVLGG3jIZuThBo8VBsldLBRUzNkZeW/KyKYwX83qFw=","2607f7c1c6f5b192":"bFNFsqJdbom8oKaFjHtXLD2isA0tS+OFjHPhwQY6+LQ="}'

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

  # The checksum only catches a broken download; the signature proves a maintainer published this file.
  if ($ReleaseKeys -ne '{}' -and $env:GRADUS_ALLOW_UNSIGNED -ne '1') {
    Invoke-WebRequest "$Base/gradus.phar.sig" -OutFile "$tmp\gradus.phar.sig" -UseBasicParsing
    $sodium = @()
    if (-not (Test-Command { php -r "exit(extension_loaded('sodium') ? 0 : 1);" })) {
      if (Test-Command { php -d extension=sodium -r "exit(extension_loaded('sodium') ? 0 : 1);" }) { $sodium = @('-d', 'extension=sodium') }
      else { Fail "PHP's sodium extension is not enabled (it checks the release's signature): enable it in php.ini ($(php --ini | Select-String 'Loaded Configuration'))." }
    }
    # The keys go into the script itself: PowerShell 5.1 mangles quotes in native arguments.
    $verify = @'
<?php
// Gradus release signature check: argv = keys (JSON), phar, signature file. Prints the key id when valid.
try {
    $keys = json_decode('__KEYS__', true);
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
'@
    Set-Content -Path "$tmp\verify.php" -Encoding ASCII -Value ($verify.Replace('__KEYS__', $ReleaseKeys))
    $key = & php @sodium "$tmp\verify.php" '-' "$tmp\gradus.phar" "$tmp\gradus.phar.sig"
    if ($LASTEXITCODE -ne 0) { Fail 'the download is not signed by a Gradus release key: not installed.' }
    Write-Host "Signature verified (release key $key)."
  }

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
