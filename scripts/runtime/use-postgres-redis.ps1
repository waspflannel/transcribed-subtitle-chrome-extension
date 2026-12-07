[CmdletBinding()]
param(
    [string]$Php,
    [string]$AppUrl = "http://127.0.0.1:8001",
    [switch]$PreserveEnvironment,
    [switch]$SkipDocker,
    [switch]$SkipMigrate,
    [switch]$SkipRuntimeCheck
)

$ErrorActionPreference = "Stop"
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$Root = Resolve-Path (Join-Path $ScriptDir "..\..")
$Backend = Join-Path $Root "app\backend"
$EnvPath = Join-Path $Backend ".env"
$ExampleEnvPath = Join-Path $Backend ".env.example"

. (Join-Path $ScriptDir 'php-runtime.ps1')

function Invoke-RuntimePhp {
    param([string[]]$CommandArgs)
    & $phpBinary @CommandArgs
    if ($LASTEXITCODE -ne 0) { throw "PHP command failed: $($CommandArgs -join ' ')" }
}

function Set-EnvValues {
    param(
        [string]$Path,
        [hashtable]$Values
    )

    $content = if (Test-Path -LiteralPath $Path) { @(Get-Content -LiteralPath $Path) } else { @() }
    $lines = [System.Collections.Generic.List[string]]::new()
    foreach ($existing in $content) {
        $lines.Add($existing)
    }

    $dirty = $false
    foreach ($entry in $Values.GetEnumerator()) {
        $key = "$($entry.Key)"
        $line = "$key=$($entry.Value)"
        $pattern = "^$([regex]::Escape($key))="
        $found = $false

        for ($i = 0; $i -lt $lines.Count; $i++) {
            if ($lines[$i] -match $pattern) {
                $found = $true
                if ($lines[$i] -ne $line) {
                    if ($PreserveEnvironment) {
                        throw "The local profile needs to change $key. Restart both backend and workers without -SkipBackend to apply it."
                    }
                    $lines[$i] = $line
                    $dirty = $true
                }
                break
            }
        }

        if (-not $found) {
            if ($PreserveEnvironment) {
                throw "The local profile needs to change $key. Restart both backend and workers without -SkipBackend to apply it."
            }
            $lines.Add($line)
            $dirty = $true
        }
    }

    if ($dirty) {
        Set-Content -LiteralPath $Path -Value @($lines)
    }
}

$phpBinary = Resolve-PhpBinary -Preferred $Php -BackendPath $Backend
Write-Host "Using PHP: $phpBinary"

if (-not (Test-Path $EnvPath)) {
    if ($PreserveEnvironment) { throw 'The local profile is missing. Start without -SkipBackend to create it.' }
    Copy-Item -LiteralPath $ExampleEnvPath -Destination $EnvPath
}

$runtimeEnv = @{
    APP_URL = $AppUrl
    DB_CONNECTION = "pgsql"
    DB_HOST = "127.0.0.1"
    DB_PORT = "55432"
    DB_DATABASE = "transcribed_subtitle_extension"
    DB_USERNAME = "subtitle"
    DB_PASSWORD = "subtitle"
    DB_SCHEMA = "public"
    DB_SSLMODE = "prefer"
    CACHE_STORE = "database"
    QUEUE_CONNECTION = "redis"
    SUBTITLE_QUEUE_CONNECTION = "redis"
    SUBTITLE_GENERATION_QUEUE = "subtitle-generation"
    SUBTITLE_BATCH_QUEUE = "subtitle-batch"
    SUBTITLE_CONCURRENCY_CACHE_STORE = "subtitle_concurrency"
    SUBTITLE_CONCURRENCY_REDIS_CONNECTION = "cache"
    SUBTITLE_CONCURRENCY_REDIS_LOCK_CONNECTION = "cache"
    REDIS_CLIENT = "predis"
    REDIS_HOST = "127.0.0.1"
    REDIS_PORT = "56379"
    REDIS_DB = "0"
    REDIS_CACHE_DB = "1"
    REDIS_QUEUE_CONNECTION = "queue"
    REDIS_QUEUE_HOST = "127.0.0.1"
    REDIS_QUEUE_PORT = "56379"
    REDIS_QUEUE_DB = "2"
    REDIS_QUEUE = "subtitle-generation"
}

Set-EnvValues -Path $EnvPath -Values $runtimeEnv

if (-not $SkipDocker) {
    Push-Location $Root
    try {
        docker compose up --wait postgres redis

        if ($LASTEXITCODE -ne 0) {
            throw "docker compose up failed with code $LASTEXITCODE."
        }
    } catch {
        throw "Docker services could not be started. Start Docker Desktop, then rerun this script."
    } finally {
        Pop-Location
    }
}

Push-Location $Backend
try {
    if (Test-Path -LiteralPath (Join-Path $Backend "bootstrap\cache\config.php")) {
        Invoke-RuntimePhp @("artisan", "config:clear")
    }
    if (-not $SkipRuntimeCheck) {
        Invoke-RuntimePhp @("artisan", "subtitles:runtime-check", "--json") | Out-Null
    }

    if (-not $SkipMigrate) {
        Invoke-RuntimePhp @("artisan", "migrate", "--force")
    }
} finally {
    Pop-Location
}

Write-Host "Postgres + Redis runtime profile is selected in app/backend/.env."
