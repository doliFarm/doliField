<?php
/* Copyright (C) 2026 Luigi Grillo - doliFarm.com <info@dolifarm.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        class/dolifieldweather.class.php
 * \ingroup     dolifield
 * \brief       Weather of the plots: weather points, history from Copernicus ERA5-Land, daily values
 *
 * The history comes from the dataset "ERA5-Land hourly time-series data from 1950 to present" of the Copernicus
 * Climate Data Store (licence CC-BY 4.0): one hourly series for the grid point (0.1 degrees, about 9 km) nearest to
 * the plot, requested as CSV through the API of the Climate Data Store (account and personal access token of
 * doliFarm, set in the setup). The request is asynchronous: the scheduled job sends it, checks it at the next runs,
 * downloads the file, keeps it in the documents and loads it.
 *
 * The forecasts come from MET Norway Locationforecast 2.0 (licence CC BY 4.0, no key, User-Agent with a contact and
 * cache headers required), for the same weather points: hourly for about 2.5 days, then every 6 hours up to 9 days.
 * The measured values come from the stations of ItaliaMeteo MeteoHub (open data, licence CC BY 4.0, no account):
 * each plot is linked to the nearest station with temperature and precipitation; the open service gives only the
 * last days, so the hourly values are loaded every hour and kept forever.
 * The conditions of a period (treatment, operation) are read from the best values of each hour: observed, then
 * reanalysis, then the last forecast made before the hour.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
dol_include_once('/dolifarm/lib/dolifarm_help.lib.php'); // Help texts by role (doliFarm >= 1.5.9)

/**
 * Weather service of doliField
 */
class DoliFieldWeather
{
	/** Source: ERA5-Land of Copernicus (grid point) */
	const SOURCE_ERA5LAND = 'era5land';
	/** Source: station of ItaliaMeteo MeteoHub (open data, CC BY 4.0) */
	const SOURCE_METEOHUB = 'meteohub';

	/** Kinds of values */
	const KIND_REANALYSIS = 1;
	const KIND_OBSERVED = 2;
	const KIND_FORECAST = 3;

	/** Status of the history of a weather point */
	const HISTORY_TODO = 0;
	const HISTORY_REQUESTED = 1;
	const HISTORY_LOADED = 2;
	const HISTORY_ERROR = 9;

	/** Climate Data Store */
	const CDS_URL = 'https://cds.climate.copernicus.eu/api';
	const CDS_DATASET = 'reanalysis-era5-land-timeseries';
	const CDS_DATASET_PAGE = 'https://cds.climate.copernicus.eu/datasets/reanalysis-era5-land-timeseries';
	const CDS_LICENCE = 'cc-by';

	/** MET Norway Locationforecast 2.0, complete (dew point included) */
	const METNO_URL = 'https://api.met.no/weatherapi/locationforecast/2.0/complete';
	/** Hours between two forecasts of a weather point (the source updates them about every hour) */
	const FORECAST_EVERY_HOURS = 3;
	/** Forecasts asked by one run of the scheduled job */
	const MAX_FORECASTS_PER_RUN = 50;

	/** ERA5-Land is published with a delay of about 6 days: requests stop 7 days before today */
	const ERA5LAND_DELAY_DAYS = 7;
	/** Days loaded again at each update (the last days of the previous load may be incomplete) */
	const ERA5LAND_OVERLAP_DAYS = 10;
	/** Hours between two updates of a weather point that is already loaded */
	const UPDATE_EVERY_HOURS = 20;
	/** New requests sent by one run of the scheduled job */
	const MAX_REQUESTS_PER_RUN = 5;
	/** Failed downloads or loads of a request done, before sending a new one */
	const MAX_DOWNLOAD_ERRORS = 5;

	/** ItaliaMeteo MeteoHub: API without account (open data: about the last 10 days) */
	const METEOHUB_URL = 'https://meteohub.agenziaitaliameteo.it/api/';
	/** Group of licences asked to MeteoHub (mandatory in the queries) */
	const METEOHUB_LICENCE_GROUP = 'CCBY_COMPLIANT';
	/** Networks left out: amateur stations, buoys at sea */
	const METEOHUB_EXCLUDED_NETWORKS = array('mnw', 'boa', 'marefe');
	/** Days asked at most (the open service gives about 10 days) */
	const METEOHUB_OPEN_DAYS = 9;
	/** Days of one call (the service accepts at most 3) */
	const METEOHUB_DAYS_PER_CALL = 2;
	/** Days between two searches of the stations near the plots */
	const METEOHUB_SEARCH_EVERY_DAYS = 7;
	/** Hours looked at to know what a station measures */
	const METEOHUB_SEARCH_HOURS = 6;
	/** Priority of the link of a plot to a station: after the grid point (30), that stays the first point */
	const METEOHUB_PRIORITY = 40;
	/** Hours between two loads of the observations of a station */
	const OBSERVED_EVERY_HOURS = 1;

	/** Variables of ERA5-Land requested */
	const ERA5LAND_VARIABLES = array(
		'2m_temperature',
		'2m_dewpoint_temperature',
		'total_precipitation',
		'10m_u_component_of_wind',
		'10m_v_component_of_wind',
		'surface_solar_radiation_downwards',
		'volumetric_soil_water_level_1',
		'surface_pressure',
	);

	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Last error
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();

