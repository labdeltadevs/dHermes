#!/usr/bin/env bash

# ===============================================================
# Auto Deploy Script For DHERMES
# ===============================================================

set -e

# ------------------------ Definiciones -------------------------

REPO_DIR="/home/u2499-actzgs2pbre2/www/dhermes.laboratoriosdelta.net"

LOG_DIR="$REPO_DIR/storage/logs"
LOG_FILE="$LOG_DIR/deploy.log"
ERROR_FILE="$LOG_DIR/deploy-error.log"
LOG_MAX_BYTES=$((2 * 1024 * 1024))
LOG_TAIL_LINES=60

mkdir -p "$LOG_DIR"

# Una sola generación anterior: el log nunca crece sin límite.
if [ -f "$LOG_FILE" ] && [ "$(wc -c <"$LOG_FILE" | tr -d ' ')" -gt "$LOG_MAX_BYTES" ]; then
    mv -f "$LOG_FILE" "$LOG_FILE.1"
fi

# ------------------------ Funciones ----------------------------

log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1" | tee -a "$LOG_FILE"
}

# Ejecuta un paso sin volcar su salida al log (Composer escribe el progreso
# línea por línea y eso inflaba deploy.log cientos de MB). Si el paso falla,
# el detalle completo queda en deploy-error.log y solo la cola en deploy.log.
run() {
    local label="$1"
    local started=$SECONDS
    local tmp="$LOG_DIR/.deploy-step.$$.log"
    local status=0

    shift

    log "Iniciando: $label"

    "$@" >"$tmp" 2>&1 || status=$?

    if [ "$status" -eq 0 ]; then
        # La salida corta sí aporta (migraciones, enlaces); la larga no.
        if [ -s "$tmp" ] && [ "$(wc -c <"$tmp" | tr -d ' ')" -le 4096 ]; then
            sed 's/^/    /' "$tmp" >>"$LOG_FILE"
        fi

        log "Finalizado: $label ($((SECONDS - started))s)"
        rm -f "$tmp"
    else
        log "ERROR: $label (código $status)"
        tail -n 2000 "$tmp" >"$ERROR_FILE"
        tail -n "$LOG_TAIL_LINES" "$tmp" | sed 's/^/    /' >>"$LOG_FILE"
        rm -f "$tmp"

        return "$status"
    fi
}

# ------------------------ Inicio -------------------------------

log "============================================================"
log "Inicio de despliegue"

cd "$REPO_DIR"

# ------------------------ Deploy -------------------------------

run "Git Fetch" \
    git fetch origin main

run "Git Reset" \
    git reset --hard origin/main

# La versión de la app (APP_VERSION en .env) es el SHA corto del commit
# desplegado. Debe escribirse ANTES de "Make Cache", porque esa etapa
# congela config() y de lo contrario la UI seguiría mostrando el valor viejo.
run "Update App Version" \
    bash -c 'VER=$(git rev-parse --short HEAD); if grep -q "^APP_VERSION=" .env; then sed -i "s/^APP_VERSION=.*/APP_VERSION=$VER/" .env; else sed -i "\$a APP_VERSION=$VER" .env; fi; echo "Version desplegada: $VER"'

run "Composer Install" \
    composer install --no-dev --optimize-autoloader --no-progress --no-interaction --no-ansi

# run "NPM CI" \
#     npm ci

# Descomentar si aplica
# run "NPM Build" \
#     npm run build

run "Migraciones" \
    php artisan migrate --force

run "Permisos (backfill idempotente)" \
    #php artisan db:seed --class=RolePermissionSeeder --force

# Descomentar si aplica
# run "Seeders" \
#     php artisan db:seed --force

#
#run "Config Cache" \
#    php artisan config:cache
#
#run "Route Cache" \
#    php artisan route:cache
#
#run "View Cache" \
#    php artisan view:cache
#
#run "Event Cache" \
#    php artisan event:cache

run "Clear Cache" \
    php artisan optimize:clear

# optimize:clear no limpia cache_locks: un mutex de schedule pegado detendría
# el worker de la cola hasta 24 horas. queue:restart hace salir limpio a
# cualquier worker vivo antes del nuevo código.
run "Queue Restart" \
    php artisan queue:restart

run "Clear Schedule Mutex" \
    php artisan schedule:clear-cache

run "Storage Patch" \
    php artisan storage:unlink && rm -rf "$REPO_DIR/public/storage" && php artisan storage:link

# La optimización de imágenes subidas (Livewire) requiere GD con soporte WebP.
# Sin esto, ImageOptimizer falla y las imágenes se descartan en el servidor.
run "Check GD + WebP" \
    php -r 'if (!extension_loaded("gd")) { fwrite(STDERR, "Falta la extension GD\n"); exit(1); } if (!function_exists("imagewebp")) { fwrite(STDERR, "GD no tiene soporte WebP\n"); exit(1); }'

run "Permissions" \
    chmod -R 775 "$REPO_DIR/storage" "$REPO_DIR/bootstrap/cache"

run "Make Cache" \
    php artisan optimize

log "Deploy concluido correctamente."
log "============================================================"
echo ""
