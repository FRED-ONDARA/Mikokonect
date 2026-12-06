#pragma once
// ---- Site identity ----
#define SITE_ID             "SITE-001"
#define SENSOR_CHECK_SEC    1           // refreshes sensors & LEDs every 1s for instant stage demo response
#define WIFI_UPLOAD_SEC     15          // how often normal readings upload over Wi-Fi (seconds)
#define WIFI_RETRY_SEC      60          // how often to retry Wi--Fi if offline (seconds)
#define ALERT_COOLDOWN_MIN  15          // minimum minutes between repeat automatic SMS alerts

// ---- Pins (ESP32) ----
#define PIN_TEMP            4           // DHT11 data pin (GPIO 4)
#define PIN_LEVEL           34          // water level sensor (analog input)
#define PIN_BTN_CHK         25          // "seedlings checked" (+1) button to 3V3
#define PIN_BTN_ALV         26          // "seedlings alive" (+1) button to 3V3
#define PIN_BTN_SEND        27          // save visit and send button to 3V3
#define PIN_LED_G           12          // green LED (stays ON when plant conditions are normal)
#define PIN_LED_R           13          // red LED (turns ON when water >= 40cm or temp > 37C)
#define GSM_RX              16          // ESP32 RX2 <- SIM800L TX
#define GSM_TX              17          // ESP32 TX2 -> SIM800L RX
#define GPS_RX              32          // ESP32 RX1 <- GY-GPS6MV2 TX
#define GPS_TX              33          // ESP32 TX1 -> GY-GPS6MV2 RX
#define LCD_SDA             21          // I2C SDA
#define LCD_SCL             22          // I2C SCL

// ---- Calibration & Alert Thresholds ----
#define LEVEL_DRY_RAW       200
#define LEVEL_WET_RAW       1150        // calibrated so fully submerged sensor reaches 40.0 cm
#define STICK_LEN_CM        40.0        // maps full submergence directly to 40.0 cm
#define FLOOD_ALERT_CM      40.0        // triggers flood alert & Red LED at >= 40.0 cm
#define FLOOD_CM            10.0        // above this counts toward flood minutes
#define TEMP_ALERT_C        37.0        // red LED + alert when temperature exceeds 37.0 C

// ---- Network & GSM SMS ----
#define SERVER_HOST         "mikokonect-y44d.onrender.com"
#define SERVER_PORT         443
#define ALERT_SMS_TO        "+254180800133"