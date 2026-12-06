/*
 * Mikokonect - Dual-Mode Mangrove Site Monitor (Render HTTPS + Automatic GSM SMS Failover + GPS)
 * Hardware: DHT11, 16x2 I2C LCD, SIM800L GSM, GY-GPS6MV2 GPS, 3 push buttons, water level sensor, Red & Green LEDs
 * Libraries: DHT sensor library (Adafruit), Adafruit Unified Sensor, LiquidCrystal_I2C, ArduinoJson, TinyGPSPlus
 */
#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <time.h>
#include <Wire.h>
#include <DHT.h>
#include <LiquidCrystal_I2C.h>
#include <ArduinoJson.h>
#include <TinyGPSPlus.h>
#include "config.h"
#include "secrets.h"

DHT dht(PIN_TEMP, DHT11);
LiquidCrystal_I2C lcd(0x27, 16, 2);
TinyGPSPlus gps;

int floodMinToday = 0;
int lastDayOfYear = -1;

unsigned long lastSensorMs = 0;
unsigned long lastFloodIncMs = 0;
unsigned long lastWifiUploadMs = 0;
unsigned long lastWifiRetryMs = 0;
unsigned long lastAutoSmsMs = 0;

bool wifiOnline = false;
bool gsmReady = false;
bool hasSentAutoSms = false;
bool prevAlertState = false;

struct Reading {
  float rawLevel;
  float levelCm;
  float tempC;
  float humidity;
  bool highWater;
  bool floodAlert;
  bool tempAlert;
  bool sensorFail;
  bool alertActive;
  String alertReason;
  bool gpsFix;
  double lat;
  double lng;
  int satellites;
  String ts;
};

Reading latestReading;

// Continuously drain incoming NMEA bytes from GY-GPS6MV2 on Serial1
void feedGps() {
  while (Serial1.available() > 0) {
    gps.encode(Serial1.read());
  }
}

float mapf(float x, float a, float b, float c, float d) {
  if (fabs(b - a) < 0.0001f) return c;
  return constrain((x - a) / (b - a), 0.0f, 1.0f) * (d - c) + c;
}

float avgAnalog(int pin) {
  analogReadResolution(12);
  analogSetPinAttenuation(pin, ADC_11db);
  long sum = 0;
  for (int i = 0; i < 16; i++) {
    sum += analogRead(pin);
    delay(5);
  }
  return sum / 16.0f;
}

void show(const String &line1, const String &line2 = "") {
  lcd.clear();
  lcd.setCursor(0, 0);
  lcd.print(line1.substring(0, 16));
  lcd.setCursor(0, 1);
  lcd.print(line2.substring(0, 16));
}

// Green LED stays ON continuously during normal conditions; switches to Red LED on flood (>= 40cm) or high temp
void applyLedState(bool alertActive) {
  digitalWrite(PIN_LED_G, alertActive ? LOW : HIGH);
  digitalWrite(PIN_LED_R, alertActive ? HIGH : LOW);
}

void updateFloodCounter() {
  struct tm timeinfo;
  if (getLocalTime(&timeinfo, 20) && timeinfo.tm_year >= 124) {
    if (timeinfo.tm_yday != lastDayOfYear) {
      floodMinToday = 0;
      lastDayOfYear = timeinfo.tm_yday;
    }
  }
}

String currentTimestamp() {
  struct tm timeinfo;
  if (getLocalTime(&timeinfo, 20) && timeinfo.tm_year >= 124) {
    char buf[25];
    strftime(buf, sizeof(buf), "%Y-%m-%dT%H:%M:%S", &timeinfo);
    return String(buf);
  }
  unsigned long sec = millis() / 1000UL;
  char buf[25];
  snprintf(buf, sizeof(buf), "UP+%lus", sec);
  return String(buf);
}

