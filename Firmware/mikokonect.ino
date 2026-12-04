/*
 * Mikokonect - mangrove site monitor (ESP32)
 * Reads tide level, salinity-change index, water temperature; logs to SD;
 * sends over WiFi, else GSM (GPRS), else SMS alert. Volunteers log visits with buttons.
 * Libraries: OneWire, DallasTemperature, RTClib, LiquidCrystal_I2C, TinyGSM, ArduinoHttpClient, ArduinoJson.
 */
#define TINY_GSM_MODEM_SIM800
#include <Arduino.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <Wire.h>
#include <SPI.h>
#include <SD.h>
#include <RTClib.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <LiquidCrystal_I2C.h>
#include <TinyGsmClient.h>
#include <ArduinoHttpClient.h>
#include <ArduinoJson.h>
#include "config.h"
#include "secrets.h"

OneWire ow(PIN_TEMP);
DallasTemperature tempSensor(&ow);
RTC_DS3231 rtc;
LiquidCrystal_I2C lcd(0x27, 16, 2);
TinyGsm modem(Serial2);

RTC_DATA_ATTR float lastSal = -1;     // survives deep sleep
RTC_DATA_ATTR int floodMinToday = 0;
RTC_DATA_ATTR int lastDate = -1;
bool sdOk = false;
bool rtcAvailable = false;

struct Reading { float levelCm, sal, tempC, battV; int battPct; bool flooded, unusual; String ts; };

float mapf(float x, float a, float b, float c, float d) {
  if (fabs(b - a) < 0.0001f) return c;
  return constrain((x - a) / (b - a), 0.0f, 1.0f) * (d - c) + c;
}
float avgAnalog(int pin) {
  analogReadResolution(12);
  analogSetPinAttenuation(pin, ADC_11db);
  long s = 0;
  for (int i = 0; i < 16; i++) { s += analogRead(pin); delay(5); }
  return s / 16.0;
}

String stamp(DateTime t) {
  char b[25]; snprintf(b, sizeof b, "%04d-%02d-%02dT%02d:%02d:%02d", t.year(), t.month(), t.day(), t.hour(), t.minute(), t.second());
  return String(b);
}
void show(const String &a, const String &b = "") {
  lcd.clear(); lcd.setCursor(0, 0); lcd.print(a.substring(0, 16)); lcd.setCursor(0, 1); lcd.print(b.substring(0, 16));
}

Reading measure() {
  Reading r;
  DateTime now = rtcAvailable ? rtc.now() : DateTime(F(__DATE__), F(__TIME__));
  r.ts = stamp(now);
  r.levelCm = mapf(avgAnalog(PIN_LEVEL), LEVEL_DRY_RAW, LEVEL_WET_RAW, 0, STICK_LEN_CM);
  r.sal = mapf(avgAnalog(PIN_SAL), SAL_FRESH_RAW, SAL_SEA_RAW, 0, 100);
  tempSensor.requestTemperatures(); r.tempC = tempSensor.getTempCByIndex(0);
  bool tempDisconnected = r.tempC == DEVICE_DISCONNECTED_C;
  if (tempDisconnected) r.tempC = 0;
  r.battV = avgAnalog(PIN_BATT) / 4095.0 * 3.3 * 2.0 * 1.1;   // tune the 1.1 factor with a multimeter
  r.battPct = (int)mapf(r.battV, BATT_EMPTY_V, BATT_FULL_V, 0, 100);
  r.flooded = r.levelCm > FLOOD_CM;
  int dateKey = now.year() * 10000 + now.month() * 100 + now.day();
  if (dateKey != lastDate) { floodMinToday = 0; lastDate = dateKey; }
  if (r.flooded) floodMinToday += READ_INTERVAL_MIN;
  bool jump = lastSal >= 0 && fabs(r.sal - lastSal) > SAL_JUMP_ALERT;
  lastSal = r.sal;
  r.unusual = r.flooded || jump || tempDisconnected ||
              r.tempC > TEMP_ALERT_C || r.battPct < LOW_BATT_ALERT_PCT;
  return r;
}

