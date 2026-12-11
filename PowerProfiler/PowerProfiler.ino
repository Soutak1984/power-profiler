/*
  ESP32 + INA3221 three-range DC power profiler
  Target: 3-24 V DC, 20 uA-500 mA

  Series path, positive current only (CH1 -> CH3):
    Source+ -> CH1 100 ohm || SS14 -> CH2 10 ohm || SS14 -> CH3 0.1 ohm -> Load+
  Both SS14 diodes are forward for this direction (anode upstream,
  cathode toward CH3) and bypass their shunt once the drop reaches Vf.
  CH3 has no diode, so it always carries the full load current.

  INA3221 wiring on this board (GND = source negative). The sense pins are
  reversed from the usual IN+ upstream connection, and the SS14s are
  soldered for CH1 -> CH3, so the supply cannot be swapped:
    CH1 IN- = Source+
    CH1 IN+ = CH2 IN-
    CH2 IN+ = CH3 IN-
    CH3 IN+ = Load+
  The INA3221 reports V(IN+) - V(IN-), so forward current reads negative.
  SHUNT_POLARITY flips that sign. Bus voltage is the voltage at IN-,
  the upstream side of each shunt.

  Do not convert a channel with V/R once its SS14 is conducting.
  Put measured shunt resistances in shuntOhms[] for best accuracy.
*/

#include <Arduino.h>
#include <Wire.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <Preferences.h>
#include <math.h>

// ---------------- USER SETTINGS ----------------
static const char* WIFI_SSID     = "Nexintel";
static const char* WIFI_PASSWORD = "nspl$1234";
static const char* SERVER_URL    = "https://testurl.online/power_profiler/api.php";
static const char* API_KEY       = "abcd1234#@!$";
static const char* DEVICE_ID     = "POWER001";

static constexpr int I2C_SDA_PIN = 21;
static constexpr int I2C_SCL_PIN = 22;
static constexpr uint8_t INA_ADDR = 0x40;

static constexpr uint32_t SAMPLE_INTERVAL_MS = 100;
static constexpr uint32_t UPLOAD_INTERVAL_MS = 1000;
static constexpr uint32_t ENERGY_SAVE_INTERVAL_MS = 60000;

// INA3221 conversion constants
static constexpr float SHUNT_LSB_MV = 0.040f; // 40 uV
static constexpr float BUS_LSB_V = 0.008f;    // 8 mV

// This board's IN+/IN- wiring reads negative for CH1 -> CH3 forward current.
// -1 reports that direction as positive load current. Use +1 if the shunts read positive.
static constexpr float SHUNT_POLARITY = -1.0f;

// CH1 100 ohm || SS14, CH2 10 ohm || SS14, CH3 0.1 ohm (no diode).
// Replace with measured resistances when they are known.
float shuntOhms[3] = {100.0f, 10.0f, 0.1f};

// Leave the channel before the SS14 conducts and before the INA3221
// shunt ADC rails at about 163.8 mV. 100 mV keeps both diodes off:
//   CH1: 100 mV / 100 ohm = 1 mA
//   CH2: 100 mV / 10 ohm  = 10 mA
//   CH3: 100 mV / 0.1 ohm = 1 A (the 550 mA check below still applies)
static constexpr float CH1_MAX_VALID_MV = 100.0f;
static constexpr float CH2_MAX_VALID_MV = 100.0f;
static constexpr float CH3_MAX_VALID_MV = 100.0f;

// ---------------- INA3221 REGISTERS ----------------
static constexpr uint8_t REG_CONFIG = 0x00;
static constexpr uint8_t REG_SHUNT_CH1 = 0x01;
static constexpr uint8_t REG_BUS_CH1 = 0x02;

// ---------------- STATE ----------------
Preferences preferences;

float zeroOffsetMV[3] = {0.0f, 0.0f, 0.0f};
float gainCorrection[3] = {1.0f, 1.0f, 1.0f};

float shuntMV[3] = {NAN, NAN, NAN};
float busV[3] = {NAN, NAN, NAN};
float channelCurrentMA[3] = {NAN, NAN, NAN};

float selectedCurrentMA = NAN;
float sourceVoltageV = NAN;
float loadVoltageV = NAN;
float powerMW = NAN;
double energyWh = 0.0;

