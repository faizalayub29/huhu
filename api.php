<?php
error_reporting(0);
set_time_limit(120);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']); exit;
}

$body        = json_decode(file_get_contents('php://input'), true);
$userMessage = trim($body['message'] ?? '');
if (empty($userMessage)) { echo json_encode(['error' => 'Empty message']); exit; }

// --- Parse CSV ---
$csvPath = __DIR__ . '/malaysia_house_price_data_2025.csv';
if (!file_exists($csvPath)) {
    echo json_encode(['error' => 'Dataset not found: malaysia_house_price_data_2025.csv']); exit;
}

$rows = [];
$fh   = fopen($csvPath, 'r');
$hdrs = fgetcsv($fh, 0, ',', '"', '\\');
while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
    if (count($row) >= count($hdrs)) {
        $rows[] = array_combine($hdrs, array_slice($row, 0, count($hdrs)));
    }
}
fclose($fh);

// --- Filter to relevant rows ---
$relevant = filterRows($rows, $userMessage);
$count    = count($relevant);

// Build compact CSV context
$ctx = implode(',', $hdrs) . "\n";
foreach ($relevant as $r) {
    $ctx .= implode(',', array_values($r)) . "\n";
}

// --- Build prompt ---
$prompt =
"You are a helpful Malaysian real estate assistant.\n" .
"Dataset: 2025 Malaysian property transactions.\n" .
"Columns: Township, Area, State, Tenure, Type, Median_Price (MYR), Median_PSF (MYR/sqft), Transactions (higher = more reliable data).\n\n" .
"PROPERTY DATA ({$count} records):\n" .
$ctx .
"\nUSER QUERY: {$userMessage}\n\n" .
"IMPORTANT: Return ONLY 3 properties max. No more.\n" .
"Respond with:\n" .
"1. A markdown table (3 rows only): Township | Type | Tenure | Median Price | Transactions\n" .
"2. One sentence best-pick recommendation\n" .
"Format prices as RM X,XXX. Keep response short.";

// --- Setup environment for Claude CLI ---
$home   = getenv('HOME') ?: '/tmp';
$path   = '/usr/local/bin:/opt/homebrew/bin:/opt/homebrew/sbin:/usr/bin:/bin:' . (getenv('PATH') ?: '');
$claude = trim(shell_exec('which claude 2>/dev/null')) ?: 'claude';

// Write prompt to temp file to avoid shell arg-length limits
$tmp = tempnam(sys_get_temp_dir(), 'myhse_');
file_put_contents($tmp, $prompt);

// Use shell_exec so we can redirect stdin (<)
$cmd    = 'HOME=' . escapeshellarg($home)
        . ' PATH=' . escapeshellarg($path)
        . ' ' . escapeshellarg($claude)
        . ' -p < ' . escapeshellarg($tmp)
        . ' 2>&1';
$output = shell_exec($cmd);
unlink($tmp);

// Strip ANSI colour codes Claude CLI may emit
$output = preg_replace('/\x1b\[[0-9;]*[mGKHF]/u', '', $output ?? '');
$output = trim($output);

if (empty($output)) {
    echo json_encode([
        'error' => 'Claude CLI returned no output. Make sure `claude` is installed and authenticated (`claude auth login`).',
    ]); exit;
}

echo json_encode(['response' => $output]);

