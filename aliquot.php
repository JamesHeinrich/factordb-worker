<?php
// mersenne.ca/aliquot work fetch/submit script
// James Heinrich <james@mersenne.ca>
// https://www.mersenneforum.org/node/1114574
// last-modified: 2026-12-03

$configFileName = 'aliquot.json';
$CONFIG = [];
$configJSONtext = '';
if (is_readable($configFileName)) {
	if ($configJSONtext = trim(file_get_contents($configFileName))) {
		if ((substr($configJSONtext, 0, 1) == '{') && (substr($configJSONtext, -1, 1) == '}')) {
			$CONFIG = json_decode($configJSONtext, true);
			if (json_last_error() != JSON_ERROR_NONE) {
				echo 'invalid JSON in '.realpath($configFileName)."\n:".json_last_error_msg()."\n";
				exit(1);
			}
		}
	}
}
define('IS_WINDOWS', (strtoupper(substr(PHP_OS, 0, 3)) == 'WIN'));
$configDefaults = [
	'gimps_login'     =>    '',   // ** REQUIRED **
	'yafu_executable' => __DIR__.DIRECTORY_SEPARATOR.'yafu'.(IS_WINDOWS ? '-x64.exe' : ''), // can be relative or absolute filename
	'min_digits'      =>    70,  // what range of composites you want to work on
	'max_digits'      =>   140,  // what range of composites you want to work on
	'fetch_at_once'   =>     1,  // how many composites to download and work on at once, the default of one is recommended
	'sleep_seconds'   =>    35,  // if an error is encountered
	'pretest'         => false,  // should normally be FALSE, can set to TRUE to enable pretest-only pre-factoring of composites
	'pretest_ratio'   =>  0.30,  // only applies for "pretest" mode, for normal use set "plan" in yafu.ini
	'max_siqs'        =>    80,  // only applies for "pretest" mode, for normal use set "plan" in yafu.ini
	'log_factors'     => '',     // set to emptystring to disable
	'api_url'         => 'https://www.mersenne.ca/aliquot/index.php',
];
foreach ($configDefaults as $key => $value) {
	if (!isset($CONFIG[$key])) {
		$CONFIG[$key] = $value;
	}
}
$configJSONtextNew = trim(json_encode($CONFIG, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$configError = false;
if (empty($CONFIG['gimps_login'])) {
	echo 'Missing or invalid $CONFIG[gimps_login], please edit '.$configFileName."\n";
	$configError = true;
}
if (!is_readable($CONFIG['yafu_executable']) || !is_executable($CONFIG['yafu_executable'])) {
	echo 'Missing or invalid $CONFIG[yafu_executable]: '.$CONFIG['yafu_executable'].', please edit '.$configFileName."\n";
	$configError = true;
}
if ($configError) {
	if (!file_exists($configFileName)) {
		file_put_contents($configFileName, $configJSONtextNew);
	}
	exit(1);
}
if ($configJSONtextNew != $configJSONtext) {
	file_put_contents($configFileName, $configJSONtextNew);
}

$OPENSSL_ENABLED = (function_exists('openssl_get_cert_locations') && ($openssl_get_cert_locations = openssl_get_cert_locations()) && file_exists($openssl_get_cert_locations['default_cert_file'] ?? ''));


function FilesCleanup() {
	global $CONFIG;
	$FilesToCleanUp = array(
		realpath('session.log'),
		realpath('ggnfs.log'),
		realpath('factor.log'),
		realpath('factor.json'),
		realpath('siqs.dat'),
		realpath('__tmpbatchfile'),
	);
	foreach ($FilesToCleanUp as $filename) {
		if ($filename && file_exists($filename)) {
			echo 'Delete: '.$filename."\n";
			unlink($filename);
		}
	}
	foreach (scandir(__DIR__) as $file) {
		$filename = realpath($file);
		if (preg_match('#^(\.last_.+|nfs\..+|.+\.job|.+\.out|rels[0-9]+_[0-9]+\.dat)$#i', $file)) {
			echo 'Delete: '.$filename."\n";
			unlink($filename);
		}
	}
	return true;
}

function CheckForExit($deletefile=false) {
	if (file_exists('exit.txt')) {
		echo 'exit.txt found, exiting'."\n";
		if ($deletefile) {
			unlink('exit.txt');
		}
		return true;
	}
	return false;
}

/////////////////////////////////////////////////////////////////////
if (empty($CONFIG['gimps_login'])) {
	die('$CONFIG[gimps_login] is empty');
}

do {
	FilesCleanup();
	if (CheckForExit(true)) {
		break;
	}
	$URL_fetch  = $CONFIG['api_url'];
	$URL_fetch .= '?'.($CONFIG['pretest'] ? 'composites_to_pretest' : 'composites_to_factor').'='.$CONFIG['fetch_at_once'];
	$URL_fetch .= '&min_digits='.$CONFIG['min_digits'];
	$URL_fetch .= '&max_digits='.$CONFIG['max_digits'];
	if ($CONFIG['pretest']) {
		$URL_fetch .= '&pretest_ratio='.number_format($CONFIG['pretest_ratio'], 4);
	} else {
		$URL_fetch .= '&return_pretest_ratio=1';
	}
	$URL_fetch .= '&gimps_login='.$CONFIG['gimps_login'];
	$ch = curl_init($URL_fetch);
	curl_setopt_array($ch, [
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_RETURNTRANSFER => true,
	]);
	if (!$OPENSSL_ENABLED) {
		// not recommended but may be required on some PHP installations if you don't have CA certificates properly configured
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
	}
	$curl_output = curl_exec($ch);
	$curl_info = curl_getinfo($ch);
	if ($curl_info['http_code'] == 200) {
		foreach (explode("\n", $curl_output) as $workline) {
			[$bignumber, $pretested] = array_pad(explode(',', trim($workline), 2), 2, '');
			if ($bignumber) {
				if (ctype_digit($bignumber)) {
					$command  = (IS_WINDOWS ? '' : 'nice -n 19 ');
					$command .= escapeshellarg($CONFIG['yafu_executable']);
					$command .= ' '.escapeshellarg($bignumber);
					$command .= ' -terse';
					if ($CONFIG['pretest']) {
						$command .= ' -max_siqs '.$CONFIG['max_siqs'];
						$command .= ' -max_nfs '.$CONFIG['max_siqs'];
						$command .= ' -plan custom';
						$command .= ' -pretest_ratio '.number_format($CONFIG['pretest_ratio'], 4);
					}
					if ($pretested) {
						$command .= ' -work '.number_format(floatval($pretested) * strlen($bignumber), 1);
					}

					$output = '';
					if ($pipe = popen($command, 'rb')) {
						while ($buffer = fread($pipe, 1024)) { // buffer smaller than 1024 might not get all the data we need at once
							$output .= $buffer;
							echo $buffer;
						}
						pclose($pipe);
					} else {
						echo 'FAIL line '.__LINE__."\n";
						exit(1);
					}
					if (preg_match('#'.preg_quote('***factorization:***').'[\r\n]+(([0-9]+)=([0-9\\*]+))[\r\n]+ans = ([0-9]+)($|[\r\n])#sm', $output, $matches)) {
						// one-line factorization output (optional) added in YAFU 3.0
						// could just use it verbatim but may as well take the short time to verify that the listed factors add up (on rare occasion YAFU has had an error where they do not match)
						list($dummy, $one_line_factorization, $one_line_bignumber, $factorlist, $remainder) = $matches;
						if ($bignumber == $one_line_bignumber) { // check again YAFU errors (e.g. https://www.mersenneforum.org/node/1108401?p=1120597#post1120597 or https://www.mersenneforum.org/node/1108401?p=1121395#post1121395)
							if (($remainder != '1') && ($CONFIG['pretest'] !== true)) {
								echo "\n\n\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n\n\n\n".$output."\n\n";
								echo 'remainder('.$remainder.') != 1 on line '.__LINE__."\n";
								print_r($matches);
								exit(1);
							}
							$composite = 1;
							$factors = explode('*', $matches[2]);
							foreach ($factors as $factor) {
								$composite = gmp_mul($composite, $factor);
							}
							if (gmp_strval($composite) == $bignumber) {

								if ($CONFIG['log_factors']) {
									file_put_contents($CONFIG['log_factors'], $one_line_factorization.PHP_EOL, FILE_APPEND);
								}
								$data = [
									'compositefactorization' => (string) $one_line_factorization,
									'gimps_login'            => (string) $CONFIG['gimps_login'],
								];
								if ($CONFIG['pretest']) {
									$data['pretest_ratio'] = (float) $CONFIG['pretest_ratio'];
								}

								$ch = curl_init($CONFIG['api_url']);
								curl_setopt_array($ch, [
									CURLOPT_CONNECTTIMEOUT => 10,
									CURLOPT_TIMEOUT        => 30,
									CURLOPT_RETURNTRANSFER => true,
									CURLOPT_POST           => true,
									CURLOPT_POSTFIELDS     => $data,
								]);
								if (!$OPENSSL_ENABLED) {
									// not recommended but may be required on some PHP installations if you don't have CA certificates properly configured
									curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
									curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
								}
								do {
									$curl_output = curl_exec($ch);
									$curl_info = curl_getinfo($ch);
									if ($curl_info['http_code'] == 200) {
										$JSON = json_decode($curl_output, true);
										if (json_last_error() == JSON_ERROR_NONE) {
											if (!empty($JSON['warning'])) {
												print_r($JSON['warning']);
											}
											if (!empty($JSON['error'])) {
												print_r($JSON['error']);
											}
										} else {
var_dump($curl_output);
var_dump($curl_info);
											echo date('Y-m-d H:i:s').' '.$CONFIG['api_url'].' did not return valid JSON'."\n";
											echo date('Y-m-d H:i:s').' trying again in '.$CONFIG['sleep_seconds'].'s'."\n";
											sleep($CONFIG['sleep_seconds']);
										}
										echo 'Reported C'.strlen($bignumber).' '.$bignumber.' to '.$CONFIG['api_url']."\n\n".str_repeat('~', 50)."\n\n";
									} elseif ($curl_info['http_code'] == 0) {
										echo date('Y-m-d H:i:s').' report to '.$CONFIG['api_url'].' did not succeed, trying again in '.$CONFIG['sleep_seconds'].'s'."\n";
										sleep($CONFIG['sleep_seconds']);
									} elseif ($curl_info['http_code'] == 503) {
										echo date('Y-m-d H:i:s').' server down for maintenance, trying again in '.$CONFIG['sleep_seconds'].'s'."\n";
										sleep($CONFIG['sleep_seconds']);
									} else {
echo 'Unexpected CURL http_code='.$curl_info['http_code']."\n";
var_dump($curl_output);
var_dump($curl_info);
exit;
									}
								} while ($curl_info['http_code'] != 200);

							} else {
								echo "\n\n\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n\n\n\n".$output."\n\n";
								echo 'composite('.$composite.') != bignumber('.$bignumber.') on line '.__LINE__."\n";
								print_r($matches);
								exit(1);
							}
						} else {
							echo $errmsg = "\n\n\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n".date('Y-m-d H:i:s')."\n\n".$output."\n\n".'YAFU error: ***factorization*** output composite does not match input composite (err line '.__LINE__.')'."\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n\n";
							exit(1);
						}
					} else {
						echo $errmsg = "\n\n\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n".date('Y-m-d H:i:s')."\n\n".$output."\n\n".'Did not find ***factorization:*** in output (err line '.__LINE__.')'."\n~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n\n";
// 2026-11-22: weird crashing bug in YAFU
//if (strpos($output, 'starting SIQS on c'.strlen($bignumber).': '.$bignumber)) {
if (strpos($output, 'starting SIQS on c')) {
	file_put_contents('YAFU_crash.txt', date('Y-m-d H:i:s ').$bignumber."\n", FILE_APPEND);
	echo 'Nov-2026 YAFU bug detected, sleeping 10 seconds and trying again'."\n";
	sleep(10);
} else {
	exit(1);
}
					}
				} else {
					echo $URL_fetch."\n";
					echo 'Unexpected value in worktodo:'."\n".$bignumber."\n";
					exit(1);
				}
			}
		}

	} elseif ($curl_info['http_code'] == 204) {
		echo date('Y-m-d H:i:s').' No'.($CONFIG['pretest'] ? ' pretest' : '').' work available ('.$CONFIG['min_digits'].'-'.$CONFIG['max_digits'].' digits), sleeping '.$CONFIG['sleep_seconds'].'s'."\n";
		sleep($CONFIG['sleep_seconds']);
	} else {
echo $URL_fetch."\n";
echo 'Unexpected CURL http_code='.$curl_info['http_code']."\n";
var_dump($curl_output);
var_dump($curl_info);
		echo date('Y-m-d H:i:s').' No'.($CONFIG['pretest'] ? ' pretest' : '').' work available ('.$CONFIG['min_digits'].'-'.$CONFIG['max_digits'].' digits), sleeping '.$CONFIG['sleep_seconds'].'s'."\n";
		sleep($CONFIG['sleep_seconds']);
	}
} while (true);
FilesCleanup();
echo '#EndOfScript'."\n";