int selectedChannel = -1; // 0=CH1, 1=CH2, 2=CH3
bool inaPresent = false;
bool measurementValid = false;

uint32_t lastSampleMs = 0;
uint32_t lastUploadMs = 0;
uint32_t lastEnergySaveMs = 0;
uint32_t lastEnergyIntegrationMs = 0;

// Wire.endTransmission() codes: 2 = address NACK, 3 = data NACK, 5 = timeout.
uint8_t lastI2cError = 0;
bool i2cStarted = false;

// ---------------- LOW-LEVEL I2C ----------------
void beginInaBus() {
  if (!i2cStarted) {
    Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
    i2cStarted = true;
  }
  Wire.setClock(100000);
  // A stuck bus must fail the sample quickly instead of blocking the loop.
  Wire.setTimeOut(20);
}

bool writeRegister16(uint8_t reg, uint16_t value) {
  Wire.beginTransmission(INA_ADDR);
  Wire.write(reg);
  Wire.write(static_cast<uint8_t>(value >> 8));
  Wire.write(static_cast<uint8_t>(value & 0xFF));
  lastI2cError = Wire.endTransmission();
  return lastI2cError == 0;
}

bool readRegister16(uint8_t reg, uint16_t &value) {
  // STOP after the pointer write, then a new START for the read.
  // endTransmission(false) returns immediately with no bytes on current
  // ESP32 Wire cores, so every shunt sample becomes NAN.
  for (int attempt = 0; attempt < 3; ++attempt) {
    Wire.beginTransmission(INA_ADDR);
    Wire.write(reg);
    lastI2cError = Wire.endTransmission(true);
    if (lastI2cError != 0) {
      delay(1);
      continue;
    }

    const int got = Wire.requestFrom(INA_ADDR, static_cast<uint8_t>(2));
    if (got != 2) {
      lastI2cError = 4;
      delay(1);
      continue;
    }

    const int msb = Wire.read();
    const int lsb = Wire.read();
    if (msb < 0 || lsb < 0) {
      lastI2cError = 4;
      delay(1);
      continue;
    }

    value = (static_cast<uint16_t>(msb) << 8) | static_cast<uint16_t>(lsb);
    lastI2cError = 0;
    return true;
  }
  return false;
}

bool configureIna() {
  beginInaBus();
  // Reset is self-clearing. Do not treat a missing ACK on this write as fatal.
  writeRegister16(REG_CONFIG, 0x8000);
  delay(5);
  if (!writeRegister16(REG_CONFIG, 0x7127)) return false;
  delay(8);
  uint16_t configReadback = 0;
  return readRegister16(REG_CONFIG, configReadback);
}

bool ensureIna() {
  uint16_t config = 0;
  if (i2cStarted && readRegister16(REG_CONFIG, config)) {
    inaPresent = true;
    return true;
  }

  Serial.println(F("INA3221 read failed; reinitializing I2C."));
  if (i2cStarted) {
    Wire.end();
    i2cStarted = false;
  }
  inaPresent = configureIna();
  return inaPresent;
}

void printI2cHint() {
  if (lastI2cError == 2) {
    Serial.println(F("I2C address NACK. Nothing answered at 0x40 (SDA 21, SCL 22)."));
  } else if (lastI2cError == 5) {
    Serial.println(F("I2C timeout. Check pull-ups, wiring, and that SDA/SCL are not held low."));
  } else if (lastI2cError == 3) {
    Serial.println(F("I2C data NACK while setting the register pointer."));
  } else {
    Serial.println(F("I2C read returned no data. Check wiring, pull-ups, and INA3221 power."));
  }
}

float readShuntVoltageMV(uint8_t channel) {
  if (channel > 2) return NAN;

  uint16_t raw = 0;
  const uint8_t reg = REG_SHUNT_CH1 + (channel * 2);
  if (!readRegister16(reg, raw)) return NAN;

  // INA3221 shunt result is signed, with 3 unused LSBs.
  const int16_t signedRaw = static_cast<int16_t>(raw);
  const int16_t counts = signedRaw >> 3;
  return SHUNT_POLARITY * static_cast<float>(counts) * SHUNT_LSB_MV;
}

