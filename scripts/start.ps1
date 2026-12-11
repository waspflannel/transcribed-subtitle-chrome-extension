[CmdletBinding()]
param(
    [switch]$Local,
    [string]$Php,
    [ValidateRange(1, 65535)][int]$Port = 8001,
    [ValidateRange(1, 256)][int]$GenerationWorkers = 16,
    [ValidateRange(1, 256)][int]$BatchWorkers = 16,
    [switch]$FullWorkers,
    [switch]$Restart,
    [switch]$Migrate,
    [switch]$UsePhpServe,
    [switch]$SkipExtension,
    [ValidateRange(1, 65535)][int]$CoherePort = 8787,
    [string]$CohereModel,
    [ValidateRange(1, 65535)][int]$HyMtPort = 8788,
    [string]$HyMtBin,
    [string]$HyMtModelPath,
    [switch]$DryRun
)

$ErrorActionPreference = "Stop"
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$Root = (Resolve-Path (Join-Path $ScriptDir "..")).Path
$Backend = Join-Path $Root "app\backend"
$Extension = Join-Path $Root "app\extension"
$EnvPath = Join-Path $Backend ".env"
$ExampleEnvPath = Join-Path $Backend ".env.example"
$RuntimeLogDir = Join-Path $Backend "storage\logs\local-runtime"
$WorkerLogDir = Join-Path $Backend "storage\logs\subtitle-workers"
$PidPath = Join-Path $RuntimeLogDir "local-runtime-pids.json"
$Timestamp = Get-Date -Format "yyyyMMddHHmmss"

function Test-LocalTcpPort {
    param(
        [string]$HostName = "127.0.0.1",
        [int]$TargetPort,
        [int]$TimeoutMs = 150
    )

    $client = [System.Net.Sockets.TcpClient]::new()
    try {
        $async = $client.BeginConnect($HostName, $TargetPort, $null, $null)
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

function Resolve-PhpBinary {
    param([string]$Preferred)

    $candidates = @()
    if ($Preferred) { $candidates += $Preferred }
    $pathPhp = Get-Command php -ErrorAction SilentlyContinue
    if ($pathPhp) { $candidates += $pathPhp.Source }
    if ($env:LOCALAPPDATA) {
        $candidates += Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe'
    }

    foreach ($candidate in ($candidates | Select-Object -Unique)) {
        if (-not (Test-Path -LiteralPath $candidate)) { continue }
        $binary = (Resolve-Path -LiteralPath $candidate).Path
        $previousPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        Push-Location $Backend
        try {
            & $binary -r "exit(extension_loaded('pdo_pgsql') ? 0 : 1);" *> $null
            if ($LASTEXITCODE -ne 0) { continue }
            & $binary artisan --version *> $null
            if ($LASTEXITCODE -eq 0) { return $binary }
        } finally {
            Pop-Location
            $ErrorActionPreference = $previousPreference
        }
    }

    throw 'No PHP binary with pdo_pgsql and Artisan support was found. Install PHP with pdo_pgsql enabled or pass its path with -Php.'
}

function Get-BackendEnvValue {
    param([string]$Key)

    $envItem = Get-Item -Path ("Env:" + $Key) -ErrorAction SilentlyContinue
    if ($envItem -and -not [string]::IsNullOrWhiteSpace($envItem.Value)) {
        return $envItem.Value.Trim()
    }

    if (Test-Path -LiteralPath $EnvPath) {
        $pattern = '^\s*' + [regex]::Escape($Key) + '\s*=\s*(.+?)\s*$'
        $match = Select-String -Path $EnvPath -Pattern $pattern | Select-Object -First 1
        if ($match) {
            $value = $match.Matches[0].Groups[1].Value.Trim().Trim('"', "'")
            if (-not [string]::IsNullOrWhiteSpace($value)) {
                return $value
            }
        }
    }

    return $null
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
                    $lines[$i] = $line
                    $dirty = $true
                }
                break
            }
        }

        if (-not $found) {
            $lines.Add($line)
            $dirty = $true
        }
    }

    if ($dirty) {
        Set-Content -LiteralPath $Path -Value @($lines)
    }
}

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