// ---------------------------------------------------------------------------
// Filter rows based on natural-language query keywords
// ---------------------------------------------------------------------------
function filterRows(array $rows, string $query): array
{
    $q = strtolower($query);

    // State detection
    $states = [
        'kl'               => 'kuala lumpur',
        'kuala lumpur'     => 'kuala lumpur',
        'selangor'         => 'selangor',
        'penang'           => 'penang',
        'johor'            => 'johor',
        'perak'            => 'perak',
        'negeri sembilan'  => 'negeri sembilan',
        'melaka'           => 'melaka',
        'kedah'            => 'kedah',
        'pahang'           => 'pahang',
        'terengganu'       => 'terengganu',
        'kelantan'         => 'kelantan',
        'sabah'            => 'sabah',
        'sarawak'          => 'sarawak',
        'putrajaya'        => 'putrajaya',
    ];
    $stateFilter = null;
    foreach ($states as $kw => $canonical) {
        if (strpos($q, $kw) !== false) { $stateFilter = $canonical; break; }
    }

    // Price ceiling (handles "400k", "400,000", "rm400k", "rm 500,000")
    $priceLimit = null;
    if (preg_match('/(?:rm\s*)?(\d[\d,]*)\s*k\b/i', $q, $m)) {
        $priceLimit = (float) str_replace(',', '', $m[1]) * 1000;
    } elseif (preg_match('/(?:rm\s*)?(\d[\d,]{4,})/i', $q, $m)) {
        $priceLimit = (float) str_replace(',', '', $m[1]);
    }

    // Area keywords
    $areaList = [
        'shah alam','petaling jaya','subang jaya','subang','klang','ampang',
        'cheras','puchong','damansara','kepong','setapak','mont kiara','bangsar',
        'johor bahru','ipoh','georgetown','seremban','kajang','rawang',
        'cyberjaya','nilai','sepang','ulu tiram','tebrau','skudai','iskandar',
        'batu pahat','muar','kluang','kulai','pasir gudang',
    ];
    $areaFilters = [];
    foreach ($areaList as $a) {
        if (strpos($q, $a) !== false) $areaFilters[] = $a;
    }

    // Property type
    $typeFilter = null;
    $typeMap = [
        'terrace'           => 'terrace',
        'apartment'         => 'apartment',
        'condo'             => 'condominium',
        'condominium'       => 'condominium',
        'flat'              => 'flat',
        'semi d'            => 'semi d',
        'bungalow'          => 'bungalow',
        'service residence' => 'service residence',
        'townhouse'         => 'townhouse',
    ];
    foreach ($typeMap as $kw => $val) {
        if (strpos($q, $kw) !== false) { $typeFilter = $val; break; }
    }

    // Tenure
    $tenureFilter = null;
    if (strpos($q, 'freehold') !== false)      $tenureFilter = 'freehold';
    elseif (strpos($q, 'leasehold') !== false) $tenureFilter = 'leasehold';

    // Apply filters
    $filtered = array_filter($rows, function($row) use ($stateFilter, $priceLimit, $areaFilters, $typeFilter, $tenureFilter) {
        $sl = strtolower($row['State']);
        $al = strtolower($row['Area'] . ' ' . $row['Township']);
        $tl = strtolower($row['Type']);
        $ul = strtolower($row['Tenure']);

        if ($stateFilter  && strpos($sl, $stateFilter) === false)  return false;
        if ($priceLimit   && (float)$row['Median_Price'] > $priceLimit) return false;
        if ($typeFilter   && strpos($tl, $typeFilter) === false)   return false;
        if ($tenureFilter && strpos($ul, $tenureFilter) === false)  return false;
        if (!empty($areaFilters)) {
            $hit = false;
            foreach ($areaFilters as $af) {
                if (strpos($al, $af) !== false) { $hit = true; break; }
            }
            if (!$hit) return false;
        }
        return true;
    });

    $filtered = array_values($filtered);

    // Sort by transaction volume desc (most reliable prices first)
    usort($filtered, function($a, $b) {
        return (int)$b['Transactions'] - (int)$a['Transactions'];
    });

    // Cap at 80 rows to keep prompt size reasonable
    if (count($filtered) > 80) $filtered = array_slice($filtered, 0, 80);

    // Fallback: no matches → top 30 nationally by transaction volume
    if (empty($filtered)) {
        $all = $rows;
        usort($all, function($a, $b) { return (int)$b['Transactions'] - (int)$a['Transactions']; });
        $filtered = array_slice($all, 0, 30);
    }

    return $filtered;
}