float readBusVoltageV(uint8_t channel) {
  if (channel > 2) return NAN;

  uint16_t raw = 0;
  const uint8_t reg = REG_BUS_CH1 + (channel * 2);
  if (!readRegister16(reg, raw)) return NAN;

  const uint16_t counts = raw >> 3;
  return static_cast<float>(counts) * BUS_LSB_V;
}

// ---------------- CALIBRATION STORAGE ----------------
void saveCalibration() {
  preferences.begin("pwrprof", false);
  for (int i = 0; i < 3; ++i) {
    char keyZero[12];
    char keyGain[12];
    snprintf(keyZero, sizeof(keyZero), "zero%d", i);
    snprintf(keyGain, sizeof(keyGain), "gain%d", i);
    preferences.putFloat(keyZero, zeroOffsetMV[i]);
    preferences.putFloat(keyGain, gainCorrection[i]);
  }
  preferences.end();
}

void loadCalibration() {
  preferences.begin("pwrprof", true);
  for (int i = 0; i < 3; ++i) {
    char keyZero[12];
    char keyGain[12];
    snprintf(keyZero, sizeof(keyZero), "zero%d", i);
    snprintf(keyGain, sizeof(keyGain), "gain%d", i);
    zeroOffsetMV[i] = preferences.getFloat(keyZero, 0.0f);
    gainCorrection[i] = preferences.getFloat(keyGain, 1.0f);
  }
  energyWh = preferences.getDouble("energy", 0.0);
  preferences.end();
}

void saveEnergy() {
  preferences.begin("pwrprof", false);
  preferences.putDouble("energy", energyWh);
  preferences.end();
}

// ---------------- SENSOR ACQUISITION ----------------
bool acquireAllChannels() {
  for (int ch = 0; ch < 3; ++ch) {
    shuntMV[ch] = readShuntVoltageMV(ch);
    busV[ch] = readBusVoltageV(ch);

    if (!isfinite(shuntMV[ch]) || !isfinite(busV[ch])) {
      measurementValid = false;
      return false;
    }

    const float correctedShuntMV = shuntMV[ch] - zeroOffsetMV[ch];
    channelCurrentMA[ch] =
      (correctedShuntMV / shuntOhms[ch]) * gainCorrection[ch];
  }

  measurementValid = true;
  return true;
}

// ---------------- RANGE SELECTION ----------------
void selectBestRange() {
  selectedChannel = -1;
  selectedCurrentMA = NAN;

  // Same load current passes through every shunt whose diode is still off.
  // Use the most sensitive in-range channel. Once an SS14 conducts, that
  // channel's V/R is only the resistor branch, so it is discarded.
  if (shuntMV[0] >= -0.5f && shuntMV[0] <= CH1_MAX_VALID_MV) {
    selectedChannel = 0;
  } else if (shuntMV[1] >= -0.5f && shuntMV[1] <= CH2_MAX_VALID_MV) {
    selectedChannel = 1;
  } else if (shuntMV[2] >= -0.5f && shuntMV[2] <= CH3_MAX_VALID_MV) {
    selectedChannel = 2;
  }

  if (selectedChannel < 0) return;

  selectedCurrentMA = channelCurrentMA[selectedChannel];

  // This project is configured for positive current only.
  if (!isfinite(selectedCurrentMA) ||
      selectedCurrentMA < 0.0f ||
      selectedCurrentMA > 550.0f) {
    selectedChannel = -1;
    selectedCurrentMA = NAN;
  }
}

