<#
.SYNOPSIS
    Lanceur unifié d'EZScore : démarre, arrête et supervise FrankenPHP et l'Analysis Worker headless.

.DESCRIPTION
    Point d'entrée unique (bin/ezscore.ps1) pour piloter l'environnement EZScore en local :
    démarrage, arrêt, redémarrage et état de FrankenPHP (php-server sur 127.0.0.1:8501, exposé
    publiquement via Cloudflare sur ezscore.logandplay.com) et de l'Analysis Worker Python
    headless, ainsi que la gestion des modes maintenance 503 pour le site local (dev) et le
    site public (prod). Prérequis : FrankenPHP installé sous H:\FRANKENPHP, venv Python sous
    .venv-py313, et .env.local pour le token du worker.

.PARAMETER Action
    Commande à exécuter : start, stop, restart, status, dev, prod ou help. Position 0, défaut "help".

.PARAMETER Mode
    Pour les commandes dev/prod uniquement : "on" remet le site en ligne (retire le flag de
    maintenance), "off" active la maintenance 503 (pose le flag). Position 1.

.PARAMETER State
    Paramètre positionnel de réserve (position 2), non utilisé par les commandes actuelles.

.PARAMETER h
    Switch d'aide (alias de "help") : affiche l'aide et quitte.

.EXAMPLE
    bin\ezscore.ps1 start
    Démarre FrankenPHP (:8501) et l'Analysis Worker headless, puis vérifie la santé HTTP.

.EXAMPLE
    bin\ezscore.ps1 prod off
    Passe le site public en maintenance 503 (le site local 127.0.0.1 reste inchangé).

.EXAMPLE
    bin\ezscore.ps1 status
    Affiche l'état de FrankenPHP, du worker et des flags de maintenance.

.NOTES
    Effets de bord : crée/retire les fichiers var\maintenance.local.on et var\maintenance.prod.on,
    démarre/arrête des processus (frankenphp.exe, python.exe run_headless.py), pré-chauffe le
    cache Symfony en CLI. Le token ANALYSIS_WORKER_TOKEN est lu dans .env.local (généré au
    besoin par scripts\ensure_analysis_worker_token.ps1).
#>

param(
    [Parameter(Position = 0)]
    [string]$Action = "help",
    [Parameter(Position = 1)]
    [string]$Mode = "",
    [Parameter(Position = 2)]
    [string]$State = "",
    [Alias("help")][switch]$h
)

if ($Host.Name -eq 'ConsoleHost' -and -not [Console]::IsOutputRedirected) {
    Clear-Host
}

$ErrorActionPreference = "Stop"
$Root = "H:\EZScore"

if ($h -or ($Action -in @("-h", "--help", "help", "/?"))) {
    Write-Host "EZScore - Lanceur unifie (v1.0)" -ForegroundColor Cyan
    Write-Host ""
    Write-Host "Usage :" -ForegroundColor Yellow
    Write-Host "  ezscore <commande> [mode]"
    Write-Host ""
    Write-Host "Commandes disponibles :" -ForegroundColor Yellow
    Write-Host "  start            Demarre FrankenPHP (port 8501 : 127.0.0.1 dev + domaine public prod) et l'Analysis Worker headless"
    Write-Host "  stop             Arrete proprement FrankenPHP et l'Analysis Worker"
    Write-Host "  restart          Redemarre l'ensemble d'EZScore"
    Write-Host "  status           Affiche l'etat des services (FrankenPHP, Analysis Worker, maintenance)"
    Write-Host "  dev on|off               Site local (127.0.0.1) : en ligne (on) / maintenance 503 (off)"
    Write-Host "  prod on|off              Site public : en ligne (on) / maintenance 503 (off)"
    Write-Host "  -h               Affiche cette aide"
    exit 0
}

$frankenBin = "H:\FRANKENPHP\bin\frankenphp.exe"
$phpBin = "H:\FRANKENPHP\bin\php.exe"
$Port = 8501

function Get-FrankenProcess {
    # EZScore démarre frankenphp en mode "php-server --listen 127.0.0.1:8501"
    # (la plateforme, elle, utilise "run --config ...Caddyfile" -> pas de match)
    Get-CimInstance Win32_Process -Filter "Name = 'frankenphp.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -match "php-server" -and $_.CommandLine -match "$Port" }
}

function Get-WorkerProcess {
    Get-CimInstance Win32_Process -Filter "Name = 'python.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -match "run_headless\.py" }
}

function Show-Status {
    $fp = Get-FrankenProcess
    $wp = Get-WorkerProcess
    $http = 0
    try { $http = (Invoke-WebRequest -Uri "http://127.0.0.1:$Port/fr/catalog" -UseBasicParsing -TimeoutSec 3).StatusCode } catch { $http = 0 }
    $mDev = Test-Path "$Root\var\maintenance.local.on"
    $mProd = Test-Path "$Root\var\maintenance.prod.on"
    Write-Host "=== Statut EZScore ===" -ForegroundColor Cyan
    Write-Host ("Serveur FrankenPHP (:$Port)  : " + $(if ($fp) { "ACTIF (PID $($fp.ProcessId -join ', ')) HTTP=$http" } else { "ARRETE" })) -ForegroundColor $(if ($fp) { "Green" } else { "Red" })
    Write-Host ("  local  : http://127.0.0.1:$Port  (badge DEV)") -ForegroundColor DarkGray
    Write-Host ("  public : http://ezscore.logandplay.com:$Port  (via Cloudflare)") -ForegroundColor DarkGray
    Write-Host ("Analysis Worker (headless)    : " + $(if ($wp) { "ACTIF (PID $($wp.ProcessId -join ', '))" } else { "ARRETE" })) -ForegroundColor $(if ($wp) { "Green" } else { "Yellow" })
    Write-Host ("Maintenance (503)             : dev=" + $(if ($mDev) { "OUI" } else { "non" }) + "  prod=" + $(if ($mProd) { "OUI" } else { "non" })) -ForegroundColor $(if ($mDev -or $mProd) { "Yellow" } else { "Green" })
}

