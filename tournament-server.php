<?php
/**
 * Monthly maimai tournament feature. Kept separate from the arcade queue state.
 * The JSON store is transaction-locked and encrypted with the existing app key.
 */
if (!defined('TOURNAMENT_DATA_DIR')) {
    $configuredDir = getenv('TOURNAMENT_DATA_DIR');
    define('TOURNAMENT_DATA_DIR', $configuredDir ? rtrim($configuredDir, '/') : __DIR__ . '/tournament-private');
}
if (!defined('TOURNAMENT_DATA_FILE')) define('TOURNAMENT_DATA_FILE', TOURNAMENT_DATA_DIR . '/tournaments.json');
if (!defined('TOURNAMENT_UPLOAD_DIR')) define('TOURNAMENT_UPLOAD_DIR', TOURNAMENT_DATA_DIR . '/uploads');
if (!defined('TOURNAMENT_CATALOG_CACHE')) define('TOURNAMENT_CATALOG_CACHE', TOURNAMENT_DATA_DIR . '/maimai-catalog-cache.json');

function tournament_timezone() {
    $zone = getenv('TOURNAMENT_TIMEZONE') ?: 'Asia/Jakarta';
    try { return new DateTimeZone($zone); } catch (Throwable $e) { return new DateTimeZone('Asia/Jakarta'); }
}
function tournament_now() { return time(); }
function tournament_default_state() { return ['activeId' => null, 'tournaments' => []]; }
function tournament_new_secret() { return bin2hex(random_bytes(32)); }
function tournament_name_key($name) {
    $name = trim((string)$name);
    if (class_exists('Normalizer')) $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
    $name = preg_replace('/\s+/u', ' ', $name);
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}
function tournament_text_contains_username($text, $username) {
    $needle = tournament_name_key($username); $haystack = tournament_name_key($text);
    if ($needle === '' || $haystack === '') return false;
    return (bool)preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}_])/u', $haystack);
}
function tournament_safe_text($value, $max = 80) {
    $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$value));
    if (function_exists('mb_substr')) return mb_substr($value, 0, $max, 'UTF-8');
    return substr($value, 0, $max * 4);
}
function tournament_second_friday($year, $month) {
    $month = (int)$month; $year = (int)$year;
    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) throw new InvalidArgumentException('Choose a valid tournament month.');
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01 23:59:59', $year, $month), tournament_timezone());
    $daysUntilFriday = (5 - (int)$first->format('N') + 7) % 7;
    return $first->modify('+' . ($daysUntilFriday + 7) . ' days')->getTimestamp();
}
function tournament_parse_local_datetime($value) {
    $value = trim((string)$value);
    if ($value === '') throw new InvalidArgumentException('Choose a deadline.');
    $date = DateTimeImmutable::createFromFormat('Y-m-d\\TH:i', $value, tournament_timezone());
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) throw new InvalidArgumentException('The deadline is not a valid local date and time.');
    return $date->getTimestamp();
}
function tournament_data_transaction($callback, $write = false) {
    $dir = dirname(TOURNAMENT_DATA_FILE);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Could not create the tournament data directory.');
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes\n");
    $fp = @fopen(TOURNAMENT_DATA_FILE, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) { if ($fp) fclose($fp); throw new RuntimeException('Could not lock tournament data. Check data-directory permissions.'); }
    try {
        @chmod(TOURNAMENT_DATA_FILE, 0600);
        rewind($fp); $raw = stream_get_contents($fp); $state = tournament_default_state();
        if (trim((string)$raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) throw new RuntimeException('Tournament data is invalid; the file was left unchanged.');
            if (isset($decoded['_encrypted']) && is_string($decoded['_encrypted'])) {
                $plain = function_exists('arcade_decrypt_data') ? arcade_decrypt_data($decoded['_encrypted']) : null;
                if (!is_array($plain)) throw new RuntimeException('Tournament data could not be decrypted; the file was left unchanged.');
                $state = array_merge(tournament_default_state(), $plain);
            } elseif (isset($decoded['tournaments'])) {
                $state = array_merge(tournament_default_state(), $decoded);
            } else throw new RuntimeException('Tournament data format is invalid; the file was left unchanged.');
        }
        $result = $callback($state);
        if ($write) {
            $payload = json_encode(['_encrypted' => arcade_encrypt_data($state)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($payload === false) throw new RuntimeException('Could not encode tournament data.');
            rewind($fp); $written = false;
            if (ftruncate($fp, 0)) $written = fwrite($fp, $payload);
            if ($written !== strlen($payload) || !fflush($fp)) throw new RuntimeException('Could not persist tournament data.');
            @chmod(TOURNAMENT_DATA_FILE, 0600);
        }
        return $result;
    } finally { flock($fp, LOCK_UN); fclose($fp); }
}
function tournament_active(&$state) {
    $id = $state['activeId'] ?? null;
    if (!$id || !isset($state['tournaments'][$id]) || !is_array($state['tournaments'][$id])) return null;
    return $state['tournaments'][$id];
}
function tournament_store_active(&$state, $tournament) {
    $id = $tournament['id']; $state['activeId'] = $id; $state['tournaments'][$id] = $tournament;
}
function tournament_random_id() { return gmdate('Ym') . '-' . bin2hex(random_bytes(3)); }
function tournament_create(&$state, $month, $minInternal, $maxInternal, $qualificationSongs = []) {
    if (!preg_match('/^\d{4}-\d{2}$/', (string)$month)) throw new InvalidArgumentException('Choose a tournament month.');
    [$year, $monthNum] = array_map('intval', explode('-', $month));
    if ($monthNum < 1 || $monthNum > 12 || $minInternal <= 0 || $maxInternal < $minInternal || $maxInternal > 16) throw new InvalidArgumentException('Check the month and internal-level range.');
    $qualificationSongs = array_values(array_map(fn($song, $index) => tournament_safe_text($song ?: 'Qualification song ' . ($index + 1), 80), $qualificationSongs, array_keys($qualificationSongs)));
    $qualificationSongs = array_slice(array_pad($qualificationSongs, 2, ''), 0, 2);
    $closeAt = tournament_second_friday($year, $monthNum);
    $id = tournament_random_id();
    $state['activeId'] = $id;
    $state['tournaments'][$id] = [
        'id' => $id, 'month' => sprintf('%04d-%02d', $year, $monthNum), 'title' => 'maimai Tournament ' . sprintf('%04d-%02d', $year, $monthNum),
        'status' => 'open', 'createdAt' => tournament_now(), 'submissionCloseAt' => $closeAt, 'deadlineExtensions' => [],
        'settings' => ['internalMin' => (float)$minInternal, 'internalMax' => (float)$maxInternal, 'qualificationSongLabels' => $qualificationSongs],
        'participants' => [], 'submissions' => [], 'candidateSongs' => [], 'eventSongs' => [], 'qualificationOrder' => [],
        'qualifiedIds' => [], 'groups' => [], 'preliminaryOrder' => [], 'rounds' => [], 'thirdPlace' => null, 'championId' => null
    ];
    return $state['tournaments'][$id];
}
function tournament_update_qualification_songs(&$tournament, $song1, $song2) {
    if (($tournament['status'] ?? '') !== 'open') throw new DomainException('Qualifier songs can only be changed before qualification is frozen.');
    $labels = [tournament_safe_text($song1, 80), tournament_safe_text($song2, 80)];
    if ($labels[0] === '' || $labels[1] === '') throw new InvalidArgumentException('Enter both qualification song names.');
    $tournament['settings']['qualificationSongLabels'] = $labels;
    return $labels;
}
function tournament_http_json($payload, $status = 200) {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function tournament_http_error($message, $status = 400) { tournament_http_json(['ok' => false, 'error' => $message], $status); }
function tournament_active_participant($tournament, $token) {
    if (!is_string($token) || $token === '') return null;
    $hash = hash('sha256', $token);
    foreach (($tournament['participants'] ?? []) as $player) if (isset($player['tokenHash']) && hash_equals($player['tokenHash'], $hash)) return $player;
    return null;
}
function tournament_catalog_fetch() {
    if (is_file(TOURNAMENT_CATALOG_CACHE) && time() - filemtime(TOURNAMENT_CATALOG_CACHE) < 21600) {
        $cached = json_decode((string)file_get_contents(TOURNAMENT_CATALOG_CACHE), true);
        if (is_array($cached) && isset($cached['songs'])) return $cached;
    }
    $url = getenv('TOURNAMENT_CATALOG_URL') ?: 'https://dp4p6x0xfi5o9.cloudfront.net/maimai/data.json';
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'maimai-gw-queue-tournament/1.0']);
        $body = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($status < 200 || $status >= 300) $body = false;
    } else {
        $context = stream_context_create(['http' => ['timeout' => 20, 'header' => "User-Agent: maimai-gw-queue-tournament/1.0\r\n"]]);
        $body = @file_get_contents($url, false, $context);
    }
    $data = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($data) || !isset($data['songs']) || !is_array($data['songs'])) {
        if (is_file(TOURNAMENT_CATALOG_CACHE)) { $cached = json_decode((string)file_get_contents(TOURNAMENT_CATALOG_CACHE), true); if (is_array($cached) && isset($cached['songs'])) return $cached; }
        throw new RuntimeException('Could not load the arcade-songs catalog. Try again later.');
    }
    if (!is_dir(dirname(TOURNAMENT_CATALOG_CACHE))) @mkdir(dirname(TOURNAMENT_CATALOG_CACHE), 0700, true);
    @file_put_contents(TOURNAMENT_CATALOG_CACHE, json_encode($data), LOCK_EX); @chmod(TOURNAMENT_CATALOG_CACHE, 0600);
    return $data;
}
function tournament_catalog_candidates($data, $min, $max) {
    $base = 'https://dp4p6x0xfi5o9.cloudfront.net/maimai'; $bySong = []; $seenSongs = [];
    foreach ($data['songs'] as $song) {
        if (empty($song['title']) || empty($song['imageName']) || empty($song['sheets']) || !is_array($song['sheets'])) continue;
        $songKey = (string)($song['songId'] ?? $song['title']);
        if (isset($seenSongs[$songKey])) continue;
        $charts = [];
        foreach ($song['sheets'] as $sheet) {
            $value = $sheet['internalLevelValue'] ?? null;
            if (!is_numeric($value) || (float)$value < $min || (float)$value > $max) continue;
            $charts[] = [
                'difficulty' => (string)($sheet['difficulty'] ?? ''), 'level' => (string)($sheet['level'] ?? ''),
                'internalLevel' => (float)$value, 'version' => (string)($sheet['version'] ?? $song['version'] ?? ''),
                'songId' => $songKey, 'title' => (string)$song['title'],
                'imageUrl' => $base . '/img/cover/' . rawurlencode((string)$song['imageName'])
            ];
        }
        if (!$charts) continue;
        $chart = $charts[random_int(0, count($charts) - 1)];
        $bySong[] = $chart; $seenSongs[$songKey] = true;
    }
    return $bySong;
}
function tournament_shuffle(&$items) {
    for ($i = count($items) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$items[$i], $items[$j]] = [$items[$j], $items[$i]]; }
}
function tournament_version_label($version) { return preg_replace('/\s+PLUS$/i', '+', trim((string)$version)); }
function tournament_player_public($player) {
    return ['id' => $player['id'], 'name' => $player['name'], 'username' => $player['username'], 'registeredAt' => $player['registeredAt']];
}
function tournament_best_qualification($tournament, $playerId) {
    $best = null;
    foreach (($tournament['submissions'] ?? []) as $submission) {
        if (($submission['participantId'] ?? '') !== $playerId || ($submission['kind'] ?? '') !== 'qualification' || ($submission['status'] ?? '') !== 'accepted') continue;
        if ($best === null || ($submission['total'] ?? -1) > ($best['total'] ?? -1)) $best = $submission;
    }
    return $best;
}
function tournament_leaderboard($tournament) {
    $rows = [];
    foreach (($tournament['participants'] ?? []) as $player) {
        $best = tournament_best_qualification($tournament, $player['id']);
        $rows[] = ['id' => $player['id'], 'name' => $player['name'], 'username' => $player['username'], 'scores' => $best['scores'] ?? [], 'total' => $best['total'] ?? null, 'submittedAt' => $best['createdAt'] ?? null];
    }
    usort($rows, function ($a, $b) { if ($a['total'] === null && $b['total'] !== null) return 1; if ($b['total'] === null && $a['total'] !== null) return -1; return (($b['total'] ?? -1) <=> ($a['total'] ?? -1)) ?: (($a['submittedAt'] ?? PHP_INT_MAX) <=> ($b['submittedAt'] ?? PHP_INT_MAX)); });
    foreach ($rows as $i => &$row) $row['rank'] = $i + 1; unset($row);
    return $rows;
}
function tournament_seed_order($size) {
    $order = [1, 2];
    for ($n = 4; $n <= $size; $n *= 2) { $next = []; foreach ($order as $seed) { $next[] = $seed; $next[] = $n + 1 - $seed; } $order = $next; }
    return $order;
}
function tournament_make_bracket($tournament, $playerIds, $shuffleFirstRound = false) {
    $n = count($playerIds); if ($n < 2) return [[], null];
    $size = 2; while ($size < $n) $size *= 2;
    $size = min(32, $size); $slots = array_fill(0, $size, null);
    if ($shuffleFirstRound) tournament_shuffle($playerIds);
    else {
        $order = tournament_seed_order($size);
        foreach ($order as $slotIndex => $seed) if (isset($playerIds[$seed - 1])) $slots[$slotIndex] = $playerIds[$seed - 1];
    }
    if ($shuffleFirstRound) foreach ($playerIds as $i => $id) $slots[$i] = $id;
    $rounds = []; $matchesAtRound = (int)($size / 2); $roundIndex = 1;
    while ($matchesAtRound >= 1) {
        $matches = [];
        for ($i = 0; $i < $matchesAtRound; $i++) {
            $p1 = $roundIndex === 1 ? ($slots[$i * 2] ?? null) : null;
            $p2 = $roundIndex === 1 ? ($slots[$i * 2 + 1] ?? null) : null;
            $match = ['id' => 'r' . $roundIndex . 'm' . ($i + 1), 'round' => $roundIndex, 'index' => $i, 'player1Id' => $p1, 'player2Id' => $p2, 'scores' => [], 'winnerId' => null, 'status' => 'waiting'];
            if ($p1 && !$p2) { $match['winnerId'] = $p1; $match['status'] = 'bye'; }
            elseif (!$p1 && $p2) { $match['winnerId'] = $p2; $match['status'] = 'bye'; }
            elseif ($p1 && $p2) $match['status'] = 'ready';
            $matches[] = $match;
        }
        $rounds[] = $matches; $roundIndex++; $matchesAtRound = (int)($matchesAtRound / 2);
    }
    $tournament['rounds'] = $rounds;
    tournament_propagate_bracket($tournament);
    return [$tournament['rounds'], $tournament['thirdPlace'] ?? null];
}
function tournament_propagate_bracket(&$tournament) {
    $rounds = $tournament['rounds'] ?? [];
    for ($r = 0; $r < count($rounds) - 1; $r++) {
        foreach ($rounds[$r] as $i => $match) {
            if (empty($match['winnerId'])) continue;
            $nextIndex = (int)floor($i / 2); $slotKey = ($i % 2 === 0) ? 'player1Id' : 'player2Id';
            if (isset($rounds[$r + 1][$nextIndex]) && empty($rounds[$r + 1][$nextIndex][$slotKey])) $rounds[$r + 1][$nextIndex][$slotKey] = $match['winnerId'];
        }
        foreach ($rounds[$r + 1] as &$next) {
            if (!empty($next['player1Id']) && empty($next['player2Id']) && empty($next['winnerId'])) { $next['winnerId'] = $next['player1Id']; $next['status'] = 'bye'; }
            elseif (empty($next['player1Id']) && !empty($next['player2Id']) && empty($next['winnerId'])) { $next['winnerId'] = $next['player2Id']; $next['status'] = 'bye'; }
            elseif (!empty($next['player1Id']) && !empty($next['player2Id']) && empty($next['winnerId']) && ($next['status'] ?? '') === 'waiting') $next['status'] = 'ready';
        }
        unset($next);
    }
    if (count($rounds) >= 2) {
        $semiIndex = count($rounds) - 2; $semis = $rounds[$semiIndex];
        if (count($semis) === 2 && !empty($semis[0]['winnerId']) && !empty($semis[1]['winnerId'])) {
            $loserA = ($semis[0]['winnerId'] === $semis[0]['player1Id']) ? $semis[0]['player2Id'] : $semis[0]['player1Id'];
            $loserB = ($semis[1]['winnerId'] === $semis[1]['player1Id']) ? $semis[1]['player2Id'] : $semis[1]['player1Id'];
            if ($loserA && $loserB && empty($tournament['thirdPlace'])) $tournament['thirdPlace'] = ['id' => 'third-place', 'round' => '3rd place', 'player1Id' => $loserA, 'player2Id' => $loserB, 'scores' => [], 'winnerId' => null, 'status' => 'ready'];
        }
    }
    if ($rounds) {
        $last = $rounds[count($rounds) - 1][0] ?? null;
        if ($last && !empty($last['winnerId'])) {
            $tournament['championId'] = $last['winnerId'];
            $tournament['status'] = (empty($tournament['thirdPlace']) || !empty($tournament['thirdPlace']['winnerId'])) ? 'complete' : 'bracket';
        }
    }
    $tournament['rounds'] = $rounds;
}
function tournament_find_match(&$tournament, $matchId) {
    if (($tournament['thirdPlace']['id'] ?? '') === $matchId) return $tournament['thirdPlace'];
    foreach (($tournament['rounds'] ?? []) as $ri => $round) foreach ($round as $mi => $match) if (($match['id'] ?? '') === $matchId) return $match;
    return null;
}
function tournament_set_match_result(&$tournament, $matchId, $winnerId) {
    if (($tournament['thirdPlace']['id'] ?? '') === $matchId) {
        $m = $tournament['thirdPlace'];
        if (!in_array($winnerId, [$m['player1Id'], $m['player2Id']], true)) throw new InvalidArgumentException('Winner must be one of the two players in this match.');
        $tournament['thirdPlace']['winnerId'] = $winnerId; $tournament['thirdPlace']['status'] = 'complete';
        tournament_propagate_bracket($tournament); return;
    }
    foreach ($tournament['rounds'] as $ri => &$round) foreach ($round as &$match) if ($match['id'] === $matchId) {
        if (!in_array($winnerId, [$match['player1Id'], $match['player2Id']], true)) throw new InvalidArgumentException('Winner must be one of the two players in this match.');
        $match['winnerId'] = $winnerId; $match['status'] = 'complete'; tournament_propagate_bracket($tournament); return;
    }
    throw new InvalidArgumentException('Match not found.');
}
function tournament_record_match_score(&$tournament, $matchId, $participantId, $submission) {
    if (($tournament['thirdPlace']['id'] ?? '') === $matchId) {
        $tournament['thirdPlace']['scores'][$participantId] = ['values' => $submission['scores'], 'total' => $submission['total'], 'submissionId' => $submission['id']];
        $match = $tournament['thirdPlace'];
    } else {
        $found = null;
        foreach (($tournament['rounds'] ?? []) as $ri => $round) foreach ($round as $mi => $candidate) if (($candidate['id'] ?? '') === $matchId) { $found = [$ri, $mi]; break 2; }
        if ($found === null) throw new InvalidArgumentException('Match not found.');
        [$ri, $mi] = $found;
        $tournament['rounds'][$ri][$mi]['scores'][$participantId] = ['values' => $submission['scores'], 'total' => $submission['total'], 'submissionId' => $submission['id']];
        $match = $tournament['rounds'][$ri][$mi];
    }
    if (!in_array($participantId, [$match['player1Id'] ?? null, $match['player2Id'] ?? null], true)) throw new InvalidArgumentException('This participant is not in the match.');
    $player1 = $match['player1Id'] ?? ''; $player2 = $match['player2Id'] ?? '';
    if (!empty($match['scores'][$player1]) && !empty($match['scores'][$player2])) {
        $score1 = $match['scores'][$player1]['total']; $score2 = $match['scores'][$player2]['total'];
        if ($score1 === $score2) {
            if (($tournament['thirdPlace']['id'] ?? '') === $matchId) $tournament['thirdPlace']['status'] = 'awaiting_admin';
            else $tournament['rounds'][$ri][$mi]['status'] = 'awaiting_admin';
        } else tournament_set_match_result($tournament, $matchId, $score1 > $score2 ? $player1 : $player2);
    }
}
function tournament_extract_score_values($text) {
    $out = [];
    if (preg_match_all('/(?<![\d.])(100(?:\.\d{1,4})?|\d{1,2}(?:\.\d{1,4})?)\s*%/u', $text, $matches)) foreach ($matches[1] as $v) $out[] = (float)$v;
    if (!$out && preg_match_all('/(?<!\d)(\d{1,3}(?:,\d{3}){1,2})(?!\d)/u', $text, $matches)) foreach ($matches[1] as $v) $out[] = (float)str_replace(',', '', $v);
    if (!$out && preg_match_all('/(?<!\d)(\d{6,7})(?!\d)/u', $text, $matches)) foreach ($matches[1] as $v) $out[] = (float)$v;
    return array_slice($out, 0, 12);
}
function tournament_run_ocr($imagePath) {
    $provider = strtolower(getenv('TOURNAMENT_OCR_PROVIDER') ?: 'tesseract');
    $isDeepSeek = $provider === 'deepseek';
    $apiKey = $isDeepSeek ? (getenv('DEEPSEEK_API_KEY') ?: '') : (getenv('OPENAI_API_KEY') ?: '');
    if ($isDeepSeek && $apiKey === '') throw new RuntimeException('DeepSeek OCR is selected but DEEPSEEK_API_KEY is empty. Add your key to the .env file and restart the container.');
    if ($isDeepSeek && !function_exists('curl_init')) throw new RuntimeException('DeepSeek OCR requires PHP cURL. Use the supplied Docker image or install the PHP cURL extension.');
    if (in_array($provider, ['openai', 'deepseek'], true) && $apiKey !== '' && function_exists('curl_init')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
        $imageData = base64_encode((string)file_get_contents($imagePath));
        $base = $isDeepSeek ? 'https://api.deepseek.com' : rtrim(getenv('OPENAI_API_BASE') ?: 'https://api.openai.com/v1', '/');
        $defaultModel = $isDeepSeek ? 'deepseek-flash' : 'gpt-4o-mini';
        $payload = ['model' => getenv('TOURNAMENT_OCR_MODEL') ?: $defaultModel, 'response_format' => ['type' => 'json_object'], 'messages' => [
            ['role' => 'system', 'content' => 'Read only visible evidence from this maimai DX score screenshot. Return one JSON object with username (string), scores (array of exactly two numeric values if visible), confidence (0 to 1), and text (short OCR transcription). Example: {"username":"player","scores":[100.5,99.8],"confidence":0.95,"text":"player 100.5% 99.8%"}. Never infer unreadable digits; use an empty username or fewer scores when uncertain. Scores may be achievement percentages or integer score values.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Extract the player username and the two tournament score values shown in this screenshot.'], ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $imageData, 'detail' => 'high']]]]
        ]];
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload)]);
        $raw = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if (!is_string($raw) || $status < 200 || $status >= 300) throw new RuntimeException('Vision OCR failed' . ($err ? ': ' . $err : '.') );
        $decoded = json_decode($raw, true); $content = $decoded['choices'][0]['message']['content'] ?? '';
        $parsed = json_decode((string)$content, true);
        if (!is_array($parsed)) throw new RuntimeException('Vision OCR returned invalid structured data.');
        $scores = array_values(array_filter(array_map('floatval', $parsed['scores'] ?? []), 'is_finite'));
        return ['username' => (string)($parsed['username'] ?? ''), 'scores' => array_slice($scores, 0, 12), 'confidence' => max(0, min(1, (float)($parsed['confidence'] ?? 0))), 'text' => (string)($parsed['text'] ?? '')];
    }
    $bin = trim((string)@shell_exec('command -v tesseract 2>/dev/null'));
    if ($bin === '') throw new RuntimeException('OCR is unavailable. Install Tesseract or configure the OpenAI vision provider.');
    $command = escapeshellarg($bin) . ' ' . escapeshellarg($imagePath) . ' stdout -l eng+jpn --psm 6 tsv 2>/dev/null';
    $tsv = (string)@shell_exec($command); $words = []; $confidences = [];
    foreach (preg_split('/\r?\n/', $tsv) as $lineNo => $line) {
        if ($lineNo === 0 || $line === '') continue;
        $columns = str_getcsv($line, "\t");
        if (count($columns) < 12 || trim((string)$columns[11]) === '') continue;
        $words[] = trim((string)$columns[11]);
        if (is_numeric($columns[10]) && (float)$columns[10] >= 0) $confidences[] = (float)$columns[10];
    }
    $text = implode(' ', $words);
    if ($text === '') $text = (string)@shell_exec(escapeshellarg($bin) . ' ' . escapeshellarg($imagePath) . ' stdout -l eng+jpn --psm 6 2>/dev/null');
    $scores = tournament_extract_score_values($text);
    $confidence = $confidences ? array_sum($confidences) / count($confidences) / 100 : 0.0;
    return ['username' => '', 'scores' => $scores, 'confidence' => max(0, min(1, $confidence)), 'text' => $text];
}
function tournament_save_uploaded_image($file) {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Choose a screenshot image smaller than 8 MB.');
    if (($file['size'] ?? 0) < 1 || $file['size'] > 8 * 1024 * 1024) throw new InvalidArgumentException('Screenshot limit is 8 MB.');
    $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !@getimagesize($file['tmp_name'])) throw new InvalidArgumentException('Upload a valid JPG, PNG, or WebP screenshot.');
    if (!is_dir(TOURNAMENT_UPLOAD_DIR) && !@mkdir(TOURNAMENT_UPLOAD_DIR, 0700, true) && !is_dir(TOURNAMENT_UPLOAD_DIR)) throw new RuntimeException('Could not create private screenshot storage.');
    $id = bin2hex(random_bytes(16)); $path = TOURNAMENT_UPLOAD_DIR . '/' . $id . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $path)) { if (!copy($file['tmp_name'], $path)) throw new RuntimeException('Could not save the screenshot.'); }
    @chmod($path, 0600);
    return [$id, $path, $mime];
}
function tournament_public_state($state, $isAdmin, $token) {
    $t = tournament_active($state); if (!$t) return ['ok' => true, 'tournament' => null, 'serverTime' => tournament_now()];
    $player = tournament_active_participant($t, $token);
    $players = []; foreach ($t['participants'] as $p) $players[$p['id']] = tournament_player_public($p);
    $candidates = [];
    foreach (($t['candidateSongs'] ?? []) as $candidate) $candidates[] = ['id' => $candidate['id'], 'imageUrl' => $candidate['imageUrl']];
    $eventSongs = [];
    if (!empty($t['eventSongs'])) foreach ($t['eventSongs'] as $song) $eventSongs[] = ['id' => $song['id'], 'title' => $song['title'], 'level' => $song['level'], 'version' => tournament_version_label($song['version']), 'imageUrl' => $song['imageUrl']];
    $rounds = $t['rounds'] ?? [];
    $submissionSummaries = [];
    if ($isAdmin) foreach (($t['submissions'] ?? []) as $s) {
        if (($s['status'] ?? '') !== 'pending') continue;
        $submissionSummaries[] = ['id' => $s['id'], 'participantId' => $s['participantId'], 'participant' => $players[$s['participantId']]['username'] ?? 'Unknown', 'kind' => $s['kind'], 'scores' => $s['scores'], 'ocrUsername' => $s['ocrUsername'] ?? '', 'ocrConfidence' => $s['ocrConfidence'] ?? 0, 'ocrText' => $s['ocrText'] ?? '', 'imageUrl' => '?api=tournament-image&id=' . rawurlencode($s['id'])];
    }
    $t['participants'] = array_values($players); unset($t['submissions']);
    $t['candidateSongs'] = $candidates; $t['eventSongs'] = $eventSongs; $t['leaderboard'] = tournament_leaderboard(tournament_active($state)); $t['rounds'] = $rounds;
    if (!empty($t['groups'])) {
        foreach ($t['groups'] as &$group) $group['players'] = array_map(fn($id) => $players[$id] ?? ['id' => $id, 'name' => 'Player', 'username' => ''], $group['playerIds'] ?? []);
        unset($group);
    }
    if ($t['thirdPlace'] && isset($t['thirdPlace']['player1Id'])) {
        $t['thirdPlace']['players'] = [$players[$t['thirdPlace']['player1Id']] ?? null, $players[$t['thirdPlace']['player2Id']] ?? null];
    }
    foreach ($t['rounds'] as &$round) foreach ($round as &$match) $match['players'] = [$players[$match['player1Id'] ?? ''] ?? null, $players[$match['player2Id'] ?? ''] ?? null];
    unset($match, $round);
    $t['champion'] = $players[$t['championId'] ?? ''] ?? null;
    return ['ok' => true, 'tournament' => $t, 'participant' => $player ? tournament_player_public($player) : null, 'submissionToken' => $player ? $token : null, 'adminPending' => $submissionSummaries, 'serverTime' => tournament_now()];
}
function tournament_make_group_assignments($ids) {
    $groups = []; for ($i = 0; $i < 8; $i++) $groups[] = ['name' => chr(65 + $i), 'playerIds' => []];
    foreach ($ids as $index => $id) { $round = (int)floor($index / 8); $position = $index % 8; $groupIndex = ($round % 2 === 0) ? $position : (7 - $position); $groups[$groupIndex]['playerIds'][] = $id; }
    return $groups;
}
function tournament_accepted_kind_score($tournament, $playerId, $kind) {
    $best = null; foreach (($tournament['submissions'] ?? []) as $s) if (($s['participantId'] ?? '') === $playerId && ($s['kind'] ?? '') === $kind && ($s['status'] ?? '') === 'accepted' && ($best === null || ($s['total'] ?? -1) > ($best['total'] ?? -1))) $best = $s;
    return $best;
}
function tournament_qualifier_snapshot(&$tournament) {
    $leaderboard = tournament_leaderboard($tournament); $registered = count($tournament['participants']); $cut = $registered >= 33 ? 32 : 16;
    $scoredCount = count(array_filter($leaderboard, fn($row) => $row['total'] !== null));
    if ($registered >= 33 && $scoredCount < 32) throw new DomainException('At least 32 accepted qualification submissions are required to fill the expanded 32-player preliminary field.');
    $qualified = [];
    foreach ($leaderboard as $row) if ($row['total'] !== null && count($qualified) < $cut) $qualified[] = $row['id'];
    $tournament['qualificationOrder'] = array_column(array_filter($leaderboard, fn($row) => $row['total'] !== null), 'id');
    $tournament['qualifiedIds'] = $qualified;
    if ($registered >= 33) { $tournament['groups'] = tournament_make_group_assignments($qualified); $tournament['status'] = 'preliminary'; }
    else { [$rounds] = tournament_make_bracket($tournament, $qualified, false); $tournament['rounds'] = $rounds; $tournament['status'] = $rounds ? 'bracket' : 'qualification-closed'; }
}
function tournament_resolve_preliminary(&$tournament) {
    if (($tournament['status'] ?? '') !== 'preliminary') throw new InvalidArgumentException('The preliminary stage is not active.');
    $rows = [];
    foreach ($tournament['qualifiedIds'] as $id) {
        $score = tournament_accepted_kind_score($tournament, $id, 'preliminary');
        if (!$score) throw new InvalidArgumentException('All 32 qualified players need an accepted two-song preliminary submission first.');
        $rows[] = ['id' => $id, 'total' => $score['total'], 'at' => $score['createdAt']];
    }
    usort($rows, fn($a, $b) => ($b['total'] <=> $a['total']) ?: ($a['at'] <=> $b['at']));
    $top8 = array_column(array_slice($rows, 0, 8), 'id');
    $tournament['preliminaryOrder'] = array_column($rows, 'id');
    [$rounds] = tournament_make_bracket($tournament, $top8, true);
    $tournament['rounds'] = $rounds; $tournament['status'] = 'bracket';
}
function tournament_is_deadline_open($tournament) { return ($tournament['status'] ?? '') === 'open' && tournament_now() <= (int)($tournament['submissionCloseAt'] ?? 0); }
function tournament_create_registration(&$tournament, $body) {
    if (!tournament_is_deadline_open($tournament)) throw new DomainException('Registration and qualification submissions are closed.');
    $name = tournament_safe_text($body['name'] ?? '', 40); $username = tournament_safe_text($body['username'] ?? '', 40); $key = tournament_name_key($username);
    if ($name === '' || $username === '' || strlen($key) < 2) throw new InvalidArgumentException('Enter your name and maimai username.');
    foreach ($tournament['participants'] as $existing) if (($existing['usernameKey'] ?? '') === $key) throw new DomainException('That maimai username is already registered for this tournament.');
    $id = bin2hex(random_bytes(8)); $token = tournament_new_secret();
    $player = ['id' => $id, 'name' => $name, 'username' => $username, 'usernameKey' => $key, 'contact' => tournament_safe_text($body['contact'] ?? '', 120), 'tokenHash' => hash('sha256', $token), 'registeredAt' => tournament_now()];
    $tournament['participants'][$id] = $player;
    return ['participant' => tournament_player_public($player), 'token' => $token];
}
function tournament_validate_score_pair($scores) {
    if (!is_array($scores) || count($scores) !== 2) throw new InvalidArgumentException('OCR must find exactly two scores; this upload was sent to review instead.');
    $out = [];
    foreach (array_values($scores) as $score) {
        if (!is_numeric($score) || !is_finite((float)$score) || (float)$score < 0 || (float)$score > 2000000) throw new InvalidArgumentException('One or more detected score values are outside the supported range.');
        $out[] = round((float)$score, 4);
    }
    return $out;
}
function tournament_add_submission(&$tournament, $participant, $kind, $imageId, $ocr, $imageMime, $matchId = '') {
    if (!in_array($kind, ['qualification', 'preliminary', 'match'], true)) throw new InvalidArgumentException('Choose a valid tournament stage.');
    if ($kind === 'qualification' && !tournament_is_deadline_open($tournament)) throw new DomainException('Qualification submissions are closed.');
    if ($kind === 'preliminary' && (($tournament['status'] ?? '') !== 'preliminary' || !in_array($participant['id'], $tournament['qualifiedIds'] ?? [], true))) throw new DomainException('This player is not currently eligible for the preliminary stage.');
    if (in_array($kind, ['preliminary', 'match'], true) && count($tournament['eventSongs'] ?? []) !== 2) throw new DomainException('The organizer must reveal the two D-Day songs before this stage accepts submissions.');
    if ($kind === 'match') {
        $match = tournament_find_match($tournament, $matchId);
        if (!$match || !in_array($participant['id'], [$match['player1Id'] ?? null, $match['player2Id'] ?? null], true) || !in_array($match['status'], ['ready', 'awaiting_admin'], true)) throw new DomainException('This player does not have an open score submission for that match.');
    }
    $recognizedName = tournament_name_key($ocr['username'] ?? '');
    $usernameMatches = $recognizedName !== '' && hash_equals($participant['usernameKey'], $recognizedName);
    $scores = $ocr['scores'] ?? [];
    $confidence = (float)($ocr['confidence'] ?? 0);
    $accepted = $usernameMatches && count($scores) === 2 && $confidence >= 0.75;
    if ($accepted) $scores = tournament_validate_score_pair($scores);
    else $scores = array_slice(array_values(array_map('floatval', is_array($scores) ? $scores : [])), 0, 12);
    $id = bin2hex(random_bytes(12)); $total = (count($scores) === 2) ? round((float)$scores[0] + (float)$scores[1], 4) : null;
    $submission = ['id' => $id, 'participantId' => $participant['id'], 'kind' => $kind, 'matchId' => $matchId, 'imageId' => $imageId, 'imageMime' => $imageMime, 'ocrUsername' => tournament_safe_text($ocr['username'] ?? '', 80), 'usernameMatched' => $usernameMatches, 'scores' => $scores, 'total' => $total, 'ocrConfidence' => $confidence, 'ocrText' => tournament_safe_text($ocr['text'] ?? '', 4000), 'status' => $accepted ? 'accepted' : 'pending', 'createdAt' => tournament_now()];
    $tournament['submissions'][] = $submission;
    if ($accepted && $kind === 'match') tournament_record_match_score($tournament, $matchId, $participant['id'], $submission);
    return $submission;
}
function tournament_api_body() {
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== false) { $body = json_decode(file_get_contents('php://input') ?: '', true); return is_array($body) ? $body : []; }
    return $_POST;
}
function tournament_handle_api($isAdmin) {
    $api = $_GET['api'] ?? ''; $method = $_SERVER['REQUEST_METHOD'] ?? 'GET'; $token = $_SERVER['HTTP_X_TOURNAMENT_TOKEN'] ?? '';
    if ($method === 'GET' && $api === 'tournament-state') {
        try { $state = tournament_data_transaction(fn(&$s) => $s); tournament_http_json(tournament_public_state($state, $isAdmin, $token)); }
        catch (Throwable $e) { tournament_http_error($e->getMessage(), 500); }
    }
    if ($method === 'GET' && $api === 'tournament-image') {
        if (!$isAdmin) tournament_http_error('Administrator access required to review screenshots.', 403);
        $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
        try {
            $state = tournament_data_transaction(fn(&$s) => $s); $t = tournament_active($state); $found = null;
            foreach (($t['submissions'] ?? []) as $s) if (($s['id'] ?? '') === $id) { $found = $s; break; }
            if (!$found) tournament_http_error('Screenshot not found.', 404);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$found['imageMime'] ?? ''] ?? '';
            $path = TOURNAMENT_UPLOAD_DIR . '/' . ($found['imageId'] ?? '') . '.' . $ext;
            if (!$ext || !is_file($path)) tournament_http_error('Screenshot file is unavailable.', 404);
            header('Content-Type: ' . $found['imageMime']); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); readfile($path); exit;
        } catch (Throwable $e) { tournament_http_error($e->getMessage(), 500); }
    }
    if ($method !== 'POST' || $api !== 'tournament-action') return false;
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!function_exists('verify_csrf') || !verify_csrf($csrf)) tournament_http_error('Security check failed. Refresh and try again.', 403);
    $body = tournament_api_body(); $action = (string)($body['action'] ?? '');
    try {
        if (in_array($action, ['register', 'extend-deadline', 'create-tournament', 'update-qualification-songs', 'draw-candidates', 'reveal-songs', 'build-qualifiers', 'resolve-preliminary', 'review-submission', 'set-match-winner', 'refresh-catalog'], true) && !$isAdmin && $action !== 'register') tournament_http_error('Administrator access required.', 403);
        if ($action === 'submit-score') {
            $state = tournament_data_transaction(fn(&$s) => $s); $t = tournament_active($state); if (!$t) throw new DomainException('There is no active tournament.');
            $player = tournament_active_participant($t, $token); if (!$player) throw new DomainException('Register first or recover your tournament player token.');
            if (!isset($_FILES['screenshot'])) throw new InvalidArgumentException('Choose a scoreboard screenshot.');
            [$imageId, $path, $mime] = tournament_save_uploaded_image($_FILES['screenshot']);
            $ocr = tournament_run_ocr($path);
            $ocr['username'] = (string)($ocr['username'] ?? '');
            if ($ocr['username'] === '' && tournament_text_contains_username($ocr['text'] ?? '', $player['username'])) $ocr['username'] = $player['username'];
            $kind = (string)($body['kind'] ?? 'qualification'); $matchId = (string)($body['matchId'] ?? '');
            $result = tournament_data_transaction(function (&$s) use ($token, $kind, $matchId, $imageId, $mime, $ocr) {
                $t = tournament_active($s); if (!$t) throw new DomainException('There is no active tournament.');
                $player = tournament_active_participant($t, $token); if (!$player) throw new DomainException('Your participant token is invalid.');
                $submission = tournament_add_submission($t, $player, $kind, $imageId, $ocr, $mime, $matchId);
                tournament_store_active($s, $t); return ['status' => $submission['status'], 'scores' => $submission['scores'], 'total' => $submission['total'], 'ocrUsername' => $submission['ocrUsername'], 'ocrConfidence' => $submission['ocrConfidence']];
            }, true);
            tournament_http_json(['ok' => true, 'submission' => $result, 'state' => tournament_public_state(tournament_data_transaction(fn(&$s) => $s), $isAdmin, $token)]);
        }
        $result = tournament_data_transaction(function (&$s) use ($action, $body, $isAdmin) {
            if ($action === 'create-tournament') {
                $month = (string)($body['month'] ?? ''); $min = (float)($body['internalMin'] ?? 12.8); $max = (float)($body['internalMax'] ?? 13.5);
                $qualificationSongs = [$body['qualificationSong1'] ?? '', $body['qualificationSong2'] ?? ''];
                $t = tournament_create($s, $month, $min, $max, $qualificationSongs); return ['ok' => true, 'id' => $t['id']];
            }
            $t = tournament_active($s); if (!$t && $action !== 'register') throw new DomainException('There is no active tournament.');
            if ($action === 'register') {
                if (!$t) throw new DomainException('Registration has not opened yet.');
                $created = tournament_create_registration($t, $body); tournament_store_active($s, $t); return ['ok' => true, 'participant' => $created['participant'], 'token' => $created['token']];
            }
            if ($action === 'update-qualification-songs') {
                tournament_update_qualification_songs($t, $body['qualificationSong1'] ?? '', $body['qualificationSong2'] ?? '');
                tournament_store_active($s, $t); return ['ok' => true];
            }
            if ($action === 'extend-deadline') {
                if (($t['status'] ?? '') !== 'open') throw new DomainException('The deadline can only be extended before qualification is frozen.');
                $new = tournament_parse_local_datetime($body['deadline'] ?? '');
                if ($new <= tournament_now() || $new <= (int)$t['submissionCloseAt']) throw new InvalidArgumentException('An extension must move the deadline later than both the current deadline and now.');
                $t['deadlineExtensions'][] = ['previous' => $t['submissionCloseAt'], 'new' => $new, 'at' => tournament_now()]; $t['submissionCloseAt'] = $new; tournament_store_active($s, $t); return ['ok' => true];
            }
            if ($action === 'draw-candidates' || $action === 'refresh-catalog') {
                if (($t['status'] ?? '') === 'open') throw new DomainException('Freeze qualification after the deadline before drawing D-Day songs.');
                return ['_draw' => true];
            }
            if ($action === 'reveal-songs') {
                if (count($t['candidateSongs'] ?? []) < 8) throw new DomainException('Draw the eight jacket candidates first.');
                if (!empty($t['eventSongs'])) throw new DomainException('The D-Day songs have already been drawn.');
                $candidates = $t['candidateSongs']; tournament_shuffle($candidates); $t['eventSongs'] = array_slice($candidates, 0, 2); $t['songDrawAt'] = tournament_now(); tournament_store_active($s, $t); return ['ok' => true];
            }
            if ($action === 'build-qualifiers') {
                if (tournament_now() <= (int)$t['submissionCloseAt']) throw new DomainException('Close or wait for the submission deadline before freezing qualifiers.');
                tournament_qualifier_snapshot($t); tournament_store_active($s, $t); return ['ok' => true, 'qualified' => count($t['qualifiedIds']), 'groups' => count($t['groups']), 'status' => $t['status']];
            }
            if ($action === 'resolve-preliminary') { tournament_resolve_preliminary($t); tournament_store_active($s, $t); return ['ok' => true]; }
            if ($action === 'review-submission') {
                $id = (string)($body['submissionId'] ?? ''); $accept = !empty($body['accept']); $found = false; $acceptedMatchSubmission = null;
                foreach ($t['submissions'] as &$submission) if ($submission['id'] === $id && $submission['status'] === 'pending') {
                    if ($accept) { $scores = tournament_validate_score_pair($body['scores'] ?? $submission['scores']); $submission['scores'] = $scores; $submission['total'] = round($scores[0] + $scores[1], 4); $submission['status'] = 'accepted'; $submission['reviewedBy'] = 'admin'; $submission['reviewedAt'] = tournament_now(); if (($submission['kind'] ?? '') === 'match') $acceptedMatchSubmission = $submission; }
                    else { $submission['status'] = 'rejected'; $submission['reviewedBy'] = 'admin'; $submission['reviewedAt'] = tournament_now(); }
                    $found = true; break;
                } unset($submission); if (!$found) throw new InvalidArgumentException('Pending submission not found.');
                if ($acceptedMatchSubmission) tournament_record_match_score($t, $acceptedMatchSubmission['matchId'], $acceptedMatchSubmission['participantId'], $acceptedMatchSubmission);
                tournament_store_active($s, $t); return ['ok' => true];
            }
            if ($action === 'set-match-winner') { tournament_set_match_result($t, (string)($body['matchId'] ?? ''), (string)($body['winnerId'] ?? '')); tournament_store_active($s, $t); return ['ok' => true]; }
            throw new InvalidArgumentException('Unknown tournament action.');
        }, !in_array($action, ['draw-candidates', 'refresh-catalog'], true));
        if (!empty($result['_draw'])) {
            $state = tournament_data_transaction(fn(&$s) => $s); $t = tournament_active($state); if (!$t) throw new DomainException('There is no active tournament.');
            $catalog = tournament_catalog_fetch(); $songs = tournament_catalog_candidates($catalog, (float)$t['settings']['internalMin'], (float)$t['settings']['internalMax']);
            if (count($songs) < 8) throw new DomainException('Fewer than eight unique songs match that internal-level range.');
            tournament_shuffle($songs); $picked = array_slice($songs, 0, 8);
            tournament_data_transaction(function (&$s) use ($picked) {
                $t = tournament_active($s); if (!$t || ($t['status'] ?? '') === 'open' || !empty($t['eventSongs'])) throw new DomainException('The tournament changed while songs were loading.');
                if (!empty($t['candidateSongs'])) throw new DomainException('Eight candidate jackets have already been drawn.');
                foreach ($picked as $i => &$song) $song['id'] = 'candidate-' . ($i + 1) . '-' . substr(hash('sha256', $song['songId'] . $song['difficulty']), 0, 8);
                unset($song); $t['candidateSongs'] = $picked; tournament_store_active($s, $t); return true;
            }, true);
            tournament_http_json(['ok' => true, 'state' => tournament_public_state(tournament_data_transaction(fn(&$s) => $s), $isAdmin, $token)]);
        }
        tournament_http_json(['ok' => true, 'result' => $result, 'state' => tournament_public_state(tournament_data_transaction(fn(&$s) => $s), $isAdmin, $token)]);
    } catch (Throwable $e) {
        $status = $e instanceof DomainException ? 409 : ($e instanceof InvalidArgumentException ? 400 : 500);
        if ($status === 500) error_log('Tournament API error: ' . $e->getMessage());
        tournament_http_error($status === 500 ? 'Tournament request failed. Check server logs.' : $e->getMessage(), $status);
    }
}
?>
