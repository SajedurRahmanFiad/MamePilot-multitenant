param(
  [ValidateSet('patch', 'minor', 'major')][string]$Part = 'patch',
  [string]$Message = ''
)

$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$versionPath = Join-Path $repoRoot 'VERSION'
$packagePath = Join-Path $repoRoot 'package.json'
$schemaPath = Join-Path $repoRoot 'backend\database\schema.sql'
$seedPath = Join-Path $repoRoot 'backend\database\seed.sql'
$schemaOnlyPath = Join-Path $repoRoot 'backend\database\schema-only.sql'
$sshKeyPath = Join-Path $env:USERPROFILE '.ssh\id_ed25519'
$vpsTarget = 'fiad@160.236.59.24'
$vpsSource = '/var/www/mamepilot/source'
$vpsPublic = '/var/www/mamepilot/public'

function Write-Utf8NoBom {
  param(
    [Parameter(Mandatory = $true)][string]$Path,
    [Parameter(Mandatory = $true)][string]$Value
  )

  $encoding = New-Object System.Text.UTF8Encoding($false)
  [System.IO.File]::WriteAllText($Path, $Value, $encoding)
}

function Invoke-VpsCommand {
  param([Parameter(Mandatory = $true)][string]$Command)

  Write-Host "VPS: $Command"
  $output = & ssh.exe -i $sshKeyPath -o BatchMode=yes -o ServerAliveInterval=30 -o ServerAliveCountMax=120 $vpsTarget $Command
  if ($LASTEXITCODE -ne 0) {
    throw "VPS command failed with exit code ${LASTEXITCODE}: $Command"
  }
  if ($output) { $output | ForEach-Object { Write-Host $_ } }
  return ($output -join "`n")
}

if (-not (Test-Path $versionPath)) {
  throw "VERSION file not found: $versionPath"
}
if (-not (Test-Path $packagePath)) {
  throw "package.json not found: $packagePath"
}
if (-not (Test-Path $sshKeyPath)) {
  throw "VPS SSH key not found: $sshKeyPath"
}

Write-Host 'Checking VPS access and protected runtime configuration...'
$null = Invoke-VpsCommand "cd $vpsSource && test -s .env && test -d $vpsPublic/uploads && echo vps-ready"

$currentVersion = (Get-Content $versionPath -Raw).Trim()
if ($currentVersion -notmatch '^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$') {
  throw "Invalid VERSION value: $currentVersion"
}

$baseVersion = $currentVersion -replace '[-+].*$', ''
$parts = $baseVersion -split '\.' | ForEach-Object { [int]$_ }
if ($parts.Count -ne 3) {
  throw "VERSION must be semantic version format MAJOR.MINOR.PATCH: $currentVersion"
}

switch ($Part) {
  'major' { $parts[0]++; $parts[1] = 0; $parts[2] = 0 }
  'minor' { $parts[1]++; $parts[2] = 0 }
  'patch' { 
    if ($parts[2] -ge 99) {
      $parts[1]++
      $parts[2] = 0
    } else {
      $parts[2]++
    }
  }
}

$newVersion = '{0}.{1}.{2}' -f $parts[0], $parts[1], $parts[2]
Write-Utf8NoBom -Path $versionPath -Value "$newVersion`n"

$packageJson = Get-Content $packagePath -Raw
$packageJson = $packageJson.TrimStart([char]0xFEFF)
$packageJson = $packageJson -replace '"version"\s*:\s*"[^"]*"', "`"version`": `"$newVersion`""
Write-Utf8NoBom -Path $packagePath -Value $packageJson

Write-Host 'Building frontend before release...'
$previousPlatformRootDomain = $env:VITE_PLATFORM_ROOT_DOMAIN
$env:VITE_PLATFORM_ROOT_DOMAIN = 'app.fiad.me'
Push-Location $repoRoot
try {
  npm run build
  if ($LASTEXITCODE -ne 0) { throw "npm run build failed with exit code $LASTEXITCODE" }
}
finally {
  Pop-Location
  $env:VITE_PLATFORM_ROOT_DOMAIN = $previousPlatformRootDomain
}

