<#
.SYNOPSIS
    Installation locale de Programmes Experts RNCP sous Windows, avec Docker Desktop.

.DESCRIPTION
    Construit l'image Docker, crée la configuration locale, applique les migrations,
    démarre le site et, sur demande, importe les référentiels et crée un compte
    administrateur. Peut être relancé autant de fois que nécessaire : les données
    de .\data sont conservées et la base est sauvegardée avant chaque migration.

    Documentation : documentation\installation-locale-windows.md

.PARAMETER Port
    Port local du site (défaut : 8080).

.PARAMETER ImportReferentiels
    Importe en base les dossiers de data\referentiels\ qui contiennent un structure.json.

.PARAMETER CreateAdmin
    Crée ou met à jour un compte administrateur.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File .\scripts\install-local.ps1

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File .\scripts\install-local.ps1 -Port 8081 -ImportReferentiels -CreateAdmin
#>
[CmdletBinding()]
param(
    [ValidateRange(1, 65535)]
    [int]$Port = 8080,
    [switch]$ImportReferentiels,
    [switch]$CreateAdmin
)

$ErrorActionPreference = 'Stop'

function Write-Step([string]$Message) { Write-Host ''; Write-Host "==> $Message" -ForegroundColor Cyan }
function Write-Ok([string]$Message)   { Write-Host "    $Message" -ForegroundColor Green }
function Write-Warn([string]$Message) { Write-Host "    $Message" -ForegroundColor Yellow }
function Stop-Install([string]$Message) { Write-Host "Erreur : $Message" -ForegroundColor Red; exit 1 }

# Lance docker compose avec le fichier local. Les erreurs sont détectées par le code
# retour : en PowerShell 5.1, la sortie d'erreur de Docker (barres de progression)
# ne doit pas être traitée comme une exception.
function Invoke-Compose {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & docker compose -f compose.local.yml @args | Out-Host
        return $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
}

function Test-DockerReady {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & docker info *> $null
        return ($LASTEXITCODE -eq 0)
    } finally {
        $ErrorActionPreference = $previous
    }
}

function Test-SiteUp([string]$Url) {
    try {
        $response = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 5
        return ($response.StatusCode -eq 200)
    } catch {
        return $false
    }
}

# Écrit un fichier en UTF-8 sans BOM et fins de ligne LF (lu par Docker).
function Write-UnixFile([string]$Path, [string[]]$Lines) {
    $content = ($Lines -join "`n") + "`n"
    [System.IO.File]::WriteAllText($Path, $content, (New-Object System.Text.UTF8Encoding($false)))
}

# Se placer à la racine du projet (le dossier parent de scripts\).
$ProjectDir = Split-Path -Parent $PSScriptRoot
Set-Location $ProjectDir

$EnvFile = Join-Path $ProjectDir '.env.docker.local'
$DbFile = Join-Path $ProjectDir 'data\sf_3il_programmes_experts_rncp.db'
$Url = "http://localhost:$Port"
$env:REFRNCP_PORT = "$Port"

# ---------------------------------------------------------------------------
Write-Step 'Vérification de Docker'

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Stop-Install "Docker n'est pas installé. Installez Docker Desktop : https://www.docker.com/products/docker-desktop/"
}

if (-not (Test-DockerReady)) {
    Write-Warn "Docker Desktop n'est pas démarré, lancement en cours..."
    $dockerDesktop = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
    if (Test-Path $dockerDesktop) { Start-Process $dockerDesktop }
    for ($i = 0; $i -lt 60; $i++) {
        if (Test-DockerReady) { break }
        Start-Sleep -Seconds 2
    }
    if (-not (Test-DockerReady)) {
        Stop-Install 'Docker Desktop ne répond pas. Démarrez-le, puis relancez le script.'
    }
}

$composeVersion = & docker compose version --short
if ($LASTEXITCODE -ne 0) {
    Stop-Install "La commande 'docker compose' est introuvable. Mettez à jour Docker Desktop."
}
Write-Ok "Docker est prêt ($composeVersion)."

# ---------------------------------------------------------------------------
Write-Step "Vérification du port $Port"

$running = & docker ps --filter 'name=^refrncp_local$' --format '{{.Names}}'
$listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
if (-not $running -and $listening) {
    Stop-Install "Le port $Port est déjà utilisé. Relancez avec un autre port, par exemple : -Port 8081"
}
Write-Ok "Port $Port disponible."

# ---------------------------------------------------------------------------
Write-Step 'Configuration locale (.env.docker.local)'

if (-not (Test-Path $EnvFile)) {
    $secret = [guid]::NewGuid().ToString('N')
    Write-UnixFile $EnvFile @(
        'APP_ENV=prod',
        "APP_SECRET=$secret",
        "DEFAULT_URI=$Url",
        'DATABASE_URL="sqlite:////app/data/sf_3il_programmes_experts_rncp.db"',
        'MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0',
        'MAILER_DSN=null://null'
    )
    Write-Ok 'Fichier .env.docker.local créé.'
} else {
    # Met à jour DEFAULT_URI si le port a changé.
    $lines = @(Get-Content $EnvFile | Where-Object { $_ -notmatch '^DEFAULT_URI=' })
    Write-UnixFile $EnvFile ($lines + "DEFAULT_URI=$Url")
    Write-Ok 'Fichier .env.docker.local existant conservé.'
}

