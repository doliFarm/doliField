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
 * \file       dolifield_plot_weather.php
 * \ingroup    dolifield
 * \brief      Tab "Weather" of a plot of doliFarm: weather point, precipitation compared with the climate normal,
 *             last days, last months, years
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

dol_include_once('/dolifarm/class/dolifarmplot.class.php');
dol_include_once('/dolifarm/lib/dolifarm_plot.lib.php');
dol_include_once('/dolifarm/lib/dolifarm_access.lib.php');
dol_include_once('/dolifield/class/dolifieldweather.class.php');

$langs->loadLangs(array('dolifarm@dolifarm', 'dolifield@dolifield'));

$id = GETPOSTINT('id');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

if (!isModEnabled('dolifarm') || !isModEnabled('dolifield')) {
	accessforbidden();
}
if (!$user->hasRight('dolifarm', 'dolifarmplot', 'read') || !$user->hasRight('dolifield', 'read')) {
	accessforbidden();
}

$object = new DoliFarmPlot($db);
if ($object->fetch($id, $ref) <= 0) {
	accessforbidden();
}
// Farm of the plot: users restricted to their third parties
dolifarmCheckSocAccess($user, $object);

$weather = new DoliFieldWeather($db);


/*
 * Actions
 */

// Forecast asked now, if the source allows it (Expires)
if ($action == 'forecast' && $user->hasRight('dolifield', 'weather', 'write')) {
	$points = $weather->getPlotStations((int) $object->id);
	if (count($points)) {
		if ($points[0]['forecast_expires'] > dol_now()) {
			setEventMessages($langs->trans('WeatherForecastNotYet', dol_print_date($points[0]['forecast_expires'], 'hour', 'tzuserrel')), null, 'warnings');
		} else {
			$nb = $weather->updateForecast($points[0]);
			if ($nb < 0) {
				setEventMessages($weather->error, null, 'errors');
			} else {
				setEventMessages($nb > 0 ? $langs->trans('WeatherForecastLoaded', $nb) : $langs->trans('WeatherForecastNotModified'), null, 'mesgs');
			}
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $object->id));
	exit;
}


/*
 * View
 */

$title = $langs->trans('DoliFarmPlot').' - '.$langs->trans('Weather');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-dolifield page-plot-weather');

$head = dolifarmplotPrepareHead($object);
print dol_get_fiche_head($head, 'dolifieldweather', $langs->trans('DoliFarmPlot'), -1, $object->picto);
$linkback = '<a href="'.dol_buildpath('/dolifarm/dolifarmplot_list.php', 1).'?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref', '<div class="refidno"></div>');
print '<div class="fichecenter"><div class="underbanner clearboth"></div>';

$hascoords = ($object->geo_lat !== null && $object->geo_lat !== '' && $object->geo_lon !== null && $object->geo_lon !== '' && ((float) $object->geo_lat != 0 || (float) $object->geo_lon != 0));
$points = $weather->getPlotStations((int) $object->id);
$station = (count($points) ? $points[0] : null);
$observed = null;

if (!$hascoords) {
	print '<br><div class="warning">'.$langs->trans('WeatherPlotNoCoords').'</div>';
} elseif ($station === null) {
	print '<br><div class="info">'.$langs->trans('WeatherPlotNoPoint').'</div>';
}

