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
function tournament_ocr_username_matches($recognizedUsername, $registeredUsername) {
    $recognized = tournament_name_key($recognizedUsername); $registered = tournament_name_key($registeredUsername);
    return $recognized !== '' && $registered !== '' && $recognized === $registered;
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
function tournament_delete_confirmation_phrase() {
    return 'I understand that deleting a tournament will remove all players data and cannot be undone, which means the upcoming tournament will have to be re-launched from the start.';
}
function tournament_delete_active(&$state, $confirmation) {
    if (!is_string($confirmation) || !hash_equals(tournament_delete_confirmation_phrase(), $confirmation)) throw new InvalidArgumentException('Type the full confirmation sentence exactly before deleting the tournament.');
    $tournament = tournament_active($state);
    if (!$tournament) throw new DomainException('There is no active tournament to delete.');
    $imageFiles = [];
    foreach (($tournament['submissions'] ?? []) as $submission) {
        $filename = (string)($submission['reviewImageFile'] ?? '');
        if (preg_match('/^[a-f0-9]{24}\.(?:jpg|png|webp)$/D', $filename)) $imageFiles[$filename] = true;
    }
    $id = (string)$tournament['id'];
    unset($state['tournaments'][$id]);
    if (($state['activeId'] ?? null) === $id) $state['activeId'] = null;
    return array_keys($imageFiles);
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
function tournament_song_key($title) {
    // This lowercase, normalized value is for matching only; never use it as a display title.
    $title = trim((string)$title);
    if (class_exists('Normalizer')) $title = Normalizer::normalize($title, Normalizer::FORM_KC) ?: $title;
    $title = tournament_name_key($title);
    return preg_replace('/[\p{Z}\s]+/u', '', $title) ?: '';
}
function tournament_normalize_song_level($level) {
    $level = trim((string)$level);
    if (!preg_match('/(?:lv\.?\s*)?(\d{1,2})\s*(\+|plus)?/iu', $level, $match)) return '';
    return $match[1] . (!empty($match[2]) ? '+' : '');
}
function tournament_stage_songs($tournament, $kind) {
    if ($kind === 'qualification') {
        $labels = array_values($tournament['settings']['qualificationSongLabels'] ?? []);
        return array_map(fn($title, $index) => ['id' => 'qualification-' . ($index + 1), 'title' => (string)$title, 'level' => ''], $labels, array_keys($labels));
    }
    return array_values($tournament['eventSongs'] ?? []);
}
function tournament_match_song_target($targets, $title) {
    $key = tournament_song_key($title);
    if ($key === '') return null;
    $matches = array_values(array_filter($targets, fn($target) => tournament_song_key($target['title'] ?? '') === $key));
    return count($matches) === 1 ? $matches[0] : null;
}
function tournament_aggregate_song_scores($tournament, $playerId, $kind, $matchId = '') {
    $targets = tournament_stage_songs($tournament, $kind);
    $results = array_map(fn($target) => ['targetId' => $target['id'] ?? '', 'title' => (string)($target['title'] ?? ''), 'level' => (string)($target['level'] ?? ''), 'score' => null, 'submissionId' => null], $targets);
    foreach (($tournament['submissions'] ?? []) as $submission) {
        if (($submission['participantId'] ?? '') !== $playerId || ($submission['kind'] ?? '') !== $kind || ($submission['status'] ?? '') !== 'accepted') continue;
        if ($kind === 'match' && (string)($submission['matchId'] ?? '') !== (string)$matchId) continue;
        $entries = [];
        if (isset($submission['score']) && is_numeric($submission['score'])) {
            $target = tournament_match_song_target($targets, $submission['songTitle'] ?? '');
            if ($target) foreach ($targets as $index => $candidate) if (($candidate['id'] ?? '') === ($target['id'] ?? '') || tournament_song_key($candidate['title'] ?? '') === tournament_song_key($target['title'] ?? '')) { $entries[] = [$index, (float)$submission['score']]; break; }
        } elseif (is_array($submission['scores'] ?? null)) {
            // Keep old two-score submissions readable while existing local tournament data is migrated naturally.
            foreach (array_slice(array_values($submission['scores']), 0, count($targets)) as $index => $score) if (is_numeric($score)) $entries[] = [$index, (float)$score];
        }
        foreach ($entries as [$index, $score]) if ($score >= 0 && $score <= 101 && isset($results[$index]) && ($results[$index]['score'] === null || $score > $results[$index]['score'])) {
            $results[$index]['score'] = round($score, 4);
            $results[$index]['submissionId'] = $submission['id'] ?? null;
            if (!empty($submission['songLevel'])) $results[$index]['level'] = (string)$submission['songLevel'];
            if (isset($submission['createdAt'])) $results[$index]['createdAt'] = $submission['createdAt'];
        }
    }
    $scores = array_column($results, 'score');
    $complete = count($results) > 0 && !in_array(null, $scores, true);
    $createdAt = 0;
    foreach ($results as $result) if ($result['score'] !== null) $createdAt = max($createdAt, (int)($result['createdAt'] ?? 0));
    return ['songResults' => $results, 'scores' => $scores, 'total' => $complete ? round(array_sum($scores), 4) : null, 'complete' => $complete, 'createdAt' => $createdAt ?: null];
}
function tournament_best_qualification($tournament, $playerId) {
    return tournament_aggregate_song_scores($tournament, $playerId, 'qualification');
}
function tournament_leaderboard($tournament) {
    $rows = [];
    foreach (($tournament['participants'] ?? []) as $player) {
        $best = tournament_best_qualification($tournament, $player['id']);
        $rows[] = ['id' => $player['id'], 'name' => $player['name'], 'username' => $player['username'], 'scores' => $best['scores'], 'songResults' => $best['songResults'], 'total' => $best['total'], 'submittedAt' => $best['createdAt']];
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
    if (($tournament['thirdPlace']['id'] ?? '') === $matchId) $match = $tournament['thirdPlace'];
    else {
        $found = null;
        foreach (($tournament['rounds'] ?? []) as $ri => $round) foreach ($round as $mi => $candidate) if (($candidate['id'] ?? '') === $matchId) { $found = [$ri, $mi]; break 2; }
        if ($found === null) throw new InvalidArgumentException('Match not found.');
        [$ri, $mi] = $found; $match = $tournament['rounds'][$ri][$mi];
    }
    if (!in_array($participantId, [$match['player1Id'] ?? null, $match['player2Id'] ?? null], true)) throw new InvalidArgumentException('This participant is not in the match.');
    $playerResult = tournament_aggregate_song_scores($tournament, $participantId, 'match', $matchId);
    $scoreRecord = ['values' => $playerResult['scores'], 'songs' => $playerResult['songResults'], 'total' => $playerResult['total'], 'complete' => $playerResult['complete']];
    if (($tournament['thirdPlace']['id'] ?? '') === $matchId) $tournament['thirdPlace']['scores'][$participantId] = $scoreRecord;
    else $tournament['rounds'][$ri][$mi]['scores'][$participantId] = $scoreRecord;
    if (!$playerResult['complete']) return;
    $player1 = $match['player1Id'] ?? ''; $player2 = $match['player2Id'] ?? '';
    $player1Result = tournament_aggregate_song_scores($tournament, $player1, 'match', $matchId);
    $player2Result = tournament_aggregate_song_scores($tournament, $player2, 'match', $matchId);
    if ($player1Result['complete'] && $player2Result['complete']) {
        if ($player1Result['total'] === $player2Result['total']) {
            if (($tournament['thirdPlace']['id'] ?? '') === $matchId) $tournament['thirdPlace']['status'] = 'awaiting_admin';
            else $tournament['rounds'][$ri][$mi]['status'] = 'awaiting_admin';
        } else tournament_set_match_result($tournament, $matchId, $player1Result['total'] > $player2Result['total'] ? $player1 : $player2);
    }
}
function tournament_ocr_score_candidates($text) {
    $text = (string)$text;
    $pattern = '/(?<![\d.])(101(?:[.,]0{1,4})?|100(?:[.,]\d{1,4})?|\d{1,2}(?:[.,]\d{1,4})?)\s*[%％]/u';
    if (!preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return [];
    $candidates = [];
    foreach ($matches as $match) {
        $offset = $match[0][1];
        $context = substr($text, max(0, $offset - 120), min(120, $offset));
        preg_match_all('/\bmy\s*best\b/iu', $context, $myBest, PREG_OFFSET_CAPTURE);
        preg_match_all('/\bachievement\b/iu', $context, $achievement, PREG_OFFSET_CAPTURE);
        $lastMyBest = $myBest[0] ? end($myBest[0])[1] : null;
        $lastAchievement = $achievement[0] ? end($achievement[0])[1] : null;
        $isMyBest = $lastMyBest !== null && ($lastAchievement === null || $lastMyBest > $lastAchievement);
        $candidates[] = ['score' => (float)str_replace(',', '.', $match[1][0]), 'isMyBest' => $isMyBest, 'offset' => $offset, 'length' => strlen($match[0][0])];
    }
    return $candidates;
}
function tournament_extract_score_values($text) {
    $candidates = array_filter(tournament_ocr_score_candidates($text), fn($candidate) => !$candidate['isMyBest']);
    return array_values(array_map(fn($candidate) => $candidate['score'], $candidates));
}
function tournament_ocr_score_from_tsv($tsv) {
    $lines = [];
    foreach (preg_split('/\r?\n/', (string)$tsv) as $lineNo => $line) {
        if ($lineNo === 0 || $line === '') continue;
        $columns = str_getcsv($line, "\t");
        if (count($columns) < 12 || trim((string)$columns[11]) === '') continue;
        $key = implode(':', [(string)$columns[1], (string)$columns[2], (string)$columns[3], (string)$columns[4]]);
        $lines[$key][] = ['word' => trim((string)$columns[11]), 'index' => (int)$columns[5], 'height' => max(0, (int)$columns[9]), 'confidence' => is_numeric($columns[10]) ? (float)$columns[10] : 0.0];
    }
    $ranked = [];
    foreach ($lines as $words) {
        usort($words, fn($a, $b) => $a['index'] <=> $b['index']);
        $lineText = ''; $spans = [];
        foreach ($words as $word) {
            if ($lineText !== '') $lineText .= ' ';
            $start = strlen($lineText); $lineText .= $word['word'];
            $spans[] = ['start' => $start, 'end' => strlen($lineText), 'height' => $word['height'], 'confidence' => $word['confidence']];
        }
        foreach (tournament_ocr_score_candidates($lineText) as $candidate) {
            if ($candidate['isMyBest']) continue;
            $start = $candidate['offset']; $end = $start + $candidate['length']; $height = 0; $confidenceTotal = 0; $confidenceCount = 0;
            foreach ($spans as $span) if ($span['end'] > $start && $span['start'] < $end && $span['height'] > 0) {
                $height = max($height, $span['height']); $confidenceTotal += $span['confidence']; $confidenceCount++;
            }
            if ($height > 0) $ranked[] = ['score' => $candidate['score'], 'height' => $height, 'confidence' => $confidenceCount ? $confidenceTotal / $confidenceCount : 0];
        }
    }
    if (!$ranked) return null;
    usort($ranked, fn($a, $b) => ($b['height'] <=> $a['height']) ?: ($b['confidence'] <=> $a['confidence']));
    return $ranked[0]['score'];
}
function tournament_ocr_title_from_text($text, $targets) {
    $normalizedText = tournament_song_key($text);
    foreach ($targets as $target) {
        $title = (string)($target['title'] ?? ''); $key = tournament_song_key($title);
        if ($key !== '' && strpos($normalizedText, $key) !== false) return $title;
    }
    return '';
}
function tournament_ocr_level_from_text($text) {
    if (preg_match('/\b(?:lv\.?|level)\s*(\d{1,2}\s*(?:\+|plus)?)/iu', (string)$text, $match)) return tournament_normalize_song_level($match[1]);
    return '';
}
function tournament_ocr_score_from_text($text) {
    $scores = tournament_extract_score_values($text);
    return $scores[0] ?? null;
}
function tournament_ocr_verified_score($recognizedText, $unverifiedModelScore = null) {
    $modelScore = null;
    if (is_numeric($unverifiedModelScore)) $modelScore = (float)$unverifiedModelScore;
    elseif (is_string($unverifiedModelScore) && preg_match('/^\s*(101(?:[.,]0{1,4})?|100(?:[.,]\d{1,4})?|\d{1,2}(?:[.,]\d{1,4})?)\s*[%％]?\s*$/u', $unverifiedModelScore, $match)) $modelScore = (float)str_replace(',', '.', $match[1]);
    if ($modelScore !== null && is_finite($modelScore) && $modelScore >= 0 && $modelScore <= 101) {
        $matches = array_values(array_filter(tournament_ocr_score_candidates($recognizedText), fn($candidate) => abs($candidate['score'] - $modelScore) < 0.00005));
        foreach ($matches as $candidate) if (!$candidate['isMyBest']) return round($modelScore, 4);
        if ($matches) return tournament_ocr_score_from_text($recognizedText);
        return round($modelScore, 4);
    }
    return tournament_ocr_score_from_text($recognizedText);
}
function tournament_run_tesseract_ocr($imagePath, $notice = '', $targets = [], $expectedUsername = '') {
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
    $score = tournament_ocr_score_from_tsv($tsv);
    if ($score === null) $score = tournament_ocr_score_from_text($text);
    $confidence = $confidences ? array_sum($confidences) / count($confidences) / 100 : 0.0;
    if ($notice !== '') $text = '[' . $notice . '] ' . $text;
    $username = tournament_text_contains_username($text, $expectedUsername) ? $expectedUsername : '';
    return ['title' => tournament_ocr_title_from_text($text, $targets), 'level' => tournament_ocr_level_from_text($text), 'score' => $score, 'username' => $username, 'confidence' => max(0, min(1, $confidence)), 'text' => $text];
}
function tournament_run_ocr($imagePath, $targets = [], $expectedUsername = '') {
    $provider = strtolower(getenv('TOURNAMENT_OCR_PROVIDER') ?: 'tesseract');
    $isDeepSeek = $provider === 'deepseek';
    $isVisionProvider = in_array($provider, ['openai', 'deepseek'], true);
    $apiKey = $isDeepSeek ? (getenv('DEEPSEEK_API_KEY') ?: '') : (getenv('OPENAI_API_KEY') ?: '');
    if (!$isVisionProvider) return tournament_run_tesseract_ocr($imagePath, '', $targets, $expectedUsername);
    if ($apiKey === '' || !function_exists('curl_init')) {
        error_log('Tournament vision OCR unavailable: ' . ($apiKey === '' ? 'provider API key is missing' : 'PHP cURL is unavailable') . '; using local OCR.');
        return tournament_run_tesseract_ocr($imagePath, 'Vision OCR is not configured; local OCR used.', $targets, $expectedUsername);
    }
    try {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
        $imageData = base64_encode((string)file_get_contents($imagePath));
        $base = $isDeepSeek ? 'https://api.deepseek.com' : rtrim(getenv('OPENAI_API_BASE') ?: 'https://api.openai.com/v1', '/');
        $defaultModel = $isDeepSeek ? 'deepseek-flash' : 'gpt-4o-mini';
        $targetTitles = array_values(array_map(fn($target) => (string)($target['title'] ?? ''), $targets));
        $targetContext = $targetTitles ? ' Expected song titles for this stage: ' . implode(' | ', $targetTitles) . '. Return the exact matching title only when visibly supported; otherwise return the visible title.' : '';
        $safeExpectedUsername = tournament_safe_text($expectedUsername, 80);
        $usernameContext = $safeExpectedUsername !== '' ? ' Registered username for comparison only: ' . json_encode($safeExpectedUsername, JSON_UNESCAPED_UNICODE) . '. Read the username shown in the player-name area exactly as visible; preserve symbols such as △. Do not repeat the reference unless it is visibly supported by the screenshot.' : '';
        $payload = ['model' => getenv('TOURNAMENT_OCR_MODEL') ?: $defaultModel, 'response_format' => ['type' => 'json_object'], 'messages' => [
            ['role' => 'system', 'content' => 'Read one maimai DX song-result screenshot and return exactly one JSON object with username (string), title (string), level (displayed chart level such as 14+), score (one numeric percentage without a percent sign), confidence (0 to 1), and text (short transcription). Read username from the player-name bar, title from the song banner, and level from the visible Lv label. Select the score by visual size and location, not by OCR reading order: use the large-font main ACHIEVEMENT percentage (for example 99.6811%), and ignore the much smaller MY BEST percentage (for example 98.0152%) even if MY BEST is encountered first or appears inside the ACHIEVEMENT region. Never return a MY BEST value as score. Ignore rating, DX score, combo, note count, and FAST/LATE counts. If any field is not visibly readable, return an empty string for text fields or null for score rather than guessing. Never combine results from different songs. Example: {"username":"354△","title":"LAMIA","level":"14+","score":99.6811,"confidence":0.95,"text":"354△ LAMIA Lv.14+ ACHIEVEMENT 99.6811% MY BEST 98.0152%"}.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Extract one song result from this screenshot: username, exact song title, displayed chart level, and the large-font main achievement score. The main result score is the visually dominant percentage beneath ACHIEVEMENT; ignore the small MY BEST percentage regardless of reading order. ' . $usernameContext . $targetContext], ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $imageData, 'detail' => 'high']]]]
        ]];
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload)]);
        $raw = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $curlError = curl_error($ch); curl_close($ch);
        if (!is_string($raw) || $status < 200 || $status >= 300) {
            $details = $curlError !== '' ? 'cURL error: ' . $curlError : 'HTTP status: ' . $status;
            error_log('Tournament vision OCR provider failed (' . $provider . '): ' . $details . '; using local OCR.');
            return tournament_run_tesseract_ocr($imagePath, 'Vision OCR timed out or failed; local OCR used.', $targets, $expectedUsername);
        }
        $decoded = json_decode($raw, true); $content = $decoded['choices'][0]['message']['content'] ?? '';
        $parsed = json_decode((string)$content, true);
        if (!is_array($parsed)) {
            error_log('Tournament vision OCR provider returned invalid structured output (HTTP ' . $status . '); using local OCR.');
            return tournament_run_tesseract_ocr($imagePath, 'Vision OCR returned unreadable data; local OCR used.', $targets, $expectedUsername);
        }
        $recognizedText = tournament_safe_text($parsed['text'] ?? '', 4000);
        $username = tournament_safe_text($parsed['username'] ?? '', 80);
        if ($username === '' && tournament_text_contains_username($recognizedText, $expectedUsername)) $username = $safeExpectedUsername;
        $title = tournament_safe_text($parsed['title'] ?? '', 120);
        if ($title === '') $title = tournament_ocr_title_from_text($recognizedText, $targets);
        $level = tournament_normalize_song_level($parsed['level'] ?? '');
        if ($level === '') $level = tournament_ocr_level_from_text($recognizedText);
        $score = tournament_ocr_verified_score($recognizedText, $parsed['score'] ?? null);
        if ($recognizedText === '') $recognizedText = trim(implode(' ', array_filter([$username, $title, $level !== '' ? 'Lv. ' . $level : '', $score !== null ? 'ACHIEVEMENT ' . $score . '%' : ''])));
        return ['title' => $title, 'level' => $level, 'score' => $score, 'username' => $username, 'confidence' => max(0, min(1, (float)($parsed['confidence'] ?? 0))), 'text' => $recognizedText];
    } catch (Throwable $e) {
        error_log('Tournament vision OCR exception (' . $provider . '): ' . get_class($e) . '; using local OCR.');
        return tournament_run_tesseract_ocr($imagePath, 'Vision OCR failed; local OCR used.', $targets, $expectedUsername);
    }
}
function tournament_validate_uploaded_image($file) {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Choose a screenshot image smaller than 8 MB.');
    if (($file['size'] ?? 0) < 1 || $file['size'] > 8 * 1024 * 1024) throw new InvalidArgumentException('Screenshot limit is 8 MB.');
    $path = (string)($file['tmp_name'] ?? '');
    if ($path === '' || !is_file($path)) throw new InvalidArgumentException('The uploaded screenshot is unavailable. Please select it again.');
    $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($path);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !@getimagesize($path)) throw new InvalidArgumentException('Upload a valid JPG, PNG, or WebP screenshot.');
    return $path;
}
function tournament_store_pending_review_image(&$tournament, $submissionId, $imagePath) {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !@getimagesize($imagePath)) throw new RuntimeException('The screenshot could not be stored for organizer review.');
    $directory = TOURNAMENT_DATA_DIR . '/review-images';
    if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) throw new RuntimeException('Could not create private review-image storage.');
    @chmod($directory, 0700);
    $denyFile = $directory . '/.htaccess';
    if (!is_file($denyFile) && @file_put_contents($denyFile, "Require all denied\nDeny from all\nOptions -Indexes\n", LOCK_EX) === false) throw new RuntimeException('Could not protect review-image storage.');
    foreach ($tournament['submissions'] as &$submission) if (($submission['id'] ?? '') === $submissionId && ($submission['status'] ?? '') === 'pending') {
        $filename = bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
        $destination = $directory . '/' . $filename;
        if (!@copy($imagePath, $destination)) throw new RuntimeException('Could not save the screenshot for organizer review. Please retry the upload.');
        @chmod($destination, 0600);
        $submission['reviewImageFile'] = $filename; $submission['reviewImageMime'] = $mime;
        unset($submission);
        return $filename;
    }
    unset($submission);
    return '';
}
function tournament_find_pending_review_image($tournament, $submissionId) {
    $submissionId = (string)$submissionId;
    if (!preg_match('/^[a-f0-9]{24}$/D', $submissionId)) return null;
    foreach (($tournament['submissions'] ?? []) as $submission) if (($submission['id'] ?? '') === $submissionId && ($submission['status'] ?? '') === 'pending') {
        $filename = (string)($submission['reviewImageFile'] ?? '');
        if (preg_match('/^[a-f0-9]{24}\.(?:jpg|png|webp)$/D', $filename)) return ['filename' => $filename];
    }
    return null;
}
function tournament_delete_review_image($filename) {
    $filename = (string)$filename;
    if (!preg_match('/^[a-f0-9]{24}\.(?:jpg|png|webp)$/D', $filename)) return false;
    $directory = TOURNAMENT_DATA_DIR . '/review-images';
    if (!is_dir($directory) || is_link($directory)) return false;
    $path = $directory . '/' . $filename;
    if (is_link($path)) return false;
    return !is_file($path) || @unlink($path);
}
function tournament_cleanup_legacy_screenshots() {
    static $cleaned = false;
    if ($cleaned) return;
    $cleaned = true;
    $dir = TOURNAMENT_DATA_DIR . '/uploads';
    if (!is_dir($dir) || is_link($dir)) return;
    foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isFile() || $entry->isLink()) @unlink($entry->getPathname());
    }
    @rmdir($dir);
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
    $stageProgress = null;
    if ($player) {
        $progressKind = ($t['status'] ?? '') === 'open' ? 'qualification' : ((($t['status'] ?? '') === 'preliminary') ? 'preliminary' : ((($t['status'] ?? '') === 'bracket') ? 'match' : ''));
        if ($progressKind === 'match') {
            $matches = array_merge(...($rounds ?: [[]])); if (!empty($t['thirdPlace'])) $matches[] = $t['thirdPlace'];
            foreach ($matches as $match) if (($match['status'] ?? '') === 'ready' && in_array($player['id'], [$match['player1Id'] ?? null, $match['player2Id'] ?? null], true)) { $stageProgress = tournament_aggregate_song_scores($t, $player['id'], 'match', $match['id']); break; }
        } elseif ($progressKind !== '') $stageProgress = tournament_aggregate_song_scores($t, $player['id'], $progressKind);
    }
    $submissionSummaries = [];
    if ($isAdmin) foreach (($t['submissions'] ?? []) as $s) {
        if (($s['status'] ?? '') !== 'pending') continue;
        $submissionSummaries[] = ['id' => $s['id'], 'participantId' => $s['participantId'], 'participant' => $players[$s['participantId']]['username'] ?? 'Unknown', 'ocrUsername' => $s['ocrUsername'] ?? '', 'usernameMatches' => !empty($s['usernameMatches']), 'kind' => $s['kind'], 'songTitle' => $s['songTitle'] ?? '', 'songLevel' => $s['songLevel'] ?? '', 'score' => $s['score'] ?? ($s['scores'][0] ?? null), 'ocrConfidence' => $s['ocrConfidence'] ?? 0, 'ocrText' => $s['ocrText'] ?? '', 'imageUrl' => !empty($s['reviewImageFile']) ? '?api=tournament-review-image&id=' . rawurlencode($s['id']) : ''];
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
    return ['ok' => true, 'tournament' => $t, 'participant' => $player ? tournament_player_public($player) : null, 'submissionToken' => $player ? $token : null, 'stageProgress' => $stageProgress, 'adminPending' => $submissionSummaries, 'serverTime' => tournament_now()];
}
function tournament_make_group_assignments($ids) {
    $groups = []; for ($i = 0; $i < 8; $i++) $groups[] = ['name' => chr(65 + $i), 'playerIds' => []];
    foreach ($ids as $index => $id) { $round = (int)floor($index / 8); $position = $index % 8; $groupIndex = ($round % 2 === 0) ? $position : (7 - $position); $groups[$groupIndex]['playerIds'][] = $id; }
    return $groups;
}
function tournament_accepted_kind_score($tournament, $playerId, $kind) {
    $result = tournament_aggregate_song_scores($tournament, $playerId, $kind);
    return $result['complete'] ? $result : null;
}
function tournament_qualification_cutoff($registered) {
    $registered = (int)$registered;
    if ($registered < 2) return 0;
    if ($registered >= 32) return 32;
    $cut = 2;
    while ($registered >= ($cut * 2 + 1)) $cut *= 2;
    return $cut;
}
function tournament_candidate_draw_count($registered) {
    $registered = (int)$registered;
    if ($registered < 2) return 0;
    if ($registered <= 4) return 2;
    if ($registered <= 8) return 4;
    if ($registered <= 16) return 8;
    return 16;
}
function tournament_candidate_draw_precondition($tournament) {
    $drawCount = tournament_candidate_draw_count(count($tournament['participants'] ?? []));
    if ($drawCount === 0) throw new DomainException('At least two players must register before drawing song candidates.');
    if (!empty($tournament['candidateSongs']) || !empty($tournament['eventSongs'])) throw new DomainException('The D-Day song candidates have already been drawn.');
    return $drawCount;
}
function tournament_qualifier_snapshot(&$tournament) {
    $leaderboard = tournament_leaderboard($tournament); $registered = count($tournament['participants'] ?? []); $cut = tournament_qualification_cutoff($registered);
    if ($cut === 0) throw new DomainException('At least two players must register before qualification can be frozen.');
    $scoredCount = count(array_filter($leaderboard, fn($row) => $row['total'] !== null));
    if ($scoredCount < $cut) throw new DomainException('At least ' . $cut . ' players need accepted scores for both qualification songs before qualifiers can be frozen.');
    $qualified = [];
    foreach ($leaderboard as $row) if ($row['total'] !== null && count($qualified) < $cut) $qualified[] = $row['id'];
    $tournament['qualificationOrder'] = array_column(array_filter($leaderboard, fn($row) => $row['total'] !== null), 'id');
    $tournament['qualifiedIds'] = $qualified;
    if ($registered >= 32) { $tournament['groups'] = tournament_make_group_assignments($qualified); $tournament['status'] = 'preliminary'; }
    else { [$rounds] = tournament_make_bracket($tournament, $qualified, false); $tournament['rounds'] = $rounds; $tournament['status'] = $rounds ? 'bracket' : 'qualification-closed'; }
}
function tournament_resolve_preliminary(&$tournament) {
    if (($tournament['status'] ?? '') !== 'preliminary') throw new InvalidArgumentException('The preliminary stage is not active.');
    $rows = [];
    foreach ($tournament['qualifiedIds'] as $id) {
        $score = tournament_accepted_kind_score($tournament, $id, 'preliminary');
        if (!$score) throw new InvalidArgumentException('All 32 qualified players need an accepted screenshot result for each selected song first.');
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
function tournament_validate_song_score($score) {
    if (!is_numeric($score) || !is_finite((float)$score) || (float)$score < 0 || (float)$score > 101) throw new InvalidArgumentException('The detected achievement percentage is outside the supported 0–101% range.');
    return round((float)$score, 4);
}
function tournament_add_submission(&$tournament, $participant, $kind, $ocr, $matchId = '') {
    if (!in_array($kind, ['qualification', 'preliminary', 'match'], true)) throw new InvalidArgumentException('Choose a valid tournament stage.');
    if ($kind === 'qualification' && !tournament_is_deadline_open($tournament)) throw new DomainException('Qualification submissions are closed.');
    if ($kind === 'preliminary' && (($tournament['status'] ?? '') !== 'preliminary' || !in_array($participant['id'], $tournament['qualifiedIds'] ?? [], true))) throw new DomainException('This player is not currently eligible for the preliminary stage.');
    if (in_array($kind, ['preliminary', 'match'], true) && count($tournament['eventSongs'] ?? []) !== 2) throw new DomainException('The organizer must reveal the two D-Day songs before this stage accepts submissions.');
    if ($kind === 'match') {
        $match = tournament_find_match($tournament, $matchId);
        if (!$match || !in_array($participant['id'], [$match['player1Id'] ?? null, $match['player2Id'] ?? null], true) || !in_array($match['status'], ['ready', 'awaiting_admin'], true)) throw new DomainException('This player does not have an open score submission for that match.');
    }
    $targets = tournament_stage_songs($tournament, $kind);
    if (count($targets) !== 2) throw new DomainException('Two target songs must be configured for this stage before uploads are accepted.');
    $rawTitle = tournament_safe_text($ocr['title'] ?? '', 120);
    $target = tournament_match_song_target($targets, $rawTitle);
    $displayTitle = (string)($target['title'] ?? $rawTitle);
    $level = tournament_normalize_song_level($ocr['level'] ?? '');
    $expectedLevel = $target ? tournament_normalize_song_level($target['level'] ?? '') : '';
    $levelMatches = $level !== '' && ($expectedLevel === '' || $level === $expectedLevel);
    $ocrUsername = tournament_safe_text($ocr['username'] ?? '', 80);
    $usernameMatches = tournament_ocr_username_matches($ocrUsername, $participant['username'] ?? '');
    $rawScore = $ocr['score'] ?? null;
    $scoreValid = is_numeric($rawScore) && is_finite((float)$rawScore) && (float)$rawScore >= 0 && (float)$rawScore <= 101;
    $confidence = (float)($ocr['confidence'] ?? 0);
    $accepted = $target !== null && $levelMatches && $usernameMatches && $scoreValid && $confidence >= 0.75;
    $score = $scoreValid ? round((float)$rawScore, 4) : null;
    $id = bin2hex(random_bytes(12));
    $submission = ['id' => $id, 'participantId' => $participant['id'], 'kind' => $kind, 'matchId' => $matchId, 'targetId' => $target['id'] ?? null, 'targetKey' => $target ? tournament_song_key($target['title']) : '', 'songTitle' => $displayTitle, 'songLevel' => $level, 'score' => $score, 'scores' => $score === null ? [] : [$score], 'total' => $score, 'ocrUsername' => $ocrUsername, 'usernameMatches' => $usernameMatches, 'ocrConfidence' => $confidence, 'ocrText' => tournament_safe_text($ocr['text'] ?? '', 4000), 'status' => $accepted ? 'accepted' : 'pending', 'createdAt' => tournament_now()];
    $tournament['submissions'][] = $submission;
    if ($accepted && $kind === 'match') tournament_record_match_score($tournament, $matchId, $participant['id'], $submission);
    return $submission;
}
function tournament_accept_reviewed_submission($tournament, &$submission, $body) {
    $targets = tournament_stage_songs($tournament, $submission['kind'] ?? '');
    $title = tournament_safe_text($body['songTitle'] ?? ($submission['songTitle'] ?? ''), 120);
    $target = tournament_match_song_target($targets, $title);
    if (!$target) throw new InvalidArgumentException('Correct the song title to one of the two songs for this stage before accepting.');
    $level = tournament_normalize_song_level($body['songLevel'] ?? ($submission['songLevel'] ?? ''));
    if ($level === '') throw new InvalidArgumentException('Enter the displayed chart level before accepting this result.');
    $expectedLevel = tournament_normalize_song_level($target['level'] ?? '');
    if ($expectedLevel !== '' && $level !== $expectedLevel) throw new InvalidArgumentException('The chart level does not match the selected tournament song.');
    $score = tournament_validate_song_score($body['score'] ?? ($submission['score'] ?? ($submission['scores'][0] ?? null)));
    $submission['targetId'] = $target['id'] ?? null; $submission['targetKey'] = tournament_song_key($target['title']);
    $submission['songTitle'] = $target['title']; $submission['songLevel'] = $level; $submission['score'] = $score;
    $submission['scores'] = [$score]; $submission['total'] = $score; $submission['status'] = 'accepted';
    $submission['reviewedBy'] = 'admin'; $submission['reviewedAt'] = tournament_now();
}
function tournament_api_body() {
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== false) { $body = json_decode(file_get_contents('php://input') ?: '', true); return is_array($body) ? $body : []; }
    return $_POST;
}
function tournament_handle_api($isAdmin) {
    tournament_cleanup_legacy_screenshots();
    $api = $_GET['api'] ?? ''; $method = $_SERVER['REQUEST_METHOD'] ?? 'GET'; $token = $_SERVER['HTTP_X_TOURNAMENT_TOKEN'] ?? '';
    if ($method === 'GET' && $api === 'tournament-review-image') {
        if (!$isAdmin) tournament_http_error('Administrator access required.', 403);
        $submissionId = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{24}$/D', $submissionId)) tournament_http_error('Review image not found.', 404);
        try {
            $image = tournament_data_transaction(function (&$s) use ($submissionId) {
                $t = tournament_active($s); if (!$t) return null;
                return tournament_find_pending_review_image($t, $submissionId);
            });
            if (!$image) tournament_http_error('Review image not found.', 404);
            $path = TOURNAMENT_DATA_DIR . '/review-images/' . $image['filename'];
            if (!is_file($path) || is_link($path)) tournament_http_error('Review image not found.', 404);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !@getimagesize($path)) tournament_http_error('Review image not found.', 404);
            $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
            header('Content-Type: ' . $mime); header('Content-Length: ' . (string)filesize($path));
            header('Content-Disposition: inline; filename="review-' . $submissionId . '.' . $extension . '"');
            header('Cache-Control: no-store, private, max-age=0'); header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: SAMEORIGIN');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            readfile($path); exit;
        } catch (Throwable $e) { tournament_http_error('Could not load the review image.', 500); }
    }
    if ($method === 'GET' && $api === 'tournament-state') {
        try { $state = tournament_data_transaction(fn(&$s) => $s); tournament_http_json(tournament_public_state($state, $isAdmin, $token)); }
        catch (Throwable $e) { tournament_http_error($e->getMessage(), 500); }
    }
    if ($method !== 'POST' || $api !== 'tournament-action') return false;
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!function_exists('verify_csrf') || !verify_csrf($csrf)) tournament_http_error('Security check failed. Refresh and try again.', 403);
    $body = tournament_api_body(); $action = (string)($body['action'] ?? '');
    try {
        if (in_array($action, ['register', 'extend-deadline', 'create-tournament', 'delete-tournament', 'update-qualification-songs', 'draw-candidates', 'reveal-songs', 'build-qualifiers', 'resolve-preliminary', 'review-submission', 'set-match-winner', 'refresh-catalog'], true) && !$isAdmin && $action !== 'register') tournament_http_error('Administrator access required.', 403);
        if ($action === 'submit-score') {
            $state = tournament_data_transaction(fn(&$s) => $s); $t = tournament_active($state); if (!$t) throw new DomainException('There is no active tournament.');
            $player = tournament_active_participant($t, $token); if (!$player) throw new DomainException('Register first or recover your tournament player token.');
            if (!isset($_FILES['screenshot'])) throw new InvalidArgumentException('Choose a scoreboard screenshot.');
            $path = tournament_validate_uploaded_image($_FILES['screenshot']);
            $kind = (string)($body['kind'] ?? 'qualification'); $matchId = (string)($body['matchId'] ?? '');
            $ocr = tournament_run_ocr($path, tournament_stage_songs($t, $kind), $player['username']);
            $result = tournament_data_transaction(function (&$s) use ($token, $kind, $matchId, $ocr, $path) {
                $t = tournament_active($s); if (!$t) throw new DomainException('There is no active tournament.');
                $player = tournament_active_participant($t, $token); if (!$player) throw new DomainException('Your participant token is invalid.');
                $submission = tournament_add_submission($t, $player, $kind, $ocr, $matchId);
                if ($submission['status'] === 'pending') tournament_store_pending_review_image($t, $submission['id'], $path);
                tournament_store_active($s, $t); return ['status' => $submission['status'], 'songTitle' => $submission['songTitle'], 'songLevel' => $submission['songLevel'], 'score' => $submission['score'], 'ocrUsername' => $submission['ocrUsername'], 'usernameMatches' => $submission['usernameMatches'], 'ocrConfidence' => $submission['ocrConfidence']];
            }, true);
            tournament_http_json(['ok' => true, 'submission' => $result, 'state' => tournament_public_state(tournament_data_transaction(fn(&$s) => $s), $isAdmin, $token)]);
        }
        $result = tournament_data_transaction(function (&$s) use ($action, $body, $isAdmin) {
            if ($action === 'delete-tournament') return ['ok' => true, '_deleteReviewImages' => tournament_delete_active($s, $body['confirmation'] ?? null)];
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
                tournament_candidate_draw_precondition($t);
                return ['_draw' => true];
            }
            if ($action === 'reveal-songs') {
                if (count($t['candidateSongs'] ?? []) < 2) throw new DomainException('Draw the song-jacket candidates first.');
                if (!empty($t['eventSongs'])) throw new DomainException('The D-Day songs have already been drawn.');
                $candidates = $t['candidateSongs']; tournament_shuffle($candidates); $t['eventSongs'] = array_slice($candidates, 0, 2); $t['songDrawAt'] = tournament_now(); tournament_store_active($s, $t); return ['ok' => true];
            }
            if ($action === 'build-qualifiers') {
                if (tournament_now() <= (int)$t['submissionCloseAt']) throw new DomainException('Close or wait for the submission deadline before freezing qualifiers.');
                tournament_qualifier_snapshot($t); tournament_store_active($s, $t); return ['ok' => true, 'qualified' => count($t['qualifiedIds']), 'groups' => count($t['groups']), 'status' => $t['status']];
            }
            if ($action === 'resolve-preliminary') { tournament_resolve_preliminary($t); tournament_store_active($s, $t); return ['ok' => true]; }
            if ($action === 'review-submission') {
                $id = (string)($body['submissionId'] ?? ''); $accept = !empty($body['accept']); $found = false; $acceptedMatchSubmission = null; $deleteReviewImage = '';
                foreach ($t['submissions'] as &$submission) if ($submission['id'] === $id && $submission['status'] === 'pending') {
                    if ($accept) { tournament_accept_reviewed_submission($t, $submission, $body); if (($submission['kind'] ?? '') === 'match') $acceptedMatchSubmission = $submission; }
                    else { $submission['status'] = 'rejected'; $submission['reviewedBy'] = 'admin'; $submission['reviewedAt'] = tournament_now(); }
                    $deleteReviewImage = (string)($submission['reviewImageFile'] ?? '');
                    unset($submission['reviewImageFile'], $submission['reviewImageMime']);
                    $found = true; break;
                } unset($submission); if (!$found) throw new InvalidArgumentException('Pending submission not found.');
                if ($acceptedMatchSubmission) tournament_record_match_score($t, $acceptedMatchSubmission['matchId'], $acceptedMatchSubmission['participantId'], $acceptedMatchSubmission);
                tournament_store_active($s, $t); return ['ok' => true, '_deleteReviewImage' => $deleteReviewImage];
            }
            if ($action === 'set-match-winner') { tournament_set_match_result($t, (string)($body['matchId'] ?? ''), (string)($body['winnerId'] ?? '')); tournament_store_active($s, $t); return ['ok' => true]; }
            throw new InvalidArgumentException('Unknown tournament action.');
        }, !in_array($action, ['draw-candidates', 'refresh-catalog'], true));
        if (!empty($result['_deleteReviewImage'])) {
            if (!tournament_delete_review_image($result['_deleteReviewImage'])) error_log('Tournament review image cleanup failed for a finalized submission.');
            unset($result['_deleteReviewImage']);
        }
        if (isset($result['_deleteReviewImages'])) {
            foreach ($result['_deleteReviewImages'] as $filename) if (!tournament_delete_review_image($filename)) error_log('Tournament review image cleanup failed during tournament deletion.');
            unset($result['_deleteReviewImages']);
        }
        if (!empty($result['_draw'])) {
            $state = tournament_data_transaction(fn(&$s) => $s); $t = tournament_active($state); if (!$t) throw new DomainException('There is no active tournament.');
            tournament_candidate_draw_precondition($t);
            $catalog = tournament_catalog_fetch(); $songs = tournament_catalog_candidates($catalog, (float)$t['settings']['internalMin'], (float)$t['settings']['internalMax']);
            tournament_shuffle($songs);
            tournament_data_transaction(function (&$s) use ($songs) {
                $t = tournament_active($s); if (!$t) throw new DomainException('The tournament changed while songs were loading.');
                $drawCount = tournament_candidate_draw_precondition($t);
                if (count($songs) < $drawCount) throw new DomainException('Fewer than ' . $drawCount . ' unique songs match that internal-level range.');
                $picked = array_slice($songs, 0, $drawCount);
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
