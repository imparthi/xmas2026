<?php
declare(strict_types=1);

// On Hostinger, keep the server's settings beside public_html.
$privateConfig = dirname(__DIR__) . '/magiban-private.php';
if (is_readable($privateConfig)) {
    require_once $privateConfig;
}

session_name('xmas_competition');
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Strict', 'path' => '/']);
session_start();

$action = $_GET['action'] ?? '';
$dataFile = __DIR__ . '/data/registrations.enc';

function jsonResponse(array $value, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($value, JSON_UNESCAPED_UNICODE); exit;
}
function adminReady(): bool {
    $hash = getenv('DASHBOARD_PASSWORD_HASH') ?: '';
    $passwordConfigured = $hash !== ''
        ? password_get_info($hash)['algo'] !== null
        : strlen(getenv('DASHBOARD_PASSWORD') ?: '') >= 12;
    return $passwordConfigured && strlen(getenv('REGISTRATION_ENCRYPTION_KEY') ?: '') >= 32;
}

function dashboardPasswordMatches(string $password): bool {
    $hash = getenv('DASHBOARD_PASSWORD_HASH') ?: '';
    return $hash !== ''
        ? password_verify($password, $hash)
        : hash_equals(getenv('DASHBOARD_PASSWORD') ?: '', $password);
}
function requireAdmin(): void { if (empty($_SESSION['admin'])) jsonResponse(['error' => 'Sign in to view this dashboard.'], 401); }
function readEntries(string $file): array {
    if (!is_file($file)) return [];
    $raw = file_get_contents($file); if ($raw === false || strlen($raw) < 28) return [];
    $nonce = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $cipher = substr($raw, 28);
    $key = hash('sha256', getenv('REGISTRATION_ENCRYPTION_KEY') ?: '', true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'xmas-registry-v1');
    if ($plain === false) throw new RuntimeException('Could not decrypt saved registrations. Check REGISTRATION_ENCRYPTION_KEY.');
    $entries = json_decode($plain, true); return is_array($entries) ? $entries : [];
}
function writeEntries(string $file, array $entries): void {
    $dir = dirname($file); if (!is_dir($dir)) mkdir($dir, 0700, true);
    $key = hash('sha256', getenv('REGISTRATION_ENCRYPTION_KEY') ?: '', true);
    $nonce = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt(json_encode($entries, JSON_UNESCAPED_UNICODE), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'xmas-registry-v1');
    if ($cipher === false) throw new RuntimeException('Could not encrypt registrations.');
    $tmp = $file . '.tmp'; file_put_contents($tmp, $nonce . $tag . $cipher, LOCK_EX); chmod($tmp, 0600); rename($tmp, $file);
}
function csvSafeText(string $value): string {
    return preg_match('/^[[:space:]]*[=+@-]/', $value) ? "'" . $value : $value;
}
function games(): array { return require __DIR__ . '/games.php'; }

