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
        'settings' => ['internalMin' => 12.8, 'internalMax' => 13.5, 'qualificationSongLabels' => ['Qualifying Song A', 'Qualifying Song B']],
        'participants' => [], 'submissions' => [], 'candidateSongs' => [],
        'eventSongs' => [
            ['id' => 'd1', 'title' => 'D-Day A', 'level' => '13', 'version' => 'PRiSM', 'difficulty' => 'MASTER', 'internalLevel' => 13.0, 'imageUrl' => 'https://example.test/a.png'],
            ['id' => 'd2', 'title' => 'D-Day B', 'level' => '13+', 'version' => 'PRiSM+', 'difficulty' => 'MASTER', 'internalLevel' => 13.2, 'imageUrl' => 'https://example.test/b.png']
        ],
        'qualificationOrder' => [], 'qualifiedIds' => [], 'groups' => [], 'preliminaryOrder' => [],
        'rounds' => [], 'thirdPlace' => null, 'championId' => null
    ];
    for ($i = 1; $i <= $count; $i++) {
        $id = sprintf('p%03d', $i);
        $t['participants'][$id] = ['id' => $id, 'name' => 'Player ' . $i, 'username' => 'User' . $i, 'usernameKey' => 'user' . $i, 'contact' => '', 'tokenHash' => hash('sha256', 'token-' . $i), 'registeredAt' => time()];
        foreach ([['Qualifying Song A', $i], ['Qualifying Song B', $i]] as $index => [$title, $score]) {
            $t['submissions'][] = ['id' => 'q' . $i . '-' . ($index + 1), 'participantId' => $id, 'kind' => 'qualification', 'targetId' => 'qualification-' . ($index + 1), 'songTitle' => $title, 'songLevel' => '14+', 'score' => (float)$score, 'scores' => [(float)$score], 'total' => (float)$score, 'status' => 'accepted', 'createdAt' => time() + $i];
        }
    }
    return $t;
}
function add_test_result(&$tournament, $participantId, $kind, $title, $level, $score, $matchId = '', $confidence = 0.95) {
    $participant = $tournament['participants'][$participantId];
    return tournament_add_submission($tournament, $participant, $kind, ['username' => $participant['username'], 'title' => $title, 'level' => $level, 'score' => $score, 'confidence' => $confidence, 'text' => $participant['username'] . ' ' . $title . ' Lv.' . $level . ' Achievement ' . $score . '%'], $matchId);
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

// OCR verifies the visible username against registration and reads one labeled achievement score.
check_true(tournament_name_key('  MiXeD   Name ') === 'mixed name', 'Username keys trim, collapse spaces and normalize case');
check_true(tournament_text_contains_username('PLAYER NAME result', 'player name'), 'Username helper matches a complete case-insensitive username');
check_true(!tournament_text_contains_username('Joanne score 100%', 'Ann'), 'Username helper does not accept a substring');
check_true(tournament_ocr_username_matches('mIxEdUsEr', 'MixedUser'), 'Structured OCR username matching is case-insensitive');
check_true(!tournament_ocr_username_matches('でびびび', '354△'), 'A misread username does not match the registered name');
check_true(tournament_normalize_song_level('Lv. 14+') === '14+', 'Displayed chart level normalizes to 14+');
check_true(tournament_ocr_score_from_text('ACHIEVEMENT 99.6811% MY BEST 98.0152%') === 99.6811, 'OCR returns the first percentage and ignores later MY BEST values');
check_true(tournament_ocr_score_from_text('ACHIEVEMENT MY BEST 98.0152%') === null, 'OCR does not take a percentage when MY BEST appears before the first value');
check_true(tournament_ocr_score_from_text('354△ 99.6811% 98.0152%') === 99.6811, 'OCR stops at the first percentage even when labels are missing');
check_true(tournament_ocr_verified_score('354△ 99.6811% 98.0152%', 98.0152) === 98.0152, 'The vision model can select the visually dominant score instead of following text reading order');
check_true(tournament_ocr_score_from_text('Player Song Lv.14 99.6811 % 98.0152%') === 99.6811, 'First-percentage parsing supports a separated percent sign and stops scanning afterward');
check_true(tournament_ocr_score_from_text('MY BEST 98.0152% LAMIA Lv.14+ ACHIEVEMENT 99.6811%') === 99.6811, 'OCR selects the main achievement value even when My Best appears first in text order');
check_true(tournament_ocr_verified_score('MY BEST 98.0152% ACHIEVEMENT 99.6811%', 98.0152) === 99.6811, 'A structured score matching My Best is rejected in favor of the achievement result');
check_true(tournament_ocr_verified_score('', 99.6811) === 99.6811, 'A structured vision score is usable when the provider omits its transcription text');
check_true(tournament_ocr_verified_score('ACHIEVEMENT 99.6811%', 150) === 99.6811, 'An out-of-range structured score falls back to a valid visible achievement');
$scoreTsv = implode("\n", [
    implode("\t", ['level', 'page_num', 'block_num', 'par_num', 'line_num', 'word_num', 'left', 'top', 'width', 'height', 'conf', 'text']),
    implode("\t", ['5', '1', '1', '1', '1', '1', '10', '10', '20', '12', '95', 'MY']),
    implode("\t", ['5', '1', '1', '1', '1', '2', '34', '10', '30', '12', '95', 'BEST']),
    implode("\t", ['5', '1', '1', '1', '1', '3', '68', '10', '56', '12', '95', '98.0152%']),
    implode("\t", ['5', '1', '1', '1', '2', '1', '10', '40', '90', '14', '95', 'ACHIEVEMENT']),
    implode("\t", ['5', '1', '1', '1', '2', '2', '108', '35', '210', '58', '96', '99.6811%']),
]);
check_true(tournament_ocr_score_from_tsv($scoreTsv) === 99.6811, 'Tesseract selects the large-font achievement score instead of the smaller My Best value');
check_true(tournament_ocr_title_from_text('LAMIA Lv. 14+ Achievement 99.6811%', [['title' => 'LAMIA'], ['title' => 'Other Song']]) === 'LAMIA', 'OCR title extraction identifies the configured LAMIA song title');
check_true(tournament_match_song_target([['id' => 'song-1', 'title' => 'LaMiA']], 'lamia')['title'] === 'LaMiA', 'Case-insensitive title matching returns the original case-preserving target for display');
check_true(tournament_ocr_level_from_text('354△ LAMIA Lv. 14+ Achievement 99.6811%') === '14+', 'OCR extracts the displayed chart level beside the title');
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
$pendingDeleteImage = str_repeat('a', 24) . '.webp';
$deleteState = ['activeId' => 'delete-me', 'tournaments' => ['delete-me' => ['id' => 'delete-me', 'participants' => ['player' => ['username' => 'Player']], 'submissions' => [['reviewImageFile' => $pendingDeleteImage]]], 'archive' => ['id' => 'archive', 'participants' => ['older-player' => ['username' => 'Older player']], 'submissions' => []]]];
$wrongDeletePhraseRejected = false;
try { tournament_delete_active($deleteState, tournament_delete_confirmation_phrase() . ' extra'); } catch (InvalidArgumentException $e) { $wrongDeletePhraseRejected = true; }
check_true($wrongDeletePhraseRejected && $deleteState['activeId'] === 'delete-me' && isset($deleteState['tournaments']['delete-me']), 'Tournament deletion requires the exact typed confirmation and leaves data untouched on mismatch');
$whitespaceDeletePhraseRejected = false;
try { tournament_delete_active($deleteState, ' ' . tournament_delete_confirmation_phrase() . ' '); } catch (InvalidArgumentException $e) { $whitespaceDeletePhraseRejected = true; }
check_true($whitespaceDeletePhraseRejected && $deleteState['activeId'] === 'delete-me', 'Tournament deletion rejects confirmation text with extra whitespace');
$deletedReviewImages = tournament_delete_active($deleteState, tournament_delete_confirmation_phrase());
check_true($deleteState['activeId'] === null && !isset($deleteState['tournaments']['delete-me']) && isset($deleteState['tournaments']['archive']), 'Confirmed deletion removes the active tournament and player data without deleting unrelated history');
check_true($deletedReviewImages === [$pendingDeleteImage], 'Confirmed tournament deletion returns pending screenshot files for private cleanup');
$tempScreenshot = tempnam($testDataDir, 'score-upload-');
file_put_contents($tempScreenshot, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/xoUAAAAASUVORK5CYII='));
$validatedScreenshot = tournament_validate_uploaded_image(['error' => UPLOAD_ERR_OK, 'size' => filesize($tempScreenshot), 'tmp_name' => $tempScreenshot]);
check_true($validatedScreenshot === $tempScreenshot && is_file($tempScreenshot) && !is_dir($testDataDir . '/uploads'), 'Screenshot validation reads PHP temporary upload storage without creating persistent image storage');
unlink($tempScreenshot);
$playerRegistration = tournament_create_registration($createdTournament, ['name' => 'Alex', 'username' => 'MixEdUser', 'contact' => 'private contact']);
$player = $createdTournament['participants'][$playerRegistration['participant']['id']];
$qualificationSubmission = add_test_result($createdTournament, $player['id'], 'qualification', 'Qualifying Song A', '14+', 99.6811);
check_true($qualificationSubmission['status'] === 'accepted' && $qualificationSubmission['score'] === 99.6811 && $qualificationSubmission['songTitle'] === 'Qualifying Song A', 'One high-confidence title/level/score screenshot is accepted for its matching song');
$exampleTournament = make_fake_tournament(0); $exampleTournament['settings']['qualificationSongLabels'] = ['LAMIA', 'Other song'];
$exampleRegistration = tournament_create_registration($exampleTournament, ['name' => 'Reference Player', 'username' => '354△']);
$examplePlayer = $exampleTournament['participants'][$exampleRegistration['participant']['id']];
$exampleSubmission = tournament_add_submission($exampleTournament, $examplePlayer, 'qualification', ['username' => '354△', 'title' => 'lamia', 'level' => '14+', 'score' => 99.6811, 'confidence' => 0.95, 'text' => '354△ lamia Lv.14+ ACHIEVEMENT 99.6811% MY BEST 98.0152%']);
$exampleLeaderboard = tournament_leaderboard($exampleTournament);
check_true($exampleSubmission['status'] === 'accepted' && $exampleLeaderboard[0]['scores'] === [99.6811, null] && $exampleLeaderboard[0]['songResults'][0]['title'] === 'LAMIA' && $exampleLeaderboard[0]['songResults'][0]['level'] === '14+', 'The reference username, LAMIA title, 14+ level, and main score auto-enter one song on the leaderboard');
$partial = tournament_best_qualification($createdTournament, $player['id']);
check_true(!$partial['complete'] && $partial['scores'] === [99.6811, null] && $partial['total'] === null && $partial['songResults'][0]['level'] === '14+', 'A single song result retains its title, detected level, score, and incomplete two-song total');
$secondQualification = add_test_result($createdTournament, $player['id'], 'qualification', 'Qualifying Song B', '14+', 98.1234);
$complete = tournament_best_qualification($createdTournament, $player['id']);
check_true($secondQualification['status'] === 'accepted' && $complete['complete'] && abs($complete['total'] - 197.8045) < 0.00001, 'Two separate qualification screenshots combine into the stage total');
add_test_result($createdTournament, $player['id'], 'qualification', 'Qualifying Song A', '14+', 95.0);
check_true(tournament_best_qualification($createdTournament, $player['id'])['scores'][0] === 99.6811, 'Only the participant’s best accepted score per song is used');
$wrongTitle = add_test_result($createdTournament, $player['id'], 'qualification', 'Wrong Song', '14+', 99.9);
check_true($wrongTitle['status'] === 'pending', 'An OCR title that is not one of the stage songs is sent to review');
$wrongUsername = tournament_add_submission($createdTournament, $player, 'qualification', ['username' => 'でびびび', 'title' => 'Qualifying Song A', 'level' => '14+', 'score' => 99.9, 'confidence' => 0.99, 'text' => 'でびびび Qualifying Song A Lv.14+ ACHIEVEMENT 99.9%']);
check_true($wrongUsername['status'] === 'pending' && !$wrongUsername['usernameMatches'] && $wrongUsername['ocrUsername'] === 'でびびび', 'A screenshot with a username that does not match registration is routed to review');
$reviewScreenshot = tempnam($testDataDir, 'review-upload-');
file_put_contents($reviewScreenshot, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/xoUAAAAASUVORK5CYII='));
$reviewFilename = tournament_store_pending_review_image($createdTournament, $wrongTitle['id'], $reviewScreenshot);
unlink($reviewScreenshot);
$reviewPath = $testDataDir . '/review-images/' . $reviewFilename;
check_true($reviewFilename !== '' && is_file($reviewPath) && (fileperms($reviewPath) & 0777) === 0600, 'Pending screenshots are stored under a random name with private file permissions');
check_true(str_contains((string)file_get_contents($testDataDir . '/review-images/.htaccess'), 'Require all denied'), 'Pending screenshot storage denies direct Apache access');
$reviewImage = tournament_find_pending_review_image($createdTournament, $wrongTitle['id']);
check_true($reviewImage === ['filename' => $reviewFilename], 'Only a pending submission resolves to its privately stored image');
$pendingState = ['activeId' => $createdTournament['id'], 'tournaments' => [$createdTournament['id'] => $createdTournament]];
$adminQueue = tournament_public_state($pendingState, true, '');
$publicQueue = tournament_public_state($pendingState, false, '');
check_true($adminQueue['adminPending'][0]['imageUrl'] === '?api=tournament-review-image&id=' . $wrongTitle['id'], 'Admin review summaries include a protected image endpoint URL');
check_true($adminQueue['adminPending'][1]['ocrUsername'] === 'でびびび' && !$adminQueue['adminPending'][1]['usernameMatches'], 'Admin review summaries expose the OCR username mismatch beside the registered identity');
check_true($publicQueue['adminPending'] === [], 'Public tournament state does not expose the pending review image URL');
$wrongTitleIndex = array_search($wrongTitle['id'], array_column($createdTournament['submissions'], 'id'), true);
$reviewed = $createdTournament['submissions'][$wrongTitleIndex];
tournament_accept_reviewed_submission($createdTournament, $reviewed, ['songTitle' => 'Qualifying Song A', 'songLevel' => '14+', 'score' => 99.0]);
check_true(tournament_find_pending_review_image(['submissions' => [$reviewed]], $wrongTitle['id']) === null, 'Accepted results no longer resolve through the pending-image access lookup');
check_true(tournament_delete_review_image($reviewFilename) && !file_exists($reviewPath), 'Review image can be deleted after the organizer accepts or rejects its result');
check_true($reviewed['status'] === 'accepted' && $reviewed['songTitle'] === 'Qualifying Song A' && $reviewed['score'] === 99.0, 'Organizer can correct one pending result’s title, level, and single score');
$rejectedSubmission = add_test_result($createdTournament, $player['id'], 'qualification', 'Another Wrong Song', '14+', 99.8);
$rejectScreenshot = tempnam($testDataDir, 'review-reject-');
file_put_contents($rejectScreenshot, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/xoUAAAAASUVORK5CYII='));
$rejectedFilename = tournament_store_pending_review_image($createdTournament, $rejectedSubmission['id'], $rejectScreenshot);
unlink($rejectScreenshot);
$rejectedPath = $testDataDir . '/review-images/' . $rejectedFilename;
$rejectedIndex = array_key_last($createdTournament['submissions']);
$createdTournament['submissions'][$rejectedIndex]['status'] = 'rejected';
check_true(tournament_find_pending_review_image($createdTournament, $rejectedSubmission['id']) === null, 'Rejected results no longer resolve through the pending-image access lookup');
check_true(tournament_delete_review_image($rejectedFilename) && !file_exists($rejectedPath), 'Rejected review screenshots are deleted from private storage');
check_true(!array_key_exists('imageId', $qualificationSubmission) && !array_key_exists('imageMime', $qualificationSubmission), 'Score submission records retain OCR results but no image reference');
$participantCountBeforeSongEdit = count($createdTournament['participants']); $submissionCountBeforeSongEdit = count($createdTournament['submissions']);
$updatedSongLabels = tournament_update_qualification_songs($createdTournament, 'TeSt Photo Song', 'Other qualifier');
check_true($updatedSongLabels === ['TeSt Photo Song', 'Other qualifier'] && $createdTournament['settings']['qualificationSongLabels'] === $updatedSongLabels, 'Organizer can update active song labels without losing their display capitalization');
check_true(count($createdTournament['participants']) === $participantCountBeforeSongEdit && count($createdTournament['submissions']) === $submissionCountBeforeSongEdit, 'Updating qualifier labels preserves tournament registrations and score submissions');
$emptySongRejected = false;
try { tournament_update_qualification_songs($createdTournament, '', 'Other qualifier'); } catch (InvalidArgumentException $e) { $emptySongRejected = true; }
check_true($emptySongRejected, 'Qualifier label updates require both song names');
$frozenSongRejected = false; $frozenTournament = $createdTournament; $frozenTournament['status'] = 'preliminary';
try { tournament_update_qualification_songs($frozenTournament, 'Late change', 'Other qualifier'); } catch (DomainException $e) { $frozenSongRejected = true; }
check_true($frozenSongRejected, 'Qualifier labels cannot change after qualification is frozen');
$createdTournament['status'] = 'preliminary'; $createdTournament['qualifiedIds'] = [$player['id']];
$preliminaryGate = false;
try { add_test_result($createdTournament, $player['id'], 'preliminary', 'D-Day A', '13', 98); } catch (DomainException $e) { $preliminaryGate = true; }
check_true($preliminaryGate, 'Preliminary submissions are blocked until the two D-Day songs are revealed');
$createdTournament['eventSongs'] = [
    ['id' => 'd1', 'title' => 'D-Day A', 'level' => '13', 'version' => 'PRiSM', 'difficulty' => 'MASTER', 'internalLevel' => 13.0, 'imageUrl' => 'https://example.test/a.png'],
    ['id' => 'd2', 'title' => 'D-Day B', 'level' => '13+', 'version' => 'PRiSM+', 'difficulty' => 'MASTER', 'internalLevel' => 13.2, 'imageUrl' => 'https://example.test/b.png']
];
$createdTournament['candidateSongs'] = [['id' => 'candidate-1', 'imageUrl' => 'https://example.test/jacket.png', 'title' => 'Hidden title', 'level' => '13+', 'internalLevel' => 13.2]];
$preliminaryA = add_test_result($createdTournament, $player['id'], 'preliminary', 'D-Day A', '13', 98.0);
$preliminaryB = add_test_result($createdTournament, $player['id'], 'preliminary', 'D-Day B', '13+', 99.0);
check_true($preliminaryA['status'] === 'accepted' && $preliminaryB['status'] === 'accepted' && tournament_accepted_kind_score($createdTournament, $player['id'], 'preliminary')['total'] === 197.0, 'Preliminary results accept as two separate screenshots and aggregate');
$wrongLevel = add_test_result($createdTournament, $player['id'], 'preliminary', 'D-Day A', '13+', 99.0);
check_true($wrongLevel['status'] === 'pending', 'A title match with the wrong displayed chart level is sent to review');
$reviewedLevel = $wrongLevel;
tournament_accept_reviewed_submission($createdTournament, $reviewedLevel, ['songTitle' => 'D-Day A', 'songLevel' => '13', 'score' => 98.5]);
check_true($reviewedLevel['status'] === 'accepted' && $reviewedLevel['songLevel'] === '13', 'Admin review enforces the selected song’s displayed level');
$public = tournament_public_state(['activeId' => $createdTournament['id'], 'tournaments' => [$createdTournament['id'] => $createdTournament]], false, $playerRegistration['token']);
check_true(!isset($public['tournament']['participants'][0]['contact']) && !isset($public['tournament']['participants'][0]['tokenHash']), 'Public tournament state does not expose contact information or player-token hashes');
check_true(array_keys($public['tournament']['candidateSongs'][0]) === ['id', 'imageUrl'], 'Unrevealed candidates expose only their jacket images');
check_true(array_keys($public['tournament']['eventSongs'][0]) === ['id', 'title', 'level', 'version', 'imageUrl'], 'Revealed songs expose the jacket, title, displayed level, and release version');
check_true($public['stageProgress']['complete'] && count($public['stageProgress']['songResults']) === 2, 'Participant state exposes both per-song results and stage completion progress');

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

// Qualification cutoffs follow 2–4 → 2, 5–8 → 4, 9–16 → 8, 17–31 → 16, and 32+ → 32.
foreach ([1 => 0, 2 => 2, 4 => 2, 5 => 4, 8 => 4, 9 => 8, 16 => 8, 17 => 16, 31 => 16, 32 => 32, 33 => 32] as $registrants => $expectedCut) check_true(tournament_qualification_cutoff($registrants) === $expectedCut, "Registration cutoff at {$registrants} is {$expectedCut} qualifiers");
// D-Day candidate pool size follows registrations and can be drawn before qualification is frozen.
foreach ([0 => 0, 1 => 0, 2 => 2, 3 => 2, 4 => 2, 5 => 4, 8 => 4, 9 => 8, 16 => 8, 17 => 16, 32 => 16, 33 => 16] as $registrants => $expectedCandidates) {
    check_true(tournament_candidate_draw_count($registrants) === $expectedCandidates, "Registration count {$registrants} selects {$expectedCandidates} candidate songs");
    if ($registrants >= 2) {
        $candidateState = make_fake_tournament($registrants); $candidateState['eventSongs'] = [];
        check_true(tournament_candidate_draw_precondition($candidateState) === $expectedCandidates, "Candidate draw is available with {$registrants} registrations while status is open");
    }
}
$noPlayersForDraw = make_fake_tournament(1); $noPlayersForDraw['eventSongs'] = []; $noPlayersForDrawRejected = false;
try { tournament_candidate_draw_precondition($noPlayersForDraw); } catch (DomainException $e) { $noPlayersForDrawRejected = true; }
check_true($noPlayersForDrawRejected, 'Candidate draw is blocked with only one registered player');
$alreadyDrawn = make_fake_tournament(5); $alreadyDrawn['eventSongs'] = []; $alreadyDrawn['candidateSongs'] = [['id' => 'candidate-1']]; $alreadyDrawnRejected = false;
try { tournament_candidate_draw_precondition($alreadyDrawn); } catch (DomainException $e) { $alreadyDrawnRejected = true; }
check_true($alreadyDrawnRejected, 'The candidate draw remains one-time and cannot be rerolled');
foreach ([2 => 2, 9 => 8, 17 => 16] as $registrants => $expectedCut) {
    $boundary = make_fake_tournament($registrants);
    tournament_qualifier_snapshot($boundary);
    check_true(count($boundary['qualifiedIds']) === $expectedCut && $boundary['status'] === 'bracket', "Freezing at {$registrants} registrants creates the {$expectedCut}-player knockout field");
}
$oneRegistrant = make_fake_tournament(1); $oneRegistrantRejected = false;
try { tournament_qualifier_snapshot($oneRegistrant); } catch (DomainException $e) { $oneRegistrantRejected = true; }
check_true($oneRegistrantRejected, 'Qualification cannot start with only one registrant');
$fiveIncomplete = make_fake_tournament(5); $fiveIncomplete['submissions'] = array_slice($fiveIncomplete['submissions'], 0, 6); $fiveIncompleteRejected = false;
try { tournament_qualifier_snapshot($fiveIncomplete); } catch (DomainException $e) { $fiveIncompleteRejected = true; }
check_true($fiveIncompleteRejected, 'Five registrants need four fully scored players to fill the four-player advancement field');
$five = make_fake_tournament(5);
tournament_qualifier_snapshot($five);
check_true(count($five['qualifiedIds']) === 4 && count($five['rounds'][0]) === 2, 'The advancement field expands to four after the fifth registration');
$small = make_fake_tournament(31);
tournament_qualifier_snapshot($small);
check_true(count($small['qualifiedIds']) === 16, 'Exactly 16 highest-scoring players advance from 31 registrants');
check_true($small['qualifiedIds'][0] === 'p031' && $small['qualifiedIds'][15] === 'p016', 'The 16-player cut follows descending combined per-song scores');
check_true(count($small['rounds'][0]) === 8, 'A 16-player bracket begins with eight matches');
$exactly32 = make_fake_tournament(32);
tournament_qualifier_snapshot($exactly32);
check_true(count($exactly32['qualifiedIds']) === 32 && $exactly32['status'] === 'preliminary', 'Exactly 32 registrants transition into the group preliminary');
check_true(count($exactly32['groups']) === 8 && array_reduce($exactly32['groups'], fn($ok, $group) => $ok && count($group['playerIds']) === 4, true), 'Exactly 32 registrants fill eight groups of four');

// 33+ registrants still require 32 fully scored entrants and are assigned to eight groups of four.
$large = make_fake_tournament(40);
$large['submissions'] = array_slice($large['submissions'], 0, 31);
$gateThrown = false;
try { tournament_qualifier_snapshot($large); } catch (DomainException $e) { $gateThrown = true; }
check_true($gateThrown, 'Expanded qualification cannot create undersized groups before 32 players have both song results');
$large = make_fake_tournament(40);
tournament_qualifier_snapshot($large);
check_true(count($large['qualifiedIds']) === 32, '33+ registrants advance the 32 highest-scoring qualification entries');
check_true(count($large['groups']) === 8 && array_reduce($large['groups'], fn($ok, $group) => $ok && count($group['playerIds']) === 4, true), '32 entrants fill eight groups of four');

// Preliminary ranking advances the overall top eight and randomizes the bracket positions.
foreach ($large['qualifiedIds'] as $i => $id) {
    add_test_result($large, $id, 'preliminary', 'D-Day A', '13', (float)$i);
    add_test_result($large, $id, 'preliminary', 'D-Day B', '13+', (float)$i);
}
tournament_resolve_preliminary($large);
$roundOneIds = [];
foreach ($large['rounds'][0] as $match) { $roundOneIds[] = $match['player1Id']; $roundOneIds[] = $match['player2Id']; }
$roundOneIds = array_values(array_filter($roundOneIds)); sort($roundOneIds);
$expectedTop8 = array_slice($large['preliminaryOrder'], 0, 8); sort($expectedTop8);
check_true(count($large['rounds'][0]) === 4 && $roundOneIds === $expectedTop8, 'Overall top eight enter four randomized quarter-final matches only after each has two results');

// Match totals remain unset after a single song result and winners wait for both players’ two results.
$knockout = make_fake_tournament(8);
$knockout['status'] = 'bracket';
[$knockout['rounds']] = tournament_make_bracket($knockout, array_keys($knockout['participants']), true);
$firstMatch = $knockout['rounds'][0][0];
$p1 = $firstMatch['player1Id']; $p2 = $firstMatch['player2Id'];
add_test_result($knockout, $p1, 'match', 'D-Day A', '13', 98.0, $firstMatch['id']);
check_true($knockout['rounds'][0][0]['status'] === 'ready' && $knockout['rounds'][0][0]['scores'][$p1]['total'] === null, 'One screenshot does not decide a match or complete the player total');
add_test_result($knockout, $p2, 'match', 'D-Day A', '13', 97.0, $firstMatch['id']);
check_true($knockout['rounds'][0][0]['status'] === 'ready' && empty($knockout['rounds'][0][0]['winnerId']), 'Both players need their second song result before a match can be decided');
add_test_result($knockout, $p1, 'match', 'D-Day B', '13+', 98.0, $firstMatch['id']);
check_true($knockout['rounds'][0][0]['status'] === 'ready', 'One player’s two-song total is insufficient while the opponent is incomplete');
add_test_result($knockout, $p2, 'match', 'D-Day B', '13+', 97.0, $firstMatch['id']);
check_true($knockout['rounds'][0][0]['winnerId'] === $p1 && $knockout['rounds'][0][0]['scores'][$p1]['total'] === 196.0, 'Match winner is chosen from the combined total after four individual screenshots');
foreach (array_slice($knockout['rounds'][0], 1) as $match) {
    foreach ([$match['player1Id'], $match['player2Id']] as $index => $id) {
        $score = 98.0 - $index;
        add_test_result($knockout, $id, 'match', 'D-Day A', '13', $score, $match['id']);
        add_test_result($knockout, $id, 'match', 'D-Day B', '13+', $score, $match['id']);
    }
}
foreach ($knockout['rounds'][1] as $match) tournament_set_match_result($knockout, $match['id'], $match['player1Id']);
check_true($knockout['thirdPlace'] !== null && $knockout['thirdPlace']['status'] === 'ready', 'Both semifinal losers receive a third-place match');
$final = $knockout['rounds'][2][0];
tournament_set_match_result($knockout, $final['id'], $final['player1Id']);
check_true($knockout['status'] === 'bracket', 'The tournament stays active until its pending third-place battle finishes');
$third = $knockout['thirdPlace'];
foreach ([$third['player1Id'], $third['player2Id']] as $index => $id) {
    add_test_result($knockout, $id, 'match', 'D-Day A', '13', 98.0 - $index, 'third-place');
    add_test_result($knockout, $id, 'match', 'D-Day B', '13+', 98.0 - $index, 'third-place');
}
check_true($knockout['thirdPlace']['winnerId'] === $third['player1Id'], 'Third-place battle is decided from the two separate song scores');
check_true($knockout['status'] === 'complete', 'Tournament completes after champion and third place are decided');

// Tie handling routes equal combined totals to an explicit organizer decision.
$tie = make_fake_tournament(2);
$tie['rounds'] = [[['id' => 'r1m1', 'round' => 1, 'index' => 0, 'player1Id' => 'p001', 'player2Id' => 'p002', 'scores' => [], 'winnerId' => null, 'status' => 'ready']]];
foreach ([['p001', 99.0, 99.0], ['p002', 100.0, 98.0]] as [$id, $a, $b]) {
    add_test_result($tie, $id, 'match', 'D-Day A', '13', $a, 'r1m1');
    add_test_result($tie, $id, 'match', 'D-Day B', '13+', $b, 'r1m1');
}
check_true($tie['rounds'][0][0]['status'] === 'awaiting_admin', 'Tied combined match totals require an organizer decision');
tournament_set_match_result($tie, 'r1m1', 'p002');
check_true($tie['rounds'][0][0]['winnerId'] === 'p002', 'Organizer can resolve a tied match');

// Legacy accepted pair records remain readable as a migration path.
$legacy = make_fake_tournament(1);
$legacy['submissions'] = [['id' => 'legacy', 'participantId' => 'p001', 'kind' => 'qualification', 'status' => 'accepted', 'scores' => [88.5, 91.25], 'total' => 179.75, 'createdAt' => time()]];
$legacyResult = tournament_best_qualification($legacy, 'p001');
check_true($legacyResult['complete'] && $legacyResult['scores'] === [88.5, 91.25] && $legacyResult['total'] === 179.75, 'Existing accepted two-score submissions remain aggregatable during migration');

echo "OK: {$assertions} tournament regression assertions passed.\n";