function ConvertTo-SafeName {
    param([string]$Value)

    $safe = $Value -replace "[^a-zA-Z0-9_-]+", "-"
    if ($safe) { return $safe.Trim("-") }
    return "worker"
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
    if (-not (Test-Path -LiteralPath $PidPath)) { return @() }
    try {
        $raw = Get-Content -LiteralPath $PidPath -Raw
        if ([string]::IsNullOrWhiteSpace($raw)) { return @() }
        $parsed = $raw | ConvertFrom-Json
        if ($null -eq $parsed) { return @() }
        return $(if ($parsed -is [System.Array]) { $parsed } else { @($parsed) })
    } catch {
        return @()
    }
}

function Get-RecordedBackendMode {
    param([object[]]$Records)

    foreach ($record in $Records) {
        if ($null -eq $record -or $record.kind -ne 'backend') { continue }
        if ($record.mode -eq 'docker-frankenphp') { return 'docker-frankenphp' }
        if ($null -ne $record.pid) { return 'php-serve' }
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
            if (Test-LocalTcpPort -TargetPort $TargetPort) {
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
            if (-not (Test-RecordedProcessLive $proc $record)) { continue }
            if ($record.kind -eq 'backend' -and "$($record.commandLine)" -match $portPattern) {
                $backendRunning = $true
            } elseif ($record.kind -eq 'worker') {
                $workerCount++
            }
        }
    }

    return @{ BackendRunning = $backendRunning; WorkerCount = $workerCount }
}