if ($station !== null) {
	// Weather point
	print '<br><table class="border centpercent tableforfield">';
	print '<tr><td class="titlefield">'.$langs->trans('WeatherPoint').'</td><td>'.dol_escape_htmltag($station['label']);
	print ' <span class="opacitymedium">('.$langs->trans('WeatherDistance', DoliFieldWeather::num($station['distance_km'])).')</span></td></tr>';
	print '<tr><td>'.$langs->trans('WeatherSource').'</td><td>'.$langs->trans('WeatherSource_'.$station['source']).'</td></tr>';
	print '<tr><td>'.$langs->trans('WeatherDataPeriod').'</td><td>';
	if ($station['data_to'] !== '') {
		print dol_print_date(dol_stringtotime($station['data_from']), 'day').' - '.dol_print_date(dol_stringtotime($station['data_to']), 'day');
	} elseif ($station['history_status'] == DoliFieldWeather::HISTORY_REQUESTED) {
		print '<span class="opacitymedium">'.$langs->trans('WeatherHistoryRequested').'</span>';
	} elseif ($station['history_status'] == DoliFieldWeather::HISTORY_ERROR) {
		print '<span class="error">'.$langs->trans('WeatherHistoryError').'</span>';
	} else {
		print '<span class="opacitymedium">'.$langs->trans('WeatherHistoryTodo').'</span>';
	}
	print '</td></tr>';
	print '<tr><td>'.$langs->trans('WeatherForecast').'</td><td>';
	if ($station['forecast_run']) {
		print $langs->trans('WeatherForecastRun', dol_print_date($station['forecast_run'], 'dayhour', 'tzuserrel'));
	} else {
		print '<span class="opacitymedium">'.$langs->trans('WeatherForecastTodo').'</span>';
	}
	if ($station['forecast_error'] !== '') {
		print ' <span class="error">'.dol_escape_htmltag($station['forecast_error']).'</span>';
	}
	if ($user->hasRight('dolifield', 'weather', 'write')) {
		print ' <a class="butActionSmall" href="'.dol_escape_htmltag($_SERVER['PHP_SELF'].'?id='.((int) $object->id).'&action=forecast&token='.newToken()).'">'.$langs->trans('WeatherForecastUpdate').'</a>';
	}
	print '</td></tr>';
	// Station of MeteoHub: measured values
	foreach ($points as $point) {
		if ($point['source'] == DoliFieldWeather::SOURCE_METEOHUB) {
			$observed = $point;
			break;
		}
	}
	print '<tr><td>'.$langs->trans('WeatherStation').'</td><td>';
	if ($observed !== null) {
		$network = explode('/', $observed['code'])[0];
		print dol_escape_htmltag($observed['label']).' <span class="opacitymedium">('.$langs->trans('WeatherDistance', DoliFieldWeather::num($observed['distance_km'])).', '.$langs->trans('WeatherNetwork', dol_escape_htmltag($network)).')</span>';
		if ($observed['date_last_load']) {
			print '<br><span class="small">'.$langs->trans('WeatherObservedLast', dol_print_date($observed['date_last_load'], 'dayhour', 'tzuserrel')).'</span>';
		} else {
			print '<br><span class="small opacitymedium">'.$langs->trans('WeatherObservedTodo').'</span>';
		}
		if ($observed['nb_errors'] > 0 && $observed['last_error'] !== '') {
			print ' <span class="error small">'.dol_escape_htmltag($observed['last_error']).'</span>';
		}
	} elseif (!DoliFieldWeather::meteohubEnabled()) {
		print '<span class="opacitymedium">'.$langs->trans('WeatherStationDisabled').'</span>';
	} elseif (!getDolGlobalInt('DOLIFIELD_METEOHUB_SEARCH_DATE')) {
		print '<span class="opacitymedium">'.$langs->trans('WeatherStationNotSearched').'</span>';
	} else {
		print '<span class="opacitymedium">'.$langs->trans('WeatherStationNone', DoliFieldWeather::num(DoliFieldWeather::meteohubMaxKm(), 0)).'</span>';
	}
	print '</td></tr>';
	print '</table>';

	// Forecast: next 48 hours every 3 hours, windows for the treatments, next days
	$now = dol_now();
	$start = (int) (ceil($now / 3600) * 3600);
	$hours = array_filter($weather->getBestHours((int) $station['id'], $start, $start + 51 * 3600), static function (array $h): bool {
		return $h['kind'] == DoliFieldWeather::KIND_FORECAST;
	});
	if (count($hours)) {
		$limit = DoliFieldWeather::thresholds();
		print '<br>';
		print load_fiche_titre($langs->trans('WeatherNext48h'), '', '');
		print '<div class="div-table-responsive">';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th><th></th><th class="right">'.$langs->trans('WeatherTemp').'</th>';
		print '<th class="right">'.$langs->trans('WeatherRh').'</th><th class="right">'.$langs->trans('WeatherWindSpeed').'</th>';
		print '<th class="right">'.$langs->trans('WeatherPrecip3h').'</th></tr>';
		for ($time = $start; $time < $start + 48 * 3600; $time += 3 * 3600) {
			if (!isset($hours[$time])) {
				continue;
			}
			$h = $hours[$time];
			$rain = null;
			for ($k = 1; $k <= 3; $k++) {
				if (isset($hours[$time + $k * 3600]) && $hours[$time + $k * 3600]['precip'] !== null) {
					$rain = (float) $rain + $hours[$time + $k * 3600]['precip'];
				}
			}
			// Arrow towards where the wind goes
			$dir = ($h['dir'] !== null ? ' <span class="fas fa-long-arrow-alt-down" style="transform: rotate('.((int) round($h['dir'])).'deg)" title="'.((int) round($h['dir'])).'&deg;"></span>' : '');
			print '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($time, 'dayhourreduceformat', 'tzuserrel').'</td>';
			print '<td>'.DoliFieldWeather::symbolIcon($h['symbol']).'</td>';
			print '<td class="right">'.($h['temp'] === null ? '' : DoliFieldWeather::num($h['temp']).' &deg;C').'</td>';
			print '<td class="right">'.($h['rh'] === null ? '' : DoliFieldWeather::num($h['rh'], 0).' %').'</td>';
			print '<td class="right nowraponall'.($h['wind'] !== null && $h['wind'] > $limit['wind'] ? ' warning' : '').'">'.($h['wind'] === null ? '' : DoliFieldWeather::num($h['wind']).' m/s').$dir.'</td>';
			print '<td class="right">'.($rain === null ? '' : DoliFieldWeather::num($rain).' mm').'</td>';
			print '</tr>';
		}
		print '</table></div>';

		// Windows suited to the treatments
		$windows = $weather->getTreatmentWindows((int) $station['id'], 48);
		print '<div class="small" style="margin-top: 6px">'.img_picto('', 'fa-spray-can', 'class="pictofixedwidth"').'<strong>'.$langs->trans('WeatherWindows').'</strong>: ';
		if (count($windows)) {
			$list = array();
			foreach ($windows as $w) {
				$list[] = dol_print_date($w['from'], 'dayhourreduceformat', 'tzuserrel').' - '.dol_print_date($w['to'], 'hour', 'tzuserrel');
			}
			print implode('; ', $list);
		} else {
			print '<span class="opacitymedium">'.$langs->trans('WeatherNoWindow').'</span>';
		}
		print ' <span class="opacitymedium">('.$langs->trans('WeatherWindowRule', DoliFieldWeather::num($limit['wind']), DoliFieldWeather::num($limit['temp']), $limit['rainhours'], DoliFieldWeather::num($limit['rain'])).')</span></div>';

		// Next days
		$days = $weather->getForecastDays((int) $station['id']);
		if (count($days)) {
			print '<br>';
			print load_fiche_titre($langs->trans('WeatherNextDays'), '', '');
			print '<div class="div-table-responsive">';
			print '<table class="noborder centpercent">';
			print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th><th></th><th class="right">'.$langs->trans('WeatherTmin').'</th>';
			print '<th class="right">'.$langs->trans('WeatherTmax').'</th><th class="right">'.$langs->trans('WeatherPrecip').'</th>';
			print '<th class="right">'.$langs->trans('WeatherWindMaxShort').'</th></tr>';
			foreach ($days as $day => $d) {
				$ts = dol_stringtotime($day.' 12:00:00', 0);
				print '<tr class="oddeven"><td>'.dol_print_date($ts, 'daytext').'</td><td>'.DoliFieldWeather::symbolIcon($d['symbol']).'</td>';
				print '<td class="right'.($d['tmin'] !== null && $d['tmin'] <= 0 ? ' error' : '').'">'.($d['tmin'] === null ? '' : DoliFieldWeather::num($d['tmin']).' &deg;C').'</td>';
				print '<td class="right">'.($d['tmax'] === null ? '' : DoliFieldWeather::num($d['tmax']).' &deg;C').'</td>';
				print '<td class="right">'.($d['precip'] === null ? '' : DoliFieldWeather::num($d['precip']).' mm').'</td>';
				print '<td class="right">'.($d['wind_max'] === null ? '' : DoliFieldWeather::num($d['wind_max']).' m/s').'</td></tr>';
			}
			print '</table></div>';
			print '<div class="opacitymedium small">'.$langs->trans('WeatherNextDaysHelp').'</div>';
		}
		print '<div class="opacitymedium small">'.$langs->trans('WeatherAttributionMetno').'</div>';
	}
}

