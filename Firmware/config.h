#pragma once
// ---- Site identity ----
#define SITE_ID          "SITE-001"
#define DEVICE_ID        "legacy-SITE-001"
#define READ_INTERVAL_MIN 15          // minutes between readings (deep sleep between)

// ---- Pins ----
#define PIN_TEMP     4     // DS18B20 data (4.7k pull-up to 3V3)
#define PIN_LEVEL    34    // water level stick (analog)
#define PIN_SAL      35    // salinity-change check (analog)
#define PIN_BATT     32    // battery divider (2 x 100k -> half voltage)
#define PIN_BTN_CHK  25    // "seedlings checked" (+1)  button to 3V3, 10k pull-down to GND
#define PIN_BTN_ALV  26    // "seedlings alive"  (+1)
#define PIN_BTN_SEND 27    // save visit and send
#define PIN_LED_G    12
#define PIN_LED_R    13
#define GSM_RX       16    // ESP32 RX2 <- SIM800L TX
#define GSM_TX       17    // ESP32 TX2 -> SIM800L RX
#define SD_CS        5

// ---- Calibration (measure in your own bucket, then edit) ----
#define LEVEL_DRY_RAW   200
#define LEVEL_WET_RAW   3000
#define STICK_LEN_CM    100.0
#define FLOOD_CM        10.0          // above this the site counts as flooded
#define SAL_FRESH_RAW   100           // reading in fresh water -> index 0
#define SAL_SEA_RAW     2600          // reading in sea water   -> index 100
#define TEMP_ALERT_C    35.0
#define SAL_JUMP_ALERT  15.0          // index change between readings that turns LED red
#define LOW_BATT_ALERT_PCT 15
#define BATT_EMPTY_V    3.3
#define BATT_FULL_V     4.2

// ---- Network ----
#define SERVER_HOST     "mikokonect-y44d.onrender.com"   // no scheme or trailing slash
#define SERVER_PORT     443
#define GSM_APN         "safaricom"
#define ALERT_SMS_TO    "+254180800133"
