<?php

/**
 * arrivals.php
 *
 * Home Assistant - Bus Stop Times
 *
 * @author     Neil Thompson <neil@spokenlikeageek.com>
 * @copyright  2025 Neil Thompson
 * @license    https://www.gnu.org/licenses/gpl-3.0.en.html  GNU General Public License v3.0
 * @link       https://github.com/williamsdb/Home-Assistant---Bus-Stop-Times Home Assistant - Bus Stop Times on GitHub
 * @see        https://www.spokenlikeageek.com/tag/bus-stop-times/ Blog post
 *
 * ARGUMENTS
 *
 */

 if(!defined('STDIN'))  define('STDIN',  fopen('php://stdin',  'rb'));
 if(!defined('STDOUT')) define('STDOUT', fopen('php://stdout', 'wb'));
 if(!defined('STDERR')) define('STDERR', fopen('php://stderr', 'wb'));

header('Content-Type: application/json; charset=utf-8');

// turn off reporting of notices
error_reporting(0);
ini_set('display_errors', 0);

// Load parameters
try {
    require __DIR__ . '/config.php';
} catch (\Throwable $th) {
    die('config.php file not found. Have you renamed from config_dummy.php?');
}

// Fetch SIRI XML and extract ExpectedArrivalTime values.
error_reporting(E_ALL);
ini_set('display_errors', 1);

// has a stop been specified?
if (isset($_GET['stop']) && !empty($_GET['stop'])) {
    $stop = $_GET['stop'];
}

// has a line been specified?
if (isset($_GET['line']) && !empty($_GET['line'])) {
    $lines = explode(',', $_GET['line']);
    $lines = array_map('trim', $lines); // trim whitespace
}

$url = "$endpoint/siri-sm?api_token=$apiToken&location=$stop";

// Fetch
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
        'Accept: application/xml',
        'User-Agent: PHP SIRI Client'
    ],
]);
$body = curl_exec($ch);
$err  = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if ($body === false || $code < 200 || $code >= 300) {
    fwrite(STDERR, "Request failed (HTTP $code): $err<br>");
    exit(1);
}

// Parse
libxml_use_internal_errors(true);
$xml = simplexml_load_string($body);
if ($xml === false) {
    fwrite(STDERR, "XML parse error\n");
    foreach (libxml_get_errors() as $e) {
        fwrite(STDERR, trim($e->message) . "<br>");
    }
    exit(1);
}

// Register namespace and select visits
$xml->registerXPathNamespace('siri', 'http://www.siri.org.uk/siri');
$visits = $xml->xpath('//siri:StopMonitoringDelivery/siri:MonitoredStopVisit');
if ($visits === false) {
    fwrite(STDERR, "XPath evaluation failed<br>");
    exit(1);
}

// Output ExpectedArrivalTime for each MonitoredStopVisit (N/A if missing)

// Fetch and parse your SIRI XML as before
$results = [];
$now = time();

foreach ($visits as $visit) {
    $visit->registerXPathNamespace('siri', 'http://www.siri.org.uk/siri');

    // LineRef
    $line = $visit->xpath('siri:MonitoredVehicleJourney/siri:LineRef');
    $lineRef = ($line && isset($line[0])) ? (string)$line[0] : '—';

    // If $lines is provided, filter by allowed line refs (case-insensitive, string compare)
    if (isset($lines) && is_array($lines) && !empty($lines)) {
        $allowedLines = array_map('strtolower', array_map('strval', $lines));
        if (!in_array(strtolower((string)$lineRef), $allowedLines, true)) {
            continue;
        }
    }

    $tzLocal = new DateTimeZone('Europe/London');

    // 1) Read raw UTC strings from XML
    $expectedNode = $visit->xpath('siri:MonitoredVehicleJourney/siri:MonitoredCall/siri:ExpectedArrivalTime');
    $aimedNode    = $visit->xpath('siri:MonitoredVehicleJourney/siri:MonitoredCall/siri:AimedArrivalTime');
    $trip_id      = $visit->xpath('siri:MonitoredVehicleJourney/siri:FramedVehicleJourneyRef/siri:DatedVehicleJourneyRef');
    $head_sign    = $visit->xpath('siri:MonitoredVehicleJourney/siri:DestinationName');

    $estimated    = ($expectedNode && isset($expectedNode[0])) ? (string)$expectedNode[0] : $aimedNode[0];

    $expectedUtcStr = ($expectedNode && isset($expectedNode[0])) ? (string)$expectedNode[0] : null;
    $aimedUtcStr    = ($aimedNode && isset($aimedNode[0]))    ? (string)$aimedNode[0]    : null;
    $trip_idStr    = ($trip_id && isset($trip_id[0]))    ? (string)$trip_id[0]    : null;
    $head_signStr    = ($head_sign && isset($head_sign[0]))    ? (string)$head_sign[0]    : null;

    // 2) Convert to DateTime (UTC) for calculations
    $expectedUtc = $expectedUtcStr ? new DateTimeImmutable($expectedUtcStr, new DateTimeZone('UTC')) : null;
    $aimedUtc    = $aimedUtcStr    ? new DateTimeImmutable($aimedUtcStr,    new DateTimeZone('UTC')) : null;

    // 3) Pick sort key in UTC
    $sortKeyUtc = $expectedUtc ?? $aimedUtc;
    $typeLabel  = $expectedUtc ? 'Expected' : 'Aimed';
    $delayedBy  = $expectedUtc ? $aimedUtc->diff($expectedUtc)->format('%i mins') : null;

    // 4) Minutes from now
    if ($sortKeyUtc) {
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $minutesFromNow = (int) round(($sortKeyUtc->getTimestamp() - $nowUtc->getTimestamp()) / 60);
    } else {
        $minutesFromNow = null;
    }

    // 5) Create display strings in local time
    $expectedTime = $expectedUtc ? $expectedUtc->setTimezone($tzLocal)->format('Y-m-d H:i T') : null;
    $aimedTime    = $aimedUtc    ? $aimedUtc->setTimezone($tzLocal)->format('Y-m-d H:i T') : null;

    $results[] = [
      'planned'   => $aimedUtcStr,
      'estimated' => $estimated,
      'delay'     => $delayedBy,
      'trip_id'   => $trip_idStr,
      'cancelled' => false,
      'head_sign' => $head_signStr,
      'alerts'    => false,
      'scheduled_track' => null,
      'track'     => null
    ];
}

// Output JSON
$output = ['times' => $results];  // first 4 only
echo json_encode($output);
