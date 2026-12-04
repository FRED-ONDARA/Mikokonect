# Wiring, parts and calibration

## Parts
ESP32 DevKit, DS18B20 waterproof temperature probe, analog water level stick, analog salinity/TDS probe (shows change only), DS3231 RTC, microSD module, SIM800L GSM module with SIM, 16x2 I2C LCD, 3 push buttons, green and red LEDs with 220 ohm resistors, solar panel (6V), charge controller, 18650 battery, waterproof box, 4.7k and 10k resistors, 2 x 100k resistors.

## Pin map (edit in `config.h`)
| Part | ESP32 pin |
|---|---|
| DS18B20 data | GPIO4 (4.7k pull-up to 3V3) |
| Water level analog | GPIO34 |
| Salinity analog | GPIO35 |
| Battery divider (2 x 100k) | GPIO32 |
| I2C (RTC DS3231 and LCD 0x27) | SDA 21, SCL 22 |
| SD card | CS 5, SCK 18, MISO 19, MOSI 23 |
| SIM800L | ESP32 RX2 (16) to SIM800L TX, ESP32 TX2 (17) to SIM800L RX |
| Buttons | GPIO25 checked, 26 alive, 27 send. Each button to 3V3 with a 10k pull-down to GND |
| LEDs | GPIO12 green, GPIO13 red |

Notes:
- The SIM800L needs a stable 3.4 to 4.4 V supply with 2 A peaks. Power it from the battery, not the ESP32 3V3 pin, and add a 1000 uF capacitor.
- Share all grounds.
- Buttons are wired active-high so they can wake the ESP32 from deep sleep.

## Using the buttons on a visit
Press any button to wake the device. Press **checked** once per seedling checked and **alive** once per seedling alive, then **send**. The visit goes to the server (or the SD card if there is no signal).

## LED meaning
Green is normal. Red means flooding, a sudden salinity change, water above the temperature limit, a disconnected temperature sensor, or low battery.

## Bucket test (Day 3)
1. Put the probes in fresh water and note the raw values. Repeat in salty water. Set `SAL_FRESH_RAW` and `SAL_SEA_RAW`.
2. Raise and lower water along the level stick to copy the tide. Set `LEVEL_DRY_RAW`, `LEVEL_WET_RAW`, `STICK_LEN_CM`.
3. Pour fresh water into the salty bucket to copy a rain event and watch the LED and the dashboard alert.
4. Unplug the network and confirm data still lands on the SD card, then reconnect and see it upload.