// Last days measured by the station (UTC days; the open service gives only the last days: the measured history
// starts when the station is linked)
if ($observed !== null) {
	$obsdays = $weather->getLastDays((int) $observed['id'], 10, DoliFieldWeather::KIND_OBSERVED);
	if (count($obsdays)) {
		print '<br>';
		print load_fiche_titre($langs->trans('WeatherObservedDaysTitle', dol_escape_htmltag($observed['label'])), '', '');
		print '<div class="div-table-responsive">';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th>';
		print '<th class="right">'.$langs->trans('WeatherTmin').'</th><th class="right">'.$langs->trans('WeatherTmax').'</th>';
		print '<th class="right">'.$langs->trans('WeatherRh').'</th><th class="right">'.$langs->trans('WeatherPrecip').'</th>';
		print '<th class="right">'.$langs->trans('WeatherWind').'</th><th class="right">'.$langs->trans('WeatherWindMaxShort').'</th><th class="right">'.$langs->trans('WeatherHours').'</th></tr>';
		foreach ($obsdays as $day) {
			print '<tr class="oddeven"><td>'.dol_print_date(dol_stringtotime($day['day'].' 00:00:00', 1), 'daytext', 'gmt').'</td>';
			print '<td class="right">'.($day['tmin'] === null ? '' : DoliFieldWeather::num((float) $day['tmin']).' °C').'</td>';
			print '<td class="right">'.($day['tmax'] === null ? '' : DoliFieldWeather::num((float) $day['tmax']).' °C').'</td>';
			print '<td class="right">'.($day['rh_mean'] === null ? '' : DoliFieldWeather::num((float) $day['rh_mean'], 0).' %').'</td>';
			print '<td class="right">'.($day['precip'] === null ? '' : DoliFieldWeather::num((float) $day['precip']).' mm').'</td>';
			print '<td class="right">'.($day['wind_mean'] === null ? '' : DoliFieldWeather::num((float) $day['wind_mean']).' m/s').'</td>';
			print '<td class="right">'.($day['wind_max'] === null ? '' : DoliFieldWeather::num((float) $day['wind_max']).' m/s').'</td>';
			print '<td class="right'.((int) $day['nb_hours'] < 24 ? ' opacitymedium' : '').'">'.((int) $day['nb_hours']).'</td>';
			print '</tr>';
		}
		print '</table></div>';
		$networks = DoliFieldWeather::meteohubAttributions();
		$network = explode('/', $observed['code'])[0];
		print '<div class="opacitymedium small">'.$langs->trans('WeatherObservedDaysHelp').' '.$langs->trans('WeatherAttributionMeteohub', dol_escape_htmltag($networks[$network] ?? $network)).'</div>';
	}
}