function recordedGameLabels(): array {
    return games() + [
        'tableau' => 'திருமறை திருக்காட்சி - மாறுவேட போட்டி',
        'game-7' => 'விளையாட்டு 7 · Game 7 (பெயர் பின்னர் சேர்க்கப்படும்)',
        'game-8' => 'விளையாட்டு 8 · Game 8 (பெயர் பின்னர் சேர்க்கப்படும்)',
    ];
}
function csvRows(string $contents): array {
    $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
    $lines = preg_split('/\r\n|\n|\r/', trim($contents)); if (!$lines || count($lines) < 2) return [];
    $headers = array_map(static fn($v) => strtolower(trim((string)$v)), str_getcsv(array_shift($lines)));
    $find = static function(array $needles) use ($headers): int {
        foreach ($headers as $i => $header) foreach ($needles as $needle) if (str_contains($header, $needle)) return $i;
        return -1;
    };
    $name = $find(['name', 'participant', 'student']); $game = $find(['game', 'event', 'competition']); $category = $find(['category', 'division', 'junior/senior']);
    if ($name < 0 || $game < 0 || $category < 0) throw new RuntimeException('CSV must include columns for name, game, and category.');
    $phone = $find(['phone', 'mobile', 'contact']); $email = $find(['email', 'e-mail']); $result = [];
    foreach ($lines as $line) {
        if (trim($line) === '') continue; $cols = str_getcsv($line);
        $entry = ['name'=>trim((string)($cols[$name] ?? '')), 'game'=>trim((string)($cols[$game] ?? '')), 'category'=>trim((string)($cols[$category] ?? '')), 'phone'=>$phone >= 0 ? trim((string)($cols[$phone] ?? '')) : '', 'email'=>$email >= 0 ? trim((string)($cols[$email] ?? '')) : ''];
        if ($entry['name'] !== '' && $entry['game'] !== '' && $entry['category'] !== '') $result[] = $entry;
    }
    return $result;
}
if (str_starts_with($action, 'api/')) {
    header('Cache-Control: no-store');
    if ($action === 'api/login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!adminReady()) jsonResponse(['error'=>'Dashboard password or registration encryption is not configured.'], 503);
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $submittedPassword = $body['password'] ?? null;
        if (!is_string($submittedPassword) || !dashboardPasswordMatches($submittedPassword)) {
            usleep(350000);
            jsonResponse(['error'=>'That password did not match.'], 401);
        }
        session_regenerate_id(true); $_SESSION['admin'] = true; jsonResponse(['ok'=>true]);
    }
    if ($action === 'api/logout' && $_SERVER['REQUEST_METHOD'] === 'POST') { $_SESSION = []; session_destroy(); jsonResponse(['ok'=>true]); }
    if ($action === 'api/register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!adminReady()) jsonResponse(['error'=>'Registration storage is not configured yet.'], 503);
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $name = trim((string)($body['name'] ?? '')); $phone = trim((string)($body['phone'] ?? '')); $email = trim((string)($body['email'] ?? ''));
        $category = trim((string)($body['category'] ?? '')); $selected = array_values(array_unique(array_map('strval', $body['games'] ?? [])));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || mb_strlen($phone) < 6 || mb_strlen($phone) > 30 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || !in_array($category, ['junior','senior'], true) || count($selected) < 1) jsonResponse(['error'=>'பெயர், தொலைபேசி எண், பிரிவு மற்றும் குறைந்தது ஒரு விளையாட்டைச் சரிபார்க்கவும்.'], 400);
        $gender = $body['gender'] ?? '';
        $rawAge = $body['age'] ?? null;
        $age = (is_string($rawAge) || is_int($rawAge))
            ? filter_var($rawAge, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]])
            : false;
        $parentName = is_string($body['parentName'] ?? null) ? trim($body['parentName']) : '';
        if (!in_array($gender, ['male', 'female'], true) ||
            $age === false || $parentName === '' || mb_strlen($parentName) > 100) {
            jsonResponse(['error'=>'பாலினம், வயது மற்றும் தாய் / தந்தை பெயரைச் சரிபார்க்கவும். Please check gender, age, and parent name.'], 400);
        }
        if (($body['termsAccepted'] ?? false) !== true) {
            jsonResponse(['error'=>'விதிமுறைகளைப் படித்து, ஒப்புதல் பெட்டியைத் தேர்வு செய்யவும். Please acknowledge the terms.'], 400);
        }
        $activeGames = games();
        foreach ($selected as $game) {
            if (!array_key_exists($game, $activeGames)) {
                jsonResponse(['error'=>'தேர்ந்தெடுக்கப்பட்ட விளையாட்டைச் சரிபார்க்கவும்.'], 400);
            }
        }
        try {
            $entries = readEntries($dataFile);
            $entries[] = [
                'id' => bin2hex(random_bytes(8)),
                'name' => $name,
                'gender' => $gender,
                'age' => $age,
                'parentName' => $parentName,
                'phone' => $phone,
                'email' => $email,
                'category' => $category,
                'games' => $selected,
                'termsAccepted' => true,
                'createdAt' => date(DATE_ATOM),
            ];
            writeEntries($dataFile, $entries);
            jsonResponse(['ok'=>true]);
        }
        catch (Throwable $e) { jsonResponse(['error'=>'பதிவைச் சேமிக்க முடியவில்லை. மீண்டும் முயற்சிக்கவும்.'], 500); }
    }
    if ($action === 'api/entries') {
        requireAdmin();
        try {
            $entries = readEntries($dataFile);
            $activeGames = games();
            $gameLabels = recordedGameLabels();
            $dashboardGames = $activeGames;
            foreach ($entries as $entry) {
                foreach ($entry['games'] as $game) {
                    $dashboardGames[$game] ??= $gameLabels[$game] ?? $game;
                }
            }
            jsonResponse(['entries' => $entries, 'games' => $dashboardGames, 'activeGameCount' => count($activeGames)]);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    }
    if ($action === 'api/export') {
        requireAdmin(); try { $entries = readEntries($dataFile); } catch (Throwable $e) { jsonResponse(['error'=>$e->getMessage()], 500); }
        $gameFilter = trim((string)($_GET['game'] ?? '')); if ($gameFilter !== '') $entries = array_values(array_filter($entries, static fn($e) => in_array($gameFilter, $e['games'], true)));
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="xmas-registrations.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Name', 'Phone', 'Email', 'Category', 'Game', 'Registered at', 'Gender', 'Age', 'Parent name', 'Terms acknowledged'], ',', '"', '');
        $gameLabels = recordedGameLabels();
        foreach ($entries as $entry) {
            foreach ($entry['games'] as $game) {
                if ($gameFilter !== '' && $game !== $gameFilter) continue;
                fputcsv($out, [
                    csvSafeText($entry['name']),
                    csvSafeText($entry['phone']),
                    csvSafeText($entry['email']),
                    $entry['category'],
                    $gameLabels[$game] ?? $game,
                    $entry['createdAt'] ?? '',
                    $entry['gender'] ?? '',
                    $entry['age'] ?? '',
                    csvSafeText($entry['parentName'] ?? ''),
                    ($entry['termsAccepted'] ?? false) ? 'Yes' : '',
                ], ',', '"', '');
            }
        }
        fclose($out);
        exit;
    }
    jsonResponse(['error'=>'Unknown action.'], 404);
}
?>
<!doctype html>
<html lang="ta"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#075985"><title>MAGIZHMAN</title><link rel="icon" type="image/png" href="assets/church-logo.png"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>"></head>
<body>
<header class="site-head"><a class="brand" href="./"><img class="brand-logo" src="assets/church-logo.png" alt="" width="44" height="44"><span>MAGIZHMAN<small>CHRISTMAS GAMES · 2026</small></span></a><nav class="site-nav" aria-label="Site navigation">
    <a class="head-link" href="#register">பதிவு <span lang="en">Register</span></a>
    <a class="head-link header-dashboard admin-link" href="?dashboard=1">ஏற்பாட்டாளர் <span lang="en">Dashboard</span></a>
