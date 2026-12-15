#!/usr/bin/python3 -I
"""Raspberry Pi software PWM controller and restricted settings writer."""

import datetime
import lgpio
import json
import os
from pathlib import Path
import re
import signal
import sys
import tempfile
import time

CONFIG = Path("/etc/raspap-fan-control/config.json")
RUN = Path("/run/raspap-fan-control")
TEMP = Path("/sys/class/thermal/thermal_zone0/temp")
DEFAULT = {
    "gpio": 14, "mode": "auto", "manual_duty": 60,
    "points": [{"temp": 40, "duty": 0}, {"temp": 50, "duty": 40},
               {"temp": 60, "duty": 70}, {"temp": 70, "duty": 100}],
    "night_enabled": False, "night_start": "23:00", "night_end": "08:00",
    "safety_temp": 65,
}


def integer(value, low, high):
    if type(value) is not int or not low <= value <= high:
        raise ValueError("Invalid numeric setting")
    return value


def validate(value):
    if not isinstance(value, dict) or set(value) != set(DEFAULT):
        raise ValueError("Invalid settings")
    if value["mode"] not in ("auto", "manual") or type(value["night_enabled"]) is not bool:
        raise ValueError("Invalid mode or schedule")
    for key in ("night_start", "night_end"):
        if not isinstance(value[key], str) or not re.fullmatch(r"(?:[01]\d|2[0-3]):[0-5]\d", value[key], re.ASCII):
            raise ValueError("Invalid schedule")
    if value["night_enabled"] and value["night_start"] == value["night_end"]:
        raise ValueError("Night start and end must differ")
    integer(value["gpio"], 2, 27)
    integer(value["manual_duty"], 0, 100)
    integer(value["safety_temp"], 45, 80)
    points = value["points"]
    if not isinstance(points, list) or len(points) != 4:
        raise ValueError("Four curve points are required")
    last_temp, last_duty = 0, -1
    for point in points:
        if not isinstance(point, dict) or set(point) != {"temp", "duty"}:
            raise ValueError("Invalid curve point")
        temp = integer(point["temp"], 25, 85)
        duty = integer(point["duty"], 0, 100)
        if temp <= last_temp or duty < last_duty:
            raise ValueError("Curve must be increasing")
        last_temp, last_duty = temp, duty
    return value


def write_json(path, value):
    fd, temporary = tempfile.mkstemp(prefix=".tmp-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as stream:
            json.dump(value, stream)
            stream.write("\n")
        os.chmod(temporary, 0o644)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def curve_duty(points, temperature):
    if temperature <= points[0]["temp"]:
        return points[0]["duty"]
    for left, right in zip(points, points[1:]):
        if temperature <= right["temp"]:
            fraction = (temperature - left["temp"]) / (right["temp"] - left["temp"])
            return round(left["duty"] + fraction * (right["duty"] - left["duty"]))
    return points[-1]["duty"]


def in_night(config, now):
    start, end = config["night_start"], config["night_end"]
    current = now.strftime("%H:%M")
    return start <= current < end if start < end else current >= start or current < end


class PWM:
    def __init__(self):
        self.handle = lgpio.gpiochip_open(0)
        self.pin = None

    def select(self, pin):
        if self.pin == pin:
            return False
        if pin == 14 and re.search(r"console=(serial0|ttyAMA0|ttyS0)(?:,| |$)",
                                   Path("/proc/cmdline").read_text()):
            raise ValueError("Disable the serial console before using GPIO14.")
        # Claim first so a busy pin leaves the current output available.
        lgpio.gpio_claim_output(self.handle, pin, 1)
        if self.pin is not None:
            self.set(100)
            lgpio.gpio_free(self.handle, self.pin)
        self.pin = pin
        return True

    def set(self, percent):
        if percent in (0, 100):
            # Stopping idle PWM raises LG_BAD_PWM_MICROS in lgpio.
            if lgpio.tx_busy(self.handle, self.pin, lgpio.TX_PWM):
                lgpio.tx_pwm(self.handle, self.pin, 0, 0)
            lgpio.gpio_write(self.handle, self.pin, int(percent == 100))
        else:
            lgpio.tx_pwm(self.handle, self.pin, 250, percent)


def run():
    stopping = False

    def stop(_signal, _frame):
        nonlocal stopping
        stopping = True

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    pwm = PWM()
    safety = False
    previous = None
    while not stopping:
        temperature = None
        try:
            config = validate(json.loads(CONFIG.read_text()))
            if pwm.select(config["gpio"]):
                previous = 100
                time.sleep(0.5)
            temperature = int(TEMP.read_text().strip()) / 1000
            if not -20 <= temperature <= 120:
                raise ValueError("Invalid CPU temperature")
            if temperature >= config["safety_temp"]:
                safety = True
            elif temperature <= config["safety_temp"] - 3:
                safety = False
            if safety:
                duty, state = 100, "Safety cooling"
            elif config["mode"] == "manual":
                duty, state = config["manual_duty"], "Manual"
            elif config["night_enabled"] and in_night(config, datetime.datetime.now()):
                duty, state = 0, "Night"
            else:
                duty, state = curve_duty(config["points"], temperature), "Automatic"
            if previous == 0 and 0 < duty < 100:
                pwm.set(100)
                time.sleep(1)
            if duty != previous:
                pwm.set(duty)
            previous = duty
            write_json(RUN / "status.json", {"gpio": pwm.pin, "clock": time.strftime("%H:%M %Z"), "updated": int(time.time()),
                       "temperature": round(temperature, 1), "duty": duty, "state": state})
        except (OSError, ValueError, TypeError, KeyError, lgpio.error) as error:
            if pwm.pin is not None:
                try:
                    pwm.set(100)
                    previous = 100
                except (OSError, lgpio.error):
                    previous = None
            write_json(RUN / "status.json", {"gpio": pwm.pin, "clock": time.strftime("%H:%M %Z"), "updated": int(time.time()),
                       "temperature": temperature, "duty": previous if pwm.pin is not None else None,
                       "state": "Fault", "error": str(error)})
            print(str(error), file=sys.stderr, flush=True)
        for _ in range(20):
            if stopping:
                break
            time.sleep(0.1)
    if pwm.pin is not None:
        try:
            pwm.set(100)
        except (OSError, lgpio.error):
            pass


if __name__ == "__main__":
    if sys.argv[1:] == ["save"]:
        if os.geteuid() != 0:
            sys.exit(1)
        try:
            raw = sys.stdin.buffer.read(8193)
            if len(raw) > 8192:
                raise ValueError("Settings too large")
            write_json(CONFIG, validate(json.loads(raw)))
        except (OSError, ValueError, TypeError) as error:
            print(error, file=sys.stderr)
            sys.exit(1)
    elif sys.argv[1:] == ["run"]:
        run()
    elif sys.argv[1:] == ["defaults"]:
        print(json.dumps(DEFAULT, indent=2))
    else:
        sys.exit(2)