Write-Host 'Synchronizing production-safe schema-only artifact...'
Push-Location $repoRoot
try {
  & powershell.exe -ExecutionPolicy Bypass -File '.\scripts\sync-schema-only.ps1'
  if ($LASTEXITCODE -ne 0) { throw "sync-schema-only.ps1 failed with exit code $LASTEXITCODE" }
}
finally {
  Pop-Location
}

Write-Host 'Preparing cPanel auto-update release package...'
Push-Location $repoRoot
try {
  & powershell.exe -ExecutionPolicy Bypass -File '.\scripts\publish-cpanel-release.ps1' -SkipBuild
  if ($LASTEXITCODE -ne 0) { throw "publish-cpanel-release.ps1 failed with exit code $LASTEXITCODE" }
}
finally {
  Pop-Location
}

Push-Location $repoRoot
try {
  git add .
  if ($LASTEXITCODE -ne 0) { throw "git add failed with exit code $LASTEXITCODE" }

  $commitMessage = if ($Message.Trim() -ne '') { $Message.Trim() } else { "Release v$newVersion" }
  git commit -m $commitMessage
  if ($LASTEXITCODE -ne 0) { throw "git commit failed with exit code $LASTEXITCODE" }
  git push
  if ($LASTEXITCODE -ne 0) { throw "git push failed with exit code $LASTEXITCODE" }
}
finally {
  Pop-Location
}

$releaseCommit = (git -C $repoRoot rev-parse HEAD).Trim()
if ($LASTEXITCODE -ne 0 -or $releaseCommit -notmatch '^[0-9a-f]{40}$') {
  throw 'Could not read the release commit hash after pushing.'
}

Write-Host 'Preserving any existing VPS checkout changes before fast-forwarding...'
$serverStatus = Invoke-VpsCommand "cd $vpsSource && git status --porcelain"
if (-not [string]::IsNullOrWhiteSpace($serverStatus)) {
  $null = Invoke-VpsCommand "cd $vpsSource && git stash push -u -m before-MamePilot-deployment-$newVersion"
}

Write-Host 'Pulling the pushed release onto the VPS...'
$null = Invoke-VpsCommand "cd $vpsSource && git pull --ff-only origin main"
$serverCommit = Invoke-VpsCommand "cd $vpsSource && git rev-parse HEAD"
if ($serverCommit.Trim() -ne $releaseCommit) {
  throw "VPS commit $($serverCommit.Trim()) does not match pushed release $releaseCommit."
}

Write-Host 'Building the production frontend on the VPS...'
$null = Invoke-VpsCommand "cd $vpsSource && VITE_PLATFORM_ROOT_DOMAIN=app.fiad.me NODE_OPTIONS=--max-old-space-size=768 npm run build"

Write-Host 'Publishing frontend files while preserving uploads...'
$null = Invoke-VpsCommand "cd $vpsSource && test -w $vpsPublic && rsync -a --delete --exclude=uploads/ $vpsSource/dist/ $vpsPublic/"

Write-Host 'Applying central and tenant database schema updates...'
$null = Invoke-VpsCommand "cd $vpsSource && php -l backend/src/MessengerApi.php && php -l backend/src/WhatsAppApi.php && php backend/bin/platform_install.php && php backend/bin/update_tenant_schemas.php && php backend/bin/migrate_tenants.php"

Write-Host 'Checking the deployed application health...'
$health = Invoke-VpsCommand 'curl -fsS https://app.fiad.me/api/?action=health'
if ($health -notmatch '"ok"\s*:\s*true') {
  throw "The VPS health endpoint did not report success: $health"
}

Write-Host "Deployed v$newVersion ($releaseCommit) to the MamePilot VPS."
