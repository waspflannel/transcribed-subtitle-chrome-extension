[CmdletBinding()]
param(
    [string]$Php,
    [string]$HostName = "127.0.0.1",
    [ValidateRange(1, 65535)][int]$Port = 8001,
    [int]$WorkerTimeoutSeconds = 1320,
    [int]$WorkerMaxTimeSeconds = 0,
    [int]$WorkerMemoryMb = 256,
    [int]$WorkerSleepSeconds = 0,
    [int]$WorkerTries = 0,
    [int]$GracefulWorkerShutdownSeconds = 5,
    [ValidateRange(0, 256)][int]$GenerationWorkers = 0,
    [ValidateRange(0, 256)][int]$BatchWorkers = 0,
    [ValidateRange(0, 10000)][int]$StartupVerifyDelayMs = 1000,
    [switch]$SkipDocker,
    [switch]$UsePhpServe,
    [switch]$SkipMigrate,
    [switch]$SkipBackend,
    [switch]$SkipWorkers,
    [switch]$WithLocalAsr,
    [ValidateRange(1, 65535)][int]$LocalAsrPort = 8787,
    [string]$LocalAsrModel = "cohere-transcribe-2.0-nano",
    [switch]$WithLocalFastTranslator,
    [ValidateRange(1, 65535)][int]$LocalFastTranslatorPort = 8788,
    [string]$LocalFastTranslatorBin,
    [string]$LocalFastTranslatorModelPath,
    [string]$LocalFastTranslatorDraftModelPath,
    [ValidateRange(1, 16)][int]$LocalFastTranslatorDraftMax = 6,
    [string]$LocalFastTranslatorTokenizerPath,
    [switch]$WithLocalHyTranslator,
    [ValidateRange(1, 65535)][int]$LocalHyTranslatorPort = 8789,
    [string]$LocalHyTranslatorModelPath,
    [switch]$DryRun
)

$ErrorActionPreference = "Stop"
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$Root = Resolve-Path (Join-Path $ScriptDir "..\..")
$Backend = Join-Path $Root "app\backend"
$RuntimeLogDir = Join-Path $Backend "storage\logs\local-runtime"
$WorkerLogDir = Join-Path $Backend "storage\logs\subtitle-workers"
$PidPath = Join-Path $RuntimeLogDir "local-runtime-pids.json"
$Timestamp = Get-Date -Format "yyyyMMddHHmmss"
$UseDockerBackend = (-not $SkipDocker) -and (-not $UsePhpServe) -and ($HostName -in @("127.0.0.1", "localhost"))

. (Join-Path $ScriptDir 'php-runtime.ps1')

function Invoke-ArtisanOutput {
    param([string[]]$ArtisanArgs)

    Push-Location $Backend
    try {
        $output = & $script:PhpBinary artisan @ArtisanArgs 2>&1
        $exitCode = $LASTEXITCODE
    } finally {
        Pop-Location
    }

    if ($exitCode -ne 0) {
        throw "Artisan command failed: artisan $($ArtisanArgs -join ' ')`n$($output -join [Environment]::NewLine)"
    }

    return $output -join [Environment]::NewLine
}

function ConvertTo-SafeName {
    param([string]$Value)

    $safe = $Value -replace "[^a-zA-Z0-9_-]+", "-"
    if ($safe) {
        return $safe.Trim("-")
    }

    return "worker"
}

function Get-WorkerGroupsFromRuntime {
    param($Runtime)

    return @($Runtime.summary.subtitleWorkerGroups | ForEach-Object {
        $count = [int]$_.worker_count
        $family = "$($_.queue_family)"
        $name = "$($_.name)"
        if ($count -gt 0) {
            if ($GenerationWorkers -gt 0 -and ($family -eq 'generation' -or $name -match 'generation')) {
                $count = [Math]::Min($count, $GenerationWorkers)
            } elseif ($BatchWorkers -gt 0 -and ($family -eq 'batch' -or $name -match 'batch')) {
                $count = [Math]::Min($count, $BatchWorkers)
            }
        }
        [pscustomobject]@{
            name = $name
            queue_family = $family
            connection = "$($_.connection)"
            queues = @($_.queues)
            worker_count = $count
            timeout_seconds = if ($_.timeout_seconds) { [int]$_.timeout_seconds } else { $WorkerTimeoutSeconds }
        }
    })
}

function Get-RecordedRuntimeProcesses {
    if (-not (Test-Path -LiteralPath $PidPath)) { return @() }
    try { $records = Get-Content -LiteralPath $PidPath -Raw | ConvertFrom-Json; return $records }
    catch { return @() }
}

function Test-RecordedProcess {
    param($Process, $Record)
    try {
        return $Process -and $Record.startedAtUtc -and $Process.CreationDate -and
            $Process.CreationDate.ToUniversalTime() -eq ([datetime]$Record.startedAtUtc).ToUniversalTime() -and
            $Process.ExecutablePath -eq $Record.executablePath -and $Process.CommandLine -ceq $Record.commandLine
    } catch { return $false }
}

