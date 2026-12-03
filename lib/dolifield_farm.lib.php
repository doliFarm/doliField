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
 * \file    lib/dolifield_farm.lib.php
 * \ingroup dolifield
 * \brief   Weather of a farm: box of the farm dossier of doliFarm with the weather of now and of the next days
 *
 * The weather of the farm is the one of the weather point that serves most of its plots (grid point of ERA5-Land,
 * forecasts of MET Norway) and of the station of MeteoHub linked to those plots, if any.
 */

dol_include_once('/dolifield/class/dolifieldweather.class.php');

/**
 * Days of forecast shown in the box of the farm (setup)
 *
 * @return	int
 */
function dolifieldFarmWeatherDays(): int
{
	$days = getDolGlobalInt('DOLIFIELD_FARM_WEATHER_DAYS', 3);
	return max(1, min(9, $days));
}

/**
 * Box of the weather of a farm: now, the next days, the first window suited to the treatments
 *
 * @param	DoliDB	$db		Database handler
 * @param	User	$user	User
 * @param	int		$socid	Farm (third party)
 * @return	string			HTML, '' if the user cannot read the weather
 */
function dolifieldFarmWeatherBox($db, $user, int $socid): string
{
	global $langs;

	if (!isModEnabled('dolifield') || !$user->hasRight('dolifield', 'read') || $socid <= 0) {
		return '';
	}
	$langs->load('dolifield@dolifield');
	$weather = new DoliFieldWeather($db);
	$farm = $weather->getFarmPoints($socid);

	$out = '<div class="div-table-responsive-no-min dolifield-farm-weather">';
	$out .= '<table class="noborder centpercent">';
	$title = img_picto('', 'fa-cloud-sun', 'class="pictofixedwidth"').$langs->trans('WeatherFarmTitle');
	$link = '';
	if ($farm['plotid'] > 0) {
		$link = '<a class="small" href="'.dol_buildpath('/dolifield/dolifield_plot_weather.php', 1).'?id='.((int) $farm['plotid']).'">'.$langs->trans('WeatherFarmDetails').'</a>';
	}
	$out .= '<tr class="liste_titre"><td colspan="5">'.$title.($link !== '' ? '<span class="right floatright">'.$link.'</span>' : '').'</td></tr>';

	if ($farm['grid'] === null) {
		$out .= '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('WeatherFarmNoPoint').'</td></tr>';
		return $out.'</table></div>';
	}

	// Now: the last hour measured by the station (at most 3 hours ago), else the forecast of the hour
	$now = $weather->getNowConditions($farm['grid'], $farm['observed']);
	$limit = DoliFieldWeather::thresholds();
	if ($now !== null) {
		$parts = array();
		if ($now['temp'] !== null) {
			$parts[] = '<strong>'.DoliFieldWeather::num($now['temp']).' &deg;C</strong>';
		}
		if ($now['rh'] !== null) {
			$parts[] = $langs->trans('WeatherFarmRh', DoliFieldWeather::num($now['rh'], 0));
		}
		if ($now['wind'] !== null) {
			$wind = $langs->trans('WeatherFarmWind', DoliFieldWeather::num($now['wind']));
			$parts[] = ($now['wind'] > $limit['wind'] ? '<span class="warning">'.$wind.'</span>' : $wind);
		}
		if ($now['precip'] !== null && $now['precip'] > 0) {
			$parts[] = $langs->trans('WeatherFarmRain', DoliFieldWeather::num($now['precip']));
		}
		$source = ($now['kind'] == DoliFieldWeather::KIND_OBSERVED
			? $langs->trans('WeatherFarmMeasured', dol_escape_htmltag($farm['observed']['label']), dol_print_date($now['time'], 'hour', 'tzuserrel'))
			: $langs->trans('WeatherFarmForecastNow'));
		$out .= '<tr class="oddeven"><td class="nowraponall">'.$langs->trans('WeatherFarmNow').'</td>';
		$out .= '<td colspan="4">'.($now['symbol'] !== '' ? DoliFieldWeather::symbolIcon($now['symbol']).' ' : '').implode(' · ', $parts);
		$out .= ' <span class="opacitymedium small">('.$source.')</span></td></tr>';
	}

	// Next days
	$days = array_slice($weather->getForecastDays((int) $farm['grid']['id']), 0, dolifieldFarmWeatherDays(), true);
	if (count($days)) {
		$out .= '<tr class="liste_titre"><td class="small">'.$langs->trans('Date').'</td><td></td><td class="right small">'.$langs->trans('WeatherFarmTminTmax').'</td>';
		$out .= '<td class="right small">'.$langs->trans('WeatherPrecip').'</td><td class="right small">'.$langs->trans('WeatherWindMaxShort').'</td></tr>';
		foreach ($days as $day => $d) {
			$ts = dol_stringtotime($day.' 12:00:00', 0);
			$frost = ($d['tmin'] !== null && $d['tmin'] <= 0);
			$out .= '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($ts, '%a %d/%m').'</td>';
			$out .= '<td>'.DoliFieldWeather::symbolIcon($d['symbol']).'</td>';
			$out .= '<td class="right nowraponall">'.($d['tmin'] === null ? '' : '<span class="'.($frost ? 'error' : '').'">'.DoliFieldWeather::num($d['tmin']).'</span> / '.DoliFieldWeather::num($d['tmax']).' &deg;C').'</td>';
			$out .= '<td class="right nowraponall">'.($d['precip'] === null ? '' : DoliFieldWeather::num($d['precip']).' mm').'</td>';
			$out .= '<td class="right nowraponall'.($d['wind_max'] !== null && $d['wind_max'] > $limit['wind'] ? ' warning' : '').'">'.($d['wind_max'] === null ? '' : DoliFieldWeather::num($d['wind_max']).' m/s').'</td></tr>';
		}
	} elseif ($now === null) {
		$out .= '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('WeatherFarmNoForecast').'</td></tr>';
	}

	// First window suited to the treatments in the next 48 hours
	if (count($days)) {
		$windows = $weather->getTreatmentWindows((int) $farm['grid']['id'], 48);
		$out .= '<tr class="oddeven"><td colspan="5" class="small">'.img_picto('', 'fa-spray-can', 'class="pictofixedwidth"').$langs->trans('WeatherWindows').': ';
		if (count($windows)) {
			$out .= '<strong>'.dol_print_date($windows[0]['from'], '%a %H:%M', 'tzuserrel').' - '.dol_print_date($windows[0]['to'], 'hour', 'tzuserrel').'</strong>';
			if (count($windows) > 1) {
				$out .= ' <span class="opacitymedium">(+'.(count($windows) - 1).')</span>';
			}
		} else {
			$out .= '<span class="opacitymedium">'.$langs->trans('WeatherNoWindow').'</span>';
		}
		$out .= '</td></tr>';
	}
	$out .= '</table></div>';

	// Point and attribution
	$point = $farm['grid']['label'].($farm['nbpoints'] > 1 ? ' '.$langs->trans('WeatherFarmMorePoints', $farm['nbpointplots'], $farm['nbplots']) : '');
	$out .= '<div class="opacitymedium small">'.dol_escape_htmltag($point).'. '.$langs->trans('WeatherAttributionMetno');
	if ($now !== null && $now['kind'] == DoliFieldWeather::KIND_OBSERVED) {
		$networks = DoliFieldWeather::meteohubAttributions();
		$network = explode('/', $farm['observed']['code'])[0];
		$out .= ' '.$langs->trans('WeatherAttributionMeteohub', dol_escape_htmltag($networks[$network] ?? $network));
	}
	$out .= '</div>';
	return $out;
}
