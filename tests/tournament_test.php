<?php
$testDataDir = sys_get_temp_dir() . '/maimai-tournament-tests-' . getmypid();
define('TOURNAMENT_DATA_DIR', $testDataDir);
function arcade_encrypt_data($data) { return 'TEST:' . base64_encode(json_encode($data)); }
function arcade_decrypt_data($payload) { return str_starts_with($payload, 'TEST:') ? json_decode(base64_decode(substr($payload, 5)), true) : null; }
require_once __DIR__ . '/../tournament-server.php';
register_shutdown_function(function () use ($testDataDir) {
    if (!is_dir($testDataDir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testDataDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
    rmdir($testDataDir);
});

$assertions = 0;
function check_true($condition, $message) {
    global $assertions; $assertions++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
}
function make_fake_tournament($count) {
    $t = [
        'id' => 'test', 'month' => '2026-01', 'title' => 'Test', 'status' => 'open',
        'createdAt' => time(), 'submissionCloseAt' => time() + 3600, 'deadlineExtensions' => [],
        'settings' => ['internalMin' => 12.8, 'internalMax' => 13.5],
        'participants' => [], 'submissions' => [], 'candidateSongs' => [], 'eventSongs' => [],
        'qualificationOrder' => [], 'qualifiedIds' => [], 'groups' => [], 'preliminaryOrder' => [],
        'rounds' => [], 'thirdPlace' => null, 'championId' => null
    ];
    for ($i = 1; $i <= $count; $i++) {
        $id = sprintf('p%03d', $i);
        $t['participants'][$id] = ['id' => $id, 'name' => 'Player ' . $i, 'username' => 'User' . $i, 'usernameKey' => 'user' . $i, 'contact' => '', 'tokenHash' => hash('sha256', 'token-' . $i), 'registeredAt' => time()];
        $t['submissions'][] = ['id' => 'q' . $i, 'participantId' => $id, 'kind' => 'qualification', 'status' => 'accepted', 'scores' => [$i, $i], 'total' => $i * 2, 'createdAt' => time() + $i];
    }
    return $t;
}

// Storage uses locked encrypted JSON and denies web access to its directory.
tournament_data_transaction(function (&$data) { $data['marker'] = 'private-value'; }, true);
$storageFile = TOURNAMENT_DATA_FILE;
$storedJson = json_decode((string)file_get_contents($storageFile), true);
check_true(isset($storedJson['_encrypted']) && !str_contains((string)file_get_contents($storageFile), 'private-value'), 'Tournament storage encrypts data instead of writing plaintext JSON');
check_true(tournament_data_transaction(fn(&$data) => $data['marker']) === 'private-value', 'Tournament storage can decrypt persisted data on read');
check_true(str_contains((string)file_get_contents($testDataDir . '/.htaccess'), 'Require all denied'), 'Tournament data directory receives a deny-all Apache rule');
$legacyUploadDir = $testDataDir . '/uploads'; mkdir($legacyUploadDir, 0700); file_put_contents($legacyUploadDir . '/old-score.png', 'legacy screenshot');
tournament_cleanup_legacy_screenshots();
check_true(!file_exists($legacyUploadDir . '/old-score.png') && !is_dir($legacyUploadDir), 'Legacy persisted screenshots are removed without deleting tournament state');

// Second-Friday deadlines use the configured event timezone and include the whole day.
$jan = (new DateTimeImmutable('@' . tournament_second_friday(2026, 1)))->setTimezone(tournament_timezone());
check_true($jan->format('Y-m-d H:i:s') === '2026-01-09 23:59:59', 'January 2026 deadline is the second Friday through 23:59:59');
$mar = (new DateTimeImmutable('@' . tournament_second_friday(2026, 3)))->setTimezone(tournament_timezone());
check_true($mar->format('Y-m-d') === '2026-03-13', 'March 2026 deadline accounts for a Sunday first day');
$extended = (new DateTimeImmutable('@' . tournament_parse_local_datetime('2026-01-09T18:30')))->setTimezone(tournament_timezone());
check_true($extended->format('Y-m-d H:i') === '2026-01-09 18:30', 'Manual extension date/time is interpreted in the configured event timezone');

// Username normalization and duplicate prevention are case-insensitive.
check_true(tournament_name_key('  MiXeD   Name ') === 'mixed name', 'Username keys trim, collapse spaces and normalize case');
check_true(tournament_text_contains_username('PLAYER NAME result', 'player name'), 'OCR text matches a complete username');
check_true(!tournament_text_contains_username('Joanne score 100%', 'Ann'), 'OCR username matching does not accept a substring');
$registration = make_fake_tournament(0);
$first = tournament_create_registration($registration, ['name' => 'Alex', 'username' => 'MixEdUser']);
$duplicateThrown = false;
try { tournament_create_registration($registration, ['name' => 'Other', 'username' => 'mixeduser']); } catch (DomainException $e) { $duplicateThrown = true; }
check_true($duplicateThrown, 'Duplicate maimai usernames are rejected regardless of case');
check_true(!isset($registration['participants'][$first['participant']['id']]['token']), 'Registration stores a token hash rather than the secret token');
$state = tournament_default_state();
$createdTournament = tournament_create($state, '2026-12', 12.8, 13.5, ['Qualifying Song A', 'Qualifying Song B']);
check_true($state['activeId'] === $createdTournament['id'] && isset($state['tournaments'][$createdTournament['id']]), 'Tournament creation persists the new active tournament into the supplied state');
check_true($createdTournament['settings']['qualificationSongLabels'] === ['Qualifying Song A', 'Qualifying Song B'], 'Tournament creation saves the two self-qualification song labels');
$tempScreenshot = tempnam($testDataDir, 'score-upload-');
file_put_contents($tempScreenshot, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/xoUAAAAASUVORK5CYII='));
$validatedScreenshot = tournament_validate_uploaded_image(['error' => UPLOAD_ERR_OK, 'size' => filesize($tempScreenshot), 'tmp_name' => $tempScreenshot]);
check_true($validatedScreenshot === $tempScreenshot && is_file($tempScreenshot) && !is_dir($testDataDir . '/uploads'), 'Screenshot validation reads PHP temporary upload storage without creating persistent image storage');
unlink($tempScreenshot);
$playerRegistration = tournament_create_registration($createdTournament, ['name' => 'Alex', 'username' => 'MixEdUser', 'contact' => 'private contact']);
$player = $createdTournament['participants'][$playerRegistration['participant']['id']];
$qualificationSubmission = tournament_add_submission($createdTournament, $player, 'qualification', ['username' => 'mixeduser', 'scores' => [98, 99], 'confidence' => 0.9, 'text' => 'mixeduser']);
check_true($qualificationSubmission['status'] === 'accepted' && $qualificationSubmission['total'] === 197.0, 'Case-insensitive high-confidence qualification OCR is accepted before the D-Day draw');
check_true(!array_key_exists('imageId', $qualificationSubmission) && !array_key_exists('imageMime', $qualificationSubmission), 'Score submission records retain OCR results but no image reference');
$participantCountBeforeSongEdit = count($createdTournament['participants']); $submissionCountBeforeSongEdit = count($createdTournament['submissions']);
$updatedSongLabels = tournament_update_qualification_songs($createdTournament, 'Test photo song', 'Other qualifier');
check_true($updatedSongLabels === ['Test photo song', 'Other qualifier'] && $createdTournament['settings']['qualificationSongLabels'] === $updatedSongLabels, 'Organizer can update both active qualification song labels');
check_true(count($createdTournament['participants']) === $participantCountBeforeSongEdit && count($createdTournament['submissions']) === $submissionCountBeforeSongEdit, 'Updating qualifier labels preserves tournament registrations and score submissions');
$emptySongRejected = false;
try { tournament_update_qualification_songs($createdTournament, '', 'Other qualifier'); } catch (InvalidArgumentException $e) { $emptySongRejected = true; }
check_true($emptySongRejected, 'Qualifier label updates require both song names');
$frozenSongRejected = false; $frozenTournament = $createdTournament; $frozenTournament['status'] = 'preliminary';
try { tournament_update_qualification_songs($frozenTournament, 'Late change', 'Other qualifier'); } catch (DomainException $e) { $frozenSongRejected = true; }
check_true($frozenSongRejected, 'Qualifier labels cannot change after qualification is frozen');
$createdTournament['status'] = 'preliminary'; $createdTournament['qualifiedIds'] = [$player['id']];
$preliminaryGate = false;
try { tournament_add_submission($createdTournament, $player, 'preliminary', ['username' => 'MixEdUser', 'scores' => [98, 99], 'confidence' => 0.9]); } catch (DomainException $e) { $preliminaryGate = true; }
check_true($preliminaryGate, 'Preliminary submissions are blocked until the two D-Day songs are revealed');
$createdTournament['eventSongs'] = [
    ['id' => 'd1', 'title' => 'D-Day A', 'level' => '13', 'version' => 'PRiSM', 'difficulty' => 'MASTER', 'internalLevel' => 13.0, 'imageUrl' => 'https://example.test/a.png'],
    ['id' => 'd2', 'title' => 'D-Day B', 'level' => '13+', 'version' => 'PRiSM+', 'difficulty' => 'MASTER', 'internalLevel' => 13.2, 'imageUrl' => 'https://example.test/b.png']
];
$createdTournament['candidateSongs'] = [['id' => 'candidate-1', 'imageUrl' => 'https://example.test/jacket.png', 'title' => 'Hidden title', 'level' => '13+', 'internalLevel' => 13.2]];
$preliminarySubmission = tournament_add_submission($createdTournament, $player, 'preliminary', ['username' => 'MIXEDUSER', 'scores' => [98, 99], 'confidence' => 0.9]);
check_true($preliminarySubmission['status'] === 'accepted', 'Preliminary submissions accept after the D-Day song reveal');
$public = tournament_public_state(['activeId' => $createdTournament['id'], 'tournaments' => [$createdTournament['id'] => $createdTournament]], false, $playerRegistration['token']);
check_true(!isset($public['tournament']['participants'][0]['contact']) && !isset($public['tournament']['participants'][0]['tokenHash']), 'Public tournament state does not expose contact information or player-token hashes');
check_true(array_keys($public['tournament']['candidateSongs'][0]) === ['id', 'imageUrl'], 'Unrevealed candidates expose only their jacket images');
check_true(array_keys($public['tournament']['eventSongs'][0]) === ['id', 'title', 'level', 'version', 'imageUrl'], 'Revealed songs expose the jacket, title, displayed level, and release version');

// Filtered song candidates use the internal level, keep distinct songs, and expose jacket URLs.
$catalog = ['songs' => [
    ['songId' => 'a', 'title' => 'Song A', 'imageName' => 'a.png', 'version' => 'PRiSM PLUS', 'sheets' => [['difficulty' => 'MASTER', 'level' => '13+', 'internalLevelValue' => 13.1, 'version' => 'PRiSM PLUS']]],
    ['songId' => 'b', 'title' => 'Song B', 'imageName' => 'b.png', 'version' => 'PRiSM', 'sheets' => [['difficulty' => 'EXPERT', 'level' => '13', 'internalLevelValue' => 13.5]]],
    ['songId' => 'c', 'title' => 'Song C', 'imageName' => 'c.png', 'version' => 'PRiSM', 'sheets' => [['difficulty' => 'MASTER', 'level' => '14', 'internalLevelValue' => 13.6]]],
    ['songId' => 'a', 'title' => 'Song A duplicate', 'imageName' => 'a2.png', 'version' => 'PRiSM', 'sheets' => [['difficulty' => 'MASTER', 'level' => '13+', 'internalLevelValue' => 13.2]]]
]];
$candidates = tournament_catalog_candidates($catalog, 12.8, 13.5);
check_true(count($candidates) === 2, 'Song draw candidates filter by inclusive internal-level range and unique song ID');
check_true($candidates[0]['imageUrl'] === 'https://dp4p6x0xfi5o9.cloudfront.net/maimai/img/cover/a.png', 'Candidate jacket image URL uses the catalog cover path');
check_true(tournament_version_label('PRiSM PLUS') === 'PRiSM+', 'Release version PLUS displays as a plus sign');

// 1–32 registrants advance no more than 16 scored participants.
$small = make_fake_tournament(32);
tournament_qualifier_snapshot($small);
check_true(count($small['qualifiedIds']) === 16, 'Exactly 16 highest-scoring players advance from 32 registrants');
check_true($small['qualifiedIds'][0] === 'p032' && $small['qualifiedIds'][15] === 'p017', 'The 16-player cut follows descending accepted scores');
check_true(count($small['rounds'][0]) === 8, 'A 16-player bracket begins with eight matches');

// 33+ registrants require 32 scored entrants and are assigned to eight groups of four.
$large = make_fake_tournament(40);
$large['submissions'] = array_slice($large['submissions'], 0, 31);
$gateThrown = false;
try { tournament_qualifier_snapshot($large); } catch (DomainException $e) { $gateThrown = true; }
check_true($gateThrown, 'Expanded qualification cannot create undersized groups with fewer than 32 accepted scores');
$large = make_fake_tournament(40);
tournament_qualifier_snapshot($large);
check_true(count($large['qualifiedIds']) === 32, '33+ registrants advance the 32 highest-scoring qualification entries');
check_true(count($large['groups']) === 8 && array_reduce($large['groups'], fn($ok, $group) => $ok && count($group['playerIds']) === 4, true), '32 entrants fill eight groups of four');

// Preliminary ranking advances the overall top eight and randomizes the bracket positions.
foreach ($large['qualifiedIds'] as $i => $id) $large['submissions'][] = ['id' => 'pre' . $i, 'participantId' => $id, 'kind' => 'preliminary', 'status' => 'accepted', 'scores' => [$i, $i], 'total' => $i * 2, 'createdAt' => time() + $i];
tournament_resolve_preliminary($large);
$roundOneIds = [];
foreach ($large['rounds'][0] as $match) { $roundOneIds[] = $match['player1Id']; $roundOneIds[] = $match['player2Id']; }
$roundOneIds = array_values(array_filter($roundOneIds)); sort($roundOneIds);
$expectedTop8 = array_slice($large['preliminaryOrder'], 0, 8); sort($expectedTop8);
check_true(count($large['rounds'][0]) === 4 && $roundOneIds === $expectedTop8, 'Overall top eight enter four randomized quarter-final matches');

// Match scores advance winners; semifinal losers get a third-place match that remains playable after the final.
$knockout = make_fake_tournament(8);
$knockout['status'] = 'bracket';
[$knockout['rounds']] = tournament_make_bracket($knockout, array_keys($knockout['participants']), true);
foreach ($knockout['rounds'][0] as $match) tournament_set_match_result($knockout, $match['id'], $match['player1Id']);
foreach ($knockout['rounds'][1] as $match) tournament_set_match_result($knockout, $match['id'], $match['player1Id']);
check_true($knockout['thirdPlace'] !== null && $knockout['thirdPlace']['status'] === 'ready', 'Both semifinal losers receive a third-place match');
$final = $knockout['rounds'][2][0];
tournament_set_match_result($knockout, $final['id'], $final['player1Id']);
check_true($knockout['status'] === 'bracket', 'The tournament stays active until its pending third-place battle finishes');
$third = $knockout['thirdPlace'];
tournament_record_match_score($knockout, 'third-place', $third['player1Id'], ['id' => 't1', 'scores' => [98, 98], 'total' => 196]);
tournament_record_match_score($knockout, 'third-place', $third['player2Id'], ['id' => 't2', 'scores' => [97, 97], 'total' => 194]);
check_true($knockout['thirdPlace']['winnerId'] === $third['player1Id'], 'Third-place score submissions decide the winner');
check_true($knockout['status'] === 'complete', 'Tournament completes after champion and third place are decided');

// Tie handling routes equal totals to an explicit organizer decision.
$tie = make_fake_tournament(2);
$tie['rounds'] = [[['id' => 'r1m1', 'round' => 1, 'index' => 0, 'player1Id' => 'p001', 'player2Id' => 'p002', 'scores' => [], 'winnerId' => null, 'status' => 'ready']]];
tournament_record_match_score($tie, 'r1m1', 'p001', ['id' => 'a', 'scores' => [99, 99], 'total' => 198]);
tournament_record_match_score($tie, 'r1m1', 'p002', ['id' => 'b', 'scores' => [100, 98], 'total' => 198]);
check_true($tie['rounds'][0][0]['status'] === 'awaiting_admin', 'Tied match scores require an organizer decision');
tournament_set_match_result($tie, 'r1m1', 'p002');
check_true($tie['rounds'][0][0]['winnerId'] === 'p002', 'Organizer can resolve a tied match');

echo "OK: {$assertions} tournament regression assertions passed.\n";