function Set-Maintenance {
    param([string]$Target, [string]$Sw)
    # ezscore dev on|off  /  ezscore prod on|off
    #   on  = site en ligne (flag retiré)   off = maintenance 503 (flag posé)
    $sw = $Sw.ToLower()
    if ($sw -notin @("on", "off")) {
        Write-Host "Usage : ezscore $Target on|off" -ForegroundColor Red
        exit 1
    }
    $flag = if ($Target -eq "dev") { "$Root\var\maintenance.local.on" } else { "$Root\var\maintenance.prod.on" }
    if ($sw -eq "off") {
        New-Item -ItemType File -Force -Path $flag | Out-Null
        Write-Host "[EZScore] $($Target.ToUpper()) OFF : maintenance 503 -> $(if ($Target -eq 'dev') { '127.0.0.1 (public inchange)' } else { 'site public (local inchange)' })" -ForegroundColor Yellow
    } else {
        Remove-Item $flag -Force -ErrorAction SilentlyContinue
        Write-Host "[EZScore] $($Target.ToUpper()) ON : site en ligne" -ForegroundColor Green
    }
}

switch ($Action.ToLower()) {
    "start" {
        Write-Host "[EZScore] Demarrage de FrankenPHP (:$Port) + Analysis Worker headless..." -ForegroundColor Cyan
        $prevEnv = $env:APP_ENV
        try {
            $env:APP_ENV = "prod"
            Set-Location $Root
            # cache pre-chauffe en CLI (process unique) : evite le rebuild a la volee au 1er boot
            & $phpBin -d opcache.enable_cli=0 "$Root\bin\console" cache:clear --env=prod --quiet
            if (-not (Get-FrankenProcess)) {
                Start-Process -FilePath $frankenBin -ArgumentList "php-server", "--listen", "127.0.0.1:$Port", "--root", "public" -WorkingDirectory $Root -WindowStyle Hidden
                Start-Sleep -Seconds 2
            }
            if (-not (Get-WorkerProcess)) {
                & "$Root\scripts\ensure_analysis_worker_token.ps1" | Out-Null
                $py = "$Root\.venv-py313\Scripts\python.exe"
                $tok = ""
                if (Test-Path "$Root\.env.local") {
                    $m = Select-String -Path "$Root\.env.local" -Pattern '^\s*ANALYSIS_WORKER_TOKEN\s*=\s*(.+?)\s*$'
                    if ($m) { $tok = $m[0].Matches[0].Groups[1].Value }
                }
                $env:EZSCORE_STEM_PYTHON = $py
                if ($tok) { $env:ANALYSIS_WORKER_TOKEN = $tok }
                Start-Process -FilePath $py -ArgumentList "$Root\worker_app\run_headless.py" -WorkingDirectory $Root -WindowStyle Hidden
                Start-Sleep -Seconds 2
            }
            # attente HTTP 200
            $ok = $false
            for ($i = 0; $i -lt 30; $i++) {
                Start-Sleep -Milliseconds 500
                try { if ((Invoke-WebRequest -Uri "http://127.0.0.1:$Port/fr/catalog" -UseBasicParsing -TimeoutSec 3).StatusCode -eq 200) { $ok = $true; break } } catch { }
            }
            if ($ok) { Write-Host "[EZScore] HTTP 200 sur http://127.0.0.1:$Port/fr/catalog" -ForegroundColor Green }
            else { Write-Host "[EZScore] ATTENTION : pas de 200 sur :$Port pour l'instant" -ForegroundColor Yellow }
            Show-Status
        } finally {
            if ($null -eq $prevEnv) { Remove-Item Env:APP_ENV -ErrorAction SilentlyContinue } else { $env:APP_ENV = $prevEnv }
        }
    }
    "stop" {
        Write-Host "[EZScore] Arret d'EZScore..." -ForegroundColor Yellow
        Get-FrankenProcess | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
        Get-WorkerProcess | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
        Start-Sleep -Seconds 1
        if (Get-FrankenProcess) { throw 'EZSCORE_FRANKEN_STOP_FAILED' }
        if (Get-WorkerProcess) { throw 'EZSCORE_WORKER_STOP_FAILED' }
        Write-Host "[EZScore] Arrete." -ForegroundColor Green
        Show-Status
    }
    "restart" {
        & $PSCommandPath stop
        & $PSCommandPath start
    }
    "status" {
        Show-Status
    }
    "dev"  { Set-Maintenance "dev"  $Mode; Show-Status }
    "prod" { Set-Maintenance "prod" $Mode; Show-Status }
    default {
        Write-Host "Commande inconnue : $Action (utilisez 'ezscore -h' pour l'aide)" -ForegroundColor Red
        exit 1
    }
}
