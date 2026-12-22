#!/usr/bin/env bash
# install.sh against a fake panel tree: no PHP, database or network needed.
#   tests/install.sh
set -euo pipefail

REPO=$(cd "$(dirname "$0")/.." && pwd)
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
PANEL=$WORK/panel
APP=config/app.php
FORM=app/Http/Requests/Admin/AdminFormRequest.php

fail() { echo "FAIL: $*" >&2; exit 1; }
run() { ARTISAN=true bash "$REPO/install.sh" --panel "$PANEL" "$@" >"$WORK/log" 2>&1; }

fresh() {
    rm -rf "$PANEL" "$WORK/stock"
    mkdir -p "$PANEL/config" "$PANEL/$(dirname "$FORM")"
    touch "$PANEL/artisan"
    printf '%s\n' '<?php' 'return [' "    'version' => '1.0'," "    'providers' => [" \
        '        Pterodactyl\Providers\ViewComposerServiceProvider::class,' '    ],' '];' > "$PANEL/$APP"
    printf '%s\n' '<?php' '        return (bool) $this->user()->root_admin;' '// end' > "$PANEL/$FORM"
    cp -a "$PANEL" "$WORK/stock"
}

# Install, then uninstall: the tree is exactly what it was.
fresh
run || fail "install: $(cat "$WORK/log")"
grep -q 'RolesServiceProvider' "$PANEL/$APP" || fail "provider not registered"
grep -q 'Staff::isStaff' "$PANEL/$FORM" || fail "form request not patched"
run --uninstall || fail "uninstall: $(cat "$WORK/log")"
diff -r "$WORK/stock" "$PANEL" || fail "uninstall left differences"
echo "ok   uninstall restores a stock panel exactly"

# Another add-on edited config/app.php after the install: its line stays.
fresh; run
sed -i "s|^    'providers' => \[|&\n        Other\\\\Addon::class,|" "$PANEL/$APP"
run --uninstall || fail "uninstall: $(cat "$WORK/log")"
grep -qF 'Other\Addon::class' "$PANEL/$APP" || fail "another add-on's line was lost"
grep -q 'Roles' "$PANEL/$APP" && fail "our line is still there"
cmp -s "$WORK/stock/$FORM" "$PANEL/$FORM" || fail "form request not restored"
echo "ok   uninstall keeps later edits"

# A panel update replaced both files with new stock ones: uninstall must not bring the old ones back.
fresh; run
sed "s/'1.0'/'2.0'/" "$WORK/stock/$APP" > "$PANEL/$APP"
cp "$WORK/stock/$FORM" "$PANEL/$FORM"
run --uninstall || fail "uninstall: $(cat "$WORK/log")"
grep -q "'2.0'" "$PANEL/$APP" || fail "the updated config/app.php was reverted"
run || fail "reinstall after an update: $(cat "$WORK/log")"
echo "ok   uninstall and reinstall after a panel update"

# The provider is also registered by hand: removing its class would break every page.
fresh; run
sed -i 's| // pterodactyl-roles||' "$PANEL/$APP"
run --uninstall && fail "uninstall went on with the provider still registered"
[ -f "$PANEL/app/Roles/RolesServiceProvider.php" ] || fail "files were removed anyway"
echo "ok   uninstall stops while the provider is still in use"
