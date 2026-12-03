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
 * \file    lib/dolifield_plotweather.lib.php
 * \ingroup dolifield
 * \brief   Weather of plots shown in the pages of the suite: now, the next days, the first window suited to the
 *          treatments
 *
 * Used by the plot card of doliFarm and the production plan card of doliTrace (one plot, box in a column) and by the
 * field notebook of doliTrace (one row per plot). The weather of a plot is the one of its grid point of ERA5-Land
 * (forecasts of MET Norway) and of its station of MeteoHub, if any.
 */

dol_include_once('/dolifield/class/dolifieldweather.class.php');

/**
 * Days of forecast shown in the weather boxes (setup)
 *
 * @return	int
 */
function dolifieldWeatherBoxDays(): int
{
	return max(1, min(9, getDolGlobalInt('DOLIFIELD_WEATHER_BOX_DAYS', 3)));
}

/**
 * Weather of a plot: now, next days, first window suited to the treatments (computed once per pair of points)
 *
 * @param	DoliFieldWeather						$weather	Weather service
 * @param	array{grid:?array<string,mixed>,observed:?array<string,mixed>}	$points	Points of the plot
 * @param	array<string,array<string,mixed>>		$cache		Results already computed, by points
 * @return	?array{now:?array<string,mixed>,days:array<string,array<string,mixed>>,windows:array<int,array{from:int,to:int}>,observed:?array<string,mixed>}	Null without grid point
 */
function dolifieldPlotWeatherSummary(DoliFieldWeather $weather, array $points, array &$cache): ?array
{
	if ($points['grid'] === null) {
		return null;
	}
	$key = $points['grid']['id'].'-'.($points['observed']['id'] ?? 0);
	if (!isset($cache[$key])) {
		$cache[$key] = array(
			'now' => $weather->getNowConditions($points['grid'], $points['observed']),
			'days' => array_slice($weather->getForecastDays((int) $points['grid']['id']), 0, dolifieldWeatherBoxDays(), true),
			'windows' => $weather->getTreatmentWindows((int) $points['grid']['id'], 48),
			'observed' => $points['observed'],
		);
	}
	return $cache[$key];
}

/**
 * Text of the weather of now: temperature, humidity, wind (over the threshold in orange), rain of the hour
 *
 * @param	array<string,mixed>		$now		Weather of now (DoliFieldWeather::getNowConditions())
 * @param	bool					$withrh		With the humidity
 * @return	string
 */
function dolifieldWeatherNowHtml(array $now, bool $withrh = true): string
{
	global $langs;

	$limit = DoliFieldWeather::thresholds();
	$parts = array();
	if ($now['temp'] !== null) {
		$parts[] = '<strong>'.DoliFieldWeather::num($now['temp']).' &deg;C</strong>';
	}
	if ($withrh && $now['rh'] !== null) {
		$parts[] = $langs->trans('WeatherBoxRh', DoliFieldWeather::num($now['rh'], 0));
	}
	if ($now['wind'] !== null) {
		$wind = $langs->trans('WeatherBoxWind', DoliFieldWeather::num($now['wind']));
		$parts[] = ($now['wind'] > $limit['wind'] ? '<span class="warning">'.$wind.'</span>' : $wind);
	}
	if ($now['precip'] !== null && $now['precip'] > 0) {
		$parts[] = $langs->trans('WeatherBoxRain', DoliFieldWeather::num($now['precip']));
	}
	return ($now['symbol'] !== '' ? DoliFieldWeather::symbolIcon($now['symbol']).' ' : '').implode(' · ', $parts);
}

/**
 * Source of the weather of now: the station and the hour, or the forecast
 *
 * @param	array<string,mixed>		$now		Weather of now
 * @param	?array<string,mixed>	$observed	Station of MeteoHub
 * @return	string
 */
