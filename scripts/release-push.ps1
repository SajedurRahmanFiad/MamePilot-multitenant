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
$vpsDockerProvisionerPath = Join-Path $repoRoot 'scripts\provision-vps-docker.sh'
$sshKeyPath = Join-Path $env:USERPROFILE '.ssh\id_ed25519'
$vpsTarget = 'fiad@160.236.59.24'
$vpsRootTarget = 'root@160.236.59.24'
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

function Invoke-VpsRootCommand {
  param([Parameter(Mandatory = $true)][string]$Command)

  Write-Host "VPS root: $Command"
  $output = & ssh.exe -i $sshKeyPath -o BatchMode=yes -o ServerAliveInterval=30 -o ServerAliveCountMax=120 $vpsRootTarget $Command
  if ($LASTEXITCODE -ne 0) {
    throw "VPS root command failed with exit code ${LASTEXITCODE}: $Command"
  }
  if ($output) { $output | ForEach-Object { Write-Host $_ } }
  return ($output -join "`n")
}

function Invoke-VpsDockerProvisioning {
  if (-not (Test-Path $vpsDockerProvisionerPath)) {
    throw "VPS Docker provisioner not found: $vpsDockerProvisionerPath"
  }

  $remotePath = "/tmp/mamepilot-provision-docker-$PID.sh"
  $localPath = Join-Path ([System.IO.Path]::GetTempPath()) "mamepilot-provision-docker-$PID.sh"
  Write-Host "Checking Docker Engine and Compose on the VPS; installing them from Docker's official Ubuntu repository if needed..."
  $scriptContent = [System.IO.File]::ReadAllText($vpsDockerProvisionerPath)
  $normalizedScript = $scriptContent.Replace("`r`n", "`n").Replace("`r", "`n")
  Write-Utf8NoBom -Path $localPath -Value $normalizedScript

  try {
    $copyArguments = @('-i', $sshKeyPath, '-o', 'BatchMode=yes', $localPath, "${vpsRootTarget}:$remotePath")
    & scp.exe @copyArguments
    if ($LASTEXITCODE -ne 0) { throw "Could not upload the temporary VPS Docker provisioner (exit code $LASTEXITCODE)." }

    $null = Invoke-VpsRootCommand "bash $remotePath fiad"
  }
  finally {
    if (Test-Path -LiteralPath $localPath) { Remove-Item -LiteralPath $localPath -Force }
    & ssh.exe -i $sshKeyPath -o BatchMode=yes $vpsRootTarget "rm -f -- $remotePath"
  }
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
Invoke-VpsDockerProvisioning
$null = Invoke-VpsCommand "cd $vpsSource && bash scripts/ensure-vps-vector-services.sh"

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
  Push-Location (Join-Path $repoRoot 'customer-handling-system')
  try {
    if (-not (Test-Path (Join-Path (Get-Location) 'node_modules'))) {
      npm ci
      if ($LASTEXITCODE -ne 0) { throw "Customer-handling dependency installation failed with exit code $LASTEXITCODE" }
    }
    npm run build
    if ($LASTEXITCODE -ne 0) { throw "Customer-handling frontend build failed with exit code $LASTEXITCODE" }
  }
  finally {
    Pop-Location
  }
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

$null = Invoke-VpsRootCommand "cd $vpsSource && bash scripts/provision-vps-docker.sh fiad"
$null = Invoke-VpsCommand "cd $vpsSource && bash scripts/ensure-vps-vector-services.sh"
$null = Invoke-VpsRootCommand "cd $vpsSource && bash scripts/ensure-vps-php-upload-limits.sh"
$null = Invoke-VpsRootCommand "cd $vpsSource && bash scripts/ensure-vps-upload-storage.sh"

Write-Host 'Building the production frontend on the VPS...'
$null = Invoke-VpsCommand "cd $vpsSource && VITE_PLATFORM_ROOT_DOMAIN=app.fiad.me NODE_OPTIONS=--max-old-space-size=768 npm run build"
$null = Invoke-VpsCommand "cd $vpsSource/customer-handling-system && if [ ! -d node_modules ]; then npm ci; fi && npm run build"

Write-Host 'Publishing frontend files while preserving uploads...'
$null = Invoke-VpsCommand "cd $vpsSource && test -w $vpsPublic && test -d customer-handling-system/dist && rsync -a --delete --exclude=uploads/ --exclude=customer-handling/ $vpsSource/dist/ $vpsPublic/"
$null = Invoke-VpsCommand "mkdir -p $vpsPublic/api $vpsPublic/customer-handling/api && cp $vpsSource/deploy/cpanel-template/public_html/api/app-root.php $vpsPublic/api/app-root.php && rsync -a --delete --exclude=api/ $vpsSource/customer-handling-system/dist/ $vpsPublic/customer-handling/ && cp $vpsSource/deploy/cpanel-template/public_html/customer-handling/.htaccess $vpsPublic/customer-handling/.htaccess && cp $vpsSource/deploy/cpanel-template/public_html/customer-handling/api/index.php $vpsPublic/customer-handling/api/index.php"
$null = Invoke-VpsRootCommand "cd $vpsSource && bash scripts/ensure-vps-customer-handling-nginx.sh"

Write-Host 'Applying central and tenant database schema updates...'
$null = Invoke-VpsCommand "cd $vpsSource && php -l backend/src/MessengerApi.php && php -l backend/src/WhatsAppApi.php && php backend/bin/platform_install.php && php backend/bin/update_tenant_schemas.php && php backend/bin/migrate_tenants.php"
$null = Invoke-VpsRootCommand "cd $vpsSource && bash scripts/ensure-vps-playground-worker.sh"

Write-Host 'Checking the deployed application health...'
$health = Invoke-VpsCommand 'curl -fsS https://app.fiad.me/api/?action=health'
if ($health -notmatch '"ok"\s*:\s*true') {
  throw "The VPS health endpoint did not report success: $health"
}
$tenantHost = (Invoke-VpsCommand "cd $vpsSource && php backend/bin/active_tenant_hostname.php").Trim()
if ($tenantHost -notmatch '^[A-Za-z0-9.-]+$') {
  throw "Could not determine a valid active tenant hostname for the Customer Handling health check: $tenantHost"
}
$customerHandlingHealth = Invoke-VpsCommand "curl -fsS --max-time 15 https://$tenantHost/customer-handling/api/health"
if ($customerHandlingHealth -notmatch '"ok"\s*:\s*true') {
  throw "The Customer Handling API health endpoint did not report success: $customerHandlingHealth"
}

Write-Host "Deployed v$newVersion ($releaseCommit) to the MamePilot VPS."