</nav></header>
<main id="home">
<section class="hero festival-hero">
    <div class="hero-snow" aria-hidden="true">
        <span>❄︎</span><span>❅</span><span>❆</span><span>❄︎</span><span>❅</span><span>❆</span>
        <span>❅</span><span>❄︎</span><span>❆</span><span>❅</span><span>❆</span><span>❄︎</span>
    </div>
    <div class="hero-copy">
        <div class="festival-identity">
            <img class="church-logo event-church-logo" src="assets/church-logo.png" alt="CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயச் சின்னம்" width="88" height="88">
            <time datetime="2026-12-25"><strong>25</strong><span>டிசம்பர்<br><span lang="en">DECEMBER 2026</span></span></time>
        </div>
        <h1 class="event-title"><span class="event-place">தேவணம்பாளையம்</span><em>கிறிஸ்துமஸ்<br>பெருவிழா 2026</em></h1>
        <div class="hero-text event-instructions">
            <p><strong>காங்கேயம் - தேவணம்பாளையம்</strong>, CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயத்தின் கிறிஸ்துமஸ் பெருவிழா டிசம்பர் மாதம் 25 ஆம் நாள் நடைபெறுவதை ஒட்டி நடைபெறும் தனிநபர் மற்றும் அறிவுசார் போட்டிகளுக்கான பதிவு படிவம்.</p>
            <p>ஆங்கிலம் அல்லது தமிழ் மொழியில் உங்கள் விபரங்களை பதிவுசெய்யலாம்.</p>
            <p><strong>போட்டிகள் குறித்து மேலும் விபரங்கள் அறிய தொடர்பு கொள்ளலாம். <a href="tel:+919620073200">9620073200</a> (பார்த்திபன்)</strong></p>
            <p>உங்கள் விருப்பத்தை பதிவு செய்ய, <strong lang="en">Next</strong> பட்டனை சொடுக்கவும்.</p>
        </div>
        <a class="cta" href="#register"><span class="next-label">அடுத்து · <b lang="en">Next</b></span><span aria-hidden="true">→</span></a>
    </div>
    <div class="hero-art festival-art" aria-hidden="true">
        <span class="festival-star"></span>
        <span class="festival-glint festival-glint-top">✦</span>
        <span class="festival-glint festival-glint-bottom">✦</span>
    </div>
