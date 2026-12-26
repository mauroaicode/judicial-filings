#!/usr/bin/env bash

set -euo pipefail
trap 'echo "❌ Error en la línea $LINENO" >&2; exit 1' ERR

# ==============================================================================
# Exporta la base de datos de producción de NotiJudicial vía SSH (comprimida al
# vuelo) y opcionalmente limpia e importa directamente en MySQL local (Homebrew).
#
# Uso:
#   ./scripts/sync-prod-db.sh                  # Solo descarga el dump .sql.gz
#   ./scripts/sync-prod-db.sh --import         # Descarga, limpia 'notijudicial' e importa
#   ./scripts/sync-prod-db.sh --import --yes   # Igual sin pedir confirmación
#   ./scripts/sync-prod-db.sh --import --from-file backups/archivo.sql.gz
# ==============================================================================

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

# --- Configuración SSH / Producción (sobreescribible por variables de entorno) ---
SSH_KEY="${PROD_SSH_KEY:-$HOME/Documents/LLAVES-SERVIDOR/RamaJudicial/id_rsa}"
SSH_HOST="${PROD_SSH_HOST:-forge@5.161.197.97}"
REMOTE_APP_DIR="${PROD_APP_DIR:-/home/forge/backend.notijudicial.com/current}"

# --- Configuración MySQL Local (Homebrew) ---
LOCAL_MYSQL_BIN="${LOCAL_MYSQL_BIN:-/opt/homebrew/bin/mysql}"
if [[ ! -x "$LOCAL_MYSQL_BIN" ]]; then
  LOCAL_MYSQL_BIN="$(command -v mysql || true)"
fi

LOCAL_DB_HOST="${LOCAL_DB_HOST:-127.0.0.1}"
LOCAL_DB_PORT="${LOCAL_DB_PORT:-3306}"
LOCAL_DB_NAME="${LOCAL_DB_NAME:-notijudicial}"
LOCAL_DB_USER="${LOCAL_DB_USER:-root}"
LOCAL_DB_PASS="${LOCAL_DB_PASS:-}"

OUTPUT_DIR="${OUTPUT_DIR:-$PROJECT_DIR/backups}"

# --- Flags ---
DO_IMPORT=false
ASSUME_YES=false
KEEP_FILE=true
FROM_FILE=""