function dolifieldWeatherNowSource(array $now, ?array $observed): string
{
	global $langs;

	if ($now['kind'] == DoliFieldWeather::KIND_OBSERVED && $observed !== null) {
		return $langs->trans('WeatherBoxMeasured', dol_escape_htmltag($observed['label']), dol_print_date($now['time'], 'hour', 'tzuserrel'));
	}
	return $langs->trans('WeatherBoxForecastNow');
}

/**
 * First window suited to the treatments, with the number of the others
 *
 * @param	array<int,array{from:int,to:int}>	$windows	Windows
 * @return	string
 */
function dolifieldWeatherWindowHtml(array $windows): string
{
	global $langs;

	if (!count($windows)) {
		return '<span class="opacitymedium">'.$langs->trans('WeatherNoWindowShort').'</span>';
	}
	// The end on another day (window through the night): with its day
	$from = $windows[0]['from'];
	$to = $windows[0]['to'];
	$sameday = (dol_print_date($from, '%Y%m%d', 'tzuserrel') === dol_print_date($to - 1, '%Y%m%d', 'tzuserrel'));
	return '<span class="nowraponall">'.dol_print_date($from, '%a %H:%M', 'tzuserrel').' - '.dol_print_date($to, $sameday ? '%H:%M' : '%a %H:%M', 'tzuserrel').'</span>'
		.(count($windows) > 1 ? ' <span class="opacitymedium">(+'.(count($windows) - 1).')</span>' : '');
}

/**
 * Attributions of the sources of a box
 *
 * @param	array<int,array<string,mixed>>	$summaries	Summaries shown
 * @return	string
 */
function dolifieldWeatherBoxAttribution(array $summaries): string
{
	global $langs;

	$out = $langs->trans('WeatherAttributionMetno');
	$networks = array();
	$names = DoliFieldWeather::meteohubAttributions();
	foreach ($summaries as $s) {
		if ($s['now'] !== null && $s['now']['kind'] == DoliFieldWeather::KIND_OBSERVED && $s['observed'] !== null) {
			$network = explode('/', $s['observed']['code'])[0];
			$networks[$network] = $names[$network] ?? $network;
		}
	}
	if (count($networks)) {
		$out .= ' '.$langs->trans('WeatherAttributionMeteohub', dol_escape_htmltag(implode('; ', $networks)));
	}
	return '<div class="opacitymedium small">'.$out.'</div>';
}

/**
 * Box of the weather of one plot, for a column of a card: now, next days, first window suited to the treatments
 *
 * @param	DoliDB	$db		Database handler
 * @param	User	$user	User
 * @param	int		$plotid	Plot of doliFarm
 * @return	string			HTML, '' if the user cannot read the weather
 */