</section>
<section class="register-section festival-registration" id="register">
    <div class="section-intro">
        <h2>போட்டிப் பதிவு</h2>
        <p>தேவணம்பாளையம் · 25 டிசம்பர் 2026</p>
        <p>ஆங்கிலம் அல்லது தமிழ் மொழியில் உங்கள் விபரங்களை பதிவுசெய்யலாம்.</p>
        <a class="registration-contact" href="tel:+919620073200">பார்த்திபன் · 9620073200</a>
        <aside class="competition-instructions" aria-labelledby="competition-instructions-title">
            <h3 id="competition-instructions-title">போட்டி வழிமுறைகள் <span lang="en">Competition instructions</span></h3>
            <p>போட்டிகள் நடைபெறும் நேரம் விழா நாளில் முடிவு செய்யப்படும்.</p>
            <p lang="en">Competition times will be decided on the festival day.</p>
            <h4>நம்ம ஊரு ரீல்ஸ் <span lang="en">Photography &amp; video</span></h4>
            <p>கீழே உள்ள கருப்பொருள்களில் ஏதேனும் ஒன்றில் உங்கள் புகைப்படங்கள் அல்லது காணொளிகளை அனுப்பலாம்.</p>
            <p lang="en">Submit your photos or videos under any one of these themes.</p>
            <ul>
                <li>இயற்கை <span lang="en">Nature</span></li>
                <li>பசுமையான நினைவுகள் <span lang="en">Nostalgia</span></li>
                <li>மக்கள் <span lang="en">People</span></li>
            </ul>
            <p>இப்போதே வாட்ஸ்அப்பில் அனுப்பலாம். <strong><time datetime="2026-12-25T11:00:00+05:30">டிசம்பர் 25, 2026 காலை 11 மணிக்கு</time> முன்</strong> அனுப்ப வேண்டும்.</p>
            <p lang="en">You can start sending entries now. Submit them on WhatsApp <strong>before 11:00 AM IST on 25 December 2026</strong>.</p>
            <a class="cta" href="https://wa.me/919620073200">வாட்ஸ்அப்பில் அனுப்புங்கள் <span lang="en">WhatsApp 9620073200</span></a>
            <h4>கலை மற்றும் கைவினைப் பொருட்கள் அரங்கு <span lang="en">Art &amp; Craft Stall</span></h4>
            <p>உங்கள் கலைப் படைப்புகளையும் கைவினைப் பொருட்களையும் இப்போதே உருவாக்கத் தொடங்கலாம். கிறிஸ்துமஸ் நாளான டிசம்பர் 25 அன்று அவற்றை அரங்கில் காட்சிப்படுத்தலாம் அல்லது விற்பனை செய்யலாம்.</p>
            <p lang="en">Start making your arts and crafts now. On Christmas Day, 25 December, you can showcase or sell them at the stall.</p>
        </aside>
    </div>
    <div class="form-card"><div class="form-card-head"><div><h3>உங்கள் விவரங்கள்</h3></div><img class="church-logo" src="assets/church-logo.png" alt="CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயச் சின்னம்" width="56" height="56"></div>
    <form id="registration-form" class="registration-form">
        <div class="participant-fields">
            <div class="participant-field">
                <label for="entrant-name">பெயர் <span>Name</span></label>
                <input id="entrant-name" name="name" type="text" autocomplete="name" maxlength="100" required>
            </div>
            <div class="participant-field">
                <label for="entrant-phone">தொலைபேசி எண் <span>Phone number</span></label>
                <input id="entrant-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" required>
            </div>
            <fieldset class="participant-field participant-gender">
                <legend>பாலினம் <span>Participant gender</span></legend>
                <div class="category-options">
                    <label><input type="radio" name="gender" value="male" required><span>ஆண் <small>Male</small></span></label>
                    <label><input type="radio" name="gender" value="female"><span>பெண் <small>Female</small></span></label>
                </div>
            </fieldset>
            <div class="participant-field">
                <label for="entrant-age">போட்டியாளரின் வயது <span>Age in years</span></label>
                <input id="entrant-age" name="age" type="number" placeholder="எ.கா. / E.g. 12" inputmode="numeric" min="1" max="120" step="1" required>
            </div>
            <div class="participant-field">
                <label for="entrant-parent">போட்டியாளரின் தாய் / தந்தை பெயர் <span>Mother’s or father’s name</span></label>
                <input id="entrant-parent" name="parentName" type="text" maxlength="100" required>
            </div>
            <div class="participant-field">
                <label for="entrant-email">மின்னஞ்சல் <span>Email · விருப்பத்தேர்வு / optional</span></label>
                <input id="entrant-email" name="email" type="email" autocomplete="email" maxlength="150">
            </div>
        </div>
        <fieldset>
            <legend>பிரிவு <span>Category</span></legend>
            <div class="category-options">
                <label><input type="radio" name="category" value="junior" required><span>ஜூனியர் <small>Junior</small></span></label>
                <label><input type="radio" name="category" value="senior"><span>சீனியர் <small>Senior</small></span></label>
            </div>
        </fieldset>
        <fieldset>
            <legend>பங்குகொள்ள விரும்பும் போட்டி <span>Games · ஒன்றுக்கு மேல் தேர்வு செய்யலாம் / Select all that apply</span></legend>
            <div id="game-options" class="game-options">
                <?php foreach (games() as $id => $game): ?>
                    <label class="game-option">
                        <input type="checkbox" name="games[]" value="<?= htmlspecialchars((string)$id, ENT_QUOTES) ?>">
                        <span><?= htmlspecialchars($game, ENT_QUOTES) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <fieldset class="terms">
            <legend>விதிமுறைகள் <span>Terms</span></legend>
            <p>இந்த படிவத்தை சமர்ப்பிப்பதன் மூலம், நீங்கள் பின்வரும் விதிமுறைகளை ஒப்புக்கொள்கிறீர்கள்:</p>
            <ul>
                <li>நிகழ்ச்சி ஒருங்கிணைப்பாளர்கள் வழங்கும் அனைத்து விதிமுறைகளையும் வழிமுறைகளையும் நீங்கள் பின்பற்றுவீர்கள்.</li>
                <li>தேர்ந்தெடுத்த விளையாட்டுகளில் பங்கேற்க நீங்கள் உடல்நலமாக தகுதியானவரென நீங்கள் உறுதிப்படுத்துகிறீர்கள்.</li>
                <li>எந்த வகையான காயங்கள் அல்லது தனிப்பட்ட இழப்புகளுக்கு, ஏற்பாட்டாளர்கள் பொறுப்பல்ல என்பதை நீங்கள் புரிந்துகொள்ளுகிறீர்கள்.</li>
                <li>விளையாட்டின் விதிகளை நேர்மையாகவும், பெருந்தன்மையுடனும், எதிராளியை மதித்து நடக்கும் பண்பைக் கடைபிடிப்பேன்.</li>
                <li>தவறான நடத்தை காரணமாக, தகுதி நீக்கம் செய்யப்பட்டால் அதை முழுமனதுடன் ஏற்றுக்கொள்வேன்.</li>
            </ul>
            <label class="terms-acknowledgment">
                <input type="checkbox" name="termsAccepted" value="yes" required>
                நான் மேற்சொன்ன விதிமுறைகளை படித்து புரிந்துகொண்டேன்.
            </label>
        </fieldset>
        <button class="cta submit-cta" type="submit">பதிவு செய்யுங்கள் · Register <span>→</span></button><div id="registration-status" class="registration-status" aria-live="polite"></div><p class="privacy-note">உங்கள் பதிவு விவரங்கள் போட்டி ஏற்பாட்டாளர்களுக்காக பாதுகாப்பாகச் சேமிக்கப்படும்.</p></form>
    </div>