// ---------------- VOLTAGE / POWER / ENERGY ----------------
void calculateElectricalValues(uint32_t nowMs, bool integrateEnergy = true) {
  // Bus voltage is the voltage at IN- relative to the INA3221 ground.
  // Its step is 8 mV, and one conversion near 0.1 V wanders by several
  // counts. The shunt ADCs are 40 µV and stay still.
  // While both SS14s are off, the three shunt readings are the real drops,
  // so Source+ is the CH3 bus pin plus that sum. CH3's bus pin is the
  // upstream side of the 0.1 ohm; Load+ is one drop below it.
  // After a diode conducts, that channel's shunt is no longer the full
  // drop, and CH1 IN- is Source+ itself.
  const float shuntDropV =
      (shuntMV[0] + shuntMV[1] + shuntMV[2]) / 1000.0f;
  loadVoltageV = busV[2] - (shuntMV[2] / 1000.0f);

  const bool diodesOff =
      shuntMV[0] > -0.5f && shuntMV[0] <= CH1_MAX_VALID_MV &&
      shuntMV[1] > -0.5f && shuntMV[1] <= CH2_MAX_VALID_MV;
  if (diodesOff) {
    sourceVoltageV = busV[2] + shuntDropV;
  } else {
    sourceVoltageV = busV[0];
  }

  if (selectedChannel >= 0 && isfinite(selectedCurrentMA)) {
    // V * mA = mW
    powerMW = loadVoltageV * selectedCurrentMA;

    if (integrateEnergy && lastEnergyIntegrationMs != 0) {
      const uint32_t elapsedMs = nowMs - lastEnergyIntegrationMs;
      // mW * ms / 3.6e9 = Wh
      energyWh += (static_cast<double>(powerMW) *
                   static_cast<double>(elapsedMs)) / 3600000000.0;
    }
  } else {
    powerMW = NAN;
  }

  if (integrateEnergy) {
    lastEnergyIntegrationMs = nowMs;
  }
}

// ---------------- ZERO CALIBRATION ----------------
void calibrateZero() {
  if (!ensureIna()) {
    Serial.printf("Calibration failed: INA3221 not responding (I2C error %u).\n",
                  lastI2cError);
    printI2cHint();
    return;
  }

  Serial.println();
  Serial.println(F("ZERO CALIBRATION"));
  Serial.println(F("Disconnect the load/current path or ensure current is exactly zero."));
  Serial.println(F("Sampling 100 readings..."));
  delay(1200);

  double sums[3] = {0.0, 0.0, 0.0};
  int counts[3] = {0, 0, 0};

  for (int n = 0; n < 100; ++n) {
    for (int ch = 0; ch < 3; ++ch) {
      const float v = readShuntVoltageMV(ch);
      if (isfinite(v)) {
        sums[ch] += v;
        counts[ch]++;
      }
    }
    delay(10);
  }

  for (int ch = 0; ch < 3; ++ch) {
    if (counts[ch] < 90) {
      Serial.printf("CH%d: calibration failed (%d/100 reads, I2C error %u).\n",
                    ch + 1, counts[ch], lastI2cError);
      printI2cHint();
      return;
    }
  }

  for (int ch = 0; ch < 3; ++ch) {
    zeroOffsetMV[ch] = static_cast<float>(sums[ch] / counts[ch]);
    Serial.printf("CH%d zero offset = %.5f mV\n",
                  ch + 1, zeroOffsetMV[ch]);
  }

  saveCalibration();
  Serial.println(F("Zero calibration saved to ESP32 NVS."));
}