function dolifieldPlotWeatherBox($db, $user, int $plotid): string
{
	global $langs;

	if (!isModEnabled('dolifield') || !$user->hasRight('dolifield', 'read') || $plotid <= 0) {
		return '';
	}
	$langs->load('dolifield@dolifield');
	$weather = new DoliFieldWeather($db);
	$points = $weather->getPlotPoints(array($plotid));
	$cache = array();
	$s = dolifieldPlotWeatherSummary($weather, $points[$plotid] ?? array('grid' => null, 'observed' => null), $cache);

	$out = '<div class="div-table-responsive-no-min dolifield-plot-weather">';
	$out .= '<table class="noborder centpercent">';
	$link = '<a class="small" href="'.dol_buildpath('/dolifield/dolifield_plot_weather.php', 1).'?id='.((int) $plotid).'">'.$langs->trans('WeatherBoxDetails').'</a>';
	$out .= '<tr class="liste_titre"><td colspan="5">'.img_picto('', 'fa-cloud-sun', 'class="pictofixedwidth"').$langs->trans('Weather').'<span class="floatright">'.$link.'</span></td></tr>';
	if ($s === null) {
		$out .= '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('WeatherBoxNoPoint').'</td></tr>';
		return $out.'</table></div>';
	}
	if ($s['now'] !== null) {
		$out .= '<tr class="oddeven"><td class="nowraponall">'.$langs->trans('WeatherBoxNow').'</td>';
		$out .= '<td colspan="4">'.dolifieldWeatherNowHtml($s['now']).' <span class="opacitymedium small">('.dolifieldWeatherNowSource($s['now'], $s['observed']).')</span></td></tr>';
	}
	$limit = DoliFieldWeather::thresholds();
	if (count($s['days'])) {
		$out .= '<tr class="liste_titre"><td class="small">'.$langs->trans('Date').'</td><td></td><td class="right small">'.$langs->trans('WeatherBoxTminTmax').'</td>';
		$out .= '<td class="right small">'.$langs->trans('WeatherPrecip').'</td><td class="right small">'.$langs->trans('WeatherWindMaxShort').'</td></tr>';
		foreach ($s['days'] as $day => $d) {
			$out .= '<tr class="oddeven"><td class="nowraponall">'.dol_print_date(dol_stringtotime($day.' 12:00:00', 0), '%a %d/%m').'</td>';
			$out .= '<td>'.DoliFieldWeather::symbolIcon($d['symbol']).'</td>';
			$out .= '<td class="right nowraponall">'.($d['tmin'] === null ? '' : '<span class="'.($d['tmin'] <= 0 ? 'error' : '').'">'.DoliFieldWeather::num($d['tmin']).'</span> / '.DoliFieldWeather::num($d['tmax']).' &deg;C').'</td>';
			$out .= '<td class="right nowraponall">'.($d['precip'] === null ? '' : DoliFieldWeather::num($d['precip']).' mm').'</td>';
			$out .= '<td class="right nowraponall'.($d['wind_max'] !== null && $d['wind_max'] > $limit['wind'] ? ' warning' : '').'">'.($d['wind_max'] === null ? '' : DoliFieldWeather::num($d['wind_max']).' m/s').'</td></tr>';
		}
		$out .= '<tr class="oddeven"><td colspan="5" class="small">'.img_picto('', 'fa-spray-can', 'class="pictofixedwidth"').$langs->trans('WeatherWindows').': '.dolifieldWeatherWindowHtml($s['windows']).'</td></tr>';
	} elseif ($s['now'] === null) {
		$out .= '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('WeatherBoxNoForecast').'</td></tr>';
	}
	$out .= '</table></div>';
	return $out.dolifieldWeatherBoxAttribution(array($s));
}

/**
 * Table of the weather of some plots, one row per plot: now, the next days, first window suited to the treatments
 *
 * @param	DoliDB										$db		Database handler
 * @param	User										$user	User
 * @param	array<int,array{ref:string,label:string}>	$plots	Plots by id
 * @param	string										$title	Title of the box
 * @param	string										$help	Line under the title
 * @return	string			HTML, '' if the user cannot read the weather or no plot
 */
