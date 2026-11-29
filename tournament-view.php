<?php
$localNow = new DateTimeImmutable('now', tournament_timezone());
if ($localNow->getTimestamp() > tournament_second_friday((int)$localNow->format('Y'), (int)$localNow->format('n'))) $localNow = $localNow->modify('first day of next month');
$defaultMonth = $localNow->format('Y-m');
?>
<div class="tournament-shell" id="tournament-app" data-admin="<?= $isAdmin ? '1' : '0' ?>">
    <div class="tournament-topline">
        <span class="tournament-kicker">TOURNAMENT · <?= htmlspecialchars(tournament_timezone()->getName(), ENT_QUOTES, 'UTF-8') ?></span>
        <a href="?view=terminal" class="tournament-back">Arcade queue</a>
    </div>
    <div id="tournament-message" class="tournament-message" role="status" aria-live="polite">Loading tournament…</div>
    <main id="tournament-content"></main>
    <?php if ($isAdmin): ?>
    <section class="tournament-admin-panel card" id="tournament-admin-panel">
        <div class="tournament-section-heading"><div><span class="tournament-kicker">ORGANIZER TOOLS</span><h2>Manage Tournament</h2></div><a href="?view=admin" class="tournament-back">Admin panel</a></div>
        <form id="tournament-create-form" class="tournament-form-grid">
            <label>Month<input type="month" name="month" required value="<?= htmlspecialchars($defaultMonth, ENT_QUOTES, 'UTF-8') ?>" aria-describedby="tournament-month-hint"></label>
            <label>Qualification song 1<input type="text" name="qualificationSong1" maxlength="80" placeholder="Song name" required></label>
            <label>Qualification song 2<input type="text" name="qualificationSong2" maxlength="80" placeholder="Song name" required></label>
            <label>Min. internal level<input type="number" name="internalMin" min="1" max="15.5" step="0.1" inputmode="decimal" value="12.8" required aria-describedby="tournament-level-hint"></label>
            <label>Max. internal level<input type="number" name="internalMax" min="1" max="15.5" step="0.1" inputmode="decimal" value="13.5" required aria-describedby="tournament-level-hint"></label>
            <button type="submit" class="tournament-primary">Create monthly tournament</button>
            <small class="tournament-field-hint" id="tournament-month-hint">Choose the tournament month; its default deadline is the second Friday.</small>
            <small class="tournament-field-hint" id="tournament-level-hint">Use 1.0–15.5 in 0.1 steps. This range filters D-Day song candidates.</small>
        </form>
        <div id="tournament-admin-active" hidden>
            <form id="tournament-qualification-songs-form" class="tournament-form-grid">
                <label>Qualification song 1<input type="text" name="qualificationSong1" maxlength="80" required></label>
                <label>Qualification song 2<input type="text" name="qualificationSong2" maxlength="80" required></label>
                <button type="submit">Update qualification songs</button>
            </form>
            <div class="tournament-admin-row">
                <form id="tournament-extend-form" class="tournament-form-grid">
                    <label>Extend submission deadline to (WIB)<input type="datetime-local" name="deadline" step="60" required aria-describedby="tournament-deadline-hint"></label>
                    <button type="submit">Extend deadline</button>
                    <small class="tournament-field-hint" id="tournament-deadline-hint">Choose a date and time in WIB (UTC+07:00). The entered time is interpreted in Asia/Jakarta.</small>
                </form>
            </div>
            <div class="tournament-admin-actions">
                <button type="button" id="tournament-draw-candidates" data-admin-action="draw-candidates" disabled>Draw song-jacket candidates</button>
                <button type="button" data-admin-action="reveal-songs">Randomly select 2 D-Day songs</button>
                <button type="button" data-admin-action="build-qualifiers">Freeze qualifiers / create groups or bracket</button>
                <button type="button" data-admin-action="resolve-preliminary">Resolve preliminary top 8</button>
            </div>
            <p class="tournament-admin-hint" id="tournament-candidate-draw-hint">At least two players must register before drawing candidates. This draw is available before the deadline and before qualifiers are frozen.</p>
            <p class="tournament-admin-hint">Candidate pool size scales with registrations. After the two D-Day songs are revealed, the 32-player preliminary uses groups of four and advances the overall top eight to quarter-finals.</p>
            <div id="tournament-review-list"></div>
            <section class="tournament-admin-row tournament-delete-panel">
                <h3>Delete active tournament</h3>
                <p>This permanently removes the tournament and its player data, including registrations, scores, and pending review screenshots.</p>
                <p>Type this exact sentence to confirm:</p>
                <code><?= htmlspecialchars(tournament_delete_confirmation_phrase(), ENT_QUOTES, 'UTF-8') ?></code>
                <form id="tournament-delete-form" class="tournament-form-grid">
                    <label>Confirmation sentence<input type="text" name="confirmation" maxlength="240" autocomplete="off" spellcheck="false" required></label>
                    <button type="submit" class="tournament-danger">Delete tournament and all player data</button>
                </form>
            </section>
        </div>
    </section>
    <?php endif; ?>
</div>
