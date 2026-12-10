param(
  [string]$DocumentRootFolder = 'public_html',
  [string]$BackendFolder = 'mamepilot_backend',
  [string]$PackageName = 'cpanel-mamepilot-package',
  [switch]$SkipBuild,
  [switch]$NoZip
)

$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
if ($BackendFolder -in @('.', '..') -or [System.IO.Path]::GetFileName($BackendFolder) -ne $BackendFolder) {
  throw 'BackendFolder must be a single folder name, not a path.'
}
$deployRoot = Join-Path $repoRoot 'deploy'
$templateRoot = Join-Path $deployRoot 'cpanel-template'
$packageRoot = Join-Path $deployRoot $PackageName
$publicRoot = Join-Path $packageRoot $DocumentRootFolder
$appRoot = Join-Path $packageRoot $BackendFolder
$zipPath = Join-Path $deployRoot ($PackageName + '.zip')

if (-not $SkipBuild) {
  Write-Host 'Building frontend...'
  Push-Location $repoRoot
  try {
    npm run build
    if ($LASTEXITCODE -ne 0) {
      throw "MamePilot frontend build failed with exit code $LASTEXITCODE"
    }

  }
  finally {
    Pop-Location
  }
}

if (Test-Path $packageRoot) {
  Remove-Item $packageRoot -Recurse -Force
}

if (Test-Path $zipPath) {
  Remove-Item $zipPath -Force
}

New-Item -ItemType Directory -Path $publicRoot -Force | Out-Null
New-Item -ItemType Directory -Path $appRoot -Force | Out-Null
New-Item -ItemType Directory -Path (Join-Path $publicRoot 'api') -Force | Out-Null
New-Item -ItemType Directory -Path (Join-Path $publicRoot 'customer-handling\api') -Force | Out-Null
New-Item -ItemType Directory -Path (Join-Path $appRoot 'customer-handling-system\backend') -Force | Out-Null

Write-Host 'Copying frontend build...'
Copy-Item -Path (Join-Path $repoRoot 'dist\*') -Destination $publicRoot -Recurse -Force

Write-Host 'Copying cPanel frontend template...'
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\.htaccess') -Destination (Join-Path $publicRoot '.htaccess') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\.env.example') -Destination (Join-Path $publicRoot '.env.example') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\customer-handling\.htaccess') -Destination (Join-Path $publicRoot 'customer-handling\.htaccess') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\customer-handling\api\index.php') -Destination (Join-Path $publicRoot 'customer-handling\api\index.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\.htaccess') -Destination (Join-Path $publicRoot 'api\.htaccess') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\app-root.php') -Destination (Join-Path $publicRoot 'api\app-root.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\index.php') -Destination (Join-Path $publicRoot 'api\index.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\update.php') -Destination (Join-Path $publicRoot 'api\update.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\trigger_update.php') -Destination (Join-Path $publicRoot 'api\trigger_update.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\webhook-survey.php') -Destination (Join-Path $publicRoot 'api\webhook-survey.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\whatsapp-webhook.php') -Destination (Join-Path $publicRoot 'api\whatsapp-webhook.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\messenger-webhook.php') -Destination (Join-Path $publicRoot 'api\messenger-webhook.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\woocommerce-webhook.php') -Destination (Join-Path $publicRoot 'api\woocommerce-webhook.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\shopify-webhook.php') -Destination (Join-Path $publicRoot 'api\shopify-webhook.php') -Force
Copy-Item -LiteralPath (Join-Path $templateRoot 'public_html\api\courier-webhook.php') -Destination (Join-Path $publicRoot 'api\courier-webhook.php') -Force