if ($station !== null && $station['data_to'] !== '') {
	$stationid = (int) $station['id'];
	$lastday = $station['data_to'];
	$lastts = dol_stringtotime($lastday.' 00:00:00', 1);
	$normfrom = 1991;
	$normto = 2020;
	$monthly = $weather->getMonthly($stationid);

	// Precipitation of the last days, compared with the same days of the years of the climate normal
	print '<br>';
	print load_fiche_titre($langs->trans('WeatherPrecipTitle', dol_print_date($lastts, 'day', 'gmt')), '', '');
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Period').'</th><th class="right">'.$langs->trans('WeatherPrecip').'</th>';
	print '<th class="right">'.$langs->trans('WeatherNormal', $normfrom, $normto).'</th><th class="right">'.$langs->trans('WeatherDifference').'</th></tr>';
	foreach (array(30, 90, 180, 365) as $nbdays) {
		$from = dol_print_date(dol_time_plus_duree($lastts, -($nbdays - 1), 'd'), '%Y-%m-%d', 'gmt');
		$period = $weather->getPeriodPrecip($stationid, $from, $lastday, $normfrom, $normto);
		print '<tr class="oddeven"><td>'.$langs->trans('WeatherLastDays', $nbdays).'</td>';
		print '<td class="right">'.($period['precip'] === null ? '' : DoliFieldWeather::num($period['precip'], 0).' mm').'</td>';
		print '<td class="right">'.($period['normal'] === null ? '' : DoliFieldWeather::num($period['normal'], 0).' mm').'</td>';
		print '<td class="right">';
		if ($period['precip'] !== null && $period['normal'] !== null && $period['normal'] > 0) {
			$diff = ($period['precip'] - $period['normal']) / $period['normal'] * 100;
			print '<span class="'.($diff < -20 ? 'error' : ($diff > 20 ? 'ok' : '')).'">'.($diff > 0 ? '+' : '').DoliFieldWeather::num($diff, 0).' %'.'</span>';
		}
		print '</td></tr>';
	}
	print '</table></div>';

	// Last days
	print '<br>';
	print load_fiche_titre($langs->trans('WeatherLastDaysTitle'), '', '');
	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th>';
	print '<th class="right">'.$langs->trans('WeatherTmin').'</th><th class="right">'.$langs->trans('WeatherTmax').'</th>';
	print '<th class="right">'.$langs->trans('WeatherRh').'</th><th class="right">'.$langs->trans('WeatherPrecip').'</th>';
	print '<th class="right">'.$langs->trans('WeatherWind').'</th><th class="right">'.$langs->trans('WeatherRadiation').'</th>';
	print '<th class="right">'.$langs->trans('WeatherSoilWater').'</th></tr>';
	foreach ($weather->getLastDays($stationid, 14) as $day) {
		print '<tr class="oddeven"><td>'.dol_print_date(dol_stringtotime($day['day'].' 00:00:00', 1), 'daytext', 'gmt').'</td>';
		print '<td class="right">'.($day['tmin'] === null ? '' : DoliFieldWeather::num((float) $day['tmin']).' °C').'</td>';
		print '<td class="right">'.($day['tmax'] === null ? '' : DoliFieldWeather::num((float) $day['tmax']).' °C').'</td>';
		print '<td class="right">'.($day['rh_mean'] === null ? '' : DoliFieldWeather::num((float) $day['rh_mean'], 0).' %').'</td>';
		print '<td class="right">'.($day['precip'] === null ? '' : DoliFieldWeather::num((float) $day['precip']).' mm').'</td>';
		print '<td class="right">'.($day['wind_mean'] === null ? '' : DoliFieldWeather::num((float) $day['wind_mean']).' m/s').'</td>';
		print '<td class="right">'.($day['radiation'] === null ? '' : DoliFieldWeather::num((float) $day['radiation']).' MJ/m²').'</td>';
		print '<td class="right">'.($day['soil_water'] === null ? '' : DoliFieldWeather::num((float) $day['soil_water'] * 100, 0).' %').'</td>';
		print '</tr>';
	}
	print '</table></div>';

	// Last 12 months, compared with the climate normal of the month
	$normals = array();
	foreach ($monthly as $ym => $m) {
		$y = (int) substr($ym, 0, 4);
		$mo = (int) substr($ym, 5, 2);
		$daysinmonth = (int) gmdate('t', gmmktime(0, 0, 0, $mo, 1, $y));
		if ($y < $normfrom || $y > $normto || $m['days'] < $daysinmonth) {
			continue;
		}
		if (!isset($normals[$mo])) {
			$normals[$mo] = array('precip' => 0.0, 'np' => 0, 'tmin' => 0.0, 'tmax' => 0.0, 'nt' => 0);
		}
		if ($m['precip'] !== null && $m['precipdays'] >= $daysinmonth) {
			$normals[$mo]['precip'] += $m['precip'];
			$normals[$mo]['np']++;
		}
		if ($m['tmin'] !== null && $m['tmax'] !== null) {
			$normals[$mo]['tmin'] += $m['tmin'];
			$normals[$mo]['tmax'] += $m['tmax'];
			$normals[$mo]['nt']++;
		}
	}
	print '<br>';
	print load_fiche_titre($langs->trans('WeatherMonthsTitle'), '', '');
	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Month').'</th>';
	print '<th class="right">'.$langs->trans('WeatherPrecip').'</th><th class="right">'.$langs->trans('WeatherNormalShort').'</th>';
	print '<th class="right">'.$langs->trans('WeatherTminMean').'</th><th class="right">'.$langs->trans('WeatherNormalShort').'</th>';
	print '<th class="right">'.$langs->trans('WeatherTmaxMean').'</th><th class="right">'.$langs->trans('WeatherNormalShort').'</th></tr>';
	$lastmonths = array_slice(array_keys($monthly), -12);
	foreach (array_reverse($lastmonths) as $ym) {
		$m = $monthly[$ym];
		$mo = (int) substr($ym, 5, 2);
		$n = $normals[$mo] ?? null;
		$daysinmonth = (int) gmdate('t', gmmktime(0, 0, 0, $mo, 1, (int) substr($ym, 0, 4)));
		$partial = ($m['days'] < $daysinmonth);
		print '<tr class="oddeven"><td>'.dol_print_date(dol_mktime(12, 0, 0, $mo, 1, (int) substr($ym, 0, 4)), '%B %Y').($partial ? ' <span class="opacitymedium small">('.$langs->trans('WeatherPartialMonth', $m['days']).')</span>' : '').'</td>';
		print '<td class="right">'.($m['precip'] === null ? '' : DoliFieldWeather::num($m['precip'], 0).' mm').'</td>';
		print '<td class="right opacitymedium">'.($n && $n['np'] ? DoliFieldWeather::num($n['precip'] / $n['np'], 0).' mm' : '').'</td>';
		print '<td class="right">'.($m['tmin'] === null ? '' : DoliFieldWeather::num($m['tmin']).' °C').'</td>';
		print '<td class="right opacitymedium">'.($n && $n['nt'] ? DoliFieldWeather::num($n['tmin'] / $n['nt']).' °C' : '').'</td>';
		print '<td class="right">'.($m['tmax'] === null ? '' : DoliFieldWeather::num($m['tmax']).' °C').'</td>';
		print '<td class="right opacitymedium">'.($n && $n['nt'] ? DoliFieldWeather::num($n['tmax'] / $n['nt']).' °C' : '').'</td>';
		print '</tr>';
	}
	print '</table></div>';

	// Years
	$years = array();
	foreach ($monthly as $ym => $m) {
		$y = (int) substr($ym, 0, 4);
		if (!isset($years[$y])) {
			$years[$y] = array('precip' => 0.0, 'precipdays' => 0, 'days' => 0, 'tmin' => 0.0, 'tmax' => 0.0, 'nt' => 0);
		}
		$years[$y]['precip'] += (float) $m['precip'];
		$years[$y]['precipdays'] += $m['precipdays'];
		$years[$y]['days'] += $m['days'];
		if ($m['tmin'] !== null && $m['tmax'] !== null) {
			$years[$y]['tmin'] += $m['tmin'] * $m['days'];
			$years[$y]['tmax'] += $m['tmax'] * $m['days'];
			$years[$y]['nt'] += $m['days'];
		}
	}
	krsort($years);
	print '<br>';
	print load_fiche_titre($langs->trans('WeatherYearsTitle'), '', '');
	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Year').'</th><th class="right">'.$langs->trans('WeatherPrecip').'</th>';
	print '<th class="right">'.$langs->trans('WeatherTminMean').'</th><th class="right">'.$langs->trans('WeatherTmaxMean').'</th><th></th></tr>';
	foreach ($years as $y => $yd) {
		$daysinyear = ((int) gmdate('t', gmmktime(0, 0, 0, 2, 1, $y)) == 29 ? 366 : 365);
		print '<tr class="oddeven"><td>'.$y.'</td>';
		print '<td class="right">'.($yd['precipdays'] ? DoliFieldWeather::num($yd['precip'], 0).' mm' : '').'</td>';
		print '<td class="right">'.($yd['nt'] ? DoliFieldWeather::num($yd['tmin'] / $yd['nt']).' °C' : '').'</td>';
		print '<td class="right">'.($yd['nt'] ? DoliFieldWeather::num($yd['tmax'] / $yd['nt']).' °C' : '').'</td>';
		print '<td class="opacitymedium small">'.($yd['days'] < $daysinyear ? $langs->trans('WeatherPartialYear', $yd['days']) : '').'</td>';
		print '</tr>';
	}
	print '</table></div>';
}

print '<br><div class="opacitymedium small">'.$langs->trans('WeatherDaysUtc').' '.$langs->trans('WeatherAttributionEra5').'</div>';

print '</div>';
print dol_get_fiche_end();

llxFooter();
$db->close();
