<#
.SYNOPSIS
    Démarrage manuel canonique de l'environnement DEV d'EZScore via EZS_orchestrator.

.DESCRIPTION
    Lance le backend DEV et le proxy Caddy de http://127.0.0.1:8502 en appelant EZS_orchestrator
    (H:\EZS_orchestrator) avec son interpréteur Python dédié
    (H:\Python\pythoncore-3.14-64\python.exe). Le script Python invoqué démarre le serveur DEV
    et Caddy via ServerManager/CaddyManager, affiche l'état avant/après, vérifie la santé HTTP
    des deux processus et échoue (DEV_BACKEND_NOT_HEALTHY / DEV_CADDY_NOT_HEALTHY) si l'un
    d'eux n'est pas sain. Prérequis : le dossier H:\EZS_orchestrator et l'exécutable Python
    doivent exister.

.EXAMPLE
    scripts\start.ps1
    Démarre le backend DEV + Caddy et affiche DEV_START_OK http://127.0.0.1:8502.

.NOTES
    Sans paramètre. Le cache est vidé (CACHE_CLEAR=YES) et la console enfant reste masquée
    (VISIBLE_CHILD_CONSOLE=NO). En cas de code de sortie Python non nul, le script lève DEV_START_KO.
#>

$ErrorActionPreference = "Stop"

$orch = "H:\EZS_orchestrator"
$python = "H:\Python\pythoncore-3.14-64\python.exe"

if (-not (Test-Path -LiteralPath $orch -PathType Container)) {
    throw "ORCHESTRATOR_ROOT_MISSING: $orch"
}
if (-not (Test-Path -LiteralPath $python -PathType Leaf)) {
    throw "PYTHON_MISSING: $python"
}

Write-Host "=== EZScore DEV - démarrage manuel canonique ==="
Write-Host "CACHE_CLEAR=YES"
Write-Host "CADDY=YES"
Write-Host "VISIBLE_CHILD_CONSOLE=NO"
Write-Host "PUBLIC=http://127.0.0.1:8502"
Write-Host ""

Push-Location $orch
try {
    @'
from config.loader import load_runtime_config
from contracts.target import Target
from server_manager.manager import ServerManager
from caddy_manager.manager import CaddyManager

config = load_runtime_config()
servers = ServerManager(config)
caddy = CaddyManager(config)

before_server = servers.view(Target.DEV, "dev")
before_caddy = caddy.view(Target.DEV)

print(f"DEV backend before: state={before_server.ownership} pid={before_server.pid}")
print(f"DEV Caddy before:   state={before_caddy.ownership} pid={before_caddy.pid}")

server = servers.start(Target.DEV, "dev")
edge = caddy.start(Target.DEV)

print(f"DEV backend: pid={server.pid} http={server.http_alive} ownership={server.ownership}")
print(f"DEV Caddy:   pid={edge.pid} http={edge.http_alive} ownership={edge.ownership}")

if not server.process_alive or not server.http_alive:
    raise SystemExit("DEV_BACKEND_NOT_HEALTHY")
if not edge.process_alive or not edge.http_alive:
    raise SystemExit("DEV_CADDY_NOT_HEALTHY")

print("DEV_START_OK http://127.0.0.1:8502")
'@ | & $python -
    if ($LASTEXITCODE -ne 0) {
        throw "DEV_START_KO"
    }
}
finally {
    Pop-Location
}
