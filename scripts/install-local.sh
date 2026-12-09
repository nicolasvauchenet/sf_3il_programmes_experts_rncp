#!/usr/bin/env bash
#
# Installation locale de Programmes Experts RNCP sur Mac, avec Docker Desktop.
# Documentation : documentation/installation-locale-mac.md
#
# Usage (depuis n'importe quel dossier, dans Terminal - zsh ou bash) :
#   ./scripts/install-local.sh [--port 8080] [--import-referentiels] [--create-admin]
#
# Le script peut être relancé autant de fois que nécessaire : il met à jour
# l'image, applique les migrations et conserve les données de ./data.

set -euo pipefail

PORT="${REFRNCP_PORT:-8080}"
IMPORT_REFERENTIELS=0
CREATE_ADMIN=0

usage() {
    cat <<'EOF'
Usage : ./scripts/install-local.sh [options]

Options :
  --port <numéro>          Port local du site (défaut : 8080)
  --import-referentiels    Importe les dossiers de data/referentiels/ en base
  --create-admin           Crée ou met à jour un compte administrateur
  -h, --help               Affiche cette aide
EOF
}

while [ $# -gt 0 ]; do
    case "$1" in
        --port)
            [ $# -ge 2 ] || { echo "L'option --port attend un numéro." >&2; exit 1; }
            PORT="$2"; shift 2 ;;
        --port=*) PORT="${1#*=}"; shift ;;
        --import-referentiels) IMPORT_REFERENTIELS=1; shift ;;
        --create-admin) CREATE_ADMIN=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Option inconnue : $1" >&2; usage >&2; exit 1 ;;
    esac
done

case "$PORT" in
    ''|*[!0-9]*) echo "Port invalide : $PORT" >&2; exit 1 ;;
esac

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }
ok()   { printf '\033[0;32m    %s\033[0m\n' "$1"; }
warn() { printf '\033[0;33m    %s\033[0m\n' "$1"; }
fail() { printf '\033[0;31mErreur : %s\033[0m\n' "$1" >&2; exit 1; }

# Se placer à la racine du projet (le dossier parent de scripts/).
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
cd "$PROJECT_DIR"

ENV_FILE=".env.docker.local"
DB_FILE="data/sf_3il_programmes_experts_rncp.db"
export REFRNCP_PORT="$PORT"

dc() { docker compose -f compose.local.yml "$@"; }

# Rétablit l'affichage du terminal si le script est interrompu pendant la saisie du mot de passe.
trap 'stty echo 2>/dev/null || true' EXIT

# ---------------------------------------------------------------------------
step "Vérification de Docker"

command -v docker >/dev/null 2>&1 \
    || fail "Docker n'est pas installé. Installez Docker Desktop : https://www.docker.com/products/docker-desktop/"

if ! docker info >/dev/null 2>&1; then
    warn "Docker Desktop n'est pas démarré, lancement en cours..."
    open -a Docker >/dev/null 2>&1 || true
    for _ in $(seq 1 60); do
        docker info >/dev/null 2>&1 && break
        sleep 2
    done
    docker info >/dev/null 2>&1 || fail "Docker Desktop ne répond pas. Démarrez-le, puis relancez le script."
fi

docker compose version >/dev/null 2>&1 \
    || fail "La commande 'docker compose' est introuvable. Mettez à jour Docker Desktop."
ok "Docker est prêt ($(docker compose version --short))."

# ---------------------------------------------------------------------------
step "Vérification du port $PORT"

RUNNING="$(docker ps --filter name=^refrncp_local$ --format '{{.Names}}')"
if [ -z "$RUNNING" ] && lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
    fail "Le port $PORT est déjà utilisé. Relancez avec un autre port, par exemple : --port 8081"
fi
ok "Port $PORT disponible."

# ---------------------------------------------------------------------------
step "Configuration locale ($ENV_FILE)"

if [ ! -f "$ENV_FILE" ]; then
    SECRET="$(openssl rand -hex 16 2>/dev/null || LC_ALL=C tr -dc 'a-f0-9' </dev/urandom | head -c 32)"
    cat >"$ENV_FILE" <<EOF
APP_ENV=prod
APP_SECRET=$SECRET
DEFAULT_URI=http://localhost:$PORT
DATABASE_URL="sqlite:////app/data/sf_3il_programmes_experts_rncp.db"
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0
MAILER_DSN=null://null
EOF
    ok "Fichier $ENV_FILE créé."