usage() {
  cat <<EOF
Uso: $(basename "$0") [opciones]

Opciones:
  -i, --import              Limpia la BD local ($LOCAL_DB_NAME) e importa el dump
  -y, --yes                 No pedir confirmación antes de borrar la BD local
      --from-file <ruta>    Importa un .sql.gz ya descargado (omite descarga SSH)
      --delete-after        Elimina el archivo .sql.gz tras importar correctamente
      --db <nombre>         Nombre de la BD local destino (default: $LOCAL_DB_NAME)
  -h, --help                Muestra esta ayuda

Ejemplos:
  ./scripts/sync-prod-db.sh
  ./scripts/sync-prod-db.sh --import
  ./scripts/sync-prod-db.sh --import --yes
  ./scripts/sync-prod-db.sh --import --from-file backups/notijudicial_prod_20261224_120000.sql.gz
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    -i|--import)
      DO_IMPORT=true
      shift
      ;;
    -y|--yes)
      ASSUME_YES=true
      shift
      ;;
    --from-file)
      [[ $# -lt 2 ]] && { echo "❌ --from-file requiere una ruta." >&2; exit 1; }
      FROM_FILE="$2"
      shift 2
      ;;
    --delete-after)
      KEEP_FILE=false
      shift
      ;;
    --db)
      [[ $# -lt 2 ]] && { echo "❌ --db requiere un nombre de base de datos." >&2; exit 1; }
      LOCAL_DB_NAME="$2"
      shift 2
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      echo "❌ Opción desconocida: $1" >&2
      usage
      exit 1
      ;;
  esac
done

# ------------------------------------------------------------------------------
# 1. Obtener o validar el dump
# ------------------------------------------------------------------------------
if [[ -n "$FROM_FILE" ]]; then
  if [[ ! -f "$FROM_FILE" ]]; then
    echo "❌ Archivo no encontrado: $FROM_FILE" >&2
    exit 1
  fi
  DUMP_FILE="$FROM_FILE"
  echo "📦 Usando dump existente: $DUMP_FILE"
else
  if [[ ! -f "$SSH_KEY" ]]; then
    echo "❌ No se encontró la llave SSH en: $SSH_KEY" >&2
    echo "   Puedes definirla con PROD_SSH_KEY=/ruta/a/id_rsa" >&2
    exit 1
  fi

  mkdir -p "$OUTPUT_DIR"
  TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
  DUMP_FILE="$OUTPUT_DIR/${LOCAL_DB_NAME}_prod_${TIMESTAMP}.sql.gz"
  TMP_FILE="${DUMP_FILE}.part"

  echo "🔌 Conectando a producción ($SSH_HOST) y generando dump comprimido al vuelo..."
  echo "   Destino: $DUMP_FILE"

  # Lee las credenciales desde el .env remoto y hace streaming gzip -> local
  # sin dejar archivos temporales en el servidor de producción.
  ssh -i "$SSH_KEY" -o BatchMode=yes -o ConnectTimeout=15 "$SSH_HOST" \
    "REMOTE_APP_DIR='$REMOTE_APP_DIR' bash -se" <<'REMOTE_EOF' > "$TMP_FILE"
set -euo pipefail

ENV_FILE="$REMOTE_APP_DIR/.env"
if [[ ! -f "$ENV_FILE" ]]; then
  echo "❌ No se encontró $ENV_FILE en el servidor." >&2
  exit 1
fi

read_env() {
  local key="$1"
  local line
  line="$(grep -E "^${key}=" "$ENV_FILE" | tail -n 1 | cut -d '=' -f 2- || true)"
  line="${line%\"}"
  line="${line#\"}"
  line="${line%\'}"
  line="${line#\'}"
  printf '%s' "$line"
}

DB_HOST="$(read_env DB_HOST)"
DB_PORT="$(read_env DB_PORT)"
DB_DATABASE="$(read_env DB_DATABASE)"
DB_USERNAME="$(read_env DB_USERNAME)"
DB_PASSWORD="$(read_env DB_PASSWORD)"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"

MYSQL_PWD="$DB_PASSWORD" mysqldump \
  --single-transaction \
  --quick \
  --set-gtid-purged=OFF \
  --no-tablespaces \
  --routines \
  --triggers \
  --add-drop-table \
  --disable-keys \
  --extended-insert \
  --default-character-set=utf8mb4 \
  -h "$DB_HOST" \
  -P "$DB_PORT" \
  -u "$DB_USERNAME" \
  "$DB_DATABASE" | gzip -c
REMOTE_EOF

  # Validar que el .gz descargado no esté vacío ni corrupto
  if [[ ! -s "$TMP_FILE" ]] || ! gzip -t "$TMP_FILE" 2>/dev/null; then
    rm -f "$TMP_FILE"
    echo "❌ El dump descargado está vacío o corrupto." >&2
    exit 1
  fi

  mv "$TMP_FILE" "$DUMP_FILE"
  DUMP_SIZE="$(du -h "$DUMP_FILE" | awk '{print $1}')"
  echo "✅ Dump listo: $DUMP_FILE ($DUMP_SIZE)"
fi

# ------------------------------------------------------------------------------
# 2. Importar en MySQL local (solo si se pasó --import)
# ------------------------------------------------------------------------------
if [[ "$DO_IMPORT" != true ]]; then
  echo ""
  echo "💡 Para limpiar e importar en tu MySQL local ejecuta:"
  echo "   ./scripts/sync-prod-db.sh --import --from-file \"$DUMP_FILE\""
  exit 0
fi

if [[ -z "$LOCAL_MYSQL_BIN" || ! -x "$LOCAL_MYSQL_BIN" ]]; then
  echo "❌ No se encontró el cliente 'mysql' de Homebrew." >&2
  exit 1
fi

if [[ "$ASSUME_YES" != true ]]; then
  echo ""
  echo "⚠️  Se va a ELIMINAR y RECREAR la base de datos local '$LOCAL_DB_NAME' en $LOCAL_DB_HOST:$LOCAL_DB_PORT"
  read -r -p "¿Deseas continuar? [y/N]: " CONFIRM
  if [[ ! "$CONFIRM" =~ ^[YySs]$ ]]; then
    echo "🚫 Importación cancelada. El dump quedó guardado en: $DUMP_FILE"
    exit 0
  fi
fi

MYSQL_ARGS=(
  -h "$LOCAL_DB_HOST"
  -P "$LOCAL_DB_PORT"
  -u "$LOCAL_DB_USER"
)

echo "🧹 Limpiando y recreando base de datos local '$LOCAL_DB_NAME'..."
MYSQL_PWD="$LOCAL_DB_PASS" "$LOCAL_MYSQL_BIN" "${MYSQL_ARGS[@]}" -e \
  "DROP DATABASE IF EXISTS \`${LOCAL_DB_NAME}\`; CREATE DATABASE \`${LOCAL_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "📥 Importando $DUMP_FILE en '$LOCAL_DB_NAME'..."
gunzip -c "$DUMP_FILE" | MYSQL_PWD="$LOCAL_DB_PASS" "$LOCAL_MYSQL_BIN" "${MYSQL_ARGS[@]}" "$LOCAL_DB_NAME"

echo "✅ Base de datos local '$LOCAL_DB_NAME' actualizada correctamente."

if [[ "$KEEP_FILE" != true && -z "$FROM_FILE" ]]; then
  rm -f "$DUMP_FILE"
  echo "🗑️  Archivo temporal eliminado: $DUMP_FILE"
fi
