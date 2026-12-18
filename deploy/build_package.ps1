# Build script for MilesWeb Production Zip Package
param(
    [string]$OutputPath = "C:\Nubibill Laravel\deploy\nubibilling_production_release.zip"
)

Write-Host "=========================================================="
Write-Host "Creating MilesWeb Production Deployment Package..."
Write-Host "=========================================================="

$SourceDir = "C:\Nubibill Laravel"
$TempDir = Join-Path $env:TEMP "nubibilling_release_pkg"

if (Test-Path $TempDir) {
    Remove-Item -Recurse -Force $TempDir
}
New-Item -ItemType Directory -Path $TempDir | Out-Null

$IncludeDirs = @("app", "bootstrap", "config", "database", "public", "resources", "routes", "vendor")
$IncludeFiles = @("artisan", "composer.json", "composer.lock", ".env.production.example")

Write-Host "Copying core application directories..."
foreach ($dir in $IncludeDirs) {
    $src = Join-Path $SourceDir $dir
    $dst = Join-Path $TempDir $dir
    if (Test-Path $src) {
        Copy-Item -Recurse -Path $src -Destination $dst
    }
}

Write-Host "Copying root files..."
foreach ($file in $IncludeFiles) {
    $src = Join-Path $SourceDir $file
    $dst = Join-Path $TempDir $file
    if (Test-Path $src) {
        Copy-Item -Path $src -Destination $dst
    }
}

# Ensure storage directory structure exists with .gitignore
$storageDirs = @(
    "storage\app\public",
    "storage\framework\cache\data",
    "storage\framework\sessions",
    "storage\framework\testing",
    "storage\framework\views",
    "storage\logs"
)
foreach ($sDir in $storageDirs) {
    $fullPath = Join-Path $TempDir $sDir
    if (!(Test-Path $fullPath)) {
        New-Item -ItemType Directory -Path $fullPath -Force | Out-Null
    }
    Set-Content -Path (Join-Path $fullPath ".gitignore") -Value "*`n!.gitignore"
}

# Clean any temporary cache in bootstrap
$cacheDir = Join-Path $TempDir "bootstrap\cache"
Get-ChildItem -Path $cacheDir -Filter "*.php" | Remove-Item -Force

Write-Host "Compressing to $OutputPath using tar.exe..."
if (Test-Path $OutputPath) {
    Remove-Item -Force $OutputPath
}

Push-Location $TempDir
try {
    tar.exe -a -c -f $OutputPath *
} finally {
    Pop-Location
}

Remove-Item -Recurse -Force $TempDir

$zipInfo = Get-Item $OutputPath
Write-Host "=========================================================="
Write-Host "Production package created successfully!"
Write-Host "File: $($zipInfo.FullName)"
Write-Host "Size: $([math]::Round($zipInfo.Length / 1MB, 2)) MB"
Write-Host "=========================================================="