// ---- Wi-Fi & HTTPS Protocol (Render Server) ----
bool ensureWifiAndTime(bool forceRetry = false) {
  if (WiFi.status() == WL_CONNECTED) {
    wifiOnline = true;
    return true;
  }

  if (!forceRetry && (millis() - lastWifiRetryMs < (unsigned long)WIFI_RETRY_SEC * 1000UL)) {
    wifiOnline = false;
    return false;
  }

  lastWifiRetryMs = millis();
  Serial.printf("[WiFi] Attempting connection to \"%s\"...\n", WIFI_SSID);
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);

  int attempts = 0;
  while (WiFi.status() != WL_CONNECTED && attempts < 20) {
    feedGps();
    delay(500);
    attempts++;
    Serial.printf("[WiFi] Attempt %d/20 (status=%d)\n", attempts, (int)WiFi.status());
  }

  if (WiFi.status() != WL_CONNECTED) {
    wifiOnline = false;
    Serial.println("[MODE] Wi-Fi unavailable -> Switching to GSM SMS protocol");
    return false;
  }

  wifiOnline = true;
  Serial.printf("[WiFi] CONNECTED! IP: %s | RSSI: %d dBm\n",
                WiFi.localIP().toString().c_str(), WiFi.RSSI());

  struct tm timeinfo;
  if (!getLocalTime(&timeinfo, 50) || timeinfo.tm_year < 124) {
    configTime(3 * 3600, 0, "pool.ntp.org", "time.nist.gov");  // EAT UTC+3
    for (int i = 0; i < 16; i++) {
      feedGps();
      if (getLocalTime(&timeinfo, 400) && timeinfo.tm_year >= 124) {
        updateFloodCounter();
        Serial.println("[NTP] Time synced");
        break;
      }
    }
  } else {
    updateFloodCounter();
  }
  return true;
}

bool postWifi(const String &path, const String &body) {
  if (!ensureWifiAndTime(false)) return false;

  WiFiClientSecure client;
  client.useBuiltinCACertBundle();
  HTTPClient http;
  String url = String("https://") + SERVER_HOST + ":" + SERVER_PORT + path;
  Serial.println("[HTTP] POST -> " + url);

  if (!http.begin(client, url)) {
    Serial.println("[HTTP] http.begin() failed");
    return false;
  }

  http.setTimeout(25000);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("x-device-key", DEVICE_KEY);
  int code = http.POST(body);
  Serial.printf("[HTTP] Status code: %d (%s)\n", code, http.errorToString(code).c_str());
  http.end();
  return code >= 200 && code < 300;
}

// ---- GSM SMS Protocol (Fallback & Community SMS Queries) ----
String sendAT(const String &cmd, unsigned long timeoutMs = 2000) {
  while (Serial2.available()) Serial2.read();
  Serial2.println(cmd);
  String resp = "";
  unsigned long start = millis();
  while (millis() - start < timeoutMs) {
    feedGps();
    while (Serial2.available()) {
      char c = (char)Serial2.read();
      resp += c;
    }
    if (resp.indexOf("OK") != -1 || resp.indexOf("ERROR") != -1) {
      delay(30);
      while (Serial2.available()) resp += (char)Serial2.read();
      break;
    }
    delay(10);
  }
  resp.trim();
  return resp;
}

bool initGsm() {
  if (gsmReady) return true;

  Serial.println("[GSM] Initializing SIM800L...");
  Serial2.begin(9600, SERIAL_8N1, GSM_RX, GSM_TX);
  delay(1200);

  bool atOk = false;
  for (int i = 0; i < 8; i++) {
    feedGps();
    String r = sendAT("AT", 1000);
    Serial.println("[GSM AT] " + r);
    if (r.indexOf("OK") != -1) {
      atOk = true;
      break;
    }
    delay(500);
  }
  if (!atOk) {
    Serial.println("[GSM] No AT response - check TX(17)->RX, RX(16)<-TX, GND, and SIM800L power");
    return false;
  }

  sendAT("ATE0", 1000);
  sendAT("AT+CMGF=1", 1000);
  sendAT("AT+CPMS=\"SM\",\"SM\",\"SM\"", 1000);
  sendAT("AT+CNMI=1,1,0,0,0", 1000);

  for (int i = 0; i < 20; i++) {
    feedGps();
    String creg = sendAT("AT+CREG?", 1000);
    String csq = sendAT("AT+CSQ", 1000);
    Serial.println("[GSM NET] " + creg + " | " + csq);
    if (creg.indexOf(",1") != -1 || creg.indexOf(",5") != -1) {
      Serial.println("[GSM] Registered on cellular network!");
      sendAT("AT+CMGDA=\"DEL ALL\"", 3000);
      gsmReady = true;
      return true;
    }
    delay(1000);
  }

  Serial.println("[GSM] Network registration timed out (check SIM credit, antenna, or power)");
  return false;
}

