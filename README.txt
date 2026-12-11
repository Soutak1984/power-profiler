ESP32 INA3221 Power Profiler
============================

Files:
- PowerProfiler.ino : ESP32 Arduino firmware
- index.php         : dashboard (charts, latest samples, downloads)
- api.php           : JSON ingestion and chart data
- export.php        : CSV and Excel download
- lib/LogStore.php  : append-only CSV storage
- storage/          : power_logs.csv (created on the first sample)

Readings are stored in storage/power_logs.csv. There is no database.

Before uploading:
1. Edit WIFI_SSID and WIFI_PASSWORD.
2. Edit SERVER_URL, API_KEY, and DEVICE_ID.
   SERVER_URL is the api.php address, for example http://192.168.1.20/power/api.php
3. Set the same API key in api.php.
4. Serve this folder with PHP 8. Apache and IIS should block direct downloads of storage/.
   For the built-in server:
     php -S localhost:8080 router.php
   Then open http://localhost:8080/
5. Confirm ESP32 I2C pins and INA3221 address.
6. Confirm actual shunt resistance values.

Dashboard:
- Open index.php in a browser.
- Scroll a chart to zoom, drag to pan, double-click to reset.
- Turn series on and off with the chips above each chart.
- CSV for this view, Excel for this view, and Entire log CSV use the device and time filters.
- Reset all data deletes the CSV log. It asks for the API key before it runs.
- Excel is a .xlsx file when PHP has ZipArchive. Otherwise the download is an .xls spreadsheet.
- Excel export is limited to 1,000,000 rows. Use CSV for a longer log.
- Download a copy. Do not open the live storage/power_logs.csv in Excel while the ESP32 is logging.

The chart reads:
  GET api.php?op=series&from=<unix>&to=<unix>&device=&max_points=1200
The ESP32 still POSTs the same JSON to api.php with the X-API-Key header.

Serial Monitor: 115200 baud, newline ending.

Commands:
HELP
READ
STATUS
CAL ZERO
CAL GAIN 1 0.5
CAL GAIN 2 5
CAL GAIN 3 100
CAL SHOW
CAL RESET
ENERGY RESET

Calibration:
- CAL ZERO: no current flowing through the shunts.
- CAL GAIN: apply a stable, accurately measured reference current.
- Calibrate CH1 and CH2 only while that channel's SS14 is off (shunt under 100 mV).
- CH2 is 10 ohm, so 5 mA is about 50 mV. Do not use the old 10 mA / 1 ohm point.
- Run CAL GAIN 2 again after the shunt change. Stored CH1 and CH3 gains can stay.
- Use current-limited supplies and verify range transitions before connecting a valuable load.

Electrical:
- Current flows Source+ -> CH1 -> CH2 -> CH3 -> Load+.
- CH1: 100 ohm in parallel with SS14, diode forward (anode at the source side).
- CH2: 10 ohm in parallel with SS14, diode forward (anode toward CH1).
- CH3: 0.1 ohm only. No diode. This shunt always carries the full load current.
- CH1 IN+ is Source+. CH3 IN- is Load+. Each bus reading is that channel's IN- pin.
- A channel is used only while its shunt drop is at or below 100 mV, so its diode is still off.
- Useful windows with these resistors: CH1 to about 1 mA, CH2 to about 10 mA, CH3 to 500 mA.
- INA3221 GND must share the monitored source negative reference.
- The INA3221 is not isolated.
- The maximum monitored voltage is 24 V; protect against transients.
- This firmware assumes positive current in the CH1-to-CH3 direction.
- Diode transition points must be characterized on the actual board.