String toJson(const Reading &r) {
  StaticJsonDocument<320> d;
  d["site"] = SITE_ID; d["ts"] = r.ts; d["level_cm"] = round(r.levelCm * 10) / 10.0;
  d["salinity_index"] = round(r.sal * 10) / 10.0; d["temp_c"] = round(r.tempC * 10) / 10.0;
  d["flood_min_today"] = floodMinToday; d["batt_pct"] = r.battPct; d["batt_v"] = round(r.battV * 100) / 100.0;
  String s; serializeJson(d, s); return s;
}

void sdAppend(const char *path, const String &line) {
  if (!sdOk) return;
  File f = SD.open(path, FILE_APPEND);
  if (f) { f.println(line); f.close(); }
}

bool postWifi(const String &path, const String &body) {
  if (WiFi.status() != WL_CONNECTED) {
    WiFi.begin(WIFI_SSID, WIFI_PASS);
    for (int i = 0; i < 20 && WiFi.status() != WL_CONNECTED; i++) delay(500);
  }
  if (WiFi.status() != WL_CONNECTED) return false;
  HTTPClient http;
  http.begin(String("http://") + SERVER_HOST + ":" + SERVER_PORT + path);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("x-device-key", DEVICE_KEY);
  int code = http.POST(body); http.end();
  return code >= 200 && code < 300;
}

bool gsmUp = false;
bool gsmBegin() {
  if (gsmUp) return true;
  Serial2.begin(9600, SERIAL_8N1, GSM_RX, GSM_TX);
  if (!modem.restart() || !modem.waitForNetwork(30000L)) return false;
  gsmUp = true; return true;
}
bool postGsm(const String &path, const String &body) {
  if (!gsmBegin() || !modem.gprsConnect(GSM_APN)) return false;
  TinyGsmClient client(modem);
  HttpClient http(client, SERVER_HOST, SERVER_PORT);
  http.setHttpResponseTimeout(8000);
  http.beginRequest(); http.post(path);
  http.sendHeader("Content-Type", "application/json");
  http.sendHeader("Content-Length", body.length());
  http.sendHeader("x-device-key", DEVICE_KEY);
  http.beginBody(); http.print(body); http.endRequest();
  int code = http.responseStatusCode();
  modem.gprsDisconnect();
  return code >= 200 && code < 300;
}
bool post(const String &path, const String &body) { return postWifi(path, body) || postGsm(path, body); }

void sendSms(const Reading &r) {   // last resort: short message
  if (!gsmBegin()) return;
  String m = String("MIKO ") + SITE_ID + " L" + (int)r.levelCm + " S" + (int)r.sal + " T" + (int)r.tempC + " B" + r.battPct + (r.unusual ? " ALERT" : "");
  modem.sendSMS(ALERT_SMS_TO, m);
}

void flushPendingFile(const char *pendingPath, const char *endpoint) {
  if (!SD.exists(pendingPath)) return;
  File f = SD.open(pendingPath); if (!f) return;
  String keep = "";
  int sent = 0;
  while (f.available()) {
    String line = f.readStringUntil('\n'); line.trim(); if (!line.length()) continue;
    if (sent < 10 && post(endpoint, line)) sent++; else keep += line + "\n";
  }
  f.close();
  SD.remove(pendingPath);
  if (keep.length()) { File g = SD.open(pendingPath, FILE_WRITE); if (g) { g.print(keep); g.close(); } }
}

void flushPending() {
  if (!sdOk) return;
  flushPendingFile("/pending.ndjson", "/api/readings");
  flushPendingFile("/pending_visits.ndjson", "/api/visits");
}

void setLeds(bool unusual) { digitalWrite(PIN_LED_G, !unusual); digitalWrite(PIN_LED_R, unusual); }