else
    # Met à jour DEFAULT_URI si le port a changé (sans sed -i, différent sur macOS).
    TMP_FILE="$(mktemp)"
    grep -v '^DEFAULT_URI=' "$ENV_FILE" >"$TMP_FILE" || true
    echo "DEFAULT_URI=http://localhost:$PORT" >>"$TMP_FILE"
    mv "$TMP_FILE" "$ENV_FILE"
    ok "Fichier $ENV_FILE existant conservé."
fi

# ---------------------------------------------------------------------------
step "Dossiers persistants et sauvegarde de la base"

mkdir -p data/referentiels data/documents var/backups/sqlite
if [ -f "$DB_FILE" ]; then
    BACKUP="var/backups/sqlite/pre-install-$(date +%Y%m%d%H%M%S).db"
    cp "$DB_FILE" "$BACKUP"
    ok "Base sauvegardée dans $BACKUP"
else
    ok "Aucune base existante : elle sera créée par les migrations."
fi

# ---------------------------------------------------------------------------
step "Construction de l'image (quelques minutes la première fois)"

dc build --pull app
ok "Image construite."

# ---------------------------------------------------------------------------
step "Migrations de la base de données"

dc stop app >/dev/null 2>&1 || true
dc run --rm app php bin/console doctrine:migrations:migrate --no-interaction --env=prod
ok "Migrations appliquées."

# ---------------------------------------------------------------------------
step "Démarrage du site"

dc up -d app
dc exec -T app php bin/console cache:clear --env=prod >/dev/null 2>&1

URL="http://localhost:$PORT"
for _ in $(seq 1 30); do
    if curl -fsS -o /dev/null "$URL/connexion"; then break; fi
    sleep 2
done
curl -fsS -o /dev/null "$URL/connexion" || fail "Le site ne répond pas sur $URL. Consultez les logs : docker compose -f compose.local.yml logs app"
ok "Le site répond sur $URL"

# ---------------------------------------------------------------------------
if [ "$IMPORT_REFERENTIELS" -eq 1 ]; then
    step "Import des référentiels depuis data/referentiels/"
    FOUND=0
    for DIR in data/referentiels/*/; do
        [ -f "${DIR}structure.json" ] || continue
        FOUND=1
        NAME="$(basename "$DIR")"
        echo "    - $NAME"
        dc exec -T app php bin/console app:framework:import "data/referentiels/$NAME" --env=prod
    done
    [ "$FOUND" -eq 1 ] && ok "Import terminé." \
        || warn "Aucun dossier avec un structure.json dans data/referentiels/ : rien à importer."
fi

# ---------------------------------------------------------------------------
ADMIN_COUNT="$(dc exec -T app php docker/local/create-admin.php --count 2>/dev/null || echo 0)"

if [ "$CREATE_ADMIN" -eq 0 ] && [ "$ADMIN_COUNT" = "0" ] && [ -t 0 ]; then
    echo
    printf "Aucun compte administrateur n'existe. Voulez-vous en créer un maintenant ? [O/n] "
    read -r ANSWER
    case "$ANSWER" in [nN]*) ;; *) CREATE_ADMIN=1 ;; esac
fi

if [ "$CREATE_ADMIN" -eq 1 ]; then
    step "Compte administrateur"
    printf "    E-mail : "; read -r ADMIN_EMAIL
    printf "    Nom complet : "; read -r ADMIN_NAME
    printf "    Mot de passe (8 caractères minimum) : "; stty -echo; read -r ADMIN_PASSWORD; stty echo; echo
    export ADMIN_EMAIL ADMIN_NAME ADMIN_PASSWORD
    dc exec -T -e ADMIN_EMAIL -e ADMIN_NAME -e ADMIN_PASSWORD app php docker/local/create-admin.php \n        || warn "Le compte n'a pas été créé. Relancez avec --create-admin."
    unset ADMIN_PASSWORD
fi

# ---------------------------------------------------------------------------
step "Installation terminée"
cat <<EOF
    Site       : $URL
    Connexion  : $URL/connexion
    Données    : $PROJECT_DIR/data

    Arrêter    : docker compose -f compose.local.yml stop
    Relancer   : docker compose -f compose.local.yml start
    Logs       : docker compose -f compose.local.yml logs -f app
EOF