Write-Host 'Copying backend app...'
Copy-Item -Path (Join-Path $repoRoot 'backend') -Destination (Join-Path $appRoot 'backend') -Recurse -Force
Copy-Item -Path (Join-Path $repoRoot 'migrations') -Destination (Join-Path $appRoot 'migrations') -Recurse -Force
Write-Host 'Copying customer-handling backend runtime...'
$customerHandlingRoot = Join-Path $appRoot 'customer-handling-system'
$customerHandlingBackendSource = Join-Path $repoRoot 'customer-handling-system\backend'
$customerHandlingBackendTarget = Join-Path $customerHandlingRoot 'backend'
foreach ($directory in @('config', 'routes', 'src')) {
  Copy-Item -Path (Join-Path $customerHandlingBackendSource $directory) -Destination $customerHandlingBackendTarget -Recurse -Force
}
New-Item -ItemType Directory -Path (Join-Path $customerHandlingBackendTarget 'database') -Force | Out-Null
New-Item -ItemType Directory -Path (Join-Path $customerHandlingBackendTarget 'public') -Force | Out-Null
Copy-Item -LiteralPath (Join-Path $customerHandlingBackendSource 'database\schema.mysql.sql') -Destination (Join-Path $customerHandlingBackendTarget 'database\schema.mysql.sql') -Force
Copy-Item -LiteralPath (Join-Path $customerHandlingBackendSource 'public\index.php') -Destination (Join-Path $customerHandlingBackendTarget 'public\index.php') -Force
foreach ($file in @('bootstrap.php', 'worker.php')) {
  Copy-Item -LiteralPath (Join-Path $customerHandlingBackendSource $file) -Destination (Join-Path $customerHandlingBackendTarget $file) -Force
}
$customerHandlingEnv = Join-Path $customerHandlingBackendTarget '.env'
$customerHandlingEnvLocal = Join-Path $customerHandlingBackendTarget '.env.local'
if (Test-Path $customerHandlingEnv) { Remove-Item $customerHandlingEnv -Force }
if (Test-Path $customerHandlingEnvLocal) { Remove-Item $customerHandlingEnvLocal -Force }
Copy-Item -LiteralPath (Join-Path $repoRoot '.env.example') -Destination (Join-Path $appRoot '.env.example') -Force
Copy-Item -LiteralPath (Join-Path $repoRoot 'VERSION') -Destination (Join-Path $appRoot 'VERSION') -Force
Copy-Item -LiteralPath (Join-Path $repoRoot 'VERSION') -Destination (Join-Path $packageRoot 'VERSION') -Force
foreach ($guideName in @('CPANEL_DEPLOYMENT_GUIDE.md', 'CPANEL_DEPLOYMENT.md', 'SUPABASE_TO_MARIADB_REFRESH.md')) {
  $guidePath = Join-Path $repoRoot $guideName
  if (Test-Path $guidePath) {
    Copy-Item -LiteralPath $guidePath -Destination (Join-Path $packageRoot $guideName) -Force
  }
}
$autoDeployGuide = Join-Path $repoRoot 'docs\AUTOMATIC_DEPLOYMENTS.md'
if (Test-Path $autoDeployGuide) {
  $docsDir = Join-Path $packageRoot 'docs'
  if (-not (Test-Path $docsDir)) { New-Item -ItemType Directory -Path $docsDir -Force | Out-Null }
  Copy-Item -LiteralPath $autoDeployGuide -Destination (Join-Path $docsDir 'AUTOMATIC_DEPLOYMENTS.md') -Force
}
$courierWebhookGuide = Join-Path $repoRoot 'docs\COURIER_WEBHOOKS_AND_AUTOMATIC_SHIPPING_COSTS.md'
if (Test-Path $courierWebhookGuide) {
  $docsDir = Join-Path $packageRoot 'docs'
  if (-not (Test-Path $docsDir)) { New-Item -ItemType Directory -Path $docsDir -Force | Out-Null }
  Copy-Item -LiteralPath $courierWebhookGuide -Destination (Join-Path $docsDir 'COURIER_WEBHOOKS_AND_AUTOMATIC_SHIPPING_COSTS.md') -Force
}
$shopifyGuide = Join-Path $repoRoot 'docs\SHOPIFY_INTEGRATION.md'
if (Test-Path $shopifyGuide) {
  $docsDir = Join-Path $packageRoot 'docs'
  if (-not (Test-Path $docsDir)) { New-Item -ItemType Directory -Path $docsDir -Force | Out-Null }
  Copy-Item -LiteralPath $shopifyGuide -Destination (Join-Path $docsDir 'SHOPIFY_INTEGRATION.md') -Force
}
$externalApiGuide = Join-Path $repoRoot 'docs\EXTERNAL_DATA_API.md'
$externalApiOpenApi = Join-Path $repoRoot 'docs\external-data-api.openapi.yaml'
if ((Test-Path $externalApiGuide) -and (Test-Path $externalApiOpenApi)) {
  $docsDir = Join-Path $packageRoot 'docs'
  if (-not (Test-Path $docsDir)) { New-Item -ItemType Directory -Path $docsDir -Force | Out-Null }
  Copy-Item -LiteralPath $externalApiGuide -Destination (Join-Path $docsDir 'EXTERNAL_DATA_API.md') -Force
  Copy-Item -LiteralPath $externalApiOpenApi -Destination (Join-Path $docsDir 'external-data-api.openapi.yaml') -Force
}
$whatsappCoexistenceGuide = Join-Path $repoRoot 'docs\whatsapp-business-app-coexistence.md'
if (Test-Path $whatsappCoexistenceGuide) {
  $docsDir = Join-Path $packageRoot 'docs'
  if (-not (Test-Path $docsDir)) { New-Item -ItemType Directory -Path $docsDir -Force | Out-Null }
  Copy-Item -LiteralPath $whatsappCoexistenceGuide -Destination (Join-Path $docsDir 'whatsapp-business-app-coexistence.md') -Force
}
$serverOpsGuide = Join-Path $repoRoot 'SERVER_OPS_ACTION_GUIDE.md'
if (Test-Path $serverOpsGuide) {
  Copy-Item -LiteralPath $serverOpsGuide -Destination (Join-Path $packageRoot 'SERVER_OPS_ACTION_GUIDE.md') -Force
}