void visitMode() {   // volunteers: + checked, + alive, SEND saves the visit
  int checked = 0, alive = 0; unsigned long last = millis();
  bool chkLatched = false, alvLatched = false, sendLatched = false;
  show("Visit mode", "Chk+ Alv+ Send");
  while (millis() - last < 45000) {
    if (digitalRead(PIN_BTN_CHK) == LOW) chkLatched = false;
    else if (!chkLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_CHK) == HIGH) {
        chkLatched = true;
        checked++;
        last = millis();
        show("Checked: " + String(checked), "Alive: " + String(alive));
      }
    }

    if (digitalRead(PIN_BTN_ALV) == LOW) alvLatched = false;
    else if (!alvLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_ALV) == HIGH) {
        alvLatched = true;
        alive = min(alive + 1, checked);
        last = millis();
        show("Checked: " + String(checked), "Alive: " + String(alive));
      }
    }

    if (digitalRead(PIN_BTN_SEND) == LOW) sendLatched = false;
    else if (!sendLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_SEND) == HIGH) {
        sendLatched = true;
        last = millis();
        if (checked == 0) {
          show("Nothing to send", "Press checked first");
          delay(1200);
        } else {
      StaticJsonDocument<200> d;
      d["site"] = SITE_ID;
      d["ts"] = stamp(rtcAvailable ? rtc.now() : DateTime(F(__DATE__), F(__TIME__)));
      d["checked"] = checked;
      d["alive"] = min(alive, checked);
      String body; serializeJson(d, body);
      sdAppend("/visits.ndjson", body);
      bool ok = post("/api/visits", body);
      if (!ok) sdAppend("/pending_visits.ndjson", body);
      show(ok ? "Visit sent" : "Saved on SD", "Thank you!"); delay(2500); return;
        }
      }
    }
    delay(20);
  }
  show("Timed out", "Not saved"); delay(1500);
}

void sleepNow() {
  digitalWrite(PIN_LED_G, LOW); digitalWrite(PIN_LED_R, LOW); lcd.noBacklight();
  esp_sleep_enable_timer_wakeup((uint64_t)READ_INTERVAL_MIN * 60ULL * 1000000ULL);
  esp_sleep_enable_ext1_wakeup((1ULL << PIN_BTN_CHK) | (1ULL << PIN_BTN_ALV) | (1ULL << PIN_BTN_SEND), ESP_EXT1_WAKEUP_ANY_HIGH);
  esp_deep_sleep_start();
}

void setup() {
  Serial.begin(115200);
  analogReadResolution(12);
  pinMode(PIN_LED_G, OUTPUT); pinMode(PIN_LED_R, OUTPUT);
  pinMode(PIN_BTN_CHK, INPUT_PULLDOWN); pinMode(PIN_BTN_ALV, INPUT_PULLDOWN); pinMode(PIN_BTN_SEND, INPUT_PULLDOWN);
  Wire.begin(21, 22); lcd.init(); lcd.backlight();
  tempSensor.begin();
  rtcAvailable = rtc.begin();
  if (!rtcAvailable) { show("RTC missing!"); setLeds(true); delay(3000); }
  else if (rtc.lostPower()) rtc.adjust(DateTime(F(__DATE__), F(__TIME__)));   // first-time set from compile time
  SPI.begin(18, 19, 23, SD_CS);
  sdOk = SD.begin(SD_CS);
  if (!sdOk) show("SD card missing", "Data NOT saved");

  if (esp_sleep_get_wakeup_cause() == ESP_SLEEP_WAKEUP_EXT1) visitMode();

  Reading r = measure();
  setLeds(r.unusual);
  show(String(r.levelCm, 0) + "cm S" + String(r.sal, 0) + " " + String(r.tempC, 1) + "C", String("Flood ") + floodMinToday / 60.0 + "h B" + r.battPct + "%");

  String body = toJson(r);
  sdAppend("/readings.ndjson", body);          // always keep a local copy
  if (post("/api/readings", body)) flushPending();
  else { sdAppend("/pending.ndjson", body); if (r.unusual) sendSms(r); }
  delay(4000);
  sleepNow();
}
void loop() {}
