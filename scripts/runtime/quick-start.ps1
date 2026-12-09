[CmdletBinding()]
param(
    [string]$Php,
    [ValidateRange(1, 65535)][int]$Port = 8001,
    [ValidateRange(1, 256)][int]$GenerationWorkers = 4,
    [ValidateRange(1, 256)][int]$BatchWorkers = 8,
    [switch]$FullWorkers,
    [switch]$Restart,
    [switch]$Migrate,
    [switch]$UsePhpServe,
    [switch]$SkipExtension,
    [switch]$WithLocalAsr,
    [ValidateRange(1, 65535)][int]$LocalAsrPort = 8787,
    [string]$LocalAsrModel = "cohere-transcribe-2.0-nano",
    [switch]$WithLocalFastTranslator,
    [ValidateRange(1, 65535)][int]$LocalFastTranslatorPort = 8788,
    [string]$LocalFastTranslatorModelPath,
    [string]$LocalFastTranslatorDraftModelPath,
    [ValidateRange(1, 16)][int]$LocalFastTranslatorDraftMax = 6,
    [switch]$WithLocalHyTranslator,
    [ValidateRange(1, 65535)][int]$LocalHyTranslatorPort = 8789,
    [string]$LocalHyTranslatorModelPath,
    [switch]$DryRun
)

$ErrorActionPreference = "Stop"
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$Root = Resolve-Path (Join-Path $ScriptDir "..\..")
$Backend = Join-Path $Root "app\backend"
$Extension = Join-Path $Root "app\extension"
$PidPath = Join-Path $Backend "storage\logs\local-runtime\local-runtime-pids.json"

if (-not (Get-Command Test-LocalTcpPort -CommandType Function -ErrorAction SilentlyContinue)) {
    function Test-LocalTcpPort {
        param(
            [string]$HostName,
            [int]$Port,
            [int]$TimeoutMs = 150
        )

        $client = [System.Net.Sockets.TcpClient]::new()
        try {
            $async = $client.BeginConnect($HostName, $Port, $null, $null)
            if (-not $async.AsyncWaitHandle.WaitOne($TimeoutMs, $false)) {
                return $false
            }
            $client.EndConnect($async)
            return $true
        } catch {
            return $false
        } finally {
            $client.Dispose()
        }
    }
}

function Test-RecordedProcessLive {
    param($Process, $Record)

    try {
        return $Process -and $Record.startedAtUtc -and $Process.CreationDate -and
            $Process.CreationDate.ToUniversalTime() -eq ([datetime]$Record.startedAtUtc).ToUniversalTime() -and
            $Process.ExecutablePath -eq $Record.executablePath -and
            $Process.CommandLine -ceq $Record.commandLine
    } catch {
        return $false
    }
}

function Get-RecordedRuntimeRecords {
    if (-not (Test-Path -LiteralPath $PidPath)) {
        return @()
    }

    try {
        $raw = Get-Content -LiteralPath $PidPath -Raw
        if ([string]::IsNullOrWhiteSpace($raw)) {
            return @()
        }
        $parsed = $raw | ConvertFrom-Json
        if ($null -eq $parsed) {
            return @()
        }
        return $(if ($parsed -is [System.Array]) { $parsed } else { @($parsed) })
    } catch {
        return @()
    }
}

function Get-RecordedBackendMode {
    param([object[]]$Records)

    foreach ($record in $Records) {
        if ($null -eq $record -or $record.kind -ne 'backend') {
            continue
        }
        if ($record.mode -eq 'docker-frankenphp') {
            return 'docker-frankenphp'
        }
        if ($null -ne $record.pid) {
            return 'php-serve'
        }
    }

    return $null
}

function Get-LiveRecordedRuntime {
    param(
        [int]$TargetPort,
        [object[]]$Records
    )

    if ($Records.Count -eq 0) {
        return @{ BackendRunning = $false; WorkerCount = 0 }
    }

    $backendRunning = $false
    $workerCount = 0
    $pidRecords = @($Records | Where-Object { $null -ne $_ -and $null -ne $_.pid })

    foreach ($record in $Records) {
        if ($null -ne $record -and $record.kind -eq 'backend' -and $record.mode -eq 'docker-frankenphp' -and [int]$record.port -eq $TargetPort) {
            if (Test-LocalTcpPort -HostName '127.0.0.1' -Port $TargetPort) {
                $backendRunning = $true
            }
        }
    }

    if ($pidRecords.Count -gt 0) {
        $byPid = @{}
        foreach ($proc in @(Get-CimInstance Win32_Process)) {
            $byPid[[int]$proc.ProcessId] = $proc
        }

        $portPattern = "--port=$TargetPort(?:\s|$)"

        foreach ($record in $pidRecords) {
            $proc = $byPid[[int]$record.pid]
            if (-not (Test-RecordedProcessLive $proc $record)) {
                continue
            }
            if ($record.kind -eq 'backend' -and "$($record.commandLine)" -match $portPattern) {
                $backendRunning = $true
            } elseif ($record.kind -eq 'worker') {
                $workerCount++
            }
        }
    }

    return @{ BackendRunning = $backendRunning; WorkerCount = $workerCount }
}

