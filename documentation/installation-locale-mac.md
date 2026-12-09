# Installation locale sur Mac (Docker)

Cette procédure installe l'application sur un Mac, dans Docker, avec la même image que la production. Vous n'avez pas besoin d'installer PHP, Composer ou Symfony sur le Mac.

Le script `scripts/install-local.sh` automatise toutes les étapes. Les commandes manuelles sont décrites plus bas, au cas où.

## Ce qui est installé

- un container `refrncp_local`, construit depuis `docker/Dockerfile` (FrankenPHP, PHP 8.4) ;
- le site, servi sur `http://localhost:8080` (le port peut être changé) ;
- une base SQLite dans `data/sf_3il_programmes_experts_rncp.db`, sur le disque du Mac.

La configuration locale utilise `compose.local.yml` et `.env.docker.local`. Elle n'utilise pas `compose.yml` ni `.env.docker.prod`, qui servent à la production. L'installation locale n'expose pas les ports 80 et 443 et n'a pas besoin de certificats.

## Pré-requis

- macOS récent, sur processeur Apple (M1 et suivants) ou Intel ;
- [Docker Desktop pour Mac](https://www.docker.com/products/docker-desktop/), dans la version correspondant à votre processeur ;
- Git (proposé automatiquement par macOS au premier `git`, via les outils de ligne de commande Xcode) ;
- environ 2 Go d'espace disque libre pour l'image.

Après l'installation de Docker Desktop, lancez-le une première fois et acceptez ses conditions d'utilisation. Le script le démarre ensuite tout seul s'il est fermé.

Le Terminal de macOS utilise zsh par défaut. Le script est écrit en bash, présent sur tous les Mac : vous le lancez depuis zsh sans rien installer.

## Récupérer le projet

Dans le Terminal :

```bash
git clone <url-du-depot> sf_3il_programmes_experts_rncp
cd sf_3il_programmes_experts_rncp
```

## Lancer l'installation

```bash
bash scripts/install-local.sh
```

Le script :

1. vérifie que Docker est installé et démarré, et le démarre si besoin ;
2. vérifie que le port choisi est libre ;
3. crée `.env.docker.local` avec un `APP_SECRET` aléatoire, s'il n'existe pas ;
4. crée les dossiers `data/referentiels`, `data/documents` et `var/backups/sqlite` ;
5. sauvegarde la base existante dans `var/backups/sqlite/` ;
6. construit l'image Docker (quelques minutes la première fois) ;
7. applique les migrations Doctrine ;
8. démarre le site et attend qu'il réponde ;
9. propose de créer un compte administrateur s'il n'en existe aucun.

À la fin, ouvrez `http://localhost:8080/connexion`.

### Options

| Option | Effet |
|---|---|
| `--port 8081` | Sert le site sur un autre port (8080 par défaut). |
| `--import-referentiels` | Importe en base chaque dossier de `data/referentiels/` qui contient un `structure.json`. |
| `--create-admin` | Crée un compte administrateur, ou passe un compte existant administrateur et change son mot de passe. |
| `--help` | Affiche l'aide. |

Exemple :

```bash
bash scripts/install-local.sh --port 8081 --import-referentiels --create-admin
```

## Importer les référentiels

Vous avez deux possibilités :

- **depuis l'administration du site**, comme en production : connectez-vous avec un compte administrateur, puis allez dans Administration → Référentiels ;
- **depuis le script** : décompressez les archives JSON dans `data/referentiels/`, puis relancez le script avec `--import-referentiels`.

Structure attendue pour la seconde méthode :

```text
data/referentiels/
  eadl_2026-2027/
    structure.json
    modules/
    ...
  eris_2026-2027/
    structure.json
    ...
```

Pour décompresser une archive au bon endroit :

```bash
unzip ~/Downloads/eadl_2026-2027.zip -d data/referentiels/
```

## Compte administrateur

L'inscription sur `/inscription` crée un compte en attente de validation par un administrateur. Sur une base vide, il faut donc créer le premier administrateur avec le script. Il vous demande l'e-mail, le nom complet et le mot de passe (8 caractères minimum). Le mot de passe n'est pas affiché à la saisie.

## Mettre à jour l'installation

Après un `git pull`, relancez simplement le script :

```bash
git pull
bash scripts/install-local.sh
```

Comme en production, le code est copié dans l'image au moment du build. Un `git pull` seul ne change donc pas le site qui tourne : il faut reconstruire l'image, ce que fait le script.

## Commandes utiles

Toutes ces commandes se lancent depuis le dossier du projet.

```bash
docker compose -f compose.local.yml stop            # arrêter le site
docker compose -f compose.local.yml start           # le relancer
docker compose -f compose.local.yml logs -f app     # suivre les logs
docker compose -f compose.local.yml exec app php bin/console doctrine:migrations:status --env=prod
```

Pour supprimer le container et l'image, en conservant les données de `data/` :

```bash
docker compose -f compose.local.yml down --rmi local
```

## Installation manuelle (sans le script)

```bash
mkdir -p data/referentiels data/documents var/backups/sqlite
cat > .env.docker.local <<EOF
APP_ENV=prod
APP_SECRET=$(openssl rand -hex 16)
DEFAULT_URI=http://localhost:8080
DATABASE_URL="sqlite:////app/data/sf_3il_programmes_experts_rncp.db"
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0
MAILER_DSN=null://null
EOF
docker compose -f compose.local.yml build --pull app
docker compose -f compose.local.yml run --rm app php bin/console doctrine:migrations:migrate --no-interaction --env=prod
docker compose -f compose.local.yml up -d app
```

## Dépannage

**« Permission denied » en lançant `./scripts/install-local.sh`** : le fichier a perdu son droit d'exécution. Lancez-le avec `bash scripts/install-local.sh`, ou rendez-le exécutable avec `chmod +x scripts/install-local.sh`.

**« bad interpreter » ou erreurs `$'\r'`** : le script a des fins de ligne Windows, ce qui arrive s'il a été copié depuis un PC. Récupérez-le avec Git sur le Mac (le fichier `.gitattributes` impose des fins de ligne Unix), ou corrigez-le avec `sed -i '' 's/\r$//' scripts/install-local.sh`.

**« Le port 8080 est déjà utilisé »** : un autre logiciel écoute sur ce port. Relancez avec `--port 8081`. Pour savoir lequel : `lsof -nP -iTCP:8080 -sTCP:LISTEN`.

**« Docker Desktop ne répond pas »** : ouvrez Docker Desktop depuis le dossier Applications, attendez que l'icône de la barre des menus indique *Engine running*, puis relancez le script.

**Le site affiche une erreur 500** : consultez les logs avec `docker compose -f compose.local.yml logs app`.

**Revenir à la base d'avant** : arrêtez le container, puis copiez la sauvegarde voulue de `var/backups/sqlite/` vers `data/sf_3il_programmes_experts_rncp.db`.