</section>
</main>
<footer><a class="brand footer-brand" href="./"><img class="brand-logo" src="assets/church-logo.png" alt="" width="44" height="44"><span>MAGIZHMAN<small>CHRISTMAS GAMES · 2026</small></span></a><p>இந்த டிசம்பரில் மகிழ்ச்சியும் நட்பும் நிறையட்டும்.</p><a href="?dashboard=1" class="admin-link">ஏற்பாட்டாளர் பகுதி · Organizer dashboard</a></footer>
<div id="dashboard" class="dash-overlay" hidden><div class="dash-box"><button class="close-dash" aria-label="Close dashboard">×</button><div class="dash-login"><div class="eyebrow"><span class="sparkle">✦</span> ஏற்பாட்டாளர் பகுதி · ORGANIZER ACCESS</div><h2>பதிவுகள் · Dashboard</h2><p>பதிவுகளைப் பார்க்க கடவுச்சொல்லை உள்ளிடுங்கள்.</p><form id="login-form"><label for="password">கடவுச்சொல் · Password</label><input id="password" type="password" autocomplete="current-password" required><button class="cta" type="submit">உள்நுழையுங்கள் · Sign in <span>→</span></button><div class="login-error" aria-live="polite"></div></form></div><div class="dash-content" hidden><div class="dash-top"><div><div class="eyebrow">ஏற்பாட்டாளர் DASHBOARD</div><h2>பதிவுகள் · Registrations</h2></div><button class="logout-btn">வெளியேறு · Sign out</button></div><div class="stats"><div class="stat"><span>மொத்தப் பதிவுகள் · PEOPLE</span><b id="total-count">0</b></div><div class="stat"><span>விளையாட்டுகள் · GAMES</span><b id="game-count">0</b></div><div class="stat"><span>ஜூனியர் / சீனியர்</span><b id="category-count">0 / 0</b></div>
    <div class="stat gender-stat">
        <span>ஆண் / பெண் · MALE / FEMALE</span>
        <dl>
            <div><dt>சீனியர் · Senior</dt><dd id="senior-gender-count">0 / 0</dd></div>
            <div><dt>ஜூனியர் · Junior</dt><dd id="junior-gender-count">0 / 0</dd></div>
        </dl>
        <small id="other-gender-summary" hidden>பிற / பதிவு இல்லை · Other / unrecorded (<strong id="other-gender-count"></strong>)</small>
    </div>
</div><div class="dash-controls"><div><label for="game-filter">விளையாட்டு · Filter by game</label><select id="game-filter"><option value="">அனைத்தும் · All games</option></select></div><a class="cta export-btn" href="?action=api/export">CSV பதிவிறக்கம் · Download <span>↓</span></a></div>
<p id="missing-participant-details" class="dashboard-details-note" hidden>— பதிவு செய்யப்படவில்லை · Not recorded</p>
<div class="table-wrap"><table role="table"><thead role="rowgroup"><tr role="row"><th>போட்டியாளர் · Participant</th><th>விளையாட்டு · Game</th><th>பிரிவு · Category</th><th>தொடர்பு · Contact</th><th>விதிமுறை ஒப்புதல் · Terms acknowledgment</th></tr></thead><tbody id="entry-list" role="rowgroup"></tbody></table><div id="empty-state" class="empty-state">இன்னும் பதிவுகள் இல்லை · No registrations yet.</div></div></div></div></div>
<script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script></body></html>
