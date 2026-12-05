#!/usr/bin/env bash
# Real native Back, migrations, ACL, routing and HTTP; disposable workspace only.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../../.." && pwd -P)"
[[ $# == 4 || $# == 5 || $# == 6 ]] || exit 1
back="$(cd "$1" && pwd -P)"
auth="$(cd "$2" && pwd -P)"
users="$(cd "$3" && pwd -P)"
settings="$(cd "$4" && pwd -P)"
users_before=""
if [[ $# -ge 5 ]]; then users_before="$(cd "$5" && pwd -P)"; fi
brevo=""
if [[ $# == 6 ]]; then brevo="$(cd "$6" && pwd -P)"; fi
users_initial="${users_before:-$users}"
workspace="$(mktemp -d)"
target="$workspace/backend"
server_pid=''
cleanup() {
    if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; fi
    rm -rf -- "$workspace"
}
trap cleanup EXIT
mkdir -p "$target" "$workspace/.symsvel" "$workspace/sources"
git -C "$back" archive HEAD | tar -x -C "$target"
rm -f "$target/composer.lock"
entries=("mails:$root" "auth:$auth" "users:$users_initial" "settings:$settings")
slugs=(mails auth users settings)
if [[ -n "$brevo" ]]; then entries+=("brevo:$brevo"); slugs+=(brevo); fi
for entry in "${entries[@]}"; do
    slug="${entry%%:*}"; source="${entry#*:}"
    mkdir "$workspace/sources/$slug"
    git -C "$source" archive HEAD | tar -x -C "$workspace/sources/$slug"
    echo "$slug $(git -C "$source" rev-parse HEAD)"
done
php "$back/tests/Fixtures/Composer/prepare-native-dev-resolution.php" "$target" --prepare all
php "$root/back/tests/Fixtures/Assembly/prepare.php" "$target" "$workspace/sources" "${users_before:+upgrade}"
composer --working-dir="$target" update --no-install --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
php "$back/tests/Fixtures/Composer/prepare-native-dev-resolution.php" "$target" --verify all
composer --working-dir="$target" audit --locked
composer --working-dir="$target" install --no-scripts --no-interaction --no-progress --prefer-dist
for slug in "${slugs[@]}"; do
    if [[ "$slug" == users && -n "$users_before" ]]; then
        test ! -L "$target/vendor/symsvel-framework/module-users"
        cmp "$target/vendor/symsvel-framework/module-users/composer.json" "$workspace/sources/users/composer.json"
    else
        test -L "$target/vendor/symsvel-framework/module-$slug"
        test "$(realpath "$target/vendor/symsvel-framework/module-$slug")" = "$workspace/sources/$slug"
    fi
done
cd "$target"
if [[ -n "$users_before" ]]; then
    # In this Flex-disabled fixture, publish the exact Users route recipe for
    # the mirrored package. Tooling must not take ownership of this import.
    php -r '$p="vendor/symsvel-framework/module-users/recipe/recipe.json"; $r=json_decode(file_get_contents($p),true,32,JSON_THROW_ON_ERROR); $lines=$r["manifests"]["symsvel-framework/module-users"]["files"]["config/routes/users.yaml"]["contents"]; $s=str_replace("@UsersBundle/src/Controller/","../../vendor/symsvel-framework/module-users/back/src/Controller/",implode("\n",$lines)); file_put_contents("config/routes/users.yaml",$s."\n");'
fi
php scripts/symsvel-module-precache.php
php "$back/tests/Fixtures/Deployment/activate-maintenance-assembly.php" "$target"
if [[ -n "$brevo" ]]; then
    php -r 'require "vendor/autoload.php"; $bundles=require ".symsvel/bundles.php"; if (!in_array(\SymSvel\Module\Brevo\BrevoBundle::class,$bundles,true)) exit(1);'
fi
cp "$root/back/tests/Fixtures/Assembly/QualificationMailProvider.php" src/QualificationMailProvider.php
cat >> config/services.yaml <<'YAML'

    App\QualificationMailProvider:
        tags: ['symsvel.mails.template_provider', 'symsvel.mails.app_template_access_provider']
YAML
mkdir -p templates/qualification var
printf '%s\n' 'Qualification subject' > templates/qualification/subject.twig
printf '%s\n' '<p>Qualification body</p>' > templates/qualification/body.html.twig
printf '%s\n' 'Qualification body' > templates/qualification/body.txt.twig
cat > .env.local <<'ENV'
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=symsvel-mails-qualification-only
DATABASE_URL="sqlite:///%kernel.project_dir%/var/qualification.sqlite"
SYMSVEL_BACK_ORIGIN="http://127.0.0.1:18766"
SYMSVEL_BO_ORIGIN="https://bo.qualification.test"
SYMSVEL_APP_ORIGIN="https://app.qualification.test"
SYMSVEL_FRONT_ORIGIN="https://front.qualification.test"
SYMSVEL_CORS_ALLOW_ORIGIN='^https://(bo|app|front)\.qualification\.test$'
ENV
# The new mandatory Documents module needs its actual qualified storage
# configuration even when this test exercises another native module.
php -r 'require "vendor/autoload.php"; $env = (new \SymSvel\Tooling\Installation\DocumentStorageProvisioner())->prepareEnvironment(getcwd(), "", true); foreach ($env as $key => $value) { echo $key."=".json_encode($value, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL; }' >> .env.local
# A single fixture key must survive both kernel environments: .env.dev can
# override .env.local under Symfony Dotenv precedence.
export APP_ENV=prod APP_DEBUG=0 APP_SECRET=symsvel-mails-qualification-only
export DATABASE_URL="sqlite:///$target/var/qualification.sqlite"
if [[ -n "$users_before" ]]; then
    # The native transaction checkpoint reads a concrete URL from .env.local.
    printf '\nDATABASE_URL="%s"\n' "$DATABASE_URL" >> .env.local
    sed -i '\|^DATABASE_URL="sqlite:///%kernel.project_dir%/var/qualification.sqlite"$|d' .env.local
fi
printf '{"schema":1,"status":"running"}\n' > ../.symsvel/setup.json
php bin/console lint:container --env=prod --no-interaction
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20000000000000' --up --no-interaction
php bin/console symsvel:module:migrations:compile --source=composer --workspace="$workspace" --execute --setup-initial --no-interaction
php bin/console symsvel:settings:sync --no-interaction
printf '{"schema":1,"status":"database_ready"}\n' > ../.symsvel/setup.json
printf '%s' '{"email":"dev@qualification.test","password":"Qualification-Only-2026!","language":"en"}' | php bin/console symsvel:admins:bootstrap:stdin --no-interaction
php bin/console symsvel:admins:bootstrap:verify --no-interaction
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
if [[ -n "$users_before" ]]; then
    command -v sqlite3
    php "$root/back/tests/Fixtures/Assembly/check-upgrade.php" "$target" before
    # Swap only the isolated source archive. The installed old package remains
    # a real Composer mirror until the native transaction replaces it.
    rm -rf -- "$workspace/sources/users"
    mkdir "$workspace/sources/users"
    git -C "$users" archive HEAD | tar -x -C "$workspace/sources/users"
    echo "Users upgrade target $(git -C "$users" rev-parse HEAD)"
    # A local update is a development operation, not production delivery.
    # Align both Dotenv and inherited subprocess environment for the fixture.
    sed -i 's/^APP_ENV=prod$/APP_ENV=dev/' .env.local
    (
        export APP_ENV=dev
        php scripts/symsvel-composer-transaction.php update --no-interaction --prefer-dist --no-progress
    )
    sed -i 's/^APP_ENV=dev$/APP_ENV=prod/' .env.local
    cmp vendor/symsvel-framework/module-users/composer.json "$workspace/sources/users/composer.json"
    cmp vendor/symsvel-framework/module-users/back/src/Controller/UserAvatarController.php "$workspace/sources/users/back/src/Controller/UserAvatarController.php"
    php "$root/back/tests/Fixtures/Assembly/check-upgrade.php" "$target" after
fi
php bin/console cache:clear --env=prod --no-interaction
php -S 127.0.0.1:18766 -t public public/index.php > "$workspace/http.log" 2>&1 &
server_pid=$!
for attempt in $(seq 1 30); do
    if curl --silent --output /dev/null http://127.0.0.1:18766/api/health; then break; fi
    sleep 1
done
if ! php "$root/back/tests/Fixtures/Assembly/check.php" "$target"; then
    tail -n 100 "$workspace/http.log" >&2
    exit 1
fi
# Reuse the same isolated database and real bundle map under the dev kernel.
if [[ -n "$brevo" ]]; then
    kill "$server_pid"
    wait "$server_pid" 2>/dev/null || true
    server_pid=''
    sed -i 's/^APP_ENV=prod$/APP_ENV=dev/' .env.local
    export APP_ENV=dev APP_DEBUG=0
    php bin/console cache:clear --env=dev --no-interaction
    php -S 127.0.0.1:18766 -t public public/index.php > "$workspace/http-dev.log" 2>&1 &
    server_pid=$!
    for attempt in $(seq 1 30); do
        if curl --silent --output /dev/null http://127.0.0.1:18766/api/health; then break; fi
        sleep 1
    done
    if ! php "$root/back/tests/Fixtures/Assembly/check.php" "$target" dev; then
        tail -n 100 "$workspace/http-dev.log" >&2
        # The dev Monolog handler writes to a file, unlike prod stderr.
        # This workspace contains only synthetic accounts and credentials.
        # Report error/critical records without dumping request bodies or SQL debug traces.
        if [[ -f "$target/var/log/dev.log" ]]; then
            echo "Symfony dev error records:" >&2
            grep -E '\.(ERROR|CRITICAL|ALERT|EMERGENCY):' "$target/var/log/dev.log" | tail -n 30 >&2 || true
        fi
        exit 1
    fi
fi
