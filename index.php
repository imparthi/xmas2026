<?php
declare(strict_types=1);
session_name('xmas_competition');
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Strict', 'path' => '/']);
session_start();

$action = $_GET['action'] ?? '';
$showRegistration = ($_GET['step'] ?? '') === 'registration';
$dataFile = __DIR__ . '/data/registrations.enc';
$password = getenv('DASHBOARD_PASSWORD') ?: '';
$encryptionSecret = getenv('REGISTRATION_ENCRYPTION_KEY') ?: '';

function jsonResponse(array $value, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($value, JSON_UNESCAPED_UNICODE); exit;
}
function adminReady(): bool { return strlen(getenv('DASHBOARD_PASSWORD') ?: '') >= 12 && strlen(getenv('REGISTRATION_ENCRYPTION_KEY') ?: '') >= 32; }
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
        if (!adminReady()) jsonResponse(['error'=>'Dashboard setup is incomplete. Set DASHBOARD_PASSWORD and REGISTRATION_ENCRYPTION_KEY.'], 503);
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!hash_equals(getenv('DASHBOARD_PASSWORD'), (string)($body['password'] ?? ''))) { usleep(350000); jsonResponse(['error'=>'That password did not match.'], 401); }
        session_regenerate_id(true); $_SESSION['admin'] = true; jsonResponse(['ok'=>true]);
    }
    if ($action === 'api/logout' && $_SERVER['REQUEST_METHOD'] === 'POST') { $_SESSION = []; session_destroy(); jsonResponse(['ok'=>true]); }
    if ($action === 'api/register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!adminReady()) jsonResponse(['error'=>'Registration storage is not configured yet.'], 503);
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $name = trim((string)($body['name'] ?? '')); $phone = trim((string)($body['phone'] ?? '')); $email = trim((string)($body['email'] ?? ''));
        $category = trim((string)($body['category'] ?? '')); $selected = array_values(array_unique(array_map('strval', $body['games'] ?? [])));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || mb_strlen($phone) < 6 || mb_strlen($phone) > 30 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || !in_array($category, ['junior','senior'], true) || count($selected) < 1 || count($selected) > 8) jsonResponse(['error'=>'பெயர், தொலைபேசி எண், பிரிவு மற்றும் குறைந்தது ஒரு விளையாட்டைச் சரிபார்க்கவும்.'], 400);
        $gender = $body['gender'] ?? '';
        $rawAge = $body['age'] ?? null;
        $age = (is_string($rawAge) || is_int($rawAge))
            ? filter_var($rawAge, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]])
            : false;
        $parentName = is_string($body['parentName'] ?? null) ? trim($body['parentName']) : '';
        if (!in_array($gender, ['male', 'female', 'other', 'prefer-not-to-say'], true) ||
            $age === false || $parentName === '' || mb_strlen($parentName) > 100) {
            jsonResponse(['error'=>'பாலினம், வயது மற்றும் தாய் / தந்தை பெயரைச் சரிபார்க்கவும். Please check gender, age, and parent name.'], 400);
        }
        if (($body['termsAccepted'] ?? false) !== true) {
            jsonResponse(['error'=>'விதிமுறைகளைப் படித்து, ஒப்புதல் பெட்டியைத் தேர்வு செய்யவும். Please acknowledge the terms.'], 400);
        }
        foreach ($selected as $game) if (!array_key_exists($game, games())) jsonResponse(['error'=>'தேர்ந்தெடுக்கப்பட்ட விளையாட்டைச் சரிபார்க்கவும்.'], 400);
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
    if ($action === 'api/entries') { requireAdmin(); try { jsonResponse(['entries'=>readEntries($dataFile),'games'=>games()]); } catch (Throwable $e) { jsonResponse(['error'=>$e->getMessage()], 500); } }
    if ($action === 'api/export') {
        requireAdmin(); try { $entries = readEntries($dataFile); } catch (Throwable $e) { jsonResponse(['error'=>$e->getMessage()], 500); }
        $gameFilter = trim((string)($_GET['game'] ?? '')); if ($gameFilter !== '') $entries = array_values(array_filter($entries, static fn($e) => in_array($gameFilter, $e['games'], true)));
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="xmas-registrations.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Name', 'Phone', 'Email', 'Category', 'Game', 'Registered at', 'Gender', 'Age', 'Parent name', 'Terms acknowledged'], ',', '"', '');
        $gameLabels = games();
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
<html lang="ta"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#0c352b"><title>MAGIZHMAN</title><link rel="icon" type="image/jpeg" href="assets/magizhman-logo.jpg"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="style.css"></head>
<body>
<div class="snow" aria-hidden="true"></div><header class="site-head"><a class="brand" href="./"><img class="brand-logo" src="assets/magizhman-logo.jpg" alt="" width="44" height="44"><span>MAGIZHMAN<small>CHRISTMAS GAMES · 2026</small></span></a><a class="head-link" href="?step=registration#register">பங்கேற்க · REGISTER <span>↗</span></a></header>
<main id="home">
<?php if (!$showRegistration): ?>
<section class="hero">
    <div class="hero-copy">
        <img class="church-logo event-church-logo" src="assets/church-logo.png" alt="CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயச் சின்னம்" width="88" height="88">
        <h1 class="event-title">தேவணம்பாளையம் - <em>கிறிஸ்துமஸ் பெருவிழா - 2026</em></h1>
        <div class="hero-text event-instructions">
            <p><strong>காங்கேயம் - தேவணம்பாளையம்</strong>, CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயத்தின் கிறிஸ்துமஸ் பெருவிழா டிசம்பர் மாதம் 25 ஆம் நாள் நடைபெறுவதை ஒட்டி நடைபெறும் தனிநபர் மற்றும் அறிவுசார் போட்டிகளுக்கான பதிவு படிவம்.</p>
            <p>ஆங்கிலம் அல்லது தமிழ் மொழியில் உங்கள் விபரங்களை பதிவுசெய்யலாம்.</p>
            <p><strong>போட்டிகள் குறித்து மேலும் விபரங்கள் அறிய தொடர்பு கொள்ளலாம். <a href="tel:+919620073200">9620073200</a> (பார்த்திபன்)</strong></p>
            <p>உங்கள் விருப்பத்தை பதிவு செய்ய, <strong lang="en">Next</strong> பட்டனை சொடுக்கவும்.</p>
        </div>
        <a class="cta" href="?step=registration#register"><span class="next-label">அடுத்து · <b lang="en">Next</b></span><span aria-hidden="true">→</span></a>
    </div>
<div class="hero-art" aria-label="Festive Christmas decorations"><div class="art-orbit orbit-one"></div><div class="art-orbit orbit-two"></div><div class="big-star">✦</div><div class="ornament ornament-red"><span></span></div><div class="ornament ornament-gold"><span></span></div><div class="ornament ornament-green"><span></span></div><div class="art-tag">மகிழ்ச்சி<br>நட்பு<br><b>கொண்டாட்டம்</b></div><div class="art-snow snow-a">✳</div><div class="art-snow snow-b">✦</div><div class="art-snow snow-c">✧</div><div class="art-ribbon"></div></div><div class="hero-footer"><span>டிசம்பர் 2026 · DECEMBER</span><span class="footer-line"></span><span>விளையாட்டு · மகிழ்ச்சி · ஒன்றிணைவு</span></div></section>
<?php else: ?>
<section class="register-section" id="register">
    <div class="section-intro">
        <a class="back-link" href="./">← வழிமுறைகள் · Instructions</a>
        <h2>போட்டிப் பதிவு</h2>
    </div>
    <div class="form-card"><div class="form-card-head"><div><span class="form-step">போட்டிப் பதிவு · REGISTRATION</span><h3>உங்கள் விவரங்களை உள்ளிடுங்கள்</h3></div><img class="church-logo" src="assets/church-logo.png" alt="CSI எல்லிஸ் நினைவு நூற்றாண்டு தேவாலயச் சின்னம்" width="56" height="56"></div><form id="registration-form" class="registration-form"><label for="entrant-name">பெயர் <span>Name</span></label><input id="entrant-name" name="name" type="text" maxlength="100" placeholder="உங்கள் பெயர் / Your name" required>
        <label for="entrant-gender">போட்டியாளரின் பாலினம் <span>Participant gender</span></label>
        <select id="entrant-gender" name="gender" required>
            <option value="">தேர்ந்தெடுக்கவும் · Select</option>
            <option value="male">ஆண் · Male</option>
            <option value="female">பெண் · Female</option>
            <option value="other">பிற · Other</option>
            <option value="prefer-not-to-say">குறிப்பிட விருப்பமில்லை · Prefer not to say</option>
        </select>
        <label for="entrant-age">போட்டியாளரின் வயது <span>Participant age in years</span></label>
        <input id="entrant-age" name="age" type="number" inputmode="numeric" min="1" max="120" step="1" required>
        <label for="entrant-parent">போட்டியாளரின் தாய் / தந்தை பெயர் <span>Mother’s or father’s name</span></label>
        <input id="entrant-parent" name="parentName" type="text" maxlength="100" required>
        <label for="entrant-phone">தொலைபேசி எண் <span>Phone number</span></label><input id="entrant-phone" name="phone" type="tel" maxlength="30" placeholder="உங்கள் தொடர்பு எண் / Contact number" required><label for="entrant-email">மின்னஞ்சல் <span>Email · விருப்பத்தேர்வு / optional</span></label><input id="entrant-email" name="email" type="email" maxlength="150" placeholder="name@example.com"><fieldset><legend>பிரிவு <span>Category</span></legend><div class="category-options"><label><input type="radio" name="category" value="junior" required><span>ஜூனியர் <small>Junior</small></span></label><label><input type="radio" name="category" value="senior"><span>சீனியர் <small>Senior</small></span></label></div></fieldset><fieldset><legend>விளையாட்டுகள் <span>Games · ஒன்றுக்கு மேல் தேர்வு செய்யலாம் / select all that apply</span></legend><div id="game-options" class="game-options"><?php foreach (games() as $id => $game): ?><label class="game-option"><input type="checkbox" name="games[]" value="<?= htmlspecialchars((string)$id, ENT_QUOTES) ?>"><span><?= htmlspecialchars($game, ENT_QUOTES) ?></span></label><?php endforeach; ?></div></fieldset>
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
        <button class="cta submit-cta" type="submit">பதிவு செய்யுங்கள் · Register <span>→</span></button><div id="registration-status" class="registration-status" aria-live="polite"></div><p class="privacy-note">உங்கள் பதிவு விவரங்கள் போட்டி ஏற்பாட்டாளர்களுக்காக பாதுகாப்பாகச் சேமிக்கப்படும்.</p></form></div>
</section>
<?php endif; ?>
</main>
<footer><a class="brand footer-brand" href="./"><img class="brand-logo" src="assets/magizhman-logo.jpg" alt="" width="44" height="44"><span>MAGIZHMAN<small>CHRISTMAS GAMES · 2026</small></span></a><p>இந்த டிசம்பரில் மகிழ்ச்சியும் நட்பும் நிறையட்டும்.</p><a href="?dashboard=1" class="admin-link">ஏற்பாட்டாளர் பகுதி · Organizer dashboard</a></footer>
<div id="dashboard" class="dash-overlay" hidden><div class="dash-box"><button class="close-dash" aria-label="Close dashboard">×</button><div class="dash-login"><div class="eyebrow"><span class="sparkle">✦</span> ஏற்பாட்டாளர் பகுதி · ORGANIZER ACCESS</div><h2>பதிவுகள் · Dashboard</h2><p>பதிவுகளைப் பார்க்க கடவுச்சொல்லை உள்ளிடுங்கள்.</p><form id="login-form"><label for="password">கடவுச்சொல் · Password</label><input id="password" type="password" autocomplete="current-password" required><button class="cta" type="submit">உள்நுழையுங்கள் · Sign in <span>→</span></button><div class="login-error" aria-live="polite"></div></form></div><div class="dash-content" hidden><div class="dash-top"><div><div class="eyebrow">ஏற்பாட்டாளர் DASHBOARD</div><h2>பதிவுகள் · Registrations</h2></div><button class="logout-btn">வெளியேறு · Sign out</button></div><div class="stats"><div class="stat"><span>மொத்தப் பதிவுகள் · PEOPLE</span><b id="total-count">0</b></div><div class="stat"><span>விளையாட்டுகள் · GAMES</span><b id="game-count">0</b></div><div class="stat"><span>ஜூனியர் / சீனியர்</span><b id="category-count">0 / 0</b></div></div><div class="dash-controls"><div><label for="game-filter">விளையாட்டு · Filter by game</label><select id="game-filter"><option value="">அனைத்தும் · All games</option></select></div><a class="cta export-btn" href="?action=api/export">CSV பதிவிறக்கம் · Download <span>↓</span></a></div><div class="table-wrap"><table role="table"><thead role="rowgroup"><tr role="row"><th>பெயர் · Name</th><th>விளையாட்டு · Game</th><th>பிரிவு · Category</th><th>தொடர்பு · Contact</th><th>பாலினம் · Gender</th><th>வயது · Age</th><th>தாய் / தந்தை பெயர் · Parent name</th><th>விதிமுறை ஒப்புதல் · Terms acknowledgment</th></tr></thead><tbody id="entry-list" role="rowgroup"></tbody></table><div id="empty-state" class="empty-state">இன்னும் பதிவுகள் இல்லை · No registrations yet.</div></div></div></div></div>
<script src="app.js"></script></body></html>
