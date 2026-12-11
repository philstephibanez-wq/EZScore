<#
.SYNOPSIS
    Lance le worker de publication mail d'EZScore (commande console Symfony app:mailing:worker).

.DESCRIPTION
    Exécute la commande console Symfony « app:mailing:worker » depuis la racine du projet pour
    traiter la file de publication des mails. Le worker tourne en continu jusqu'à Ctrl+C.

.PARAMETER Sleep
    Durée de pause (en secondes) entre deux cycles du worker, passée à la commande console via
    --sleep. Défaut : 2.

.EXAMPLE
    scripts\start_mailing_worker.ps1
    Lance le worker avec une pause de 2 s entre les cycles.

.EXAMPLE
    scripts\start_mailing_worker.ps1 -Sleep 5
    Lance le worker avec une pause de 5 s entre les cycles.

.NOTES
    Processus de premier plan : interrompre avec Ctrl+C. Nécessite PHP CLI disponible dans le PATH.
#>

param(
    [int]$Sleep = 2
)

$ErrorActionPreference = "Stop"

Set-Location (Split-Path -Parent $PSScriptRoot)

Write-Host "EZScore publication-mail worker"
Write-Host "Stop with Ctrl+C."
Write-Host ""

php bin\console app:mailing:worker --sleep=$Sleep