$backendEnv = Join-Path $appRoot 'backend\.env'
$backendEnvLocal = Join-Path $appRoot 'backend\.env.local'
if (Test-Path $backendEnv) { Remove-Item $backendEnv -Force }
if (Test-Path $backendEnvLocal) { Remove-Item $backendEnvLocal -Force }

if (-not $NoZip) {
  Write-Host 'Creating ZIP package...'
  $zipCreated = $false
  for ($attempt = 1; $attempt -le 3 -and -not $zipCreated; $attempt++) {
    try {
      if ($attempt -gt 1) {
        Write-Host "Retrying ZIP creation (attempt $attempt of 3)..."
        Start-Sleep -Seconds 2
      }

      Add-Type -AssemblyName System.IO.Compression
      Add-Type -AssemblyName System.IO.Compression.FileSystem
      $archive = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
      try {
        $packagePrefixLength = $packageRoot.TrimEnd('\', '/').Length + 1
        Get-ChildItem -LiteralPath $packageRoot -Recurse -File -Force |
          Sort-Object FullName |
          ForEach-Object {
            $entryName = $_.FullName.Substring($packagePrefixLength).Replace('\', '/')
            $entry = $archive.CreateEntry($entryName, [System.IO.Compression.CompressionLevel]::Optimal)
            $entry.LastWriteTime = $_.LastWriteTime
            $sourceStream = $_.OpenRead()
            $entryStream = $entry.Open()
            try {
              $sourceStream.CopyTo($entryStream)
            }
            finally {
              $entryStream.Dispose()
              $sourceStream.Dispose()
            }
          }
      }
      finally {
        $archive.Dispose()
      }
      $zipCreated = $true
    }
    catch {
      if ($attempt -eq 3) {
        throw
      }
    }
  }
}

Write-Host ''
Write-Host 'cPanel package is ready.'
Write-Host "Docroot: $DocumentRootFolder"
Write-Host "Backend: $BackendFolder"
Write-Host "Folder: $packageRoot"
if (-not $NoZip) {
  Write-Host "Zip:    $zipPath"
}