function dolifieldPlotsWeatherTable($db, $user, array $plots, string $title, string $help = ''): string
{
	global $langs;

	if (!isModEnabled('dolifield') || !$user->hasRight('dolifield', 'read') || !count($plots)) {
		return '';
	}
	$langs->load('dolifield@dolifield');
	$weather = new DoliFieldWeather($db);
	$points = $weather->getPlotPoints(array_keys($plots));
	$cache = array();
	$summaries = array();
	$daykeys = array();
	foreach ($plots as $plotid => $plot) {
		$summaries[$plotid] = dolifieldPlotWeatherSummary($weather, $points[$plotid] ?? array('grid' => null, 'observed' => null), $cache);
		if ($summaries[$plotid] !== null) {
			$daykeys += array_fill_keys(array_keys($summaries[$plotid]['days']), 1);
		}
	}
	ksort($daykeys);
	$daykeys = array_slice(array_keys($daykeys), 0, dolifieldWeatherBoxDays());
	$limit = DoliFieldWeather::thresholds();
	$ncols = 3 + count($daykeys);

	$out = '<div class="div-table-responsive-no-min dolifield-plots-weather">';
	$out .= '<table class="noborder centpercent">';
	$out .= '<tr class="liste_titre"><td colspan="'.$ncols.'">'.img_picto('', 'fa-cloud-sun', 'class="pictofixedwidth"').$title;
	if ($help !== '') {
		$out .= ' <span class="opacitymedium small">'.$help.'</span>';
	}
	$out .= '</td></tr>';
	$out .= '<tr class="liste_titre"><td class="small">'.$langs->trans('WeatherBoxPlot').'</td><td class="small">'.$langs->trans('WeatherBoxNow').'</td>';
	foreach ($daykeys as $day) {
		$out .= '<td class="small center">'.dol_print_date(dol_stringtotime($day.' 12:00:00', 0), '%a %d').'</td>';
	}
	$out .= '<td class="small">'.$langs->trans('WeatherBoxWindow').'</td></tr>';
	foreach ($plots as $plotid => $plot) {
		$s = $summaries[$plotid];
		$name = '<a href="'.dol_buildpath('/dolifield/dolifield_plot_weather.php', 1).'?id='.((int) $plotid).'" title="'.dol_escape_htmltag($langs->trans('WeatherBoxDetails')).'">'.img_picto('', 'fa-cloud-sun', 'class="pictofixedwidth opacitymedium"').dol_escape_htmltag($plot['ref']).'</a>';
		if ($plot['label'] !== '' && $plot['label'] !== $plot['ref']) {
			$name .= ' <span class="opacitymedium">'.dol_escape_htmltag(dol_trunc($plot['label'], 30)).'</span>';
		}
		$out .= '<tr class="oddeven"><td class="tdoverflowmax250">'.$name.'</td>';
		if ($s === null) {
			$out .= '<td colspan="'.($ncols - 1).'" class="opacitymedium small">'.$langs->trans('WeatherBoxNoPoint').'</td></tr>';
			continue;
		}
		$out .= '<td class="nowraponall">'.($s['now'] !== null ? '<span title="'.dol_escape_htmltag(dol_string_nohtmltag(dolifieldWeatherNowSource($s['now'], $s['observed']))).'">'.dolifieldWeatherNowHtml($s['now'], false).'</span>' : '').'</td>';
		foreach ($daykeys as $day) {
			$d = $s['days'][$day] ?? null;
			$out .= '<td class="center nowraponall">';
			if ($d !== null) {
				$title = dol_print_date(dol_stringtotime($day.' 12:00:00', 0), '%A %d/%m').': '.($d['tmin'] === null ? '' : DoliFieldWeather::num($d['tmin']).'/'.DoliFieldWeather::num($d['tmax']).' °C')
					.($d['precip'] !== null ? ', '.DoliFieldWeather::num($d['precip']).' mm' : '').($d['wind_max'] !== null ? ', '.DoliFieldWeather::num($d['wind_max']).' m/s' : '');
				$out .= '<span title="'.dol_escape_htmltag($title).'">'.DoliFieldWeather::symbolIcon($d['symbol']).' ';
				$out .= ($d['tmin'] === null ? '' : '<span class="'.($d['tmin'] <= 0 ? 'error' : '').'">'.DoliFieldWeather::num($d['tmin'], 0).'</span>/'.DoliFieldWeather::num($d['tmax'], 0).'&deg;');
				if ($d['precip'] !== null && $d['precip'] >= 0.5) {
					$out .= ' <span class="small">'.DoliFieldWeather::num($d['precip'], 0).' mm</span>';
				}
				if ($d['wind_max'] !== null && $d['wind_max'] > $limit['wind']) {
					$out .= ' <span class="small warning">'.DoliFieldWeather::num($d['wind_max'], 0).' m/s</span>';
				}
				$out .= '</span>';
			}
			$out .= '</td>';
		}
		$out .= '<td class="small">'.(count($s['days']) ? dolifieldWeatherWindowHtml($s['windows']) : '').'</td></tr>';
	}
	$out .= '</table></div>';
	return $out.dolifieldWeatherBoxAttribution(array_filter($summaries));
}