function Get-ExistingRuntimeProcesses {
    $allProcesses = @(Get-CimInstance Win32_Process)
    $records = @{}
    foreach ($record in (Get-RecordedRuntimeProcesses)) {
        if ($null -ne $record -and $null -ne $record.pid) {
            $records[[int]$record.pid] = $record
        }
    }
    $pending = [System.Collections.Generic.Queue[object]]::new()
    $seen = @{}
    # An absolute Artisan path identifies this checkout. A relative command needs a matching saved birth time.
    $artisan = [regex]::Escape((Join-Path $Backend 'artisan').Replace('\', '/'))
    $pattern = '(?:^|\s)"?' + $artisan + '"?\s+(serve|queue:work)(?:\s|$)'
    foreach ($process in $allProcesses) {
        if ([int]$process.ProcessId -eq $PID) { continue }
        $kind = $null
        $record = $records[[int]$process.ProcessId]
        if ((Test-RecordedProcess $process $record) -and $record.kind -in @('backend', 'worker', 'asr', 'local-translator')) {
            $kind = $record.kind
        } elseif ($process.ExecutablePath -eq $script:PhpBinary -and
            "$($process.CommandLine)".Replace('\', '/') -match $pattern) {
            $kind = if ($Matches[1] -eq 'serve') { 'backend' } else { 'worker' }
        } elseif ("$($process.CommandLine)" -match 'uvicorn\s+cohere_asr\.server:app') {
            $kind = 'asr'
        }
        if ($kind) { $pending.Enqueue(@{ process = $process; kind = $kind; depth = 0 }) }
    }
    while ($pending.Count -gt 0) {
        $entry = $pending.Dequeue()
        $process = $entry.process
        $processId = [int]$process.ProcessId
        if ($seen.ContainsKey($processId) -or $processId -eq $PID) { continue }
        $seen[$processId] = $true
        [pscustomobject]@{
            ProcessId = $processId; Name = $process.Name; Kind = $entry.kind; Depth = $entry.depth
            CommandLine = $process.CommandLine; ExecutablePath = $process.ExecutablePath
            StartedAtUtc = $process.CreationDate.ToUniversalTime().ToString('o')
        }
        foreach ($child in $allProcesses) {
            # Parent PIDs can be reused too: an older child cannot belong to this parent.
            if ($child.ParentProcessId -eq $processId -and $child.CreationDate -ge $process.CreationDate) {
                $pending.Enqueue(@{ process = $child; kind = $entry.kind; depth = $entry.depth + 1 })
            }
        }
    }
}

function Stop-ExistingProcesses {
    param(
        [object[]]$Processes,
        [bool]$RestartQueueWorkersFirst
    )

    if ($Processes.Count -eq 0) {
        Write-Host "No existing local backend or subtitle worker processes found."
        return
    }

    Write-Host "Existing local runtime processes:"
    Write-Host ($Processes | Select-Object ProcessId, Kind, Name, CommandLine | Format-Table -AutoSize | Out-String)

    if ($RestartQueueWorkersFirst -and ($Processes | Where-Object { $_.Kind -eq "worker" }).Count -gt 0) {
        Write-Host "Signaling queue workers to restart..."
        Invoke-ArtisanOutput -ArtisanArgs @("queue:restart", "--no-ansi") | Out-Null

        if ($GracefulWorkerShutdownSeconds -gt 0) {
            Start-Sleep -Seconds $GracefulWorkerShutdownSeconds
        }
    }

    # Take one process snapshot instead of querying WMI per process.
    $currentByPid = @{}
    foreach ($proc in @(Get-CimInstance Win32_Process)) {
        $currentByPid[[int]$proc.ProcessId] = $proc
    }

    # Stop children before parents so the tree tears down cleanly.
    foreach ($process in ($Processes | Sort-Object Depth -Descending)) {
        if ([int]$process.ProcessId -eq [int]$PID) {
            continue
        }

        $current = $currentByPid[[int]$process.ProcessId]
        if (Test-RecordedProcess $current $process) {
            Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }

    Start-Sleep -Milliseconds 500
}

function Invoke-DockerCompose {
    param([string[]]$ComposeArgs)

    Push-Location $Root
    try {
        docker compose @ComposeArgs
        if ($LASTEXITCODE -ne 0) {
            throw "docker compose $($ComposeArgs -join ' ') failed with code $LASTEXITCODE."
        }
    } finally {
        Pop-Location
    }
}

function Stop-DockerBackendServer {
    if ($SkipDocker -or $SkipBackend) {
        return
    }

    Push-Location $Root
    try {
        docker compose stop backend 2>$null | Out-Null
    } catch {
        # Ignore if the backend container does not exist yet.
    } finally {
        Pop-Location
    }
}

function Start-DockerBackendServer {
    $previousBackendPort = $env:SUBTITLE_BACKEND_PORT
    $previousAsrPort = $env:COHERE_ASR_PORT
    $previousLocalTranslatorPort = $env:SUBTITLE_LOCAL_FAST_TRANSLATION_PORT
    $previousLocalHyTranslatorPort = $env:SUBTITLE_LOCAL_HY_TRANSLATION_PORT
    $resolvedLocalTranslatorPort = (Resolve-LocalFastTranslatorConfig).Port
    $resolvedLocalHyTranslatorPort = (Resolve-LocalHyTranslatorConfig).Port
    try {
        $env:SUBTITLE_BACKEND_PORT = "$Port"
        $env:COHERE_ASR_PORT = "$LocalAsrPort"
        $env:SUBTITLE_LOCAL_FAST_TRANSLATION_PORT = "$resolvedLocalTranslatorPort"
        $env:SUBTITLE_LOCAL_HY_TRANSLATION_PORT = "$resolvedLocalHyTranslatorPort"
        Invoke-DockerCompose -ComposeArgs @("up", "-d", "--wait", "--force-recreate", "backend")
    } finally {
        $env:SUBTITLE_BACKEND_PORT = $previousBackendPort
        $env:COHERE_ASR_PORT = $previousAsrPort
        $env:SUBTITLE_LOCAL_FAST_TRANSLATION_PORT = $previousLocalTranslatorPort
        $env:SUBTITLE_LOCAL_HY_TRANSLATION_PORT = $previousLocalHyTranslatorPort
    }

    return [pscustomobject]@{
        kind = "backend"
        mode = "docker-frankenphp"
        name = "backend-frankenphp"
        service = "backend"
        port = $Port
        url = "http://${HostName}:$Port"
        startedAtUtc = [DateTime]::UtcNow.ToString('o')
    }
}

function Start-BackendServer {
    if ($SkipBackend) {
        return $null
    }

    if ($UseDockerBackend) {
        return Start-DockerBackendServer
    }

    if (-not $SkipDocker) {
        Stop-DockerBackendServer
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null

    $stdout = Join-Path $RuntimeLogDir "backend-serve-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "backend-serve-$Timestamp.err.log"
    $args = @(('"' + (Join-Path $Backend 'artisan') + '"'), "serve", "--host=$HostName", "--port=$Port")

    $process = Start-Process `
        -FilePath $script:PhpBinary `
        -ArgumentList $args `
        -WorkingDirectory $Backend `
        -WindowStyle Hidden `
        -RedirectStandardOutput $stdout `
        -RedirectStandardError $stderr `
        -PassThru

    return [pscustomobject]@{
        kind = "backend"
        mode = "php-serve"
        name = "backend-serve"
        pid = $process.Id
        stdout = $stdout
        stderr = $stderr
    }
}

function Resolve-LocalAsrModel {
    if ($PSBoundParameters.ContainsKey('LocalAsrModel') -and -not [string]::IsNullOrWhiteSpace($LocalAsrModel)) {
        return $LocalAsrModel.Trim()
    }

    $envPath = Join-Path $Backend ".env"
    if (Test-Path -LiteralPath $envPath) {
        $match = Select-String -Path $envPath -Pattern '^\s*SUBTITLE_COHERE_MODEL\s*=\s*(.+?)\s*$' | Select-Object -First 1
        if ($match) {
            $value = $match.Matches[0].Groups[1].Value.Trim().Trim('"', "'")
            if (-not [string]::IsNullOrWhiteSpace($value)) {
                return $value
            }
        }
    }

    return $LocalAsrModel
}

function Start-LocalAsrServer {
    if (-not $WithLocalAsr) {
        return $null
    }

    $asrDir = Join-Path $Root "app\asr-cohere"
    $pythonExe = Join-Path $asrDir ".venv\Scripts\python.exe"
    if (-not (Test-Path -LiteralPath $pythonExe)) {
        throw "Local Cohere ASR venv not found at $pythonExe. Create it with: cd app\asr-cohere; python -m venv .venv; .\.venv\Scripts\pip install -e '.[onnx,nlp]'"
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "cohere-asr-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "cohere-asr-$Timestamp.err.log"
    $resolvedAsrModel = Resolve-LocalAsrModel
    $prevModel = $env:SUBTITLE_COHERE_MODEL
    $prevModelDir = $env:SUBTITLE_COHERE_MODEL_DIR
    $prevPreload = $env:COHERE_ASR_PRELOAD
    $prevIdleUnload = $env:COHERE_ASR_IDLE_UNLOAD_SECONDS
    $prevTempDir = $env:SUBTITLE_AUDIO_TEMP_DIR
    $resolvedPreload = Get-BackendEnvValue -Key 'COHERE_ASR_PRELOAD'
    if (-not $resolvedPreload) {
        $resolvedPreload = "false"
    }
    $resolvedIdleUnload = Get-BackendEnvValue -Key 'COHERE_ASR_IDLE_UNLOAD_SECONDS'
    if (-not $resolvedIdleUnload) {
        $resolvedIdleUnload = "600"
    }
    $args = @("-m", "uvicorn", "cohere_asr.server:app", "--host", "127.0.0.1", "--port", "$LocalAsrPort", "--workers", "1")

    try {
        $env:SUBTITLE_COHERE_MODEL = $resolvedAsrModel
        $env:SUBTITLE_COHERE_MODEL_DIR = Join-Path $Backend "models"
        $env:COHERE_ASR_PRELOAD = $resolvedPreload
        $env:COHERE_ASR_IDLE_UNLOAD_SECONDS = $resolvedIdleUnload
        $env:SUBTITLE_AUDIO_TEMP_DIR = Join-Path $Backend "storage\app\private\audio-processing"
        $process = Start-Process `
            -FilePath $pythonExe `
            -ArgumentList $args `
            -WorkingDirectory $asrDir `
            -WindowStyle Hidden `
            -RedirectStandardOutput $stdout `
            -RedirectStandardError $stderr `
            -PassThru
    } finally {
        $env:SUBTITLE_COHERE_MODEL = $prevModel
        $env:SUBTITLE_COHERE_MODEL_DIR = $prevModelDir
        $env:COHERE_ASR_PRELOAD = $prevPreload
        $env:COHERE_ASR_IDLE_UNLOAD_SECONDS = $prevIdleUnload
        $env:SUBTITLE_AUDIO_TEMP_DIR = $prevTempDir
    }

    return [pscustomobject]@{
        kind = "asr"
        name = "cohere-asr"
        pid = $process.Id
        stdout = $stdout
        stderr = $stderr
    }
}

function Get-BackendEnvValue {
    param([string]$Key)

    $envItem = Get-Item -Path ("Env:" + $Key) -ErrorAction SilentlyContinue
    if ($envItem -and -not [string]::IsNullOrWhiteSpace($envItem.Value)) {
        return $envItem.Value.Trim()
    }

    $envPath = Join-Path $Backend ".env"
    if (Test-Path -LiteralPath $envPath) {
        $pattern = '^\s*' + [regex]::Escape($Key) + '\s*=\s*(.+?)\s*$'
        $match = Select-String -Path $envPath -Pattern $pattern | Select-Object -First 1
        if ($match) {
            $value = $match.Matches[0].Groups[1].Value.Trim().Trim('"', "'")
            if (-not [string]::IsNullOrWhiteSpace($value)) {
                return $value
            }
        }
    }

    return $null
}

function Test-LocalFastTranslatorEnabled {
    if ($WithLocalFastTranslator) {
        return $true
    }

    $raw = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION'
    return [bool]($raw -and $raw.ToLowerInvariant() -in @('1', 'true', 'yes', 'on'))
}

function Test-LoopbackPortListening {
    param(
        [int]$TargetPort,
        [int]$TimeoutMs = 150
    )

    $client = [System.Net.Sockets.TcpClient]::new()
    try {
        $async = $client.BeginConnect('127.0.0.1', $TargetPort, $null, $null)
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

function Resolve-LocalFastTranslatorConfig {
    $resolvedPort = $LocalFastTranslatorPort
    if ($LocalFastTranslatorPort -eq 8788) {
        $configuredUrl = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_URL'
        if ($configuredUrl) {
            try {
                $uri = [Uri]$configuredUrl
                if ($uri.Host -in @('127.0.0.1', 'localhost', '::1') -and $uri.Port -gt 0) {
                    $resolvedPort = $uri.Port
                }
            } catch {
                # Fall back to default port.
            }
        }
    }

    $bin = if (-not [string]::IsNullOrWhiteSpace($LocalFastTranslatorBin)) {
        $LocalFastTranslatorBin.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_BIN'
        if ($fromEnv) { $fromEnv } else { 'C:\inference-engine\target\release\jinference.exe' }
    }

    $modelName = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_MODEL'
    if (-not $modelName) {
        $modelName = 'Qwen3-14B-Q4_K_M'
    }
    $ggufFileName = if ($modelName.EndsWith('.gguf', [StringComparison]::OrdinalIgnoreCase)) { $modelName } else { "$modelName.gguf" }

    $modelPath = if (-not [string]::IsNullOrWhiteSpace($LocalFastTranslatorModelPath)) {
        $LocalFastTranslatorModelPath.Trim()
    } else {
        Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_MODEL_PATH'
    }

    $binDir = Split-Path -Parent $bin
    $engineRoot = $null
    if ($binDir) {
        $targetDir = Split-Path -Parent $binDir
        if ($targetDir) {
            $engineRoot = Split-Path -Parent $targetDir
        }
    }

    $candidateHints = @()
    if (-not $modelPath) {
        if ($engineRoot) {
            $candidateHints += (Join-Path $engineRoot "models\$ggufFileName")
        }
        $candidateHints += (Join-Path $Backend "models\$ggufFileName")
        foreach ($candidate in $candidateHints) {
            if (Test-Path -LiteralPath $candidate) {
                $modelPath = $candidate
                break
            }
        }
    }

    $modelHint = if ($modelPath) { $modelPath } elseif ($candidateHints.Count -gt 0) { $candidateHints[0] } else { "C:\inference-engine\models\$ggufFileName" }

    $tokenizerPath = if (-not [string]::IsNullOrWhiteSpace($LocalFastTranslatorTokenizerPath)) {
        $LocalFastTranslatorTokenizerPath.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_TOKENIZER_PATH'
        if ($fromEnv) {
            $fromEnv
        } elseif ($engineRoot -and (Test-Path -LiteralPath (Join-Path $engineRoot 'models\tokenizer.json'))) {
            Join-Path $engineRoot 'models\tokenizer.json'
        } elseif ($modelPath) {
            $siblingTokenizer = Join-Path (Split-Path -Parent $modelPath) 'tokenizer.json'
            if (Test-Path -LiteralPath $siblingTokenizer) { $siblingTokenizer } else { $null }
        } else {
            $null
        }
    }

    $draftModelPath = if (-not [string]::IsNullOrWhiteSpace($LocalFastTranslatorDraftModelPath)) {
        $LocalFastTranslatorDraftModelPath.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_DRAFT_MODEL_PATH'
        if ($fromEnv) {
            $fromEnv
        } elseif ($modelHint -match 'Qwen3-14B') {
            $defaultDraftCandidates = @()
            if ($engineRoot) {
                $defaultDraftCandidates += (Join-Path $engineRoot 'models\dspark-qwen3-14b-block7\model.safetensors')
            }
            if ($modelPath) {
                $defaultDraftCandidates += (Join-Path (Split-Path -Parent $modelPath) 'dspark-qwen3-14b-block7\model.safetensors')
            }
            $defaultDraftCandidates | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
        } else {
            $null
        }
    }

    $draftMax = $LocalFastTranslatorDraftMax
    if (-not $PSBoundParameters.ContainsKey('LocalFastTranslatorDraftMax')) {
        $envDraftMax = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_DRAFT_MAX'
        if ($envDraftMax -and ($envDraftMax -as [int]) -gt 0) {
            $draftMax = [int]$envDraftMax
        }
    }

    $vramCapMb = $null
    $envVramCap = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_VRAM_CAP_MB'
    if ($envVramCap -and ($envVramCap -as [int]) -gt 0) {
        $vramCapMb = [int]$envVramCap
    }

    $idleUnloadSecs = 600
    $envIdleUnload = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS'
    if ($null -ne $envIdleUnload -and $envIdleUnload -match '^\d+$') {
        $idleUnloadSecs = [int]$envIdleUnload
    }

    return [pscustomobject]@{
        Port = $resolvedPort
        Bin = $bin
        ModelName = $modelName
        ModelPath = $modelPath
        ModelHint = $modelHint
        TokenizerPath = $tokenizerPath
        DraftModelPath = $draftModelPath
        DraftMax = $draftMax
        VramCapMb = $vramCapMb
        IdleUnloadSecs = $idleUnloadSecs
    }
}

function Test-LocalHyTranslatorEnabled {
    $raw = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION'
    if (-not $raw) {
        return $false
    }
    return $raw.ToLowerInvariant() -in @('1', 'true', 'yes', 'on')
}

function Resolve-LocalHyTranslatorConfig {
    $resolvedPort = $LocalHyTranslatorPort
    if ($LocalHyTranslatorPort -eq 8789) {
        $configuredUrl = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_URL'
        if ($configuredUrl) {
            try {
                $uri = [Uri]$configuredUrl
                if ($uri.Host -in @('127.0.0.1', 'localhost', '::1') -and $uri.Port -gt 0) {
                    $resolvedPort = $uri.Port
                }
            } catch {
                # Fall back to default port.
            }
        }
    }

    $bin = if (-not [string]::IsNullOrWhiteSpace($LocalFastTranslatorBin)) {
        $LocalFastTranslatorBin.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_BIN'
        if (-not $fromEnv) { $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_BIN' }
        if ($fromEnv) { $fromEnv } else { 'C:\inference-engine\target\release\jinference.exe' }
    }

    $modelName = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_MODEL'
    if (-not $modelName) {
        $modelName = 'Hy-MT3-1.8B-Q4_K_M'
    }
    $ggufFileName = if ($modelName.EndsWith('.gguf', [StringComparison]::OrdinalIgnoreCase)) { $modelName } else { "$modelName.gguf" }

    $modelPath = if (-not [string]::IsNullOrWhiteSpace($LocalHyTranslatorModelPath)) {
        $LocalHyTranslatorModelPath.Trim()
    } else {
        Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_MODEL_PATH'
    }
    $candidateHints = @(
        (Join-Path $Backend "models\Hy-MT3-1.8B\$ggufFileName"),
        (Join-Path $Backend "models\$ggufFileName")
    )
    if (-not $modelPath) {
        foreach ($candidate in $candidateHints) {
            if (Test-Path -LiteralPath $candidate) {
                $modelPath = $candidate
                break
            }
        }
    }
    $modelHint = if ($modelPath) { $modelPath } else { $candidateHints[0] }

    $tokenizerPath = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_TOKENIZER_PATH'
    if (-not $tokenizerPath -and $modelPath) {
        $siblingTokenizer = Join-Path (Split-Path -Parent $modelPath) 'tokenizer.json'
        if (Test-Path -LiteralPath $siblingTokenizer) { $tokenizerPath = $siblingTokenizer }
    }

    $vramCapMb = $null
    $envVramCap = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_VRAM_CAP_MB'
    if (-not $envVramCap) { $envVramCap = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_VRAM_CAP_MB' }
    if ($envVramCap -and ($envVramCap -as [int]) -gt 0) {
        $vramCapMb = [int]$envVramCap
    }

    $idleUnloadSecs = 600
    $envIdleUnload = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_HY_TRANSLATION_IDLE_UNLOAD_SECONDS'
    if (-not $envIdleUnload) { $envIdleUnload = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS' }
    if ($null -ne $envIdleUnload -and $envIdleUnload -match '^\d+$') {
        $idleUnloadSecs = [int]$envIdleUnload
    }

    return [pscustomobject]@{
        Port = $resolvedPort
        Bin = $bin
        ModelName = $modelName
        ModelPath = $modelPath
        ModelHint = $modelHint
        TokenizerPath = $tokenizerPath
        VramCapMb = $vramCapMb
        IdleUnloadSecs = $idleUnloadSecs
    }
}

function Start-LocalHyTranslatorServer {
    param([bool]$ShouldManage)

    if (-not $ShouldManage) {
        return $null
    }

    $cfg = Resolve-LocalHyTranslatorConfig

    if (Test-LoopbackPortListening -TargetPort $cfg.Port) {
        Write-Host "Reusing running local Hy-MT3 translator on http://127.0.0.1:$($cfg.Port)."
        return $null
    }

    $manualCommand = '& "' + $cfg.Bin + '" --serve --host 127.0.0.1 --port ' + $cfg.Port + ' --lazy --idle-unload-secs ' + $cfg.IdleUnloadSecs + ' --ctx-size 4096 -ctk q8_0 -ctv q8_0 --model "' + $cfg.ModelHint + '"'
    if (-not (Test-Path -LiteralPath $cfg.Bin) -or -not $cfg.ModelPath -or -not (Test-Path -LiteralPath $cfg.ModelPath)) {
        Write-Host "Local Hy-MT3 translator enabled, but binary or model was not found. Start manually with: $manualCommand"
        return $null
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "local-hy-translator-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "local-hy-translator-$Timestamp.err.log"
    $workingDir = Split-Path -Parent $cfg.Bin
    $args = @(
        "--serve",
        "--host", "127.0.0.1",
        "--port", "$($cfg.Port)",
        "--lazy",
        "--idle-unload-secs", "$($cfg.IdleUnloadSecs)",
        "--ctx-size", "4096",
        "-ctk", "q8_0",
        "-ctv", "q8_0",
        "--model", ('"' + $cfg.ModelPath + '"')
    )
    if ($cfg.TokenizerPath -and (Test-Path -LiteralPath $cfg.TokenizerPath)) {
        $args += @("--tokenizer", ('"' + $cfg.TokenizerPath + '"'))
    }
    if ($cfg.VramCapMb) {
        $args += @("--vram-cap", "$($cfg.VramCapMb)")
    }

    $prevPath = $env:PATH
    $torchLib = Join-Path $Root "app\asr-cohere\.venv\Lib\site-packages\torch\lib"
    try {
        if (-not (Get-Command "nvrtc64_*.dll" -ErrorAction SilentlyContinue) -and (Test-Path -LiteralPath $torchLib)) {
            $env:PATH = $torchLib + ";" + $env:PATH
        }

        $process = Start-Process `
            -FilePath $cfg.Bin `
            -ArgumentList $args `
            -WorkingDirectory $workingDir `
            -WindowStyle Hidden `
            -RedirectStandardOutput $stdout `
            -RedirectStandardError $stderr `
            -PassThru
    } finally {
        $env:PATH = $prevPath
    }

    Write-Host "Started local Hy-MT3 translator (PID $($process.Id)) on http://127.0.0.1:$($cfg.Port) using $($cfg.ModelPath) (lazy standby, idle unload $($cfg.IdleUnloadSecs)s)"
    return [pscustomobject]@{
        kind = "local-hy-translator"
        pid = $process.Id
        port = $cfg.Port
        url = "http://127.0.0.1:$($cfg.Port)/v1"
        model = $cfg.ModelName
        stdout = $stdout
        stderr = $stderr
    }
}

function Start-LocalFastTranslatorServer {
    param([bool]$ShouldManage)

    if (-not $ShouldManage) {
        return $null
    }

    $cfg = Resolve-LocalFastTranslatorConfig

    if (Test-LoopbackPortListening -TargetPort $cfg.Port) {
        Write-Host "Reusing running local fast translator on http://127.0.0.1:$($cfg.Port)."
        return $null
    }

    $manualCommand = '& "' + $cfg.Bin + '" --serve --host 127.0.0.1 --port ' + $cfg.Port + ' --lazy --idle-unload-secs ' + $cfg.IdleUnloadSecs + ' --ctx-size 4096 -ctk q8_0 -ctv q8_0 --model "' + $cfg.ModelHint + '"'
    if ($cfg.DraftModelPath) {
        $manualCommand += ' --draft-model "' + $cfg.DraftModelPath + '" --draft-max ' + $cfg.DraftMax
    }
    if (-not (Test-Path -LiteralPath $cfg.Bin) -or -not $cfg.ModelPath -or -not (Test-Path -LiteralPath $cfg.ModelPath)) {
        if ($WithLocalFastTranslator) {
            throw "Local fast translator binary or model not found (bin: $($cfg.Bin), model: $($cfg.ModelHint)). Start manually with: $manualCommand"
        }
        Write-Host "Local fast translator enabled, but binary or model was not found. Start manually with: $manualCommand"
        return $null
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "local-fast-translator-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "local-fast-translator-$Timestamp.err.log"
    $workingDir = Split-Path -Parent $cfg.Bin
    $args = @(
        "--serve",
        "--host", "127.0.0.1",
        "--port", "$($cfg.Port)",
        "--lazy",
        "--idle-unload-secs", "$($cfg.IdleUnloadSecs)",
        "--ctx-size", "4096",
        "-ctk", "q8_0",
        "-ctv", "q8_0",
        "--model", ('"' + $cfg.ModelPath + '"')
    )
    if ($cfg.TokenizerPath -and (Test-Path -LiteralPath $cfg.TokenizerPath)) {
        $args += @("--tokenizer", ('"' + $cfg.TokenizerPath + '"'))
    }
    if ($cfg.DraftModelPath -and (Test-Path -LiteralPath $cfg.DraftModelPath)) {
        $args += @("--draft-model", ('"' + $cfg.DraftModelPath + '"'), "--draft-max", "$($cfg.DraftMax)")
    }
    if ($cfg.VramCapMb) {
        $args += @("--vram-cap", "$($cfg.VramCapMb)")
    }

    $prevPath = $env:PATH
    $torchLib = Join-Path $Root "app\asr-cohere\.venv\Lib\site-packages\torch\lib"
    try {
        if (-not (Get-Command "nvrtc64_*.dll" -ErrorAction SilentlyContinue) -and (Test-Path -LiteralPath $torchLib)) {
            $env:PATH = $torchLib + ";" + $env:PATH
        }

        $process = Start-Process `
            -FilePath $cfg.Bin `
            -ArgumentList $args `
            -WorkingDirectory $workingDir `
            -WindowStyle Hidden `
            -RedirectStandardOutput $stdout `
            -RedirectStandardError $stderr `
            -PassThru
    } finally {
        $env:PATH = $prevPath
    }

    return [pscustomobject]@{
        kind = "local-translator"
        name = "local-fast-translator"
        pid = $process.Id
        stdout = $stdout
        stderr = $stderr
    }
}

function Start-WorkerProcesses {
    param([object[]]$WorkerGroups)

    if ($SkipWorkers) {
        return @()
    }

    New-Item -ItemType Directory -Force -Path $WorkerLogDir | Out-Null
    $started = [System.Collections.Generic.List[object]]::new()

    foreach ($group in $WorkerGroups) {
        $workerCount = [int]$group.worker_count
        if ($workerCount -lt 1) {
            continue
        }

        $queues = @($group.queues) -join ","
        $safeGroupName = ConvertTo-SafeName -Value "$($group.name)"

        for ($index = 1; $index -le $workerCount; $index++) {
            $workerName = "tse-local-$safeGroupName-{0:D2}" -f $index
            $stdout = Join-Path $WorkerLogDir "$workerName-$Timestamp.log"
            $stderr = Join-Path $WorkerLogDir "$workerName-$Timestamp.err.log"
            $args = @(
                ('"' + (Join-Path $Backend 'artisan') + '"'),
                "queue:work",
                $group.connection,
                "--name=$workerName",
                "--queue=$queues",
                "--tries=$WorkerTries",
                "--timeout=$($group.timeout_seconds)",
                "--sleep=$WorkerSleepSeconds",
                "--memory=$WorkerMemoryMb",
                "--max-time=$WorkerMaxTimeSeconds"
            )

            $process = Start-Process `
                -FilePath $script:PhpBinary `
                -ArgumentList $args `
                -WorkingDirectory $Backend `
                -WindowStyle Hidden `
                -RedirectStandardOutput $stdout `
                -RedirectStandardError $stderr `
                -PassThru

            $started.Add([pscustomobject]@{
                kind = "worker"
                name = $workerName
                group = "$($group.name)"
                queue = $queues
                pid = $process.Id
                stdout = $stdout
                stderr = $stderr
            }) | Out-Null
        }
    }

    return @($started)
}

function Test-StartedProcesses {
    param([object[]]$StartedProcesses)

    $hostProcesses = @($StartedProcesses | Where-Object { $null -ne $_.pid -and $_.mode -ne 'docker-frankenphp' })
    if ($hostProcesses.Count -eq 0) {
        return
    }

    if ($StartupVerifyDelayMs -gt 0) {
        Start-Sleep -Milliseconds $StartupVerifyDelayMs
    }

    $runningByPid = @{}
    foreach ($proc in @(Get-CimInstance Win32_Process)) {
        $runningByPid[[int]$proc.ProcessId] = $proc
    }

    foreach ($process in $hostProcesses) {
        $running = $runningByPid[[int]$process.pid]

        if ($running -eq $null) {
            $stderr = if (Test-Path -LiteralPath $process.stderr) {
                Get-Content -LiteralPath $process.stderr -Raw
            } else {
                ""
            }

            throw "$($process.kind) '$($process.name)' exited immediately. stderr: $stderr"
        }
        $process | Add-Member -NotePropertyName startedAtUtc -NotePropertyValue $running.CreationDate.ToUniversalTime().ToString('o')
        $process | Add-Member -NotePropertyName executablePath -NotePropertyValue $running.ExecutablePath
        $process | Add-Member -NotePropertyName commandLine -NotePropertyValue $running.CommandLine
    }
}

if ($DryRun) {
    $backendMode = if ($SkipBackend) { "skipped" } elseif ($UseDockerBackend) { "docker-frankenphp" } else { "php-serve" }
    Write-Host "Dry run: would select the local Postgres/Redis profile with APP_URL=http://${HostName}:$Port."
    Write-Host "Docker startup: $(!$SkipDocker); migrations: $(!$SkipMigrate); restart backend: $(!$SkipBackend) ($backendMode); restart workers: $(!$SkipWorkers); local ASR: $WithLocalAsr (port $LocalAsrPort); local fast translator: $(Test-LocalFastTranslatorEnabled) (port $LocalFastTranslatorPort)."
    return
}

$profileArgs = @{
    AppUrl = "http://${HostName}:$Port"
    PreserveEnvironment = $SkipBackend
    SkipRuntimeCheck = $true
}
if ($Php) {
    $profileArgs.Php = $Php
}
if ($SkipDocker) {
    $profileArgs.SkipDocker = $true
}
if ($SkipMigrate) {
    $profileArgs.SkipMigrate = $true
}

& (Join-Path $ScriptDir "use-postgres-redis.ps1") @profileArgs

$script:PhpBinary = Resolve-PhpBinary -Preferred $Php -BackendPath $Backend
Write-Host "Using PHP: $script:PhpBinary"

$runtimeOutput = Invoke-ArtisanOutput -ArtisanArgs @("subtitles:runtime-check", "--json", "--strict", "--no-ansi")
$runtime = $runtimeOutput | ConvertFrom-Json

if (-not $runtime.ok) {
    throw "Subtitle runtime check failed: $($runtime.problems -join '; ')"
}

$queueConnection = "$($runtime.summary.subtitleQueueConnection)"
$workerGroups = Get-WorkerGroupsFromRuntime -Runtime $runtime
$plannedWorkerCount = ($workerGroups | Measure-Object -Property worker_count -Sum).Sum

Write-Host "Worker mode: configured groups"
Write-Host "Queue connection: $queueConnection"
Write-Host "Planned workers: $plannedWorkerCount"

$stopAsr = $WithLocalAsr -or (-not $SkipBackend -and -not $SkipWorkers)
$localTranslatorEnabled = Test-LocalFastTranslatorEnabled
$manageLocalTranslator = $WithLocalFastTranslator -or ($localTranslatorEnabled -and -not $SkipBackend -and -not $SkipWorkers)
$localHyTranslatorEnabled = Test-LocalHyTranslatorEnabled
$manageLocalHyTranslator = $WithLocalHyTranslator -or ($localHyTranslatorEnabled -and -not $SkipBackend -and -not $SkipWorkers)
$existing = @(Get-ExistingRuntimeProcesses | Where-Object {
    ($_.Kind -eq 'backend' -and -not $SkipBackend) -or
    ($_.Kind -eq 'worker' -and -not $SkipWorkers) -or
    ($_.Kind -eq 'asr' -and $stopAsr) -or
    ($_.Kind -eq 'local-translator' -and $manageLocalTranslator) -or
    ($_.Kind -eq 'local-hy-translator' -and $manageLocalHyTranslator)
})
$preservedRecords = @(Get-RecordedRuntimeProcesses | Where-Object {
    ($_.kind -eq 'backend' -and $SkipBackend) -or
    ($_.kind -eq 'worker' -and $SkipWorkers) -or
    ($_.kind -eq 'asr' -and -not $stopAsr) -or
    ($_.kind -eq 'local-translator' -and -not $manageLocalTranslator) -or
    ($_.kind -eq 'local-hy-translator' -and -not $manageLocalHyTranslator)
})
Stop-ExistingProcesses -Processes $existing -RestartQueueWorkersFirst:(!$SkipWorkers)

$startedProcesses = [System.Collections.Generic.List[object]]::new()
$previousCohereAsrUrl = $env:COHERE_ASR_URL
try {
    if ($WithLocalAsr) {
        $env:COHERE_ASR_URL = "http://127.0.0.1:$LocalAsrPort"
    }
    $backendProcess = Start-BackendServer
    if ($backendProcess -ne $null) {
        $startedProcesses.Add($backendProcess) | Out-Null
    }
    $asrProcess = Start-LocalAsrServer
    if ($asrProcess -ne $null) {
        $startedProcesses.Add($asrProcess) | Out-Null
    }
    $localTranslatorProcess = Start-LocalFastTranslatorServer -ShouldManage $manageLocalTranslator
    if ($localTranslatorProcess -ne $null) {
        $startedProcesses.Add($localTranslatorProcess) | Out-Null
    }
    $localHyTranslatorProcess = Start-LocalHyTranslatorServer -ShouldManage $manageLocalHyTranslator
    if ($localHyTranslatorProcess -ne $null) {
        $startedProcesses.Add($localHyTranslatorProcess) | Out-Null
    }

    foreach ($workerProcess in (Start-WorkerProcesses -WorkerGroups $workerGroups)) {
        $startedProcesses.Add($workerProcess) | Out-Null
    }
} finally {
    $env:COHERE_ASR_URL = $previousCohereAsrUrl
}

Test-StartedProcesses -StartedProcesses @($startedProcesses)

New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
@($preservedRecords + @($startedProcesses)) | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $PidPath
Write-Host "Wrote PID summary: $PidPath"

Write-Host "Local backend URL: http://${HostName}:$Port"
if ($UseDockerBackend -and -not $SkipBackend) {
    Write-Host "Backend server: Docker FrankenPHP (service: backend)"
} elseif (-not $SkipBackend) {
    Write-Host "Backend server: PHP built-in server (php artisan serve)"
}
Write-Host "Started processes: $($startedProcesses.Count)"
