$ErrorActionPreference = 'Stop'
$source = $PSScriptRoot
$fixture = Join-Path ([IO.Path]::GetTempPath()) ('transcribe-runtime-test-' + [guid]::NewGuid().ToString('N'))
$runtime = Join-Path $fixture 'scripts/runtime'
$backend = Join-Path $fixture 'app/backend'
$extension = Join-Path $fixture 'app/extension'
$previousApiUrl = $env:WXT_BACKEND_API_BASE_URL
$previousFullGroups = $env:TEST_FULL_WORKER_GROUPS
$previousLocalFastTranslation = $env:SUBTITLE_LOCAL_FAST_TRANSLATION
$previousLocalFastIdleUnload = $env:SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS
$previousCoherePreload = $env:COHERE_ASR_PRELOAD
$previousCohereIdleUnload = $env:COHERE_ASR_IDLE_UNLOAD_SECONDS
$env:SUBTITLE_LOCAL_FAST_TRANSLATION = $null
$env:SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS = $null
$env:COHERE_ASR_PRELOAD = $null
$env:COHERE_ASR_IDLE_UNLOAD_SECONDS = $null
function Assert-Runtime([bool]$Condition, [string]$Message) { if (-not $Condition) { throw $Message } }

try {
    New-Item -ItemType Directory -Force -Path $runtime, $extension, (Join-Path $backend 'bootstrap/cache'), (Join-Path $backend 'storage/logs/local-runtime') | Out-Null
    foreach ($file in @('start-local-backend-workers.ps1', 'start-local-dev.ps1', 'use-postgres-redis.ps1', 'php-runtime.ps1', 'quick-start.ps1')) {
        Copy-Item -LiteralPath (Join-Path $source $file) -Destination $runtime
    }
    $envPath = Join-Path $backend '.env'
    $cachePath = Join-Path $backend 'bootstrap/cache/config.php'
    $recordsPath = Join-Path $backend 'storage/logs/local-runtime/local-runtime-pids.json'
    'APP_URL=http://keep-this.example' | Set-Content -LiteralPath $envPath
    'unchanged cached configuration' | Set-Content -LiteralPath $cachePath
    $fakePhp = Join-Path $fixture 'php.ps1'
    @'
param([Parameter(ValueFromRemainingArguments = $true)][string[]]$CommandArgs)
$global:LASTEXITCODE = 0
if ($CommandArgs -contains 'subtitles:runtime-check') {
    if ($env:TEST_FULL_WORKER_GROUPS -eq '1') {
        '{"ok":true,"summary":{"subtitleQueueConnection":"redis","subtitleWorkerGroups":[{"name":"generation","queue_family":"generation","connection":"redis","queues":["subtitle-generation"],"worker_count":32,"timeout_seconds":1320},{"name":"batch","queue_family":"batch","connection":"redis-batch","queues":["subtitle-batch"],"worker_count":64,"timeout_seconds":330}]}}'
    } else {
        '{"ok":true,"summary":{"subtitleQueueConnection":"redis","subtitleWorkerGroups":[{"name":"generation","queue_family":"generation","connection":"redis","queues":["subtitle-generation"],"worker_count":1,"timeout_seconds":1320}]}}'
    }
}
'@ | Set-Content -LiteralPath $fakePhp
    $fakeNpm = Join-Path $fixture 'npm.ps1'
    '$global:CapturedApiUrl = $env:WXT_BACKEND_API_BASE_URL; $global:LASTEXITCODE = 0' | Set-Content -LiteralPath $fakeNpm

    # Only process/provider edges are faked; every test runs the actual launcher scripts.
    function Get-Command {
        param([string]$Name, $CommandType, $ErrorAction)
        if ($Name -eq 'Test-LocalTcpPort') {
            return Microsoft.PowerShell.Core\Get-Command @PSBoundParameters
        }
        if ($Name -in @('npm', 'npm.cmd')) { return [pscustomobject]@{ Source = $fakeNpm } }
        if ($Name -eq 'php') { return [pscustomobject]@{ Source = $fakePhp } }
        if ($Name -eq 'nvrtc64_*.dll') { return $null }
        throw "Unexpected command discovery: $Name"
    }
    function Get-CimInstance {
        param([string]$ClassName, [string]$Filter, $ErrorAction)
        $global:CimCalls++
        if ($global:ReusedOnStop -gt 0 -and $global:CimCalls -ge 2 -and $global:FakeProcesses.ContainsKey($global:ReusedOnStop)) {
            $global:FakeProcesses[$global:ReusedOnStop].CreationDate = $global:FakeProcesses[$global:ReusedOnStop].CreationDate.AddSeconds(1)
            $global:ReusedOnStop = 0
        }
        if ($Filter -match 'ProcessId = (\d+)') {
            return $global:FakeProcesses[[int]$Matches[1]]
        }
        return @($global:FakeProcesses.Values)
    }
    function Start-Sleep { param($Seconds, $Milliseconds) }
    function Stop-Process {
        param([int]$Id, [switch]$Force, $ErrorAction)
        $global:StoppedIds += $Id
        $global:FakeProcesses.Remove($Id)
    }
    function Start-Process {
        param($FilePath, $ArgumentList, $WorkingDirectory, $WindowStyle, $RedirectStandardOutput, $RedirectStandardError, [switch]$PassThru)
        $global:NextProcessId++
        $id = $global:NextProcessId
        $global:StartedIds += $id
        $global:FakeProcesses[$id] = [pscustomobject]@{
            ProcessId = $id; ParentProcessId = 0; CreationDate = [datetime]'2026-10-08T12:01:00Z'
            Name = 'php.exe'; ExecutablePath = $FilePath; CommandLine = 'php ' + ($ArgumentList -join ' ')
            CapturedCoherePreload = $env:COHERE_ASR_PRELOAD
            CapturedCohereIdleUnload = $env:COHERE_ASR_IDLE_UNLOAD_SECONDS
        }
        return [pscustomobject]@{ Id = $id }
    }
    function Reset-Fixture {
        $global:CimCalls = 0
        $global:StoppedIds = @()
        $global:StartedIds = @()
        $global:ReusedOnStop = 0
        $global:NextProcessId = 1000
        $global:FakeProcesses = @{}
        $birth = [datetime]'2026-10-08T12:00:00Z'
        foreach ($row in @(
            @(10, 0, ('php "' + (Join-Path $backend 'artisan') + '" serve --port=8001')),
            @(9, 10, 'php server.php'),
            @(20, 0, 'php artisan queue:work redis --queue=subtitle-generation'),
            @(19, 20, 'ffmpeg audio.wav'),
            @(30, 0, 'notepad unsaved-work.txt'),
            @(40, 0, 'php "C:\another-project\artisan" queue:work redis --queue=subtitle-generation'),
            @(50, 0, 'php artisan queue:work redis --queue=subtitle-generation')
        )) {
            $global:FakeProcesses[$row[0]] = [pscustomobject]@{
                ProcessId = $row[0]; ParentProcessId = $row[1]; CreationDate = $birth
                Name = 'php.exe'; ExecutablePath = $fakePhp; CommandLine = $row[2]
            }
        }
        @(
            [pscustomobject]@{ pid = 10; kind = 'backend'; startedAtUtc = $birth.ToUniversalTime().ToString('o'); executablePath = $fakePhp; commandLine = $global:FakeProcesses[10].CommandLine },
            [pscustomobject]@{ pid = 20; kind = 'worker'; startedAtUtc = $birth.ToUniversalTime().ToString('o'); executablePath = $fakePhp; commandLine = $global:FakeProcesses[20].CommandLine },
            [pscustomobject]@{ pid = 30; kind = 'worker'; startedAtUtc = $birth.AddDays(-1).ToUniversalTime().ToString('o'); executablePath = $fakePhp; commandLine = $global:FakeProcesses[30].CommandLine },
            [pscustomobject]@{ pid = 50; kind = 'worker' }
        ) | ConvertTo-Json | Set-Content -LiteralPath $recordsPath
    }

    Reset-Fixture
    $envHash = (Get-FileHash -LiteralPath $envPath).Hash
    $cacheHash = (Get-FileHash -LiteralPath $cachePath).Hash
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -DryRun -Port 8123
    Assert-Runtime ((Get-FileHash -LiteralPath $envPath).Hash -eq $envHash -and (Get-FileHash -LiteralPath $cachePath).Hash -eq $cacheHash) 'Dry run changed configuration.'
    Assert-Runtime ($global:CimCalls -eq 0 -and $global:StartedIds.Count -eq 0) 'Dry run touched process state.'

    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipWorkers
    Assert-Runtime (($global:StoppedIds -join ',') -eq '9,10') 'Backend restart must stop only its own tree, children first.'
    $saved = @(Get-Content -LiteralPath $recordsPath -Raw | ConvertFrom-Json)
    Assert-Runtime (@($saved | Where-Object { $_.pid -eq 20 }).Count -eq 1) 'Skipped worker identity was lost.'
    Assert-Runtime (@($saved | Where-Object { $_.pid -eq 1001 -and $_.startedAtUtc -and $_.commandLine }).Count -eq 1) 'New process identity was not recorded.'

    Reset-Fixture
    $envWriteTime = (Get-Item -Force -LiteralPath $envPath).LastWriteTimeUtc
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipBackend
    Assert-Runtime (($global:StoppedIds -join ',') -eq '19,20') 'Worker restart killed a backend, reused PID, legacy PID or unrelated queue.'
    Assert-Runtime ((Get-Item -Force -LiteralPath $envPath).LastWriteTimeUtc -eq $envWriteTime) 'Worker-only restart rewrote .env, triggering Laravel serve reload.'

    Reset-Fixture
    $rejected = $false
    try {
        & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipBackend -Port 8123
    } catch {
        if ($_.Exception.Message -notlike '*without -SkipBackend*') { throw }
        $rejected = $true
    }
    Assert-Runtime ($rejected -and $global:StoppedIds.Count -eq 0 -and $global:StartedIds.Count -eq 0) 'Worker-only launch changed the backend port.'
    Assert-Runtime ((Get-Item -Force -LiteralPath $envPath).LastWriteTimeUtc -eq $envWriteTime) 'Rejected profile change rewrote .env.'

    Reset-Fixture
    $global:ReusedOnStop = 10
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipWorkers
    Assert-Runtime ($global:StoppedIds -notcontains 10) 'A PID reused after discovery was killed.'

    Reset-Fixture
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipBackend -SkipWorkers
    Assert-Runtime ($global:StoppedIds.Count -eq 0 -and $global:StartedIds.Count -eq 0) 'Skipping both services changed process state.'

    # Batched CIM calls + worker cap flags (32+64 configured -> capped to 2+3 + 1 backend = 6 processes, <= 3 CIM calls).
    Reset-Fixture
    $env:TEST_FULL_WORKER_GROUPS = '1'
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -GenerationWorkers 2 -BatchWorkers 3
    $env:TEST_FULL_WORKER_GROUPS = $null
    Assert-Runtime ($global:StartedIds.Count -eq 6) "Worker cap failed: expected 6 started processes (1 backend + 2 generation + 3 batch), got $($global:StartedIds.Count)."
    Assert-Runtime ($global:CimCalls -le 3) "Expected batched CIM queries (<= 3 calls), got $global:CimCalls."

    # quick-start.ps1 tests: mock Test-LocalTcpPort returning $true (Docker ports already up).
    function Test-LocalTcpPort { param([string]$HostName, [int]$Port, [int]$TimeoutMs = 150); return $true }

    # 1) DryRun makes 0 process or config changes.
    Reset-Fixture
    $envHash = (Get-FileHash -LiteralPath $envPath).Hash
    & (Join-Path $runtime 'quick-start.ps1') -DryRun
    Assert-Runtime ((Get-FileHash -LiteralPath $envPath).Hash -eq $envHash) 'quick-start -DryRun changed configuration.'
    Assert-Runtime ($global:StoppedIds.Count -eq 0 -and $global:StartedIds.Count -eq 0) 'quick-start -DryRun touched process state.'

    # 2) Fast-reuse path: live backend on port 8001 + live worker -> reuses all, skips launcher, launches extension dev server.
    Reset-Fixture
    $global:CapturedApiUrl = $null
    $env:WXT_BACKEND_API_BASE_URL = 'https://keep-this.example/v1'
    & (Join-Path $runtime 'quick-start.ps1') -Php $fakePhp -Port 8001
    Assert-Runtime ($global:StoppedIds.Count -eq 0 -and $global:StartedIds.Count -eq 0) 'quick-start fast-reuse path unexpectedly stopped or started backend/workers.'
    Assert-Runtime ($global:CimCalls -le 1) "quick-start fast-reuse path made too many CIM calls: $global:CimCalls."
    Assert-Runtime ($global:CapturedApiUrl -eq 'http://127.0.0.1:8001/v1') 'quick-start did not pass backend URL to extension dev server.'
    Assert-Runtime ($env:WXT_BACKEND_API_BASE_URL -eq 'https://keep-this.example/v1') 'quick-start did not restore WXT_BACKEND_API_BASE_URL.'

    # 3) -Restart -SkipExtension: restarts backend + default capped dev workers (4 + 8 = 12 workers + 1 backend = 13).
    Reset-Fixture
    $env:TEST_FULL_WORKER_GROUPS = '1'
    & (Join-Path $runtime 'quick-start.ps1') -Php $fakePhp -Restart -SkipExtension
    $env:TEST_FULL_WORKER_GROUPS = $null
    Assert-Runtime ($global:StartedIds.Count -eq 13) "quick-start -Restart expected 13 started processes (1 backend + 4 gen + 8 batch), got $($global:StartedIds.Count)."

    Reset-Fixture
    $env:WXT_BACKEND_API_BASE_URL = 'https://keep-this.example/v1'
    & (Join-Path $runtime 'start-local-dev.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -Port 8123
    Assert-Runtime ($global:CapturedApiUrl -eq 'http://127.0.0.1:8123/v1') 'Development port did not reach the extension.'
    Assert-Runtime ((Get-Content -LiteralPath $envPath) -contains 'APP_URL=http://127.0.0.1:8123') 'Development port did not reach the backend configuration.'
    Assert-Runtime ($env:WXT_BACKEND_API_BASE_URL -eq 'https://keep-this.example/v1') 'Development launcher did not restore its environment.'

    # FrankenPHP Docker backend mode tests (mock `docker` so no real daemon call runs).
    $global:DockerCalls = @()
    $global:DockerBackendPortEnv = $null
    $global:DockerAsrPortEnv = $null
    $global:DockerLocalTranslatorPortEnv = $null
    function docker {
        param([Parameter(ValueFromRemainingArguments = $true)][string[]]$DockerArgs)
        $global:DockerCalls += ($DockerArgs -join ' ')
        if ($DockerArgs -contains 'backend' -and $DockerArgs -contains 'up') {
            $global:DockerBackendPortEnv = $env:SUBTITLE_BACKEND_PORT
            $global:DockerAsrPortEnv = $env:COHERE_ASR_PORT
            $global:DockerLocalTranslatorPortEnv = $env:SUBTITLE_LOCAL_FAST_TRANSLATION_PORT
        }
        $global:LASTEXITCODE = 0
    }

    # 1) Default Docker-active launch starts FrankenPHP container + native host workers (no php artisan serve).
    Reset-Fixture
    $global:DockerCalls = @()
    $global:DockerBackendPortEnv = $null
    $global:DockerAsrPortEnv = $null
    $global:DockerLocalTranslatorPortEnv = $null
    $env:TEST_FULL_WORKER_GROUPS = '1'
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipMigrate -Port 8001 -LocalAsrPort 8788 -LocalFastTranslatorPort 18789 -GenerationWorkers 2 -BatchWorkers 3
    $env:TEST_FULL_WORKER_GROUPS = $null
    Assert-Runtime ($global:DockerCalls -contains 'compose up --wait postgres redis') 'Docker-active launch must ensure postgres and redis are up.'
    Assert-Runtime ($global:DockerCalls -contains 'compose up -d --wait --force-recreate backend') 'Docker-active launch must start the FrankenPHP backend service.'
    Assert-Runtime ($global:DockerBackendPortEnv -eq '8001') "Expected SUBTITLE_BACKEND_PORT=8001 for FrankenPHP container, got '$global:DockerBackendPortEnv'."
    Assert-Runtime ($global:DockerAsrPortEnv -eq '8788') "Expected COHERE_ASR_PORT=8788 for FrankenPHP container, got '$global:DockerAsrPortEnv'."
    Assert-Runtime ($global:DockerLocalTranslatorPortEnv -eq '18789') "Expected SUBTITLE_LOCAL_FAST_TRANSLATION_PORT=18789 for FrankenPHP container, got '$global:DockerLocalTranslatorPortEnv'."
    Assert-Runtime ($global:StartedIds.Count -eq 5) "FrankenPHP mode should start only 5 native host workers (2 gen + 3 batch), got $($global:StartedIds.Count)."
    $savedDocker = Get-Content -LiteralPath $recordsPath -Raw | ConvertFrom-Json
    Assert-Runtime (@($savedDocker | Where-Object { $_.kind -eq 'backend' -and $_.mode -eq 'docker-frankenphp' -and $_.service -eq 'backend' -and [int]$_.port -eq 8001 -and $null -eq $_.pid }).Count -eq 1) 'FrankenPHP backend metadata was not recorded cleanly in local-runtime-pids.json.'

    # 2) -UsePhpServe stops Docker backend and falls back to native php artisan serve.
    Reset-Fixture
    $global:DockerCalls = @()
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipMigrate -UsePhpServe -SkipWorkers
    Assert-Runtime ($global:DockerCalls -contains 'compose stop backend') '-UsePhpServe must stop any running Docker backend container.'
    Assert-Runtime ($global:StartedIds.Count -eq 1) "-UsePhpServe should start 1 native php artisan serve process, got $($global:StartedIds.Count)."
    $savedPhpServe = Get-Content -LiteralPath $recordsPath -Raw | ConvertFrom-Json
    Assert-Runtime (@($savedPhpServe | Where-Object { $_.kind -eq 'backend' -and $_.mode -eq 'php-serve' -and $_.pid -eq 1001 }).Count -eq 1) '-UsePhpServe fallback did not record php-serve backend.'

    # 3) quick-start fast-reuse and -Restart with recorded Docker FrankenPHP backend.
    Reset-Fixture
    $global:DockerCalls = @()
    $birth = [datetime]'2026-10-08T12:00:00Z'
    @(
        [pscustomobject]@{ kind = 'backend'; mode = 'docker-frankenphp'; name = 'backend-frankenphp'; service = 'backend'; port = 8001; url = 'http://127.0.0.1:8001'; startedAtUtc = $birth.ToUniversalTime().ToString('o') },
        [pscustomobject]@{ pid = 20; kind = 'worker'; startedAtUtc = $birth.ToUniversalTime().ToString('o'); executablePath = $fakePhp; commandLine = $global:FakeProcesses[20].CommandLine }
    ) | ConvertTo-Json | Set-Content -LiteralPath $recordsPath
    $global:CapturedApiUrl = $null
    & (Join-Path $runtime 'quick-start.ps1') -Php $fakePhp -Port 8001
    Assert-Runtime ($global:DockerCalls.Count -eq 0 -and $global:StoppedIds.Count -eq 0 -and $global:StartedIds.Count -eq 0) 'quick-start fast-reuse path unexpectedly restarted Docker FrankenPHP backend or workers.'
    Assert-Runtime ($global:CapturedApiUrl -eq 'http://127.0.0.1:8001/v1') 'quick-start did not pass backend URL to extension dev server in FrankenPHP mode.'

    $global:DockerCalls = @()
    $env:TEST_FULL_WORKER_GROUPS = '1'
    & (Join-Path $runtime 'quick-start.ps1') -Php $fakePhp -Restart -SkipExtension
    $env:TEST_FULL_WORKER_GROUPS = $null
    Assert-Runtime ($global:DockerCalls -contains 'compose up -d --wait --force-recreate backend') 'quick-start -Restart must recreate Docker FrankenPHP backend.'
    Assert-Runtime ($global:StartedIds.Count -eq 12) "quick-start -Restart in FrankenPHP mode expected 12 native workers (4 gen + 8 batch), got $($global:StartedIds.Count)."

    # 4) Verify local Docker FrankenPHP files & compose.yaml contracts.
    $repoRoot = Resolve-Path (Join-Path $source '../..')
    $composeRaw = Get-Content -LiteralPath (Join-Path $repoRoot 'compose.yaml') -Raw
    Assert-Runtime ($composeRaw -match '127\.0\.0\.1:\$\{SUBTITLE_BACKEND_PORT:-8001\}:8001') 'compose.yaml backend must bind loopback port 8001.'
    Assert-Runtime ($composeRaw -match 'host\.docker\.internal:host-gateway' -and $composeRaw -match 'COHERE_ASR_URL:.*host\.docker\.internal' -and $composeRaw -match 'SUBTITLE_LOCAL_FAST_TRANSLATION_URL:.*host\.docker\.internal') 'compose.yaml backend must route COHERE_ASR_URL and SUBTITLE_LOCAL_FAST_TRANSLATION_URL via host.docker.internal.'
    Assert-Runtime ($composeRaw -match 'DB_HOST:\s*postgres' -and $composeRaw -match 'REDIS_HOST:\s*redis' -and $composeRaw -match 'REDIS_QUEUE_HOST:\s*redis') 'compose.yaml backend must target Docker postgres and redis.'
    Assert-Runtime ($composeRaw -match '\./app/backend:/app' -and $composeRaw -match '\./packages/contracts:/packages/contracts:ro' -and $composeRaw -match '\./packages/localization:/packages/localization:ro') 'compose.yaml backend must mount app/backend and read-only packages.'
    Assert-Runtime ($composeRaw -match 'http://127\.0\.0\.1:8001/up') 'compose.yaml backend must healthcheck /up.'
    $devDockerfile = Get-Content -LiteralPath (Join-Path $repoRoot 'app/backend/docker/frankenphp/Dockerfile') -Raw
    Assert-Runtime ($devDockerfile -match 'FROM dunglas/frankenphp:php8\.4-bookworm' -and $devDockerfile -match 'pdo_pgsql' -and $devDockerfile -match 'frankenphp validate') 'Local FrankenPHP Dockerfile must use php8.4-bookworm, install pdo_pgsql, and validate Caddyfile.'
    $devCaddyfile = Get-Content -LiteralPath (Join-Path $repoRoot 'app/backend/docker/frankenphp/Caddyfile') -Raw
    Assert-Runtime ($devCaddyfile -match ':8001' -and $devCaddyfile -match 'root \* /app/public' -and $devCaddyfile -match 'php_server') 'Local FrankenPHP Caddyfile must serve /app/public on :8001.'
    Assert-Runtime ($devCaddyfile -match 'not path /v1/subtitle-jobs/\*/events' -and $devCaddyfile -notmatch '(?m)^\s*worker\s+') 'Local FrankenPHP Caddyfile must run classic mode (no worker directive) and exclude SSE events from compression.'

    # 5) Local fast translator defaults to Qwen3-14B-Q4_K_M + DSpark speculative decoding when present.
    Reset-Fixture
    $fakeEngineRoot = Join-Path $fixture 'inference-engine'
    $fakeJinference = Join-Path $fakeEngineRoot 'target/release/jinference.exe'
    $fakeModel14B = Join-Path $fakeEngineRoot 'models/Qwen3-14B-Q4_K_M.gguf'
    $fakeTokenizer = Join-Path $fakeEngineRoot 'models/tokenizer.json'
    $fakeDspark = Join-Path $fakeEngineRoot 'models/dspark-qwen3-14b-block7/model.safetensors'
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $fakeJinference), (Split-Path -Parent $fakeModel14B), (Split-Path -Parent $fakeDspark) | Out-Null
    'fake-bin' | Set-Content -LiteralPath $fakeJinference
    'fake-gguf' | Set-Content -LiteralPath $fakeModel14B
    '{}' | Set-Content -LiteralPath $fakeTokenizer
    'fake-dspark' | Set-Content -LiteralPath $fakeDspark
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipBackend -SkipWorkers -WithLocalFastTranslator -LocalFastTranslatorPort 18788 -LocalFastTranslatorBin $fakeJinference
    Assert-Runtime ($global:StartedIds.Count -eq 1) "Expected 1 local fast translator process, got $($global:StartedIds.Count)."
    $translatorCmd = $global:FakeProcesses[$global:StartedIds[0]].CommandLine
    Assert-Runtime ($translatorCmd -match '--serve' -and $translatorCmd -match '--lazy' -and $translatorCmd -match '--idle-unload-secs 600' -and $translatorCmd -match '--ctx-size 4096' -and $translatorCmd -match '-ctk q8_0' -and $translatorCmd -match '-ctv q8_0') "Local fast translator missing expected serve/lazy/idle-unload/KV args: $translatorCmd"
    Assert-Runtime ($translatorCmd -match 'Qwen3-14B-Q4_K_M\.gguf' -and $translatorCmd -match 'tokenizer\.json') "Local fast translator did not default to Qwen3-14B-Q4_K_M.gguf and tokenizer.json: $translatorCmd"
    Assert-Runtime ($translatorCmd -match '--draft-model' -and $translatorCmd -match 'dspark-qwen3-14b-block7\\model\.safetensors' -and $translatorCmd -match '--draft-max 6') "Local fast translator did not auto-wire DSpark draft model: $translatorCmd"

    # 6) Local Cohere ASR defaults to standby preload=false and idle-unload=600s, and respects env overrides.
    Reset-Fixture
    $fakeAsrPython = Join-Path $fixture 'app/asr-cohere/.venv/Scripts/python.exe'
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $fakeAsrPython) | Out-Null
    'fake-python' | Set-Content -LiteralPath $fakeAsrPython
    & (Join-Path $runtime 'start-local-backend-workers.ps1') -Php $fakePhp -SkipDocker -SkipMigrate -SkipBackend -SkipWorkers -WithLocalAsr -LocalAsrPort 18787
    Assert-Runtime ($global:StartedIds.Count -eq 1) "Expected 1 local ASR process, got $($global:StartedIds.Count)."
    $asrProc = $global:FakeProcesses[$global:StartedIds[0]]
    Assert-Runtime ($asrProc.CapturedCoherePreload -eq 'false' -and $asrProc.CapturedCohereIdleUnload -eq '600') "Local ASR must default to COHERE_ASR_PRELOAD=false and COHERE_ASR_IDLE_UNLOAD_SECONDS=600, got preload=$($asrProc.CapturedCoherePreload), idle=$($asrProc.CapturedCohereIdleUnload)"

    Write-Host 'Runtime ownership, skip flags, dry-run, port, worker caps, quick-start, FrankenPHP Docker, and PHP resolver checks passed.'
} finally {
    $env:WXT_BACKEND_API_BASE_URL = $previousApiUrl
    $env:TEST_FULL_WORKER_GROUPS = $previousFullGroups
    $env:SUBTITLE_LOCAL_FAST_TRANSLATION = $previousLocalFastTranslation
    $env:SUBTITLE_LOCAL_FAST_TRANSLATION_IDLE_UNLOAD_SECONDS = $previousLocalFastIdleUnload
    $env:COHERE_ASR_PRELOAD = $previousCoherePreload
    $env:COHERE_ASR_IDLE_UNLOAD_SECONDS = $previousCohereIdleUnload
    $resolvedFixture = [IO.Path]::GetFullPath($fixture)
    $tempRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\', '/') + [IO.Path]::DirectorySeparatorChar
    if ($resolvedFixture.StartsWith($tempRoot, [StringComparison]::OrdinalIgnoreCase) -and (Split-Path $resolvedFixture -Leaf) -like 'transcribe-runtime-test-*') {
        Remove-Item -LiteralPath $resolvedFixture -Recurse -Force
    }
}