# ---------------------------------------------------------------------------
Write-Step 'Dossiers persistants et sauvegarde de la base'

foreach ($dir in 'data\referentiels', 'data\documents', 'var\backups\sqlite') {
    New-Item -ItemType Directory -Force -Path (Join-Path $ProjectDir $dir) | Out-Null
}
if (Test-Path $DbFile) {
    $backup = "var\backups\sqlite\pre-install-$(Get-Date -Format 'yyyyMMddHHmmss').db"
    Copy-Item $DbFile (Join-Path $ProjectDir $backup)
    Write-Ok "Base sauvegardée dans $backup"
} else {
    Write-Ok 'Aucune base existante : elle sera créée par les migrations.'
}

# ---------------------------------------------------------------------------
Write-Step "Construction de l'image (quelques minutes la première fois)"

if ((Invoke-Compose build --pull app) -ne 0) { Stop-Install "La construction de l'image a échoué." }
Write-Ok 'Image construite.'

# ---------------------------------------------------------------------------
Write-Step 'Migrations de la base de données'

Invoke-Compose stop app | Out-Null
if ((Invoke-Compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction --env=prod) -ne 0) {
    Stop-Install 'Les migrations ont échoué. La sauvegarde de la base est dans var\backups\sqlite\.'
}
Write-Ok 'Migrations appliquées.'

# ---------------------------------------------------------------------------
Write-Step 'Démarrage du site'

if ((Invoke-Compose up -d app) -ne 0) { Stop-Install 'Le démarrage du container a échoué.' }
Invoke-Compose exec -T app php bin/console cache:clear --env=prod | Out-Null

for ($i = 0; $i -lt 30; $i++) {
    if (Test-SiteUp "$Url/connexion") { break }
    Start-Sleep -Seconds 2
}
if (-not (Test-SiteUp "$Url/connexion")) {
    Stop-Install "Le site ne répond pas sur $Url. Consultez les logs : docker compose -f compose.local.yml logs app"
}
Write-Ok "Le site répond sur $Url"

# ---------------------------------------------------------------------------
if ($ImportReferentiels) {
    Write-Step 'Import des référentiels depuis data\referentiels\'
    $datasets = @(Get-ChildItem (Join-Path $ProjectDir 'data\referentiels') -Directory |
        Where-Object { Test-Path (Join-Path $_.FullName 'structure.json') })
    if ($datasets.Count -eq 0) {
        Write-Warn "Aucun dossier avec un structure.json dans data\referentiels\ : rien à importer."
    } else {
        foreach ($dataset in $datasets) {
            Write-Host "    - $($dataset.Name)"
            $code = Invoke-Compose exec -T app php bin/console app:framework:import "data/referentiels/$($dataset.Name)" --env=prod
            if ($code -ne 0) { Write-Warn "Échec de l'import de $($dataset.Name)." }
        }
        Write-Ok 'Import terminé.'
    }
}

# ---------------------------------------------------------------------------
$previous = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
$adminCount = "$(& docker compose -f compose.local.yml exec -T app php docker/local/create-admin.php --count 2> $null)".Trim()
$ErrorActionPreference = $previous

$interactive = [Environment]::UserInteractive -and -not ([Environment]::GetCommandLineArgs() -match '^-NonI')
if (-not $CreateAdmin -and $adminCount -eq '0' -and $interactive) {
    Write-Host ''
    $answer = Read-Host "Aucun compte administrateur n'existe. Voulez-vous en créer un maintenant ? [O/n]"
    if ($answer -notmatch '^[nN]') { $CreateAdmin = $true }
}

if ($CreateAdmin) {
    Write-Step 'Compte administrateur'
    $env:ADMIN_EMAIL = Read-Host '    E-mail'
    $env:ADMIN_NAME = Read-Host '    Nom complet'
    $secure = Read-Host '    Mot de passe (8 caractères minimum)' -AsSecureString
    $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try {
        $env:ADMIN_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
        $code = Invoke-Compose exec -T -e ADMIN_EMAIL -e ADMIN_NAME -e ADMIN_PASSWORD app php docker/local/create-admin.php
        if ($code -ne 0) { Write-Warn "Le compte n'a pas été créé. Relancez avec -CreateAdmin." }
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
        Remove-Item Env:ADMIN_PASSWORD, Env:ADMIN_EMAIL, Env:ADMIN_NAME -ErrorAction SilentlyContinue
    }
}

# ---------------------------------------------------------------------------
Write-Step 'Installation terminée'
Write-Host "    Site       : $Url"
Write-Host "    Connexion  : $Url/connexion"
Write-Host "    Données    : $ProjectDir\data"
Write-Host ''
Write-Host '    Arrêter    : docker compose -f compose.local.yml stop'
Write-Host '    Relancer   : docker compose -f compose.local.yml start'
Write-Host '    Logs       : docker compose -f compose.local.yml logs -f app'
