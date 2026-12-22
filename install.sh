#!/usr/bin/env bash
# Pterodactyl Roles: install or remove the staff roles add-on on a Pterodactyl panel.
#
#   ./install.sh [--panel DIR]                install (default panel: /var/www/pterodactyl)
#   ./install.sh [--panel DIR] --uninstall    remove it, drop its tables, restore the patched files
#
# What it changes in the panel:
#   - adds the files under src/ (listed in DIR/.roles-addon/files.txt)
#   - config/app.php: registers Pterodactyl\Roles\RolesServiceProvider (one line)
#   - app/Http/Requests/Admin/AdminFormRequest.php: admin forms accept staff (one line)
#   - runs the migration (tables staff_roles, column users.staff_role_id) and clears caches
# Originals of the two patched files are kept in DIR/.roles-addon/backup. No frontend build.
set -euo pipefail

PANEL=/var/www/pterodactyl
ACTION=install
while [ $# -gt 0 ]; do
    case "$1" in
        --panel) PANEL=${2:?--panel needs a directory}; shift 2 ;;
        --uninstall) ACTION=uninstall; shift ;;
        -h|--help) sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "install.sh: unknown option '$1' (see --help)" >&2; exit 2 ;;
    esac
done

SRC=$(cd "$(dirname "$0")" && pwd)/src
STATE=$PANEL/.roles-addon
APP=config/app.php
FORM=app/Http/Requests/Admin/AdminFormRequest.php
MIGRATION=database/migrations/2026_12_06_000000_create_staff_roles.php
MARK='// pterodactyl-roles'
PROVIDER_ANCHOR='        Pterodactyl\Providers\ViewComposerServiceProvider::class,'
FORM_LINE='        return (bool) $this->user()->root_admin;'

die() { echo "install.sh: $*" >&2; exit 1; }
say() { echo "install.sh: $*"; }
# ARTISAN overrides how artisan runs (the test rig runs it inside a container).
ART=${ARTISAN:-php artisan}
art() { (cd "$PANEL" && $ART "$@"); }

[ -f "$PANEL/artisan" ] && [ -f "$PANEL/$APP" ] && [ -f "$PANEL/$FORM" ] \
    || die "$PANEL does not look like a Pterodactyl panel (need artisan, $APP and $FORM); use --panel DIR"

added_files() { (cd "$SRC" && find . -type f | sed 's|^\./||' | sort); }

install() {
    [ -d "$STATE" ] && die "already installed (found $STATE); run --uninstall first to reinstall (also after a panel update)"
    [ -n "${ARTISAN:-}" ] || command -v php >/dev/null 2>&1 || die "php not found"

    local f
    while read -r f; do
        [ -e "$PANEL/$f" ] && die "$f already exists in the panel; refusing to overwrite it"
    done < <(added_files)
    grep -q "$MARK" "$PANEL/$APP" "$PANEL/$FORM" && die "the panel already has $MARK lines; restore those files first"
    grep -qxF "$PROVIDER_ANCHOR" "$PANEL/$APP" \
        || die "could not find ViewComposerServiceProvider in $APP (modified panel?); see README 'Manual install'"
    [ "$(grep -cxF "$FORM_LINE" "$PANEL/$FORM")" = 1 ] \
        || die "$FORM does not look stock (modified panel?); see README 'Manual install'"

    mkdir -p "$STATE/backup/$(dirname "$APP")" "$STATE/backup/$(dirname "$FORM")"
    cp -p "$PANEL/$APP" "$STATE/backup/$APP"
    cp -p "$PANEL/$FORM" "$STATE/backup/$FORM"
    added_files > "$STATE/files.txt"

    while read -r f; do
        mkdir -p "$PANEL/$(dirname "$f")"
        cp "$SRC/$f" "$PANEL/$f"
    done < "$STATE/files.txt"

    # Strings go through ENVIRON: awk -v would eat the backslashes in the class names.
    ANCHOR=$PROVIDER_ANCHOR MARK=$MARK awk '
        { print }
        $0 == ENVIRON["ANCHOR"] { print "        Pterodactyl\\Roles\\RolesServiceProvider::class, " ENVIRON["MARK"] }
    ' "$STATE/backup/$APP" > "$PANEL/$APP"
    LINE=$FORM_LINE MARK=$MARK awk '
        $0 == ENVIRON["LINE"] { print "        return \\Pterodactyl\\Roles\\Staff::isStaff($this->user()); " ENVIRON["MARK"]; next }
        { print }
    ' "$STATE/backup/$FORM" > "$PANEL/$FORM"
    for f in "$APP" "$FORM"; do
        if [ "$(grep -cF "$MARK" "$PANEL/$f")" != 1 ]; then
            cp -p "$STATE/backup/$APP" "$PANEL/$APP"; cp -p "$STATE/backup/$FORM" "$PANEL/$FORM"
            die "patching $f failed; both files restored, the added files are still listed in $STATE/files.txt"
        fi
    done

    local owner; owner=$(stat -c '%u:%g' "$PANEL")
    if [ "$(id -u)" = 0 ]; then
        while read -r f; do chown "$owner" "$PANEL/$f"; done < "$STATE/files.txt"
    fi

    art migrate --force --path="$MIGRATION" >/dev/null || die "migration failed; run 'php artisan migrate --path=$MIGRATION' in $PANEL to see why"
    art optimize:clear >/dev/null 2>&1 || true
    say "installed. Open Admin -> Roles to rename roles, set their permissions and give them out."
}

# Prints the panel's copy of $1 without our lines. Working on the current file, not the backup,
# keeps what a panel update or another add-on changed in it since the install.
unpatched() {
    LINE=$FORM_LINE MARK=$MARK awk '
        !index($0, ENVIRON["MARK"]) { print; next }
        index($0, "Staff::isStaff") { print ENVIRON["LINE"] }
    ' "$PANEL/$1"
}

# Puts $1 back using the text in $2; the backup itself when nothing else changed, so it is byte for byte.
restore() {
    if [ "$(cat "$2")" = "$(cat "$STATE/backup/$1")" ]; then
        cp -p "$STATE/backup/$1" "$PANEL/$1"
    else
        cat "$2" > "$PANEL/$1"   # keeps the file's owner and mode
        say "$1 changed since the install: removed only the add-on's lines"
    fi
}

uninstall() {
    [ -d "$STATE" ] || die "not installed (no $STATE)"
    local f tmp
    tmp=$(mktemp -d)
    unpatched "$APP" > "$tmp/app"
    unpatched "$FORM" > "$tmp/form"
    if grep -qF 'Pterodactyl\Roles\' "$tmp/app" "$tmp/form"; then
        rm -rf "$tmp"
        die "$APP or $FORM still uses Pterodactyl\\Roles outside the '$MARK' lines; remove that by hand first. Nothing was removed"
    fi
    # Drop our tables while our files are still there. Every staff member loses admin access.
    art migrate:reset --force --path="$MIGRATION" >/dev/null \
        || { rm -rf "$tmp"; die "could not roll back $MIGRATION; nothing was removed"; }
    restore "$APP" "$tmp/app"
    restore "$FORM" "$tmp/form"
    rm -rf "$tmp"
    while read -r f; do
        rm -f "$PANEL/$f"
        local d; d=$(dirname "$f")
        while [ "$d" != . ] && rmdir "$PANEL/$d" 2>/dev/null; do d=$(dirname "$d"); done
    done < "$STATE/files.txt"
    rm -rf "$STATE"
    art optimize:clear >/dev/null 2>&1 || true
    say "removed; $APP and $FORM no longer load the add-on."
}

"$ACTION"