bool sendSms(const String &phoneNumber, const String &message) {
  if (!initGsm()) {
    Serial.println("[SMS] Aborted: GSM not ready");
    return false;
  }

  sendAT("AT+CMGF=1", 1000);
  while (Serial2.available()) Serial2.read();

  Serial.println("[SMS] Sending to " + phoneNumber + ": " + message);
  Serial2.print("AT+CMGS=\"");
  Serial2.print(phoneNumber);
  Serial2.println("\"");

  unsigned long start = millis();
  bool promptSeen = false;
  while (millis() - start < 5000) {
    feedGps();
    if (Serial2.available() && Serial2.read() == '>') {
      promptSeen = true;
      break;
    }
    delay(10);
  }
  if (!promptSeen) {
    Serial.println("[SMS] Failed: no '>' prompt");
    return false;
  }

  Serial2.print(message);
  delay(100);
  Serial2.write(26);

  String resp = "";
  start = millis();
  while (millis() - start < 15000) {
    feedGps();
    while (Serial2.available()) {
      resp += (char)Serial2.read();
    }
    if (resp.indexOf("+CMGS:") != -1 && resp.indexOf("OK") != -1) {
      Serial.println("[SMS] Sent successfully!");
      return true;
    }
    if (resp.indexOf("ERROR") != -1) {
      Serial.println("[SMS] Error: " + resp);
      return false;
    }
    delay(50);
  }
  return false;
}

// ---- Community-Friendly SMS Text Builders ----
String describeWaterWarmth(float tempC) {
  if (tempC > TEMP_ALERT_C) return "dangerously hot (" + String(tempC, 1) + "C)";
  if (tempC >= 35.0f)       return "warm (" + String(tempC, 1) + "C)";
  if (tempC >= 20.0f)       return "comfortable (" + String(tempC, 1) + "C)";
  return "cool (" + String(tempC, 1) + "C)";
}

String describeWaterDepth(const Reading &r) {
  if (r.floodAlert) return "at flood alert height (" + String(r.levelCm, 0) + "cm)";
  if (r.highWater)  return "rising tide (" + String(r.levelCm, 0) + "cm)";
  return "safe and low (" + String(r.levelCm, 0) + "cm)";
}

String buildCommunityReply(const Reading &r) {
  String locTag = r.gpsFix
    ? (" Loc: " + String(r.lat, 5) + "," + String(r.lng, 5))
    : "";

  if (r.sensorFail) {
    return String(SITE_ID) + ": Sensor check needed. Water level is " +
           describeWaterDepth(r) + ", but temperature could not be read." + locTag;
  }

  if (!r.alertActive) {
    return String(SITE_ID) + ": Normal plant conditions. Temperature is " +
           describeWaterWarmth(r.tempC) + " and water level is " +
           describeWaterDepth(r) + ". Mangrove seedlings are safe." + locTag;
  }

  String issue = "";
  if (r.tempAlert && r.floodAlert) {
    issue = "temperature is dangerously hot (" + String(r.tempC, 1) + "C) and flood water reached " + String(r.levelCm, 0) + "cm";
  } else if (r.tempAlert) {
    issue = "temperature is dangerously hot (" + String(r.tempC, 1) + "C)";
  } else {
    issue = "flood water reached " + String(r.levelCm, 0) + "cm (limit 40cm)";
  }

  return String(SITE_ID) + ": Warning! Unsuitable plant conditions - " +
         issue + ". Please check the seedlings." + locTag;
}

String buildAutomaticAlertSms(const Reading &r) {
  String msg = String("FLOOD/SITE ALERT (") + SITE_ID + "): Conditions are NOT suitable for mangrove seedlings. ";
  if (r.floodAlert) {
    msg += "FLOOD DETECTED: Water level reached " + String(r.levelCm, 1) + "cm (limit 40cm). ";
  }
  if (r.tempAlert) {
    msg += "High temperature detected (" + String(r.tempC, 1) + "C). ";
  }
  if (r.gpsFix) {
    msg += "GPS: https://maps.google.com/?q=" + String(r.lat, 6) + "," + String(r.lng, 6) + " ";
  }
  msg += "Immediate site check advised.";
  return msg;
}

