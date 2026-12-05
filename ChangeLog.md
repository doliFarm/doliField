# CHANGELOG MODULE DOLIFIELD FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## 0.4.4 (in sviluppo)

Da installare con doliFarm 1.17.0. Nessuna riattivazione.

- Grafica della suite (come la pagina Contatti): pagine Sensori e meteo, Punti meteo e Meteo dell'appezzamento con i colori di doliFarm e, con doliDesk, della palette scelta; intestazione comune per Sensori e meteo e Punti meteo. Il widget Meteo delle prossime 48 ore, nella dashboard di doliFarm, mostra l'azienda scelta lì.

## 0.4.3 (2026-12-03)

Da installare con doliFarm 1.16.2 e doliTrace 1.12.1. Nessuna riattivazione, nessuna modifica al database.

- Traduzione in spagnolo (`langs/es_ES/dolifield.lang`), con le stesse chiavi dell'italiano. Nessuna riattivazione.

## 0.4.2 (2026-12-03)

Meteo per appezzamento al posto del meteo dell'azienda (0.4.1). Nessuna riattivazione.

- `lib/dolifield_plotweather.lib.php` (al posto di `dolifield_farm.lib.php`): riquadro di un appezzamento (`dolifieldPlotWeatherBox()`) e tabella con una riga per appezzamento (`dolifieldPlotsWeatherTable()`); `getPlotPoints()` al posto di `getFarmPoints()`.
- Configurazione: "Giorni di previsione nei riquadri meteo" (`DOLIFIELD_WEATHER_BOX_DAYS`, predefinito 3) al posto di "Giorni di previsione nel fascicolo".

## 0.4.1 (2026-12-03)

Meteo dell'azienda per il fascicolo di doliFarm. Nessuna riattivazione.

- Riquadro del meteo di un'azienda (`dolifieldFarmWeatherBox()`): punto meteo che serve più appezzamenti dell'azienda, adesso (ultima ora misurata dalla stazione di MeteoHub entro 3 ore, altrimenti la previsione), prossimi giorni, prima finestra adatta ai trattamenti, attribuzioni.
- Configurazione: "Giorni di previsione nel fascicolo" (da 1 a 9, predefinito 3).

## 0.4.0 (2026-12-03)

Meteo, fase M3: dati misurati delle stazioni di ItaliaMeteo MeteoHub, solo servizio aperto (decisioni del 03/12/2026). Da installare con doliFarm 1.14.0 e doliTrace 1.10.0. **Riattivare doliField** (lavoro pianificato nuovo).

- **Stazione misurata di ogni appezzamento**: la stazione più vicina che misura temperatura e pioggia, entro 15 km (configurabile), dalle reti con licenza CC BY di MeteoHub (in Sicilia la rete regionale con le stazioni SIAS; escluse le stazioni amatoriali e le boe). Servizio aperto senza account: dà solo gli ultimi giorni (circa 10, al massimo 3 per richiesta), quindi lo storico misurato si costruisce dal collegamento e i dati orari si tengono sempre. La ricerca si ripete ogni settimana o quando cambiano gli appezzamenti.
- **Nuovo lavoro pianificato** "Dati misurati delle stazioni" (`cronObserved`, ogni ora): carica le ore complete dal giorno prima dell'ultimo caricato (al primo giro 9 giorni), in ore UTC (medie; pioggia sommata solo con almeno l'80% dei passi dell'ora; valori non affidabili esclusi), e i giorni.
- Il punto della griglia ERA5-Land resta il primo punto dell'appezzamento (storico, previsioni, widget, PWA). **Condizioni dei trattamenti e delle operazioni**: per ogni ora la temperatura misurata dalla stazione sostituisce quella della griglia, i valori che la stazione non misura (vento, umidità) restano quelli della griglia; il testo copiato dice "Fonte: stazione, <nome>".
- Scheda Meteo dell'appezzamento: riga "Stazione misurata" (nome, distanza, rete, ultimo caricamento) e tabella degli ultimi giorni misurati con l'attribuzione della rete. Elenco dei punti meteo con le stazioni; "Aggiorna ora" carica anche le stazioni.
- Configurazione: "Usa le stazioni di MeteoHub" (attivo) e "Distanza massima della stazione (km)".

## 0.3.8 (2026-12-02)

Nome "Sensori e meteo" (audit 02 di doliFarm, fase 1). Da installare con doliFarm 1.14.0. Nessuna riattivazione.

- **"Sensori e meteo"** al posto di "Dati di campo" (audit 02 di doliFarm, decisione D1): sezione del menu, pagina, descrizione del modulo e permesso (en "Sensors and weather", fr "Capteurs et météo"). Nessuna riattivazione.

## 0.3.7 (2026-12-01)

Etichette colorate nel widget meteo delle 48 ore, come nella nuova grafica della dashboard di doliFarm (fase G4). Nessuna riattivazione.

- **Prima finestra per i trattamenti**: etichetta verde con inizio e fine; se la finestra continua in un altro giorno la fine ha anche la data (prima "01/12 16:00 - 16:00" per una finestra di due giorni).
- **Nessuna finestra**: etichetta arancio con i motivi più frequenti nelle 48 ore (vento, pioggia, caldo oltre le soglie della configurazione), al posto del testo grigio.
- **Gelo** e **pioggia forte** in rosso, **vento** oltre la soglia in arancio, con le stesse etichette (prima badge di Dolibarr e testo colorato).
- L'etichetta della finestra va a capo tra le sue due parti quando il riquadro è stretto. Le etichette usano lo stile di doliFarm (`css/dolifarm.css`): svuotare la cache del browser.