// ---------------- GAIN CALIBRATION ----------------
void calibrateGain(int channelNumber, float referenceCurrentMA) {
  if (channelNumber < 1 || channelNumber > 3 ||
      !isfinite(referenceCurrentMA) || referenceCurrentMA <= 0.0f) {
    Serial.println(F("Usage: CAL GAIN <1|2|3> <reference_mA>"));
    return;
  }

  const int ch = channelNumber - 1;

  if (!ensureIna()) {
    Serial.printf("Calibration failed: INA3221 not responding (I2C error %u).\n",
                  lastI2cError);
    printI2cHint();
    return;
  }

  const float expectedMV = referenceCurrentMA * shuntOhms[ch];

  Serial.printf("\nGain calibration CH%d at %.6f mA\n",
                channelNumber, referenceCurrentMA);
  Serial.printf("Expect about %.2f mV across the %.2f ohm shunt.\n",
                expectedMV, shuntOhms[ch]);
  if (channelNumber < 3) {
    Serial.println(F("Apply a stable known current. This channel's SS14 must stay off (shunt under 100 mV)."));
  } else {
    Serial.println(F("Apply a stable known current. CH3 is the 0.1 ohm shunt with no bypass diode."));
  }
  Serial.println(F("Sampling in 2 seconds..."));
  delay(2000);

  double sumMV[3] = {0.0, 0.0, 0.0};
  int counts[3] = {0, 0, 0};

  for (int n = 0; n < 64; ++n) {
    for (int i = 0; i < 3; ++i) {
      const float v = readShuntVoltageMV(static_cast<uint8_t>(i));
      if (isfinite(v)) {
        sumMV[i] += v;
        counts[i]++;
      }
    }
    delay(20);
  }

  if (counts[ch] < 55) {
    Serial.printf("Calibration failed: %d of 64 shunt reads succeeded (I2C error %u).\n",
                  counts[ch], lastI2cError);
    printI2cHint();
    return;
  }

  float averageMVCh[3];
  for (int i = 0; i < 3; ++i) {
    averageMVCh[i] = counts[i] > 0
                         ? static_cast<float>(sumMV[i] / counts[i])
                         : NAN;
  }

  const float averageMV = averageMVCh[ch];
  const float correctedMV = averageMV - zeroOffsetMV[ch];

  if (correctedMV < 0.20f || correctedMV > 120.0f) {
    Serial.printf("Calibration rejected: corrected shunt voltage %.4f mV is outside 0.20-120 mV.\n",
                  correctedMV);
    Serial.printf("CH%d average %.4f mV, stored zero %.4f mV.\n",
                  channelNumber, averageMV, zeroOffsetMV[ch]);
    Serial.printf("Averages: CH1 %.4f mV, CH2 %.4f mV, CH3 %.4f mV.\n",
                  averageMVCh[0], averageMVCh[1], averageMVCh[2]);
    if (fabsf(averageMV) < 0.20f) {
      Serial.println(F("ADC average is already near 0 mV. This shunt has no drop."));
      Serial.println(F("Meter the resistor. 0 mV with load current means the SS14 or wiring is bypassing it."));
    } else if (fabsf(zeroOffsetMV[ch]) > 0.20f && fabsf(correctedMV) < 0.20f) {
      Serial.println(F("Stored zero cancels this reading. Run CAL ZERO with the current path open, or CAL RESET."));
    } else if (correctedMV < 0.0f) {
      Serial.println(F("Shunt voltage is negative. Current is opposite the CH1-to-CH3 direction."));
    }
    return;
  }

  const float calculatedCurrentMA = correctedMV / shuntOhms[ch];
  if (calculatedCurrentMA <= 0.0f) {
    Serial.println(F("Calibration failed: calculated current is zero/negative."));
    return;
  }

  const float newGain = referenceCurrentMA / calculatedCurrentMA;
  if (!isfinite(newGain) || newGain < 0.5f || newGain > 2.0f) {
    Serial.printf("Calibration rejected: gain %.6f outside allowed 0.5-2.0.\n",
                  newGain);
    return;
  }

  gainCorrection[ch] = newGain;
  saveCalibration();

  Serial.printf("Average shunt voltage: %.5f mV\n", averageMV);
  Serial.printf("Calculated current:    %.6f mA\n", calculatedCurrentMA);
  Serial.printf("Reference current:      %.6f mA\n", referenceCurrentMA);
  Serial.printf("New gain correction:    %.7f\n", gainCorrection[ch]);
  Serial.println(F("Gain calibration saved."));
}

// ---------------- SERIAL STATUS / HELP ----------------
void printCalibration() {
  Serial.println(F("\n--- CALIBRATION ---"));
  for (int ch = 0; ch < 3; ++ch) {
    Serial.printf("CH%d: R=%.6f ohm, zero=%.6f mV, gain=%.7f\n",
                  ch + 1, shuntOhms[ch],
                  zeroOffsetMV[ch], gainCorrection[ch]);
  }
  Serial.printf("Accumulated energy: %.9f Wh\n", energyWh);
  Serial.println(F("-------------------"));
}

void printHelp() {
  Serial.println(F("\nCommands:"));
  Serial.println(F("  HELP                 Show commands"));
  Serial.println(F("  READ                 Print one immediate measurement"));
  Serial.println(F("  STATUS               Show sensor, Wi-Fi and calibration"));
  Serial.println(F("  CAL ZERO             Zero all three shunt channels"));
  Serial.println(F("  CAL GAIN 1 0.5       Calibrate CH1 using 0.5 mA (50 mV on 100 ohm)"));
  Serial.println(F("  CAL GAIN 2 5         Calibrate CH2 using 5 mA (50 mV on 10 ohm)"));
  Serial.println(F("  CAL GAIN 3 100       Calibrate CH3 using 100 mA (10 mV on 0.1 ohm)"));
  Serial.println(F("  CAL SHOW             Show calibration"));
  Serial.println(F("  CAL RESET            Reset zero/gain to defaults"));
  Serial.println(F("  ENERGY RESET         Reset accumulated Wh"));
}