	/**
	 * @var string Output of the scheduled job
	 */
	public $output = '';

	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}


	/*
	 * Weather points
	 */

	/**
	 * Grid point of ERA5-Land (0.1 degrees) of a position
	 *
	 * @param	float	$lat	Latitude
	 * @param	float	$lon	Longitude
	 * @return	array{code:string,lat:float,lon:float}	Code of the point and its coordinates
	 */
	public static function era5GridPoint(float $lat, float $lon): array
	{
		$glat = round($lat * 10) / 10;
		$glon = round($lon * 10) / 10;
		return array('code' => sprintf('%.2f_%.2f', $glat, $glon), 'lat' => $glat, 'lon' => $glon);
	}

	/**
	 * Distance in km between two positions (haversine)
	 *
	 * @param	float	$lat1	Latitude 1
	 * @param	float	$lon1	Longitude 1
	 * @param	float	$lat2	Latitude 2
	 * @param	float	$lon2	Longitude 2
	 * @return	float			Distance in km
	 */
	public static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
	{
		$dlat = deg2rad($lat2 - $lat1);
		$dlon = deg2rad($lon2 - $lon1);
		$a = sin($dlat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlon / 2) ** 2;
		return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
	}

	/**
	 * Create the weather points of the plots that have coordinates and link the plots to them
	 *
	 * Only the plots of the managed farms, not disabled. A plot that moved is linked to its new point; the points
	 * without plots are set as not used (their data are kept).
	 *
	 * @return	int		Number of plots linked, <0 if error
	 */
	public function syncPlots(): int
	{
		global $conf;

		$plots = $this->getPlotPositions();
		if ($plots === false) {
			return -1;
		}

		$this->db->begin();
		$nb = 0;
		$used = array();
		foreach ($plots as $plotid => $pos) {
			$grid = self::era5GridPoint($pos['lat'], $pos['lon']);
			$stationid = $this->getOrCreateStation(self::SOURCE_ERA5LAND, $grid['code'], $grid['lat'], $grid['lon']);
			if ($stationid <= 0) {
				$this->db->rollback();
				return -1;
			}
			$used[$stationid] = $stationid;
			// Links of the plot to grid points of the same source that are no more its point are removed
			$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_plot";
			$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_plot = ".((int) $plotid)." AND fk_station <> ".((int) $stationid);
			$sql .= " AND fk_station IN (SELECT s.rowid FROM ".$this->db->prefix()."dolifield_weather_station as s WHERE s.source = '".$this->db->escape(self::SOURCE_ERA5LAND)."')";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
			$distance = self::distanceKm($pos['lat'], $pos['lon'], $grid['lat'], $grid['lon']);
			$sql = "SELECT rowid FROM ".$this->db->prefix()."dolifield_weather_plot";
			$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_plot = ".((int) $plotid)." AND fk_station = ".((int) $stationid);
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
			$link = $this->db->fetch_object($resql);
			$this->db->free($resql);
			if ($link) {
				$sql = "UPDATE ".$this->db->prefix()."dolifield_weather_plot SET distance_km = ".((float) $distance)." WHERE rowid = ".((int) $link->rowid);
			} else {
				$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_plot (entity, fk_plot, fk_station, priority, distance_km, datec)";
				$sql .= " VALUES (".((int) $conf->entity).", ".((int) $plotid).", ".((int) $stationid).", 30, ".((float) $distance).", '".$this->db->idate(dol_now())."')";
				$nb++;
			}
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
		}
		// Links of plots that no longer qualify (no coordinates, disabled, not managed) are removed
		$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_plot WHERE entity = ".((int) $conf->entity);
		if (count($plots)) {
			$sql .= " AND fk_plot NOT IN (".$this->db->sanitize(implode(',', array_keys($plots))).")";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		// Points used or not (grid points and stations)
		if (!$this->refreshStationStatus()) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return $nb;
	}

	/**
	 * Positions of the plots that can have the weather: with coordinates, not disabled, of the managed farms
	 *
	 * @return	array<int,array{lat:float,lon:float}>|false		By id of the plot, false if error
	 */
	public function getPlotPositions()
	{
		global $conf;

		dol_include_once('/dolifarm/lib/dolifarm_farm.lib.php');

		$sql = "SELECT t.rowid, t.geo_lat, t.geo_lon FROM ".$this->db->prefix()."dolifarm_plot as t";
		$sql .= " WHERE t.entity = ".((int) $conf->entity);
		$sql .= " AND (t.status IS NULL OR t.status <> 9)";
		$sql .= " AND t.geo_lat IS NOT NULL AND t.geo_lon IS NOT NULL AND (t.geo_lat <> 0 OR t.geo_lon <> 0)";
		if (function_exists('dolifarmSqlManagedFarmFilter')) {
			$sql .= dolifarmSqlManagedFarmFilter('t.fk_soc');
		}
		$sql .= " ORDER BY t.rowid";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$plots = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$plots[(int) $obj->rowid] = array('lat' => (float) $obj->geo_lat, 'lon' => (float) $obj->geo_lon);
		}
		$this->db->free($resql);
		return $plots;
	}

	/**
	 * Link a plot to a weather point, or update the distance of the link
	 *
	 * @param	int		$plotid		Id of the plot
	 * @param	int		$stationid	Id of the point
	 * @param	int		$priority	Priority (lower first)
	 * @param	float	$distance	Distance in km
	 * @return	bool
	 */
	private function linkPlot(int $plotid, int $stationid, int $priority, float $distance): bool
	{
		global $conf;

		$sql = "SELECT rowid FROM ".$this->db->prefix()."dolifield_weather_plot";
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_plot = ".((int) $plotid)." AND fk_station = ".((int) $stationid);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$link = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if ($link) {
			$sql = "UPDATE ".$this->db->prefix()."dolifield_weather_plot SET priority = ".((int) $priority).", distance_km = ".((float) $distance)." WHERE rowid = ".((int) $link->rowid);
		} else {
			$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_plot (entity, fk_plot, fk_station, priority, distance_km, datec)";
			$sql .= " VALUES (".((int) $conf->entity).", ".((int) $plotid).", ".((int) $stationid).", ".((int) $priority).", ".((float) $distance).", '".$this->db->idate(dol_now())."')";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * Status of the weather points of the entity: used if at least one plot is linked to it (the data are kept)
	 *
	 * @return	bool
	 */
	private function refreshStationStatus(): bool
	{
		global $conf;

		$sql = "UPDATE ".$this->db->prefix()."dolifield_weather_station SET status = (CASE WHEN EXISTS (SELECT p.rowid FROM ".$this->db->prefix()."dolifield_weather_plot as p";
		$sql .= " WHERE p.fk_station = ".$this->db->prefix()."dolifield_weather_station.rowid) THEN 1 ELSE 0 END)";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * Id of a weather point, created if it does not exist
	 *
	 * @param	string	$source		Source
	 * @param	string	$code		Code of the point for the source
	 * @param	float	$lat		Latitude
	 * @param	float	$lon		Longitude
	 * @param	?string	$label		Label (null: from the grid point of ERA5-Land)
	 * @return	int					Id, <0 if error
	 */
	public function getOrCreateStation(string $source, string $code, float $lat, float $lon, ?string $label = null): int
	{
		global $conf;

		$sql = "SELECT rowid FROM ".$this->db->prefix()."dolifield_weather_station";
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND source = '".$this->db->escape($source)."' AND source_code = '".$this->db->escape($code)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if ($obj) {
			return (int) $obj->rowid;
		}
		if ($label === null) {
			$label = 'ERA5-Land '.sprintf('%.2f, %.2f', $lat, $lon);
		}
		$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_station (entity, source, source_code, label, latitude, longitude, status, history_status, datec)";
		$sql .= " VALUES (".((int) $conf->entity).", '".$this->db->escape($source)."', '".$this->db->escape($code)."', '".$this->db->escape($label)."',";
		$sql .= " ".((float) $lat).", ".((float) $lon).", 1, ".self::HISTORY_TODO.", '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->last_insert_id($this->db->prefix()."dolifield_weather_station");
	}

	/**
	 * Weather points of the entity
	 *
	 * @param	bool	$activeonly		Only the points used by plots
	 * @return	array<int,array<string,mixed>>|false	Points by id with the number of plots, false if error
	 */
	public function getStations(bool $activeonly = false)
	{
		global $conf;

		$sql = "SELECT s.rowid, s.source, s.source_code, s.label, s.latitude, s.longitude, s.elevation, s.status, s.history_status,";
		$sql .= " s.history_job, s.history_job_from, s.history_job_to, s.data_from, s.data_to, s.date_last_request, s.date_last_load,";
		$sql .= " s.nb_errors, s.last_error, s.forecast_run, s.forecast_expires, s.forecast_modified, s.date_last_forecast, s.forecast_error,";
		$sql .= " COUNT(p.rowid) as nb_plots";
		$sql .= " FROM ".$this->db->prefix()."dolifield_weather_station as s";
		$sql .= " LEFT JOIN ".$this->db->prefix()."dolifield_weather_plot as p ON p.fk_station = s.rowid";
		$sql .= " WHERE s.entity = ".((int) $conf->entity);
		if ($activeonly) {
			$sql .= " AND s.status = 1";
		}
		$sql .= " GROUP BY s.rowid, s.source, s.source_code, s.label, s.latitude, s.longitude, s.elevation, s.status, s.history_status,";
		$sql .= " s.history_job, s.history_job_from, s.history_job_to, s.data_from, s.data_to, s.date_last_request, s.date_last_load, s.nb_errors, s.last_error,";
		$sql .= " s.forecast_run, s.forecast_expires, s.forecast_modified, s.date_last_forecast, s.forecast_error";
		$sql .= " ORDER BY s.source_code";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$result = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$result[(int) $obj->rowid] = array(
				'id' => (int) $obj->rowid,
				'source' => (string) $obj->source,
				'code' => (string) $obj->source_code,
				'label' => (string) $obj->label,
				'lat' => (float) $obj->latitude,
				'lon' => (float) $obj->longitude,
				'elevation' => ($obj->elevation === null ? null : (float) $obj->elevation),
				'status' => (int) $obj->status,
				'history_status' => (int) $obj->history_status,
				'history_job' => (string) $obj->history_job,
				'history_job_from' => (string) $obj->history_job_from,
				'history_job_to' => (string) $obj->history_job_to,
				'data_from' => (string) $obj->data_from,
				'data_to' => (string) $obj->data_to,
				'date_last_request' => ($obj->date_last_request ? $this->db->jdate($obj->date_last_request) : 0),
				'date_last_load' => ($obj->date_last_load ? $this->db->jdate($obj->date_last_load) : 0),
				'nb_errors' => (int) $obj->nb_errors,
				'last_error' => (string) $obj->last_error,
				'forecast_run' => ($obj->forecast_run ? $this->db->jdate($obj->forecast_run, true) : 0),
				'forecast_expires' => ($obj->forecast_expires ? $this->db->jdate($obj->forecast_expires, true) : 0),
				'forecast_modified' => (string) $obj->forecast_modified,
				'date_last_forecast' => ($obj->date_last_forecast ? $this->db->jdate($obj->date_last_forecast) : 0),
				'forecast_error' => (string) $obj->forecast_error,
				'nb_plots' => (int) $obj->nb_plots,
			);
		}
		$this->db->free($resql);
		return $result;
	}

	/**
	 * Weather points of a plot, best first
	 *
	 * @param	int		$plotid		Id of the plot
	 * @return	array<int,array<string,mixed>>	Points with the distance from the plot
	 */
	public function getPlotStations(int $plotid): array
	{
		global $conf;

		$stations = $this->getStations();
		if ($stations === false) {
			return array();
		}
		$sql = "SELECT fk_station, priority, distance_km FROM ".$this->db->prefix()."dolifield_weather_plot";
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_plot = ".((int) $plotid)." ORDER BY priority, distance_km";
		$resql = $this->db->query($sql);
		$result = array();
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				if (isset($stations[(int) $obj->fk_station])) {
					$result[] = $stations[(int) $obj->fk_station] + array('distance_km' => (float) $obj->distance_km, 'priority' => (int) $obj->priority);
				}
			}
			$this->db->free($resql);
		}
		return $result;
	}

	/**
	 * Save the state of the history of a weather point
	 *
	 * @param	int						$stationid	Id of the point
	 * @param	array<string,mixed>		$values		Columns and values (null for NULL)
	 * @return	bool
	 */
	private function updateStation(int $stationid, array $values): bool
	{
		$set = array();
		foreach ($values as $field => $value) {
			if ($value === null) {
				$set[] = $field." = NULL";
			} elseif (is_int($value) || is_float($value)) {
				$set[] = $field." = ".$value;
			} else {
				$set[] = $field." = '".$this->db->escape((string) $value)."'";
			}
		}
		$sql = "UPDATE ".$this->db->prefix()."dolifield_weather_station SET ".implode(', ', $set)." WHERE rowid = ".((int) $stationid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}


	/*
	 * Climate Data Store
	 */

	/**
	 * Call of the API of the Climate Data Store
	 *
	 * @param	string					$method		GET, POST or PUT
	 * @param	string					$url		Path after the base url, or full url of the service
	 * @param	?array<string,mixed>	$body		JSON body
	 * @param	int						$httpcode	HTTP code of the answer
	 * @return	array<string,mixed>|false			Answer, false if error (message in $this->error)
	 */
	private function cdsCall(string $method, string $url, ?array $body, int &$httpcode = 0)
	{
		global $langs;

		$key = getDolGlobalString('DOLIFIELD_CDS_API_KEY');
		if ($key === '') {
			$this->error = $langs->trans((function_exists('dolifarmHelpKey') ? dolifarmHelpKey('WeatherCdsKeyMissing') : 'WeatherCdsKeyMissing'));
			return false;
		}
		if (!preg_match('/^https:\/\//', $url)) {
			$url = self::CDS_URL.$url;
		}
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 60);
		if (getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER')) {
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		}
		$headers = array('PRIVATE-TOKEN: '.$key, 'Accept: application/json');
		if ($method !== 'GET') {
			curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
			$headers[] = 'Content-Type: application/json';
			curl_setopt($ch, CURLOPT_POSTFIELDS, ($body === null ? '' : json_encode($body)));
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Dolibarr doliField');
		$response = curl_exec($ch);
		$httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlerror = curl_error($ch);
		unset($ch);

		dol_syslog(__METHOD__.' '.$method.' '.preg_replace('/^'.preg_quote(self::CDS_URL, '/').'/', '', $url).' http_code='.$httpcode);
		if ($response === false || $httpcode == 0) {
			$this->error = $langs->trans('WeatherCdsError', $curlerror);
			return false;
		}
		$data = json_decode((string) $response, true);
		if ($httpcode == 401 || $httpcode == 403) {
			$detail = (is_array($data) ? trim(($data['title'] ?? '').' '.($data['detail'] ?? '')) : '');
			$this->error = $langs->trans('WeatherCdsKeyRefused').($detail !== '' ? ' ('.dol_trunc($detail, 300).')' : '');
			return false;
		}
		if ($httpcode < 200 || $httpcode >= 300) {
			$detail = (is_array($data) ? trim(($data['title'] ?? '').' '.($data['detail'] ?? '')) : dol_trunc((string) $response, 200));
			$this->error = $langs->trans('WeatherCdsError', 'HTTP '.$httpcode.($detail !== '' ? ' '.dol_trunc($detail, 300) : ''));
			return false;
		}
		if (!is_array($data)) {
			$this->error = $langs->trans('WeatherCdsError', 'JSON');
			return false;
		}
		return $data;
	}

	/**
	 * Check the key and the licence of the dataset
	 *
	 * @return	int		1 key valid and licence accepted, 0 key valid but licence not accepted, -1 key refused or error
	 */
	public function checkKey(): int
	{
		global $langs;

		if ($this->cdsCall('POST', '/profiles/v1/account/verification/pat', null) === false) {
			return -1;
		}
		$licences = $this->cdsCall('GET', '/profiles/v1/account/licences', null);
		if ($licences === false) {
			return -1;
		}
		$list = (isset($licences['licences']) && is_array($licences['licences']) ? $licences['licences'] : $licences);
		foreach ($list as $licence) {
			if (is_array($licence) && ($licence['id'] ?? '') === self::CDS_LICENCE) {
				return 1;
			}
		}
		$this->error = $langs->trans('WeatherCdsLicenceMissing');
		return 0;
	}

	/**
	 * Send the request of the hourly series of a grid point of ERA5-Land
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @param	string				$from		First day (YYYY-MM-DD)
	 * @param	string				$to			Last day (YYYY-MM-DD)
	 * @return	string|false					Id of the request, false if error
	 */
	public function submitEra5(array $station, string $from, string $to)
	{
		global $langs;

		$body = array('inputs' => array(
			'variable' => self::ERA5LAND_VARIABLES,
			'location' => array('latitude' => (float) $station['lat'], 'longitude' => (float) $station['lon']),
			'date' => array($from.'/'.$to),
			'data_format' => 'csv',
		));
		$data = $this->cdsCall('POST', '/retrieve/v1/processes/'.self::CDS_DATASET.'/execution', $body);
		if ($data === false) {
			return false;
		}
		if (empty($data['jobID'])) {
			$this->error = $langs->trans('WeatherCdsError', 'jobID');
			return false;
		}
		return (string) $data['jobID'];
	}

	/**
	 * Status of a request
	 *
	 * @param	string	$jobid	Id of the request
	 * @return	string|false	accepted, running, successful, failed, rejected, dismissed, deleted; false if error
	 */
	public function jobStatus(string $jobid)
	{
		$data = $this->cdsCall('GET', '/retrieve/v1/jobs/'.rawurlencode($jobid), null);
		if ($data === false) {
			return false;
		}
		return (string) ($data['status'] ?? '');
	}

	/**
	 * Download the result of a request
	 *
	 * @param	string	$jobid		Id of the request
	 * @param	string	$destfile	File to write
	 * @return	bool
	 */
	public function downloadResult(string $jobid, string $destfile): bool
	{
		global $langs;

		$data = $this->cdsCall('GET', '/retrieve/v1/jobs/'.rawurlencode($jobid).'/results', null);
		if ($data === false) {
			return false;
		}
		$href = (string) ($data['asset']['value']['href'] ?? '');
		if (!preg_match('/^https:\/\//', $href)) {
			$this->error = $langs->trans('WeatherCdsError', 'href');
			return false;
		}
		dol_mkdir(dirname($destfile));
		$fp = fopen($destfile, 'wb');
		if ($fp === false) {
			$this->error = $langs->trans('ErrorFailToCreateFile', $destfile);
			return false;
		}
		$ch = curl_init($href);
		curl_setopt($ch, CURLOPT_FILE, $fp);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 600);
		if (getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER')) {
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		}
		curl_setopt($ch, CURLOPT_USERAGENT, 'Dolibarr doliField');
		$ok = curl_exec($ch);
		$httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlerror = curl_error($ch);
		unset($ch);
		fclose($fp);
		dol_syslog(__METHOD__.' job='.$jobid.' http_code='.$httpcode.' size='.(int) @filesize($destfile));
		if ($ok === false || $httpcode != 200) {
			@unlink($destfile);
			$this->error = $langs->trans('WeatherCdsError', ($curlerror !== '' ? $curlerror : 'HTTP '.$httpcode));
			return false;
		}
		return true;
	}


	/*
	 * Import
	 */

	/**
	 * Open the CSV of a downloaded file
	 *
	 * The CDS sends a zip with one CSV for each group of variables (temperature, precipitation and pressure, wind,
	 * radiation, soil water), all with the same hours. Their columns are joined in one CSV, in the temporary
	 * directory: valid_time, latitude, longitude, then the variables.
	 *
	 * @param	string	$file		Downloaded file (zip, or one CSV)
	 * @param	string	$tmpfile	Joined CSV to delete after the import ('' if none)
	 * @return	resource|false		Handle of the CSV
	 */
	private function openCsv(string $file, string &$tmpfile)
	{
		global $conf, $langs;

		$tmpfile = '';
		$head = (string) file_get_contents($file, false, null, 0, 4);
		if (substr($head, 0, 2) !== 'PK') {
			return fopen($file, 'r');
		}

		$zip = new ZipArchive();
		if ($zip->open($file) !== true) {
			$this->error = $langs->trans('WeatherFileUnreadable', basename($file));
			return false;
		}
		$streams = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$entry = (string) $zip->getNameIndex($i);
			if (preg_match('/\.csv$/i', $entry)) {
				$stream = $zip->getStream($entry);
				if ($stream !== false) {
					$streams[] = $stream;
				}
			}
		}
		$closeall = static function () use (&$streams, $zip): void {
			foreach ($streams as $stream) {
				fclose($stream);
			}
			$zip->close();
		};
		if (!count($streams)) {
			$closeall();
			$this->error = $langs->trans('WeatherFileUnreadable', basename($file));
			return false;
		}

		// Columns of each CSV: time, latitude and longitude are taken from the first one
		$parts = array();
		$header = array('valid_time', 'latitude', 'longitude');
		foreach ($streams as $k => $stream) {
			$h = fgetcsv($stream, 0, ',', '"', '');
			$h = (is_array($h) ? $h : array());
			$cols = self::csvColumns($h);
			if (!isset($cols['time'])) {
				$closeall();
				$this->error = $langs->trans('WeatherCsvUnknown', dol_trunc(implode(',', $h), 200));
				return false;
			}
			$vars = array();
			foreach ($h as $i => $name) {
				if ($i != $cols['time'] && $i !== ($cols['lat'] ?? null) && $i !== ($cols['lon'] ?? null)) {
					$vars[$i] = (string) $name;
					$header[] = (string) $name;
				}
			}
			$parts[$k] = array('cols' => $cols, 'vars' => $vars);
		}

		$tmpdir = $conf->dolifield->dir_temp;
		dol_mkdir($tmpdir);
		$tmpfile = $tmpdir.'/weather_'.bin2hex(random_bytes(8)).'.csv';
		$out = fopen($tmpfile, 'wb');
		if ($out === false) {
			$closeall();
			$this->error = $langs->trans('ErrorFailToCreateFile', $tmpfile);
			$tmpfile = '';
			return false;
		}
		fputcsv($out, $header, ',', '"', '');
		$error = '';
		while (true) {
			$line = null;
			$time = '';
			$ended = 0;
			foreach ($streams as $k => $stream) {
				$row = fgetcsv($stream, 0, ',', '"', '');
				if ($row === false) {
					$ended++;
					continue;
				}
				$cols = $parts[$k]['cols'];
				$rowtime = trim((string) ($row[$cols['time']] ?? ''));
				if ($line === null) {
					$time = $rowtime;
					$line = array($rowtime, (string) ($row[$cols['lat'] ?? -1] ?? ''), (string) ($row[$cols['lon'] ?? -1] ?? ''));
				} elseif ($rowtime !== $time) {
					$error = $time.' / '.$rowtime;
					break 2;
				}
				foreach ($parts[$k]['vars'] as $i => $name) {
					$line[] = (string) ($row[$i] ?? '');
				}
			}
			if ($ended == count($streams)) {
				break;
			}
			if ($ended > 0) {
				$error = $time;
				break;
			}
			fputcsv($out, $line, ',', '"', '');
		}
		fclose($out);
		$closeall();
		if ($error !== '') {
			@unlink($tmpfile);
			$tmpfile = '';
			$this->error = $langs->trans('WeatherCsvNotAligned', $error);
			return false;
		}
		return fopen($tmpfile, 'r');
	}

	/**
	 * Columns of the CSV of ERA5-Land, from the header
	 *
	 * @param	string[]	$header		Header
	 * @return	array<string,int>		Index of time, lat, lon, t2m, d2m, tp, u10, v10, ssrd, swvl1, sp
	 */
	private static function csvColumns(array $header): array
	{
		$aliases = array(
			'time' => array('valid_time', 'time', 'date'),
			'lat' => array('latitude', 'lat'),
			'lon' => array('longitude', 'lon'),
			't2m' => array('t2m', '2m_temperature'),
			'd2m' => array('d2m', '2m_dewpoint_temperature'),
			'tp' => array('tp', 'total_precipitation'),
			'u10' => array('u10', '10m_u_component_of_wind'),
			'v10' => array('v10', '10m_v_component_of_wind'),
			'ssrd' => array('ssrd', 'surface_solar_radiation_downwards'),
			'swvl1' => array('swvl1', 'volumetric_soil_water_level_1'),
			'sp' => array('sp', 'surface_pressure'),
		);
		$cols = array();
		foreach ($header as $i => $name) {
			$name = strtolower(trim((string) $name, " \t\r\n\"\xEF\xBB\xBF"));
			foreach ($aliases as $key => $names) {
				if (!isset($cols[$key]) && in_array($name, $names, true)) {
					$cols[$key] = $i;
				}
			}
		}
		return $cols;
	}

	/**
	 * Time of a line of the CSV (UTC)
	 *
	 * @param	string	$value	Value of the time column
	 * @return	int|null		Timestamp, null if not readable
	 */
	private static function csvTime(string $value): ?int
	{
		$value = trim($value);
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $value, $m)) {
			return gmmktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[3], (int) $m[1]);
		}
		return null;
	}

	/**
	 * Read a number of the CSV
	 *
	 * @param	array<int,string>	$row	Line
	 * @param	array<string,int>	$cols	Columns
	 * @param	string				$key	Column key
	 * @return	float|null
	 */
	private static function csvNumber(array $row, array $cols, string $key): ?float
	{
		if (!isset($cols[$key]) || !isset($row[$cols[$key]])) {
			return null;
		}
		$value = trim((string) $row[$cols[$key]]);
		if ($value === '' || !is_numeric($value)) {
			return null;
		}
		return (float) $value;
	}

	/**
	 * Tell if precipitation and radiation are accumulated from 00 UTC (convention of ERA5-Land) or hourly
	 *
	 * Accumulated series never decrease during the day, except at 01 UTC when they restart. The radiation of an
	 * hourly series decreases every afternoon.
	 *
	 * @param	resource			$fp		CSV, after the header
	 * @param	array<string,int>	$cols	Columns
	 * @return	bool						True if accumulated
	 */
	private static function csvIsAccumulated($fp, array $cols): bool
	{
		$key = (isset($cols['ssrd']) ? 'ssrd' : 'tp');
		$prev = null;
		$prevtime = null;
		$decrease = 0;
		$compared = 0;
		$n = 0;
		while ($n < 2000 && ($row = fgetcsv($fp, 0, ',', '"', '')) !== false) {
			$n++;
			$time = self::csvTime((string) ($row[$cols['time']] ?? ''));
			$value = self::csvNumber($row, $cols, $key);
			if ($time !== null && $value !== null && $prev !== null && $prevtime === $time - 3600 && (int) gmdate('G', $time) != 1) {
				$compared++;
				if ($value < $prev - 1e-9) {
					$decrease++;
				}
			}
			$prev = $value;
			$prevtime = $time;
		}
		return ($compared > 0 && $decrease <= $compared * 0.01);
	}

	/**
	 * Load a downloaded file of ERA5-Land: daily values of all the days, hourly values of the retained months
	 *
	 * The days of the file replace those already loaded.
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @param	string				$file		Downloaded file (zip or CSV)
	 * @return	int								Number of days loaded, <0 if error
	 */
	public function importEra5File(array $station, string $file): int
	{
		global $langs;

		$tmpfile = '';
		$fp = $this->openCsv($file, $tmpfile);
		if ($fp === false) {
			return -1;
		}
		$header = fgetcsv($fp, 0, ',', '"', '');
		$cols = self::csvColumns(is_array($header) ? $header : array());
		if (!isset($cols['time']) || !isset($cols['t2m']) || !isset($cols['tp'])) {
			fclose($fp);
			if ($tmpfile !== '') {
				@unlink($tmpfile);
			}
			$this->error = $langs->trans('WeatherCsvUnknown', dol_trunc(implode(',', is_array($header) ? $header : array()), 200));
			return -1;
		}
		$datastart = ftell($fp);
		$accumulated = self::csvIsAccumulated($fp, $cols);
		fseek($fp, $datastart);

		$months = getDolGlobalInt('DOLIFIELD_WEATHER_HOURLY_MONTHS', 13);
		$hourlyfrom = ($months > 0 ? dol_time_plus_duree(dol_now(), -$months, 'm') : 0);

		$days = array();
		$hourly = array();
		$prev = array('tp' => null, 'ssrd' => null, 'time' => null);
		$gridlat = null;
		$gridlon = null;
		$mintime = null;
		$maxtime = null;
		while (($row = fgetcsv($fp, 0, ',', '"', '')) !== false) {
			$time = self::csvTime((string) ($row[$cols['time']] ?? ''));
			if ($time === null) {
				continue;
			}
			if ($gridlat === null) {
				$gridlat = self::csvNumber($row, $cols, 'lat');
				$gridlon = self::csvNumber($row, $cols, 'lon');
			}
			$mintime = ($mintime === null ? $time : min($mintime, $time));
			$maxtime = ($maxtime === null ? $time : max($maxtime, $time));

			// Instantaneous values (day of the hour)
			$t = self::csvNumber($row, $cols, 't2m');
			$td = self::csvNumber($row, $cols, 'd2m');
			if ($t !== null && $t > 150) {
				$t -= 273.15;
			}
			if ($td !== null && $td > 150) {
				$td -= 273.15;
			}
			$rh = ($t !== null && $td !== null ? self::relativeHumidity($t, $td) : null);
			$u = self::csvNumber($row, $cols, 'u10');
			$v = self::csvNumber($row, $cols, 'v10');
			$wind = ($u !== null && $v !== null ? sqrt($u * $u + $v * $v) : null);
			$winddir = ($u !== null && $v !== null && $wind > 0 ? fmod(rad2deg(atan2(-$u, -$v)) + 360, 360) : null);
			$sw = self::csvNumber($row, $cols, 'swvl1');
			$sp = self::csvNumber($row, $cols, 'sp');
			if ($sp !== null) {
				$sp = $sp / 1000;
			}

			// Accumulated values: those of the hour that ends at this time
			$tp = self::csvNumber($row, $cols, 'tp');
			$ssrd = self::csvNumber($row, $cols, 'ssrd');
			if ($accumulated) {
				$first = ((int) gmdate('G', $time) == 1);
				$contiguous = ($prev['time'] === $time - 3600);
				$tpraw = $tp;
				$ssrdraw = $ssrd;
				$tp = ($tp === null ? null : ($first ? $tp : ($contiguous && $prev['tp'] !== null ? $tp - $prev['tp'] : null)));
				$ssrd = ($ssrd === null ? null : ($first ? $ssrd : ($contiguous && $prev['ssrd'] !== null ? $ssrd - $prev['ssrd'] : null)));
				$prev = array('tp' => $tpraw, 'ssrd' => $ssrdraw, 'time' => $time);
			}
			$precip = ($tp === null ? null : max(0.0, $tp * 1000));		// m -> mm
			$radj = ($ssrd === null ? null : max(0.0, $ssrd));			// J/m2 in the hour

			$day = gmdate('Y-m-d', $time);
			$dayacc = gmdate('Y-m-d', $time - 3600);
			if (!isset($days[$day])) {
				$days[$day] = self::emptyDay();
			}
			if (!isset($days[$dayacc])) {
				$days[$dayacc] = self::emptyDay();
			}
			$d = &$days[$day];
			if ($t !== null) {
				$d['n']++;
				$d['tsum'] += $t;
				$d['tmin'] = ($d['tmin'] === null ? $t : min($d['tmin'], $t));
				$d['tmax'] = ($d['tmax'] === null ? $t : max($d['tmax'], $t));
			}
			if ($td !== null) {
				$d['tdsum'] += $td;
				$d['ntd']++;
			}
			if ($rh !== null) {
				$d['rhsum'] += $rh;
				$d['nrh']++;
				$d['rhmin'] = ($d['rhmin'] === null ? $rh : min($d['rhmin'], $rh));
				$d['rhmax'] = ($d['rhmax'] === null ? $rh : max($d['rhmax'], $rh));
			}
			if ($wind !== null) {
				$d['wsum'] += $wind;
				$d['nw']++;
				$d['wmax'] = ($d['wmax'] === null ? $wind : max($d['wmax'], $wind));
			}
			if ($sw !== null) {
				$d['swsum'] += $sw;
				$d['nsw']++;
			}
			if ($sp !== null) {
				$d['spsum'] += $sp;
				$d['nsp']++;
			}
			unset($d);
			$a = &$days[$dayacc];
			if ($precip !== null) {
				$a['precip'] += $precip;
				$a['nprecip']++;
			}
			if ($radj !== null) {
				$a['rad'] += $radj;
				$a['nrad']++;
			}
			unset($a);

			if ($time >= $hourlyfrom) {
				$hourly[] = array($time, $t, $td, $rh, $precip, $wind, $winddir, ($radj === null ? null : $radj / 3600), $sw, $sp);
			}
		}
		fclose($fp);
		if ($tmpfile !== '') {
			@unlink($tmpfile);
		}
		if ($mintime === null || $maxtime === null) {
			$this->error = $langs->trans('WeatherFileEmpty');
			return -1;
		}

		// Only the days of the period of the file (the accumulated values add the day before the first hour)
		$firstday = gmdate('Y-m-d', $mintime);
		$lastday = gmdate('Y-m-d', $maxtime);
		foreach (array_keys($days) as $day) {
			if ($day < $firstday || $day > $lastday) {
				unset($days[$day]);
			}
		}
		ksort($days);

		$stationid = (int) $station['id'];
		$this->db->begin();
		$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_daily WHERE fk_station = ".$stationid." AND kind = ".self::KIND_REANALYSIS;
		$sql .= " AND day >= '".$this->db->escape($firstday)."' AND day <= '".$this->db->escape($lastday)."'";
		$ok = (bool) $this->db->query($sql);
		$values = array();
		foreach ($days as $day => $d) {
			if ($d['n'] == 0) {
				continue;
			}
			$values[] = "(".$stationid.", ".self::KIND_REANALYSIS.", '".$this->db->escape($day)."', "
				.self::sqlNum($d['tmin']).", ".self::sqlNum($d['tmax']).", ".self::sqlNum($d['tsum'] / $d['n']).", "
				.self::sqlNum($d['ntd'] ? $d['tdsum'] / $d['ntd'] : null).", "
				.self::sqlNum($d['rhmin']).", ".self::sqlNum($d['rhmax']).", ".self::sqlNum($d['nrh'] ? $d['rhsum'] / $d['nrh'] : null).", "
				// A day without its 24 hours of precipitation (end of the file) is completed by the next update
				.self::sqlNum($d['nprecip'] == 24 ? $d['precip'] : null).", "
				.self::sqlNum($d['nw'] ? $d['wsum'] / $d['nw'] : null).", ".self::sqlNum($d['wmax']).", "
				.self::sqlNum($d['nrad'] == 24 ? $d['rad'] / 1000000 : null).", "
				.self::sqlNum($d['nsw'] ? $d['swsum'] / $d['nsw'] : null, 4).", ".self::sqlNum($d['nsp'] ? $d['spsum'] / $d['nsp'] : null).", "
				.$d['n'].")";
			if (count($values) >= 500) {
				$ok = $ok && $this->insertDaily($values);
				$values = array();
			}
		}
		if (count($values)) {
			$ok = $ok && $this->insertDaily($values);
		}

		if ($ok && count($hourly)) {
			$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_hourly WHERE fk_station = ".$stationid." AND kind = ".self::KIND_REANALYSIS;
			$sql .= " AND date_utc >= '".$this->db->idate($hourly[0][0], 'gmt')."' AND date_utc <= '".$this->db->idate($maxtime, 'gmt')."'";
			$ok = (bool) $this->db->query($sql);
			$values = array();
			foreach ($hourly as $h) {
				$values[] = "(".$stationid.", ".self::KIND_REANALYSIS.", '".$this->db->idate($h[0], 'gmt')."', "
					.self::sqlNum($h[1]).", ".self::sqlNum($h[2]).", ".self::sqlNum($h[3]).", ".self::sqlNum($h[4]).", "
					.self::sqlNum($h[5]).", ".self::sqlNum($h[6]).", ".self::sqlNum($h[7]).", ".self::sqlNum($h[8], 4).", ".self::sqlNum($h[9]).")";
				if (count($values) >= 500) {
					$ok = $ok && $this->insertHourly($values);
					$values = array();
				}
			}
			if (count($values)) {
				$ok = $ok && $this->insertHourly($values);
			}
		}
		if (!$ok) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}

		// Period loaded and position of the grid point given by the file
		$fields = array();
		$sql = "SELECT MIN(day) as dmin, MAX(day) as dmax FROM ".$this->db->prefix()."dolifield_weather_daily WHERE fk_station = ".$stationid." AND kind = ".self::KIND_REANALYSIS;
		$sql .= " AND precip IS NOT NULL";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$fields['data_from'] = ($obj->dmin ? (string) $obj->dmin : null);
			$fields['data_to'] = ($obj->dmax ? (string) $obj->dmax : null);
		}
		if ($gridlat !== null && $gridlon !== null) {
			$fields['latitude'] = (float) $gridlat;
			$fields['longitude'] = (float) $gridlon;
		}
		if (count($fields) && !$this->updateStation($stationid, $fields)) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		dol_syslog(__METHOD__.' station='.$stationid.' days='.count($days).' hourly='.count($hourly).' accumulated='.(int) $accumulated);
		return count($days);
	}

	/**
	 * Empty accumulator of a day
	 *
	 * @return	array<string,mixed>
	 */
	private static function emptyDay(): array
	{
		return array(
			'n' => 0, 'tsum' => 0.0, 'tmin' => null, 'tmax' => null,
			'tdsum' => 0.0, 'ntd' => 0,
			'rhsum' => 0.0, 'nrh' => 0, 'rhmin' => null, 'rhmax' => null,
			'wsum' => 0.0, 'nw' => 0, 'wmax' => null,
			'swsum' => 0.0, 'nsw' => 0, 'spsum' => 0.0, 'nsp' => 0,
			'precip' => 0.0, 'nprecip' => 0, 'rad' => 0.0, 'nrad' => 0,
		);
	}

	/**
	 * Relative humidity from temperature and dew point (Magnus formula)
	 *
	 * @param	float	$t		Temperature, degrees C
	 * @param	float	$td		Dew point, degrees C
	 * @return	float			Relative humidity, percent
	 */
	public static function relativeHumidity(float $t, float $td): float
	{
		$rh = 100 * exp(17.625 * $td / (243.04 + $td)) / exp(17.625 * $t / (243.04 + $t));
		return min(100.0, max(0.0, $rh));
	}

	/**
	 * Number for SQL
	 *
	 * @param	float|int|null	$value		Value
	 * @param	int				$decimals	Decimals
	 * @return	string
	 */
	private static function sqlNum($value, int $decimals = 3): string
	{
		if ($value === null || is_nan((float) $value) || is_infinite((float) $value)) {
			return 'NULL';
		}
		return number_format((float) $value, $decimals, '.', '');
	}

	/**
	 * Insert daily lines
	 *
	 * @param	string[]	$values		Lines
	 * @return	bool
	 */
	private function insertDaily(array $values): bool
	{
		$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_daily (fk_station, kind, day, tmin, tmax, tmean, dewpoint, rh_min, rh_max, rh_mean,";
		$sql .= " precip, wind_mean, wind_max, radiation, soil_water, pressure, nb_hours) VALUES ".implode(', ', $values);
		return (bool) $this->db->query($sql);
	}

	/**
	 * Insert hourly lines
	 *
	 * @param	string[]	$values		Lines
	 * @return	bool
	 */
	private function insertHourly(array $values): bool
	{
		$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_hourly (fk_station, kind, date_utc, temp, dewpoint, rh, precip,";
		$sql .= " wind_speed, wind_dir, radiation, soil_water, pressure) VALUES ".implode(', ', $values);
		return (bool) $this->db->query($sql);
	}

	/**
	 * Remove the hourly values of the reanalysis older than the months set in the setup (0 = keep all)
	 *
	 * The downloaded files stay in the documents and can be loaded again.
	 *
	 * @return	int		Number of lines removed, <0 if error
	 */
	public function purgeHourly(): int
	{
		$months = getDolGlobalInt('DOLIFIELD_WEATHER_HOURLY_MONTHS', 13);
		if ($months <= 0) {
			return 0;
		}
		$limit = dol_time_plus_duree(dol_now(), -$months, 'm');
		$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_hourly WHERE kind = ".self::KIND_REANALYSIS;
		$sql .= " AND date_utc < '".$this->db->idate($limit, 'gmt')."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->affected_rows($resql);
	}


	/*
	 * Scheduled job
	 */

	/**
	 * Directory of the downloaded files of a weather point
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @return	string
	 */
	public static function archiveDir(array $station): string
	{
		global $conf;

		return $conf->dolifield->dir_output.'/weather/'.dol_sanitizeFileName($station['source']).'/'.dol_sanitizeFileName($station['code']);
	}

	/**
	 * Scheduled job: weather points of the plots, requests of the history and of the updates, load of the results
	 *
	 * @return	int		0 if OK, <>0 if error (message in $this->error and $this->output)
	 */
	public function cronUpdate(): int
	{
		global $conf, $langs;

		$langs->loadLangs(array('errors', 'dolifield@dolifield'));
		$this->output = '';
		$this->error = '';
		$nberror = 0;

		if (getDolGlobalString('DOLIFIELD_CDS_API_KEY') === '') {
			$this->output = $langs->trans('WeatherCdsKeyMissingAdmin');
			return 0;
		}

		$nblinks = $this->syncPlots();
		if ($nblinks < 0) {
			$this->output = $this->error;
			return 1;
		}
		$stations = $this->getStations(true);
		if ($stations === false) {
			$this->output = $this->error;
			return 1;
		}

		$lines = array();
		$nbrequests = 0;
		$now = dol_now();
		$lastavailable = dol_print_date(dol_time_plus_duree($now, -self::ERA5LAND_DELAY_DAYS, 'd'), '%Y-%m-%d', 'gmt');
		$startyear = getDolGlobalInt('DOLIFIELD_WEATHER_START_YEAR', 1991);
		foreach ($stations as $station) {
			if ($station['source'] != self::SOURCE_ERA5LAND) {
				continue;
			}
			$name = $station['label'];

			// Request sent: check it, then download and load the result
			if ($station['history_status'] == self::HISTORY_REQUESTED && $station['history_job'] !== '') {
				$status = $this->jobStatus($station['history_job']);
				if ($status === false) {
					$nberror++;
					$lines[] = $name.': '.$this->error;
					continue;
				}
				if (in_array($status, array('accepted', 'running'))) {
					$lines[] = $name.': '.$langs->trans('WeatherJobWaiting', $status);
					continue;
				}
				if ($status != 'successful') {
					$this->stationError($station, $langs->trans('WeatherJobFailed', $status));
					$nberror++;
					$lines[] = $name.': '.$langs->trans('WeatherJobFailed', $status);
					continue;
				}
				$file = self::archiveDir($station).'/era5land_'.$station['history_job_from'].'_'.$station['history_job_to'].'.zip';
				if (!$this->downloadResult($station['history_job'], $file)) {
					$this->stationError($station, $this->error, true);
					$nberror++;
					$lines[] = $name.': '.$this->error;
					continue;
				}
				$nbdays = $this->importEra5File($station, $file);
				if ($nbdays < 0) {
					$this->stationError($station, $this->error, true);
					$nberror++;
					$lines[] = $name.': '.$this->error;
					continue;
				}
				$this->updateStation($station['id'], array('history_status' => self::HISTORY_LOADED, 'history_job' => null,
					'date_last_load' => $this->db->idate($now), 'nb_errors' => 0, 'last_error' => null));
				$lines[] = $name.': '.$langs->trans('WeatherDaysLoaded', $nbdays, $station['history_job_from'], $station['history_job_to']);
				continue;
			}

			// New request: the whole history, or the last days
			if ($nbrequests >= self::MAX_REQUESTS_PER_RUN) {
				continue;
			}
			if ($station['history_status'] == self::HISTORY_ERROR) {
				$wait = min(24, 6 * max(1, $station['nb_errors'])) * 3600;
				if ($station['date_last_request'] > $now - $wait) {
					continue;
				}
			}
			if ($station['data_to'] === '') {
				$from = sprintf('%04d-01-01', $startyear);
			} else {
				if ($station['date_last_request'] > $now - self::UPDATE_EVERY_HOURS * 3600 || $station['data_to'] >= $lastavailable) {
					continue;
				}
				$from = dol_print_date(dol_time_plus_duree(dol_stringtotime($station['data_to'].' 00:00:00', 1), -self::ERA5LAND_OVERLAP_DAYS, 'd'), '%Y-%m-%d', 'gmt');
			}
			$jobid = $this->submitEra5($station, $from, $lastavailable);
			if ($jobid === false) {
				$this->stationError($station, $this->error);
				$nberror++;
				$lines[] = $name.': '.$this->error;
				continue;
			}
			$nbrequests++;
			$this->updateStation($station['id'], array('history_status' => self::HISTORY_REQUESTED, 'history_job' => $jobid,
				'history_job_from' => $from, 'history_job_to' => $lastavailable, 'date_last_request' => $this->db->idate($now)));
			$lines[] = $name.': '.$langs->trans('WeatherJobSent', $from, $lastavailable);
		}

		// Hourly values beyond the months kept, once a day
		if (getDolGlobalString('DOLIFIELD_WEATHER_LAST_PURGE') != dol_print_date($now, '%Y-%m-%d')) {
			$nbpurged = $this->purgeHourly();
			if ($nbpurged >= 0) {
				dolibarr_set_const($this->db, 'DOLIFIELD_WEATHER_LAST_PURGE', dol_print_date($now, '%Y-%m-%d'), 'chaine', 0, '', $conf->entity);
				if ($nbpurged > 0) {
					$lines[] = $langs->trans('WeatherHourlyPurged', $nbpurged);
				}
			}
		}

		$this->output = $langs->trans('WeatherPoints', count($stations)).(count($lines) ? "\n".implode("\n", $lines) : '');
		if ($nberror) {
			$this->error = $this->output;
		}
		return ($nberror ? 1 : 0);
	}

	/**
	 * Save an error on a weather point
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @param	string				$message	Error
	 * @param	bool				$keepjob	The request is done on the CDS: keep it, so that the next runs try again
	 *										the download and the load (the results stay on the CDS for some days)
	 * @return	void
	 */
	private function stationError(array $station, string $message, bool $keepjob = false): void
	{
		$nberrors = $station['nb_errors'] + 1;
		if ($keepjob && $nberrors < self::MAX_DOWNLOAD_ERRORS) {
			$this->updateStation($station['id'], array('nb_errors' => $nberrors, 'last_error' => dol_trunc($message, 1000)));
			return;
		}
		$this->updateStation($station['id'], array('history_status' => self::HISTORY_ERROR, 'history_job' => null,
			'nb_errors' => $nberrors, 'last_error' => dol_trunc($message, 1000)));
	}


	/*
	 * Observations of the stations: ItaliaMeteo MeteoHub, open data (CC BY 4.0, no account: about the last 10 days)
	 */

	/**
	 * The stations of MeteoHub are used (setup, on by default)
	 *
	 * @return	bool
	 */
	public static function meteohubEnabled(): bool
	{
		return (getDolGlobalString('DOLIFIELD_METEOHUB_ENABLED', '1') !== '0');
	}

	/**
	 * Maximum distance between a plot and its station, from the setup
	 *
	 * @return	float	km
	 */
	public static function meteohubMaxKm(): float
	{
		$value = str_replace(',', '.', getDolGlobalString('DOLIFIELD_METEOHUB_MAX_KM'));
		return (is_numeric($value) && (float) $value >= 1 ? min(50.0, (float) $value) : 15.0);
	}

	/**
	 * Attribution of the networks of MeteoHub used by the stations (saved at the last search)
	 *
	 * @return	array<string,string>	By network
	 */
	public static function meteohubAttributions(): array
	{
		$list = json_decode(getDolGlobalString('DOLIFIELD_METEOHUB_ATTRIBUTIONS'), true);
		return (is_array($list) ? $list : array());
	}

	/**
	 * Call of the API of MeteoHub (open services, no account)
	 *
	 * @param	string					$path		Path after /api/
	 * @param	array<string,string>	$params		Parameters of the query
	 * @param	int						$httpcode	HTTP code of the answer
	 * @return	mixed						Decoded JSON, false if error (message in $this->error)
	 */
	private function meteohubCall(string $path, array $params, int &$httpcode = 0)
	{
		global $langs;

		$url = self::METEOHUB_URL.$path.(count($params) ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 120);
		curl_setopt($ch, CURLOPT_ENCODING, '');
		if (getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER')) {
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, array('Accept: application/json'));
		curl_setopt($ch, CURLOPT_USERAGENT, self::metnoUserAgent());
		$response = curl_exec($ch);
		$httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlerror = curl_error($ch);
		unset($ch);

		dol_syslog(__METHOD__.' '.$path.' http_code='.$httpcode);
		if ($response === false || $httpcode == 0) {
			$this->error = $langs->trans('WeatherMeteohubError', $curlerror);
			return false;
		}
		$data = json_decode((string) $response, true);
		if ($httpcode != 200) {
			$this->error = $langs->trans('WeatherMeteohubError', 'HTTP '.$httpcode.(is_string($data) ? ' '.dol_trunc($data, 200) : ''));
			return false;
		}
		if ($data === null) {
			$this->error = $langs->trans('WeatherMeteohubError', 'JSON');
			return false;
		}
		return $data;
	}

	/**
	 * Networks of stations of MeteoHub with an open licence (CC BY) and a known area
	 *
	 * @return	array<string,array{attribution:string,box:array{0:float,1:float,2:float,3:float}}>|false	By id: attribution
	 *																	and box (lonmin, latmin, lonmax, latmax), false if error
	 */
	public function meteohubNetworks()
	{
		global $langs;

		$data = $this->meteohubCall('datasets', array('licenceSpecs' => 'true'));
		if ($data === false) {
			return false;
		}
		if (!is_array($data)) {
			$this->error = $langs->trans('WeatherMeteohubError', 'datasets');
			return false;
		}
		$result = array();
		foreach ($data as $ds) {
			if (!is_array($ds) || ($ds['category'] ?? '') !== 'OBS' || ($ds['group_license'] ?? '') !== self::METEOHUB_LICENCE_GROUP
				|| empty($ds['is_public']) || in_array((string) ($ds['id'] ?? ''), self::METEOHUB_EXCLUDED_NETWORKS, true)) {
				continue;
			}
			// Area: the box of the polygon (WKT "POLYGON ((lon lat, ...))")
			if (!preg_match_all('/(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)/', (string) ($ds['bounding'] ?? ''), $m) || !count($m[1])) {
				continue;
			}
			$lons = array_map('floatval', $m[1]);
			$lats = array_map('floatval', $m[2]);
			$attribution = trim((string) ($ds['attribution_description'] ?? ''));
			$result[(string) $ds['id']] = array(
				'attribution' => ($attribution !== '' ? $attribution : (string) ($ds['attribution'] ?? $ds['id'])),
				'box' => array(min($lons), min($lats), max($lons), max($lats)),
			);
		}
		return $result;
	}

	/**
	 * Time of a value of MeteoHub (UTC)
	 *
	 * @param	string	$value	Time (2026-12-02T00:05:00)
	 * @return	?int			Timestamp, null if not valid
	 */
	private static function meteohubTime(string $value): ?int
	{
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/', $value, $m)) {
			return null;
		}
		return gmmktime((int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), (int) $m[2], (int) $m[3], (int) $m[1]);
	}

	/**
	 * Seconds of accumulation of a product of MeteoHub (time range "1,0,300": 5 minutes)
	 *
	 * @param	array<string,mixed>	$prod	Product
	 * @return	int
	 */
	private static function meteohubStep(array $prod): int
	{
		$trange = explode(',', (string) ($prod['trange'] ?? ''));
		return (int) ($trange[2] ?? 0);
	}

	/**
	 * Query of a period for MeteoHub
	 *
	 * @param	int		$from	Start (timestamp)
	 * @param	int		$to		End (timestamp)
	 * @return	string
	 */
	private static function meteohubQuery(int $from, int $to): string
	{
		return 'reftime:>='.gmdate('Y-m-d H:i', $from).',<='.gmdate('Y-m-d H:i', $to).';license:'.self::METEOHUB_LICENCE_GROUP;
	}

	/**
	 * Link each plot to the nearest station of MeteoHub that measures temperature and precipitation, within the
	 * distance of the setup
	 *
	 * The grid point of ERA5-Land stays the first point of the plot (history, forecasts); the station adds the
	 * measured values. The search runs again once a week, or when the plots or the distance change.
	 *
	 * @param	bool	$force	Search even if not due
	 * @return	int				Plots with a station, -1 if error (the links are kept), -2 if the search was not due
	 */
	public function syncObservedStations(bool $force = false): int
	{
		global $conf;

		if (!self::meteohubEnabled()) {
			$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_plot WHERE entity = ".((int) $conf->entity);
			$sql .= " AND fk_station IN (SELECT s.rowid FROM ".$this->db->prefix()."dolifield_weather_station as s WHERE s.source = '".$this->db->escape(self::SOURCE_METEOHUB)."')";
			if (!$this->db->query($sql) || !$this->refreshStationStatus()) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			return -2;
		}

		$plots = $this->getPlotPositions();
		if ($plots === false) {
			return -1;
		}
		$maxkm = self::meteohubMaxKm();
		$now = dol_now();
		$key = md5(json_encode($plots).'|'.$maxkm);
		if (!$force && getDolGlobalString('DOLIFIELD_METEOHUB_SEARCH_KEY') === $key
			&& getDolGlobalInt('DOLIFIELD_METEOHUB_SEARCH_DATE') > $now - self::METEOHUB_SEARCH_EVERY_DAYS * 86400) {
			return -2;
		}

		$best = array();
		$attributions = array();
		if (count($plots)) {
			$networks = $this->meteohubNetworks();
			if ($networks === false) {
				return -1;
			}
			$buffer = $maxkm / 111.0;
			// Plots inside the area of each network
			$bynet = array();
			foreach ($plots as $plotid => $pos) {
				foreach ($networks as $net => $info) {
					$b = $info['box'];
					$lonbuffer = $buffer / max(0.2, cos(deg2rad($pos['lat'])));
					if ($pos['lon'] >= $b[0] - $lonbuffer && $pos['lon'] <= $b[2] + $lonbuffer && $pos['lat'] >= $b[1] - $buffer && $pos['lat'] <= $b[3] + $buffer) {
						$bynet[$net][$plotid] = $pos;
					}
				}
			}
			// Stations of each network around its plots, with what they measured in the last hours
			$query = self::meteohubQuery($now - self::METEOHUB_SEARCH_HOURS * 3600, $now);
			foreach ($bynet as $net => $netplots) {
				$lats = array_column($netplots, 'lat');
				$lons = array_column($netplots, 'lon');
				$lonbuffer = $buffer / max(0.2, cos(deg2rad(max(array_map('abs', $lats)))));
				$data = $this->meteohubCall('observations', array(
					'networks' => $net,
					'q' => $query,
					'lonmin' => sprintf('%.4F', min($lons) - $lonbuffer),
					'latmin' => sprintf('%.4F', min($lats) - $buffer),
					'lonmax' => sprintf('%.4F', max($lons) + $lonbuffer),
					'latmax' => sprintf('%.4F', max($lats) + $buffer),
				));
				if ($data === false) {
					return -1;
				}
				foreach ((is_array($data) && isset($data['data']) && is_array($data['data']) ? $data['data'] : array()) as $item) {
					$stat = (is_array($item['stat'] ?? null) ? $item['stat'] : array());
					if (!isset($stat['lat'], $stat['lon']) || !is_numeric($stat['lat']) || !is_numeric($stat['lon'])) {
						continue;
					}
					$vars = array();
					foreach ((is_array($item['prod'] ?? null) ? $item['prod'] : array()) as $prod) {
						$vars[(string) ($prod['var'] ?? '')] = true;
					}
					// Temperature and precipitation: the stations of the river level only, or of the rain only, are left out
					if (empty($vars['B12101']) || empty($vars['B13011'])) {
						continue;
					}
					$name = '';
					foreach ((is_array($stat['details'] ?? null) ? $stat['details'] : array()) as $detail) {
						if (($detail['var'] ?? '') === 'B01019') {
							$name = trim((string) $detail['val']);
						}
					}
					foreach ($netplots as $plotid => $pos) {
						$distance = self::distanceKm($pos['lat'], $pos['lon'], (float) $stat['lat'], (float) $stat['lon']);
						if ($distance <= $maxkm && (!isset($best[$plotid]) || $distance < $best[$plotid]['distance'])) {
							$best[$plotid] = array('net' => $net, 'lat' => (float) $stat['lat'], 'lon' => (float) $stat['lon'], 'name' => $name, 'distance' => $distance);
						}
					}
				}
			}
			foreach ($best as $s) {
				$attributions[$s['net']] = $networks[$s['net']]['attribution'];
			}
		}

		$this->db->begin();
		foreach ($plots as $plotid => $pos) {
			$keep = 0;
			if (isset($best[$plotid])) {
				$s = $best[$plotid];
				$code = $s['net'].'/'.sprintf('%.5F_%.5F', $s['lat'], $s['lon']);
				$keep = $this->getOrCreateStation(self::SOURCE_METEOHUB, $code, $s['lat'], $s['lon'], ($s['name'] !== '' ? $s['name'] : $code));
				if ($keep <= 0 || !$this->linkPlot($plotid, $keep, self::METEOHUB_PRIORITY, $s['distance'])) {
					$this->db->rollback();
					return -1;
				}
			}
			// Other stations of MeteoHub of the plot
			$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_plot";
			$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_plot = ".((int) $plotid)." AND fk_station <> ".((int) $keep);
			$sql .= " AND fk_station IN (SELECT s.rowid FROM ".$this->db->prefix()."dolifield_weather_station as s WHERE s.source = '".$this->db->escape(self::SOURCE_METEOHUB)."')";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
		}
		if (!$this->refreshStationStatus()) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		dolibarr_set_const($this->db, 'DOLIFIELD_METEOHUB_SEARCH_KEY', $key, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($this->db, 'DOLIFIELD_METEOHUB_SEARCH_DATE', (string) $now, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($this->db, 'DOLIFIELD_METEOHUB_ATTRIBUTIONS', json_encode($attributions + self::meteohubAttributions()), 'chaine', 0, '', $conf->entity);
		return count($best);
	}

	/**
	 * Load the last observations of a station of MeteoHub: hourly values (kept forever, the open service gives
	 * only the last days) and daily values of the days touched
	 *
	 * Each hour holds the values measured after the previous hour and up to it (mean; precipitation summed, given
	 * only when at least 80% of the steps of the hour arrived).
	 *
	 * @param	array<string,mixed>	$station	Weather point (source meteohub)
	 * @return	int		Hours loaded, -1 if error
	 */
	public function updateObservations(array $station): int
	{
		global $langs;

		$now = dol_now();
		if (!preg_match('/^([\w.-]+)\/(-?\d+\.\d+)_(-?\d+\.\d+)$/', (string) $station['code'], $m)) {
			$this->error = $langs->trans('WeatherMeteohubError', $station['code']);
			return -1;
		}
		$lat = (float) $m[2];
		$lon = (float) $m[3];
		// From the day before the last day loaded (late data), at most the days of the open service
		$from = $now - self::METEOHUB_OPEN_DAYS * 86400;
		if ($station['data_to'] !== '') {
			$from = max($from, (int) dol_stringtotime($station['data_to'].' 00:00:00', 1) - 86400);
		}
		$from = (int) (floor($from / 3600) * 3600);
		// Products of the station, by calls of some days (the minute after the end of a call starts the next one).
		// A small box around the station: the parameters lat and lon do not filter in every network.
		$box = array('lonmin' => sprintf('%.5F', $lon - 0.0005), 'latmin' => sprintf('%.5F', $lat - 0.0005), 'lonmax' => sprintf('%.5F', $lon + 0.0005), 'latmax' => sprintf('%.5F', $lat + 0.0005));
		$prods = array();
		for ($start = $from; $start < $now; $start += self::METEOHUB_DAYS_PER_CALL * 86400) {
			$end = min($now, $start + self::METEOHUB_DAYS_PER_CALL * 86400 - 60);
			$data = $this->meteohubCall('observations', array('networks' => $m[1], 'q' => self::meteohubQuery($start, $end)) + $box);
			if ($data === false) {
				$this->observationError($station, $this->error);
				return -1;
			}
			foreach ((is_array($data) && isset($data['data']) && is_array($data['data']) ? $data['data'] : array()) as $candidate) {
				$stat = $candidate['stat'] ?? array();
				if (isset($stat['lat'], $stat['lon']) && abs((float) $stat['lat'] - $lat) < 0.00002 && abs((float) $stat['lon'] - $lon) < 0.00002) {
					foreach ((is_array($candidate['prod'] ?? null) ? $candidate['prod'] : array()) as $prod) {
						$prods[] = $prod;
					}
					break;
				}
			}
		}

		// Values by hour (end of the hour)
		$fields = array('B12101' => 'temp', 'B12103' => 'dewpoint', 'B13003' => 'rh', 'B11002' => 'wind_speed', 'B11001' => 'wind_dir', 'B10004' => 'pressure');
		$hours = array();
		$precipstep = 0;
		foreach ($prods as $prod) {
			$var = (string) ($prod['var'] ?? '');
			if ($var === 'B13011') {
				// Precipitation: the product with the shortest accumulation (5 minutes, 30 minutes, 1 hour...)
				$step = self::meteohubStep($prod);
				if ($step > 0 && $step <= 3600 && 3600 % $step == 0 && ($precipstep == 0 || $step < $precipstep)) {
					$precipstep = $step;
				}
				continue;
			}
			if (!isset($fields[$var]) || !is_array($prod['val'] ?? null)) {
				continue;
			}
			foreach ($prod['val'] as $v) {
				$time = self::meteohubTime((string) ($v['ref'] ?? ''));
				if ($time === null || !isset($v['val']) || !is_numeric($v['val']) || (isset($v['rel']) && (int) $v['rel'] === 0)) {
					continue;
				}
				$value = (float) $v['val'];
				if ($fields[$var] == 'temp' || $fields[$var] == 'dewpoint') {
					$value -= 273.15;		// K -> degrees C
				} elseif ($fields[$var] == 'pressure') {
					$value /= 1000;			// Pa -> kPa
				}
				$hours[(int) (ceil($time / 3600) * 3600)][$fields[$var]][] = $value;
			}
		}
		foreach ($prods as $prod) {
			if ($precipstep == 0 || ($prod['var'] ?? '') !== 'B13011' || self::meteohubStep($prod) != $precipstep || !is_array($prod['val'] ?? null)) {
				continue;
			}
			foreach ($prod['val'] as $v) {
				$time = self::meteohubTime((string) ($v['ref'] ?? ''));
				if ($time !== null && isset($v['val']) && is_numeric($v['val']) && !(isset($v['rel']) && (int) $v['rel'] === 0)) {
					$hours[(int) (ceil($time / 3600) * 3600)]['precip'][] = max(0.0, (float) $v['val']);	// kg/m2 = mm
				}
			}
		}

		// Lines of the complete hours after the start
		$rows = array();
		foreach ($hours as $time => $h) {
			if ($time <= $from || $time > $now) {
				continue;
			}
			$mean = static function (string $f) use ($h): ?float {
				return (empty($h[$f]) ? null : array_sum($h[$f]) / count($h[$f]));
			};
			$dir = null;
			if (!empty($h['wind_dir'])) {
				$x = 0.0;
				$y = 0.0;
				foreach ($h['wind_dir'] as $deg) {
					$x += cos(deg2rad($deg));
					$y += sin(deg2rad($deg));
				}
				$dir = fmod(rad2deg(atan2($y, $x)) + 360, 360);
			}
			$precip = null;
			if (!empty($h['precip']) && count($h['precip']) >= 0.8 * 3600 / $precipstep) {
				$precip = array_sum($h['precip']);
			}
			$row = array('temp' => $mean('temp'), 'dewpoint' => $mean('dewpoint'), 'rh' => $mean('rh'), 'precip' => $precip,
				'wind_speed' => $mean('wind_speed'), 'wind_dir' => $dir, 'pressure' => $mean('pressure'));
			if ($row['rh'] === null && $row['temp'] !== null && $row['dewpoint'] !== null) {
				$row['rh'] = self::relativeHumidity($row['temp'], $row['dewpoint']);
			}
			if (count(array_filter($row, static function ($value): bool {
				return $value !== null;
			}))) {
				$rows[$time] = $row;
			}
		}
		ksort($rows);

		$this->db->begin();
		$ok = true;
		// The hours of the period are replaced only when the service answers with data (an empty answer keeps them)
		if (count($rows)) {
			$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_hourly WHERE fk_station = ".((int) $station['id'])." AND kind = ".self::KIND_OBSERVED;
			$sql .= " AND date_utc > '".$this->db->idate($from, 'gmt')."' AND date_utc <= '".$this->db->idate($now, 'gmt')."'";
			$ok = (bool) $this->db->query($sql);
		}
		$values = array();
		foreach ($rows as $time => $r) {
			$values[] = "(".((int) $station['id']).", ".self::KIND_OBSERVED.", '".$this->db->idate($time, 'gmt')."', ".self::sqlNum($r['temp']).", ".self::sqlNum($r['dewpoint']).", ".self::sqlNum($r['rh'])
				.", ".self::sqlNum($r['precip']).", ".self::sqlNum($r['wind_speed']).", ".self::sqlNum($r['wind_dir'], 1).", ".self::sqlNum($r['pressure']).", ".($r['precip'] === null ? 'NULL' : '1').")";
			if (count($values) >= 500) {
				$ok = $ok && $this->insertObservedHourly($values);
				$values = array();
			}
		}
		if (count($values)) {
			$ok = $ok && $this->insertObservedHourly($values);
		}
		$days = array();
		if ($ok && count($rows)) {
			$days = $this->aggregateObservedDays((int) $station['id'], gmdate('Y-m-d', $from), gmdate('Y-m-d', $now - 1));
			$ok = ($days !== false);
		}
		if (!$ok) {
			$this->error = ($this->error !== '' ? $this->error : $this->db->lasterror());
			$this->db->rollback();
			$this->observationError($station, $this->error);
			return -1;
		}
		$values = array('date_last_request' => $this->db->idate($now), 'nb_errors' => 0, 'last_error' => null);
		if (count($days)) {
			$first = min($days);
			$last = max($days);
			$values['data_from'] = ($station['data_from'] !== '' && $station['data_from'] < $first ? $station['data_from'] : $first);
			$values['data_to'] = ($station['data_to'] !== '' && $station['data_to'] > $last ? $station['data_to'] : $last);
			$values['date_last_load'] = $this->db->idate($now);
			$values['history_status'] = self::HISTORY_LOADED;
		}
		if (!$this->updateStation((int) $station['id'], $values)) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return count($rows);
	}

	/**
	 * Insert hourly observed lines
	 *
	 * @param	string[]	$values		Lines
	 * @return	bool
	 */
	private function insertObservedHourly(array $values): bool
	{
		$sql = "INSERT INTO ".$this->db->prefix()."dolifield_weather_hourly (fk_station, kind, date_utc, temp, dewpoint, rh, precip,";
		$sql .= " wind_speed, wind_dir, pressure, precip_hours) VALUES ".implode(', ', $values);
		return (bool) $this->db->query($sql);
	}

	/**
	 * Daily observed values of some days, from the hourly values (UTC day: the hours that end after midnight and up
	 * to the next midnight)
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	string	$from		First day (YYYY-MM-DD)
	 * @param	string	$to			Last day (YYYY-MM-DD)
	 * @return	string[]|false		Days with values, false if error
	 */
	private function aggregateObservedDays(int $stationid, string $from, string $to)
	{
		$start = (int) dol_stringtotime($from.' 00:00:00', 1);
		$end = (int) dol_stringtotime($to.' 00:00:00', 1) + 86400;
		$sql = "SELECT date_utc, temp, dewpoint, rh, precip, wind_speed, pressure FROM ".$this->db->prefix()."dolifield_weather_hourly";
		$sql .= " WHERE fk_station = ".((int) $stationid)." AND kind = ".self::KIND_OBSERVED;
		$sql .= " AND date_utc > '".$this->db->idate($start, 'gmt')."' AND date_utc <= '".$this->db->idate($end, 'gmt')."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$days = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$day = gmdate('Y-m-d', (int) $this->db->jdate($obj->date_utc, true) - 3600);
			foreach (array('temp', 'dewpoint', 'rh', 'precip', 'wind_speed', 'pressure') as $f) {
				if ($obj->$f !== null) {
					$days[$day][$f][] = (float) $obj->$f;
				}
			}
			$days[$day]['hours'] = ($days[$day]['hours'] ?? 0) + 1;
		}
		$this->db->free($resql);

		$sql = "DELETE FROM ".$this->db->prefix()."dolifield_weather_daily WHERE fk_station = ".((int) $stationid)." AND kind = ".self::KIND_OBSERVED;
		$sql .= " AND day >= '".$this->db->escape($from)."' AND day <= '".$this->db->escape($to)."'";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$values = array();
		foreach ($days as $day => $d) {
			$mean = static function (string $f) use ($d): ?float {
				return (empty($d[$f]) ? null : array_sum($d[$f]) / count($d[$f]));
			};
			$values[] = "(".((int) $stationid).", ".self::KIND_OBSERVED.", '".$this->db->escape($day)."', "
				.self::sqlNum(empty($d['temp']) ? null : min($d['temp'])).", ".self::sqlNum(empty($d['temp']) ? null : max($d['temp'])).", ".self::sqlNum($mean('temp')).", "
				.self::sqlNum($mean('dewpoint')).", ".self::sqlNum(empty($d['rh']) ? null : min($d['rh'])).", ".self::sqlNum(empty($d['rh']) ? null : max($d['rh'])).", ".self::sqlNum($mean('rh')).", "
				.self::sqlNum(empty($d['precip']) ? null : array_sum($d['precip'])).", ".self::sqlNum($mean('wind_speed')).", ".self::sqlNum(empty($d['wind_speed']) ? null : max($d['wind_speed'])).", "
				."NULL, NULL, ".self::sqlNum($mean('pressure')).", ".((int) $d['hours']).")";
		}
		if (count($values) && !$this->insertDaily($values)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return array_keys($days);
	}

	/**
	 * Save an error of the observations on a station
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @param	string				$message	Error
	 * @return	void
	 */
	private function observationError(array $station, string $message): void
	{
		$this->updateStation((int) $station['id'], array('date_last_request' => $this->db->idate(dol_now()),
			'nb_errors' => $station['nb_errors'] + 1, 'last_error' => dol_trunc($message, 1000)));
	}

	/**
	 * Scheduled job: stations of MeteoHub near the plots, and their last observations (each station every hour)
	 *
	 * @return	int		0 if OK, <>0 if error (message in $this->error and $this->output)
	 */
	public function cronObserved(): int
	{
		global $langs;

		$langs->loadLangs(array('errors', 'dolifield@dolifield'));
		$this->output = '';
		$this->error = '';
		$lines = array();
		$nberror = 0;

		if ($this->syncPlots() < 0) {
			$this->output = $this->error;
			return 1;
		}
		$nb = $this->syncObservedStations();
		if ($nb == -1) {
			$nberror++;
			$lines[] = $langs->trans('WeatherMeteohubSearchError', $this->error);
		} elseif ($nb >= 0) {
			$lines[] = $langs->trans('WeatherMeteohubSearched', $nb);
		}
		if (!self::meteohubEnabled()) {
			$this->output = $langs->trans('WeatherMeteohubDisabled');
			return 0;
		}
		$stations = $this->getStations(true);
		if ($stations === false) {
			$this->output = $this->error;
			return 1;
		}
		$now = dol_now();
		$nbstations = 0;
		foreach ($stations as $station) {
			if ($station['source'] != self::SOURCE_METEOHUB) {
				continue;
			}
			$nbstations++;
			// 10 minutes of margin: the job runs every hour; after errors, wait longer
			$wait = ($station['nb_errors'] > 0 ? min(24, 3 * $station['nb_errors']) * 3600 : self::OBSERVED_EVERY_HOURS * 3600 - 600);
			if ($station['date_last_request'] > $now - $wait) {
				continue;
			}
			$nbhours = $this->updateObservations($station);
			if ($nbhours < 0) {
				$nberror++;
				$lines[] = $station['label'].': '.$this->error;
			} else {
				$lines[] = $station['label'].': '.$langs->trans('WeatherObservedLoaded', $nbhours);
			}
		}
		$this->output = $langs->trans('WeatherStations', $nbstations).(count($lines) ? "\n".implode("\n", $lines) : '');
		if ($nberror) {
			$this->error = $this->output;
		}
		return ($nberror ? 1 : 0);
	}


	/*
	 * Forecasts of MET Norway
	 */

	/**
	 * User-Agent of the calls to MET Norway: the terms of service ask for the application and a contact
	 *
	 * @return	string
	 */
	public static function metnoUserAgent(): string
	{
		$contact = trim(getDolGlobalString('DOLIFIELD_WEATHER_CONTACT'));
		return 'doliField/0.3 (Dolibarr; https://www.dolifarm.com'.($contact !== '' ? '; '.preg_replace('/[^\w@.:\/+\- ]/u', '', $contact) : '').')';
	}

	/**
	 * Call of MET Norway for the forecast of a weather point
	 *
	 * @param	array<string,mixed>		$station	Weather point
	 * @param	int						$httpcode	HTTP code of the answer
	 * @param	array<string,string>	$headers	Headers of the answer (lower case names)
	 * @return	string|false						Body of the answer ('' for 304), false if error (message in $this->error)
	 */
	private function metnoCall(array $station, int &$httpcode = 0, array &$headers = array())
	{
		global $langs;

		// No more than 4 decimals (terms of service): the grid point has 1 or 2
		$url = self::METNO_URL.'?lat='.number_format((float) $station['lat'], 4, '.', '').'&lon='.number_format((float) $station['lon'], 4, '.', '');
		$headers = array();
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 60);
		curl_setopt($ch, CURLOPT_ENCODING, '');
		if (getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER')) {
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		}
		$send = array('Accept: application/json');
		if ($station['forecast_modified'] !== '') {
			$send[] = 'If-Modified-Since: '.$station['forecast_modified'];
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $send);
		curl_setopt($ch, CURLOPT_USERAGENT, self::metnoUserAgent());
		curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$headers): int {
			$pos = strpos($line, ':');
			if ($pos !== false) {
				$headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
			}
			return strlen($line);
		});
		$response = curl_exec($ch);
		$httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlerror = curl_error($ch);
		unset($ch);

		dol_syslog(__METHOD__.' '.$station['code'].' http_code='.$httpcode);
		if ($response === false || $httpcode == 0) {
			$this->error = $langs->trans('WeatherMetnoError', $curlerror);
			return false;
		}
		if ($httpcode == 304) {
			return '';
		}
		// 203: the version of the service is deprecated, the answer is still valid
		if ($httpcode != 200 && $httpcode != 203) {
			$this->error = $langs->trans('WeatherMetnoError', 'HTTP '.$httpcode);
			return false;
		}
		if ($httpcode == 203) {
			dol_syslog(__METHOD__.' MET Norway answers 203: the version of Locationforecast is deprecated', LOG_WARNING);
		}
		return (string) $response;
	}

	/**
	 * Ask and load the forecast of a weather point
	 *
	 * @param	array<string,mixed>	$station	Weather point
	 * @return	int		Hours loaded, 0 if not modified, -1 if error, -2 if the source asks to slow down (429)
	 */
	public function updateForecast(array $station): int
	{
		global $conf, $langs;

		$now = dol_now();
		$httpcode = 0;
		$headers = array();
		$body = $this->metnoCall($station, $httpcode, $headers);
		$fields = array('date_last_forecast' => $this->db->idate($now));
		$expires = (isset($headers['expires']) ? strtotime($headers['expires']) : false);
		// Without Expires, not before the next run
		$fields['forecast_expires'] = $this->db->idate($expires !== false ? $expires : $now + 1800, 'gmt');
		if ($body === false) {
			$fields['forecast_error'] = dol_trunc($this->error, 1000);
			$this->updateStation($station['id'], $fields);
			return ($httpcode == 429 ? -2 : -1);
		}
		if ($body === '') {
			$fields['forecast_error'] = null;
			$this->updateStation($station['id'], $fields);
			return 0;
		}
		$data = json_decode($body, true);
		$series = (is_array($data) ? ($data['properties']['timeseries'] ?? null) : null);
		if (!is_array($series) || !count($series)) {
			$this->error = $langs->trans('WeatherMetnoError', 'JSON');
			$fields['forecast_error'] = $this->error;
			$this->updateStation($station['id'], $fields);
			return -1;
		}
		$run = strtotime((string) ($data['properties']['meta']['updated_at'] ?? ''));
		$run = ($run !== false ? $run : $now);

		// Raw answer kept in the documents (forecasts cannot be downloaded again)
		$dir = $conf->dolifield->dir_output.'/weather/metno/'.dol_sanitizeFileName($station['code']).'/'.gmdate('Y-m', $run);
		dol_mkdir($dir);
		$gz = gzencode($body, 9);
		if ($gz === false || file_put_contents($dir.'/metno_'.gmdate('Ymd\THi', $run).'.json.gz', $gz) === false) {
			dol_syslog(__METHOD__.' raw forecast not saved in '.$dir, LOG_ERR);
		}

		$nb = $this->importForecast($station, $series, $run);
		if ($nb < 0) {
			$fields['forecast_error'] = dol_trunc($this->error, 1000);
			$this->updateStation($station['id'], $fields);
			return -1;
		}
		$fields['forecast_run'] = $this->db->idate($run, 'gmt');
		$fields['forecast_modified'] = (string) ($headers['last-modified'] ?? '');
		$fields['forecast_error'] = null;
		if ($station['elevation'] === null && isset($data['geometry']['coordinates'][2]) && is_numeric($data['geometry']['coordinates'][2])) {
			$fields['elevation'] = (float) $data['geometry']['coordinates'][2];
		}
		$this->updateStation($station['id'], $fields);
		return $nb;
	}

	/**
	 * Load the time series of a forecast: each forecast replaces the hours from its first one
	 *
	 * Instantaneous values at the time of the step; the precipitation of the next hour (or of the next 6 hours when
	 * the steps are of 6 hours) is put on the hour where it ends, as for the reanalysis.
	 *
	 * @param	array<string,mixed>				$station	Weather point
	 * @param	array<int,array<string,mixed>>	$series		properties.timeseries of the answer
	 * @param	int								$run		Time of the forecast
	 * @return	int		Number of hours loaded, <0 if error
	 */
	public function importForecast(array $station, array $series, int $run): int
	{
		$num = static function ($value): ?float {
			return (is_numeric($value) ? (float) $value : null);
		};
		$rows = array();
		$empty = array('temp' => null, 'dew' => null, 'rh' => null, 'precip' => null, 'ph' => null, 'wind' => null, 'dir' => null, 'cloud' => null, 'symbol' => null);
		foreach ($series as $step) {
			$time = strtotime((string) ($step['time'] ?? ''));
			if ($time === false) {
				continue;
			}
			$instant = $step['data']['instant']['details'] ?? array();
			$row = $rows[$time] ?? $empty;
			$row['temp'] = $num($instant['air_temperature'] ?? null);
			$row['dew'] = $num($instant['dew_point_temperature'] ?? null);
			$row['rh'] = $num($instant['relative_humidity'] ?? null);
			$row['wind'] = $num($instant['wind_speed'] ?? null);
			$row['dir'] = $num($instant['wind_from_direction'] ?? null);
			$row['cloud'] = $num($instant['cloud_area_fraction'] ?? null);
			$precip = null;
			$period = 0;
			if (isset($step['data']['next_1_hours'])) {
				$row['symbol'] = (string) ($step['data']['next_1_hours']['summary']['symbol_code'] ?? '');
				$precip = $num($step['data']['next_1_hours']['details']['precipitation_amount'] ?? null);
				$period = 1;
			} elseif (isset($step['data']['next_6_hours'])) {
				$row['symbol'] = (string) ($step['data']['next_6_hours']['summary']['symbol_code'] ?? '');
				$precip = $num($step['data']['next_6_hours']['details']['precipitation_amount'] ?? null);
				$period = 6;
			}
			$rows[$time] = $row;
			if ($precip !== null) {
				$end = $time + $period * 3600;
				$rows[$end] = $rows[$end] ?? $empty;
				$rows[$end]['precip'] = $precip;
				$rows[$end]['ph'] = $period;
			}
		}
		if (!count($rows)) {
			return 0;
		}
		ksort($rows);
		$first = (int) array_key_first($rows);
		$stationid = (int) $station['id'];
		$prefix = $this->db->prefix();

		// The precipitation of the hour that ends at the first step came with the previous forecast
		if ($rows[$first]['precip'] === null) {
			$sql = "SELECT precip, precip_hours FROM ".$prefix."dolifield_weather_hourly WHERE fk_station = ".$stationid." AND kind = ".self::KIND_FORECAST;
			$sql .= " AND date_utc = '".$this->db->idate($first, 'gmt')."'";
			$resql = $this->db->query($sql);
			if ($resql && ($obj = $this->db->fetch_object($resql)) && $obj->precip !== null) {
				$rows[$first]['precip'] = (float) $obj->precip;
				$rows[$first]['ph'] = (int) $obj->precip_hours;
			}
		}

		$this->db->begin();
		$sql = "DELETE FROM ".$prefix."dolifield_weather_hourly WHERE fk_station = ".$stationid." AND kind = ".self::KIND_FORECAST;
		$sql .= " AND date_utc >= '".$this->db->idate($first, 'gmt')."'";
		$ok = (bool) $this->db->query($sql);
		$values = array();
		$runsql = "'".$this->db->idate($run, 'gmt')."'";
		foreach ($rows as $time => $r) {
			$values[] = "(".$stationid.", ".self::KIND_FORECAST.", '".$this->db->idate($time, 'gmt')."', "
				.self::sqlNum($r['temp']).", ".self::sqlNum($r['dew']).", ".self::sqlNum($r['rh']).", ".self::sqlNum($r['precip']).", "
				.self::sqlNum($r['wind']).", ".self::sqlNum($r['dir']).", ".self::sqlNum($r['cloud']).", "
				.($r['symbol'] ? "'".$this->db->escape(substr($r['symbol'], 0, 32))."'" : "NULL").", "
				.($r['ph'] ? (int) $r['ph'] : "NULL").", ".$runsql.")";
		}
		foreach (array_chunk($values, 200) as $chunk) {
			if ($ok) {
				$sql = "INSERT INTO ".$prefix."dolifield_weather_hourly (fk_station, kind, date_utc, temp, dewpoint, rh, precip, wind_speed, wind_dir, cloud, symbol_code, precip_hours, run_utc)";
				$sql .= " VALUES ".implode(', ', $chunk);
				$ok = (bool) $this->db->query($sql);
			}
		}
		if (!$ok) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return count($rows);
	}

	/**
	 * Scheduled job: forecasts of the weather points used by plots
	 *
	 * Each point is asked again after FORECAST_EVERY_HOURS hours and never before the time given by the source
	 * (Expires); If-Modified-Since avoids downloading the same forecast twice.
	 *
	 * @return	int		0 if OK, <>0 if error (message in $this->error and $this->output)
	 */
	public function cronForecast(): int
	{
		global $langs;

		$langs->loadLangs(array('errors', 'dolifield@dolifield'));
		$this->output = '';
		$this->error = '';

		if ($this->syncPlots() < 0) {
			$this->output = $this->error;
			return 1;
		}
		$stations = $this->getStations(true);
		if ($stations === false) {
			$this->output = $this->error;
			return 1;
		}
		$now = dol_now();
		$lines = array();
		$nberror = 0;
		$nbcalls = 0;
		foreach ($stations as $station) {
			if ($nbcalls >= self::MAX_FORECASTS_PER_RUN) {
				break;
			}
			// The stations of MeteoHub only measure: the forecast is the one of the grid point
			if ($station['source'] != self::SOURCE_ERA5LAND) {
				continue;
			}
			// 10 minutes of margin: the job runs every hour
			if ($station['forecast_expires'] > $now || $station['date_last_forecast'] > $now - self::FORECAST_EVERY_HOURS * 3600 + 600) {
				continue;
			}
			$nbcalls++;
			$nb = $this->updateForecast($station);
			if ($nb < 0) {
				$nberror++;
				$lines[] = $station['label'].': '.$this->error;
				if ($nb == -2) {
					break;
				}
			} else {
				$lines[] = $station['label'].': '.($nb > 0 ? $langs->trans('WeatherForecastLoaded', $nb) : $langs->trans('WeatherForecastNotModified'));
			}
		}
		$this->output = $langs->trans('WeatherPoints', count($stations)).(count($lines) ? "\n".implode("\n", $lines) : '');
		if ($nberror) {
			$this->error = $this->output;
		}
		return ($nberror ? 1 : 0);
	}


	/*
	 * Weather of a farm
	 */

	/**
	 * Weather points of a farm: the grid point that serves most of its plots, and the station of MeteoHub most used
	 * by its plots
	 *
	 * @param	int		$socid	Farm (third party)
	 * @return	array{grid:?array<string,mixed>,observed:?array<string,mixed>,plotid:int,nbplots:int,nbpoints:int,nbpointplots:int}
	 */
	public function getFarmPoints(int $socid): array
	{
		global $conf;

		$result = array('grid' => null, 'observed' => null, 'plotid' => 0, 'nbplots' => 0, 'nbpoints' => 0, 'nbpointplots' => 0);
		$sql = "SELECT wp.fk_station, s.source, COUNT(DISTINCT wp.fk_plot) as nb, MIN(wp.fk_plot) as plotid";
		$sql .= " FROM ".$this->db->prefix()."dolifield_weather_plot as wp";
		$sql .= " INNER JOIN ".$this->db->prefix()."dolifield_weather_station as s ON s.rowid = wp.fk_station";
		$sql .= " INNER JOIN ".$this->db->prefix()."dolifarm_plot as pl ON pl.rowid = wp.fk_plot";
		$sql .= " WHERE wp.entity = ".((int) $conf->entity)." AND pl.fk_soc = ".((int) $socid);
		$sql .= " GROUP BY wp.fk_station, s.source ORDER BY COUNT(DISTINCT wp.fk_plot) DESC, wp.fk_station";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return $result;
		}
		$best = array();
		while ($obj = $this->db->fetch_object($resql)) {
			if (!isset($best[$obj->source])) {
				$best[$obj->source] = array('id' => (int) $obj->fk_station, 'nb' => (int) $obj->nb, 'plotid' => (int) $obj->plotid);
			}
			if ($obj->source == self::SOURCE_ERA5LAND) {
				$result['nbpoints']++;
				$result['nbplots'] += (int) $obj->nb;
			}
		}
		$this->db->free($resql);
		if (!isset($best[self::SOURCE_ERA5LAND])) {
			return $result;
		}
		$stations = $this->getStations();
		if ($stations === false) {
			return $result;
		}
		$result['grid'] = $stations[$best[self::SOURCE_ERA5LAND]['id']] ?? null;
		$result['plotid'] = $best[self::SOURCE_ERA5LAND]['plotid'];
		$result['nbpointplots'] = $best[self::SOURCE_ERA5LAND]['nb'];
		if (isset($best[self::SOURCE_METEOHUB])) {
			$result['observed'] = $stations[$best[self::SOURCE_METEOHUB]['id']] ?? null;
		}
		return $result;
	}

	/**
	 * Weather of now: the last hour measured by the station (at most 3 hours ago), else the forecast of the grid point
	 * nearest to now
	 *
	 * @param	array<string,mixed>		$grid		Grid point
	 * @param	?array<string,mixed>	$observed	Station of MeteoHub, if any
	 * @return	?array{time:int,kind:int,temp:?float,rh:?float,wind:?float,precip:?float,symbol:string}	Null if no data
	 */
	public function getNowConditions(array $grid, ?array $observed = null): ?array
	{
		$now = dol_now();
		$hour = (int) (floor($now / 3600) * 3600);
		$forecast = $this->getBestHours((int) $grid['id'], $hour - 3 * 3600, $hour + 3 * 3600);
		$nearest = null;
		foreach ($forecast as $time => $h) {
			if ($h['temp'] !== null && ($nearest === null || abs($time - $now) < abs($nearest[0] - $now))) {
				$nearest = array($time, $h);
			}
		}
		if ($observed !== null) {
			$measured = $this->getBestHours((int) $observed['id'], $hour - 3 * 3600, $hour + 3600);
			krsort($measured);
			foreach ($measured as $time => $h) {
				if ($h['kind'] == self::KIND_OBSERVED && $h['temp'] !== null) {
					$grid = ($nearest !== null ? $nearest[1] : null);
					return array('time' => $time, 'kind' => self::KIND_OBSERVED, 'temp' => $h['temp'],
						'rh' => ($h['rh'] ?? ($grid['rh'] ?? null)), 'wind' => ($h['wind'] ?? ($grid['wind'] ?? null)),
						'precip' => $h['precip'], 'symbol' => (string) ($grid['symbol'] ?? ''));
				}
			}
		}
		if ($nearest === null) {
			return null;
		}
		$h = $nearest[1];
		return array('time' => $nearest[0], 'kind' => (int) $h['kind'], 'temp' => $h['temp'], 'rh' => $h['rh'], 'wind' => $h['wind'],
			'precip' => ($h['precip_hours'] == 1 ? $h['precip'] : null), 'symbol' => (string) $h['symbol']);
	}


	/*
	 * Conditions of a period (treatments and operations)
	 */

	/**
	 * Thresholds of the warnings for the treatments, from the setup
	 *
	 * @return	array{wind:float,rain:float,rainhours:int,temp:float}
	 */
	public static function thresholds(): array
	{
		$num = static function (string $name, float $default): float {
			$value = str_replace(',', '.', getDolGlobalString($name));
			return (is_numeric($value) ? (float) $value : $default);
		};
		return array(
			'wind' => $num('DOLIFIELD_WEATHER_WIND_MAX', 5.0),
			'rain' => $num('DOLIFIELD_WEATHER_RAIN_MM', 1.0),
			'rainhours' => max(1, getDolGlobalInt('DOLIFIELD_WEATHER_RAIN_HOURS', 6)),
			'temp' => $num('DOLIFIELD_WEATHER_TEMP_MAX', 30.0),
		);
	}

	/**
	 * Best hourly values of a weather point: for each hour the observed value, else the reanalysis, else the forecast
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	int		$from		First hour (timestamp)
	 * @param	int		$to			Last hour (timestamp)
	 * @return	array<int,array<string,mixed>>	By hour (timestamp UTC)
	 */
	public function getBestHours(int $stationid, int $from, int $to): array
	{
		$sql = "SELECT kind, date_utc, temp, rh, precip, precip_hours, wind_speed, wind_dir, cloud, symbol_code, run_utc";
		$sql .= " FROM ".$this->db->prefix()."dolifield_weather_hourly";
		$sql .= " WHERE fk_station = ".((int) $stationid);
		$sql .= " AND date_utc >= '".$this->db->idate($from, 'gmt')."' AND date_utc <= '".$this->db->idate($to, 'gmt')."'";
		$resql = $this->db->query($sql);
		$rank = array(self::KIND_OBSERVED => 1, self::KIND_REANALYSIS => 2, self::KIND_FORECAST => 3);
		$result = array();
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$time = (int) $this->db->jdate($obj->date_utc, true);
				$kind = (int) $obj->kind;
				if (isset($result[$time]) && $rank[$result[$time]['kind']] <= ($rank[$kind] ?? 9)) {
					continue;
				}
				$result[$time] = array(
					'kind' => $kind,
					'temp' => ($obj->temp === null ? null : (float) $obj->temp),
					'rh' => ($obj->rh === null ? null : (float) $obj->rh),
					'precip' => ($obj->precip === null ? null : (float) $obj->precip),
					'precip_hours' => ($obj->precip_hours === null ? 1 : (int) $obj->precip_hours),
					'wind' => ($obj->wind_speed === null ? null : (float) $obj->wind_speed),
					'dir' => ($obj->wind_dir === null ? null : (float) $obj->wind_dir),
					'cloud' => ($obj->cloud === null ? null : (float) $obj->cloud),
					'symbol' => (string) $obj->symbol_code,
					'run' => ($obj->run_utc ? (int) $this->db->jdate($obj->run_utc, true) : 0),
				);
			}
			$this->db->free($resql);
		}
		ksort($result);
		return $result;
	}

	/**
	 * Weather conditions of a plot in a period, and the precipitation of the hours after it
	 *
	 * @param	int		$plotid		Id of the plot of doliFarm
	 * @param	int		$from		Start (timestamp)
	 * @param	int		$to			End (timestamp, 0 = one hour from the start)
	 * @param	?int	$afterhours	Hours after the end for the precipitation (null = setup)
	 * @return	?array<string,mixed>	Conditions, null if the plot has no weather point or no data for the period
	 */
	public function getConditions(int $plotid, int $from, int $to = 0, ?int $afterhours = null): ?array
	{
		$points = $this->getPlotStations($plotid);
		if (!count($points) || $from <= 0) {
			return null;
		}
		// Grid point (reanalysis, forecast) and station of MeteoHub (measured values), if any
		$station = $points[0];
		$observed = null;
		foreach ($points as $point) {
			if ($point['source'] == self::SOURCE_METEOHUB && $observed === null) {
				$observed = $point;
			}
		}
		$afterhours = ($afterhours === null ? self::thresholds()['rainhours'] : max(0, $afterhours));
		$h0 = (int) (floor($from / 3600) * 3600);
		$h1 = max($h0 + 3600, (int) (ceil(max($from, $to) / 3600) * 3600));
		$end = $h1 + $afterhours * 3600;
		// The forecasts at 6 hours end up to 5 hours after the end of the hours after
		$hours = $this->getBestHours((int) $station['id'], $h0, $end + 5 * 3600);
		if ($observed !== null && (int) $observed['id'] != (int) $station['id']) {
			$hours = self::mergeObserved($hours, $this->getBestHours((int) $observed['id'], $h0, $end + 5 * 3600));
		}

		$c = array('station' => $station, 'observed_station' => $observed, 'from' => $h0, 'to' => $h1, 'after_hours' => $afterhours,
			'temp_min' => null, 'temp_max' => null, 'temp_mean' => null, 'rh_mean' => null, 'wind_mean' => null, 'wind_max' => null,
			'precip' => null, 'precip_after' => null, 'kinds' => array(), 'run' => 0, 'nb_hours' => 0);
		$t = array();
		$rh = array();
		$wind = array();
		$coveredto = $h1;
		foreach ($hours as $time => $h) {
			if ($time <= $h1) {
				if ($h['temp'] !== null) {
					$t[] = $h['temp'];
					$c['nb_hours']++;
					$c['kinds'][$h['kind']] = ($c['kinds'][$h['kind']] ?? 0) + 1;
					if ($h['kind'] == self::KIND_FORECAST) {
						$c['run'] = max($c['run'], $h['run']);
					}
				}
				if ($h['rh'] !== null) {
					$rh[] = $h['rh'];
				}
				if ($h['wind'] !== null) {
					$wind[] = $h['wind'];
				}
			}
			// Precipitation that ends at this hour: during the period, or in the hours after
			if ($h['precip'] === null || $time <= $h0) {
				continue;
			}
			$start = $time - $h['precip_hours'] * 3600;
			if ($time <= $h1) {
				$c['precip'] = ($c['precip'] ?? 0.0) + $h['precip'];
			} elseif ($afterhours > 0 && $start < $end) {
				$c['precip_after'] = ($c['precip_after'] ?? 0.0) + $h['precip'];
				$coveredto = max($coveredto, $time);
			}
		}
		// Steps of 6 hours (forecast beyond the first days): the nearest step within 3 hours
		if (!count($t)) {
			$near = $this->getBestHours((int) $station['id'], $h0 - 3 * 3600, $h1 + 3 * 3600);
			$best = null;
			foreach ($near as $time => $h) {
				$distance = ($time < $h0 ? $h0 - $time : max(0, $time - $h1));
				if ($h['temp'] !== null && ($best === null || $distance < $best[0])) {
					$best = array($distance, $h);
				}
			}
			if ($best === null) {
				return null;
			}
			$h = $best[1];
			$t[] = $h['temp'];
			$c['nb_hours'] = 1;
			$c['kinds'][$h['kind']] = 1;
			$c['run'] = ($h['kind'] == self::KIND_FORECAST ? $h['run'] : 0);
			if ($h['rh'] !== null) {
				$rh[] = $h['rh'];
			}
			if ($h['wind'] !== null) {
				$wind[] = $h['wind'];
			}
		}
		// Hours after without data (end of the forecast, reanalysis not arrived yet): the value is not given
		if ($afterhours > 0 && $coveredto < $end) {
			$c['precip_after'] = null;
		}
		$c['temp_min'] = min($t);
		$c['temp_max'] = max($t);
		$c['temp_mean'] = array_sum($t) / count($t);
		$c['rh_mean'] = (count($rh) ? array_sum($rh) / count($rh) : null);
		$c['wind_mean'] = (count($wind) ? array_sum($wind) / count($wind) : null);
		$c['wind_max'] = (count($wind) ? max($wind) : null);
		return $c;
	}

	/**
	 * Hours of a grid point with the values measured by a station: a measured temperature replaces the hour, the
	 * values the station does not measure stay those of the grid point
	 *
	 * @param	array<int,array<string,mixed>>	$hours		Hours of the grid point (getBestHours())
	 * @param	array<int,array<string,mixed>>	$measured	Hours of the station (getBestHours())
	 * @return	array<int,array<string,mixed>>				By hour
	 */
	public static function mergeObserved(array $hours, array $measured): array
	{
		foreach ($measured as $time => $m) {
			if ($m['kind'] != self::KIND_OBSERVED || $m['temp'] === null) {
				continue;
			}
			$grid = $hours[$time] ?? null;
			if ($grid !== null) {
				foreach (array('rh', 'wind', 'dir') as $f) {
					if ($m[$f] === null) {
						$m[$f] = $grid[$f];
					}
				}
				if ($m['precip'] === null) {
					$m['precip'] = $grid['precip'];
					$m['precip_hours'] = $grid['precip_hours'];
				}
				$m['cloud'] = $grid['cloud'];
				$m['symbol'] = $grid['symbol'];
			}
			$hours[$time] = $m;
		}
		ksort($hours);
		return $hours;
	}

	/**
	 * Number in the format of the user, with at most the decimals given (no trailing zeros)
	 *
	 * @param	?float	$value		Value
	 * @param	int		$decimals	Decimals
	 * @return	string
	 */
	public static function num(?float $value, int $decimals = 1): string
	{
		if ($value === null) {
			return '';
		}
		$value = round($value, $decimals);
		$shown = (abs($value - round($value)) < 1e-9 ? 0 : $decimals);
		return price($value, 0, '', 0, -1, $shown);
	}

	/**
	 * Text of the conditions, as copied in the records of doliTrace
	 *
	 * @param	array<string,mixed>	$c			Conditions (getConditions())
	 * @param	int					$maxlength	Maximum length (size of the field)
	 * @return	string
	 */
	public static function formatConditions(array $c, int $maxlength = 255): string
	{
		global $langs;

		$langs->load('dolifield@dolifield');
		$n = array(self::class, 'num');
		$parts = array();
		$temp = $langs->transnoentities('WeatherCondTemp', $n($c['temp_mean']));
		if (round($c['temp_max'] - $c['temp_min'], 1) >= 1) {
			$temp .= ' ('.$n($c['temp_min']).'/'.$n($c['temp_max']).')';
		}
		$parts[] = $temp;
		if ($c['rh_mean'] !== null) {
			$parts[] = $langs->transnoentities('WeatherCondRh', $n($c['rh_mean'], 0));
		}
		if ($c['wind_mean'] !== null) {
			$parts[] = $langs->transnoentities('WeatherCondWind', $n($c['wind_mean']), $n($c['wind_max']));
		}
		$parts[] = $langs->transnoentities('WeatherCondPrecip', $n($c['precip'] ?? 0.0));
		if ($c['after_hours'] > 0 && $c['precip_after'] !== null) {
			$parts[] = $langs->transnoentities('WeatherCondPrecipAfter', $c['after_hours'], $n($c['precip_after']));
		}
		$text = implode(', ', $parts);

		// Source: the kind of most of the hours
		$kinds = $c['kinds'];
		arsort($kinds);
		$kind = (int) array_key_first($kinds);
		if ($kind == self::KIND_FORECAST) {
			$source = $langs->transnoentities('WeatherCondSourceForecast', dol_print_date($c['run'], 'dayhour', 'tzuserrel'));
			$short = $langs->transnoentities('WeatherCondSourceForecastShort');
		} elseif ($kind == self::KIND_OBSERVED) {
			$source = $langs->transnoentities('WeatherCondSourceObserved');
			$short = $source;
		} else {
			$source = $langs->transnoentities('WeatherCondSourceReanalysis');
			$short = $langs->transnoentities('WeatherCondSourceReanalysisShort');
		}
		$point = (($kind == self::KIND_OBSERVED && !empty($c['observed_station'])) ? $c['observed_station']['label'] : $c['station']['label']);
		$long = $text.'. '.$langs->transnoentities('WeatherCondSource', $source, $point);
		if (dol_strlen($long) <= $maxlength) {
			return $long;
		}
		$medium = $text.' ('.$short.')';
		if (dol_strlen($medium) <= $maxlength) {
			return $medium;
		}
		return dol_trunc($text, $maxlength, 'right', 'UTF-8', 1);
	}

	/**
	 * Warnings on the conditions of a treatment of plant protection: wind, rain in the hours after, temperature
	 *
	 * @param	array<string,mixed>	$c	Conditions (getConditions())
	 * @return	string[]				Translated warnings
	 */
	public static function conditionWarnings(array $c): array
	{
		global $langs;

		$langs->load('dolifield@dolifield');
		$limit = self::thresholds();
		$warnings = array();
		if ($c['wind_max'] !== null && $c['wind_max'] > $limit['wind']) {
			$warnings[] = $langs->trans('WeatherWarnWind', self::num($c['wind_max']), self::num($limit['wind']));
		}
		$rain = (float) ($c['precip'] ?? 0) + (float) ($c['precip_after'] ?? 0);
		if ($rain >= $limit['rain']) {
			$warnings[] = $langs->trans('WeatherWarnRain', self::num($rain), $c['after_hours']);
		}
		if ($c['temp_max'] !== null && $c['temp_max'] > $limit['temp']) {
			$warnings[] = $langs->trans('WeatherWarnTemp', self::num($c['temp_max']), self::num($limit['temp']));
		}
		return $warnings;
	}

	/**
	 * Hours of the next days suited to the treatments: wind and temperature within the thresholds, no rain in the hour
	 * and in the hours after
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	int		$hours		Hours from now
	 * @return	array<int,array{from:int,to:int}>	Windows (start of the first and end of the last hour)
	 */
	public function getTreatmentWindows(int $stationid, int $hours = 48): array
	{
		$limit = self::thresholds();
		$now = (int) (ceil(dol_now() / 3600) * 3600);
		$data = $this->getBestHours($stationid, $now, $now + ($hours + 1 + $limit['rainhours']) * 3600);
		$windows = array();
		$current = null;
		for ($time = $now; $time < $now + $hours * 3600; $time += 3600) {
			$h = $data[$time] ?? null;
			$ok = ($h !== null && $h['temp'] !== null && $h['wind'] !== null && $h['wind'] <= $limit['wind'] && $h['temp'] <= $limit['temp']);
			if ($ok) {
				// Rain of the hour and of the hours after, hourly data only (beyond, the steps are of 6 hours)
				$rain = 0.0;
				for ($k = 1; $k <= 1 + $limit['rainhours']; $k++) {
					$next = $data[$time + $k * 3600] ?? null;
					if ($next === null || $next['precip'] === null || $next['precip_hours'] != 1) {
						$ok = false;
						break;
					}
					$rain += $next['precip'];
				}
				$ok = ($ok && $rain < $limit['rain']);
			}
			if ($ok) {
				if ($current === null) {
					$current = array('from' => $time, 'to' => $time + 3600);
				} else {
					$current['to'] = $time + 3600;
				}
			} elseif ($current !== null) {
				$windows[] = $current;
				$current = null;
			}
		}
		if ($current !== null) {
			$windows[] = $current;
		}
		// Windows of at least 2 hours
		return array_values(array_filter($windows, static function (array $w): bool {
			return $w['to'] - $w['from'] >= 7200;
		}));
	}

	/**
	 * Forecast by local day: minimum and maximum of the values given, precipitation, wind, main symbol
	 *
	 * @param	int		$stationid	Id of the point
	 * @return	array<string,array<string,mixed>>	By day YYYY-MM-DD (time zone of the user)
	 */
	public function getForecastDays(int $stationid): array
	{
		$now = dol_now();
		$today = dol_mktime(0, 0, 0, (int) dol_print_date($now, '%m', 'tzuserrel'), (int) dol_print_date($now, '%d', 'tzuserrel'), (int) dol_print_date($now, '%Y', 'tzuserrel'), 'tzuserrel');
		$sql = "SELECT date_utc, temp, precip, wind_speed, symbol_code FROM ".$this->db->prefix()."dolifield_weather_hourly";
		$sql .= " WHERE fk_station = ".((int) $stationid)." AND kind = ".self::KIND_FORECAST;
		$sql .= " AND date_utc >= '".$this->db->idate($today, 'gmt')."' ORDER BY date_utc";
		$resql = $this->db->query($sql);
		$days = array();
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$time = (int) $this->db->jdate($obj->date_utc, true);
				$day = dol_print_date($time, '%Y-%m-%d', 'tzuserrel');
				// Precipitation that ends at midnight belongs to the day before
				$dayprecip = dol_print_date($time - 1, '%Y-%m-%d', 'tzuserrel');
				if (!isset($days[$day])) {
					$days[$day] = array('tmin' => null, 'tmax' => null, 'precip' => null, 'wind_max' => null, 'symbol' => '', 'symbolhour' => 99, 'nb' => 0);
				}
				if ($obj->temp !== null) {
					$days[$day]['tmin'] = ($days[$day]['tmin'] === null ? (float) $obj->temp : min($days[$day]['tmin'], (float) $obj->temp));
					$days[$day]['tmax'] = ($days[$day]['tmax'] === null ? (float) $obj->temp : max($days[$day]['tmax'], (float) $obj->temp));
					$days[$day]['nb']++;
				}
				if ($obj->wind_speed !== null) {
					$days[$day]['wind_max'] = max((float) $days[$day]['wind_max'], (float) $obj->wind_speed);
				}
				// Symbol of the step nearest to midday
				$hour = (int) dol_print_date($time, '%H', 'tzuserrel');
				if ($obj->symbol_code && abs($hour - 12) < $days[$day]['symbolhour']) {
					$days[$day]['symbol'] = (string) $obj->symbol_code;
					$days[$day]['symbolhour'] = abs($hour - 12);
				}
				if ($obj->precip !== null && isset($days[$dayprecip])) {
					$days[$dayprecip]['precip'] = (float) $days[$dayprecip]['precip'] + (float) $obj->precip;
				}
			}
			$this->db->free($resql);
		}
		return array_filter($days, static function (array $d): bool {
			return $d['nb'] > 0;
		});
	}

	/**
	 * Icon of a symbol of MET Norway
	 *
	 * @param	string	$symbol		Symbol code (clearsky_day, lightrainshowers_night, ...)
	 * @return	string				HTML
	 */
	public static function symbolIcon(string $symbol): string
	{
		if ($symbol === '') {
			return '';
		}
		$base = (string) preg_replace('/_(day|night|polartwilight)$/', '', $symbol);
		$night = (bool) preg_match('/_night$/', $symbol);
		if (strpos($base, 'thunder') !== false) {
			$icon = 'fa-bolt';
		} elseif (preg_match('/snow|sleet/', $base)) {
			$icon = 'fa-snowflake';
		} elseif (strpos($base, 'heavyrain') !== false) {
			$icon = 'fa-cloud-showers-heavy';
		} elseif (strpos($base, 'rain') !== false) {
			$icon = 'fa-cloud-rain';
		} elseif ($base == 'fog') {
			$icon = 'fa-smog';
		} elseif ($base == 'cloudy') {
			$icon = 'fa-cloud';
		} elseif (in_array($base, array('fair', 'partlycloudy'))) {
			$icon = ($night ? 'fa-cloud-moon' : 'fa-cloud-sun');
		} else {
			$icon = ($night ? 'fa-moon' : 'fa-sun');
		}
		return '<span class="fas '.$icon.' fa-fw" title="'.dol_escape_htmltag($symbol).'"></span>';
	}


	/*
	 * Data for the pages
	 */

	/**
	 * Monthly values of a weather point: precipitation, mean of the minimum and maximum temperatures
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	int		$kind		Kind of values
	 * @return	array<string,array{precip:?float,tmin:?float,tmax:?float,days:int,precipdays:int}>	By "YYYY-MM"
	 */
	public function getMonthly(int $stationid, int $kind = self::KIND_REANALYSIS): array
	{
		$sql = "SELECT EXTRACT(YEAR FROM day) as y, EXTRACT(MONTH FROM day) as m, SUM(precip) as precip, COUNT(precip) as precipdays,";
		$sql .= " AVG(tmin) as tmin, AVG(tmax) as tmax, COUNT(*) as nb";
		$sql .= " FROM ".$this->db->prefix()."dolifield_weather_daily";
		$sql .= " WHERE fk_station = ".((int) $stationid)." AND kind = ".((int) $kind);
		$sql .= " GROUP BY EXTRACT(YEAR FROM day), EXTRACT(MONTH FROM day)";
		$resql = $this->db->query($sql);
		$result = array();
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$result[sprintf('%04d-%02d', (int) $obj->y, (int) $obj->m)] = array(
					'precip' => ($obj->precip === null ? null : (float) $obj->precip),
					'tmin' => ($obj->tmin === null ? null : (float) $obj->tmin),
					'tmax' => ($obj->tmax === null ? null : (float) $obj->tmax),
					'days' => (int) $obj->nb,
					'precipdays' => (int) $obj->precipdays,
				);
			}
			$this->db->free($resql);
		}
		ksort($result);
		return $result;
	}

	/**
	 * Precipitation of a period and mean of the same period in the years of the climate normal
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	string	$from		First day (YYYY-MM-DD)
	 * @param	string	$to			Last day (YYYY-MM-DD)
	 * @param	int		$normfrom	First year of the climate normal
	 * @param	int		$normto		Last year of the climate normal
	 * @return	array{precip:?float,days:int,normal:?float,normalyears:int}
	 */
	public function getPeriodPrecip(int $stationid, string $from, string $to, int $normfrom = 1991, int $normto = 2020): array
	{
		$result = array('precip' => null, 'days' => 0, 'normal' => null, 'normalyears' => 0);
		$sum = $this->sumPrecip($stationid, $from, $to);
		$result['precip'] = $sum['precip'];
		$result['days'] = $sum['days'];
		$expected = (int) round((dol_stringtotime($to.' 00:00:00', 1) - dol_stringtotime($from.' 00:00:00', 1)) / 86400) + 1;
		$total = 0.0;
		$years = 0;
		$shiftbase = (int) substr($to, 0, 4);
		for ($y = $normfrom; $y <= $normto; $y++) {
			$shift = $shiftbase - $y;
			$yfrom = dol_print_date(dol_time_plus_duree(dol_stringtotime($from.' 00:00:00', 1), -$shift, 'y'), '%Y-%m-%d', 'gmt');
			$yto = dol_print_date(dol_time_plus_duree(dol_stringtotime($to.' 00:00:00', 1), -$shift, 'y'), '%Y-%m-%d', 'gmt');
			$ysum = $this->sumPrecip($stationid, $yfrom, $yto);
			// Only the years with the whole period
			if ($ysum['precip'] !== null && $ysum['days'] >= $expected - 1) {
				$total += $ysum['precip'];
				$years++;
			}
		}
		if ($years > 0) {
			$result['normal'] = $total / $years;
			$result['normalyears'] = $years;
		}
		return $result;
	}

	/**
	 * Precipitation of a period
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	string	$from		First day (YYYY-MM-DD)
	 * @param	string	$to			Last day (YYYY-MM-DD)
	 * @return	array{precip:?float,days:int}
	 */
	private function sumPrecip(int $stationid, string $from, string $to): array
	{
		$sql = "SELECT SUM(precip) as precip, COUNT(precip) as nb FROM ".$this->db->prefix()."dolifield_weather_daily";
		$sql .= " WHERE fk_station = ".((int) $stationid)." AND kind = ".self::KIND_REANALYSIS;
		$sql .= " AND day >= '".$this->db->escape($from)."' AND day <= '".$this->db->escape($to)."'";
		$resql = $this->db->query($sql);
		$result = array('precip' => null, 'days' => 0);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$result['days'] = (int) $obj->nb;
			$result['precip'] = ($obj->nb > 0 ? (float) $obj->precip : null);
		}
		return $result;
	}

	/**
	 * Last daily values of a weather point
	 *
	 * @param	int		$stationid	Id of the point
	 * @param	int		$nb			Number of days
	 * @param	int		$kind		Kind of values (reanalysis, observed)
	 * @return	array<int,array<string,mixed>>	Days, most recent first
	 */
	public function getLastDays(int $stationid, int $nb = 14, int $kind = self::KIND_REANALYSIS): array
	{
		$sql = "SELECT day, tmin, tmax, tmean, rh_mean, precip, wind_mean, wind_max, radiation, soil_water, nb_hours";
		$sql .= " FROM ".$this->db->prefix()."dolifield_weather_daily";
		$sql .= " WHERE fk_station = ".((int) $stationid)." AND kind = ".((int) $kind);
		$sql .= $this->db->order('day', 'DESC').$this->db->plimit($nb);
		$resql = $this->db->query($sql);
		$result = array();
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$result[] = (array) $obj;
			}
			$this->db->free($resql);
		}
		return $result;
	}
}