// ---- Sensor Measurement & Hybrid Transmission ----
Reading measure() {
  feedGps();
  Reading r;
  r.humidity = dht.readHumidity();
  r.tempC = dht.readTemperature();
  r.sensorFail = isnan(r.tempC) || isnan(r.humidity);
  if (r.sensorFail) {
    r.tempC = 0.0f;
    r.humidity = 0.0f;
  }

  r.rawLevel = avgAnalog(PIN_LEVEL);
  r.levelCm = mapf(r.rawLevel, LEVEL_DRY_RAW, LEVEL_WET_RAW, 0.0f, STICK_LEN_CM);
  r.highWater = r.levelCm > FLOOD_CM;

  updateFloodCounter();
  if (r.highWater && (millis() - lastFloodIncMs >= 60000UL)) {
    floodMinToday += 1;
    lastFloodIncMs = millis();
  }

  r.tempAlert = (!r.sensorFail) && (r.tempC > TEMP_ALERT_C);
  r.floodAlert = (r.levelCm >= FLOOD_ALERT_CM);
  r.alertActive = r.tempAlert || r.floodAlert;

  if (r.tempAlert && r.floodAlert) {
    r.alertReason = "FLOOD >= 40CM & HIGH TEMP";
  } else if (r.floodAlert) {
    r.alertReason = "FLOOD ALERT (>= 40CM)";
  } else if (r.tempAlert) {
    r.alertReason = "HIGH TEMP ALERT";
  } else {
    r.alertReason = "NORMAL";
  }

  // Capture GY-GPS6MV2 coordinates if valid
  r.gpsFix = gps.location.isValid() && (gps.location.age() < 10000);
  r.lat = r.gpsFix ? gps.location.lat() : 0.0;
  r.lng = r.gpsFix ? gps.location.lng() : 0.0;
  r.satellites = gps.satellites.isValid() ? gps.satellites.value() : 0;

  r.ts = currentTimestamp();
  return r;
}

String toJson(const Reading &r) {
  StaticJsonDocument<512> d;
  d["site"] = SITE_ID;
  d["ts"] = r.ts;
  d["level_cm"] = round(r.levelCm * 10) / 10.0;
  d["temp_c"] = round(r.tempC * 10) / 10.0;
  d["humidity_pct"] = round(r.humidity * 10) / 10.0;
  d["flood_min_today"] = floodMinToday;
  d["alert"] = r.alertActive;
  d["alert_reason"] = r.alertReason;
  d["gps_fix"] = r.gpsFix;
  d["satellites"] = r.satellites;
  if (r.gpsFix) {
    d["latitude"] = serialized(String(r.lat, 6));
    d["longitude"] = serialized(String(r.lng, 6));
  } else {
    d["latitude"] = nullptr;
    d["longitude"] = nullptr;
  }
  String out;
  serializeJson(d, out);
  return out;
}

void processCycle() {
  latestReading = measure();
  applyLedState(latestReading.alertActive);

  Serial.printf("[SENSOR] Temp=%.1fC | Level=%.1fcm (raw=%.0f) | LED=%s | GPS=%s (%.6f, %.6f, sats=%d) | Alert=%s (%s)\n",
                latestReading.tempC,
                latestReading.levelCm,
                latestReading.rawLevel,
                latestReading.alertActive ? "RED" : "GREEN",
                latestReading.gpsFix ? "FIX" : "SEARCHING",
                latestReading.lat,
                latestReading.lng,
                latestReading.satellites,
                latestReading.alertActive ? "YES" : "NO",
                latestReading.alertReason.c_str());

  bool newAlertTriggered = latestReading.alertActive && !prevAlertState;
  prevAlertState = latestReading.alertActive;

  bool dueForHttpUpload = (millis() - lastWifiUploadMs >= (unsigned long)WIFI_UPLOAD_SEC * 1000UL);
  bool sentHttp = false;

  // 1. Try Wi-Fi HTTPS upload to Render when due or immediately when flood/temp alert triggers
  if (dueForHttpUpload || newAlertTriggered) {
    String body = toJson(latestReading);
    Serial.println("[DATA] JSON: " + body);
    sentHttp = postWifi("/api/readings", body);
    if (sentHttp) {
      lastWifiUploadMs = millis();
    }
  }

  // 2. If Wi-Fi is offline (or Render upload failed) AND an alert is active, switch to GSM SMS alert
  if (latestReading.alertActive) {
    unsigned long cooldownMs = (unsigned long)ALERT_COOLDOWN_MIN * 60000UL;
    if (!wifiOnline || !sentHttp) {
      if (!hasSentAutoSms || (millis() - lastAutoSmsMs >= cooldownMs)) {
        String alertMsg = buildAutomaticAlertSms(latestReading);
        if (sendSms(ALERT_SMS_TO, alertMsg)) {
          hasSentAutoSms = true;
          lastAutoSmsMs = millis();
        }
      }
    }
  } else {
    hasSentAutoSms = false;
  }

  // Update 16x2 LCD with status, transport mode, and GPS fix indicator ("G" = fix, "?" = searching)
  String gpsTag = latestReading.gpsFix ? "G" : "?";
  String line1 = "T:" + String(latestReading.tempC, 1) + "C W:" + String(latestReading.levelCm, 0) + "cm " + gpsTag;
  String line2 = latestReading.floodAlert
                   ? ("FLOOD! [" + String(wifiOnline ? "WiFi" : "GSM") + "]")
                   : (latestReading.alertActive
                        ? ("ALERT! [" + String(wifiOnline ? "WiFi" : "GSM") + "]")
                        : (wifiOnline ? "Normal [WiFi]" : "Normal [GSM]"));
  show(line1, line2);
  applyLedState(latestReading.alertActive);
}