void printStatus() {
  Serial.printf("\nINA3221: %s\n", inaPresent ? "OK" : "NOT DETECTED");
  Serial.printf("Wi-Fi: %s\n", WiFi.status() == WL_CONNECTED ? "CONNECTED" : "DISCONNECTED");
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print(F("IP: "));
    Serial.println(WiFi.localIP());
  }
  printCalibration();
}

void printMeasurementLine();

bool parseGainCommand(const char *text, int &channel, float &referenceMA) {
  if (strncmp(text, "CAL GAIN", 8) != 0) return false;

  const char *cursor = text + 8;
  while (*cursor == ' ' || *cursor == '\t') ++cursor;

  char *end = nullptr;
  const long channelValue = strtol(cursor, &end, 10);
  if (end == cursor || channelValue < 1 || channelValue > 3) return false;
  cursor = end;
  while (*cursor == ' ' || *cursor == '\t') ++cursor;

  const float milliAmps = strtof(cursor, &end);
  if (end == cursor || !isfinite(milliAmps) || milliAmps <= 0.0f) return false;
  cursor = end;
  while (*cursor == ' ' || *cursor == '\t') ++cursor;
  if (*cursor != '\0') return false;

  channel = static_cast<int>(channelValue);
  referenceMA = milliAmps;
  return true;
}

void processSerialCommand(String command) {
  command.trim();
  command.toUpperCase();

  if (command == "HELP") {
    printHelp();
  } else if (command == "READ") {
    if (acquireAllChannels()) {
      selectBestRange();
      if (selectedChannel >= 0) {
        calculateElectricalValues(millis(), false);
        printMeasurementLine();
      } else {
        Serial.println(F("No valid current range."));
      }
    } else {
      Serial.printf("INA3221 read error (I2C %u).\n", lastI2cError);
    }
  } else if (command == "STATUS" || command == "CAL SHOW") {
    printStatus();
  } else if (command == "CAL ZERO") {
    calibrateZero();
  } else if (command == "CAL RESET") {
    for (int i = 0; i < 3; ++i) {
      zeroOffsetMV[i] = 0.0f;
      gainCorrection[i] = 1.0f;
    }
    saveCalibration();
    Serial.println(F("Calibration reset and saved."));
  } else if (command == "ENERGY RESET") {
    energyWh = 0.0;
    saveEnergy();
    Serial.println(F("Energy counter reset."));
  } else if (command.startsWith("CAL GAIN")) {
    int channel = 0;
    float referenceMA = 0.0f;
    // strtof, not sscanf %f. Nano scanf rejects or corrupts this float.
    if (parseGainCommand(command.c_str(), channel, referenceMA)) {
      calibrateGain(channel, referenceMA);
    } else {
      Serial.println(F("Usage: CAL GAIN <1|2|3> <reference_mA>"));
    }
  } else {
    Serial.println(F("Unknown command. Type HELP."));
  }
}

// ---------------- SERIAL MEASUREMENT OUTPUT ----------------
void printMeasurementLine() {
  if (selectedChannel < 0) {
    Serial.println(F("INVALID_RANGE"));
    return;
  }

  Serial.printf(
    "Vsource=%.4f V, Vload=%.4f V, I=%.6f mA, P=%.6f mW, "
    "E=%.9f Wh, Range=CH%d, "
    "SH1=%.4f mV, SH2=%.4f mV, SH3=%.4f mV\n",
    sourceVoltageV, loadVoltageV, selectedCurrentMA,
    powerMW, energyWh, selectedChannel + 1,
    shuntMV[0], shuntMV[1], shuntMV[2]
  );
}

// ---------------- WI-FI ----------------
void connectWiFi() {
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  Serial.print(F("Connecting to Wi-Fi"));
  const uint32_t start = millis();

  while (WiFi.status() != WL_CONNECTED &&
         millis() - start < 15000) {
    delay(250);
    Serial.print('.');
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    Serial.print(F("Wi-Fi connected, IP: "));
    Serial.println(WiFi.localIP());
  } else {
    Serial.println(F("Wi-Fi not connected; measurements will continue locally."));
  }
}

