#!/usr/bin/env bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C

source_dir=$(cd -- "$(dirname -- "$0")" && pwd -P)
webroot=/var/www/html
if [[ $# -eq 2 && $1 == --webroot ]]; then
    webroot=$2
elif [[ $# -ne 0 ]]; then
    echo 'Usage: sudo bash install.sh [--webroot /var/www/html]' >&2
    exit 2
fi
if [[ $EUID -ne 0 ]]; then
    echo 'Run this installer with sudo.' >&2
    exit 1
fi
if [[ ! -f $webroot/src/RaspAP/Plugins/PluginInterface.php ]]; then
    echo "RaspAP was not found in $webroot." >&2
    exit 1
fi
for binary in /usr/bin/python3 /usr/bin/systemctl /usr/sbin/visudo /usr/bin/sudo /usr/bin/php /usr/bin/git /usr/bin/curl /usr/bin/flock /usr/bin/timeout; do
    if [[ ! -x $binary ]]; then
        echo "Missing dependency: $binary" >&2
        exit 1
    fi
done
python3 -I -c "import lgpio" || { echo "Install python3-lgpio first."; exit 1; }
id www-data >/dev/null
plugin=$webroot/plugins/FanControl
if [[ -L $plugin || $source_dir -ef $plugin ]]; then
    echo 'Install from a separate source directory into a regular plugin directory.' >&2
    exit 1
fi
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cat > "$work/sudoers" <<'SUDOERS'
www-data ALL=(root) NOPASSWD: /usr/local/libexec/raspap-fan-control-save "", /usr/local/libexec/raspap-fan-control-update ""
SUDOERS
/usr/sbin/visudo -cf "$work/sudoers"
runtime=/usr/local/share/raspap-fan-control/current
install -d -m 0755 /etc/raspap-fan-control "$plugin"
install -D -m 0755 "$source_dir/libexec/update.sh" /usr/local/libexec/raspap-fan-control-update
/usr/local/libexec/raspap-fan-control-update --install-local "$source_dir"
cat > "$work/save" <<'SAVE'
#!/bin/sh
exec /usr/bin/python3 -I /usr/local/share/raspap-fan-control/current/libexec/controller.py save
SAVE
install -m 0755 "$work/save" /usr/local/libexec/raspap-fan-control-save
install -m 0644 "$source_dir/libexec/loader.php" "$plugin/FanControl.php"
ln -sfn "$runtime/manifest.json" "$plugin/manifest.json"
install -o root -g root -m 0644 "$source_dir/config/raspap-fan-control.service" /etc/systemd/system/raspap-fan-control.service
if [[ ! -e /etc/raspap-fan-control/config.json ]]; then
    /usr/bin/python3 -I "$runtime/libexec/controller.py" defaults > "$work/config.json"
    python3 -I - "$work/config.json" "${FAN_GPIO:-14}" <<'PIN'
import json, sys, pathlib
path = pathlib.Path(sys.argv[1])
settings = json.loads(path.read_text())
settings["gpio"] = int(sys.argv[2])
if not 2 <= settings["gpio"] <= 27:
    sys.exit("Choose a BCM GPIO from 2 to 27.")
path.write_text(json.dumps(settings))
PIN
    install -m 0644 "$work/config.json" /etc/raspap-fan-control/config.json
else
    python3 -I - /etc/raspap-fan-control/config.json <<'MIGRATE'
import json, sys, pathlib
path = pathlib.Path(sys.argv[1])
settings = json.loads(path.read_text())
if "gpio" not in settings:
    settings["gpio"] = 18  # preserve legacy wiring
    path.write_text(json.dumps(settings))
MIGRATE
fi
install -o root -g root -m 0440 "$work/sudoers" /etc/sudoers.d/092_raspap_fan_control
systemctl daemon-reload
systemctl enable raspap-fan-control.service
systemctl restart raspap-fan-control.service
echo 'Open Fan Control in RaspAP.'