$npmPath = $null
if (-not $SkipExtension -and -not $DryRun) {
    $npmCommand = Get-Command npm.cmd -ErrorAction SilentlyContinue
    if (-not $npmCommand) {
        $npmCommand = Get-Command npm -ErrorAction SilentlyContinue
    }
    if (-not $npmCommand) {
        throw "npm was not found. Install Node.js, then rerun this script."
    }
    $npmPath = $npmCommand.Source
}

$postgresUp = Test-LocalTcpPort -HostName '127.0.0.1' -Port 55432
$redisUp = Test-LocalTcpPort -HostName '127.0.0.1' -Port 56379
$dockerReady = $postgresUp -and $redisUp

$recordedRecords = @(Get-RecordedRuntimeRecords)
$recordedBackendMode = Get-RecordedBackendMode -Records $recordedRecords

$live = if ($Restart) {
    @{ BackendRunning = $false; WorkerCount = 0 }
} else {
    Get-LiveRecordedRuntime -TargetPort $Port -Records $recordedRecords
}

$backendRunning = [bool]$live.BackendRunning
$workersRunning = ([int]$live.WorkerCount -gt 0)

$skipBackend = (-not $Restart) -and $backendRunning
$skipWorkers = (-not $Restart) -and $workersRunning
$wantsDockerBackend = (-not $UsePhpServe) -and (-not $skipBackend) -and ($recordedBackendMode -ne 'php-serve')
$switchingFromDockerBackend = $UsePhpServe -and (-not $skipBackend) -and ($recordedBackendMode -eq 'docker-frankenphp')
$skipDocker = $dockerReady -and (-not $wantsDockerBackend) -and (-not $switchingFromDockerBackend)
$skipMigrate = $dockerReady -and (-not $Migrate)

$dockerSummary = if ($skipDocker) { "Docker ready" } else { "Docker starting" }
$backendSummary = if ($skipBackend) {
    "backend reused"
} elseif ($wantsDockerBackend) {
    "FrankenPHP backend starting on :$Port"
} else {
    "backend starting on :$Port"
}
$workerSummary = if ($skipWorkers) {
    "$($live.WorkerCount) workers reused"
} elseif ($FullWorkers) {
    "workers starting (full configured counts)"
} else {
    "workers starting ($GenerationWorkers generation + $BatchWorkers batch)"
}

if ($DryRun) {
    Write-Host "Dry run (quick-start): $dockerSummary, $backendSummary, $workerSummary; migrate: $(-not $skipMigrate); extension: $(-not $SkipExtension)."
    return
}

Write-Host "Quick start: $dockerSummary, $backendSummary, $workerSummary."

function Test-QuickStartLocalFastTranslatorEnabled {
    if ($WithLocalFastTranslator) {
        return $true
    }
    $val = $env:SUBTITLE_LOCAL_FAST_TRANSLATION
    if ([string]::IsNullOrWhiteSpace($val)) {
        $envFile = Join-Path $Backend ".env"
        if (Test-Path -LiteralPath $envFile) {
            foreach ($line in Get-Content -LiteralPath $envFile) {
                if ($line -match '^\s*SUBTITLE_LOCAL_FAST_TRANSLATION\s*=\s*(.*)\s*$') {
                    $val = $Matches[1].Trim().Trim('"').Trim("'")
                    break
                }
            }
        }
    }
    return $val -in @('1', 'true', 'yes', 'on')
}

$needsLocalFastTranslator = $WithLocalFastTranslator -or ((Test-QuickStartLocalFastTranslatorEnabled) -and (-not (Test-LocalTcpPort -HostName '127.0.0.1' -Port $LocalFastTranslatorPort)))