// ---------------- SERVER UPLOAD ----------------
void uploadLatestMeasurement() {
  if (WiFi.status() != WL_CONNECTED ||
      !measurementValid ||
      selectedChannel < 0 ||
      !isfinite(powerMW)) {
    return;
  }

  HTTPClient http;
  http.setTimeout(5000);

  if (!http.begin(SERVER_URL)) {
    Serial.println(F("HTTP begin failed."));
    return;
  }

  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-API-Key", API_KEY);

  String json;
  json.reserve(320);

  json += "{";
  json += "\"api_key\":\"" + String(API_KEY) + "\",";
  json += "\"device\":\"" + String(DEVICE_ID) + "\",";
  json += "\"source_voltage\":" + String(sourceVoltageV, 5) + ",";
  json += "\"load_voltage\":" + String(loadVoltageV, 5) + ",";
  json += "\"current_ma\":" + String(selectedCurrentMA, 6) + ",";
  json += "\"power_mw\":" + String(powerMW, 6) + ",";
  json += "\"energy_wh\":" + String(energyWh, 9) + ",";
  json += "\"range\":" + String(selectedChannel + 1) + ",";
  json += "\"ch1_mv\":" + String(shuntMV[0], 5) + ",";
  json += "\"ch2_mv\":" + String(shuntMV[1], 5) + ",";
  json += "\"ch3_mv\":" + String(shuntMV[2], 5);
  json += "}";

  const int httpCode = http.POST(json);

  if (httpCode > 0) {
    Serial.printf("Server HTTP %d\n", httpCode);
    if (httpCode != 200) {
      Serial.println(http.getString());
    }
  } else {
    Serial.printf("Server upload failed: %s\n",
                  http.errorToString(httpCode).c_str());
  }

  http.end();
}

// ---------------- SETUP ----------------
void setup() {
  Serial.begin(115200);
  Serial.setTimeout(100);
  delay(500);

  Serial.println();
  Serial.println(F("ESP32 INA3221 POWER PROFILER"));
  Serial.println(F("Target: 3-24 V DC, 20 uA-500 mA"));

  loadCalibration();

  // Start Wi-Fi before the I2C driver. Bringing the radio up afterwards
  // can leave Wire unable to clock a transaction.
  connectWiFi();

  // Reset INA3221, then enable all three channels in continuous mode.
  inaPresent = configureIna();

  Serial.printf("INA3221: %s\n", inaPresent ? "detected" : "not detected");
  if (!inaPresent) {
    Serial.printf("INA3221 probe failed (I2C error %u).\n", lastI2cError);
    printI2cHint();
  }

  lastEnergyIntegrationMs = millis();
  lastEnergySaveMs = millis();

  printHelp();
}

// ---------------- MAIN LOOP ----------------
void loop() {
  if (Serial.available()) {
    String command = Serial.readStringUntil('\n');
    processSerialCommand(command);
  }

  const uint32_t now = millis();

  if (inaPresent && now - lastSampleMs >= SAMPLE_INTERVAL_MS) {
    lastSampleMs = now;

    if (acquireAllChannels()) {
      selectBestRange();

      if (selectedChannel >= 0) {
        calculateElectricalValues(now);
        printMeasurementLine();
      } else {
        // Do not integrate invalid/over-range current.
        lastEnergyIntegrationMs = now;
        Serial.printf(
          "INVALID_RANGE: shunts %.3f, %.3f, %.3f mV\n",
          shuntMV[0], shuntMV[1], shuntMV[2]
        );
      }
    } else {
      measurementValid = false;
      lastEnergyIntegrationMs = now;
      Serial.printf("INA3221 read error (I2C %u).\n", lastI2cError);
    }
  }

  if (inaPresent && now - lastUploadMs >= UPLOAD_INTERVAL_MS) {
    lastUploadMs = now;
    uploadLatestMeasurement();
  }

  if (now - lastEnergySaveMs >= ENERGY_SAVE_INTERVAL_MS) {
    lastEnergySaveMs = now;
    saveEnergy();
  }

  // Reconnect Wi-Fi without blocking measurement for long periods.
  static uint32_t lastWiFiAttemptMs = 0;
  if (WiFi.status() != WL_CONNECTED &&
      now - lastWiFiAttemptMs >= 15000) {
    lastWiFiAttemptMs = now;
    WiFi.disconnect();
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  }
}