## 0.3.6 (2026-12-01)

Testi dell'audit 01 e filtro per azienda del widget meteo. Nessuna riattivazione.

- Widget meteo delle 48 ore: filtro su un'azienda, usato dalla dashboard di doliFarm.

Audit 01 della dashboard, fase 1: "processo pianificato" come nel menu di Dolibarr (prima "lavoro pianificato").

## 0.3.5 (2026-11-24)

Menu della suite. Dopo l'aggiornamento **riattivare doliField** (menu); da usare con doliFarm 1.6.1.

- Niente più top menu "Campo": le aree sono la sezione **Dati di campo** del menu a sinistra di doliFarm. "Aiutami" e "App di campo" sono dichiarati solo da doliFarm.

## 0.3.4 (2026-11-18)

Menu. Dopo l'aggiornamento **riattivare doliField** (menu).

- Correzione: la voce "App di campo" non compariva sotto "Aiutami" (Dolibarr cerca la voce madre solo tra quelle con posizione più bassa).

## 0.3.3 (2026-11-18)

Menu. Dopo l'aggiornamento **riattivare doliField** (menu); richiede doliFarm 1.5.11.

- "App di campo" sotto "Aiutami", nella stessa sezione in fondo al menu a sinistra.

## 0.3.2 (2026-11-18)

Menu. Dopo l'aggiornamento **riattivare doliField** (menu); richiede doliFarm 1.5.10 e, per l'app, doliTrace 1.5.5.

- Il top menu si chiama **Campo** ed è il terzo della suite, dopo Fascicoli e QdC.
- "App di campo" e "Aiutami" in fondo al menu a sinistra, dopo un separatore.

## 0.3.1 (2026-11-18)

Help per ruolo (richiede doliFarm 1.5.9 per la separazione). Dopo l'aggiornamento non serve riattivare il modulo.

- Testi separati per ruolo: chiave di Copernicus mancante (agli utenti "avvisare l'amministratore"), finestra dei trattamenti nel widget (soglie solo agli amministratori), spiegazione dei punti meteo (lavoro pianificato solo agli amministratori).

## 0.3.0 (2026-11-17)

Weather of the plots, phase M2 (forecasts). After the update reactivate the module (new columns, scheduled job "Weather forecasts of the plots", widget).

- Forecasts of MET Norway Locationforecast 2.0 (CC BY 4.0, no key) for the weather points of the plots: hourly for about 2.5 days, then every 6 hours up to 9 days. New scheduled job every hour, each point asked again after 3 hours and never before the time given by the service (Expires, If-Modified-Since); User-Agent with the site of doliFarm and the contact of the setup, as the terms of service ask.
- Each forecast replaces the hours from its first one; the past hours keep the last forecast made before them and are kept forever. Raw answers kept compressed in the documents (`dolifield/weather/metno/<point>/<month>/`).
- Tab "Weather" of the plot: forecast of the next 48 hours every 3 hours (symbol, temperature, humidity, wind and direction, rain), windows suited to the treatments, next days (minimum, maximum, rain, wind), button "Update the forecasts" (permission "Manage the weather points").
- Conditions of a period for doliTrace (`getConditions()`): for each hour the observed value, else the reanalysis, else the last forecast; temperature, humidity, wind, rain during the period and in the hours after; text in the language of the user (`formatConditions()`) and warnings over the thresholds (`conditionWarnings()`).
- Setup: contact for MET Norway; thresholds for the treatments (maximum wind 5 m/s, rain 1 mm, hours after the treatment 6, maximum temperature 30 °C).
- Widget "doliField - Weather of the next 48 hours": by weather point the plots, minimum and maximum temperature (frost), rain (heavy from 20 mm), maximum wind, first window suited to the treatments.
- Numbers of the weather pages without trailing zeros.

## 0.2.0 (2026-11-06)

Weather of the plots, phase M1 (history). Requires doliFarm 1.5.4. After the update reactivate the module (tables, tab, scheduled job, permission), then enter the key of the Climate Data Store in the setup.

- Weather points: each plot of doliFarm with latitude and longitude is linked to the nearest point of the ERA5-Land grid (0.1 degrees); nearby plots share it.
- History from Copernicus ERA5-Land (hourly time series by point, CC BY 4.0) through the API of the Climate Data Store: from the year set in the setup (default 1991), then every day the last days. Asynchronous requests sent and loaded by the scheduled job "Weather of the plots" (every hour); downloaded files kept in the documents (`dolifield/weather/`).
- Daily values kept forever (temperatures, humidity, precipitation, wind, radiation, soil water, pressure); hourly values kept for 13 months by default (setting, 0 = all).
- Tab "Weather" on the plot: weather point and distance, precipitation of the last 30, 90, 180 and 365 days compared with the mean 1991-2020, last 14 days, last 12 months with the monthly means, years.
- Page "Weather points" (menu doliField > Weather): state of the history, errors, "Update now".
- Setup: key of the Climate Data Store (checked, stored encrypted), start year, months of hourly data. New permission "Manage the weather points".

## 0.1.0

- Demonstration page of the field data (example values, no sensor connected).
- Module of the doliFarm suite: depends on doliFarm, requires Dolibarr 23, AGPL-3.0-or-later.
- One permission (read the field data), menus of the areas (water, production, soil, energy, satellite, weather, cameras).
- Translations it_IT, en_US, fr_FR.