function Test-QuickStartLocalHyTranslatorEnabled {
    if ($WithLocalHyTranslator) {
        return $true
    }
    $val = $env:SUBTITLE_LOCAL_HY_TRANSLATION
    if ([string]::IsNullOrWhiteSpace($val)) {
        $envFile = Join-Path $Backend ".env"
        if (Test-Path -LiteralPath $envFile) {
            foreach ($line in Get-Content -LiteralPath $envFile) {
                if ($line -match '^\s*SUBTITLE_LOCAL_HY_TRANSLATION\s*=\s*(.*)\s*$') {
                    $val = $Matches[1].Trim().Trim('"').Trim("'")
                    break
                }
            }
        }
    }
    return $val -in @('1', 'true', 'yes', 'on')
}

$needsLocalHyTranslator = $WithLocalHyTranslator -or ((Test-QuickStartLocalHyTranslatorEnabled) -and (-not (Test-LocalTcpPort -HostName '127.0.0.1' -Port $LocalHyTranslatorPort)))

if ((-not $skipDocker) -or (-not $skipMigrate) -or (-not $skipBackend) -or (-not $skipWorkers) -or $WithLocalAsr -or $needsLocalFastTranslator -or $needsLocalHyTranslator) {
    $launcherArgs = @{
        Port = $Port
        GracefulWorkerShutdownSeconds = 1
        StartupVerifyDelayMs = 500
    }
    if ($Php) { $launcherArgs.Php = $Php }
    if ($skipDocker) { $launcherArgs.SkipDocker = $true }
    if ($UsePhpServe) { $launcherArgs.UsePhpServe = $true }
    if ($skipMigrate) { $launcherArgs.SkipMigrate = $true }
    if ($skipBackend) { $launcherArgs.SkipBackend = $true }
    if ($skipWorkers) { $launcherArgs.SkipWorkers = $true }
    if ($WithLocalAsr) {
        $launcherArgs.WithLocalAsr = $true
        $launcherArgs.LocalAsrPort = $LocalAsrPort
        if ($PSBoundParameters.ContainsKey('LocalAsrModel')) {
            $launcherArgs.LocalAsrModel = $LocalAsrModel
        }
    }
    if ($WithLocalFastTranslator -or $needsLocalFastTranslator) {
        $launcherArgs.WithLocalFastTranslator = $true
        $launcherArgs.LocalFastTranslatorPort = $LocalFastTranslatorPort
        if ($PSBoundParameters.ContainsKey('LocalFastTranslatorModelPath')) {
            $launcherArgs.LocalFastTranslatorModelPath = $LocalFastTranslatorModelPath
        }
        if ($PSBoundParameters.ContainsKey('LocalFastTranslatorDraftModelPath')) {
            $launcherArgs.LocalFastTranslatorDraftModelPath = $LocalFastTranslatorDraftModelPath
        }
        if ($PSBoundParameters.ContainsKey('LocalFastTranslatorDraftMax')) {
            $launcherArgs.LocalFastTranslatorDraftMax = $LocalFastTranslatorDraftMax
        }
    }
    if ($WithLocalHyTranslator -or $needsLocalHyTranslator) {
        $launcherArgs.WithLocalHyTranslator = $true
        $launcherArgs.LocalHyTranslatorPort = $LocalHyTranslatorPort
        if ($PSBoundParameters.ContainsKey('LocalHyTranslatorModelPath')) {
            $launcherArgs.LocalHyTranslatorModelPath = $LocalHyTranslatorModelPath
        }
    }
    if (-not $FullWorkers) {
        $launcherArgs.GenerationWorkers = $GenerationWorkers
        $launcherArgs.BatchWorkers = $BatchWorkers
    }

    & (Join-Path $ScriptDir "start-local-backend-workers.ps1") @launcherArgs
}

if ($SkipExtension) {
    Write-Host "Quick start ready at http://127.0.0.1:$Port"
    return
}

Write-Host "Starting the extension dev server. Press Ctrl+C to stop it."
$previousApiUrl = $env:WXT_BACKEND_API_BASE_URL
$env:WXT_BACKEND_API_BASE_URL = "http://127.0.0.1:$Port/v1"
Push-Location $Extension
try {
    & $npmPath run dev

    if ($LASTEXITCODE -ne 0) {
        throw "Extension dev server exited with code $LASTEXITCODE."
    }
} finally {
    Pop-Location
    $env:WXT_BACKEND_API_BASE_URL = $previousApiUrl
}