// ---- Community SMS Query Listener (Always active on GSM) ----
void checkIncomingSms() {
  if (!gsmReady) return;

  sendAT("AT+CMGF=1", 1000);
  sendAT("AT+CPMS=\"SM\",\"SM\",\"SM\"", 1000);
  String listResp = sendAT("AT+CMGL=\"ALL\"", 3000);

  int cmglIdx = listResp.indexOf("+CMGL:");
  if (cmglIdx == -1) return;

  Serial.println("[SMS RAW] --------------------------------");
  Serial.println(listResp);
  Serial.println("[SMS RAW] --------------------------------");

  String sender = "";
  int lineEnd = listResp.indexOf('\n', cmglIdx);
  String headerLine = (lineEnd != -1) ? listResp.substring(cmglIdx, lineEnd) : listResp.substring(cmglIdx);

  int pos = 0;
  int quoteCount = 0;
  int numStart = -1, numEnd = -1;
  while (pos < (int)headerLine.length()) {
    int q = headerLine.indexOf('"', pos);
    if (q == -1) break;
    quoteCount++;
    if (quoteCount == 3) numStart = q + 1;
    else if (quoteCount == 4) {
      numEnd = q;
      break;
    }
    pos = q + 1;
  }
  if (numStart != -1 && numEnd > numStart) {
    sender = headerLine.substring(numStart, numEnd);
  }

  String bodyRaw = "";
  if (lineEnd != -1 && lineEnd + 1 < (int)listResp.length()) {
    bodyRaw = listResp.substring(lineEnd + 1);
    int okIdx = bodyRaw.indexOf("\nOK");
    if (okIdx != -1) bodyRaw = bodyRaw.substring(0, okIdx);
    bodyRaw.replace("\r", "");
    bodyRaw.trim();
  }

  String bodyLower = bodyRaw;
  bodyLower.toLowerCase();

  Serial.printf("[SMS PARSED] Sender=\"%s\" | Body=\"%s\"\n", sender.c_str(), bodyRaw.c_str());

  // Delete processed messages so SIM inbox does not fill up
  sendAT("AT+CMGDA=\"DEL ALL\"", 3000);

  if (sender.length() >= 7 &&
      (bodyLower.indexOf("condition") != -1 ||
       bodyLower.indexOf("status") != -1 ||
       bodyLower.indexOf("update") != -1 ||
       bodyLower.indexOf("water") != -1 ||
       bodyLower.indexOf("temp") != -1 ||
       bodyLower.indexOf("flood") != -1 ||
       bodyLower.indexOf("location") != -1 ||
       bodyLower.indexOf("gps") != -1 ||
       bodyLower.indexOf("hi") != -1 ||
       bodyLower.indexOf("hello") != -1)) {
    latestReading = measure();
    applyLedState(latestReading.alertActive);

    String reply = buildCommunityReply(latestReading);
    sendSms(sender, reply);
  } else if (sender.length() >= 7) {
    Serial.println("[SMS] Ignored text (no matching keyword)");
  }
}

