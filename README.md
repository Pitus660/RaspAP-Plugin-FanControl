# RaspAP-Plugin-FanControl

Manage a Raspberry Pi 4 fan from RaspAP. A systemd service controls the fan even when the browser is closed.

| Tab | Features |
| --- | --- |
| Control | Live CPU temperature, active GPIO, router clock, PWM duty and manual or automatic mode |
| Settings | GPIO selection with physical header numbers, four curve points, night schedule and thermal protection |
| About | Installed and GitHub versions, repository link and Update plugin |

## Before installing

Use Raspberry Pi OS with RaspAP, systemd and a fan with a dedicated 3.3 V compatible, active-high PWM input. The default is **BCM GPIO14 (physical pin 8)**. For a compatible 5 V fan the adjacent power and ground pins are 4 and 6. Confirm the manufacturer's wiring before connecting with power off. Never connect 5 V to a signal pin.

This version uses lgpio software PWM at 250 Hz on gpiochip0. Fans requiring 25 kHz may buzz or fail to regulate. Check that the fan starts and stops before relying on quiet hours. A two-wire fan or a tachometer-only third wire cannot be controlled this way.

1. In `sudo raspi-config`, disable the previous case fan control under Performance Options → Fan. If GPIO14 is used for serial communication, free it under Interface Options → Serial Port or choose another free pin. Disable the serial console and UART if unused.
2. Remove any competing fan or PWM overlay you previously added for the same signal, including the old GPIO18 hardware PWM overlay when migrating. Reboot after changing boot settings.
3. New installs start on GPIO14. To use a different pin from the first start, set `FAN_GPIO` as shown below. Existing installs retain their settings. The previous hardware-only version migrates to GPIO18.

## Install

```sh
sudo apt update
sudo apt install git curl php-cli python3-lgpio
git clone https://github.com/Pitus660/RaspAP-Plugin-FanControl.git
cd RaspAP-Plugin-FanControl
sudo bash install.sh
```

For another initial pin use `sudo FAN_GPIO=18 bash install.sh` instead of the last command. A custom RaspAP root is supported with `--webroot /path/to/raspap`.

Open **Fan Control** in the RaspAP sidebar and sign in with an administrator
account. The panel refreshes temperature and requested PWM duty every five
seconds. Select Automatic to edit the four curve points or Manual to set a
percentage. Manual 0% requests stop and 100% requests full speed.

Enable the night schedule to stop the fan in Automatic mode during the selected
local times. The schedule can cross midnight. At the safety temperature the
controller requests 100% in every mode until the CPU cools 3 °C below that
threshold. The default safety threshold is 65 °C. The service briefly requests
100% when starting from zero to help the fan spin up.

The display shows requested duty, not measured RPM. There is no tachometer
input in this release. Verify that the fan actually spins and stops as expected.
If temperature or settings cannot be read, the service requests full duty when
the PWM channel is available. The service requests full duty before releasing the GPIO on a normal stop. Output after release depends on the hardware.

## Updates

Open **About → Update plugin** as an administrator when a higher version is available. The updater downloads main from Pitus660/RaspAP-Plugin-FanControl, checks the version and runtime files, switches releases and restarts the controller. Settings are stored separately. Changes to the host installer, sudo rules, loader or systemd unit require rerunning the installer. To publish an update, increment the semantic version in manifest.json on main.

## Troubleshooting

Check the active pin and router clock on Control. If a pin is busy, release the competing service or select an unused BCM GPIO in Settings. A failed switch leaves the old output at full duty when possible. The service retries automatically.

```sh
sudo journalctl -u raspap-fan-control -n 50 --no-pager
cat /run/raspap-fan-control/status.json
```

## Remove

```sh
sudo systemctl disable --now raspap-fan-control
sudo rm -f /etc/systemd/system/raspap-fan-control.service
sudo rm -f /etc/sudoers.d/092_raspap_fan_control /usr/local/libexec/raspap-fan-control-save /usr/local/libexec/raspap-fan-control-update
sudo rm -rf /usr/local/share/raspap-fan-control /var/www/html/plugins/FanControl
sudo systemctl daemon-reload
```

Restore the original fan control with raspi-config if needed. Settings remain in /etc/raspap-fan-control.

## License

GPL-3.0-only.