function Get-ExistingRuntimeProcesses {
    $allProcesses = @(Get-CimInstance Win32_Process)
    $records = @{}
    foreach ($record in (Get-RecordedRuntimeRecords)) {
        if ($null -ne $record -and $null -ne $record.pid) {
            $records[[int]$record.pid] = $record
        }
    }

    $pending = [System.Collections.Generic.Queue[object]]::new()
    $seen = @{}
    $artisan = [regex]::Escape((Join-Path $Backend 'artisan').Replace('\', '/'))
    $pattern = '(?:^|\s)"?' + $artisan + '"?\s+(serve|queue:work)(?:\s|$)'

    foreach ($process in $allProcesses) {
        if ([int]$process.ProcessId -eq $PID) { continue }
        $kind = $null
        $record = $records[[int]$process.ProcessId]
        if ((Test-RecordedProcessLive $process $record) -and $record.kind -in @('backend', 'worker', 'asr', 'hy-mt')) {
            $kind = $record.kind
        } elseif ($process.ExecutablePath -eq $script:PhpBinary -and "$($process.CommandLine)".Replace('\', '/') -match $pattern) {
            $kind = if ($Matches[1] -eq 'serve') { 'backend' } else { 'worker' }
        } elseif ("$($process.CommandLine)" -match 'uvicorn\s+cohere_asr\.server:app') {
            $kind = 'asr'
        } elseif ("$($process.CommandLine)" -match 'jinference(\.exe)?\b.*--serve') {
            $kind = 'hy-mt'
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
            ProcessId = $processId
            Name = $process.Name
            Kind = $entry.kind
            Depth = $entry.depth
            CommandLine = $process.CommandLine
            ExecutablePath = $process.ExecutablePath
            StartedAtUtc = $process.CreationDate.ToUniversalTime().ToString('o')
        }
        foreach ($child in $allProcesses) {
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

    if ($Processes.Count -eq 0) { return }

    if ($RestartQueueWorkersFirst -and ($Processes | Where-Object { $_.Kind -eq 'worker' }).Count -gt 0) {
        Write-Host "Signaling queue workers to restart..."
        Invoke-ArtisanOutput -ArtisanArgs @("queue:restart", "--no-ansi") | Out-Null
        Start-Sleep -Seconds 1
    }

    $currentByPid = @{}
    foreach ($proc in @(Get-CimInstance Win32_Process)) {
        $currentByPid[[int]$proc.ProcessId] = $proc
    }

    foreach ($process in ($Processes | Sort-Object Depth -Descending)) {
        if ([int]$process.ProcessId -eq [int]$PID) { continue }
        $current = $currentByPid[[int]$process.ProcessId]
        if (Test-RecordedProcessLive $current $process) {
            Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }

    Start-Sleep -Milliseconds 500
}

function Resolve-CohereModel {
    if (-not [string]::IsNullOrWhiteSpace($CohereModel)) {
        return $CohereModel.Trim()
    }
    $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_COHERE_MODEL'
    if ($fromEnv) { return $fromEnv }
    return 'cohere-transcribe-2.0-nano'
}

function Resolve-HyMtConfig {
    $bin = if (-not [string]::IsNullOrWhiteSpace($HyMtBin)) {
        $HyMtBin.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_BIN'
        if ($fromEnv) { $fromEnv } else { 'C:\inference-engine\target\release\jinference.exe' }
    }

    $modelPath = if (-not [string]::IsNullOrWhiteSpace($HyMtModelPath)) {
        $HyMtModelPath.Trim()
    } else {
        $fromEnv = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_MODEL_PATH'
        if ($fromEnv -and (Test-Path -LiteralPath $fromEnv)) {
            $fromEnv
        } else {
            $candidates = @(
                (Join-Path $Backend 'models\Hy-MT3-1.8B\Hy-MT3-1.8B-Q4_K_M.gguf'),
                'C:\inference-engine\models\Hy-MT3-1.8B\Hy-MT3-1.8B-Q4_K_M.gguf'
            )
            $candidates | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
        }
    }

    $tokenizerPath = $null
    if ($modelPath) {
        $sibling = Join-Path (Split-Path -Parent $modelPath) 'tokenizer.json'
        if (Test-Path -LiteralPath $sibling) {
            $tokenizerPath = $sibling
        }
    }
    if (-not $tokenizerPath) {
        $fallbackTok = Join-Path $Backend 'models\Hy-MT3-1.8B\tokenizer.json'
        if (Test-Path -LiteralPath $fallbackTok) {
            $tokenizerPath = $fallbackTok
        }
    }

    $idleUnloadSecs = 600
    $envIdleUnload = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS'
    if ($null -ne $envIdleUnload -and $envIdleUnload -match '^\d+$') {
        $idleUnloadSecs = [int]$envIdleUnload
    }

    $vramCapMb = $null
    $envVramCap = Get-BackendEnvValue -Key 'SUBTITLE_LOCAL_FAST_TRANSLATION_VRAM_CAP_MB'
    if ($envVramCap -and ($envVramCap -as [int]) -gt 0) {
        $vramCapMb = [int]$envVramCap
    }

    return [pscustomobject]@{
        Bin = $bin
        Port = $HyMtPort
        ModelPath = $modelPath
        TokenizerPath = $tokenizerPath
        IdleUnloadSecs = $idleUnloadSecs
        VramCapMb = $vramCapMb
    }
}

function Start-CohereTranscribeServer {
    if (-not $Local) { return $null }

    if ((-not $Restart) -and (Test-LocalTcpPort -TargetPort $CoherePort)) {
        Write-Host "Cohere Transcribe already running on http://127.0.0.1:$CoherePort"
        return $null
    }

    $asrDir = Join-Path $Root "app\asr-cohere"
    $pythonExe = Join-Path $asrDir ".venv\Scripts\python.exe"
    if (-not (Test-Path -LiteralPath $pythonExe)) {
        throw "Cohere Transcribe venv not found at $pythonExe. Create it with: cd app\asr-cohere; python -m venv .venv; .\.venv\Scripts\pip install -e '.[onnx,nlp]'"
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "cohere-asr-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "cohere-asr-$Timestamp.err.log"
    $resolvedModel = Resolve-CohereModel
    $resolvedPreload = Get-BackendEnvValue -Key 'COHERE_ASR_PRELOAD'
    if (-not $resolvedPreload) { $resolvedPreload = 'false' }
    $resolvedIdleUnload = Get-BackendEnvValue -Key 'COHERE_ASR_IDLE_UNLOAD_SECONDS'
    if (-not $resolvedIdleUnload) { $resolvedIdleUnload = '600' }

    $prevModel = $env:SUBTITLE_COHERE_MODEL
    $prevModelDir = $env:SUBTITLE_COHERE_MODEL_DIR
    $prevPreload = $env:COHERE_ASR_PRELOAD
    $prevIdleUnload = $env:COHERE_ASR_IDLE_UNLOAD_SECONDS
    $prevTempDir = $env:SUBTITLE_AUDIO_TEMP_DIR

    try {
        $env:SUBTITLE_COHERE_MODEL = $resolvedModel
        $env:SUBTITLE_COHERE_MODEL_DIR = Join-Path $Backend "models"
        $env:COHERE_ASR_PRELOAD = $resolvedPreload
        $env:COHERE_ASR_IDLE_UNLOAD_SECONDS = $resolvedIdleUnload
        $env:SUBTITLE_AUDIO_TEMP_DIR = Join-Path $Backend "storage\app\private\audio-processing"

        $args = @("-m", "uvicorn", "cohere_asr.server:app", "--host", "127.0.0.1", "--port", "$CoherePort", "--workers", "1")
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
        name = "cohere-transcribe"
        pid = $process.Id
        port = $CoherePort
        stdout = $stdout
        stderr = $stderr
    }
}

function Start-HyMtServer {
    if (-not $Local) { return $null }

    $cfg = Resolve-HyMtConfig
    if ((-not $Restart) -and (Test-LocalTcpPort -TargetPort $cfg.Port)) {
        Write-Host "HY-MT already running on http://127.0.0.1:$($cfg.Port)"
        return $null
    }

    if (-not (Test-Path -LiteralPath $cfg.Bin)) {
        throw "HY-MT server binary not found at $($cfg.Bin). Pass -HyMtBin or set SUBTITLE_LOCAL_FAST_TRANSLATION_BIN."
    }
    if (-not $cfg.ModelPath -or -not (Test-Path -LiteralPath $cfg.ModelPath)) {
        throw "HY-MT model not found (expected app\backend\models\Hy-MT3-1.8B\Hy-MT3-1.8B-Q4_K_M.gguf). Pass -HyMtModelPath or set SUBTITLE_LOCAL_FAST_TRANSLATION_MODEL_PATH."
    }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "hy-mt-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "hy-mt-$Timestamp.err.log"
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

    return [pscustomobject]@{
        kind = "hy-mt"
        name = "hy-mt"
        pid = $process.Id
        port = $cfg.Port
        stdout = $stdout
        stderr = $stderr
    }
}

function Start-BackendServer {
    param([bool]$UseDockerBackend)

    if ($UseDockerBackend) {
        $prevBackendPort = $env:SUBTITLE_BACKEND_PORT
        $prevAsrPort = $env:COHERE_ASR_PORT
        try {
            $env:SUBTITLE_BACKEND_PORT = "$Port"
            $env:COHERE_ASR_PORT = "$CoherePort"
            Invoke-DockerCompose -ComposeArgs @("up", "-d", "--wait", "--force-recreate", "backend")
        } finally {
            $env:SUBTITLE_BACKEND_PORT = $prevBackendPort
            $env:COHERE_ASR_PORT = $prevAsrPort
        }

        return [pscustomobject]@{
            kind = "backend"
            mode = "docker-frankenphp"
            name = "backend-frankenphp"
            service = "backend"
            port = $Port
            url = "http://127.0.0.1:$Port"
            startedAtUtc = [DateTime]::UtcNow.ToString('o')
        }
    }

    Push-Location $Root
    try { docker compose stop backend 2>$null | Out-Null } catch {} finally { Pop-Location }

    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    $stdout = Join-Path $RuntimeLogDir "backend-serve-$Timestamp.log"
    $stderr = Join-Path $RuntimeLogDir "backend-serve-$Timestamp.err.log"
    $args = @(('"' + (Join-Path $Backend 'artisan') + '"'), "serve", "--host=127.0.0.1", "--port=$Port")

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
        port = $Port
        stdout = $stdout
        stderr = $stderr
    }
}

function Start-WorkerProcesses {
    param([object[]]$WorkerGroups)

    New-Item -ItemType Directory -Force -Path $WorkerLogDir | Out-Null
    $started = [System.Collections.Generic.List[object]]::new()

    foreach ($group in $WorkerGroups) {
        $workerCount = [int]$group.worker_count
        if ($workerCount -lt 1) { continue }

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
                "--tries=0",
                "--timeout=$($group.timeout_seconds)",
                "--sleep=0",
                "--memory=256",
                "--max-time=0"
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
    if ($hostProcesses.Count -eq 0) { return }

    Start-Sleep -Milliseconds 600

    $runningByPid = @{}
    foreach ($proc in @(Get-CimInstance Win32_Process)) {
        $runningByPid[[int]$proc.ProcessId] = $proc
    }

    foreach ($process in $hostProcesses) {
        $running = $runningByPid[[int]$process.pid]
        if ($null -eq $running) {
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

$npmPath = $null
if (-not $SkipExtension -and -not $DryRun) {
    $npmCommand = Get-Command npm.cmd -ErrorAction SilentlyContinue
    if (-not $npmCommand) { $npmCommand = Get-Command npm -ErrorAction SilentlyContinue }
    if (-not $npmCommand) { throw "npm was not found. Install Node.js, then rerun this script." }
    $npmPath = $npmCommand.Source
}

$postgresUp = Test-LocalTcpPort -TargetPort 55432
$redisUp = Test-LocalTcpPort -TargetPort 56379
$dockerReady = $postgresUp -and $redisUp

$recordedRecords = @(Get-RecordedRuntimeRecords)
$recordedBackendMode = Get-RecordedBackendMode -Records $recordedRecords
$live = if ($Restart) { @{ BackendRunning = $false; WorkerCount = 0 } } else { Get-LiveRecordedRuntime -TargetPort $Port -Records $recordedRecords }

$skipBackend = (-not $Restart) -and [bool]$live.BackendRunning
$skipWorkers = (-not $Restart) -and ([int]$live.WorkerCount -gt 0)
$useDockerBackend = (-not $UsePhpServe) -and ((-not $skipBackend) -or ($recordedBackendMode -ne 'php-serve'))
$skipDockerInfra = $dockerReady -and (-not $Restart)
$runMigrate = (-not $dockerReady) -or $Migrate

$localSummary = if ($Local) {
    $hyMtCfg = Resolve-HyMtConfig
    $cohereModelResolved = Resolve-CohereModel
    "cohere transcribe ($cohereModelResolved on :$CoherePort) + hy-mt ($($hyMtCfg.ModelPath) on :$($hyMtCfg.Port))"
} else {
    "off"
}

if ($DryRun) {
    Write-Host "Dry run: backend=http://127.0.0.1:$Port (docker=$useDockerBackend, reuse=$skipBackend); workers reuse=$skipWorkers; migrate=$runMigrate; local=$localSummary; extension=$(-not $SkipExtension)."
    return
}

$script:PhpBinary = Resolve-PhpBinary -Preferred $Php
Write-Host "Using PHP: $script:PhpBinary"

if (-not (Test-Path -LiteralPath $EnvPath)) {
    Copy-Item -LiteralPath $ExampleEnvPath -Destination $EnvPath
}

if (-not $skipBackend) {
    Set-EnvValues -Path $EnvPath -Values @{
        APP_URL = "http://127.0.0.1:$Port"
        DB_CONNECTION = "pgsql"
        DB_HOST = "127.0.0.1"
        DB_PORT = "55432"
        DB_DATABASE = "transcribed_subtitle_extension"
        DB_USERNAME = "subtitle"
        DB_PASSWORD = "subtitle"
        DB_SCHEMA = "public"
        DB_SSLMODE = "prefer"
        CACHE_STORE = "redis"
        QUEUE_CONNECTION = "redis"
        SUBTITLE_QUEUE_CONNECTION = "redis"
        SUBTITLE_GENERATION_QUEUE = "subtitle-generation"
        SUBTITLE_BATCH_QUEUE = "subtitle-batch"
        SUBTITLE_AUDIO_STREAM_COPY_M4A_CHUNKS = "true"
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
}

if (-not $skipDockerInfra) {
    Write-Host "Starting Postgres and Redis containers..."
    Invoke-DockerCompose -ComposeArgs @("up", "-d", "--wait", "postgres", "redis")
}

if (Test-Path -LiteralPath (Join-Path $Backend "bootstrap\cache\config.php")) {
    Invoke-ArtisanOutput -ArtisanArgs @("config:clear") | Out-Null
}
if ($runMigrate) {
    Write-Host "Running database migrations..."
    Invoke-ArtisanOutput -ArtisanArgs @("migrate", "--force") | Out-Null
}

$runtimeOutput = Invoke-ArtisanOutput -ArtisanArgs @("subtitles:runtime-check", "--json", "--strict", "--no-ansi")
$runtime = $runtimeOutput | ConvertFrom-Json
if (-not $runtime.ok) {
    throw "Subtitle runtime check failed: $($runtime.problems -join '; ')"
}

$workerGroups = @($runtime.summary.subtitleWorkerGroups | ForEach-Object {
    $count = [int]$_.worker_count
    $family = "$($_.queue_family)"
    $name = "$($_.name)"
    if ($count -gt 0 -and -not $FullWorkers) {
        if ($family -eq 'generation' -or $name -match 'generation') {
            $count = [Math]::Min($count, $GenerationWorkers)
        } elseif ($family -eq 'batch' -or $name -match 'batch') {
            $count = [Math]::Min($count, $BatchWorkers)
        }
    }
    [pscustomobject]@{
        name = $name
        queue_family = $family
        connection = "$($_.connection)"
        queues = @($_.queues)
        worker_count = $count
        timeout_seconds = if ($_.timeout_seconds) { [int]$_.timeout_seconds } else { 1320 }
    }
})

$stopLocalServers = $Restart -and $Local
$existing = @(Get-ExistingRuntimeProcesses | Where-Object {
    ($_.Kind -eq 'backend' -and -not $skipBackend) -or
    ($_.Kind -eq 'worker' -and -not $skipWorkers) -or
    ($_.Kind -eq 'asr' -and $stopLocalServers) -or
    ($_.Kind -eq 'hy-mt' -and $stopLocalServers)
})
$preservedRecords = @(Get-RecordedRuntimeRecords | Where-Object {
    ($_.kind -eq 'backend' -and $skipBackend) -or
    ($_.kind -eq 'worker' -and $skipWorkers) -or
    ($_.kind -eq 'asr' -and -not $stopLocalServers) -or
    ($_.kind -eq 'hy-mt' -and -not $stopLocalServers)
})
Stop-ExistingProcesses -Processes $existing -RestartQueueWorkersFirst:(-not $skipWorkers)

$startedProcesses = [System.Collections.Generic.List[object]]::new()
$prevCohereUrl = $env:COHERE_ASR_URL
try {
    if ($Local) {
        $env:COHERE_ASR_URL = "http://127.0.0.1:$CoherePort"
    }

    if (-not $skipBackend) {
        $backendProc = Start-BackendServer -UseDockerBackend:$useDockerBackend
        if ($null -ne $backendProc) { $startedProcesses.Add($backendProc) | Out-Null }
    }

    if ($Local) {
        $cohereProc = Start-CohereTranscribeServer
        if ($null -ne $cohereProc) { $startedProcesses.Add($cohereProc) | Out-Null }

        $hyMtProc = Start-HyMtServer
        if ($null -ne $hyMtProc) { $startedProcesses.Add($hyMtProc) | Out-Null }
    }

    if (-not $skipWorkers) {
        foreach ($workerProc in (Start-WorkerProcesses -WorkerGroups $workerGroups)) {
            $startedProcesses.Add($workerProc) | Out-Null
        }
    }
} finally {
    $env:COHERE_ASR_URL = $prevCohereUrl
}

Test-StartedProcesses -StartedProcesses @($startedProcesses)

if ($startedProcesses.Count -gt 0 -or $Restart) {
    New-Item -ItemType Directory -Force -Path $RuntimeLogDir | Out-Null
    @($preservedRecords + @($startedProcesses)) | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $PidPath
}

Write-Host "App backend: http://127.0.0.1:$Port"
if ($Local) {
    Write-Host "Cohere Transcribe: http://127.0.0.1:$CoherePort"
    Write-Host "HY-MT: http://127.0.0.1:$HyMtPort/v1"
}

if ($SkipExtension) {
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