// ---- Volunteer Push-Button Visit Mode (Render HTTPS with GSM SMS Fallback) ----
void visitMode() {
  int checked = 0;
  int alive = 0;
  unsigned long lastActivity = millis();
  bool chkLatched = false;
  bool alvLatched = false;
  bool sendLatched = false;

  show("Visit check", "B1:+Chk B2:+Alv");
  delay(1000);
  show("Chk:0 Alv:0", "B3: Send report");

  while (millis() - lastActivity < 45000) {
    feedGps();
    if (digitalRead(PIN_BTN_CHK) == LOW) chkLatched = false;
    else if (!chkLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_CHK) == HIGH) {
        chkLatched = true;
        checked++;
        lastActivity = millis();
        show("Chk:" + String(checked) + " Alv:" + String(alive), "B3: Send report");
      }
    }

    if (digitalRead(PIN_BTN_ALV) == LOW) alvLatched = false;
    else if (!alvLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_ALV) == HIGH) {
        alvLatched = true;
        alive = min(alive + 1, checked);
        lastActivity = millis();
        show("Chk:" + String(checked) + " Alv:" + String(alive), "B3: Send report");
      }
    }

    if (digitalRead(PIN_BTN_SEND) == LOW) sendLatched = false;
    else if (!sendLatched) {
      delay(35);
      if (digitalRead(PIN_BTN_SEND) == HIGH) {
        sendLatched = true;
        lastActivity = millis();
        if (checked == 0) {
          show("Nothing to send", "Press B1 first");
          delay(1200);
          show("Chk:0 Alv:0", "B3: Send report");
        } else {
          int safeAlive = min(alive, checked);
          StaticJsonDocument<256> d;
          d["site"] = SITE_ID;
          d["ts"] = currentTimestamp();
          d["checked"] = checked;
          d["alive"] = safeAlive;
          if (latestReading.gpsFix) {
            d["latitude"] = serialized(String(latestReading.lat, 6));
            d["longitude"] = serialized(String(latestReading.lng, 6));
          }
          String body;
          serializeJson(d, body);

          show("Sending report...", "");
          bool sentHttp = postWifi("/api/visits", body);
          if (sentHttp) {
            show("Sent via WiFi!", String(safeAlive) + "/" + String(checked) + " alive");
            delay(2000);
          } else {
            String visitMsg = String(SITE_ID) + " Community Check: " +
                              String(safeAlive) + " out of " + String(checked) +
                              " mangrove seedlings are healthy and alive.";
            bool sentSms = sendSms(ALERT_SMS_TO, visitMsg);
            show(sentSms ? "Sent via GSM!" : "Send failed", String(safeAlive) + "/" + String(checked) + " alive");
            delay(2000);
          }
          return;
        }
      }
    }
    delay(20);
  }

  show("Timed out", "Not saved");
  delay(1200);
}

void setup() {
  Serial.begin(115200);
  analogReadResolution(12);

  // Start UART1 for GY-GPS6MV2 (9600 baud default)
  Serial1.begin(9600, SERIAL_8N1, GPS_RX, GPS_TX);

  pinMode(PIN_LED_G, OUTPUT);
  pinMode(PIN_LED_R, OUTPUT);
  applyLedState(false);  // Green LED ON continuously at startup

  pinMode(PIN_BTN_CHK, INPUT_PULLDOWN);
  pinMode(PIN_BTN_ALV, INPUT_PULLDOWN);
  pinMode(PIN_BTN_SEND, INPUT_PULLDOWN);

  Wire.begin(LCD_SDA, LCD_SCL);
  lcd.init();
  lcd.backlight();
  show("Mikokonect", "Starting...");

  dht.begin();
  delay(2000);

  // Initialize GSM so SMS failover and community SMS inquiries are always ready
  initGsm();

  // Attempt Wi-Fi first; if it fails, device seamlessly operates via GSM SMS
  ensureWifiAndTime(true);

  processCycle();
  lastSensorMs = millis();
  lastFloodIncMs = millis();
}

void loop() {
  // 0. Continuously read GPS NMEA data
  feedGps();

  // 1. Always listen for incoming community SMS queries
  checkIncomingSms();

  // 2. Check volunteer push buttons
  if (digitalRead(PIN_BTN_CHK) == HIGH ||
      digitalRead(PIN_BTN_ALV) == HIGH ||
      digitalRead(PIN_BTN_SEND) == HIGH) {
    delay(35);
    if (digitalRead(PIN_BTN_CHK) == HIGH ||
        digitalRead(PIN_BTN_ALV) == HIGH ||
        digitalRead(PIN_BTN_SEND) == HIGH) {
      visitMode();
      processCycle();
      lastSensorMs = millis();
    }
  }

  // 3. Check sensors, LEDs, Render HTTPS upload, and GSM alert failover
  if (millis() - lastSensorMs >= (unsigned long)SENSOR_CHECK_SEC * 1000UL) {
    processCycle();
    lastSensorMs = millis();
  }

  delay(50);
}